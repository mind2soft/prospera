<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ApiAuditLog;
use Illuminate\Console\Command;

/**
 * API activity retention (issue #148): the /api audit trail is personal
 * data — kept for the window the privacy policy publishes (12 months by
 * default) and then purged. The run is date-based and idempotent: rows
 * are selected from the plaintext created_at column alone, so re-runs,
 * overlaps and catch-ups after downtime converge without duplicates.
 * Attributed rows already leave with their user on account deletion (the
 * foreign key cascades); this sweep is what remains for operator-only
 * security events and for accounts that outlive the window.
 */
class PurgeApiAuditLogs extends Command
{
    protected $signature = 'api-audit:purge';

    protected $description = 'Delete API audit rows older than the retention window (12 months by default), exactly as the privacy policy promises (issue #148)';

    public function handle(): int
    {
        $months = max(1, (int) config('prospera.api_audit_retention_months', 12));

        $deleted = ApiAuditLog::query()
            ->where('created_at', '<', now()->subMonths($months))
            ->delete();

        $this->info($deleted.' API audit row(s) older than '.$months.' month(s) deleted.');

        return self::SUCCESS;
    }
}
