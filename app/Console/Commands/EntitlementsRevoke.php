<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Operator-only entitlement revocations (issue #148). Stamps the matching
 * active grant(s) with revoked_at and the operator label in revoked_by —
 * the row is kept, never deleted, so who took what away stays auditable.
 *
 * Idempotent by design: revoking a grant the user does not actively hold
 * warns and succeeds, so runbooks and scripts can converge without
 * pre-checking state.
 */
class EntitlementsRevoke extends Command
{
    protected $signature = 'entitlements:revoke
        {--user= : The user to revoke from — a numeric id or an email address}
        {--plan= : The plan key to revoke — a `key` from config/tiers.php}
        {--by=cli : Operator label recorded on the revocation}';

    protected $description = 'Revoke a plan entitlement from a user (operator-only; recorded, never deleted)';

    public function handle(): int
    {
        $plan = (string) $this->option('plan');
        $userReference = (string) $this->option('user');
        $by = (string) $this->option('by');

        $plans = array_column(config('tiers.tiers', []), 'key');

        if (! in_array($plan, $plans, true)) {
            $this->error("Unknown plan '{$plan}'. Known plans: ".implode(', ', $plans).'.');

            return self::FAILURE;
        }

        $user = $this->resolveUser($userReference);

        if ($user === null) {
            $this->error("No user matches '{$userReference}'.");

            return self::FAILURE;
        }

        $revoked = $user->entitlements()
            ->active()
            ->where('plan', $plan)
            ->update([
                'revoked_at' => now(),
                'revoked_by' => $by,
            ]);

        if ($revoked === 0) {
            $this->warn("No active '{$plan}' grant for user {$user->id}; nothing to revoke.");

            return self::SUCCESS;
        }

        $this->info("Revoked '{$plan}' from user {$user->id} (by {$by}).");

        return self::SUCCESS;
    }

    /**
     * Resolve the --user reference: a numeric user id or an email address
     * (case-insensitive, like every other email lookup in the app).
     */
    private function resolveUser(string $reference): ?User
    {
        return ctype_digit($reference)
            ? User::query()->find((int) $reference)
            : User::query()->forEmail($reference)->first();
    }
}
