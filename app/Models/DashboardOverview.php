<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Dashboard\DashboardPeriod;
use App\Services\Dashboard\WidgetSelection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-import-type SelectionItem from WidgetSelection
 *
 * @phpstan-type WidgetConfig array{id: string, type: string, title: string|null, view_type: string, column_width: int, selection: list<SelectionItem>, budget_overlay: bool}
 *
 * @property int $revision
 * @property DashboardPeriod $period
 * @property list<WidgetConfig> $widgets
 */
final class DashboardOverview extends Model
{
    protected $fillable = ['revision', 'period', 'widgets'];

    protected $casts = [
        'revision' => 'integer',
        'period' => DashboardPeriod::class,
        'widgets' => 'array',
    ];

    /** @return Builder<static> */
    public static function forUserAndProfile(int $userId, int $profileId): Builder
    {
        return self::query()->where('user_id', $userId)->where('financial_profile_id', $profileId);
    }
}
