<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\DashboardOverview;
use App\Models\Envelope;
use App\Models\FinancialProfile;
use App\Models\User;
use App\Services\ResourcePermissions;
use Illuminate\Support\Collection;

/**
 * @phpstan-import-type WidgetConfig from DashboardOverview
 * @phpstan-import-type SelectionItem from DashboardOverview
 */
final class OverviewEnvelopes
{
    /**
     * @param  list<WidgetConfig>  $widgets
     * @return Collection<int, Envelope>
     */
    public function visibleForWidgets(User $user, array $widgets, bool $lock = false): Collection
    {
        $ids = [];

        foreach ($widgets as $widget) {
            foreach ($widget['selection'] as $item) {
                foreach (self::ids($item) as $id) {
                    $ids[$id] = true;
                }
            }
        }

        $envelopes = SelectionEnvelopes::loadFor($user, array_keys($ids), $lock);
        $coMembers = FinancialProfile::coMemberIdsOf($user->id);

        return $envelopes->filter(fn (Envelope $envelope): bool => $this->canView($user, $envelope, $coMembers));
    }

    /**
     * @param  Collection<int, int>  $coMembers
     */
    public function canView(User $user, Envelope $envelope, Collection $coMembers): bool
    {
        return ResourcePermissions::isAtLeast($envelope->permissionFor($user, $coMembers), ResourcePermissions::VIEWER);
    }

    /**
     * @param  WidgetConfig  $widget
     * @param  Collection<int, Envelope>  $visible
     * @return list<int>|null null means the whole definition is unavailable
     */
    public function selectedIds(array $widget, Collection $visible): ?array
    {
        $ids = [];

        foreach ($widget['selection'] as $item) {
            $direction = null;

            foreach (self::ids($item) as $id) {
                $envelope = $visible->get($id);

                if ($envelope === null || isset($ids[$id])
                    || ($direction !== null && $envelope->type !== $direction)
                    || ! $this->acceptsDirection($widget['type'], $widget['view_type'], $envelope->type)) {
                    return null;
                }

                $direction = $envelope->type;
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    private function acceptsDirection(string $type, string $view, string $direction): bool
    {
        return match (true) {
            $type === 'spending_breakdown', $type === 'summary' && $view === 'expenses' => $direction === 'expense',
            $type === 'summary' && $view === 'income' => $direction === 'revenue',
            default => true,
        };
    }

    /**
     * @param  SelectionItem  $item
     * @return list<int>
     */
    private static function ids(array $item): array
    {
        return $item['kind'] === 'envelope' ? [$item['envelope_id']] : $item['envelope_ids'];
    }
}
