<?php

namespace App\Http\Middleware;

use App\Actions\Notifications\PresentNotification;
use App\Models\Conversation;
use App\Support\AdminActivityFeed;
use App\Support\AuthHome;
use App\Support\StudentTier;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        /* Asked once per response, whichever of the two props below reads it first. */
        $studentTier = null;
        $tierOf = function () use ($user, &$studentTier): ?int {
            if ($user === null || ! $user->isStudent()) {
                return null;
            }

            return $studentTier ??= StudentTier::tier($user);
        };

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
                // The layouts pick their palette and navigation from these, so
                // they are shared rather than passed page by page.
                'role' => $user?->role,
                'status' => $user?->status,
                'isAdmin' => (bool) $user?->isAdmin(),
                // Drawn by the header on every screen, and the column it comes
                // from is not the one the model exposes.
                'avatarUrl' => $user?->avatarUrl(),
                /*
                 * Where this account lives — the same path signing in sends it
                 * to. The SDPC wordmark and the landing page link here, so a
                 * signed-in person heads back into their own portal rather than
                 * to the public landing page.
                 */
                'home' => fn (): ?string => $user === null ? null : AuthHome::for($user),
                /*
                 * A student who has not filled in their Description and skills
                 * yet (spec 2026-12-03). The header greys out everything but
                 * their profile and Settings; RequireCompleteStudentProfile is
                 * what actually holds the doors. Closured so a save that just
                 * completed the profile unlocks the header on that response.
                 */
                'mustCompleteProfile' => fn (): bool => (bool) $user?->mustCompleteProfile(),
                /*
                 * Tier I or II for a student, null for anybody else (spec
                 * 2026-12-06). Every Tier I student is a team; a Tier II
                 * student works alone, so the header drops Team and the
                 * dashboard and messages stop offering teammates.
                 * EnsureStudentCanManageTeam is what holds the doors.
                 */
                'studentTier' => $tierOf,
                'canManageTeam' => fn (): bool => $user !== null && $tierOf() !== StudentTier::TIER_TWO,
            ],
            /*
             * The header's chat badge: how many MESSAGES are unread, not how
             * many threads (it used to be threads, drawn as a bare dot). The
             * header prints the number, 99+ past ninety-nine. Shared rather
             * than passed page by page, and closured so the query only runs
             * when a response actually carries it — every full load, plus the
             * partial reload the header asks for when UnreadMessagesChanged
             * arrives on the account's own channel.
             *
             * Conversation::unreadMessageCountFor() counts only the threads
             * the inbox draws (visibleTo), so the number never includes a
             * line the screen could not account for.
             */
            'unreadMessages' => fn (): int => $user === null || $user->mustCompleteProfile()
                ? 0
                : Conversation::unreadMessageCountFor($user),
            /*
             * The bell carries this on every screen, for the same reason the
             * chat icon does. Closured so the count is not queried on a
             * partial reload that never draws the header.
             */
            /* Nothing pings a student whose profile is unfinished (spec 2026-12-03). */
            'unreadNotifications' => fn (): int => $user === null || $user->mustCompleteProfile()
                ? 0
                : $user->unreadNotifications()->count(),
            /*
             * The rows behind the bell's menu, so it can open without a
             * request of its own. Six because the menu shows five and the
             * sixth is what tells it there is more to see.
             *
             * Empty for anyone without a current team — the administrator, who
             * has none. PresentNotification builds team-scoped URLs, so there
             * is nothing it could point at for an account outside a team.
             */
            'recentNotifications' => function () use ($user): array {
                $team = $user?->currentTeam;

                if ($user === null || $team === null || $user->mustCompleteProfile()) {
                    return [];
                }

                $presenter = app(PresentNotification::class);

                $rows = $user->notifications()->latest()->limit(6)->get();

                /* One query for the six faces, not one each. */
                $avatars = $presenter->avatarsFor($rows);

                return $rows
                    ->map(fn (DatabaseNotification $row): array => $presenter->handle($row, $team, $avatars))
                    ->all();
            },
            /*
             * The administrator's bell: sign-ups, reports and feedback, newest
             * first, with how many arrived since it was last opened. Only an
             * administrator is sent it, and only on a full page load.
             */
            'adminActivity' => fn (): ?array => $user?->isAdmin()
                ? app(AdminActivityFeed::class)->for($user)
                : null,
            /*
             * The money side ships switched off, and the nav has to know:
             * without this the Transaction link would point at routes that
             * 404 by design. See config/billing.php.
             */
            'billingEnabled' => (bool) config('billing.enabled'),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'currentTeam' => fn () => $user?->currentTeam ? $user->toUserTeam($user->currentTeam) : null,
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true) ?? [],
        ];
    }
}
