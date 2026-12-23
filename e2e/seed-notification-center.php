<?php

declare(strict_types=1);

/**
 * Playwright seed for e2e/notification-center.spec.ts: the playwright user
 * gets announcement rows in the notification center — one read (title only,
 * a day old) and one unread with a body and an action — so the bell, the
 * badge and the sheet have content to render.
 *
 * npm run e2e:seed -- seed-notification-center.php
 */

use App\Models\FinancialProfile;
use App\Models\User;
use App\Notifications\Announcement;

require __DIR__.'/seed-reset.php';

$owner = User::create([
    'name' => 'Playwright Tester',
    'email' => 'playwright@example.com',
    'password' => bcrypt('Password!234'),
]);
$owner->forceFill(['email_verified_at' => now()])->save();

FinancialProfile::createDefaultFor($owner, currency: 'CAD');

$owner->notify(new Announcement([
    'title' => 'notifications.demo.plainTitle',
]));

// The row just written: read, and backdated a day so the center's
// newest-first order is deterministic — the notifications table has UUID
// primary keys (no sequence) and second-granularity created_at, so the
// two rows would otherwise tie.
$plain = $owner->notifications()->latest('created_at')->first();
$plain->markAsRead();
$plain->forceFill(['created_at' => now()->subDay()])->save();

$owner->notify(new Announcement([
    'title' => 'notifications.demo.title',
    'body' => 'notifications.demo.body',
    'action' => [
        'label' => 'notifications.demo.actionLabel',
        'url' => '/settings/notifications',
    ],
]));

echo 'seeded notifications='.$owner->notifications()->count().PHP_EOL;
