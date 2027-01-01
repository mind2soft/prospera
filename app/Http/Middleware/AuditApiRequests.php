<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Api\ApiAuditClass;
use App\Api\ErrorCode;
use App\Exceptions\ApiJsonErrors;
use App\Models\ApiAuditLog;
use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The audit trail of the /api stack (issue #148): every request that
 * reaches it is recorded — successful calls and refusals alike — in
 * metadata only (no bodies, no financial data, no key material in any
 * state). Attribution follows the frozen two-class rule: a resolved key
 * (even a revoked or expired one, whose hash still matches) makes the row
 * the owner's API activity; a request with no attributable key is an
 * operator-only security event.
 *
 * The middleware runs outermost in the `api` group. The routing pipeline
 * renders a refusal's exception into its response before this middleware
 * observes it, so the trail reads the documented error code from the
 * envelope the client was answered with — never something else — while
 * the request attribute the authentication middleware set before its
 * refusal decides the class. The catch below only ever fires for a
 * failure that escaped rendering entirely.
 */
class AuditApiRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->record($request, $e);

            throw $e;
        }

        $this->record($request, null, $response);

        return $response;
    }

    /**
     * One row per request: what the stack could attribute, the documented
     * error code of the refusal (when there is one — an unexpected failure
     * carries none), and the metadata the activity view shows. Phase A
     * resolves no resource IDs; the endpoints that do arrive with Phase B.
     */
    private function record(Request $request, ?Throwable $failure, ?Response $response = null): void
    {
        $key = $request->attributes->get(AuthenticateApiKey::KEY_ATTRIBUTE);
        $key = $key instanceof ApiKey ? $key : null;

        $code = $failure !== null
            ? ApiJsonErrors::codeFor($failure)
            : ($response !== null ? $this->refusalCode($response) : null);

        ApiAuditLog::create([
            'class' => $key === null ? ApiAuditClass::OperatorOnly : ApiAuditClass::UserAttributable,
            'key_id' => $key?->id,
            'user_id' => $key?->user_id,
            'operation' => $request->route()?->getName() ?? $request->route()?->uri() ?? $request->path(),
            'method' => $request->method(),
            'route' => $request->route()?->uri(),
            'status' => $response?->getStatusCode() ?? $code?->status() ?? Response::HTTP_INTERNAL_SERVER_ERROR,
            'error_code' => $code?->value,
            'ip_address' => $request->ip(),
        ]);
    }

    /**
     * The documented error code of a refusal, read from the envelope the
     * client was answered with. A success carries none, and so does a
     * failure the stack never mapped — such a body holds no code, or one
     * outside the frozen vocabulary, and neither is recorded.
     */
    private function refusalCode(Response $response): ?ErrorCode
    {
        if ($response->getStatusCode() < Response::HTTP_BAD_REQUEST) {
            return null;
        }

        $content = $response->getContent();

        if (! is_string($content) || $content === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($content, true);

        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;

        return is_string($code) ? ErrorCode::tryFrom($code) : null;
    }
}
