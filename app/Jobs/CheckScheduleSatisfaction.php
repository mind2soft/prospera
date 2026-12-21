<?php

namespace App\Jobs;

use App\Models\EnvelopeSchedule;
use App\Models\Transaction;
use App\Services\Schedules\ProfileScheduleAmounts;
use App\Services\Schedules\ScheduleOccurrenceResolver;
use App\Services\Schedules\ScheduleRule;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The reset half of the schedule notifications (issue #162,
 * docs/scheduled-transactions.md): a manual transaction recorded within
 * **max($1, 1% of the scheduled amount)** of a schedule's amount satisfies
 * that schedule's closest occurrence — the occurrence's state is marked
 * satisfied, suppressing the upcoming and passed announcements for it.
 * Dispatched **after commit** from the recording endpoint (the job is also
 * marked afterCommit), so a rolled-back insert never resets anything.
 *
 * Receives the transaction's ID only — the row is re-loaded here and every
 * value re-resolved: a transaction deleted between the record and this run
 * simply skips, and a row with no author (`user_id` null — e.g. a legacy
 * row the scheduled-transactions migration converted for an envelope whose
 * owner no longer exists) never resets anything: the issue counts
 * **manual** transactions only. The expected amount is the
 * profile-scoped schedule amount (a published budget may override the
 * template default); SQL never computes on encrypted amounts.
 */
class CheckScheduleSatisfaction implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Occurrences pair with a recording within this many days on either side of its date. */
    private const PAIRING_WINDOW_DAYS = 31;

    /** The tolerance floor: $1, in minor units. */
    private const MIN_TOLERANCE_MINOR = 100;

    /** The tolerance percentage: 1% of the scheduled amount (divisor of 100 = percentage points). */
    private const TOLERANCE_PERCENT_DIVISOR = 100;

    /**
     * Create a new job instance.
     *
     * @param  int  $transactionId  the freshly recorded manual transaction
     */
    public function __construct(
        public readonly int $transactionId,
    ) {
        // Dispatched after commit: the check reads the committed recording
        // and writes the satisfaction state, which must survive the
        // recording's commit.
        $this->afterCommit();
    }

    public function handle(): void
    {
        $transaction = Transaction::query()->find($this->transactionId);

        if ($transaction === null || $transaction->user_id === null) {
            // Deleted before the queue ran, or an unattributable row:
            // nothing was manually recorded — no reset.
            return;
        }

        $this->satisfy($transaction);
    }

    private function satisfy(Transaction $transaction): void
    {
        $schedules = EnvelopeSchedule::query()
            ->where('envelope_id', $transaction->envelope_id)
            ->orderBy('id')
            ->get();

        if ($schedules->isEmpty()) {
            return;
        }

        $profileId = $transaction->ledger?->profile_id;
        $recordedMinor = abs($transaction->amountMinorUnits());
        $eventDay = ScheduleRule::parseDate($transaction->event_at->toDateString());
        $from = $eventDay->subDays(self::PAIRING_WINDOW_DAYS)->toDateString();
        $to = $eventDay->addDays(self::PAIRING_WINDOW_DAYS)->toDateString();

        /** @var array{EnvelopeSchedule, string, int}|null $best schedule, date, distance */
        $best = null;

        foreach ($schedules as $schedule) {
            try {
                $expectedMinor = abs(ProfileScheduleAmounts::read($schedule, $profileId));
                $tolerance = max(
                    self::MIN_TOLERANCE_MINOR,
                    intdiv($expectedMinor, self::TOLERANCE_PERCENT_DIVISOR),
                );

                // Inclusive boundary: a recording exactly at the tolerance
                // still resets (the issue's "$45.50 resets within $1").
                if (abs($recordedMinor - $expectedMinor) > $tolerance) {
                    continue;
                }

                foreach (app(ScheduleOccurrenceResolver::class)->resolve($schedule->rule(), $from, $to) as $date) {
                    // Chronological order: the strict "<" keeps the earlier
                    // date on a tie, and the explicit id order makes the
                    // first schedule (ascending ids) win a cross-schedule
                    // tie — one transaction resets at most one occurrence.
                    $distance = abs((int) $eventDay->diffInDays(ScheduleRule::parseDate($date), false));

                    if ($best === null || $distance < $best[2]) {
                        $best = [$schedule, $date, $distance];
                    }
                }
            } catch (Throwable $exception) {
                // One unreadable or drifted schedule must not abort the
                // others — the same isolation as the daily command: it
                // simply does not satisfy on this recording.
                report($exception);
            }
        }

        if ($best === null) {
            return;
        }

        [$schedule, $date] = $best;

        // Insert-or-adopt, idempotent under job retries and concurrent
        // daily runs: the unique index is the row identity, and the update
        // only ever stamps a flag that is still unset.
        DB::table('schedule_occurrence_notifications')->insertOrIgnore([
            'schedule_id' => $schedule->id,
            'occurrence_date' => $date,
            'satisfied_at' => now(),
        ]);
        DB::table('schedule_occurrence_notifications')
            ->where('schedule_id', $schedule->id)
            ->where('occurrence_date', $date)
            ->whereNull('satisfied_at')
            ->update(['satisfied_at' => now()]);
    }
}
