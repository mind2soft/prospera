<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Budget;
use App\Models\BudgetEnvelope;
use App\Security\Amounts\AmountKeyRing;
use Illuminate\Database\Eloquent\Builder;

final readonly class OverviewBudgetAllocations
{
    public function __construct(private AmountKeyRing $keys) {}

    /**
     * Sum full allocations from the published budgets for months touched by
     * the window. Missing allocations stay absent (not a zero budget).
     *
     * @param  list<int>  $envelopeIds
     * @return array<int, int>
     */
    public function totals(int $profileId, DashboardWindow $window, array $envelopeIds): array
    {
        if ($envelopeIds === []) {
            return [];
        }

        $budgetIds = Budget::query()->where('profile_id', $profileId)->whereNotNull('published_at')
            ->where(function (Builder $query) use ($window): void {
                for ($cursor = $window->from->startOfMonth(); $cursor->lte($window->to); $cursor = $cursor->addMonth()) {
                    $query->orWhere(fn (Builder $month) => $month
                        ->where('effective_year', $cursor->year)->where('effective_month', $cursor->month));
                }
            })->get(['id'])->map(static fn (Budget $budget): int => $budget->id);

        if ($budgetIds->isEmpty()) {
            return [];
        }

        $this->keys->rememberBudgetProfiles($budgetIds, $profileId);
        $totals = [];

        foreach (BudgetEnvelope::query()->whereIn('budget_id', $budgetIds)
            ->whereIntegerInRaw('envelope_id', $envelopeIds)->lazyById(500) as $allocation) {
            $id = $allocation->envelope_id;
            // Published budget allocations are signed whole currency units;
            // return them in the same minor units as the transaction series.
            $totals[$id] = ($totals[$id] ?? 0) + $allocation->amount * 100;
        }

        return $totals;
    }
}
