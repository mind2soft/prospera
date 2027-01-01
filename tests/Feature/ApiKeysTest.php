<?php

namespace Tests\Feature;

use App\Api\ApiScope;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The API key model (issue #148): the frozen `psp_` key format, hash-only
 * storage, the scope vocabulary, and the throttled last_used_at bookkeeping.
 */
class ApiKeysTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_stores_only_the_hash_and_never_the_plaintext(): void
    {
        $user = User::factory()->create();

        [$plainKey, $key] = ApiKey::issue($user, 'My script', [ApiScope::TransactionsRead]);

        $row = DB::table('api_keys')->where('id', $key->id)->sole();

        $this->assertSame(hash('sha256', $plainKey), $row->key_hash);

        // The plaintext appears in no column of the stored row, anywhere.
        $this->assertStringNotContainsString($plainKey, json_encode($row));
    }

    public function test_issue_produces_the_frozen_key_format(): void
    {
        $user = User::factory()->create();

        [$plainKey, $key] = ApiKey::issue($user, null, [ApiScope::LedgersRead]);

        $this->assertStringStartsWith(ApiKey::KEY_PREFIX, $plainKey);

        $segment = substr($plainKey, strlen(ApiKey::KEY_PREFIX));
        $this->assertGreaterThanOrEqual(32, strlen($segment));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $segment);

        // The stored prefix is the non-secret leading segment — enough for
        // support lookups, never the key itself.
        $this->assertSame(substr($plainKey, 0, strlen(ApiKey::KEY_PREFIX) + ApiKey::PREFIX_SEGMENT_LENGTH), $key->prefix);
        $this->assertNotSame($plainKey, $key->prefix);
    }

    public function test_issue_produces_distinct_keys(): void
    {
        $user = User::factory()->create();

        [$first] = ApiKey::issue($user, 'one', [ApiScope::BudgetsRead]);
        [$second] = ApiKey::issue($user, 'two', [ApiScope::BudgetsRead]);

        $this->assertNotSame($first, $second);
        $this->assertDatabaseCount('api_keys', 2);
    }

    public function test_find_by_key_matches_only_the_issuing_key(): void
    {
        $user = User::factory()->create();

        [$plainKey, $key] = ApiKey::issue($user, 'script', [ApiScope::EnvelopesRead]);

        $found = ApiKey::findByKey($plainKey);
        $this->assertNotNull($found);
        $this->assertSame($key->id, $found->id);

        // A malformed or merely different token hashes to no stored row.
        $this->assertNull(ApiKey::findByKey('psp_not_a_real_key'));
        $this->assertNull(ApiKey::findByKey('garbage'));
    }

    public function test_scopes_round_trip_and_gate_has_scope(): void
    {
        $user = User::factory()->create();
        $scopes = [ApiScope::TransactionsRead, ApiScope::BudgetsWrite];

        [, $key] = ApiKey::issue($user, 'script', $scopes);

        $reloaded = $key->fresh();
        $this->assertNotNull($reloaded);
        $this->assertSame(['transactions:read', 'budgets:write'], $reloaded->scopes);

        $this->assertTrue($reloaded->hasScope(ApiScope::TransactionsRead));
        $this->assertTrue($reloaded->hasScope(ApiScope::BudgetsWrite));
        $this->assertFalse($reloaded->hasScope(ApiScope::LedgersWrite));
    }

    public function test_expiry_state(): void
    {
        $user = User::factory()->create();

        [, $noExpiry] = ApiKey::issue($user, 'forever', [ApiScope::LedgersRead]);
        [, $future] = ApiKey::issue($user, 'later', [ApiScope::LedgersRead], now()->addDay());
        [, $past] = ApiKey::issue($user, 'yesterday', [ApiScope::LedgersRead], now()->subDay());

        $this->assertFalse($noExpiry->isExpired());
        $this->assertFalse($future->isExpired());
        $this->assertTrue($past->isExpired());

        $this->travel(2)->days();

        $this->assertTrue($future->fresh()->isExpired());
    }

    public function test_revocation_state(): void
    {
        $user = User::factory()->create();

        [, $key] = ApiKey::issue($user, 'script', [ApiScope::EnvelopesWrite]);
        $this->assertFalse($key->isRevoked());

        // Revocation is a direct attribute write, never mass assignment:
        // revoked_at is deliberately not fillable.
        $key->revoked_at = now();
        $key->save();

        $this->assertTrue($key->fresh()->isRevoked());
    }

    public function test_last_used_is_written_once_then_throttled(): void
    {
        $user = User::factory()->create();

        [, $key] = ApiKey::issue($user, 'script', [ApiScope::TransactionsWrite]);

        // Null last_used_at: the first successful use always records.
        $this->assertNull($key->last_used_at);
        $key->touchLastUsed();
        $firstUse = $key->fresh()->last_used_at;
        $this->assertNotNull($firstUse);

        // Inside the throttle window: no further write.
        $this->travel(4)->minutes();
        $key->touchLastUsed();
        $this->assertSame($firstUse->toDateTimeString(), $key->fresh()->last_used_at?->toDateTimeString());

        // Past the window: the next use records again.
        $this->travel(2)->minutes();
        $key->touchLastUsed();
        $this->assertTrue($key->fresh()->last_used_at?->gt($firstUse) ?? false);
    }

    public function test_keys_follow_the_user_on_deletion(): void
    {
        $user = User::factory()->create();
        ApiKey::issue($user, 'script', [ApiScope::TransactionsRead]);

        $user->delete();

        $this->assertDatabaseCount('api_keys', 0);
    }

    public function test_the_hash_never_leaves_the_model(): void
    {
        $user = User::factory()->create();

        [, $key] = ApiKey::issue($user, 'script', [ApiScope::LedgersRead]);

        $this->assertArrayNotHasKey('key_hash', $key->toArray());
    }
}
