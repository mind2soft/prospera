<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\DashboardOverview;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type WidgetConfig from DashboardOverview
 * @phpstan-import-type SelectionItem from DashboardOverview
 */
final readonly class OverviewWidgetValidator
{
    public const MAX_WIDGETS = 20;

    public const MAX_ENVELOPES = 50;

    private const VIEWS = [
        'summary' => ['income', 'expenses', 'net'],
        'cash_flow' => ['bars', 'line'],
        'spending_breakdown' => ['bar', 'donut'],
        'envelope_trend' => ['line', 'bars'],
    ];

    public function __construct(private OverviewEnvelopes $envelopes) {}

    /**
     * @param  list<mixed>  $input
     * @param  list<WidgetConfig>  $existing
     * @return list<WidgetConfig>
     */
    public function validate(array $input, array $existing, User $user): array
    {
        $byId = array_column($existing, null, 'id');
        $seen = [];
        $normalized = [];
        $changed = [];

        foreach ($input as $index => $item) {
            if (! is_array($item)) {
                throw $this->invalid($index);
            }

            if (array_key_exists('id', $item)) {
                $id = $item['id'];

                if (! is_string($id) || ! isset($byId[$id]) || isset($seen[$id])) {
                    throw $this->invalid($index);
                }

                $seen[$id] = true;

                // An opaque reference lets clients reorder, remove other widgets,
                // or change the range without ever reading a restricted definition.
                if (count($item) === 1) {
                    $normalized[$index] = $byId[$id];

                    continue;
                }
            } else {
                $id = (string) Str::uuid();
            }

            $normalized[$index] = $changed[$index] = $this->widget($index, $item, $id);
        }

        $visible = $this->envelopes->visibleForWidgets($user, array_values($changed));

        foreach ($changed as $index => $widget) {
            if ($this->envelopes->selectedIds($widget, $visible) === null) {
                throw ValidationException::withMessages([
                    "widgets.{$index}.selection" => __('Select available envelopes without duplicates. Envelopes in a group must have the same direction.'),
                ]);
            }
        }

        return array_values($normalized);
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return WidgetConfig
     */
    private function widget(int $index, array $item, string $id): array
    {
        $type = $item['type'] ?? null;
        $view = $item['view_type'] ?? null;
        $width = $item['column_width'] ?? null;
        $title = $item['title'] ?? null;
        $overlay = $item['budget_overlay'] ?? false;
        $selection = $item['selection'] ?? null;

        if (array_diff_key($item, array_flip(['id', 'type', 'view_type', 'column_width', 'title', 'budget_overlay', 'selection'])) !== []
            || ! is_string($type) || ! isset(self::VIEWS[$type]) || ! in_array($view, self::VIEWS[$type], true)
            || ! is_int($width) || $width < 1 || $width > 5
            || ($title !== null && (! is_string($title) || mb_strlen(trim($title)) > 60))
            || ! is_bool($overlay) || ($overlay && $type !== 'spending_breakdown')
            || ! is_array($selection) || ! array_is_list($selection) || count($selection) > self::MAX_ENVELOPES
            || ($view === 'donut' && count($selection) > 6)) {
            throw $this->invalid($index);
        }

        $items = [];
        $count = 0;

        foreach ($selection as $entry) {
            $normalized = $this->selectionItem($index, $entry);
            $count += $normalized['kind'] === 'envelope' ? 1 : count($normalized['envelope_ids']);

            if ($count > self::MAX_ENVELOPES) {
                throw $this->invalid($index);
            }

            $items[] = $normalized;
        }

        return [
            'id' => $id, 'type' => $type, 'view_type' => $view, 'column_width' => $width,
            'title' => $title === null || trim($title) === '' ? null : trim($title),
            'budget_overlay' => $overlay, 'selection' => $items,
        ];
    }

    /** @return SelectionItem */
    private function selectionItem(int $index, mixed $item): array
    {
        if (! is_array($item)) {
            throw $this->invalid($index);
        }

        $kind = $item['kind'] ?? null;
        $id = $item['envelope_id'] ?? null;

        if ($kind === 'envelope' && count($item) === 2 && is_int($id) && $id > 0) {
            return ['kind' => 'envelope', 'envelope_id' => $id];
        }

        $ids = $item['envelope_ids'] ?? null;
        $name = $item['name'] ?? null;

        if ($kind !== 'group' || count($item) !== 3 || ! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 60
            || ! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > self::MAX_ENVELOPES) {
            throw $this->invalid($index);
        }

        foreach ($ids as $member) {
            if (! is_int($member) || $member < 1) {
                throw $this->invalid($index);
            }
        }

        return ['kind' => 'group', 'name' => trim($name), 'envelope_ids' => $ids];
    }

    private function invalid(int $index): ValidationException
    {
        return ValidationException::withMessages(["widgets.{$index}" => __('The widget configuration is invalid.')]);
    }
}
