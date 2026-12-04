<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings → Security's "confirm your password" gate, minus the one account
 * that cannot pass it.
 *
 * A client who signed up with Google has no password (User::needsFirstPassword),
 * so the confirm screen could never be passed and Security — where they create
 * their first password (spec 2026-12-04) — was out of reach. That account goes
 * straight through; every account with a password is still asked to confirm
 * it exactly as before.
 */
class RequirePasswordUnlessFirstPassword extends RequirePassword
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     * @param  string|null  $redirectToRoute
     * @param  string|int|null  $passwordTimeoutSeconds
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        $user = $request->user();

        if ($user instanceof User && $user->needsFirstPassword()) {
            return $next($request);
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
