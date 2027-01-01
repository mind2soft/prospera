<?php

use App\Models\FinancialProfileInvite;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('invites:prune', function (): void {
    $this->info(FinancialProfileInvite::pruneStale().' stale invite(s) deleted.');
})->purpose('Delete expired invites and stale unverified invite reservations');

Schedule::command('invites:prune')->daily();

// Contact-form submission log (issue #17): retention is configurable via
// CONTACT_LOG_RETENTION_DAYS (default 90 days).
Schedule::command('contact:prune')->daily();

// Accounts never verified within UNVERIFIED_ACCOUNT_RETENTION_DAYS (default
// 30) that hold no data are deleted (mistyped emails, abandoned sign-ups).
Schedule::command('users:prune-unverified')->daily()->withoutOverlapping()->onOneServer();

// Ledger expired notification (issue #50, docs/notifications.md): one
// email per recipient for every open ledger past its end date, sent once
// per ledger when this run first detects it. The dedup state lives on the
// ledger row, so re-runs and catch-ups never double-send.
Schedule::command('ledgers:notify-expired')->daily()->withoutOverlapping()->onOneServer();

// Payment reminders (issue #15, docs/scheduled-transactions.md): one email
// per (schedule, occurrence, recipient), claimed in schedule_reminders, so
// re-runs and catch-ups never double-send; occurrences already past are
// skipped, never reminded late.
Schedule::command('schedules:remind')->daily()->withoutOverlapping()->onOneServer();

// Schedule notifications (issue #162, docs/scheduled-transactions.md):
// upcoming and passed occurrences announced in the notification center,
// owner-only, claimed once per (schedule, occurrence, kind) in
// schedule_occurrence_notifications — re-runs and catch-ups never
// double-announce. A manual transaction within the tolerance of the
// scheduled amount satisfies the occurrence (CheckScheduleSatisfaction,
// dispatched on recording), suppressing its announcements.
Schedule::command('schedules:notify')->daily()->withoutOverlapping()->onOneServer();

// Undoable transaction deletion (issue #48, docs/undoable-deletion.md):
// deleted transactions stay restorable for Transaction::UNDO_WINDOW_SECONDS
// (3 minutes), then this sweep removes them for good. The overlap lock expires
// after 5 minutes should a run be killed, so the sweep never stalls for long.
Schedule::command('transactions:purge-deleted')->everyMinute()->withoutOverlapping(5)->onOneServer();

// Encryption at rest (docs/encryption.md): monthly data-key rotation; retired
// key versions are deleted after their grace period. The daily verify catches
// a broken APP_KEY in the logs even when no request touches amounts — the
// boot-time check (issue #36) only covers HTTP requests.
Schedule::command('amounts:rotate-keys --all')->monthly()->withoutOverlapping()->onOneServer();
Schedule::command('amounts:prune-keys')->daily()->withoutOverlapping()->onOneServer();
Schedule::command('amounts:verify')->daily()->withoutOverlapping()->onOneServer();

// Financial data retention (issue #61, docs/retention.md): ledgers are
// deleted 7 years after their end date, published budgets 7 years past
// their effective month and drafts 7 years after their creation — exactly
// as the privacy policy promises. The run is date-based and idempotent:
// there is no last-run watermark, so re-runs and catch-ups converge.
Schedule::command('retention:prune')->daily()->withoutOverlapping()->onOneServer();

// API activity retention (issue #148): /api audit rows are personal data —
// 12 months by default, then purged, exactly as the privacy policy
// promises. Date-based and idempotent like retention:prune; attributed
// rows already leave with their user on account deletion.
Schedule::command('api-audit:purge')->daily()->withoutOverlapping()->onOneServer();

// Queued emails (docs/notifications.md). The production host is shared
// hosting with no long-lived worker: the scheduler drains the queue every
// minute instead. Each run stops once the queue is empty or after 50s (the
// next run takes over); in the background, so it does not delay the other
// tasks. The overlap lock expires after 10 minutes should a run be killed.
// Mailables set their own retries and backoff (RetriesDelivery).
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->onOneServer();

// Failed jobs (encrypted payloads) are kept 30 days for inspection and retry.
Schedule::command('queue:prune-failed --hours=720')->daily();
