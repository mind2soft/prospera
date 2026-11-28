<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\EncryptsAmounts;
use App\Models\Contracts\HasEncryptedAmounts;
use App\Models\Contracts\HasImmutableColumns;
use App\Security\Amounts\AmountContext;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * Signed minor units for one profile using a shared recurrence.
 *
 * @property int $profile_id
 * @property int $schedule_id
 * @property int $amount
 */
final class ProfileScheduleAmount extends Model implements HasEncryptedAmounts, HasImmutableColumns
{
    use EncryptsAmounts;

    public $timestamps = false;

    protected $fillable = ['profile_id', 'schedule_id', 'amount'];

    protected $hidden = ['amount'];

    /** @return Attribute<int, mixed> */
    protected function amount(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): int => $this->decryptStoredAmount('amount', $value),
            set: fn (mixed $value): int => $this->encodeAmount('amount', $value),
        );
    }

    public static function encryptedAmountColumns(): array
    {
        return ['amount'];
    }

    public static function immutableColumns(): array
    {
        return self::amountContextAttributes();
    }

    public static function amountContextAttributes(): array
    {
        return ['profile_id', 'schedule_id'];
    }

    public static function amountContextFor(string $column, array $attributes, int $ownerId): AmountContext
    {
        return new AmountContext('profile_schedule_amounts', $column, $ownerId, [
            's' => AmountContext::id($attributes['schedule_id'] ?? null, 'schedule_id'),
        ]);
    }

    protected function amountKeyOwnerId(array $attributes): int
    {
        return AmountContext::id($attributes['profile_id'] ?? null, 'profile_id');
    }
}
