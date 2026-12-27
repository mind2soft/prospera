<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\CheckScheduleSatisfaction;
use App\Mail\Announcement as AnnouncementMail;
use App\Models\Envelope;
use App\Models\EnvelopeSchedule;
use App\Models\User;
use App\Notifications\Announcement;
use App\Services\Schedules\ScheduleReminderWindow;
use App\Services\Schedules\ScheduleRule;
use App\Settings\NotificationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The daily schedule-notification run (issue #162,
 * docs/scheduled-transactions.md): for every active schedule, announce in
 * the notification center (docs/notifications.md — the envelope owner's
 * bell) an upcoming occurrence whose reminder window has opened (the lead
 * math shared with `schedules:remind`, only for schedules with a
 * reminder) and every occurrence that passed within the 31-day lookback.
 * The announcements are owner-only; payment reminders stay the per-
 * recipient email run of issue #15.
 *
 * Each (schedule, occurrence) is claimed once per kind in
 * `schedule_occurrence_notifications` — the unique index is the claim —
 * and the center row plus the queued heads-up email commit in the same
 * transaction (the `database` queue commits the job row with the claim),
 * so re-runs, overlapping runs and catch-ups never double-announce. A
 * manual transaction recorded within the tolerance of the scheduled
 * amount satisfies the occurrence ({@see CheckScheduleSatisfaction}),
 * which suppresses both kinds: this run never reads transactions, the
 * job is the only writer of the satisfaction state.
 */
class NotifyScheduleOccurrences extends Command
{
    /**
     * State rows older than this are pruned: slack beyond the passed
     * lookback ({@see ScheduleReminderWindow::PASSED_LOOKBACK_DAYS}), so
     * the prune and the announce order within a run never matters.
     */
    private const STATE_RETENTION_DAYS = 45;

    protected $signature = 'schedules:notify';

    protected $description = 'Announce upcoming and passed scheduled transactions in the notification center, once per occurrence';

    public function handle(ScheduleReminderWindow $window): int
    {
        $today = ScheduleRule::parseDate(now()->toDateString());
        $announced = 0;
        $failed = 0;

        $pruned = DB::table('schedule_occurrence_notifications')
            ->where('occurrence_date', '<', $today->subDays(self::STATE_RETENTION_DAYS)->toDateString())
            ->delete();

        EnvelopeSchedule::query()
            ->with('envelope:id,user_id,name')
            ->chunkById(200, function (Collection $schedules) use ($window, $today, &$announced, &$failed): void {
                /** @var Collection<int, EnvelopeSchedule> $schedules */
                foreach ($schedules as $schedule) {
                    try {
                        $announced += $this->notify($schedule, $today, $window);
                    } catch (Throwable $exception) {
                        report($exception);
                        $this->error("Schedule {$schedule->id}: notifications could not be announced (reported; retried on the next run).");
                        $failed++;
                    }
                }
            });

        $this->info("{$announced} schedule announcement(s) written, {$pruned} past state row(s) pruned.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return int the number of announcements written for the schedule
     */
    private function notify(
        EnvelopeSchedule $schedule,
        CarbonImmutable $today,
        ScheduleReminderWindow $window,
    ): int {
        $envelope = $schedule->envelope;

        if ($envelope === null) {
            return 0;
        }

        $announced = 0;

        // Upcoming: only schedules with a reminder have a window (the
        // shared issue-#15 lead math, unchanged).
        $upcoming = $schedule->reminder_days !== null
            ? $window->upcoming($schedule, $today)
            : [];

        // Passed: every schedule, within the daily lookback.
        $passed = $window->passed($schedule, $today);

        foreach ([
            'upcoming_notified_at' => $upcoming,
            'passed_notified_at' => $passed,
        ] as $column => $dates) {
            foreach ($dates as $date) {
                if ($this->announce($schedule, $envelope, $column, $date)) {
                    $announced++;
                }
            }
        }

        return $announced;
    }

    /**
     * Claim (schedule, occurrence, kind) and write the owner's center row
     * plus the queued heads-up in one transaction: a rollback leaves
     * neither behind, and the claim is never re-armed for the same date —
     * an edit moving an occurrence re-arms only the new date.
     */
    private function announce(
        EnvelopeSchedule $schedule,
        Envelope $envelope,
        string $column,
        string $date,
    ): bool {
        return (bool) DB::transaction(function () use ($schedule, $envelope, $column, $date): bool {
            if (! $this->claim($schedule->id, $date, $column)) {
                return false;
            }

            $owner = User::query()->find($envelope->user_id);

            if ($owner === null) {
                // The account is gone — the row cascades with it and there
                // is no bell left to announce to.
                return true;
            }

            $kind = $column === 'upcoming_notified_at' ? 'upcoming' : 'passed';
            $locale = $owner->preferredLocale();
            $locale = $locale !== null && array_key_exists($locale, config('app.available_locales'))
                ? $locale
                : 'en';

            // The center row is always written — the gated half is the
            // email (docs/notifications.md). The payload carries the
            // envelope name and the occurrence date in the owner's locale
            // only: the `data` column is plaintext JSON, so no amount may
            // ever ride along (docs/encryption.md).
            $owner->notify(new Announcement([
                'title' => "notifications.schedules.{$kind}.title",
                'body' => "notifications.schedules.{$kind}.body",
                'params' => [
                    'envelope' => $envelope->name,
                    'date' => ScheduleRule::parseDate($date)
                        ->settings(['locale' => $locale])
                        ->isoFormat('LL'),
                ],
                'action' => [
                    'label' => "notifications.schedules.{$kind}.action",
                    'url' => $kind === 'upcoming' ? '/envelopes' : '/ledger',
                ],
            ]));

            // The heads-up email — gated here at dispatch (verified + the
            // `announcements` toggle) and re-checked at send time
            // (App\Mail\Announcement). Queued in the claim's transaction:
            // the database queue commits the job row with the claim, so a
            // rolled-back run never leaves a sent email behind.
            if ($owner->email_verified_at !== null
                && $owner->wantsNotification(NotificationSettings::ANNOUNCEMENTS)) {
                Mail::queue(new AnnouncementMail($owner->id));
            }

            return true;
        });
    }

    /**
     * Atomic claim of (schedule, occurrence, column): the unique index is
     * the claim. The insert wins when no row exists yet; an existing row —
     * the other kind claimed it first, or the satisfaction job wrote it —
     * adopts the flag, unless satisfaction already handled this
     * occurrence, which suppresses both kinds.
     */
    private function claim(int $scheduleId, string $date, string $column): bool
    {
        if (DB::table('schedule_occurrence_notifications')->insertOrIgnore([
            'schedule_id' => $scheduleId,
            'occurrence_date' => $date,
            $column => now(),
        ]) === 1) {
            return true;
        }

        return DB::table('schedule_occurrence_notifications')
            ->where('schedule_id', $scheduleId)
            ->where('occurrence_date', $date)
            ->whereNull($column)
            ->whereNull('satisfied_at')
            ->update([$column => now()]) === 1;
    }
}
