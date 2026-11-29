<?php

declare(strict_types=1);

namespace Tests\Unit\Dashboard;

use App\Services\Dashboard\DashboardPeriod;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DashboardPeriodTest extends TestCase
{
    /** @return iterable<string, array{DashboardPeriod, string, string, int}> */
    public static function ranges(): iterable
    {
        yield 'today only' => [DashboardPeriod::Day, '2024-08-31', 'day', 1];
        yield 'seven dates' => [DashboardPeriod::Week, '2024-08-25', 'day', 7];
        yield 'thirty dates' => [DashboardPeriod::Month, '2024-08-02', 'day', 30];
        yield 'quarter, ISO weeks' => [DashboardPeriod::Quarter, '2024-05-31', 'week', 14];
        yield 'half year clamps to leap day' => [DashboardPeriod::HalfYear, '2024-02-29', 'week', 27];
        yield 'year includes partial months at both ends' => [DashboardPeriod::Year, '2023-08-31', 'month', 13];
    }

    #[DataProvider('ranges')]
    public function test_window_has_contiguous_clipped_buckets(DashboardPeriod $period, string $from, string $resolution, int $count): void
    {
        $today = CarbonImmutable::parse('2024-08-31 22:45:00')->locale('en_US');
        $window = $period->window($today);
        $buckets = $window->buckets();

        $this->assertSame($resolution, $window->resolution);
        $this->assertCount($count, $buckets);
        $this->assertSame($from, $buckets[0]['from']);
        $this->assertSame('2024-08-31', $buckets[$count - 1]['to']);

        $cursor = $window->from;

        foreach ($buckets as $index => $bucket) {
            $this->assertSame($cursor->toDateString(), $bucket['from']);
            $this->assertSame($bucket['from'], $window->bucketKey($cursor));
            $end = CarbonImmutable::parse($bucket['to']);
            $this->assertSame($bucket['from'], $window->bucketKey($end));
            if ($index < $count - 1 && $resolution === 'week') {
                $this->assertTrue($end->isSunday());
            }
            $cursor = $end->addDay();
        }
    }

    public function test_trailing_year_clamps_leap_day(): void
    {
        $window = DashboardPeriod::Year->window(CarbonImmutable::parse('2024-02-29'));

        $this->assertSame('2023-02-28', $window->from->toDateString());
    }
}
