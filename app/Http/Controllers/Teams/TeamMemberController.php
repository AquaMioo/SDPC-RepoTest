<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\BatchAddTeamMembers;
use App\Actions\Teams\TransferProjectManager;
use App\Actions\Teams\VoteToRemoveMember;
use App\Enums\StudentTeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\BatchAddTeamMembersRequest;
use App\Http\Requests\Teams\TransferProjectManagerRequest;
use App\Http\Requests\Teams\UpdateTeamMemberRequest;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class TeamMemberController extends Controller
{
    /**
     * Add up to three teammates at once (Multi-Row Batch Team Invite).
     *
     * The Project Manager's tool (TeamPolicy::inviteMember). Every row is
     * validated before anything is written, then the batch is added in one
     * transaction (BatchAddTeamMembers).
     */
    public function batchStore(BatchAddTeamMembersRequest $request, Team $team, BatchAddTeamMembers $batch): RedirectResponse
    {
        Gate::authorize('inviteMember', $team);

        $added = $batch->handle($team, $request->user(), array_values($request->validated('members')));

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(
            '{1} :count teammate added. They have been emailed how to log in.|[2,*] :count teammates added. Each has been emailed how to log in.',
            count($added),
            ['count' => count($added)],
        )]);

        return to_route('teams.edit', ['team' => $team->slug]);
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
     * vote, and the owner cannot be voted out at all.
     */
    public function destroy(Request $request, Team $team, User $user, VoteToRemoveMember $vote): RedirectResponse
    {
        $voter = $request->user();

        abort_unless($voter->belongsToTeam($team), 403);
        abort_unless($user->belongsToTeam($team), 404);

        /*
         * A team left with nobody able to rename it, invite to it or answer
         * for it is worse than one holding a member somebody wanted out. The
         * owner leaves by handing the team over or deleting it.
         */
        abort_if($team->owner()?->is($user), 403, __('The team owner cannot be removed.'));

        $result = $vote->handle($team, $user, $voter);

        Inertia::flash('toast', $result['removed']
            ? ['type' => 'success', 'message' => __('Member removed.')]
            : [
                'type' => 'success',
                'message' => __('Your vote is in — :votes of :needed. :name leaves the team once everybody else agrees.', [
                    'votes' => $result['votes'],
                    'needed' => $result['needed'],
                    'name' => $user->name,
                ]),
            ]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }
}
