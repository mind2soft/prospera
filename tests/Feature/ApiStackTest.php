<?php

namespace Tests\Feature;

use App\Api\ApiScope;
use App\Exceptions\ApiJsonErrors;
use App\Http\Middleware\AuditApiRequests;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureApiEntitlement;
use App\Http\Middleware\NegotiateApiVersion;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * The /api middleware stack (issue #148): version negotiation, bearer-key
 * authentication, the api.access tier gate, the rate limits, and the error
 * envelope. Phase A ships no /api domain endpoints, so the stack is
 * exercised through probe routes registered behind the same `api` group.
 */
class ApiStackTest extends TestCase
{
    use RefreshDatabase;

    // --- The stack under test ------------------------------------------------

    public function test_the_api_group_runs_the_stack_in_the_frozen_order(): void
    {
        // The bootstrap defers the group configuration until the HTTP kernel
        // is first resolved; every request does so before the router
        // dispatches, so resolve it here the same way a request would.
        $this->app->make(Kernel::class);

        $this->assertSame(
            [
                AuditApiRequests::class,
                NegotiateApiVersion::class,
                AuthenticateApiKey::class,
                EnsureApiEntitlement::class,
                'throttle:api-key',
                'throttle:api-user',
                SubstituteBindings::class,
            ],
            app(Router::class)->getMiddlewareGroups()['api'],
        );
    }

    // --- Version negotiation -------------------------------------------------

    public function test_an_absent_version_serves_the_latest_and_responses_echo_it(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; version=1');
    }

    public function test_an_explicit_supported_version_is_accepted(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        $this->withHeaders([
            'Content-Type' => 'application/json; version=1; charset=utf-8',
            'Authorization' => 'Bearer '.$plainKey,
        ])
            ->get('/api/probe')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json; version=1');
    }

    public function test_a_version_nobody_serves_is_refused_before_authentication(): void
    {
        $this->probe();

        // No key at all: the version refusal still comes first.
        $this->withHeaders(['Content-Type' => 'application/json; version=999'])
            ->get('/api/probe')
            ->assertBadRequest()
            ->assertJson([
                'error' => [
                    'code' => 'version_unsupported',
                    'status' => 400,
                ],
            ]);
    }

    public function test_a_version_parameter_without_a_value_is_malformed(): void
    {
        $this->probe();

        $this->withHeaders(['Content-Type' => 'application/json; version='])
            ->get('/api/probe')
            ->assertBadRequest()
            ->assertJson(['error' => ['code' => 'version_unsupported']]);
    }

    public function test_a_non_json_media_type_is_refused_before_the_version(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        // The media type is checked first: 415 whatever version it claims.
        $this->withHeaders([
            'Content-Type' => 'application/xml; version=999',
            'Authorization' => 'Bearer '.$plainKey,
        ])
            ->get('/api/probe')
            ->assertStatus(415)
            ->assertJson([
                'error' => [
                    'code' => 'unsupported_media_type',
                    'status' => 415,
                ],
            ]);
    }

    public function test_a_structured_json_suffix_is_accepted(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        $this->withHeaders([
            'Content-Type' => 'application/vnd.prospera+json; version=1',
            'Authorization' => 'Bearer '.$plainKey,
        ])
            ->get('/api/probe')
            ->assertOk();
    }

    // --- Bearer-key authentication --------------------------------------------

    public function test_a_missing_key_is_refused_with_the_authentication_code(): void
    {
        $this->probe();

        $this->getJson('/api/probe')
            ->assertUnauthorized()
            ->assertJson([
                'error' => [
                    'code' => 'authentication_required',
                    'status' => 401,
                ],
            ])
            ->assertJsonStructure(['error' => ['code', 'message', 'status']])
            // Nothing to elaborate on: no detail on a bare refusal.
            ->assertJsonMissingPath('error.detail');
    }

    public function test_an_unknown_key_and_a_malformed_token_are_indistinguishable(): void
    {
        $this->probe();

        // The format is never probed: a well-formed unknown key and garbage
        // answer with the same refusal.
        foreach (['psp_'.str_repeat('a', 43), 'garbage', 'not even close'] as $token) {
            $this->getJson('/api/probe', ['Authorization' => 'Bearer '.$token])
                ->assertUnauthorized()
                ->assertJson(['error' => ['code' => 'authentication_required']]);
        }
    }

    public function test_a_revoked_key_names_its_code(): void
    {
        [$user, $plainKey] = $this->entitledAccount();
        $key = ApiKey::findByKey($plainKey);
        $key->revoked_at = now();
        $key->save();
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertUnauthorized()
            ->assertJson(['error' => ['code' => 'key_revoked', 'status' => 401]]);
    }

    public function test_an_expired_key_names_its_code(): void
    {
        $user = User::factory()->create();
        $user->entitlements()->create(['plan' => 'open']);
        [$plainKey] = ApiKey::issue($user, 'old', [ApiScope::TransactionsRead], now()->subDay());
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertUnauthorized()
            ->assertJson(['error' => ['code' => 'key_expired', 'status' => 401]]);
    }

    public function test_a_key_acts_as_its_owner(): void
    {
        [$user, $plainKey] = $this->entitledAccount();

        Route::middleware('api')
            ->prefix('api')
            ->get('probe', fn (Request $request) => response()->json(['user_id' => $request->user()?->id]));

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertOk()
            ->assertJson(['user_id' => $user->id]);
    }

    public function test_a_successful_key_records_its_last_use(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))->assertOk();

        $this->assertNotNull(ApiKey::findByKey($plainKey)->last_used_at);
    }

    // --- The tier gate ---------------------------------------------------------

    public function test_an_account_without_the_entitlement_is_refused_with_the_tier_code(): void
    {
        $user = User::factory()->create();
        [$plainKey] = ApiKey::issue($user, 'probe', [ApiScope::TransactionsRead]);
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertStatus(402)
            ->assertJson([
                'error' => [
                    'code' => 'tier_required',
                    'status' => 402,
                ],
            ])
            // The negotiated version rides along on refusals too.
            ->assertHeader('Content-Type', 'application/json; version=1');
    }

    public function test_a_revoked_entitlement_is_refused(): void
    {
        $user = User::factory()->create();
        $entitlement = $user->entitlements()->create(['plan' => 'open']);
        // Revocation is a direct write, never mass assignment.
        $entitlement->revoked_at = now();
        $entitlement->save();
        [$plainKey] = ApiKey::issue($user, 'probe', [ApiScope::TransactionsRead]);
        $this->probe();

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertStatus(402)
            ->assertJson(['error' => ['code' => 'tier_required']]);
    }

    // --- Rate limiting -----------------------------------------------------------

    public function test_the_named_limiters_carry_the_frozen_budgets(): void
    {
        [$user, $plainKey] = $this->entitledAccount();
        $key = ApiKey::findByKey($plainKey);

        $limiters = app(RateLimiter::class);

        $keyRequest = Request::create('/api/probe');
        $keyRequest->attributes->set(AuthenticateApiKey::KEY_ATTRIBUTE, $key);
        $keyLimiter = $limiters->limiter('api-key');

        if ($keyLimiter === null) {
            $this->fail('The api-key rate limiter is not registered.');
        }

        $keyLimit = $keyLimiter($keyRequest);
        $this->assertSame(60, $keyLimit->maxAttempts);
        $this->assertSame(60, $keyLimit->decaySeconds);

        $userRequest = Request::create('/api/probe');
        $userRequest->setUserResolver(fn () => $user);
        $userLimiter = $limiters->limiter('api-user');

        if ($userLimiter === null) {
            $this->fail('The api-user rate limiter is not registered.');
        }

        $userLimit = $userLimiter($userRequest);
        $this->assertSame(600, $userLimit->maxAttempts);
        $this->assertSame(3600, $userLimit->decaySeconds);
    }

    public function test_the_key_budget_refuses_the_61st_request_with_a_retry_window(): void
    {
        [, $plainKey] = $this->entitledAccount();
        $this->probe();

        for ($n = 0; $n < 60; $n++) {
            $this->getJson('/api/probe', $this->bearer($plainKey))->assertOk();
        }

        $this->getJson('/api/probe', $this->bearer($plainKey))
            ->assertStatus(429)
            ->assertJson([
                'error' => [
                    'code' => 'rate_limited',
                    'status' => 429,
                ],
            ])
            ->assertHeader('Retry-After')
            ->assertHeader('X-RateLimit-Limit', '60');
    }

    // --- The error envelope ------------------------------------------------------

    public function test_an_unregistered_api_route_is_resource_not_found(): void
    {
        $this->probe();

        $this->getJson('/api/nowhere')
            ->assertNotFound()
            ->assertJson([
                'error' => [
                    'code' => 'resource_not_found',
                    'status' => 404,
                ],
            ]);
    }

    public function test_a_validation_failure_carries_the_field_errors(): void
    {
        [, $plainKey] = $this->entitledAccount();

        Route::middleware('api')
            ->prefix('api')
            ->post('probe', function (Request $request) {
                $request->validate(['q' => ['required', 'string']]);

                return response()->json(['ok' => true]);
            });

        $this->postJson('/api/probe', [], $this->bearer($plainKey))
            ->assertStatus(422)
            ->assertJson([
                'error' => [
                    'code' => 'validation_failed',
                    'status' => 422,
                ],
            ])
            ->assertJsonPath('error.detail.errors.q.0', 'The q field is required.');
    }

    public function test_unexpected_failures_carry_no_code_and_sessions_keep_their_renderer(): void
    {
        // The renderer falls through on anything it does not own: a 500 means
        // the stack itself failed, and carries no vocabulary code.
        $this->assertNull(ApiJsonErrors::render(new RuntimeException('boom'), Request::create('/api/probe')));

        // Session requests never reach the API envelope at all.
        $this->assertNull(ApiJsonErrors::render(new RuntimeException('boom'), Request::create('/settings')));
    }

    // --- Fixtures ------------------------------------------------------------------

    /**
     * A probe route through the `api` group — the stack under test — since
     * Phase A ships no /api endpoints of its own.
     */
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
}
