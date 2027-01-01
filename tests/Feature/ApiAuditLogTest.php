<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\DeleteAccount;
use App\Api\ApiAuditClass;
use App\Api\ApiScope;
use App\Models\ApiAuditLog;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The /api audit trail (issue #148): every request that reaches the stack
 * is recorded — successful calls and refusals alike — under the frozen
 * two-class attribution: user API activity (a known key resolved, even a
 * revoked or expired one) vs operator-only security events (no key
 * attributable). Metadata only, purged after the retention window, and
 * gone with the account. Phase A ships no /api domain endpoints, so the
 * trail is exercised through probe routes behind the same `api` group.
 */
class ApiAuditLogTest extends TestCase
{
    use RefreshDatabase;

    // --- The two classes ------------------------------------------------------

    public function test_a_successful_call_is_recorded_as_the_owners_activity(): void
    {
        [$user, $plainKey] = $this->entitledAccount();
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertOk();

        $row = ApiAuditLog::query()->sole();

        $this->assertSame(ApiAuditClass::UserAttributable, $row->class);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(ApiKey::findByKey($plainKey)->id, $row->key_id);
        $this->assertSame('GET', $row->method);
        $this->assertSame('api/probe', $row->route);
        // The probe carries no route name, so the operation is the pattern.
        $this->assertSame('api/probe', $row->operation);
        $this->assertSame(200, $row->status);
        $this->assertNull($row->error_code);
        $this->assertNull($row->resource_ids);
        $this->assertSame('127.0.0.1', $row->ip_address);
        $this->assertNotNull($row->created_at);
    }

    public function test_an_expired_key_stays_the_owners_activity_with_its_failure_code(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);
        [$plainKey] = ApiKey::issue($user, 'old', [ApiScope::TransactionsRead], now()->subDay());
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertUnauthorized();

        $row = ApiAuditLog::query()->sole();

        // The key's hash still matches, so the row stays the owner's — the
        // issue's rule: failures of a known key belong to its owner.
        $this->assertSame(ApiAuditClass::UserAttributable, $row->class);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(ApiKey::findByKey($plainKey)->id, $row->key_id);
        $this->assertSame(401, $row->status);
        $this->assertSame('key_expired', $row->error_code);
    }

    public function test_a_revoked_key_stays_the_owners_activity_with_its_failure_code(): void
    {
        [$user, $plainKey] = $this->entitledAccount();
        $key = ApiKey::findByKey($plainKey);
        $key->revoked_at = now();
        $key->save();
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertUnauthorized();

        $row = ApiAuditLog::query()->sole();

        $this->assertSame(ApiAuditClass::UserAttributable, $row->class);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame($key->id, $row->key_id);
        $this->assertSame(401, $row->status);
        $this->assertSame('key_revoked', $row->error_code);
    }

    public function test_unknown_and_missing_keys_record_operator_only_security_events(): void
    {
        $this->probe();

        // A well-formed unknown key and a missing one: no key can be
        // attributed, so neither row carries a key or a user.
        $this->getJson('/api/probe', ['Authorization' => 'Bearer psp_'.str_repeat('a', 43)])
            ->assertUnauthorized();
        $this->getJson('/api/probe')->assertUnauthorized();

        $rows = ApiAuditLog::query()->orderBy('id')->get();

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $this->assertSame(ApiAuditClass::OperatorOnly, $row->class);
            $this->assertNull($row->key_id);
            $this->assertNull($row->user_id);
            $this->assertSame(401, $row->status);
            $this->assertSame('authentication_required', $row->error_code);
        }
    }

    // --- Refusals that still attribute -----------------------------------------

    public function test_a_tier_gated_request_is_recorded_with_its_key(): void
    {
        $user = User::factory()->create();
        [$plainKey] = ApiKey::issue($user, 'probe', [ApiScope::TransactionsRead]);
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertStatus(402);

        $row = ApiAuditLog::query()->sole();

        $this->assertSame(ApiAuditClass::UserAttributable, $row->class);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(402, $row->status);
        $this->assertSame('tier_required', $row->error_code);
    }

    public function test_a_rate_limited_request_is_recorded_with_its_key(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        for ($n = 0; $n < 60; $n++) {
            $this->getJson('/api/probe', $this->bearer($plainKey))->assertOk();
        }

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertStatus(429);

        // Every request in the burst is on the trail, the 429 included.
        $this->assertSame(61, ApiAuditLog::count());

        $row = ApiAuditLog::query()->latest('id')->firstOrFail();

        $this->assertSame(ApiAuditClass::UserAttributable, $row->class);
        $this->assertSame(429, $row->status);
        $this->assertSame('rate_limited', $row->error_code);
    }

    public function test_a_version_refusal_is_recorded_without_a_key(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        // Version negotiation refuses before authentication resolves any
        // key, so the stack cannot attribute the request to anyone — even
        // though a valid key rode along.
        $this->withHeaders([
            'Content-Type' => 'application/json; version=999',
            'Authorization' => 'Bearer '.$plainKey,
        ])->get('/api/probe')->assertBadRequest();

        $row = ApiAuditLog::query()->sole();

        $this->assertSame(ApiAuditClass::OperatorOnly, $row->class);
        $this->assertNull($row->key_id);
        $this->assertNull($row->user_id);
        $this->assertSame(400, $row->status);
        $this->assertSame('version_unsupported', $row->error_code);
    }

    // --- Data minimization -------------------------------------------------------

    public function test_the_trail_is_metadata_only(): void
    {
        // No column can carry a payload: the table itself is the guarantee.
        $this->assertSame(
            ['id', 'class', 'key_id', 'user_id', 'operation', 'method', 'route', 'resource_ids', 'status', 'error_code', 'ip_address', 'created_at'],
            Schema::getColumnListing('api_audit_logs'),
        );

        [, $plainKey] = $this->entitledAccount();

        Route::middleware('api')
            ->prefix('api')
            ->post('probe', fn () => response()->json(['ok' => true]));

        $this->postJson('/api/probe', ['note' => 'payload-marker'], $this->bearer($plainKey))
            ->assertOk();

        $row = ApiAuditLog::query()->sole();

        // Neither the request body nor the key — in any state — reaches a
        // column of the trail.
        foreach ($row->getAttributes() as $value) {
            $this->assertStringNotContainsString('payload-marker', (string) $value);
            $this->assertStringNotContainsString($plainKey, (string) $value);
            $this->assertStringNotContainsString(hash('sha256', $plainKey), (string) $value);
        }
    }

    // --- Retention ---------------------------------------------------------------

    public function test_the_trail_leaves_with_the_account(): void
    {
        [$user, $plainKey] = $this->entitledAccount();
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertOk();

        // An operator-only event in the same breath: it belongs to no one,
        // so it does not leave with anyone.
        $this->getJson('/api/probe', ['Authorization' => 'Bearer psp_'.str_repeat('a', 43)])
            ->assertUnauthorized();

        $this->assertSame(2, ApiAuditLog::count());
        $this->assertSame(1, ApiKey::count());

        app(DeleteAccount::class)->handle($user);

        // The attributed rows — and the key — are gone with the account
        // (the foreign keys cascade); the security event stays, attributed
        // to no one, until the purge reaches it.
        $this->assertSame(0, ApiKey::count());
        $this->assertSame(0, ApiAuditLog::where('class', ApiAuditClass::UserAttributable)->count());

        $remaining = ApiAuditLog::query()->sole();
        $this->assertSame(ApiAuditClass::OperatorOnly, $remaining->class);
    }

    public function test_the_purge_deletes_only_past_the_retention_window(): void
    {
        $fresh = $this->auditRow();
        $stale = $this->auditRow();

        // created_at is DB-written; age the stale row past the window.
        DB::table('api_audit_logs')->where('id', $stale->id)->update(['created_at' => now()->subMonths(13)]);

        $this->artisan('api-audit:purge')->assertSuccessful();

        $this->assertDatabaseHas('api_audit_logs', ['id' => $fresh->id]);
        $this->assertDatabaseMissing('api_audit_logs', ['id' => $stale->id]);

        // Date-based and idempotent: a second run converges, never overreaches.
        $this->artisan('api-audit:purge')->assertSuccessful();
        $this->assertSame(1, ApiAuditLog::count());
    }

    // --- Fixtures ------------------------------------------------------------------

    private function probe(): void
    {
        Route::middleware('api')
            ->prefix('api')
            ->get('probe', fn () => response()->json(['ok' => true]));
    }

    /**
     * An entitled account with one key: the only combination the stack lets
     * through to a probe.
     *
     * @return array{0: User, 1: string}
     */
    private function entitledAccount(): array
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);

        [$plainKey] = ApiKey::issue($user, 'probe', [ApiScope::TransactionsRead]);

        return [$user, $plainKey];
    }

    /**
     * @return array{Authorization: string}
     */
    private function bearer(string $plainKey): array
    {
        return ['Authorization' => 'Bearer '.$plainKey];
    }

    private function auditRow(): ApiAuditLog
    {
        return ApiAuditLog::create([
            'class' => ApiAuditClass::OperatorOnly,
            'operation' => 'api/probe',
            'ip_address' => '127.0.0.1',
        ]);
    }
}
