<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Console\Command;

/**
 * Operator-only entitlement grants (issue #148, frozen decision: grants go
 * through artisan — no self-service surface, no payments). Grants a plan
 * key from the config/tiers.php catalog to a user, optionally until an
 * expiry date.
 *
 * A second grant of a plan the user already holds actively is refused
 * rather than stacked: the duplicate row would be invisible to the gate
 * (User::hasEntitlement()) and misleading to the operator. Re-granting
 * after revocation or expiry is allowed — the old row stays as history.
 */
class EntitlementsGrant extends Command
{
    protected $signature = 'entitlements:grant
        {--user= : The user to grant to — a numeric id or an email address}
        {--plan= : The plan key to grant — a `key` from config/tiers.php}
        {--expires-on= : Expiry date (Y-m-d); the grant stays active through the end of that day. Omit for no expiry}';

    protected $description = 'Grant a plan entitlement to a user (operator-only; the tier gate and the public API check these grants)';

    public function handle(): int
    {
        $plan = (string) $this->option('plan');
        $userReference = (string) $this->option('user');

        $plans = array_column(config('tiers.tiers', []), 'key');

        if (! in_array($plan, $plans, true)) {
            $this->error("Unknown plan '{$plan}'. Known plans: ".implode(', ', $plans).'.');

            return self::FAILURE;
        }

        $expiresAt = null;
        $expiresOn = (string) $this->option('expires-on');

        if ($expiresOn !== '') {
            // Strict Y-m-d: the round-trip rejects overflow dates (2027-02-30
            // would silently roll over to another day) and loose formats.
            $parsed = DateTimeImmutable::createFromFormat('Y-m-d', $expiresOn);

            if ($parsed === false || $parsed->format('Y-m-d') !== $expiresOn) {
                $this->error("Invalid --expires-on '{$expiresOn}'; expected a Y-m-d date.");

                return self::FAILURE;
            }

            $date = CarbonImmutable::instance($parsed);

            // An entitlement that lapsed before it started is a typo, never
            // a grant — the operator should see the refusal.
            if ($date->startOfDay()->lessThan(now()->startOfDay())) {
                $this->error("--expires-on '{$expiresOn}' is in the past; the grant would never be active.");

                return self::FAILURE;
            }

            $expiresAt = $date->endOfDay();
        }

        $user = $this->resolveUser($userReference);

        if ($user === null) {
            $this->error("No user matches '{$userReference}'.");

            return self::FAILURE;
        }

        if ($user->entitlements()->active()->where('plan', $plan)->exists()) {
            $this->error("User {$user->id} already holds an active '{$plan}' grant; revoke it first to re-grant.");

            return self::FAILURE;
        }

        $user->entitlements()->create([
            'plan' => $plan,
            'expires_at' => $expiresAt,
        ]);

        $this->info(
            "Granted '{$plan}' to user {$user->id} "
            .($expiresAt !== null ? "until {$expiresAt->toDateString()}." : 'with no expiry.'),
        );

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
