<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\CollaboratingTeams;
use App\Actions\Teams\CreateTeam;
use App\Actions\Teams\GiveOwnTeam;
use App\Actions\Teams\PassTeamLeadership;
use App\Actions\Teams\PresentRepresentativeAppeals;
use App\Actions\Teams\VoteToRemoveMember;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\DeleteTeamRequest;
use App\Http\Requests\Teams\SaveTeamRequest;
use App\Models\Conversation;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\RemovalVoteStarted;
use App\Support\StudentGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    /**
     * Display a listing of the user's teams.
     */
    public function index(Request $request, CollaboratingTeams $collaborating): Response
    {
        return Inertia::render('teams/index', $this->teamsPage($request->user(), $collaborating));
    }

    /**
     * What the Team page shows.
     *
     * Also sent with the team settings screen, which opens as a floating
     * window over the Team page rather than as a page of its own (QA
     * 2026-09-19) — so the page behind it is the real one, drawn from the
     * same payload.
     *
     * @return array<string, mixed>
     */
    protected function teamsPage(User $user, CollaboratingTeams $collaborating): array
    {
        return [
            'teams' => $user->toUserTeams(includeCurrent: true),
            /*
             * The student's Tier I group (spec 2026-12-06): Group Name, Group
             * Description and the Group Skills of every member combined, plus
             * whether this viewer writes the description (the Project
             * Manager). Null for a client; Tier II students never reach this
             * page (EnsureStudentCanManageTeam).
             */
            'group' => $this->group($user),
            /*
             * Nobody creates a team here any more.
             *
             * Every account is handed one at sign up, and nothing ever stopped
             * that team being renamed or invited into — so it was already the
             * student's team in everything but name, and a "New team" button
             * beside it offered a second one nobody needed. Capping creation
             * at one meant nothing while everyone began with one they had not
             * created.
             *
             * So the team you have is the team you build with: rename it,
             * invite up to three others, and it becomes a group the moment one
             * of them accepts. One team per student is now true by
             * construction rather than by a rule that had to be enforced.
             */
            'canCreateTeam' => false,
            'createBlockedBecause' => $user->isClient()
                ? null
                : 'You can be on one team at a time. If you join another team, it replaces yours, as long as nobody else has joined yours yet.',
            'membership' => $user->isStudent() ? $this->membership($user) : null,
            /*
             * Votes to remove somebody, open on the student's team — shown on
             * the Team page itself so every member finds them and can say yes
             * or no there (the bell's vote notification links here).
             */
            'removalVotes' => $user->isStudent() && $user->currentTeam !== null
                ? $this->removalVotes($user, $user->currentTeam)
                : [],
            /*
             * Teams on a client's build. Nobody leaves one of those until the
             * client completes the project (TeamPolicy::leave), so the page
             * says so instead of offering a button the server refuses.
             */
            'buildingTeamIds' => $user->isStudent()
                ? $user->teams()->get()->filter(fn (Team $team): bool => $team->isBuilding())->values()->modelKeys()
                : [],
            'collaboratingTeams' => $user->isClient()
                ? $collaborating->handle($user)
                : [],
            /*
             * Representative appeals (spec 2026-12-02): the student team's
             * ongoing projects, with who represents the team on each and the
             * appeals filed; for a client, the appeals waiting on them.
             */
            'representativeProjects' => $user->isStudent() && $user->currentTeam !== null
                ? app(PresentRepresentativeAppeals::class)->forStudentTeam($user, $user->currentTeam)
                : [],
            'representativeAppeals' => $user->isClient()
                ? app(PresentRepresentativeAppeals::class)->forClient($user)
                : [],
        ];
    }

    /**
     * The open removal votes on the student's team, with the team they are on.
     *
     * @return list<array<string, mixed>>
     */
    protected function removalVotes(User $user, Team $team): array
    {
        $votes = app(VoteToRemoveMember::class)->openVotes($team, $user);

        /* A vote opened before the build started cannot pass during it; the card says so. */
        $isBuilding = $votes !== [] && $team->isBuilding();

        return array_map(
            fn (array $vote): array => [...$vote, 'teamName' => $team->name, 'teamSlug' => $team->slug, 'teamIsBuilding' => $isBuilding],
            $votes,
        );
    }

    /**
     * Which of the two ways the student is on their team.
     *
     * "Created": the team is theirs, and anyone else on it joined them — they
     * stay its lead. "Joined": they accepted somebody else's invitation, and
     * the team they had on their own was dissolved when they did.
     *
     * @return array{kind: 'created'|'joined', team: string, lead: string|null, memberCount: int}|null
     */
    protected function membership(User $user): ?array
    {
        $team = $user->currentTeam;

        if ($team === null) {
            return null;
        }

        $ownsIt = $user->ownsTeam($team);

        return [
            'kind' => $ownsIt ? 'created' : 'joined',
            'team' => $team->name,
            'lead' => $ownsIt
                ? null
                : $team->members()->wherePivot('role', TeamRole::Owner->value)->value('name'),
            'memberCount' => $team->members()->count(),
        ];
    }

    /**
     * Refuse to raise a second team.
     *
     * Nobody creates one on this platform. Every account is given a team at
     * registration, and that team was always renameable and invitable — so it
     * was already the team its owner builds with, and a second one served no
     * purpose. A client's is their business, which owns the postings;
     * a student's is the group they take a project on with.
     *
     * The endpoint is kept rather than deleted so an old bookmark, a stale
     * bundle or a hand-made request gets an explanation instead of a 404 that
     * looks like a fault.
     */
    public function store(SaveTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        throw ValidationException::withMessages([
            'name' => $request->user()->isClient()
                ? 'A business has one team — the business itself, created when you registered.'
                : 'You already have a team: the one you were given when you signed up. Open it to rename it and invite people in.',
        ]);
    }

    /**
     * Show the team edit page.
     */
    public function edit(Request $request, Team $team, CollaboratingTeams $collaborating): Response
    {
        $user = $request->user();

        return Inertia::render('teams/edit', [
            // The Team page, drawn behind the floating settings window.
            'background' => $this->teamsPage($user, $collaborating),
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'isPersonal' => $team->is_personal,
            ],
            /* In the order they joined: the unique (team_id, team_role) index would otherwise sort them by role. */
            'members' => $team->members()->orderBy('team_members.id')->get()->map(function (User $member) {
                /** @var Membership $membership */
                $membership = $member->getRelation('pivot');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    /*
                     * Through avatarUrl(), not off users.avatar: that column
                     * holds only what the OAuth provider handed over, so a
                     * teammate who uploaded a picture kept showing their old
                     * Google one on this list alone.
                     */
                    'avatarUrl' => $member->avatarUrl(),
                    'role' => $membership->role->value,
                    'role_label' => $membership->role->label(),
                    /* The student team role: one of the four, or null while unassigned. */
                    'teamRole' => $membership->team_role?->value,
                    'teamRoleLabel' => $membership->jobTitle(),
                ];
            }),
            'invitations' => $team->invitations()
                ->whereNull('accepted_at')
                ->get()
                ->map(fn ($invitation) => [
                    'code' => $invitation->code,
                    'email' => $invitation->email,
                    'role' => $invitation->team_role?->value ?? $invitation->role->value,
                    'role_label' => $invitation->team_role?->label() ?? __('Unassigned'),
                    'created_at' => $invitation->created_at->toISOString(),
                ]),
            'permissions' => $user->toTeamPermissions($team),
            /*
             * The roles the Project Manager hands out — Programmer, System
             * Analyst, Quality Assurance Specialist. Project Manager itself
             * moves only by transfer.
             */
            'availableRoles' => array_map(
                fn (StudentTeamRole $role): array => ['value' => $role->value, 'label' => $role->label()],
                StudentTeamRole::assignableCases(),
            ),
            /*
             * The roles already spoken for, members and pending invitations
             * together. Every picker greys these out rather than offering a
             * choice the server refuses (App\Rules\UnclaimedTeamRole).
             */
            'takenRoles' => $team->takenRoles(),
            /* Only the Project Manager assigns roles, transfers the role and batch-invites. */
            'isProjectManager' => $team->memberships()
                ->where('user_id', $user->id)
                ->where('team_role', StudentTeamRole::ProjectManager->value)
                ->exists(),
            /* Rows the batch invite may show: three at most, never past the team's open seats. */
            'batchInviteSlots' => min(3, $team->remainingSeats()),
        ]);
    }

    /**
     * Update the specified team.
     */
    public function update(SaveTeamRequest $request, Team $team): RedirectResponse
    {
        Gate::authorize('update', $team);

        $team = DB::transaction(function () use ($request, $team) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();

            $team->update(['name' => $request->validated('name')]);

            return $team;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Save a Tier I team's Group Description (spec 2026-12-06).
     *
     * Written by whoever may update the team — its Project Manager — from the
     * Team page or the profile page; back to wherever it was saved from. An
     * empty description falls back to the representative's own Description
     * (StudentGroup::description), so nothing ever shows blank.
     */
    public function updateDescription(Request $request, Team $team): RedirectResponse
    {
        Gate::authorize('update', $team);

        abort_unless(StudentGroup::for($request->user())?->team->is($team) === true, 403);

        $validated = $request->validate([
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $team->update(['description' => trim((string) ($validated['description'] ?? '')) ?: null]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group description saved.')]);

        return back();
    }

    /**
     * The viewer's Tier I group, shaped for the Team and profile pages.
     *
     * @return array<string, mixed>|null
     */
    protected function group(User $user): ?array
    {
        $group = $user->isStudent() ? StudentGroup::for($user) : null;

        if ($group === null) {
            return null;
        }

        return [
            ...$group->toArray(),
            'canEditDescription' => $user->can('update', $group->team),
        ];
    }

    /**
     * Switch the user's current team.
     */
    public function switch(Request $request, Team $team): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 403);

        $request->user()->switchTeam($team);

        return back();
    }

    /**
     * Leave the specified team.
     */
    public function leave(Request $request, Team $team, GiveOwnTeam $giveOwnTeam, PassTeamLeadership $passTeamLeadership): RedirectResponse
    {
        $user = $request->user();

        /*
         * Said in words, not as a bare 403: a page opened before the build
         * started can still offer Leave, and the member should learn why the
         * server refuses it (spec 2026-12-02).
         */
        if ($user->belongsToTeam($team) && $team->isBuilding()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Your team has an ongoing project, so you cannot leave it until the client completes the project. If your representative is unavailable, appeal to the client to replace them from the Team page.')]);

            return back();
        }

        Gate::authorize('leave', $team);

        $wasCurrent = $user->isCurrentTeam($team);

        /* A leader going hands the team to the next member first; the team stays as it is. */
        $successor = $passTeamLeadership->handle($team, $user);

        $team->memberships()
            ->where('user_id', $user->id)
            ->delete();

        /* Their own threads stop being this team's group chat. */
        Conversation::releaseFromTeam($user, $team);

        /*
         * Votes about them, and votes they cast, leave with them — the same as
         * when somebody is voted out (VoteToRemoveMember::remove). Grouped, so
         * the orWhere stays inside this team.
         */
        $team->removalVotes()
            ->where(fn ($votes) => $votes
                ->where('target_user_id', $user->id)
                ->orWhere('voter_id', $user->id))
            ->delete();

        /* A vote about them ends with them; the bell rows say so. */
        RemovalVoteStarted::conclude($team, $user, RemovalVoteStarted::LEFT);

        /*
         * Joining replaced the student's own team, so leaving the one they
         * joined hands them a fresh one — a student is always on exactly one.
         */
        if ($wasCurrent || $user->teams()->doesntExist()) {
            $giveOwnTeam->handle($user);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $successor === null
            ? __('You left the team ":name"', ['name' => $team->name])
            : __('You left the team ":name". :successor leads it now.', ['name' => $team->name, 'successor' => $successor->name])]);

        return to_route('teams.index');
    }

    /**
     * Delete the specified team.
     */
    public function destroy(DeleteTeamRequest $request, Team $team): RedirectResponse
    {
        $user = $request->user();
        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        DB::transaction(function () use ($user, $team) {
            User::where('current_team_id', $team->id)
                ->where('id', '!=', $user->id)
                ->each(fn (User $affectedUser) => $affectedUser->switchTeam($affectedUser->personalTeam()));

            $team->invitations()->delete();
            $team->memberships()->delete();
            $team->delete();
        });

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team deleted.')]);

        return to_route('teams.index');
    }
}
