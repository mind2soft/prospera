<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final readonly class DashboardWindow
{
    /** @param 'day'|'week'|'month' $resolution */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $resolution,
    ) {}

    /** @return list<array{from: string, to: string}> */
    public function buckets(): array
    {
        $buckets = [];
        $cursor = $this->from;

        while ($cursor->lte($this->to)) {
            $end = match ($this->resolution) {
                'day' => $cursor,
                'week' => $cursor->endOfWeek(CarbonInterface::SUNDAY)->startOfDay(),
                'month' => $cursor->endOfMonth()->startOfDay(),
            };

            $buckets[] = ['from' => $cursor->toDateString(), 'to' => $end->min($this->to)->toDateString()];
            $cursor = $end->addDay();
        }

        return $buckets;
    }

    /** The clipped bucket's first date, which also serves as its response key. */
    public function bucketKey(CarbonInterface $date): string
    {
        $start = match ($this->resolution) {
            'day' => $date,
            'week' => $date->copy()->startOfWeek(CarbonInterface::MONDAY),
            'month' => $date->copy()->startOfMonth(),
        };

        return max($start->toDateString(), $this->from->toDateString());
    }
}
