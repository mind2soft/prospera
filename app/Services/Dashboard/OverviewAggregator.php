<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\DashboardOverview;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\User;
use Carbon\CarbonImmutable;
use LogicException;
use stdClass;

/**
 * @phpstan-type EnvelopeResult array{id: int, name: string, direction: string, amounts_minor: list<string>, allocation_minor?: string}
 * @phpstan-type WidgetResult array{status: 'restricted'}|array{status: 'available', envelopes: list<EnvelopeResult>}
 */
final readonly class OverviewAggregator
{
    public function __construct(
        private OverviewEnvelopes $envelopes,
        private OverviewTransactionScan $transactions,
        private OverviewBudgetAllocations $budget,
    ) {}

    /**
     * The caller has verified membership and the currency revision under a
     * shared profile lock. Widget definitions come only from its saved layout.
     *
     * @return array{period: string, revision: int, currency: string, from: string, to: string, resolution: string, buckets: list<array{from: string, to: string}>, ledger_boundaries: array{starts: list<string>, ends: list<string>}, widgets: array<string, WidgetResult>|stdClass}
     */
    public function data(DashboardOverview $layout, FinancialProfile $profile, User $user, CarbonImmutable $today): array
    {
        $window = $layout->period->window($today);
        $buckets = $window->buckets();
        $bucketStarts = array_column($buckets, 'from');
        $visible = $this->envelopes->visibleForWidgets($user, $layout->widgets, lock: true);
        $selections = [];
        $required = [];
        $overlays = [];
        $hasTimeline = false;

        foreach ($layout->widgets as $widget) {
            $selected = $selections[$widget['id']] = $this->envelopes->selectedIds($widget, $visible);

            if ($selected === null) {
                continue;
            }

            $hasTimeline = $hasTimeline || in_array($widget['type'], ['cash_flow', 'envelope_trend'], true);

            foreach ($selected as $id) {
                $required[$id] = true;

                if ($widget['budget_overlay']) {
                    $overlays[$id] = true;
                }
            }
        }

        $actual = $this->transactions->totals($profile->id, $window, array_keys($required));
        $budget = $this->budget->totals($profile->id, $window, array_keys($overlays));
        $results = [];

        foreach ($layout->widgets as $widget) {
            $ids = $selections[$widget['id']];

            if ($ids === null) {
                $results[$widget['id']] = ['status' => 'restricted'];

                continue;
            }

            $rows = [];

            foreach ($ids as $id) {
                $envelope = $visible->get($id) ?? throw new LogicException('The authorized envelope is missing.');
                $row = [
                    'id' => $id, 'name' => $envelope->name, 'direction' => $envelope->type,
                    'amounts_minor' => array_map(static fn (string $start): string => (string) ($actual[$id][$start] ?? 0), $bucketStarts),
                ];

                if ($widget['budget_overlay'] && isset($budget[$id])) {
                    $row['allocation_minor'] = (string) $budget[$id];
                }

                $rows[] = $row;
            }

            $results[$widget['id']] = ['status' => 'available', 'envelopes' => $rows];
        }

        return [
            'period' => $layout->period->value, 'revision' => $layout->revision, 'currency' => $profile->currency,
            'from' => $window->from->toDateString(), 'to' => $window->to->toDateString(),
            'resolution' => $window->resolution, 'buckets' => $buckets,
            'ledger_boundaries' => $hasTimeline ? [
                'starts' => $this->boundaryDates($profile->id, $window, 'start_date'),
                'ends' => $this->boundaryDates($profile->id, $window, 'end_date'),
            ] : ['starts' => [], 'ends' => []],
            'widgets' => $results === [] ? new stdClass : $results,
        ];
    }

    /**
     * @param  'start_date'|'end_date'  $column
     * @return list<string>
     */
    private function boundaryDates(int $profileId, DashboardWindow $window, string $column): array
    {
        $dates = Ledger::query()->where('profile_id', $profileId)
            ->where($column, '>=', $window->from->toDateString())
            ->where($column, '<', $window->to->addDay()->toDateString())
            ->distinct()->orderBy($column)->get([$column]);
        $boundaries = [];

        foreach ($dates as $ledger) {
            $boundaries[$ledger->{$column}->toDateString()] = true;
        }

        return array_keys($boundaries);
    }
}
