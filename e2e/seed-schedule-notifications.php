<?php

declare(strict_types=1);

/**
 * Playwright seed for e2e/schedule-notifications.spec.ts: the daily
 * `schedules:notify` run (issue #162) against the isolated e2e
 * environment. The fixture is a once schedule whose single occurrence
 * lands two days from today — inside its three-day reminder window — so
 * the run claims exactly one occurrence and announces the upcoming one
 * in the notification center (and queues its gated heads-up email).
 *
 * npm run e2e:seed -- seed-schedule-notifications.php
 */

use App\Models\FinancialProfile;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require __DIR__.'/seed-reset.php';

// Jobs queued by earlier specs target rows the reset removed: start the
// queue empty (the seed-schedules.php pattern).
DB::table('jobs')->delete();

$owner = User::create([
    'name' => 'Playwright Tester',
    'email' => 'playwright@example.com',
    'password' => bcrypt('Password!234'),
]);
$owner->forceFill(['email_verified_at' => now()])->save();

FinancialProfile::createDefaultFor($owner, currency: 'CAD');

$envelope = $owner->envelopes()->create([
    'name' => 'Rent',
    'type' => 'expense',
    'color' => '#f43f5e',
]);

// One occurrence, two days out: the reminder window (three days) is open
// today, so the run announces the occurrence once as upcoming. The
// schedule starts on the occurrence, so the passed lookback finds
// nothing either — the run writes exactly one center row.
$occurrence = now()->addDays(2)->toDateString();
$envelope->schedules()->create([
    'amount' => -12345,
    'period' => 'once',
    'start_date' => $occurrence,
    'day_of_month' => null,
    'reminder_days' => 3,
]);

// The real daily run, through its real registration: the spec then sees
// what the scheduler would have written overnight.
$exit = Artisan::call('schedules:notify');

if ($exit !== 0) {
    throw new RuntimeException("schedules:notify failed (exit {$exit}).");
}

echo "seeded schedule occurrence={$occurrence}.".PHP_EOL;
