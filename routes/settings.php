<?php

use App\Http\Controllers\Settings\ApiKeyController;
use App\Http\Controllers\Settings\NotificationSettingsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Middleware\EnsureAccountHasProfile;
use App\Support\ProfileCurrency;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/account');

    Route::get('settings/account', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/account', [ProfileController::class, 'update'])->name('profile.update');

    // Unverified accounts may delete themselves too (a mistyped email, an
    // unwanted invite registration).
    Route::delete('settings/account', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// API key management (issue #148): session-authenticated and email-verified,
// but deliberately outside the profile gate — managing keys never needs a
// financial profile. The endpoints refuse free-tier accounts themselves
// (the api.access entitlement); the page renders tier messaging instead.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/api-keys', [ApiKeyController::class, 'edit'])->name('api-keys.edit');
    Route::post('settings/api-keys', [ApiKeyController::class, 'store'])->name('api-keys.store');
    Route::delete('settings/api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])->name('api-keys.destroy');
});

Route::middleware(['auth', 'verified', EnsureAccountHasProfile::class])->group(function () {
    Route::inertia('settings/profiles', 'settings/Profiles', [
        'supportedCurrencies' => ProfileCurrency::SUPPORTED,
    ])->name('profiles.edit');

    Route::get('settings/notifications', [NotificationSettingsController::class, 'edit'])->name('notifications.edit');
    Route::patch('settings/notifications', [NotificationSettingsController::class, 'update'])->name('notifications.update');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
