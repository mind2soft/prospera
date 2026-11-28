<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\ProfileScheduleAmount;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProfileCurrencyMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_currency_selection_does_not_rewrite_amounts(): void
    {
        $owner = User::factory()->create(['locale' => 'fr']);
        $mixed = FinancialProfile::createOwnedBy($owner, 'Mixed');
        $draftOnly = FinancialProfile::createOwnedBy($owner, 'Draft only');
        $empty = FinancialProfile::createDefaultFor($owner);
        $unlocalized = FinancialProfile::createDefaultFor(User::factory()->create(['locale' => null]));

        $tied = $this->budget($mixed, 4, '2026-06-01');
        $winner = $this->budget($mixed, 5, '2026-06-01');
        $older = $this->budget($mixed, 6, '2026-05-01');
        $newerDraft = $this->budget($mixed, 0, null);
        $draft = $this->budget($draftOnly, 0, null);

        $envelope = $owner->envelopes()->create(['name' => 'Rent', 'type' => 'expense']);
        $winner->envelopes()->create(['envelope_id' => $envelope->id, 'amount' => -1000, 'type' => 'fixed']);
        $draft->envelopes()->create(['envelope_id' => $envelope->id, 'amount' => -2000, 'type' => 'fixed']);
        $schedule = $envelope->schedules()->create(['amount' => -12345, 'start_date' => '2026-01-01', 'period' => 'once']);
        $ledger = Ledger::create([
            'profile_id' => $mixed->id, 'name' => '2026', 'start_date' => '2026-01-01',
            'end_date' => '2026-12-31', 'starting_balance' => 500,
        ]);
        $ledger->transactions()->make([
            'envelope_id' => $envelope->id, 'event_at' => '2026-01-01', 'amount' => -123.45,
        ])->forceFill(['schedule_id' => $schedule->id])->save();
        $tables = ['ledgers', 'transactions', 'budget_envelopes', 'envelope_schedules'];
        $snapshot = fn (): array => array_map(
            fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            $tables,
        );
        $before = $snapshot();

        /** @var Migration $scopedMigration */
        $scopedMigration = require database_path('migrations/2026_11_28_000002_add_profile_schedule_amounts.php');
        $scopedMigration->down();
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_11_28_000001_move_currency_to_financial_profiles.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('financial_profiles', 'currency'));
        foreach ([[$tied, 'GBP'], [$winner, 'CAD'], [$older, 'AUD'], [$newerDraft, 'CHF'], [$draft, 'JPY']] as [$budget, $currency]) {
            DB::table('budgets')->where('id', $budget->id)->update(['currency' => $currency]);
        }

        // Newest draft creation date and highest published id alone do not win.
        DB::table('budgets')->where('id', $newerDraft->id)->update(['created_at' => '2026-07-01']);
        $migration->up();
        $scopedMigration->up();

        $this->assertSame('CAD', $mixed->fresh()?->currency);
        $this->assertSame('JPY', $draftOnly->fresh()?->currency);
        $this->assertSame('EUR', $empty->fresh()?->currency);
        $this->assertSame('USD', $unlocalized->fresh()?->currency);
        $this->assertFalse(Schema::hasColumn('budgets', 'currency'));
        $this->assertSame($before, $snapshot());
        $this->assertSame(2, ProfileScheduleAmount::query()->count());
        foreach ([$mixed, $draftOnly] as $referencing) {
            $this->assertEncryptedAmount(ProfileScheduleAmount::class,
                ['schedule_id' => $schedule->id, 'profile_id' => $referencing->id], 'amount', -12345);
        }
    }

    private function budget(FinancialProfile $profile, int $month, ?string $publishedAt): Budget
    {
        return Budget::create([
            'profile_id' => $profile->id,
            'effective_year' => $publishedAt === null ? 0 : 2026,
            'effective_month' => $month,
            'published_at' => $publishedAt,
        ]);
    }
}
