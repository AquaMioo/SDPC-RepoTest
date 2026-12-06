<?php

namespace App\Http\Controllers;

use App\Actions\Messaging\UpcomingMeetings;
use App\Actions\Student\BuildStudentDashboard;
use App\Enums\UserRole;
use App\Models\TeamInvitation;
use App\Support\StudentTier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private BuildStudentDashboard $studentDashboard,
        private UpcomingMeetings $upcomingMeetings,
    ) {}

    public function __invoke(Request $request): RedirectResponse|Response
    {
        $user = $request->user();

        /**
         * Clients have a workspace of their own, so this generic dashboard is
         * only ever a dead end for them. Bookmarks and the sidebar link both
         * land here, which is why the hand-off lives in the controller rather
         * than in the post-login redirect alone.
         */
        if ($user->hasRole(UserRole::Client)) {
            return redirect()->route('client.dashboard', [
                'current_team' => $user->currentTeam,
            ]);
        }

        /*
         * A Tier II student works alone and cannot join a team (spec
         * 2026-12-06), so team invitations still addressed to them are not
         * offered: accepting one would only be refused (JoinTeam::refusal).
         */
        $invitations = $user->isStudent() && StudentTier::isTierTwo($user)
            ? []
            : TeamInvitation::pendingForDashboard($user->email);

        /**
         * Students get the platform's own dashboard rather than the starter
         * kit's placeholder panels. It stays on this route rather than moving
         * behind a student-only prefix, so the post-login landing path and
         * every existing bookmark keep working.
         */
        if ($user->hasRole(UserRole::Student)) {
            return Inertia::render('student/dashboard', [
                ...$this->studentDashboard->handle($user),
                'pendingInvitations' => $invitations,
                'upcomingMeetings' => $this->upcomingMeetings->handle($user),
            ]);
        }

        return Inertia::render('dashboard', [
            'pendingInvitations' => $invitations,
        ]);
    }
}
