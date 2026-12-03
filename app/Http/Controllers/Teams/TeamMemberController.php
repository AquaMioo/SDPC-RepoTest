<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\BatchAddTeamMembers;
use App\Actions\Teams\LookUpStudents;
use App\Actions\Teams\TransferProjectManager;
use App\Actions\Teams\VoteToRemoveMember;
use App\Enums\StudentTeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\BatchAddTeamMembersRequest;
use App\Http\Requests\Teams\TransferProjectManagerRequest;
use App\Http\Requests\Teams\UpdateTeamMemberRequest;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    /**
     * Invite up to three teammates at once (Add Teammates).
     *
     * The Project Manager's tool (TeamPolicy::inviteMember) and, since
     * 2026-12-04, the team's only way to invite. Every row is validated before
     * anything is written, then the invitations are made in one transaction
     * (BatchAddTeamMembers).
     */
    public function batchStore(BatchAddTeamMembersRequest $request, Team $team, BatchAddTeamMembers $batch): RedirectResponse
    {
        Gate::authorize('inviteMember', $team);

        $sent = $batch->handle($team, $request->user(), $request->invitees());

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(
            '{1} Invitation sent. They join the team once they accept it.|[2,*] :count invitations sent. Each joins the team once they accept.',
            count($sent),
            ['count' => count($sent)],
        )]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Suggest students for an Add Teammates row as the Project Manager types.
     *
     * Names, pictures and courses only — never an email address — and never
     * anybody already on the team or already invited to it (LookUpStudents).
     */
    public function suggestions(Request $request, Team $team, LookUpStudents $lookUp): JsonResponse
    {
        Gate::authorize('inviteMember', $team);

        return response()->json([
            'students' => $lookUp->suggestions($team, $request->user(), (string) $request->query('query', '')),
        ]);
    }

    /**
     * Hand the Project Manager role, and the team with it, to another member.
     *
     * Only the current Project Manager (TeamPolicy::updateMember). They keep
     * the role the new one had, pick a free role, or take none.
     */
    public function transferManager(TransferProjectManagerRequest $request, Team $team, TransferProjectManager $transfer): RedirectResponse
    {
        Gate::authorize('updateMember', $team);

        $to = User::query()->findOrFail($request->integer('user_id'));
        $formerRole = $request->validated('former_role');

        $transfer->handle(
            $team,
            $request->user(),
            $to,
            formerRole: StudentTeamRole::tryFrom((string) $formerRole),
            swap: $formerRole === null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name is now the Project Manager.', ['name' => $to->name])]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Assign, change or clear a member's team role.
     *
     * The Project Manager's call (TeamPolicy::updateMember — only the team's
     * owner holds UpdateMember, and the owner is the Project Manager). The
     * Project Manager's own role moves only by transfer.
     */
    public function update(UpdateTeamMemberRequest $request, Team $team, User $user): RedirectResponse
    {
        Gate::authorize('updateMember', $team);

        DB::transaction(function () use ($request, $team, $user): void {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $membership = $team->memberships()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();

            abort_if(
                $membership->team_role === StudentTeamRole::ProjectManager,
                403,
                __('The Project Manager role moves only by transfer.'),
            );

            $membership->update(['team_role' => StudentTeamRole::tryFrom((string) $request->validated('role'))]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Member role updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Vote to remove the specified team member.
     *
     * Removal is the group's call, not one person's: every member except the
     * one being removed has to agree. This endpoint records the caller's vote
     * and takes the member out on the last one — so in a team of two, where
     * "everyone except the target" is a single person, it still behaves like
     * the direct removal it used to be.
     *
     * Any member may vote, which is why there is no `removeMember` gate here.
     * That permission asks "may you remove somebody", and now nobody can on
     * their own. What guards this instead is membership: a stranger cannot
     * vote, nobody votes on themselves, and nobody votes twice.
     *
     * The leader can be voted out too (since 2026-11-30): the team passes to
     * the remaining member with the highest role rather than being left
     * without one.
     *
     * Answers back to wherever the vote was cast — the Team page's vote panel
     * or the team window — and says a refusal in a toast on either.
     */
    public function destroy(Request $request, Team $team, User $user, VoteToRemoveMember $vote): RedirectResponse
    {
        $voter = $request->user();

        abort_unless($voter->belongsToTeam($team), 403);
        abort_unless($user->belongsToTeam($team), 404);
        /* Nobody votes on themselves — a member who wants out leaves. */
        abort_if($voter->is($user), 403, __('You cannot vote on removing yourself. Leave the team instead.'));

        try {
            $result = $vote->handle($team, $user, $voter);
        } catch (ValidationException $refused) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->validator->errors()->first()]);

            return back();
        }

        Inertia::flash('toast', match (true) {
            $result['removed'] && $result['newLeader'] !== null => [
                'type' => 'success',
                'message' => __(':name was removed from the team. :leader leads it now.', ['name' => $user->name, 'leader' => $result['newLeader']->name]),
            ],
            $result['removed'] => ['type' => 'success', 'message' => __('Member removed.')],
            default => [
                'type' => 'success',
                'message' => __('Your vote is in — :votes of :needed. :name leaves the team once everybody else agrees.', [
                    'votes' => $result['votes'],
                    'needed' => $result['needed'],
                    'name' => $user->name,
                ]),
            ],
        });

        /* The voter may have voted themselves off the page's team list; the Team page always exists. */
        return $voter->belongsToTeam($team) ? back() : to_route('teams.index');
    }

    /**
     * Vote against removing the specified team member.
     *
     * Removal needs every other member's yes, so one no decides it: the vote
     * closes, the member stays, and the bell rows about it say it did not pass.
     */
    public function keep(Request $request, Team $team, User $user, VoteToRemoveMember $vote): RedirectResponse
    {
        $voter = $request->user();

        abort_unless($voter->belongsToTeam($team), 403);
        abort_unless($user->belongsToTeam($team), 404);
        abort_if($voter->is($user), 403, __('You cannot vote on removing yourself. Leave the team instead.'));

        try {
            $vote->reject($team, $user, $voter);
        } catch (ValidationException $refused) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->validator->errors()->first()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The vote to remove :name did not pass. :name stays on the team.', ['name' => $user->name])]);

        return back();
    }
}
