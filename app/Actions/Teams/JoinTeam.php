<?php

namespace App\Actions\Teams;

use App\Actions\Messaging\SeatTeammatesInProjectChat;
use App\Enums\TeamRole;
use App\Models\Conversation;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\InviteeJoinedAnotherTeam;
use App\Support\StudentTier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Put a student on the team that invited them — and keep them on one team.
 *
 * A student belongs to exactly one team. Two or more is never allowed, so
 * joining is decided by what the student is on already:
 *
 *   - their own team, with nobody else in it → that team is dissolved and the
 *     team they joined becomes theirs ("You've joined the team")
 *   - their own team, with people who joined them → refused: they lead a group
 *     ("You've created the team"), and walking out on it is not a side effect
 *     of accepting an invitation
 *   - somebody else's team → refused: leave it first
 *
 * Only students join teams. A client's team is the business, and the client
 * side neither invites nor is invited — an invitation that somehow reaches a
 * client account is refused rather than seating them in a student group.
 */
class JoinTeam
{
    public function __construct(private readonly SeatTeammatesInProjectChat $seatTeammates) {}

    /**
     * Accept an invitation for the user.
     *
     * @throws ValidationException when the student already belongs to a team that cannot be replaced.
     */
    public function handle(User $user, TeamInvitation $invitation): Team
    {
        $team = $invitation->team;

        $joined = DB::transaction(function () use ($user, $invitation, $team): Team {
            $replaced = $this->replaceableTeams($user, $team);

            /*
             * A Member with the team role the invitation promised, if it is
             * still free; one-per-role is enforced by the database too, so a
             * role claimed in the meantime joins them unassigned instead.
             */
            $team->memberships()->firstOrCreate(
                ['user_id' => $user->id],
                [
                    'role' => TeamRole::Member,
                    'team_role' => $invitation->team_role !== null
                        && ! $team->memberships()->where('team_role', $invitation->team_role)->exists()
                        ? $invitation->team_role
                        : null,
                ],
            );

            $invitation->update(['accepted_at' => now()]);

            $user->switchTeam($team);

            foreach ($replaced as $old) {
                $this->dissolve($old);
            }

            $this->cancelOtherInvitations($user, $invitation);

            return $team;
        });

        /*
         * Joining a team that is already building puts the newcomer in the
         * chat with that client, after the commit so a messaging fault cannot
         * undo the join.
         */
        foreach ($joined->members()->get() as $member) {
            /* Every member holding a build, not only the Project Manager (transfers move the role). */
            if ($member->isNot($user) && $member->holdsProjectInHand()) {
                $this->seatTeammates->handle($member);
            }
        }

        return $joined;
    }

    /**
     * Cancel the other team invitations waiting for this student, and tell
     * whoever sent each one.
     *
     * Joining one team means none of the others can be accepted, and their
     * senders were left waiting on an answer that could not come. A failed
     * email never undoes the join.
     */
    protected function cancelOtherInvitations(User $user, TeamInvitation $accepted): void
    {
        $others = TeamInvitation::query()
            ->pendingFor($user->email)
            ->whereKeyNot($accepted->id)
            ->with(['team', 'inviter'])
            ->get();

        foreach ($others as $other) {
            try {
                $other->inviter?->notify(new InviteeJoinedAnotherTeam($other, $user, $accepted->team));
            } catch (Throwable $exception) {
                Log::warning('A team invitation was cancelled but its sender could not be told.', [
                    'team_invitation_id' => $other->id,
                    'reason' => $exception->getMessage(),
                ]);
            }

            $other->delete();
        }
    }

    /**
     * Why the student cannot join another team, or null when they can.
     *
     * Asked before an invitation is sent as well as when it is accepted, so a
     * team lead is told up front rather than their invitee finding out later.
     *
     * @param  bool  $toThemselves  Word it for the student rather than for whoever is inviting them.
     */
    public function refusal(User $user, ?Team $joining = null, bool $toThemselves = false): ?string
    {
        if (! $user->isStudent()) {
            return __('Only students can be invited to a team.');
        }

        /*
         * A Tier II student works alone (spec 2026-12-06): no team section,
         * and no joining one — an invitation sent before they reached Tier II
         * cannot pull them back into a team either.
         */
        if (StudentTier::isTierTwo($user)) {
            return $toThemselves
                ? __('You are Tier II now, so you work as an independent developer and cannot join a team.')
                : __(':name is Tier II, so they work as an independent developer and cannot join a team.', ['name' => $user->name]);
        }

        /*
         * A student on a build stays with it. A teammate is also caught below
         * (they already sit on someone else's team); this is for the student
         * who holds the project with a team of one.
         */
        if ($user->isLockedToProject() && ! ($joining !== null && $user->belongsToTeam($joining))) {
            return $toThemselves
                ? __('You are working on a project, so you cannot join another team until the client completes it.')
                : __(':name is working on a project, so they cannot join another team until the client completes it.', ['name' => $user->name]);
        }

        foreach ($user->teams()->get() as $current) {
            if ($joining !== null && $current->is($joining)) {
                continue;
            }

            if (! $user->ownsTeam($current)) {
                return $toThemselves
                    ? __('You are already on the team ":team". A student can only be on one team, so leave it first and then accept.', ['team' => $current->name])
                    : __(':name is already on the team ":team". A student can only be on one team, so they have to leave it first.', ['name' => $user->name, 'team' => $current->name]);
            }

            if (! $current->isSolo()) {
                return $toThemselves
                    ? __('You lead the team ":team", and others have joined you. A student can only be on one team, so you cannot join another while you lead yours.', ['team' => $current->name])
                    : __(':name leads the team ":team", which others have joined. A student can only be on one team, so they cannot join another while they lead theirs.', ['name' => $user->name, 'team' => $current->name]);
            }
        }

        return $joining === null ? null : $this->tierRefusal($joining, StudentTier::tier($user), $user, $toThemselves);
    }

    /**
     * Why a student of this tier cannot be on the team, or null when the tiers match.
     *
     * Tier I and Tier II students never share a team (spec 2026-12-03): a Tier I
     * team invites only Tier I students and a Tier II team only Tier II. Every
     * door onto a team asks this — sending an invitation, accepting one, and
     * the batch invite — so it cannot be got round by a direct request. The
     * team's tier is its other members' (StudentTier::tier, each counted on
     * their own completed projects).
     *
     * @param  User|null  $student  The student joining; null for an account the batch invite is about to create (always Tier I).
     * @param  bool  $toThemselves  Word it for the student rather than for whoever is inviting them.
     */
    public function tierRefusal(Team $team, int $tier, ?User $student = null, bool $toThemselves = false): ?string
    {
        $mismatch = $team->members()
            ->when($student !== null, fn ($members) => $members->where('users.id', '!=', $student->id))
            ->get()
            ->map(fn (User $member): int => StudentTier::tier($member))
            ->first(fn (int $memberTier): bool => $memberTier !== $tier);

        if ($mismatch === null) {
            return null;
        }

        $words = [
            'name' => $student?->name ?? __('A new account'),
            'tier' => StudentTier::label($tier),
            'team' => $team->name,
            'other' => StudentTier::label($mismatch),
        ];

        if ($toThemselves) {
            return __('You are :tier, but ":team" is a :other team. Tier I and Tier II students cannot be on the same team, so you can only join a :tier team.', $words);
        }

        return $student === null
            ? __('A new account starts at Tier I, but your team is :other. Tier I and Tier II students cannot be on the same team, so you can only add :other students.', $words)
            : __(':name is :tier, but your team is :other. Tier I and Tier II students cannot be on the same team, so you can only invite :other students.', $words);
    }

    /**
     * The student's own solo teams, which joining replaces.
     *
     * @return list<Team>
     */
    protected function replaceableTeams(User $user, Team $joining): array
    {
        $refusal = $this->refusal($user, $joining, toThemselves: true);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['invitation' => $refusal]);
        }

        return $user->teams()
            ->where('teams.id', '!=', $joining->id)
            ->get()
            ->all();
    }

    /**
     * Remove a solo team the student no longer needs.
     *
     * Everything that hangs off a team goes with it: its membership, the
     * invitations it had sent (they would otherwise invite people into a team
     * that no longer exists), and any removal votes. A thread that had this
     * team attached falls back to the student alone; opening it again adopts
     * the team they joined.
     */
    protected function dissolve(Team $team): void
    {
        $threads = Conversation::query()->where('student_team_id', $team->id);

        DB::table('conversation_members')->whereIn('conversation_id', (clone $threads)->select('id'))->delete();

        $threads->update(['student_team_id' => null]);

        $team->invitations()->delete();
        $team->removalVotes()->delete();
        $team->memberships()->delete();
        $team->delete();
    }
}
