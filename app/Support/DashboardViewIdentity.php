<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

final class DashboardViewIdentity
{
    public static function check(Request $request, User $user): void
    {
        // Another tab can replace the cookie while this app shell is still
        // mounted. Never send that account's data into the previous viewer.
        $expected = $request->header('X-Prospera-Dashboard-User');
        abort_if($expected !== null && $expected !== (string) $user->id, 401);
    }
}
