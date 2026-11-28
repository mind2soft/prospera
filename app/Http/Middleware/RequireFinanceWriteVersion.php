<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireFinanceWriteVersion
{
    // Must match the frontend's compiled contract, not a value fetched at
    // runtime: a tab predating the cutover must not write in an old currency.
    public const HEADER = 'X-Prospera-Finance-Version';

    public const VERSION = '1';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->get(self::HEADER) !== self::VERSION) {
            return response()->json([
                'message' => __('Reload this page before saving financial changes.', [], SetLocale::resolve($request)),
            ], 428);
        }

        return $next($request);
    }
}
