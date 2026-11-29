<?php

declare(strict_types=1);

use App\Models\Budget;
use App\Models\Envelope;
use App\Models\FinancialProfile;
use App\Models\FinancialProfileInvite;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Models\User;
use App\Services\OnboardingProgress;
use App\Services\ResourcePermissions;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

return static function (): void {
    require_once __DIR__.'/../assert-isolated-runtime.php';
    assertIsolatedE2eRuntime();

    $settings = json_decode(file_get_contents(__DIR__.'/scenarios.json'), true, flags: JSON_THROW_ON_ERROR);

    Date::withTestNow($settings['clock'], static function () use ($settings): void {
        DB::transaction(static function () use ($settings): void {
            $email = static fn (string $locale, string $key): string => $locale.'-'.$key.'@'.$settings['domain'];
            $sharedKey = 'shared-restricted-member';
            $ownerKey = 'shared-owner';
            $addresses = [];
            foreach (array_keys($settings['names']) as $locale) {
                foreach ([...$settings['keys'], $ownerKey] as $key) {
                    $addresses[] = $email($locale, $key);
                }
            }
            $oldUsers = User::query()->whereIn('email', $addresses)->get();
            $fixtureIds = $oldUsers->modelKeys();
            $profiles = FinancialProfile::query()->whereHas('members', fn ($query) => $query
                ->where('financial_profile_user.is_owner', true)->whereIn('users.id', $fixtureIds))->get();
            $profileIds = $profiles->modelKeys();
            if (FinancialProfile::query()->whereNotIn('id', $profileIds)
                ->whereHas('members', fn ($query) => $query->whereIn('users.id', $fixtureIds))->exists()
                || Transaction::withTrashed()->whereIn('user_id', $fixtureIds)
                    ->whereHas('ledger', fn ($query) => $query->whereNotIn('profile_id', $profileIds))->exists()) {
                throw new LogicException('Refusing to reset a tutorial account used in another profile.');
            }
            if (FinancialProfileInvite::query()->whereNotIn('profile_id', $profileIds)
                ->where(fn ($query) => $query->whereIn('pending_user_id', $fixtureIds)->orWhereIn('invited_by', $fixtureIds))->exists()) {
                throw new LogicException('Refusing to reset a tutorial account referenced by another profile’s invitation.');
            }

            foreach ($profiles as $profile) {
                if ($profile->members()->whereNotIn('users.id', $fixtureIds)->exists()) {
                    throw new LogicException('Refusing to reset a tutorial profile with non-fixture members.');
                }
                Ledger::query()->where('profile_id', $profile->id)->get()->each(fn (Ledger $ledger) => $ledger->deleteWithTransactions());
                Budget::query()->where('profile_id', $profile->id)->delete();
                $profile->delete();
            }
            foreach ($oldUsers as $oldUser) {
                // Never clear another profile's references to fixture envelopes.
                // A foreign-key error rolls back the fixture reset instead.
                $oldUser->delete();
            }

            $password = bcrypt('Password!234');
            $account = static function (string $locale, string $key) use ($email, $password): User {
                $user = User::create(['name' => $locale === 'en' ? 'Tutorial demo' : 'Compte démo', 'email' => $email($locale, $key), 'password' => $password]);
                $user->forceFill(['email_verified_at' => now(), 'locale' => $locale])->save();

                return $user;
            };
            $progress = app(OnboardingProgress::class);

            foreach ($settings['names'] as $locale => $names) {
                foreach ($settings['keys'] as $key) {
                    $shared = $key === $sharedKey;
                    $owner = $account($locale, $shared ? $ownerKey : $key);
                    $profileName = $locale === 'en' ? ($shared ? 'Tutorial household' : 'Tutorial example') : ($shared ? 'Foyer démo' : 'Exemple démo');
                    $profile = FinancialProfile::createOwnedBy($owner, $profileName, isDefault: true, currency: 'CAD');

                    if ($key === 'empty-profile') {
                        continue;
                    }

                    $envelopes = [];
                    foreach (['Paycheck' => '#10b981', 'Groceries' => '#f59e0b', 'Gas' => '#8b5cf6', 'Restaurants' => '#f43f5e', 'Utilities' => '#3b82f6'] as $name => $color) {
                        $envelopes[$name] = $owner->envelopes()->create([
                            'name' => $names[$name], 'type' => $name === 'Paycheck' ? 'revenue' : 'expense', 'color' => $color,
                        ]);
                    }
                    if ($key === 'envelopes-no-ledger') {
                        continue;
                    }

                    if (! $progress->forProfile($profile)['can_create_ledger']) {
                        throw new LogicException('The help fixtures no longer meet first ledger requirements.');
                    }
                    $ledger = Ledger::create([
                        'profile_id' => $profile->id, 'name' => '2026', 'start_date' => '2026-01-01',
                        'end_date' => '2026-12-31', 'starting_balance' => 1200,
                    ]);
                    $ledger->permissions()->create(['user_id' => $owner->id, 'permission' => ResourcePermissions::OWNER]);
                    $record = static function (Envelope $envelope, float $amount, string $day) use ($ledger, $owner): void {
                        $date = Date::parse($day.' 10:00:00');
                        $entry = new Transaction([
                            'ledger_id' => $ledger->id, 'user_id' => $owner->id, 'envelope_id' => $envelope->id,
                            'amount' => $amount, 'event_at' => $date,
                        ]);
                        $entry->forceFill(['created_at' => $date, 'updated_at' => $date])->save();
                    };

                    if ($shared) {
                        $member = $account($locale, $sharedKey);
                        $profile->members()->attach($member->id, ['is_owner' => false, 'is_default' => true]);
                        $ledger->permissions()->create(['user_id' => $member->id, 'permission' => ResourcePermissions::VIEWER]);
                        $envelopes['Groceries']->permissions()->create(['user_id' => $member->id, 'permission' => ResourcePermissions::VIEWER]);
                    }

                    $history = $shared ? [
                        ['Paycheck', 2400, '2026-04-24'], ['Paycheck', 2400, '2026-04-27'],
                        ['Gas', -52, '2026-04-28'], ['Utilities', -75, '2026-04-29'],
                        ['Groceries', -86.45, '2026-05-05'],
                        // The owner recorded this against an unshared envelope.
                        ['Restaurants', -4321.87, '2026-05-08'],
                    ] : [
                        ['Paycheck', 2400, '2026-04-24'], ['Paycheck', 2400, '2026-05-01'],
                        ['Groceries', -86.45, '2026-05-05'], ['Gas', -52, '2026-05-08'],
                        ['Groceries', -343.55, '2026-05-12'], ['Gas', -128, '2026-05-14'],
                        ['Restaurants', -190, '2026-05-17'], ['Utilities', -75, '2026-05-20'],
                    ];
                    foreach ($history as [$name, $amount, $date]) {
                        if ($key !== 'ledger-no-budget' || ($date !== '2026-05-05' && $name !== 'Utilities')) {
                            $record($envelopes[$name], $amount, $date);
                        }
                    }
                    if ($key === 'ledger-no-budget') {
                        continue;
                    }

                    // Real first-draft eligibility and assignment calculation; the
                    // fixture then represents a user who has adjusted the draft.
                    if (! $progress->forProfile($profile)['can_create_budget']) {
                        throw new LogicException('The help fixtures no longer meet first budget requirements.');
                    }
                    $draft = Budget::create(['profile_id' => $profile->id, 'effective_year' => 0, 'effective_month' => 0]);
                    $draft->permissions()->create(['user_id' => $owner->id, 'permission' => ResourcePermissions::OWNER]);
                    $plan = ['Paycheck' => 2400, 'Groceries' => -500, 'Gas' => -200, 'Restaurants' => -150, 'Utilities' => -75];
                    $suggested = $progress->initialBudgetAmounts($profile);
                    foreach ($envelopes as $name => $envelope) {
                        if (! $suggested->has($envelope->id)) {
                            throw new LogicException('A tutorial assignment no longer has qualifying transaction history.');
                        }
                        $draft->envelopes()->create([
                            'envelope_id' => $envelope->id, 'amount' => $plan[$name], 'type' => 'variable',
                        ]);
                    }
                    if ($shared || $key === 'budget-published') {
                        $draft->update(['published_at' => now(), 'effective_year' => now()->year, 'effective_month' => now()->month]);
                    }
                }
            }
        });
    });

};
