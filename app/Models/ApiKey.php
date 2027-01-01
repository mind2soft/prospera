<?php

declare(strict_types=1);

namespace App\Models;

use App\Api\ApiScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personal API key (issue #148): a high-entropy `psp_` token that acts
 * as its owner and can never exceed the owner's permissions. Only the
 * SHA-256 hash of the key is stored — the plaintext is generated once,
 * returned to its owner exactly once, and never persisted; the `prefix`
 * column keeps the non-secret leading segment for display and support
 * lookups (GitHub/Stripe pattern).
 *
 * Rows are written only by ApiKey::issue() (the single creation path) and
 * by revocation; key_hash and prefix are derived there and never come from
 * user input.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $name
 * @property list<string> $scopes
 * @property string $key_hash
 * @property string $prefix
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'scopes', 'expires_at'])]
#[Hidden(['key_hash'])]
class ApiKey extends Model
{
    /** The service prefix every key carries (issue #148 format decision). */
    public const KEY_PREFIX = 'psp_';

    /** Random-segment entropy: 32 bytes = 256 bits, past the ≥128-bit floor. */
    public const RANDOM_BYTES = 32;

    /** Non-secret leading segment of the random part, kept for support lookups. */
    public const PREFIX_SEGMENT_LENGTH = 8;

    /**
     * last_used_at is written at most once per window per key (frozen
     * decision), so hot paths are not slowed by key bookkeeping.
     */
    public const LAST_USED_THROTTLE_MINUTES = 5;

    /**
     * Issue a new key for the user: returns the plaintext key — shown
     * exactly once, never stored — next to the stored row, which carries
     * only the key's SHA-256 hash and the non-secret display prefix.
     *
     * @param  list<ApiScope>  $scopes
     * @return array{0: string, 1: self}
     */
    public static function issue(User $user, ?string $name, array $scopes, ?CarbonImmutable $expiresAt = null): array
    {
        $plainKey = self::KEY_PREFIX.self::randomSegment();

        $key = $user->apiKeys()->make([
            'name' => $name,
            'scopes' => array_map(static fn (ApiScope $scope): string => $scope->value, $scopes),
            'expires_at' => $expiresAt,
        ]);

        // Direct assignment: the hash and prefix are derived here, never
        // fillable from user input.
        $key->key_hash = hash('sha256', $plainKey);
        $key->prefix = substr($plainKey, 0, strlen(self::KEY_PREFIX) + self::PREFIX_SEGMENT_LENGTH);
        $key->save();

        return [$plainKey, $key];
    }

    /**
     * The row whose hash matches the given plaintext key, or null when no
     * key matches. Plaintext keys are never stored, so lookup hashes the
     * candidate and compares.
     */
    public static function findByKey(string $plainKey): ?self
    {
        return static::query()
            ->where('key_hash', hash('sha256', $plainKey))
            ->first();
    }

    /**
     * Whether the key carries the given scope.
     */
    public function hasScope(ApiScope $scope): bool
    {
        return in_array($scope->value, $this->scopes, true);
    }

    /**
     * Whether the key's expiry date has passed. Null means no expiry.
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Whether the key has been revoked. Revocation takes effect on the next
     * request; the row is kept for the audit trail.
     */
    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Record a successful use: at most one write per throttle window per
     * key, or immediately when last_used_at is still null (frozen decision).
     */
    public function touchLastUsed(): void
    {
        if ($this->last_used_at !== null
            && $this->last_used_at->gt(now()->subMinutes(self::LAST_USED_THROTTLE_MINUTES))) {
            return;
        }

        $this->last_used_at = now();
        $this->save();
    }

    /**
     * The user who owns (and is acted for by) this key.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * A fresh 256-bit random segment as url-safe base64 (43 characters,
     * padding stripped) — the ≥32-character, ≥128-bit high-entropy core of
     * every key (issue #148 format decision).
     */
    private static function randomSegment(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::RANDOM_BYTES)), '+/', '-_'), '=');
    }
}
