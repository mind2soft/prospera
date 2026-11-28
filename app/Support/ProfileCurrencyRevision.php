<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\FinancialProfile;
use App\Security\Amounts\AmountKeyRing;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ProfileCurrencyRevision
{
    public const HEADER = 'X-Prospera-Currency-Revision';

    /**
     * Hold the denomination stable across all money queries and JSON serialization.
     * The caller must already have authorized access to the bound resource.
     *
     * @param  Closure(FinancialProfile): JsonResponse  $read
     */
    public static function snapshot(Request $request, int $profileId, Closure $read): JsonResponse
    {
        return DB::transaction(function () use ($request, $profileId, $read): JsonResponse {
            $profile = FinancialProfile::query()->whereKey($profileId)->sharedLock()->firstOrFail();
            Gate::authorize('view', $profile);
            self::check($request, $profile);
            app(AmountKeyRing::class)->forget($profile->id);

            return $read($profile);
        });
    }

    /** Read after taking the ledger/budget root, which also gates conversion. */
    public static function checkForProfileId(Request $request, int $profileId): void
    {
        self::check($request, FinancialProfile::query()->findOrFail($profileId));
    }

    public static function check(Request $request, FinancialProfile $profile): void
    {
        if ($profile->currency_revision !== 0
            && $request->header(self::HEADER) !== "{$profile->id}:{$profile->currency_revision}") {
            self::reject();
        }
    }

    public static function reject(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => __('Reload this page before saving financial changes.'),
            'code' => 'profile_currency_changed',
        ], 428));
    }
}
