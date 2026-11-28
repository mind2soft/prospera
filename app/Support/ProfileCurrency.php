<?php

declare(strict_types=1);

namespace App\Support;

final class ProfileCurrency
{
    /** The currencies offered by the profile setup picker. */
    public const SUPPORTED = ['CAD', 'USD', 'EUR', 'GBP', 'CHF', 'AUD', 'JPY', 'CNY'];

    public static function forLocale(?string $locale): string
    {
        return $locale === 'fr' ? 'EUR' : 'USD';
    }
}
