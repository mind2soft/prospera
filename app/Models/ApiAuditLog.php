<?php

declare(strict_types=1);

namespace App\Models;

use App\Api\ApiAuditClass;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One audit row per request that reached the /api stack (issue #148):
 * metadata only — method, route, status, the documented error code, source
 * IP — never request/response bodies, financial data, or key material in
 * any state. The class discriminator separates the frozen two classes: the
 * owner's API activity (a known key resolved) vs operator-only security
 * events (no key attributable).
 *
 * Rows are written only by AuditApiRequests (the sole writer, Phase A) and
 * leave with their user on account deletion — the foreign key cascades.
 * Rows past the retention window are purged by `api-audit:purge`; the
 * table carries a creation time only, nothing ever updates one.
 *
 * @property int $id
 * @property ApiAuditClass $class
 * @property int|null $key_id
 * @property int|null $user_id
 * @property string $operation
 * @property string|null $method
 * @property string|null $route
 * @property list<int>|null $resource_ids
 * @property int|null $status
 * @property string|null $error_code
 * @property string $ip_address
 * @property CarbonImmutable $created_at
 */
#[Fillable(['class', 'key_id', 'user_id', 'operation', 'method', 'route', 'resource_ids', 'status', 'error_code', 'ip_address'])]
class ApiAuditLog extends Model
{
    /** The audit table carries a creation time only — nothing updates. */
    public const UPDATED_AT = null;

    /**
     * The user whose key acted on the request; null on operator-only
     * security events, which attribute to no one.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The key that acted on the request; null when none could be resolved.
     *
     * @return BelongsTo<ApiKey, $this>
     */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'class' => ApiAuditClass::class,
            'resource_ids' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
