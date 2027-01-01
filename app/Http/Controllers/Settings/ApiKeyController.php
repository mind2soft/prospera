<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Api\ApiScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StoreApiKeyRequest;
use App\Models\ApiKey;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Key management for the session UI (issue #148): the settings page lists
 * the user's keys — masked, only the non-secret prefix is ever shown — and
 * the JSON endpoints create a key (its full plaintext is returned exactly
 * once, then never again) and revoke one immediately.
 *
 * Creation and revocation are gated on the api.access entitlement: a
 * free-tier account gets 403 here and tier messaging on the page instead.
 * Keys act as their owner and never exceed the owner's permissions.
 */
class ApiKeyController extends Controller
{
    /**
     * The user's API keys page: the stored rows (no key material) plus the
     * scope vocabulary and whether this account may manage keys at all.
     */
    public function edit(Request $request): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('settings/ApiKeys', [
            'keys' => $user->apiKeys()
                ->orderByDesc('id')
                ->get()
                ->map(static fn (ApiKey $key): array => self::present($key))
                ->values()
                ->all(),
            'canManage' => $user->hasEntitlement('api.access'),
            'scopes' => array_map(static fn (ApiScope $scope): string => $scope->value, ApiScope::cases()),
        ]);
    }

    /**
     * Create a key. The response carries the full plaintext key exactly
     * once — the row stores only its hash and display prefix.
     */
    public function store(StoreApiKeyRequest $request): JsonResponse
    {
        $user = $this->currentUser($request);

        abort_unless($user->hasEntitlement('api.access'), 403);

        $validated = $request->validated();

        // The vocabulary check already ran (Rule::enum); tryFrom stays total.
        $scopes = array_values(array_filter(
            array_map(ApiScope::tryFrom(...), $validated['scopes']),
            static fn (?ApiScope $scope): bool => $scope !== null,
        ));

        $expiresAt = filled($validated['expires_on'] ?? null)
            ? CarbonImmutable::parse((string) $validated['expires_on'])->endOfDay()
            : null;

        [$plainKey, $key] = ApiKey::issue($user, $validated['name'] ?? null, $scopes, $expiresAt);

        return response()->json([
            'key' => $plainKey,
            'apiKey' => self::present($key),
        ], 201);
    }

    /**
     * Revoke a key immediately — the next request with it is refused.
     * Idempotent: revoking an already-revoked key keeps the original
     * revocation stamp and returns the row.
     */
    public function destroy(Request $request, ApiKey $apiKey): JsonResponse
    {
        $user = $this->currentUser($request);

        // Keys are invisible to anyone but their owner: another user's key
        // id is a 404, never a 403 that would confirm the key exists.
        abort_if($apiKey->user_id !== $user->id, 404);

        abort_unless($user->hasEntitlement('api.access'), 403);

        if (! $apiKey->isRevoked()) {
            $apiKey->revoked_at = now();
            $apiKey->save();
        }

        return response()->json(['apiKey' => self::present($apiKey)]);
    }

    /**
     * The wire shape of a key (the spec's ApiKey schema): no key material,
     * only the non-secret display prefix. Dates follow the app's ISO
     * convention; created_at is always set.
     *
     * @return array{id: int, name: string|null, prefix: string, scopes: list<string>, created_at: string|null, last_used_at: string|null, expires_at: string|null, revoked_at: string|null}
     */
    private static function present(ApiKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'prefix' => $key->prefix,
            'scopes' => $key->scopes,
            'created_at' => $key->created_at?->toISOString(),
            'last_used_at' => $key->last_used_at?->toISOString(),
            'expires_at' => $key->expires_at?->toISOString(),
            'revoked_at' => $key->revoked_at?->toISOString(),
        ];
    }
}
