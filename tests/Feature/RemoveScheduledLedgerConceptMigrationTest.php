<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Envelope;
use App\Models\EnvelopeSchedule;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\LedgerPermission;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The scheduled-ledger removal data migration (issue #161,
 * docs/scheduled-transactions.md): auto-recorded rows later than "now" at
 * execution time are deleted **without exception** — pending deletions
 * included — and past rows become manual transactions as if the envelope
 * owner had entered them, carrying the "legacy scheduled record" note.
 * The provenance column leaves with its indexes and FK.
 */
final class RemoveScheduledLedgerConceptMigrationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private FinancialProfile $profile;

    private Envelope $envelope;

    private Ledger $ledger;

    private EnvelopeSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 09:30:00'));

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
        $this->schedule = $this->envelope->schedules()->create([
            'amount' => -12345, 'period' => 'monthly', 'start_date' => '2026-01-01',
            'day_of_month' => 15, 'reminder_days' => 3,
        ]);

        // Rebuild the pre-migration schema: the provenance migration
        // (2026_11_17_000003) added schedule_id and its unique index;
        // the removal migration (2026_12_21_000001) already ran during
        // setup and dropped both. Same shape as its down().
        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignId('schedule_id')->nullable()->constrained('envelope_schedules')->restrictOnDelete();
            $table->unique(['ledger_id', 'schedule_id', 'event_at']);
            $table->index('schedule_id');
        });
    }

    /**
     * A row as the reconciler wrote it: provenance set, no author. Rows
     * go through the model so the encrypted columns use their real
     * format, then carry the provenance the mass-assignment-free model
     * no longer fills.
     */
    private function generatedRow(string $eventAt, int|float $amount, bool $pendingDeletion = false): Transaction
    {
        $transaction = $this->ledger->transactions()->create([
            'user_id' => null,
            'envelope_id' => $this->envelope->id,
            'amount' => $amount,
            'event_at' => $eventAt,
        ]);
        DB::table('transactions')->where('id', $transaction->id)->update([
            'schedule_id' => $this->schedule->id,
        ]);

        if ($pendingDeletion) {
            $transaction->delete();
        }

        // The in-memory model (not fresh()): a soft-deleted row is hidden
        // from the default query, and callers only need its id here.
        return $transaction;
    }

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_21_000001_remove_scheduled_ledger_concept.php');
        $migration->up();
    }

    public function test_future_generated_rows_are_deleted_without_exception(): void
    {
        $future = $this->generatedRow('2026-06-16 00:00:00', -123.45);
        $pending = $this->generatedRow('2026-06-17 00:00:00', -123.45, pendingDeletion: true);

        $this->runMigration();

        // Later than "now" at execution time: gone, pending deletion or
        // not (the query builder bypasses the soft-delete scope).
        $this->assertSame(0, DB::table('transactions')->whereIn('id', [$future->id, $pending->id])->count());
        $this->assertFalse(Schema::hasColumn('transactions', 'schedule_id'));
    }

    public function test_past_generated_rows_become_manual_transactions_of_the_owner(): void
    {
        $past = $this->generatedRow('2026-06-14 00:00:00', -123.45);

        $this->runMigration();

        $converted = Transaction::query()->find($past->id);
        $this->assertNotNull($converted);
        $this->assertSame($this->owner->id, $converted->user_id);
        $this->assertSame('legacy scheduled record', $converted->note);
        // The amount rides over untouched: the row is as if the owner
        // had entered it.
        $this->assertSame(-12345, $converted->amountMinorUnits());
        $this->assertSame('2026-06-14 00:00:00', $converted->event_at->toDateTimeString());
    }

    public function test_a_row_due_exactly_now_is_past_and_converts(): void
    {
        // "Later than now" is strict: a row at the execution instant is
        // not later than it.
        $nowRow = $this->generatedRow('2026-06-15 09:30:00', -123.45);

        $this->runMigration();

        $converted = Transaction::query()->find($nowRow->id);
        $this->assertNotNull($converted);
        $this->assertSame('legacy scheduled record', $converted->note);
    }

    public function test_manual_rows_are_never_touched(): void
    {
        $manual = $this->ledger->transactions()->create([
            'user_id' => $this->owner->id,
            'envelope_id' => $this->envelope->id,
            'amount' => -42.50,
            'event_at' => '2026-06-10 00:00:00',
            'note' => 'groceries',
        ]);
        // A future MANUAL row: the delete targets auto-recorded rows only
        // (schedule_id not null), so this one survives whatever its date.
        $futureManual = $this->ledger->transactions()->create([
            'user_id' => $this->owner->id,
            'envelope_id' => $this->envelope->id,
            'amount' => -99.00,
            'event_at' => '2026-06-20 00:00:00',
            'note' => 'rent',
        ]);

        $this->runMigration();

        $untouched = Transaction::query()->find($manual->id);
        $this->assertNotNull($untouched);
        $this->assertSame($this->owner->id, $untouched->user_id);
        $this->assertSame('groceries', $untouched->note);
        $this->assertSame(-4250, $untouched->amountMinorUnits());

        $survivor = Transaction::query()->find($futureManual->id);
        $this->assertNotNull($survivor);
        $this->assertSame($this->owner->id, $survivor->user_id);
        $this->assertSame('rent', $survivor->note);
        $this->assertSame(-9900, $survivor->amountMinorUnits());
        $this->assertSame('2026-06-20 00:00:00', $survivor->event_at->toDateTimeString());
    }
}
