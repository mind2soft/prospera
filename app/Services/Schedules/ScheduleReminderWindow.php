<?php

declare(strict_types=1);

namespace App\Services\Schedules;

use App\Models\EnvelopeSchedule;
use Carbon\CarbonImmutable;

/**
 * The occurrence windows shared by the two daily schedule runs
 * (docs/scheduled-transactions.md): the reminder window that opens
 * `reminder_days` ahead of an upcoming occurrence (`schedules:remind`,
 * issue #15) and the lookback that catches occurrences which passed
 * during downtime (`schedules:notify`, issue #162). Pure calendar
 * arithmetic over the shared resolver — no database, no clock.
 */
final class ScheduleReminderWindow
{
    /**
     * Occurrences that passed within this many days are still announced
     * by the daily run: a window longer than one day catches occurrences
     * missed during scheduler downtime or a late catch-up.
     */
    public const PASSED_LOOKBACK_DAYS = 31;

    public function __construct(private readonly ScheduleOccurrenceResolver $resolver) {}

    /**
     * Upcoming occurrences whose reminder window has opened.
     *
     * A `day` lead opens `reminder_days` days before the occurrence (the
     * issue-#15 rule, unchanged). A `month` lead opens on the occurrence's
     * calendar day `reminder_days` months earlier, clamped to that month's
     * last day (`subMonthsNoOverflow`: March 31 reminds from February 28).
     * The resolver already drops occurrences before today; the explicit
     * start-date filter keeps the month arithmetic exact instead of
     * shifting the window's far edge.
     *
     * The caller's contract: the schedule has `reminder_days` set — a
     * schedule without a reminder has no window and is never upcoming.
     *
     * @return list<string> ISO dates, today included
     */
    public function upcoming(EnvelopeSchedule $schedule, CarbonImmutable $today): array
    {
        $days = (int) $schedule->reminder_days;
        $never = ScheduleRule::parseDate('9999-12-31');

        if ($schedule->reminder_unit === EnvelopeSchedule::REMINDER_UNIT_MONTH) {
            // Over-resolve past the window's far edge, then keep exactly the
            // occurrences whose clamped reminder start date has arrived.
            $horizon = $today->addMonthsNoOverflow($days)->addDays(31)->min($never);
            $dates = $this->resolver->resolve($schedule->rule(), $today->toDateString(), $horizon->toDateString());

            return array_values(array_filter(
                $dates,
                fn (string $date): bool => ScheduleRule::parseDate($date)->subMonthsNoOverflow($days) <= $today,
            ));
        }

        return $this->resolver->resolve(
            $schedule->rule(),
            $today->toDateString(),
            $today->addDays($days)->min($never)->toDateString(),
        );
    }

    /**
     * Occurrences that have already passed, within the daily run's
     * lookback: `[today − {@see self::PASSED_LOOKBACK_DAYS}, today − 1]` —
     * yesterday included, today excluded (an occurrence due today is
     * upcoming, not passed). The resolver clamps to the rule's own bounds
     * (start/end dates, the schedule's periods).
     *
     * @return list<string> ISO dates, chronologically ordered
     */
    public function passed(EnvelopeSchedule $schedule, CarbonImmutable $today): array
    {
        return $this->resolver->resolve(
            $schedule->rule(),
            $today->subDays(self::PASSED_LOOKBACK_DAYS)->toDateString(),
            $today->subDay()->toDateString(),
        );
    }
}
