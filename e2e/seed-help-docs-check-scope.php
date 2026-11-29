<?php

declare(strict_types=1);

use App\Models\FinancialProfile;
use App\Models\FinancialProfileInvite;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/assert-isolated-runtime.php';
assertIsolatedE2eRuntime();

DB::transaction(static function (): void {
    $seed = require __DIR__.'/help-docs/seed-scenarios.php';
    $settings = json_decode(file_get_contents(__DIR__.'/help-docs/scenarios.json'), true, flags: JSON_THROW_ON_ERROR);
    $oldFixture = User::query()->where('email', 'en-empty-profile@'.$settings['domain'])->firstOrFail();
    $control = User::create([
        'name' => 'Seed isolation control', 'email' => 'scope-check@example.test', 'password' => bcrypt('NotAnActiveLogin!234'),
    ]);
    $profile = FinancialProfile::createDefaultFor($control, currency: 'CAD');
    $envelope = $control->envelopes()->create(['name' => 'Unrelated income', 'type' => 'revenue', 'color' => '#10b981']);

    $oldFixture->forceFill(['email_verified_at' => null])->save();
    $invite = FinancialProfileInvite::create([
        'profile_id' => $profile->id, 'invited_by' => $control->id, 'pending_user_id' => $oldFixture->id,
        'invite_key' => FinancialProfileInvite::keyHash(FinancialProfileInvite::generateKey()),
        'email' => $oldFixture->email, 'role' => FinancialProfileInvite::ROLE_COLLABORATOR, 'expires_at' => now()->addDay(),
    ]);
    try {
        $seed();
        throw new LogicException('The reset accepted a linked fixture account.');
    } catch (LogicException $refusal) {
        if ($refusal->getMessage() !== 'Refusing to reset a tutorial account referenced by another profile’s invitation.') {
            throw $refusal;
        }
    }
    if ($invite->fresh()?->pending_user_id !== $oldFixture->id) {
        throw new LogicException('The reset changed another profile’s pending invitation.');
    }
    $invite->delete();

    $seed();

    $replacement = User::query()->where('email', $oldFixture->email)->sole();
    if ($replacement->id === $oldFixture->id || $replacement->envelopes()->exists()
        || $control->fresh()?->name !== 'Seed isolation control' || $profile->fresh()?->currency !== 'CAD'
        || $envelope->fresh()?->name !== 'Unrelated income') {
        throw new LogicException('Help fixture reset did not replace its own state or preserve the unrelated profile.');
    }

    $profile->delete();
    $control->delete();
});

echo 'seeded help documentation scenarios and verified the scoped reset'.PHP_EOL;
