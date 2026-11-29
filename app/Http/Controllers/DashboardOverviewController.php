<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Dashboard\DashboardOverviewDataRequest;
use App\Http\Requests\Dashboard\SaveDashboardOverviewRequest;
use App\Models\FinancialProfile;
use App\Models\User;
use App\Services\Dashboard\DashboardPeriod;
use App\Services\Dashboard\OverviewAggregator;
use App\Services\Dashboard\OverviewLayouts;
use App\Support\DashboardViewIdentity;
use App\Support\ProfileCurrencyRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final readonly class DashboardOverviewController
{
    public function __construct(private OverviewLayouts $layouts, private OverviewAggregator $aggregator) {}

    public function index(Request $request, FinancialProfile $profile): JsonResponse
    {
        $user = $this->user($request);

        return DB::transaction(function () use ($profile, $user): JsonResponse {
            $locked = $this->lockProfile($profile);

            return $this->json($this->layouts->serialize($this->layouts->load($user, $locked), $user));
        });
    }

    public function save(SaveDashboardOverviewRequest $request, FinancialProfile $profile): JsonResponse
    {
        $user = $this->user($request);

        return DB::transaction(function () use ($request, $profile, $user): JsonResponse {
            $layout = $this->layouts->save(
                $user,
                $this->lockProfile($profile),
                $request->integer('expected_revision'),
                DashboardPeriod::from($request->string('period')->toString()),
                array_values($request->array('widgets')),
                $request->has('layout_id') ? $request->integer('layout_id') : null,
            );

            return $this->json($this->layouts->serialize($layout, $user));
        });
    }

    public function data(DashboardOverviewDataRequest $request, FinancialProfile $profile): JsonResponse
    {
        $user = $this->user($request);

        return ProfileCurrencyRevision::snapshot($request, $profile->id, function (FinancialProfile $locked) use ($request, $user): JsonResponse {
            $layout = $this->layouts->load($user, $locked);
            $this->layouts->ensureRevision(
                $layout,
                $request->integer('revision'),
                DashboardPeriod::from($request->string('period')->toString()),
                $request->has('layout_id') ? $request->integer('layout_id') : null,
            );

            return $this->json(['layout_id' => $layout->id] + $this->aggregator->data($layout, $locked, $user, $request->calendar()->today()));
        });
    }

    private function lockProfile(FinancialProfile $profile): FinancialProfile
    {
        $locked = FinancialProfile::query()->whereKey($profile->id)->sharedLock()->firstOrFail();
        Gate::authorize('view', $locked);

        return $locked;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        DashboardViewIdentity::check($request, $user);

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
