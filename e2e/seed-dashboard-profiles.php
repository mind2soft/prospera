<?php

/**
 * Playwright seed for the dashboard profile flow: the playwright user is
 * a member of two profiles — their own "Default profile" and a shared
 * "Family" profile — with two titled widgets on each profile's dashboard.
 *
 * Runs against the isolated e2e database (.env.e2e — see e2e/serve.sh),
 * never the developer's database:
 * npm run e2e:seed -- seed-dashboard-profiles.php
 */

use App\Models\DashboardOverview;
use App\Models\FinancialProfile;
use App\Models\Ledger;
use App\Models\User;
use Illuminate\Support\Str;

require __DIR__.'/seed-reset.php';

$user = User::create([
    'name' => 'Playwright Tester',
    'email' => 'playwright@example.com',
    'password' => bcrypt('Password!234'),
]);
$user->forceFill(['email_verified_at' => now()])->save();

$partner = User::create([
    'name' => 'Partner Member',
    'email' => 'partner@example.com',
    'password' => bcrypt('Password!234'),
]);
$partner->forceFill(['email_verified_at' => now()])->save();

$default = FinancialProfile::createDefaultFor($user);

$family = FinancialProfile::create(['name' => 'Family']);
$family->members()->attach($partner->id, ['is_owner' => true]);
$family->members()->attach($user->id, ['is_owner' => false]);

$groceries = $user->envelopes()->create(['name' => 'Groceries', 'type' => 'expense']);
$today = now()->toDateString();
$ledger = Ledger::create(['profile_id' => $family->id, 'name' => 'Family ledger', 'start_date' => $today, 'end_date' => $today, 'starting_balance' => 0]);
$ledger->transactions()->create(['user_id' => $user->id, 'envelope_id' => $groceries->id, 'amount' => -64.26, 'event_at' => $today]);

$widgets = [
    [$default, ['Home spending', 'Home trend']],
    [$family, ['Family spending', 'Family trend']],
];

foreach ($widgets as [$profile, $titles]) {
    DashboardOverview::forceCreate([
        'user_id' => $user->id,
        'financial_profile_id' => $profile->id,
        'period' => $profile->id === $default->id ? '1m' : '6m',
        'widgets' => array_map(fn ($title) => [
            'id' => (string) Str::uuid(),
            'type' => 'spending_breakdown',
            'view_type' => 'bar',
            'column_width' => 2,
            'title' => $title,
            'budget_overlay' => false,
            'selection' => $title === 'Family spending' ? [['kind' => 'envelope', 'envelope_id' => $groceries->id]] : [],
        ], $titles),
    ]);
}

echo 'seeded default_profile='.$default->id.' family_profile='.$family->id.PHP_EOL;
