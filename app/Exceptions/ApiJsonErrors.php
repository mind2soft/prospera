<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Api\ErrorCode;
use App\Http\Middleware\NegotiateApiVersion;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The error envelope of the public API (issue #148): every /api failure
 * answers `{error: {code, message, status, detail?}}` — the frozen
 * vocabulary of App\Api\ErrorCode, never Laravel's generic bodies. Session
 * requests keep their own renderer (LocalizedJsonErrors); the bootstrap
 * dispatches between the two on the request path.
 *
 * Unexpected exceptions fall through untouched: a 500 carries no code (it
 * means the stack itself failed, and the generic machinery already keeps
 * internals out of the body).
 */
class ApiJsonErrors
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        if ($e instanceof ApiException) {
            return self::envelope($e->errorCode, $e->getMessage(), $e->detail, $request);
        }

        if ($e instanceof ValidationException) {
            return self::envelope(
                ErrorCode::ValidationFailed,
                ErrorCode::ValidationFailed->message(),
                ['errors' => $e->errors()],
                $request,
            );
        }

        if ($e instanceof NotFoundHttpException) {
            return self::envelope(ErrorCode::ResourceNotFound, ErrorCode::ResourceNotFound->message(), [], $request);
        }

        // ThrottleRequestsException extends TooManyRequestsHttpException; the
        // rate limiter's own headers (Retry-After) ride along.
        if ($e instanceof ThrottleRequestsException) {
            $response = self::envelope(ErrorCode::RateLimited, ErrorCode::RateLimited->message(), [], $request);
            $response->headers->add($e->getHeaders());

            return $response;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    private static function envelope(ErrorCode $code, string $message, array $detail, Request $request): JsonResponse
    {
        $error = [
            'code' => $code->value,
            'message' => $message,
            'status' => $code->status(),
        ];

        if ($detail !== []) {
            $error['detail'] = $detail;
        }

        $response = response()->json(['error' => $error], $code->status());

        // Every response echoes the negotiated version — errors included —
        // so a client never has to guess which version refused it.
        $version = $request->attributes->get(NegotiateApiVersion::VERSION_ATTRIBUTE);

        if (is_string($version)) {
            $response->headers->set('Content-Type', 'application/json; version='.$version);
        }

        return $response;
    }
}
