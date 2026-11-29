<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DashboardOverview;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PostgresDashboardOverviewPermissionTest extends TestCase
{
    private ?string $schema = null;

    private string $defaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->defaultConnection = DB::getDefaultConnection();
        $connection = DB::connection();
        $database = getenv('DB_DATABASE');
        if ($connection->getDriverName() !== 'pgsql' || ! is_string($database)
            || ! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*_(?:ci|test|testing)\z/', $database)
            || $connection->getDatabaseName() !== $database) {
            $this->markTestSkipped('This test needs an explicitly configured disposable PostgreSQL database.');
        }

        // Fixtures must commit for the competing connection to see them.
        // Migrate only a fresh private schema instead of running migrate:fresh
        // or rolling back any migration in the default schema.
        $schema = 'prospera_overview_'.bin2hex(random_bytes(8));
        config(['database.connections.overview_testing' => array_replace($connection->getConfig(), [
            'name' => 'overview_testing',
            'search_path' => $schema,
        ])]);
        DB::setDefaultConnection('overview_testing');
        DB::statement('CREATE SCHEMA "'.$schema.'"');
        $this->schema = $schema;
        $this->assertSame($schema, (new User)->getConnection()->scalar('SELECT current_schema()'));
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->schema !== null) {
                DB::connection('overview_testing')->statement('DROP SCHEMA "'.$this->schema.'" CASCADE');
                DB::purge('overview_testing');
            }

            if (isset($this->defaultConnection)) {
                DB::setDefaultConnection($this->defaultConnection);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_an_envelope_revocation_cannot_commit_between_authorization_and_the_scan(): void
    {
        $primary = DB::connection();
        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(12, 0));
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $profile = FinancialProfile::createOwnedBy($owner);
        $profile->members()->attach($member->id, ['is_owner' => false]);
        $envelope = $owner->envelopes()->create(['name' => 'Spending', 'type' => 'expense']);
        $grant = $envelope->permissions()->create(['user_id' => $member->id, 'permission' => 'viewer']);
        $today = now()->toDateString();
        $ledger = Ledger::create([
            'profile_id' => $profile->id, 'name' => 'Ledger', 'start_date' => $today, 'end_date' => $today, 'starting_balance' => 0,
        ]);
        $ledger->transactions()->create([
            'user_id' => $owner->id, 'envelope_id' => $envelope->id, 'amount' => -1, 'event_at' => $today,
        ]);

        $url = "/api/dashboard/{$profile->id}";
        $widget = $this->actingAs($member)->getJson($url.'/layout')->assertOk()->json('widgets.1.id');
        $data = $url.'/data?period=1m&revision=1&timezone=UTC';

        config(['database.connections.overview_competing' => array_replace($primary->getConfig(), ['name' => 'overview_competing'])]);
        $other = DB::connection('overview_competing');
        $revoke = function () use ($other, $envelope, $grant): void {
            $other->transaction(function () use ($other, $envelope, $grant): void {
                // Same exclusive root as ResourcePermissionService, with
                // NOWAIT to make the barrier deterministic and non-blocking.
                $other->selectOne('SELECT id FROM envelopes WHERE id = ? FOR UPDATE NOWAIT', [$envelope->id]);
                $other->table('envelope_permissions')->where('id', $grant->id)->delete();
            });
        };

        $attempted = false;
        $primary->beforeExecuting(function (string $query) use (&$attempted, $revoke): void {
            // The first chunk is about to start, after entitlement resolution.
            if ($attempted || ! str_contains($query, 'from "transactions"')) {
                return;
            }

            $attempted = true;

            try {
                $revoke();
                $this->fail('Revocation committed before the authorized scan completed.');
            } catch (QueryException $error) {
                $this->assertSame('55P03', (string) $error->getCode()); // lock_not_available
            }
        });

        try {
            $this->getJson($data)->assertOk()->assertJsonPath("widgets.{$widget}.envelopes.0.amounts_minor.29", '-100');
            $this->assertTrue($attempted);
            $revoke();
            $this->getJson($data)->assertOk()->assertJsonPath("widgets.{$widget}", ['status' => 'restricted']);
        } finally {
            DB::purge('overview_competing');
        }
    }

    public function test_a_losing_first_seed_reads_the_winners_layout_and_writes_lock_its_revision(): void
    {
        $owner = User::factory()->create();
        $profile = FinancialProfile::createOwnedBy($owner);
        $url = "/api/dashboard/{$profile->id}/layout";
        $primary = DB::connection();
        config(['database.connections.overview_competing' => array_replace($primary->getConfig(), ['name' => 'overview_competing'])]);
        $other = DB::connection('overview_competing');
        $seedRaced = false;
        $writeRaced = false;

        $primary->beforeExecuting(function (string $query) use ($other, $owner, $profile, &$seedRaced, &$writeRaced): void {
            // The primary already observed no row. Have the other session
            // insert and commit right before the primary's competing seed.
            if (! $seedRaced && str_starts_with($query, 'insert into "dashboard_overviews"')) {
                $seedRaced = true;
                $other->table('dashboard_overviews')->insert([
                    'user_id' => $owner->id, 'financial_profile_id' => $profile->id,
                    'revision' => 1, 'period' => '3m', 'widgets' => '[]',
                ]);
            }

            if (! $writeRaced && str_starts_with($query, 'update "dashboard_overviews"')) {
                $writeRaced = true;
                try {
                    $other->selectOne('SELECT id FROM dashboard_overviews WHERE user_id = ? AND financial_profile_id = ? FOR UPDATE NOWAIT', [$owner->id, $profile->id]);
                    $this->fail('A competing write could lock the revision while the first save was in progress.');
                } catch (QueryException $error) {
                    $this->assertSame('55P03', (string) $error->getCode());
                }
            }
        });

        try {
            $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('revision', 1)->assertJsonPath('period', '3m')->assertJsonPath('widgets', []);
            $this->assertTrue($seedRaced);
            $this->assertSame(1, DashboardOverview::forUserAndProfile($owner->id, $profile->id)->count());
            $this->putJson($url, ['expected_revision' => 1, 'period' => '1d', 'widgets' => []])->assertOk()->assertJsonPath('revision', 2);
            $this->assertTrue($writeRaced);
            $this->putJson($url, ['expected_revision' => 1, 'period' => '1y', 'widgets' => []])->assertConflict()->assertJsonPath('period', '1d');
        } finally {
            DB::purge('overview_competing');
        }
    }
}
