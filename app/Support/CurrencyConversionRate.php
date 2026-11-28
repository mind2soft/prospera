<?php

declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final readonly class CurrencyConversionRate
{
    // Bound the size of a decimal before it reaches arbitrary-precision math.
    public const PATTERN = '/^(?:0|[1-9][0-9]{0,17})(?:\.[0-9]{1,18})?$/D';

    private BigDecimal $value;

    public function __construct(string $rate)
    {
        if (! preg_match(self::PATTERN, $rate) || ! ($value = BigDecimal::of($rate))->isPositive()) {
            throw ValidationException::withMessages(['rate' => __('Enter a positive decimal conversion rate.')]);
        }

        $this->value = $value;
    }

    public function convert(int $amount, int $limit): int
    {
        $rounded = $this->value->multipliedBy($amount)->toScale(0, RoundingMode::HalfUp);
        if ($rounded->abs()->isGreaterThan($limit)) {
            throw ValidationException::withMessages(['rate' => __('This rate would create an amount above the supported limit.')]);
        }

        return $rounded->toInt();
    }
}
