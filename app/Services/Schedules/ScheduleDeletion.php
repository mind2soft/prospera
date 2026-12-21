<?php

declare(strict_types=1);

namespace App\Services\Schedules;

use App\Models\Envelope;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Soft-delete a schedule (docs/scheduled-transactions.md). Schedules never
 * record transactions, so no ledger rows are touched: the envelope lock
 * serializes against concurrent envelope changes (docs/financial-locking.md),
 * then ownership is rechecked on the fresh locked row before the schedule
 * leaves.
 */
final class ScheduleDeletion
{
    /**
     * @param  Closure(Envelope): mixed  $authorize  rechecks ownership on the fresh locked envelope
     */
    public function delete(int $envelopeId, int $scheduleId, Closure $authorize): void
    {
        DB::transaction(function () use ($envelopeId, $scheduleId, $authorize): void {
            $envelope = Envelope::query()->whereKey($envelopeId)->lockForUpdate()->firstOrFail();
            $authorize($envelope);
            $envelope->schedules()->whereKey($scheduleId)->lockForUpdate()->firstOrFail()->delete();
        });
    }
}
