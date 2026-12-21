<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CheckScheduleSatisfaction;
use App\Mail\Announcement as AnnouncementMail;
use App\Models\Envelope;
use App\Models\EnvelopeSchedule;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\LedgerPermission;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Schedules\ProfileScheduleAmounts;
use App\Settings\NotificationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Schedule notifications (issue #162, docs/scheduled-transactions.md): the
 * daily `schedules:notify` run announces in the notification center —
 * owner-only, claimed once per (schedule, occurrence, kind) — an upcoming
 * occurrence whose reminder window has opened and every occurrence that
 * passed within the 31-day lookback; and a **manual** transaction recorded
 * within max($1, 1% of the scheduled amount) of the scheduled amount
 * satisfies the closest occurrence, suppressing both kinds.
 */
final class ScheduleNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private FinancialProfile $profile;

    private Envelope $envelope;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->travelTo(now()->setDate(2026, 6, 10)->setTime(9, 30));

        $this->owner = User::factory()->create(['name' => 'Owner']);
        $this->profile = FinancialProfile::createOwnedBy($this->owner, 'Family', currency: 'CAD');
        $this->envelope = $this->owner->envelopes()->create(['name' => 'Rent & food', 'type' => 'expense']);
        $this->ledger = Ledger::create([
            'profile_id' => $this->profile->id,
            'name' => '2026',
            'start_date' => '2026-01-01 00:00:00',
            'end_date' => '2026-12-31 00:00:00',
            'starting_balance' => 5000,
        ]);
        $this->ledger->permissions()->create([
            'user_id' => $this->owner->id,
            'permission' => LedgerPermission::PERMISSION_OWNER,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function schedule(array $attributes = []): EnvelopeSchedule
    {
        return $this->envelope->schedules()->create($attributes + [
            'amount' => -12345, 'period' => 'monthly', 'start_date' => '2026-01-01',
            'day_of_month' => 15, 'reminder_days' => 3,
        ]);
    }

    private function notifyOn(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date.' 09:30:00'));
        $this->artisan('schedules:notify')->assertSuccessful();
    }

    private function stateRow(int $scheduleId, string $date): ?object
    {
        return DB::table('schedule_occurrence_notifications')
            ->where('schedule_id', $scheduleId)
            ->where('occurrence_date', $date)
            ->first();
    }

    private function recordManual(int|float $amount, string $eventAt): Transaction
    {
        return $this->ledger->transactions()->create([
            'user_id' => $this->owner->id,
            'envelope_id' => $this->envelope->id,
            'amount' => $amount,
            'event_at' => $eventAt,
        ]);
    }

    private function satisfy(Transaction $transaction): void
    {
        // The after-commit dispatch never fires inside this test's wrapping
        // transaction — run the job's half explicitly instead (the
        // EnvelopeLimitNotificationTest pattern).
        (new CheckScheduleSatisfaction($transaction->id))->handle();
    }

    /**
     * @return list<array<string, mixed>> the center payloads — the table
     *                                    is UUID-keyed, so there is no natural order to sort by
     */
    private function centerData(User $user): array
    {
        $rows = [];

        foreach ($user->notifications()->get() as $notification) {
            $rows[] = $notification->data;
        }

        return $rows;
    }

    /** @return array<string, mixed>|null the row with the given title key */
    private function centerRow(User $user, string $title): ?array
    {
        foreach ($this->centerData($user) as $data) {
            if (($data['title'] ?? null) === $title) {
                return $data;
            }
        }

        return null;
    }

    private function settings(User $user, string $key, bool $value): void
    {
        $user->notification_settings = $user->notification_settings->with([$key => $value]);
        $user->save();
    }

    // --- the daily run: upcoming ---

    public function test_upcoming_occurrences_are_announced_when_the_window_opens(): void
    {
        // A start date on the occurrence keeps the runs before it free of
        // catch-up announcements (the PaymentReminderTest pattern).
        $schedule = $this->schedule(['start_date' => '2026-06-15']);

        // The window opens three days ahead (the issue-#15 lead math).
        $this->notifyOn('2026-06-11');
        $this->assertSame([], $this->centerData($this->owner));
        $this->assertSame(0, DB::table('schedule_occurrence_notifications')->count());

        $this->notifyOn('2026-06-12');
        $this->assertSame([[
            'title' => 'notifications.schedules.upcoming.title',
            'body' => 'notifications.schedules.upcoming.body',
            'params' => ['envelope' => 'Rent & food', 'date' => 'June 15, 2026'],
            'action' => ['label' => 'notifications.schedules.upcoming.action', 'url' => '/envelopes'],
        ]], $this->centerData($this->owner));

        $row = $this->stateRow($schedule->id, '2026-06-15');
        $this->assertNotNull($row);
        $this->assertNotNull($row->upcoming_notified_at);
        $this->assertNull($row->passed_notified_at);
        $this->assertNull($row->satisfied_at);
    }

    public function test_announcements_are_owner_only(): void
    {
        $member = User::factory()->create();
        $this->profile->members()->attach($member->id, ['is_owner' => false]);
        $this->schedule(['start_date' => '2026-06-15']);

        $this->notifyOn('2026-06-12');

        $this->assertCount(1, $this->centerData($this->owner));
        $this->assertSame([], $this->centerData($member));
        Mail::assertQueued(AnnouncementMail::class, 1);
    }

    public function test_a_schedule_without_a_reminder_gets_no_upcoming_announcement(): void
    {
        // The start date sits on the occurrence: nothing passed yet either.
        $this->schedule(['start_date' => '2026-06-15', 'reminder_days' => null]);

        $this->notifyOn('2026-06-12');

        $this->assertSame([], $this->centerData($this->owner));
    }

    public function test_the_occurrence_date_is_formatted_in_the_owner_locale(): void
    {
        $this->owner->forceFill(['locale' => 'fr'])->save();
        $this->schedule();

        $this->notifyOn('2026-06-12');

        $data = $this->centerRow($this->owner, 'notifications.schedules.upcoming.title');
        $this->assertNotNull($data);
        $params = $data['params'];
        $this->assertIsArray($params);
        $this->assertSame('15 juin 2026', $params['date']);
    }

    public function test_an_unknown_owner_locale_falls_back_to_english(): void
    {
        // 'de' is not in config('app.available_locales'): the run must not
        // hand Carbon an unknown locale — the date renders in the 'en'
        // fallback instead.
        $this->owner->forceFill(['locale' => 'de'])->save();
        $this->schedule();

        $this->notifyOn('2026-06-12');

        $data = $this->centerRow($this->owner, 'notifications.schedules.upcoming.title');
        $this->assertNotNull($data);
        $params = $data['params'];
        $this->assertIsArray($params);
        $this->assertSame('June 15, 2026', $params['date']);
    }

    public function test_the_center_row_carries_no_amount(): void
    {
        // The template amount: -12345 minor units = 123.45.
        $this->schedule();
        $this->notifyOn('2026-06-12');

        $data = $this->centerRow($this->owner, 'notifications.schedules.upcoming.title');
        $this->assertNotNull($data);
        $json = json_encode($data);
        $this->assertIsString($json);

        // The data column is plaintext JSON (docs/encryption.md): no
        // amount may ride along, in any unit.
        $this->assertStringNotContainsString('123', $json);
        $this->assertStringNotContainsString('12345', $json);
    }

    // --- the daily run: passed ---

    public function test_passed_occurrences_are_announced_after_the_due_date(): void
    {
        $schedule = $this->schedule(['start_date' => '2026-06-15']);

        $this->notifyOn('2026-06-14');
        $this->assertCount(1, $this->centerData($this->owner)); // upcoming only

        $this->notifyOn('2026-06-16');
        $this->assertEqualsCanonicalizing([
            [
                'title' => 'notifications.schedules.upcoming.title',
                'body' => 'notifications.schedules.upcoming.body',
                'params' => ['envelope' => 'Rent & food', 'date' => 'June 15, 2026'],
                'action' => ['label' => 'notifications.schedules.upcoming.action', 'url' => '/envelopes'],
            ],
            [
                'title' => 'notifications.schedules.passed.title',
                'body' => 'notifications.schedules.passed.body',
                'params' => ['envelope' => 'Rent & food', 'date' => 'June 15, 2026'],
                'action' => ['label' => 'notifications.schedules.passed.action', 'url' => '/ledger'],
            ],
        ], $this->centerData($this->owner));

        $row = $this->stateRow($schedule->id, '2026-06-15');
        $this->assertNotNull($row);
        $this->assertNotNull($row->upcoming_notified_at);
        $this->assertNotNull($row->passed_notified_at);
    }

    public function test_an_occurrence_due_today_is_upcoming_not_passed(): void
    {
        $schedule = $this->schedule(['start_date' => '2026-06-15']);
        $this->notifyOn('2026-06-12');

        $this->notifyOn('2026-06-15');

        $this->assertCount(1, $this->centerData($this->owner));
        $row = $this->stateRow($schedule->id, '2026-06-15');
        $this->assertNotNull($row);
        $this->assertNull($row->passed_notified_at);
    }

    public function test_the_passed_lookback_is_31_days(): void
    {
        $schedule = $this->schedule();

        // On June 16 the lookback is [May 16, June 15]: June 15 passed,
        // May 15 sits outside it.
        $this->notifyOn('2026-06-16');

        $this->assertSame(1, DB::table('schedule_occurrence_notifications')->where('schedule_id', $schedule->id)->count());
        $this->assertNotNull($this->stateRow($schedule->id, '2026-06-15'));
        $this->assertNull($this->stateRow($schedule->id, '2026-05-15'));
    }

    public function test_each_kind_is_claimed_once_per_occurrence_across_re_runs(): void
    {
        $schedule = $this->schedule();

        foreach (['2026-06-12', '2026-06-12', '2026-06-13', '2026-06-15', '2026-06-16'] as $day) {
            $this->notifyOn($day);
        }

        // May 15 (passed during the first run's lookback) and June 15
        // (upcoming, then passed) — nothing else, no matter how often the
        // run repeats.
        $this->assertCount(3, $this->centerData($this->owner));
        $this->assertSame(2, DB::table('schedule_occurrence_notifications')->where('schedule_id', $schedule->id)->count());

        $row = $this->stateRow($schedule->id, '2026-06-15');
        $this->assertNotNull($row);
        $this->assertNotNull($row->upcoming_notified_at);
        $this->assertNotNull($row->passed_notified_at);
    }

    // --- satisfaction ---

    public function test_a_satisfied_occurrence_is_never_announced(): void
    {
        // A once schedule whose only occurrence is June 15: the manual
        // recording lands before the daily run ever sees it.
        $schedule = $this->schedule(['period' => 'once', 'start_date' => '2026-06-15', 'day_of_month' => null]);
        $this->satisfy($this->recordManual(-123.45, '2026-06-15'));

        $this->notifyOn('2026-06-12'); // the upcoming window opens
        $this->notifyOn('2026-06-16'); // and the occurrence passes

        $this->assertSame([], $this->centerData($this->owner));
        Mail::assertNothingQueued();

        $row = $this->stateRow($schedule->id, '2026-06-15');
        $this->assertNotNull($row);
        $this->assertNotNull($row->satisfied_at);
        $this->assertNull($row->upcoming_notified_at);
        $this->assertNull($row->passed_notified_at);
    }

    public function test_satisfaction_after_the_upcoming_announcement_suppresses_the_passed_one(): void
    {
        $schedule = $this->schedule(['period' => 'once', 'start_date' => '2026-06-15', 'day_of_month' => null]);
        $this->notifyOn('2026-06-12'); // upcoming claimed
        $this->assertCount(1, $this->centerData($this->owner));

        $this->satisfy($this->recordManual(-123.45, '2026-06-15'));

        $this->notifyOn('2026-06-16'); // June 15 has passed — suppressed
        $this->assertCount(1, $this->centerData($this->owner));

        $row = $this->stateRow($schedule->id, '2026-06-15');
        $this->assertNotNull($row);
        $this->assertNotNull($row->upcoming_notified_at);
        $this->assertNull($row->passed_notified_at);
        $this->assertNotNull($row->satisfied_at);
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function toleranceBoundaries(): iterable
    {
        // [recorded, scheduled, satisfies] — minor units; the tolerance is
        // max($1, 1% of the scheduled amount), inclusive at the boundary.

        // $123.45 scheduled: 1% floors to 123 — above the $1 floor.
        yield '123.45 scheduled, 123 above' => [-12468, -12345, true];
        yield '123.45 scheduled, 123 below' => [-12222, -12345, true];
        yield '123.45 scheduled, 124 above' => [-12469, -12345, false];
        yield '123.45 scheduled, 124 below' => [-12221, -12345, false];

        // $45.50 scheduled: 1% is 45 — below the $1 floor, which wins
        // (the issue's "$45.50 resets within $1").
        yield '45.50 scheduled, 100 above' => [-4650, -4550, true];
        yield '45.50 scheduled, 100 below' => [-4450, -4550, true];
        yield '45.50 scheduled, 101 above' => [-4651, -4550, false];
        yield '45.50 scheduled, 101 below' => [-4449, -4550, false];

        // $1,300 scheduled: 1% is 1300 — the issue's worked example.
        yield '1300 scheduled, 1300 above' => [-131300, -130000, true];
        yield '1300 scheduled, 1301 above' => [-131301, -130000, false];
    }

    #[DataProvider('toleranceBoundaries')]
    public function test_the_reset_tolerance_is_max_of_one_dollar_and_one_percent(int $recorded, int $scheduled, bool $satisfies): void
    {
        $schedule = $this->schedule(['amount' => $scheduled]);
        $this->satisfy($this->recordManual($recorded / 100, '2026-06-15'));

        $row = $this->stateRow($schedule->id, '2026-06-15');

        if ($satisfies) {
            $this->assertNotNull($row);
            $this->assertNotNull($row->satisfied_at);
        } else {
            $this->assertNull($row?->satisfied_at);
        }
    }

    public function test_the_closest_occurrence_is_the_one_satisfied(): void
    {
        $schedule = $this->schedule();

        // July 10 sits 5 days from July 15 and 25 from June 15.
        $this->satisfy($this->recordManual(-123.45, '2026-07-10'));

        $this->assertNotNull($this->stateRow($schedule->id, '2026-07-15'));
        $this->assertNull($this->stateRow($schedule->id, '2026-06-15'));
        $this->assertSame(1, DB::table('schedule_occurrence_notifications')->where('schedule_id', $schedule->id)->count());
    }

    public function test_a_tie_pairs_with_the_earlier_occurrence(): void
    {
        $schedule = $this->schedule();

        // June 30 is 15 days from both June 15 and July 15: the earlier wins.
        $this->satisfy($this->recordManual(-123.45, '2026-06-30'));

        $this->assertNotNull($this->stateRow($schedule->id, '2026-06-15'));
        $this->assertNull($this->stateRow($schedule->id, '2026-07-15'));
    }

    public function test_one_transaction_satisfies_at_most_one_occurrence_across_schedules(): void
    {
        // Two schedules on the same envelope, both matching the recorded
        // amount: July 14 is 1 day from the monthly schedule's July 15 and
        // 6 days from the yearly schedule's July 20 — the single closest
        // occurrence wins and the other schedule stays untouched.
        $closer = $this->schedule(); // monthly on the 15th
        $farther = $this->schedule([
            'period' => 'yearly', 'start_date' => '2026-01-01',
            'month' => 7, 'day_of_month' => 20, 'reminder_days' => null,
        ]);

        $this->satisfy($this->recordManual(-123.45, '2026-07-14'));

        $won = $this->stateRow($closer->id, '2026-07-15');
        $this->assertNotNull($won);
        $this->assertNotNull($won->satisfied_at);
        $this->assertNull($this->stateRow($closer->id, '2026-06-15'));
        $this->assertNull($this->stateRow($farther->id, '2026-07-20'));
        $this->assertSame(1, DB::table('schedule_occurrence_notifications')->whereNotNull('satisfied_at')->count());
    }

    public function test_a_corrupt_schedule_does_not_abort_the_others_in_the_satisfaction_job(): void
    {
        Exceptions::fake();
        // A corrupt stored rule makes the resolver throw for this schedule
        // only — the job reports it and keeps checking the healthy ones,
        // the same isolation the daily run has.
        $broken = $this->schedule();
        $healthy = $this->schedule();
        DB::table('envelope_schedules')->where('id', $broken->id)->update(['period' => 'daily']);

        $this->satisfy($this->recordManual(-123.45, '2026-06-14'));

        Exceptions::assertReported(InvalidArgumentException::class);
        // The healthy schedule's June 15 (1 day from the recording) is
        // satisfied; the corrupt one left no state behind.
        $won = $this->stateRow($healthy->id, '2026-06-15');
        $this->assertNotNull($won);
        $this->assertNotNull($won->satisfied_at);
        $this->assertSame(0, DB::table('schedule_occurrence_notifications')->where('schedule_id', $broken->id)->count());
    }

    public function test_only_manual_transactions_reset(): void
    {
        $schedule = $this->schedule();

        // A row with no author (user_id null — e.g. a legacy row the
        // scheduled-transactions migration converted for an envelope whose
        // owner no longer exists): not a manual recording, no reset.
        $system = $this->ledger->transactions()->create([
            'user_id' => null,
            'envelope_id' => $this->envelope->id,
            'amount' => -123.45,
            'event_at' => '2026-06-15',
        ]);
        $this->satisfy($system);

        $this->assertNull($this->stateRow($schedule->id, '2026-06-15'));
        $this->assertSame(0, DB::table('schedule_occurrence_notifications')->count());
    }

    public function test_a_transaction_deleted_before_the_job_runs_skips(): void
    {
        $schedule = $this->schedule();
        $transaction = $this->recordManual(-123.45, '2026-06-15');
        $transaction->delete();

        $this->satisfy($transaction);

        $this->assertNull($this->stateRow($schedule->id, '2026-06-15'));
    }

    public function test_a_recording_with_no_occurrence_nearby_resets_nothing(): void
    {
        // A once schedule whose only occurrence is June 15: an August
        // recording matches the amount, but no occurrence falls in its
        // ±31-day pairing window.
        $schedule = $this->schedule(['period' => 'once', 'start_date' => '2026-06-15', 'day_of_month' => null]);

        $this->satisfy($this->recordManual(-123.45, '2026-08-01'));

        $this->assertNull($this->stateRow($schedule->id, '2026-06-15'));
        $this->assertSame(0, DB::table('schedule_occurrence_notifications')->count());
    }

    public function test_the_profile_scoped_amount_sets_the_tolerance(): void
    {
        $schedule = $this->schedule(); // template: -12345
        ProfileScheduleAmounts::write($schedule, $this->profile->id, -4550); // scoped: -4550

        // $45.50 — within $1 of the scoped amount, far from the template:
        // the profile-scoped amount is the expected one for this profile.
        $this->satisfy($this->recordManual(-46.50, '2026-06-15'));

        $this->assertNotNull($this->stateRow($schedule->id, '2026-06-15'));
    }

    public function test_recording_a_transaction_dispatches_the_satisfaction_check(): void
    {
        Bus::fake();
        $this->schedule();

        $response = $this->actingAs($this->owner)->postJson(
            "/data/ledgers/{$this->ledger->id}/transactions",
            // The API takes the unsigned amount: the envelope's direction
            // signs it server-side (the expense convention).
            ['envelope_id' => $this->envelope->id, 'amount' => 123.45, 'event_at' => '2026-06-15'],
        );

        $response->assertSuccessful();
        $transactionId = (int) $response->json('transaction.id');

        Bus::assertDispatched(CheckScheduleSatisfaction::class, fn (CheckScheduleSatisfaction $job): bool => $job->transactionId === $transactionId);
    }

    // --- the heads-up email gates ---

    public function test_the_heads_up_email_is_queued_for_a_verified_owner_with_the_toggle_on(): void
    {
        $this->schedule(['start_date' => '2026-06-15']);

        $this->notifyOn('2026-06-12');

        Mail::assertQueued(AnnouncementMail::class, 1);
    }

    public function test_the_center_row_is_written_even_when_the_toggle_gates_the_email(): void
    {
        $this->schedule(['start_date' => '2026-06-15']);

        // The toggle off: row yes, heads-up no — the center row is
        // unconditional (docs/notifications.md).
        $this->settings($this->owner, NotificationSettings::ANNOUNCEMENTS, false);
        $this->notifyOn('2026-06-12');
        Mail::assertNothingQueued();
        $this->assertCount(1, $this->centerData($this->owner));
    }

    public function test_the_center_row_is_written_for_an_unverified_owner_too(): void
    {
        $this->schedule(['start_date' => '2026-06-15']);

        // The dispatch gate skips the heads-up for unverified owners; the
        // row still lands (they can verify later and still see it).
        $this->owner->forceFill(['email_verified_at' => null])->save();
        $this->notifyOn('2026-06-12');
        Mail::assertNothingQueued();
        $this->assertCount(1, $this->centerData($this->owner));
    }

    // --- state lifecycle ---

    public function test_state_rows_cascade_with_the_schedule(): void
    {
        $schedule = $this->schedule(['start_date' => '2026-06-15']);
        $this->notifyOn('2026-06-12');
        $this->assertSame(1, DB::table('schedule_occurrence_notifications')->count());

        // A soft delete keeps the state (the schedule can come back).
        $schedule->delete();
        $this->assertSame(1, DB::table('schedule_occurrence_notifications')->count());

        // A hard delete cascades.
        DB::table('envelope_schedules')->where('id', $schedule->id)->delete();
        $this->assertSame(0, DB::table('schedule_occurrence_notifications')->count());
    }

    public function test_state_rows_past_the_retention_window_are_pruned(): void
    {
        $schedule = $this->schedule();
        DB::table('schedule_occurrence_notifications')->insert([
            // One day past the 45-day retention (June 16 − 45 = May 2).
            ['schedule_id' => $schedule->id, 'occurrence_date' => '2026-05-01', 'upcoming_notified_at' => now(), 'passed_notified_at' => now()],
            // Inside it.
            ['schedule_id' => $schedule->id, 'occurrence_date' => '2026-05-03', 'upcoming_notified_at' => now(), 'passed_notified_at' => null],
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-06-16 09:30:00'));
        $this->artisan('schedules:notify')
            ->expectsOutputToContain('1 past state row(s) pruned')
            ->assertSuccessful();

        $this->assertNull($this->stateRow($schedule->id, '2026-05-01'));
        $this->assertNotNull($this->stateRow($schedule->id, '2026-05-03'));
    }

    public function test_a_failing_schedule_is_reported_without_stopping_the_others(): void
    {
        Exceptions::fake();
        $broken = $this->schedule(['day_of_month' => 14]);
        $healthy = $this->schedule();
        // A corrupt stored rule makes the resolver throw for this schedule only.
        DB::table('envelope_schedules')->where('id', $broken->id)->update(['period' => 'daily']);

        $this->travelTo(CarbonImmutable::parse('2026-06-12 09:30:00'));
        $this->artisan('schedules:notify')
            ->expectsOutputToContain("Schedule {$broken->id}: notifications could not be announced")
            ->assertFailed();

        Exceptions::assertReported(InvalidArgumentException::class);

        // The healthy schedule announced its May 15 pass and June 15
        // upcoming; the broken one left no state behind.
        $this->assertCount(2, $this->centerData($this->owner));
        $this->assertSame(2, DB::table('schedule_occurrence_notifications')->where('schedule_id', $healthy->id)->count());
        $this->assertSame(0, DB::table('schedule_occurrence_notifications')->where('schedule_id', $broken->id)->count());
    }
}
