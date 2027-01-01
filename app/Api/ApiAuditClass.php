<?php

declare(strict_types=1);

namespace App\Api;

/**
 * The two audit classes of the /api trail (issue #148, frozen decision):
 * `user_attributable` — a known key resolved (even a revoked or expired
 * one, whose hash still matches), so the request is the owner's API
 * activity and belongs in their activity view; `operator_only` — no key
 * could be attributed (missing, malformed or unknown key material), so no
 * ownership exists: a security event for operators, never shown in a
 * user's view.
 */
enum ApiAuditClass: string
{
    case UserAttributable = 'user_attributable';
    case OperatorOnly = 'operator_only';
}
