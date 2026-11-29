<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\DashboardOverview;
use App\Models\Envelope;
use App\Models\EnvelopePermission;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\CountsQueries;
use Tests\TestCase;

final class DashboardOverviewTest extends TestCase
{
    use CountsQueries;
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private FinancialProfile $profile;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(20, 0));
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->profile = FinancialProfile::createOwnedBy($this->owner, 'Household', currency: 'CAD');
        $this->profile->members()->attach($this->member->id, ['is_owner' => false]);
        $this->url = "/api/dashboard/{$this->profile->id}";
    }

    public function test_seed_is_personal_and_empty_layout_is_not_reseeded(): void
    {
        $shared = $this->envelope('Shared groceries');
        $private = $this->envelope('Private savings', 'revenue');
        $this->grant($shared);

        $initial = $this->actingAs($this->member)->getJson($this->url.'/layout')->assertOk()
            ->assertJsonPath('period', '1m')->assertJsonPath('revision', 1)->assertJsonCount(5, 'widgets')
            ->assertJsonPath('widgets.0.view_type', 'income')->assertJsonPath('widgets.1.view_type', 'expenses')
            ->assertJsonPath('widgets.2.view_type', 'net')->assertJsonPath('widgets.3.type', 'cash_flow')
            ->assertJsonPath('widgets.4.type', 'spending_breakdown')
            ->assertJsonPath('widgets.0.selection', [])
            ->assertJsonPath('widgets.1.selection.0.envelope_id', $shared->id)->json();

        $this->getJson($this->url.'/layout')->assertExactJson($initial);
        $this->save([], '1w')->assertOk()->assertJsonPath('revision', 2);
        $this->save([$this->widget([$shared])], '1m')->assertConflict()->assertJsonPath('revision', 2);
        $this->getJson($this->url.'/layout')->assertExactJson(['layout_id' => $initial['layout_id'], 'revision' => 2, 'period' => '1w', 'widgets' => []]);
        $this->batch('1w', 2)->assertOk()->assertJsonCount(0, 'widgets');

        $other = FinancialProfile::createOwnedBy($this->member, 'Other');
        $this->getJson("/api/dashboard/{$other->id}/layout")->assertOk()->assertJsonPath('period', '1m')->assertJsonCount(5, 'widgets');
        $this->actingAs($this->owner)->getJson($this->url.'/layout')->assertOk()
            ->assertJsonPath('revision', 1)->assertJsonPath('widgets.0.selection.0.envelope_id', $private->id);
    }

    public function test_scope_and_revision_are_required_before_returning_amounts(): void
    {
        $this->getJson($this->url.'/layout')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->getJson($this->url.'/layout')->assertNotFound();
        $this->save([])->assertNotFound();
        $this->batch('1m', 1)->assertNotFound();
        $this->assertDatabaseCount('dashboard_overviews', 0);

        $this->actingAs($this->owner);
        $this->batch('1m', 1, 'Nowhere/Land')->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->batch('3m', 1)->assertConflict()->assertJsonPath('period', '1m');
        $this->getJson($this->url.'/data?period=1m')->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->putJson($this->url.'/layout', ['expected_revision' => 1, 'widgets' => []])->assertUnprocessable()->assertJsonValidationErrors('period');
    }

    public function test_cutover_rejects_legacy_clients_and_drops_only_retired_layout_tables(): void
    {
        $this->assertFalse(Schema::hasTable('dashboard_widgets'));
        $this->assertFalse(Schema::hasTable('dashboard_layouts'));

        $this->actingAs($this->owner);
        $this->getJson($this->url.'/widgets')->assertNotFound();
        $this->putJson($this->url.'/widgets', ['expected_revision' => 1, 'widgets' => []])->assertNotFound();
        $this->getJson($this->url.'/layout')->assertOk()->assertJsonCount(5, 'widgets');
    }

    public function test_a_stale_tab_cannot_read_or_write_another_members_layout(): void
    {
        // Both users can access this profile, but the tab expects the owner
        // while the session cookie authenticates the other member.
        $this->actingAs($this->member)->withHeader('X-Prospera-Dashboard-User', (string) $this->owner->id);
        $this->getJson($this->url.'/layout')->assertUnauthorized();
        $this->save([])->assertUnauthorized();
        $this->batch('1m', 1)->assertUnauthorized();
        $this->getJson('/api/envelopes')->assertUnauthorized();
        $this->assertDatabaseCount('dashboard_overviews', 0);
        $this->withHeader('X-Prospera-Dashboard-User', (string) $this->member->id)
            ->getJson($this->url.'/layout')->assertOk();
    }

    public function test_upgrade_keeps_existing_overviews_and_financial_rows_byte_for_byte(): void
    {
        $envelope = $this->envelope('Groceries');
        $this->grant($envelope);
        $this->budget($envelope, -250, 11, true);
        $schedule = $envelope->schedules()->create([
            'amount' => -925, 'period' => 'monthly', 'start_date' => '2026-01-01', 'day_of_month' => 10,
        ]);
        $ledger = $this->ledger($this->profile, '2026-01-01', '2026-12-31');
        $ledger->transactions()->make([
            'user_id' => $this->owner->id, 'envelope_id' => $envelope->id, 'amount' => -9.25, 'event_at' => '2026-11-10',
        ])->forceFill(['schedule_id' => $schedule->id])->save();
        $this->actingAs($this->owner)->getJson($this->url.'/layout')->assertOk();
        $saved = $this->save([], '6m')->assertOk()->json();

        $migration = require database_path('migrations/2026_11_28_000004_drop_legacy_dashboard_layouts.php');
        $migration->down();
        $owner = ['user_id' => $this->owner->id, 'financial_profile_id' => $this->profile->id];
        DB::table('dashboard_layouts')->insert($owner + ['revision' => 42]);
        DB::table('dashboard_widgets')->insert($owner + [
            'type' => 'radial', 'title' => 'Legacy title', 'view_type' => 'pie', 'column_width' => 1,
            'period_type' => 'months', 'period_range' => 1, 'selection' => '[]', 'sort_order' => 0,
        ]);

        $tables = ['financial_profiles', 'financial_profile_user', 'envelopes', 'envelope_permissions', 'envelope_schedules', 'budgets', 'budget_envelopes', 'ledgers', 'transactions', 'dashboard_overviews'];
        $snapshot = static fn (string $table): array => DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all();
        $before = array_map($snapshot, $tables);
        $migration->up();

        $this->assertSame($before, array_map($snapshot, $tables));
        $this->assertFalse(Schema::hasTable('dashboard_widgets'));
        $this->assertFalse(Schema::hasTable('dashboard_layouts'));
        $this->getJson($this->url.'/layout')->assertExactJson($saved);
    }

    public function test_local_calendar_all_ledgers_and_signed_minor_totals_without_a_budget(): void
    {
        $income = $this->envelope('Income', 'revenue');
        $expense = $this->envelope('Spending');
        // Closed ledger outside the data date: its dates never filter actuals.
        $ledger = $this->ledger($this->profile, '2026-10-01', '2026-10-31', true);
        $open = $this->ledger($this->profile, '2026-11-10', '2026-11-11');
        $other = $this->ledger(FinancialProfile::createOwnedBy($this->owner, 'Business'), '2026-11-01', '2026-11-30');
        $this->record($ledger, $expense, -12.34, '2026-11-11');
        $this->record($open, $expense, -0.01, '2026-11-11');
        $schedule = $expense->schedules()->create([
            'amount' => -250, 'period' => 'monthly', 'start_date' => '2026-01-01', 'day_of_month' => 11,
        ]);
        $open->transactions()->make([
            'user_id' => $this->owner->id, 'envelope_id' => $expense->id, 'amount' => -2.50, 'event_at' => '2026-11-11',
        ])->forceFill(['schedule_id' => $schedule->id])->save();
        $this->record($open, $income, 45.67, '2026-11-11');
        $this->record($open, $expense, -1, '2026-11-10');
        $this->record($open, $expense, -99, '2026-11-12');
        $this->record($other, $expense, -99, '2026-11-11');
        $this->record($open, $expense, -99, '2026-11-11')->delete();

        $this->actingAs($this->owner);
        $ids = array_column($this->save([
            $this->widget([$income, $expense], 'cash_flow', 'line'),
            $this->widget([$income, $expense], 'summary', 'net'),
            $this->widget([$expense], overlay: true),
        ], '1d')->assertOk()->json('widgets'), 'id');
        $result = $this->batch('1d', 2, 'Pacific/Auckland')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('currency', 'CAD')->assertJsonPath('resolution', 'day')
            ->assertJsonPath('from', '2026-11-11')->assertJsonPath('to', '2026-11-11')
            ->assertJsonPath('ledger_boundaries', ['starts' => [], 'ends' => ['2026-11-11']]);

        foreach (array_slice($ids, 0, 2) as $id) {
            $result->assertJsonPath("widgets.{$id}.envelopes.0.amounts_minor", ['4567'])
                ->assertJsonPath("widgets.{$id}.envelopes.1.amounts_minor", ['-1485']);
        }
        $result->assertJsonPath("widgets.{$ids[2]}.envelopes.0.amounts_minor", ['-1485'])
            ->assertJsonMissingPath("widgets.{$ids[2]}.envelopes.0.allocation_minor");
        $this->batch('1d', 2, 'UTC')->assertOk()->assertJsonPath("widgets.{$ids[2]}.envelopes.0.amounts_minor", ['-100']);
    }

    public function test_restriction_redacts_the_whole_widget_and_skips_its_exclusive_transactions(): void
    {
        $revoked = $this->envelope('Confidential merchant');
        $other = $this->envelope('Other visible envelope');
        $ordinary = $this->envelope('Shared utilities');
        $grant = $this->grant($revoked);
        $this->grant($other);
        $this->grant($ordinary);
        $ledger = $this->ledger($this->profile, '2026-11-01', '2026-11-30');
        $bad = [$this->record($ledger, $revoked, -25), $this->record($ledger, $other, -10)];
        $this->record($ledger, $ordinary, -1.23);

        $this->actingAs($this->member);
        $private = $this->widget([], overlay: true);
        $private['title'] = 'Confidential title';
        $private['selection'] = [['kind' => 'group', 'name' => 'Confidential group', 'envelope_ids' => [$revoked->id, $other->id]]];
        $ids = array_column($this->save([$private, $this->widget([$ordinary])], '1d')->assertOk()->json('widgets'), 'id');
        $this->batch('1d', 2)->assertOk()->assertJsonPath("widgets.{$ids[0]}.status", 'available');

        $grant->delete();
        // Decrypting any amount needed only by the restricted widget would fail.
        DB::table('transactions')->whereIn('id', array_map(fn (Transaction $row): int => $row->id, $bad))->update(['amount' => 'corrupt']);

        $this->getJson($this->url.'/layout')->assertOk()
            ->assertJsonPath('widgets.0', ['id' => $ids[0], 'column_width' => 2, 'status' => 'restricted']);
        $this->batch('1d', 2)->assertOk()->assertJsonPath("widgets.{$ids[0]}", ['status' => 'restricted'])
            ->assertJsonPath("widgets.{$ids[1]}.envelopes.0.amounts_minor", ['-123'])
            ->assertDontSee('Confidential')->assertDontSee('Other visible envelope');

        $this->save([['id' => $ids[1]], ['id' => $ids[0]]], '1w', 2)->assertOk()
            ->assertJsonPath('widgets.1.status', 'restricted')->assertJsonPath('revision', 3);
        $this->batch('1d', 2)->assertConflict()->assertJsonPath('revision', 3);
        $this->save([['id' => $ids[1]]], '1w', 3)->assertOk()->assertJsonCount(1, 'widgets');
    }

    public function test_batch_deduplicates_an_overlapping_widget_scan_and_only_returns_opt_in_published_allocations(): void
    {
        $expense = $this->envelope('Spending');
        $draftOnly = $this->envelope('Draft only');
        $ledger = $this->ledger($this->profile, '2026-11-01', '2026-11-30');
        foreach (range(1, 503) as $i) {
            $this->record($ledger, $expense, -0.01);
        }
        $this->budget($expense, -7000, 11, true);
        $this->budget($expense, -999, 10, false);
        $this->budget($draftOnly, -999, 10, false);
        $this->budget($expense, -999, 10, true, 2025);

        $this->actingAs($this->owner);
        $widgets = array_fill(0, 20, $this->widget([$expense, $draftOnly], overlay: true));
        $widgets[0]['budget_overlay'] = false;
        $ids = array_column($this->save($widgets, '1y')->assertOk()->json('widgets'), 'id');

        $queries = $this->queriesDuring(function () use ($ids): void {
            $this->batch('1y', 2)->assertOk()->assertJsonCount(20, 'widgets')->assertJsonCount(13, 'buckets')
                ->assertJsonPath('resolution', 'month')
                ->assertJsonMissingPath("widgets.{$ids[0]}.envelopes.0.allocation_minor")
                ->assertJsonPath("widgets.{$ids[19]}.envelopes.0.allocation_minor", '-700000')
                ->assertJsonMissingPath("widgets.{$ids[19]}.envelopes.1.allocation_minor")
                ->assertJsonCount(13, "widgets.{$ids[19]}.envelopes.0.amounts_minor")
                ->assertJsonPath("widgets.{$ids[19]}.envelopes.0.amounts_minor.12", '-503');
        });
        $this->assertCount(2, array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "transactions"')));
    }

    public function test_rejects_duplicate_mixed_direction_foreign_ids_and_old_widget_shapes(): void
    {
        $expense = $this->envelope('Expense');
        $income = $this->envelope('Income', 'revenue');
        $this->actingAs($this->owner);
        $original = $this->getJson($this->url.'/layout')->assertOk()->json();
        $group = $this->widget([], 'envelope_trend', 'line');
        $group['selection'] = [['kind' => 'group', 'name' => 'Mixed', 'envelope_ids' => [$expense->id, $income->id]]];
        $this->save([$group])->assertUnprocessable()->assertJsonValidationErrors('widgets.0.selection');
        $this->save([$this->widget([$expense, $expense])])->assertUnprocessable()->assertJsonValidationErrors('widgets.0.selection');
        $old = $this->widget([$expense]);
        $old['period'] = ['type' => 'days', 'range' => 1];
        $this->save([$old])->assertUnprocessable()->assertJsonValidationErrors('widgets.0');
        $id = $original['widgets'][0]['id'];
        $this->save([['id' => $id], ['id' => $id]])->assertUnprocessable();
        $this->getJson($this->url.'/layout')->assertExactJson($original);
        $this->actingAs($this->member)->save([['id' => $id]])->assertUnprocessable();
        $this->save([$this->widget([$expense])])->assertUnprocessable();
    }

    public function test_membership_exit_removes_only_that_members_new_layout(): void
    {
        $this->actingAs($this->owner)->getJson($this->url.'/layout')->assertOk();
        $this->actingAs($this->member)->getJson($this->url.'/layout')->assertOk();
        $this->profile->removeMember($this->member);

        $this->getJson($this->url.'/layout')->assertNotFound();
        $this->assertFalse(DashboardOverview::forUserAndProfile($this->member->id, $this->profile->id)->exists());
        $this->assertTrue(DashboardOverview::forUserAndProfile($this->owner->id, $this->profile->id)->exists());
    }

    public function test_rejoining_creates_a_new_layout_instance_and_rejects_the_old_tab_even_with_equal_revisions(): void
    {
        $this->actingAs($this->member);
        $oldId = $this->getJson($this->url.'/layout')->assertOk()->assertJsonPath('revision', 1)->json('layout_id');
        $this->profile->removeMember($this->member);
        $this->profile->members()->attach($this->member->id, ['is_owner' => false]);
        $newId = $this->getJson($this->url.'/layout')->assertOk()->assertJsonPath('revision', 1)->json('layout_id');
        $this->assertGreaterThan($oldId, $newId);

        $this->putJson($this->url.'/layout', ['layout_id' => $oldId, 'expected_revision' => 1, 'period' => '1y', 'widgets' => []])
            ->assertConflict()->assertJsonPath('layout_id', $newId)->assertJsonPath('period', '1m');
        $this->getJson($this->url."/data?layout_id={$oldId}&revision=1&period=1m&timezone=UTC")
            ->assertConflict()->assertJsonPath('layout_id', $newId);
        $this->getJson($this->url."/data?layout_id={$newId}&revision=1&period=1m&timezone=UTC")
            ->assertOk()->assertJsonPath('layout_id', $newId)->assertJsonCount(5, 'widgets');
    }

    private function envelope(string $name, string $type = 'expense'): Envelope
    {
        return $this->owner->envelopes()->create(['name' => $name, 'type' => $type, 'color' => '#ef4444']);
    }

    private function grant(Envelope $envelope): EnvelopePermission
    {
        return $envelope->permissions()->create(['user_id' => $this->member->id, 'permission' => 'viewer']);
    }

    private function ledger(FinancialProfile $profile, string $start, string $end, bool $closed = false): Ledger
    {
        return Ledger::create([
            'profile_id' => $profile->id, 'name' => 'Ledger', 'start_date' => $start, 'end_date' => $end,
            'starting_balance' => 0, 'closed_at' => $closed ? now() : null,
        ]);
    }

    private function record(Ledger $ledger, Envelope $envelope, int|float $amount, string $date = '2026-11-10'): Transaction
    {
        return $ledger->transactions()->create(['user_id' => $this->owner->id, 'envelope_id' => $envelope->id, 'amount' => $amount, 'event_at' => $date]);
    }

    private function budget(Envelope $envelope, int $amount, int $month, bool $published, int $year = 2026): void
    {
        Budget::create([
            'profile_id' => $this->profile->id, 'effective_year' => $year, 'effective_month' => $month,
            'published_at' => $published ? now() : null,
        ])->envelopes()->create(['envelope_id' => $envelope->id, 'amount' => $amount, 'type' => 'fixed']);
    }

    /** @param list<Envelope> $envelopes */
    private function widget(array $envelopes, string $type = 'spending_breakdown', string $view = 'bar', bool $overlay = false): array
    {
        return [
            'type' => $type, 'view_type' => $view, 'column_width' => 2, 'title' => null, 'budget_overlay' => $overlay,
            'selection' => array_map(fn (Envelope $envelope): array => ['kind' => 'envelope', 'envelope_id' => $envelope->id], $envelopes),
        ];
    }

    private function save(array $widgets, string $period = '1m', int $revision = 1): TestResponse
    {
        return $this->putJson($this->url.'/layout', ['expected_revision' => $revision, 'period' => $period, 'widgets' => $widgets]);
    }

    private function batch(string $period, int $revision, string $timezone = 'UTC'): TestResponse
    {
        return $this->getJson($this->url.'/data?'.http_build_query(compact('period', 'revision', 'timezone')));
    }
}
