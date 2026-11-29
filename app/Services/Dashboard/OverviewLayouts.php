<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\DashboardOverview;
use App\Models\Envelope;
use App\Models\FinancialProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;

/** @phpstan-import-type WidgetConfig from DashboardOverview */
final readonly class OverviewLayouts
{
    public function __construct(private OverviewEnvelopes $envelopes, private OverviewWidgetValidator $validator) {}

    /** The caller holds a shared profile lock and has verified membership. */
    public function load(User $user, FinancialProfile $profile, bool $write = false): DashboardOverview
    {
        $query = DashboardOverview::forUserAndProfile($user->id, $profile->id);
        $layout = (clone $query)->when($write, fn (Builder $builder) => $builder->lockForUpdate())->first();

        if ($layout !== null) {
            return $layout;
        }

        // First access can race: only the winner seeds the durable row. The
        // loser never tries a plain INSERT that would abort a PG transaction.
        DashboardOverview::query()->insertOrIgnore([
            'user_id' => $user->id,
            'financial_profile_id' => $profile->id,
            'revision' => 1,
            'period' => DashboardPeriod::Month->value,
            'widgets' => json_encode($this->starterWidgets($user), JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $query->when($write, fn (Builder $builder) => $builder->lockForUpdate())->firstOrFail();
    }

    /** @param list<mixed> $widgets */
    public function save(User $user, FinancialProfile $profile, int $expectedRevision, DashboardPeriod $period, array $widgets, ?int $expectedId = null): DashboardOverview
    {
        $layout = $this->load($user, $profile, write: true);
        $this->ensureRevision($layout, $expectedRevision, expectedId: $expectedId);

        $layout->update([
            'revision' => $layout->revision + 1,
            'period' => $period,
            'widgets' => $this->validator->validate($widgets, $layout->widgets, $user),
        ]);

        return $layout;
    }

    public function ensureRevision(DashboardOverview $layout, int $revision, ?DashboardPeriod $period = null, ?int $expectedId = null): void
    {
        if (($expectedId !== null && $expectedId !== $layout->id) || $revision !== $layout->revision || ($period !== null && $period !== $layout->period)) {
            throw new HttpResponseException(response()->json([
                'message' => __('This layout was changed elsewhere. Reload the dashboard to see the latest layout.'),
                'layout_id' => $layout->id,
                'revision' => $layout->revision,
                'period' => $layout->period->value,
            ], 409)->header('Cache-Control', 'private, no-store'));
        }
    }

    /** @return array{layout_id: int, revision: int, period: string, widgets: list<WidgetConfig|array{id: string, column_width: int, status: 'restricted'}>} */
    public function serialize(DashboardOverview $layout, User $user): array
    {
        $visible = $this->envelopes->visibleForWidgets($user, $layout->widgets);
        $widgets = [];

        foreach ($layout->widgets as $widget) {
            $widgets[] = $this->envelopes->selectedIds($widget, $visible) === null
                ? ['id' => $widget['id'], 'column_width' => $widget['column_width'], 'status' => 'restricted']
                : $widget;
        }

        return ['layout_id' => $layout->id, 'revision' => $layout->revision, 'period' => $layout->period->value, 'widgets' => $widgets];
    }

    /** @return list<WidgetConfig> */
    private function starterWidgets(User $user): array
    {
        $limit = OverviewWidgetValidator::MAX_ENVELOPES;
        $coMembers = FinancialProfile::coMemberIdsOf($user->id);
        $directions = ['revenue' => [], 'expense' => []];

        // Metadata-only co-member envelopes are not candidates unless there
        // is an explicit grant. Re-check each grant's effective permission.
        foreach (Envelope::query()
            ->where(fn (Builder $query) => $query->where('user_id', $user->id)
                ->orWhereHas('permissions', fn (Builder $permissions) => $permissions->where('user_id', $user->id)))
            ->with(['permissions' => fn ($query) => $query->where('user_id', $user->id)])
            ->lazyById(100) as $envelope) {
            if (count($directions[$envelope->type]) < $limit && $this->envelopes->canView($user, $envelope, $coMembers)) {
                $directions[$envelope->type][] = ['kind' => 'envelope', 'envelope_id' => $envelope->id];
            }

            if (count($directions['revenue']) === $limit && count($directions['expense']) === $limit) {
                break;
            }
        }

        $income = $directions['revenue'];
        $expenses = $directions['expense'];
        $incomeCount = max(intdiv($limit, 2), $limit - count($expenses));
        $income = array_slice($income, 0, $incomeCount);
        $expenses = array_slice($expenses, 0, $limit - count($income));
        $combined = array_merge($income, $expenses);

        return [
            $this->starter('summary', 'income', 1, $income),
            $this->starter('summary', 'expenses', 1, $expenses),
            $this->starter('summary', 'net', 1, $combined),
            $this->starter('cash_flow', 'bars', 3, $combined),
            $this->starter('spending_breakdown', 'bar', 2, $expenses),
        ];
    }

    /**
     * @param  WidgetConfig['selection']  $selection
     * @return WidgetConfig
     */
    private function starter(string $type, string $view, int $width, array $selection): array
    {
        return [
            'id' => (string) Str::uuid(), 'type' => $type, 'view_type' => $view, 'column_width' => $width,
            'title' => null, 'budget_overlay' => false, 'selection' => $selection,
        ];
    }
}
