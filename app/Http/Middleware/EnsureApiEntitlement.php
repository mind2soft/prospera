<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\ErrorCode;
use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The tier gate of the public API (issue #148): the /api surface ships
 * with the open tier only, and an account without the api.access
 * entitlement is refused with 402 tier_required — the settings UI carries
 * the messaging instead. The gate runs after key authentication (the key
 * decides who is asking) and before any operation (a refusal is never
 * followed by a partial answer).
 */
final class EnsureApiEntitlement
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Unreachable behind AuthenticateApiKey, but the gate fails closed
        // rather than assume its position in the stack.
        if ($user === null) {
            throw new ApiException(ErrorCode::AuthenticationRequired);
        }

        if (! $user->hasEntitlement('api.access')) {
            throw new ApiException(ErrorCode::TierRequired);
        }

        return $next($request);
    }
}
