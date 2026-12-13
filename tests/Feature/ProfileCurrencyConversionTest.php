<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\ContributorTransaction;
use App\Mail\EnvelopeLimitExceeded;
use App\Mail\PaymentReminder;
use App\Models\Budget;
use App\Models\BudgetEnvelope;
use App\Models\Envelope;
use App\Models\EnvelopeSchedule;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\ProfileScheduleAmount;
use App\Models\Transaction;
use App\Models\User;
use App\Security\Amounts\AmountCipher;
use App\Security\Amounts\AmountKeyManager;
use App\Security\Amounts\AmountKeyScope;
use App\Services\Schedules\ProfileScheduleAmounts;
use App\Services\Schedules\ScheduleReconciler;
use App\Support\ProfileCurrencyRevision;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class ProfileCurrencyConversionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private FinancialProfile $profile;

    private Envelope $rent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 10));
        $this->owner = User::factory()->create();
        $this->profile = FinancialProfile::createOwnedBy($this->owner, currency: 'CAD');
        $this->rent = $this->owner->envelopes()->create(['name' => 'Rent', 'type' => 'expense']);
    }

    public function test_converts_every_encrypted_amount_and_reconciles_only_the_target_profile_amount(): void
    {
        Bus::fake();
        $other = FinancialProfile::createOwnedBy($this->owner, 'Other', currency: 'GBP');
        $assignment = $this->assignment($this->profile);
        $otherAssignment = $this->assignment($other);
        $draft = $this->assignment($this->profile, published: false, amount: -50);
        $open = $this->ledger($this->profile);
        $closed = $this->ledger($this->profile, closed: true);
        $otherOpen = $this->ledger($other);
        $pending = $this->transaction($open, -150);
        $pending->delete();
        $manual = $this->transaction($open, -10000);
        $schedule = $this->schedule();
        $closedGenerated = $this->transaction($closed, -150, $schedule);
        $reconciler = app(ScheduleReconciler::class);
        $this->assertSame(1, $reconciler->reconcileLedger($open->id)['inserted']);
        $this->assertSame(1, $reconciler->reconcileLedger($otherOpen->id)['inserted']);
        $template = $schedule->getRawOriginal('amount');

        $this->convert('0.83')->assertOk()->assertJsonPath('profile.currency', 'USD')
            ->assertJsonPath('profile.currency_revision', 1);

        $this->assertEncryptedAmount(BudgetEnvelope::class, ['id' => $assignment->id], 'amount', -83);
        $this->assertEncryptedAmount(BudgetEnvelope::class, ['id' => $draft->id], 'amount', -42);
        $this->assertSame($draft->revision + 1, $draft->fresh()?->revision);
        $this->assertEncryptedAmount(Ledger::class, ['id' => $open->id], 'starting_balance', 42);
        $this->assertEncryptedAmount(Ledger::class, ['id' => $closed->id], 'starting_balance', -42);
        $this->assertEncryptedAmount(Transaction::class, ['id' => $manual->id], 'amount', -83);
        $deleted = Transaction::onlyTrashed()->findOrFail($pending->id);
        $this->assertSame(-125, $deleted->amountMinorUnits());
        $this->assertTrue(AmountCipher::looksEncrypted($deleted->getRawOriginal('amount')));
        $this->assertSame(-125, $closedGenerated->fresh()?->amountMinorUnits());
        $this->assertSame($schedule->id, $closedGenerated->fresh()?->schedule_id);
        $this->assertEncryptedAmount(ProfileScheduleAmount::class,
            ['schedule_id' => $schedule->id, 'profile_id' => $this->profile->id], 'amount', -125);
        $this->assertSame($template, $schedule->fresh()?->getRawOriginal('amount'));
        $this->assertSame(-150, ProfileScheduleAmounts::read($schedule, $other->id));
        $this->assertSame(-100, $otherAssignment->fresh()?->amount);
        $this->assertSame('GBP', $other->fresh()?->currency);

        // Reconcile a future ledger created after the conversion. Provenance
        // and timing are shared; only the amount used in the ledger differs.
        $future = $this->ledger($this->profile);
        $this->assertSame(1, $reconciler->reconcileLedger($future->id)['inserted']);
        $this->assertSame(-125, $future->transactions()->sole()->amountMinorUnits());
        $this->assertSame(-150, $otherOpen->transactions()->sole()->amountMinorUnits());
        $this->assertSame(0, $reconciler->reconcileLedger($open->id)['updated']);

        // Profile key maintenance must include the new encrypted column.
        $keys = app(AmountKeyManager::class);
        $keys->rotate($this->profile->id, AmountKeyScope::Profile);
        $keys->prune($this->profile->id, now()->addDay(), AmountKeyScope::Profile);
        $this->assertSame(-125, ProfileScheduleAmounts::read($schedule, $this->profile->id));
    }

    public function test_schedule_reads_and_amount_edits_are_scoped_after_conversion(): void
    {
        Bus::fake();
        $other = FinancialProfile::createOwnedBy($this->owner, 'Other');
        $this->assignment($this->profile);
        $this->assignment($other);
        $schedule = $this->schedule();
        $url = "/data/envelopes/{$this->rent->id}/schedules";
        $this->convert('2')->assertOk();

        $this->getJson("{$url}?profile={$this->profile->id}")->assertStatus(428);
        $this->getJson("{$url}?profile={$other->id}")->assertOk()->assertJsonPath('schedules.0.amount', -150);
        $this->patchJson("{$url}/{$schedule->id}", ['profile' => $this->profile->id, 'amount' => 900])->assertStatus(428);
        $this->patchJson("{$url}/{$schedule->id}", ['amount' => 900])->assertStatus(428);
        $this->withHeader(ProfileCurrencyRevision::HEADER, "{$this->profile->id}:1")
            ->getJson("{$url}?profile={$this->profile->id}")->assertOk()->assertJsonPath('schedules.0.amount', -300);
        $this
            ->patchJson("{$url}/{$schedule->id}", ['profile' => $this->profile->id, 'amount' => 600, 'start_date' => '2026-10-20'])
            ->assertOk()->assertJsonPath('schedule.amount', -600)->assertJsonPath('schedule.start_date', '2026-10-20');
        $this->getJson("{$url}?profile={$other->id}")->assertOk()->assertJsonPath('schedules.0.amount', -150);
        $this->assertSame(-150, $schedule->fresh()?->amount);
    }

    public function test_stale_reports_are_rejected_before_fetching_new_amounts_under_old_labels(): void
    {
        $assignment = $this->assignment($this->profile);
        $ledger = $this->ledger($this->profile);
        $this->transaction($ledger, -3000);
        $report = "/data/ledgers/{$ledger->id}/transactions?from_date=2026-10-01&to_date=2026-10-31";
        $budgets = "/data/budgets/{$assignment->budget_id}";
        $ledgers = "/data/ledgers?profile_id={$this->profile->id}";
        $this->actingAs($this->owner)->getJson($report)->assertOk()
            ->assertJsonPath('transactions.0.amount', -30)->assertJsonPath('transactions.0.remaining_allocated', -70);
        $this->convert('2')->assertOk();

        $this->withHeader(ProfileCurrencyRevision::HEADER, "{$this->profile->id}:0");
        foreach ([$report, $budgets, $ledgers] as $url) {
            $this->getJson($url)->assertStatus(428)->assertJsonPath('code', 'profile_currency_changed');
        }

        $this->withHeader(ProfileCurrencyRevision::HEADER, "{$this->profile->id}:1")
            ->getJson($report)->assertOk()
            ->assertJsonPath('transactions.0.amount', -60)->assertJsonPath('transactions.0.remaining_allocated', -140);
    }

    public function test_schema_rollback_refuses_to_discard_scoped_amounts(): void
    {
        $schedule = $this->schedule();
        ProfileScheduleAmounts::write($schedule, $this->profile->id, -157);
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_11_28_000002_add_profile_schedule_amounts.php');

        try {
            $migration->down();
            $this->fail('The shared template cannot represent the scoped amount.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('differs from its shared template', $error->getMessage());
        }
        $this->assertSame(-157, ProfileScheduleAmounts::read($schedule, $this->profile->id));

        $this->convert('2')->assertOk();
        $this->expectExceptionMessage('Cannot roll back profile schedule amounts after currency conversion.');
        $migration->down();
    }

    public function test_queued_mail_reads_converted_amounts_and_currency_before_display(): void
    {
        $assignment = $this->assignment($this->profile, amount: -10);
        $ledger = $this->ledger($this->profile);
        $transaction = $this->transaction($ledger, -5000);
        $schedule = $this->schedule();
        $contribution = new ContributorTransaction($transaction->id, $ledger->id);
        $limit = new EnvelopeLimitExceeded($assignment->budget_id, $this->rent->id, $ledger->id, $this->owner->id);
        $reminder = new PaymentReminder($schedule->id, $schedule->start_date, $this->owner->id);

        $this->convert('0.50', 'EUR')->assertOk();
        $this->assertSame(Number::currency(25, 'EUR', 'en', precision: 2), $contribution->content()->with['amountLabel']);
        $this->assertSame(Number::currency(5, 'EUR', 'en', precision: 2), $limit->content()->with['allocatedLabel']);
        $this->assertSame(Number::currency(20, 'EUR', 'en', precision: 2), $limit->content()->with['overLabel']);
        $this->assertSame(Number::currency(0.75, 'EUR', 'en', precision: 2), $reminder->content()->with['amountLabel']);
    }

    public function test_a_stale_writer_cannot_submit_amounts_after_conversion_or_replay_conversion(): void
    {
        $draft = $this->assignment($this->profile, published: false);
        $ledger = $this->ledger($this->profile);
        $this->convert('1')->assertOk();

        $budgetUrl = "/data/budgets/{$draft->budget_id}/envelopes/{$this->rent->id}";
        $ledgerUrl = "/data/ledgers/{$ledger->id}/transactions";
        $allocation = ['amount' => 50, 'expected_revision' => $draft->revision + 1];
        $entry = ['amount' => '99.99', 'envelope_id' => $this->rent->id, 'event_at' => '2026-10-19'];
        $this->withHeader(ProfileCurrencyRevision::HEADER, "{$this->profile->id}:0")
            ->patchJson($budgetUrl, $allocation)->assertStatus(428);
        $this->postJson($ledgerUrl, $entry)->assertStatus(428);
        $this->convert('1', 'EUR')->assertConflict();

        $this->withHeader(ProfileCurrencyRevision::HEADER, "{$this->profile->id}:1")
            ->patchJson($budgetUrl, $allocation)->assertOk();
        $this->postJson($ledgerUrl, $entry)->assertCreated();
        $this->assertSame(-50, $draft->fresh()?->amount);
        $this->assertSame(-9999, $ledger->transactions()->sole()->amountMinorUnits());
    }

    public function test_conversion_is_owner_only_and_checks_authorization_before_validation(): void
    {
        $member = User::factory()->create();
        $stranger = User::factory()->create();
        $this->profile->members()->attach($member->id, ['is_owner' => false]);
        $this->actingAs($member)->postJson($this->url())->assertForbidden();
        $this->actingAs($stranger)->postJson($this->url())->assertNotFound();
        $this->actingAs($this->owner)->postJson($this->url(), [
            'currency' => 'USD', 'rate' => '1', 'currency_revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->convert('1', 'BTC')->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertSame('CAD', $this->profile->fresh()?->currency);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidRates(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'negative' => ['-0.83'];
        yield 'nonfinite' => ['Infinity'];
        yield 'scientific notation' => ['5e-4'];
        yield 'floating point JSON' => [0.83];
        yield 'excess precision' => ['0.00000000000000000001'];
    }

    #[DataProvider('invalidRates')]
    public function test_rejects_invalid_rates(mixed $rate): void
    {
        $this->convert($rate)->assertUnprocessable()->assertJsonValidationErrors('rate');
        $this->assertSame('CAD', $this->profile->fresh()?->currency);
    }

    public function test_overflow_or_corrupt_ciphertext_rolls_back_prior_updates_byte_for_byte(): void
    {
        $first = $this->ledger($this->profile);
        $assignment = $this->assignment($this->profile);
        $tooLarge = $this->transaction($first, -99999999999);
        $balance = $first->getRawOriginal('starting_balance');
        $allocation = $assignment->getRawOriginal('amount');

        $this->convert('1.000000000006')->assertUnprocessable()->assertJsonValidationErrors('rate');
        $this->assertSame($balance, $first->fresh()?->getRawOriginal('starting_balance'));
        $this->assertSame($allocation, $assignment->fresh()?->getRawOriginal('amount'));
        $this->assertSame('CAD', $this->profile->fresh()?->currency);

        // Deliberate storage corruption bypasses the model only in this test.
        DB::table('transactions')->where('id', $tooLarge->id)->update(['amount' => 'corrupt']);
        $this->convert('0.83')->assertStatus(500);
        $this->assertSame($balance, $first->fresh()?->getRawOriginal('starting_balance'));
        $this->assertSame($allocation, $assignment->fresh()?->getRawOriginal('amount'));
        $this->assertSame($assignment->revision, $assignment->fresh()?->revision);
        $this->assertSame('CAD', $this->profile->fresh()?->currency);
        $this->assertSame(0, $this->profile->fresh()?->currency_revision);
    }

    private function url(): string
    {
        return "/data/profiles/{$this->profile->id}/currency";
    }

    private function convert(mixed $rate, string $currency = 'USD'): TestResponse
    {
        return $this->actingAs($this->owner)->postJson($this->url(), [
            'currency' => $currency, 'rate' => $rate, 'confirmed' => true, 'currency_revision' => 0,
        ]);
    }

    private function assignment(FinancialProfile $profile, bool $published = true, int $amount = -100): BudgetEnvelope
    {
        $budget = Budget::create([
            'profile_id' => $profile->id, 'effective_year' => $published ? 2026 : 0,
            'effective_month' => $published ? 10 : 0, 'published_at' => $published ? now() : null,
        ]);
        $budget->permissions()->create(['user_id' => $this->owner->id, 'permission' => 'owner']);

        return $budget->envelopes()->create(['envelope_id' => $this->rent->id, 'type' => 'fixed', 'amount' => $amount])->refresh();
    }

    private function ledger(FinancialProfile $profile, bool $closed = false): Ledger
    {
        $ledger = Ledger::create([
            'profile_id' => $profile->id, 'name' => 'Ledger', 'start_date' => '2026-10-01',
            'end_date' => '2026-10-31', 'starting_balance' => $closed ? -50 : 50, 'closed_at' => $closed ? now() : null,
        ]);
        $ledger->permissions()->create(['user_id' => $this->owner->id, 'permission' => 'owner']);

        return $ledger;
    }

    private function transaction(Ledger $ledger, int $minor, ?EnvelopeSchedule $schedule = null): Transaction
    {
        $transaction = $ledger->transactions()->make([
            'envelope_id' => $this->rent->id, 'user_id' => $this->owner->id, 'event_at' => '2026-10-15',
        ])->forceFill(['schedule_id' => $schedule?->id]);
        $transaction->setAmountMinorUnits($minor)->save();

        return $transaction;
    }

    private function schedule(): EnvelopeSchedule
    {
        return $this->rent->schedules()->create(['amount' => -150, 'period' => 'once', 'start_date' => '2026-10-18']);
    }
}
