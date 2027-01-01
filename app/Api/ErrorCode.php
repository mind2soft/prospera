<?php

declare(strict_types=1);

namespace App\Api;

/**
 * The public API's error vocabulary (issue #148): exactly these twelve
 * codes — every /api error response carries one, so clients can branch on
 * the code instead of parsing messages. The frozen set covers what the
 * stack can refuse today (authentication, tier, media type, version, rate
 * limits, validation) plus the codes Phase B operations will raise
 * (scope_missing, finance_version_required, revision_conflict).
 */
enum ErrorCode: string
{
    case AuthenticationRequired = 'authentication_required';
    case KeyExpired = 'key_expired';
    case KeyRevoked = 'key_revoked';
    case TierRequired = 'tier_required';
    case ScopeMissing = 'scope_missing';
    case ResourceNotFound = 'resource_not_found';
    case VersionUnsupported = 'version_unsupported';
    case FinanceVersionRequired = 'finance_version_required';
    case RateLimited = 'rate_limited';
    case ValidationFailed = 'validation_failed';
    case RevisionConflict = 'revision_conflict';
    case UnsupportedMediaType = 'unsupported_media_type';

    /**
     * The HTTP status the code implies (the frozen status mapping): 401 for
     * credential refusals, 402 for the tier refusal, 403 for scope, and so
     * on. The envelope carries the same number.
     */
    public function status(): int
    {
        return match ($this) {
            self::AuthenticationRequired, self::KeyExpired, self::KeyRevoked => 401,
            self::TierRequired => 402,
            self::ScopeMissing => 403,
            self::ResourceNotFound => 404,
            self::VersionUnsupported => 400,
            self::FinanceVersionRequired => 428,
            self::RateLimited => 429,
            self::ValidationFailed => 422,
            self::RevisionConflict => 409,
            self::UnsupportedMediaType => 415,
        };
    }

    /**
     * The generic, developer-facing message of the code. API errors are for
     * programs, not for a page to render — they stay in English and never
     * leak internals (the request's own input is not echoed back).
     */
    public function message(): string
    {
        return match ($this) {
            self::AuthenticationRequired => 'A valid API key is required: send it as "Authorization: Bearer <key>" on every request.',
            self::KeyExpired => 'The API key has expired. Create a new one in Settings → API keys.',
            self::KeyRevoked => 'The API key has been revoked. Create a new one in Settings → API keys.',
            self::TierRequired => "This account's plan does not include API access. See the plans page for what each tier includes.",
            self::ScopeMissing => 'The API key lacks the scope this operation requires.',
            self::ResourceNotFound => 'The requested resource does not exist, or is not visible to this key.',
            self::VersionUnsupported => 'The requested API version is not supported. Omit the version parameter to get the latest version.',
            self::FinanceVersionRequired => 'Financial writes must carry the current X-Prospera-Finance-Version header.',
            self::RateLimited => 'Too many requests. Wait for the Retry-After window, then try again.',
            self::ValidationFailed => 'The request payload is invalid. See detail.errors for the fields that failed.',
            self::RevisionConflict => 'The resource changed since it was read. Read it again and retry with the current revision.',
            self::UnsupportedMediaType => 'Requests must use a JSON Content-Type (application/json).',
        };
    }
}
