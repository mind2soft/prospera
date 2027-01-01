<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Api\ErrorCode;
use Exception;

/**
 * A refusal the public API raises on purpose (issue #148): the middleware
 * stack and Phase B operations throw this instead of abort()ing, so the
 * renderer can answer with the error envelope — code, message, status —
 * instead of Laravel's generic bodies.
 *
 * The status is the code's own (ErrorCode::status()); a custom message may
 * refine the generic one, and `detail` carries structured context (never
 * the caller's raw input beyond what the code's own message explains).
 */
class ApiException extends Exception
{
    /**
     * `errorCode`, not `code`: Exception already owns `$code` (an int), and
     * a property cannot be redeclared across the hierarchy.
     *
     * @param  array<string, mixed>  $detail
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        ?string $message = null,
        public readonly array $detail = [],
    ) {
        parent::__construct($message ?? $errorCode->message(), $errorCode->status());
    }
}
