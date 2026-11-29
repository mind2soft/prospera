<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;

enum DashboardPeriod: string
{
    case Day = '1d';
    case Week = '1w';
    case Month = '1m';
    case Quarter = '3m';
    case HalfYear = '6m';
    case Year = '1y';

    public function window(CarbonImmutable $today): DashboardWindow
    {
        $to = $today->startOfDay();
        [$from, $resolution] = match ($this) {
            self::Day => [$to, 'day'],
            self::Week => [$to->subDays(6), 'day'],
            self::Month => [$to->subDays(29), 'day'],
            self::Quarter => [$to->subMonthsNoOverflow(3), 'week'],
            self::HalfYear => [$to->subMonthsNoOverflow(6), 'week'],
            self::Year => [$to->subMonthsNoOverflow(12), 'month'],
        };

        return new DashboardWindow($from, $to, $resolution);
    }
}
