<?php

declare(strict_types=1);

namespace App\Services\Schedules;

use App\Models\EnvelopeSchedule;
use App\Models\ProfileScheduleAmount;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ProfileScheduleAmounts
{
    /** Includes draft allocations and closed/pending-delete ledger history. */
    public static function envelopeReferences(?int $profileId = null, ?int $envelopeId = null): Builder
    {
        $budgets = DB::table('budget_envelopes')
            ->join('budgets', 'budgets.id', '=', 'budget_envelopes.budget_id')
            ->select('budgets.profile_id', 'budget_envelopes.envelope_id');
        $transactions = DB::table('transactions')
            ->join('ledgers', 'ledgers.id', '=', 'transactions.ledger_id')
            ->select('ledgers.profile_id', 'transactions.envelope_id');
        if ($profileId !== null) {
            $budgets->where('budgets.profile_id', $profileId);
            $transactions->where('ledgers.profile_id', $profileId);
        }
        if ($envelopeId !== null) {
            $budgets->where('budget_envelopes.envelope_id', $envelopeId);
            $transactions->where('transactions.envelope_id', $envelopeId);
        }

        return $budgets->union($transactions);
    }

    public static function read(EnvelopeSchedule $schedule, ?int $profileId): int
    {
        if ($profileId !== null) {
            $scoped = ProfileScheduleAmount::query()
                ->where('profile_id', $profileId)->where('schedule_id', $schedule->id)->first();
            if ($scoped !== null) {
                return $scoped->amount;
            }
        }

        return $schedule->amount;
    }

    /** Caller holds the profile and envelope serialization roots. */
    public static function write(EnvelopeSchedule $schedule, int $profileId, int $amount): void
    {
        $row = ProfileScheduleAmount::query()->firstOrNew([
            'profile_id' => $profileId,
            'schedule_id' => $schedule->id,
        ]);
        $row->amount = $amount;
        if (! $row->saveQuietly()) {
            throw new RuntimeException('Could not persist the profile schedule amount.');
        }
    }
}
