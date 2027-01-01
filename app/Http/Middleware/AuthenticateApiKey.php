<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer authentication for the public API (issue #148): the key arrives
 * as `Authorization: Bearer <key>`. Only its SHA-256 hash is stored, so a
 * missing key, a malformed token and an unknown one are the same refusal
 * (authentication_required) — the format is never probed, and the audit
 * trail attributes an unresolvable key to no one (operator-only).
 *
 * A key that resolves but is expired or revoked is refused with its own
 * code — the key is attributed on the request first, so the audit trail
 * can name its owner. On success the key becomes the request's user (a key
 * acts as its owner and never exceeds the owner's permissions) and its
 * last-used bookkeeping runs (throttled by the model).
 */
final class AuthenticateApiKey
{
    /** The request attribute carrying the resolved key (audit reads it). */
    public const KEY_ATTRIBUTE = 'api_key';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if ($token === null) {
            throw new ApiException(ErrorCode::AuthenticationRequired);
        }

        $key = ApiKey::findByKey($token);

        if ($key === null) {
            throw new ApiException(ErrorCode::AuthenticationRequired);
        }

        // Attributed before any refusal: an expired or revoked key still
        // belongs to someone, and the audit trail should say who.
        $request->attributes->set(self::KEY_ATTRIBUTE, $key);

        if ($key->isRevoked()) {
            throw new ApiException(ErrorCode::KeyRevoked);
        }

        if ($key->isExpired()) {
            throw new ApiException(ErrorCode::KeyExpired);
        }

        // The key acts as its owner: everything downstream (the entitlement
        // gate, the per-user rate limiter, Phase B's policies) sees the
        // owner as the request's user.
        $request->setUserResolver(static fn () => $key->user);

        $key->touchLastUsed();

        return $next($request);
    }
}
