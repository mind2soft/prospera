<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

class TiersController extends Controller
{
    /**
     * Render the public tiers page (issue #153): the free and open plans,
     * explained by a comparison matrix rendered from config/tiers.php — the
     * catalog the #148 entitlement gate keys off, so the public listing and
     * the actual gating cannot drift apart. Reachable by guests; no data
     * beyond the static catalog crosses the wire.
     */
    public function show(): Response
    {
        return Inertia::render('Tiers', [
            'tiers' => config('tiers'),
        ]);
    }
}
