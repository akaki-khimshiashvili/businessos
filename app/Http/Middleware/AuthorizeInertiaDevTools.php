<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\DevTools\Http\Authorize;

/**
 * Replaces the devtools' own gate, which lets everyone in on a local environment (and a dev tunnel reaches it).
 * Only a console admin who completed the console sign-in may read the recorded requests.
 */
class AuthorizeInertiaDevTools extends Authorize
{
    protected function allows(Request $request): bool
    {
        $admin = $request->user('admin');

        return $admin instanceof User && $admin->is_admin;
    }
}
