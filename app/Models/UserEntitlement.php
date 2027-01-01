<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operator-granted entitlement (issue #148): one row grants a plan key
 * from the config/tiers.php catalog to a user, optionally until an expiry
 * date. Rows are created and revoked only through the entitlements artisan
 * commands — there is no self-service surface (frozen decision: grants are
 * operator acts, never payments). A grant is *active* while it is neither
 * revoked (revoked_at null) nor expired (expires_at null or in the future);
 * User::hasEntitlement() checks exactly that state.
 *
 * @property int $id
 * @property int $user_id
 * @property string $plan
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property string|null $revoked_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['user_id', 'plan', 'expires_at'])]
class UserEntitlement extends Model
{
    /**
     * A grant currently in force: not revoked and not expired. Revoked rows
     * are kept for the audit trail, so expiry alone never re-activates them.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('revoked_at')
            ->where(
                fn (Builder $query): Builder => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now()),
            );
    }

    /**
     * The user this grant belongs to.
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
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }
}
