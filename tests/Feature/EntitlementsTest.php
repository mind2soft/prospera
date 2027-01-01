<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The entitlement layer (issue #148): User::hasEntitlement() keyed off the
 * config/tiers.php catalog, and the operator-only grant/revoke commands.
 *
 * The matrix the public API gate relies on has four states — no grant
 * (free tier), active grant, revoked grant, expired grant — each checked
 * against `api.access`, the one entitlement the open tier carries.
 */
class EntitlementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_without_grants_holds_no_entitlement(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($user->hasEntitlement('api.access'));
    }

    public function test_an_active_grant_qualifies_the_user(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        $this->assertTrue($user->hasEntitlement('api.access'));
    }

    public function test_a_free_plan_grant_does_not_qualify_the_user_for_an_open_entitlement(): void
    {
        // api.access ships on ['open'] only: the free plan is in the catalog
        // but not on the feature's tier list, so granting it changes nothing.
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'free']);

        $this->assertFalse($user->hasEntitlement('api.access'));
    }

    public function test_revocation_takes_effect_immediately(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        $this->assertTrue($user->hasEntitlement('api.access'));

        $this->artisan('entitlements:revoke', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();

        $this->assertFalse($user->fresh()->hasEntitlement('api.access'));
    }

    public function test_expiry_lapses_the_grant_automatically(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create([
            'plan' => 'open',
            'expires_at' => now()->addDay(),
        ]);

        $this->assertTrue($user->hasEntitlement('api.access'));

        $this->travel(2)->days();

        $this->assertFalse($user->fresh()->hasEntitlement('api.access'));
    }

    public function test_an_unknown_entitlement_is_denied(): void
    {
        // Fail closed: an identifier no feature carries is never allowed,
        // even for a user holding every plan in the catalog.
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        $this->assertFalse($user->hasEntitlement('not.an.entitlement'));
    }

    public function test_grant_records_the_plan_and_optional_expiry(): void
    {
        $user = User::factory()->create();
        $expiresOn = now()->addWeek()->toDateString();

        $this->artisan('entitlements:grant', [
            '--user' => (string) $user->id,
            '--plan' => 'open',
            '--expires-on' => $expiresOn,
        ])->assertSuccessful();

        $this->assertDatabaseHas('user_entitlements', [
            'user_id' => $user->id,
            'plan' => 'open',
            // The command keeps the grant active through the end of the day.
            'expires_at' => CarbonImmutable::parse($expiresOn)->endOfDay()->format('Y-m-d H:i:s'),
            'revoked_at' => null,
        ]);

        $this->assertTrue($user->fresh()->hasEntitlement('api.access'));
    }

    public function test_grant_without_an_expiry_never_lapses(): void
    {
        $user = User::factory()->create();

        $this->artisan('entitlements:grant', [
            '--user' => $user->email,
            '--plan' => 'open',
        ])->assertSuccessful();

        $this->travel(10)->years();

        $this->assertTrue($user->fresh()->hasEntitlement('api.access'));
    }

    public function test_grant_refuses_unknown_plans_and_users(): void
    {
        $user = User::factory()->create();

        $this->artisan('entitlements:grant', ['--user' => (string) $user->id, '--plan' => 'platinum'])
            ->assertExitCode(1);

        $this->artisan('entitlements:grant', ['--user' => '999999', '--plan' => 'open'])
            ->assertExitCode(1);

        $this->artisan('entitlements:grant', ['--user' => 'nobody@example.com', '--plan' => 'open'])
            ->assertExitCode(1);

        $this->assertDatabaseCount('user_entitlements', 0);
    }

    public function test_grant_refuses_a_past_expiry(): void
    {
        $user = User::factory()->create();

        $this->artisan('entitlements:grant', [
            '--user' => (string) $user->id,
            '--plan' => 'open',
            '--expires-on' => now()->subDay()->toDateString(),
        ])->assertExitCode(1);

        $this->assertDatabaseCount('user_entitlements', 0);
    }

    public function test_grant_refuses_malformed_or_overflowing_expiry_dates(): void
    {
        $user = User::factory()->create();

        foreach (['not-a-date', '2027-02-30', '15-06-2027'] as $expiresOn) {
            $this->artisan('entitlements:grant', [
                '--user' => (string) $user->id,
                '--plan' => 'open',
                '--expires-on' => $expiresOn,
            ])->assertExitCode(1);
        }

        $this->assertDatabaseCount('user_entitlements', 0);
    }

    public function test_grant_refuses_a_duplicate_active_plan(): void
    {
        $user = User::factory()->create();

        $this->artisan('entitlements:grant', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();

        $this->artisan('entitlements:grant', ['--user' => $user->email, '--plan' => 'open'])
            ->assertExitCode(1);

        $this->assertDatabaseCount('user_entitlements', 1);
    }

    public function test_grant_is_allowed_again_after_revocation(): void
    {
        $user = User::factory()->create();

        $this->artisan('entitlements:grant', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();

        $this->artisan('entitlements:revoke', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();

        $this->artisan('entitlements:grant', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();

        $this->assertDatabaseCount('user_entitlements', 2);
        $this->assertTrue($user->fresh()->hasEntitlement('api.access'));
    }

    public function test_revoke_records_the_operator_label(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        $this->artisan('entitlements:revoke', [
            '--user' => $user->email,
            '--plan' => 'open',
            '--by' => 'support ticket #123',
        ])->assertSuccessful();

        $this->assertDatabaseHas('user_entitlements', [
            'user_id' => $user->id,
            'plan' => 'open',
            'revoked_by' => 'support ticket #123',
        ]);
    }

    public function test_revoke_is_idempotent(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        // Revoking twice: the second run finds nothing active, warns, and
        // still succeeds so runbooks can converge without pre-checks.
        $this->artisan('entitlements:revoke', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();
        $this->artisan('entitlements:revoke', ['--user' => (string) $user->id, '--plan' => 'open'])
            ->assertSuccessful();

        // Revoking a plan the user never held is the same success path.
        $this->artisan('entitlements:revoke', ['--user' => (string) $user->id, '--plan' => 'free'])
            ->assertSuccessful();
    }

    public function test_revoke_refuses_unknown_plans_and_users(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        $this->artisan('entitlements:revoke', ['--user' => (string) $user->id, '--plan' => 'platinum'])
            ->assertExitCode(1);

        $this->artisan('entitlements:revoke', ['--user' => '999999', '--plan' => 'open'])
            ->assertExitCode(1);

        $this->assertDatabaseHas('user_entitlements', [
            'user_id' => $user->id,
            'plan' => 'open',
            'revoked_at' => null,
        ]);
    }

    public function test_grants_follow_the_user_on_deletion(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        $user->delete();

        $this->assertDatabaseCount('user_entitlements', 0);
    }
}
