<?php

use App\Exceptions\ApiJsonErrors;
use App\Exceptions\LocalizedJsonErrors;
use App\Http\Middleware\AuditApiRequests;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureApiEntitlement;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NegotiateApiVersion;
use App\Http\Middleware\RequireFinanceWriteVersion;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Wayfinder boots the application to scan routes for the frontend's
        // route catalog (issue #148): the bearer-token surface belongs there
        // nowhere, so its file is skipped while the generator runs.
        api: app(Application::class)->runningConsoleCommand('wayfinder:generate')
            ? null
            : __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(SecurityHeaders::class);

        // Refuse stale requests uniformly before binding financial IDs.
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireFinanceWriteVersion::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            SetLocale::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // The public API's stack (issue #148), outermost first: the audit
        // trail, version negotiation, bearer-key authentication, the
        // api.access tier gate, then the per-key and per-user rate limits.
        // These run ahead of the api group's SubstituteBindings: a refusal
        // must never depend on a model's existence, and bindings resolve
        // only for requests that passed every gate.
        $middleware->api(prepend: [
            AuditApiRequests::class,
            NegotiateApiVersion::class,
            AuthenticateApiKey::class,
            EnsureApiEntitlement::class,
            'throttle:api-key',
            'throttle:api-user',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => LocalizedJsonErrors::wantsJson($request),
        );

        // /api answers with its own error envelope (issue #148); every
        // other request keeps the localized JSON bodies.
        $exceptions->render(
            fn (Throwable $e, Request $request) => $request->is('api/*')
                ? ApiJsonErrors::render($e, $request)
                : LocalizedJsonErrors::render($e, $request),
        );
    })->create();
