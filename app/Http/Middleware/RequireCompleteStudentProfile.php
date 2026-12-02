<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a student with an unfinished profile on their profile and Settings.
 *
 * Every student needs a Description and at least one skill before the rest of
 * the platform opens (spec 2026-12-03). Until User::mustCompleteProfile() says
 * otherwise, Get Client, Project Management, Agreement, Team, Notifications,
 * Messaging and the Dashboard send them back to their profile; Settings (and
 * logging out from it) stays open. Applies to existing accounts the same way:
 * the 2026_12_03_013131 migration read every student's profile.
 *
 * Runs in the web group for every route, like ConfineDeactivatedAccounts, so
 * a new module is closed by default rather than by remembering to gate it.
 * Unlocking needs nothing from the student but saving the profile: the flag
 * is recorded on that save and read here on the next request.
 */
class RequireCompleteStudentProfile
{
    /**
     * The routes a student with an unfinished profile may still reach, by name.
     *
     * @var list<string>
     */
    private const OPEN_ROUTES = [
        // Public pages.
        'home',
        'about',
        'legal',
        // Signing in and out, and keeping one device per account.
        'login',
        'admin.login',
        'logout',
        'session.heartbeat',
        'session.leave',
        // The walkthrough, which runs over the profile page.
        'onboarding.complete',
        // The profile itself: where the two sections are filled in.
        'student.profile.*',
        'student.photo.*',
        'student.education.*',
        'student.languages.*',
        'student.portfolio.*',
        // Settings: account, appeal, deletion, billing, security, sign-in methods.
        'profile.*',
        'password-setup.*',
        'billing.edit',
        'gcash.*',
        'security.edit',
        'user-password.update',
        'password.confirm',
        'password.confirm.store',
        'password.confirmation',
        'two-factor.*',
        'passkey.*',
        'well-known.passkeys',
        'student.google.*',
        'student.school-email.*',
        'credentials.*',
        'verification.*',
    ];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->mustCompleteProfile() || $this->isOpen($request, $user)) {
            return $next($request);
        }

        if ($request->header('X-Inertia') === null && $request->expectsJson()) {
            abort(Response::HTTP_FORBIDDEN, __('Complete your profile first.'));
        }

        Inertia::flash('toast', [
            'type' => 'error',
            'message' => __('Complete your profile first: add your Description and at least one skill to unlock the rest of SDPC.'),
            'id' => 'complete-profile',
        ]);

        $team = $user->currentTeam;

        return $team === null
            ? redirect()->route('profile.edit')
            : redirect()->route('student.profile.edit', ['current_team' => $team->slug]);
    }

    /**
     * Determine if the request is one a student with an unfinished profile may still make.
     */
    private function isOpen(Request $request, User $user): bool
    {
        // The bare `settings` redirect has no name of its own.
        if ($request->is('settings') || $request->routeIs(...self::OPEN_ROUTES)) {
            return true;
        }

        /*
         * Live updates: only the account's own channel (the sign-in alert).
         * Every conversation channel stays closed with Messaging.
         */
        return $request->is('broadcasting/auth')
            && $request->input('channel_name') === 'private-App.Models.User.'.$user->getKey();
    }
}
