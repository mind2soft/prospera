<?php

namespace Tests\Feature\Settings;

use App\Api\ApiScope;
use App\Models\ApiKey;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The key-management endpoints (issue #148): the settings page and the
 * session-authenticated create/revoke JSON endpoints, gated on the
 * api.access entitlement — free-tier accounts get 403 on the endpoints and
 * tier messaging on the page.
 */
class ApiKeysTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A user holding an active open-tier grant — the tier that ships
     * api.access (config/tiers.php).
     */
    private function entitledUser(): User
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        return $user;
    }

    public function test_the_page_lists_nothing_and_denies_management_for_free_accounts(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('api-keys.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/ApiKeys')
                ->where('canManage', false)
                ->where('keys', [])
                ->where('scopes', array_map(static fn (ApiScope $scope): string => $scope->value, ApiScope::cases())),
            );
    }

    public function test_the_page_offers_management_to_entitled_accounts(): void
    {
        $user = $this->entitledUser();
        [$plainKey] = ApiKey::issue($user, 'script', [ApiScope::TransactionsRead]);

        $this->actingAs($user)
            ->get(route('api-keys.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/ApiKeys')
                ->where('canManage', true)
                ->has('keys', 1)
                ->where('keys.0.id', $user->apiKeys()->sole()->id)
                ->where('keys.0.name', 'script')
                // Masked: the stored prefix, never the key itself.
                ->where('keys.0.prefix', substr($plainKey, 0, 12))
                ->where('keys.0.last_used_at', null),
            );
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $this->get(route('api-keys.edit'))->assertRedirect(route('login'));

        $this->post(route('api-keys.store'), [])->assertRedirect(route('login'));
    }

    public function test_unverified_users_are_redirected_to_the_verification_notice(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(route('api-keys.edit'))
            ->assertRedirect(route('verification.notice'));

        $this->actingAs($user)->post(route('api-keys.store'), [])->assertRedirect(route('verification.notice'));
    }

    public function test_an_entitled_user_can_create_a_key_and_sees_the_full_key_once(): void
    {
        $user = $this->entitledUser();

        $response = $this->actingAs($user)->postJson(route('api-keys.store'), [
            'name' => 'My script',
            'scopes' => ['transactions:read', 'budgets:write'],
        ]);

        $response->assertStatus(201);

        $plainKey = $response->json('key');
        $this->assertIsString($plainKey);
        $this->assertStringStartsWith(ApiKey::KEY_PREFIX, $plainKey);

        $row = $response->json('apiKey');
        $this->assertSame('My script', $row['name']);
        $this->assertSame(['transactions:read', 'budgets:write'], $row['scopes']);
        $this->assertNull($row['last_used_at']);
        $this->assertNull($row['revoked_at']);

        // The row stores only the hash; the plaintext appears in no column.
        $stored = ApiKey::query()->sole();
        $this->assertSame(hash('sha256', $plainKey), $stored->key_hash);
        $this->assertStringNotContainsString($plainKey, json_encode(ApiKey::query()->sole()));

        // The key acts for its owner and is retrievable by its plaintext.
        $this->assertSame($stored->id, ApiKey::findByKey($plainKey)?->id);
    }

    public function test_creation_is_refused_without_the_entitlement(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('api-keys.store'), [
            'scopes' => ['transactions:read'],
        ])->assertForbidden();

        $this->assertDatabaseCount('api_keys', 0);
    }

    public function test_creation_requires_at_least_one_valid_distinct_scope(): void
    {
        $user = $this->entitledUser();

        $this->actingAs($user)->postJson(route('api-keys.store'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scopes');

        $this->actingAs($user)->postJson(route('api-keys.store'), ['scopes' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scopes');

        // A duplicate fails on the item itself (distinct lives on scopes.*).
        $this->actingAs($user)->postJson(route('api-keys.store'), ['scopes' => ['transactions:read', 'transactions:read']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scopes.0');

        // A value outside the vocabulary fails on the item too.
        $this->actingAs($user)->postJson(route('api-keys.store'), ['scopes' => ['accounts:read']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scopes.0');

        $this->assertDatabaseCount('api_keys', 0);
    }

    public function test_creation_accepts_an_optional_label_and_expiry(): void
    {
        $user = $this->entitledUser();
        $expiresOn = now()->addWeek()->toDateString();

        $this->actingAs($user)->postJson(route('api-keys.store'), [
            'name' => str_repeat('a', 255),
            'scopes' => ['ledgers:read'],
            'expires_on' => $expiresOn,
        ])->assertStatus(201);

        // The key stays valid through the end of the expiry day, matching
        // the entitlement-grant semantics.
        $this->assertDatabaseHas('api_keys', [
            'user_id' => $user->id,
            'name' => str_repeat('a', 255),
            'expires_at' => CarbonImmutable::parse($expiresOn)->endOfDay()->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_creation_refuses_past_expiry_dates_and_overlong_labels(): void
    {
        $user = $this->entitledUser();

        $this->actingAs($user)->postJson(route('api-keys.store'), [
            'scopes' => ['ledgers:read'],
            'expires_on' => now()->subDay()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('expires_on');

        $this->actingAs($user)->postJson(route('api-keys.store'), [
            'name' => str_repeat('a', 256),
            'scopes' => ['ledgers:read'],
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        $this->assertDatabaseCount('api_keys', 0);
    }

    public function test_a_key_can_be_revoked_and_the_revocation_is_recorded(): void
    {
        $user = $this->entitledUser();
        [, $key] = ApiKey::issue($user, 'script', [ApiScope::EnvelopesRead]);

        $this->actingAs($user)->deleteJson(route('api-keys.destroy', ['apiKey' => $key->id]))
            ->assertOk()
            ->assertJsonPath('apiKey.id', $key->id);

        $this->assertNotNull($key->fresh()->revoked_at);
        $this->assertTrue($key->fresh()->isRevoked());
    }

    public function test_revoking_twice_keeps_the_original_stamp(): void
    {
        $user = $this->entitledUser();
        [, $key] = ApiKey::issue($user, 'script', [ApiScope::EnvelopesRead]);

        $this->actingAs($user)->deleteJson(route('api-keys.destroy', ['apiKey' => $key->id]))->assertOk();
        $stamped = $key->fresh()->revoked_at;

        $this->actingAs($user)->deleteJson(route('api-keys.destroy', ['apiKey' => $key->id]))->assertOk();

        $this->assertSame($stamped?->toDateTimeString(), $key->fresh()->revoked_at?->toDateTimeString());
    }

    public function test_other_users_keys_are_invisible(): void
    {
        $owner = $this->entitledUser();
        $stranger = $this->entitledUser();
        [, $key] = ApiKey::issue($owner, 'script', [ApiScope::EnvelopesRead]);

        $this->actingAs($stranger)->deleteJson(route('api-keys.destroy', ['apiKey' => $key->id]))
            ->assertNotFound();

        $this->assertFalse($key->fresh()->isRevoked());
    }

    public function test_unknown_key_ids_are_not_found(): void
    {
        $user = $this->entitledUser();

        $this->actingAs($user)->deleteJson(route('api-keys.destroy', ['apiKey' => 999999]))
            ->assertNotFound();
    }

    public function test_revocation_is_refused_without_the_entitlement(): void
    {
        $user = User::factory()->create();
        [, $key] = ApiKey::issue($user, 'script', [ApiScope::EnvelopesRead]);

        $this->actingAs($user)->deleteJson(route('api-keys.destroy', ['apiKey' => $key->id]))
            ->assertForbidden();

        $this->assertFalse($key->fresh()->isRevoked());
    }
}
