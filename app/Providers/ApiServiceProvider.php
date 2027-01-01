<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\AuthenticateApiKey;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class ApiServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureApiRateLimiters();
    }

    /**
     * The /api rate limits (issue #148): 60 requests per minute per key and
     * 600 per hour per account. A key acts as its owner, so the two bite
     * together and the stricter of them wins. Both run behind key
     * authentication (the middleware stack refuses before they can), so the
     * fallbacks only matter if that ordering ever changes.
     */
    protected function configureApiRateLimiters(): void
    {
        RateLimiter::for('api-key', function (Request $request): Limit {
            $key = $request->attributes->get(AuthenticateApiKey::KEY_ATTRIBUTE);

            return Limit::perMinute(60)->by($key instanceof ApiKey ? (string) $key->id : $request->ip());
        });

        RateLimiter::for('api-user', function (Request $request): Limit {
            $user = $request->user();

            return Limit::perHour(600)->by((string) ($user instanceof User ? $user->id : $request->ip()));
        });
    }
}
