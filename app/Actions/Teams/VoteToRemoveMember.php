<?php

namespace App\Actions\Teams;

use App\Enums\TeamRole;
use App\Models\Conversation;
use App\Models\Team;
use App\Models\TeamRemovalVote;
use App\Models\User;
use App\Notifications\Teams\RemovalVoteStarted;
use App\Notifications\Teams\RemovedFromTeam;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Record one member's say on removing another, and act on it once the vote
 * is decided.
 *
 * Removal is not one person's decision. A team is four people at most and they
 * are seeing a project through together, so somebody being put out of it is
 * the group's call — every member except the one being removed has to say yes.
 *
 * That threshold is what keeps small teams working the way they always did: in
 * a team of two, "everyone except the target" is one person, so the remaining
 * member decides alone and nothing feels ceremonial. It only becomes a vote
 * when there is actually a group to disagree.
 *
 * Because it takes everybody, a single "no" settles it the other way: the
 * vote cannot pass any more, so reject() closes it and the member stays. Each
 * member has one say per vote — a second approval, or a no after a yes, is
 * refused rather than counted. There is still no separate proposal table: a
 * vote is open while at least one current member has said yes.
 *
 * The leader can be voted out too (since 2026-11-30). The team then passes to
 * the remaining member with the highest role (PassTeamLeadership, by
 * ChooseTeamRepresentative's hierarchy) and carries on as it is.
 *
 * The other voters are told when a vote opens (RemovalVoteStarted, in the
 * bell), and those same rows are rewritten with the result when it ends.
 */
class VoteToRemoveMember
{
    public function __construct(
        private readonly GiveOwnTeam $giveOwnTeam,
        private readonly PassTeamLeadership $passTeamLeadership,
    ) {}

    /**
     * Vote yes to removing the target.
     *
     * @return array{removed: bool, votes: int, needed: int, newLeader: User|null}
     */
    public function handle(Team $team, User $target, User $voter): array
    {
        $result = DB::transaction(function () use ($team, $target, $voter): array {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $electorate = $this->electorate($team, $target);
            $this->ensureMayVote($electorate, $target, $voter);
            $this->ensureNotBuilding($team);

            $cast = $this->approvals($team, $target, $electorate);

            if ($cast->contains($voter->id)) {
                throw ValidationException::withMessages([
                    'vote' => __('You have already voted on removing :name.', ['name' => $target->name]),
                ]);
            }

            $team->removalVotes()->create([
                'target_user_id' => $target->id,
                'voter_id' => $voter->id,
            ]);

            $votes = $cast->count() + 1;
            $needed = $electorate->count();
            $opened = $cast->isEmpty();

            if ($votes < $needed) {
                return ['removed' => false, 'votes' => $votes, 'needed' => $needed, 'newLeader' => null, 'opened' => $opened, 'electorate' => $electorate];
            }

            $newLeader = $this->remove($team, $target);

            return ['removed' => true, 'votes' => $votes, 'needed' => $needed, 'newLeader' => $newLeader, 'opened' => $opened, 'electorate' => $electorate];
        });

        /* After the commit, so nobody is told about a vote a rollback undid. */
        if ($result['removed']) {
            RemovalVoteStarted::conclude($team, $target, RemovalVoteStarted::PASSED, $voter, $result['newLeader']);
            $this->tellRemovedMember($team, $target);
        } elseif ($result['opened']) {
            Notification::send(
                User::query()->whereIn('id', $result['electorate']->reject(fn (int $id): bool => $id === $voter->id))->get(),
                new RemovalVoteStarted($team, $target, $voter),
            );
        }

        return [
            'removed' => $result['removed'],
            'votes' => $result['votes'],
            'needed' => $result['needed'],
            'newLeader' => $result['newLeader'],
        ];
    }

    /**
     * Vote no, which closes the vote: it needed everybody, so it cannot pass.
     */
    public function reject(Team $team, User $target, User $voter): void
    {
        DB::transaction(function () use ($team, $target, $voter): void {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            $electorate = $this->electorate($team, $target);
            $this->ensureMayVote($electorate, $target, $voter);

            $cast = $this->approvals($team, $target, $electorate);

            if ($cast->isEmpty()) {
                throw ValidationException::withMessages([
                    'vote' => __('Nobody has asked to remove :name, so there is no vote to answer.', ['name' => $target->name]),
                ]);
            }

            if ($cast->contains($voter->id)) {
                throw ValidationException::withMessages([
                    'vote' => __('You have already voted on removing :name.', ['name' => $target->name]),
                ]);
            }

            $team->removalVotes()->where('target_user_id', $target->id)->delete();
        });

        RemovalVoteStarted::conclude($team, $target, RemovalVoteStarted::REJECTED, $voter);
    }

    /**
     * The members who get a say: everybody on the team except the target.
     *
     * Counted from the members who are actually still here rather than from
     * every vote ever cast: somebody who has since left the team should not
     * carry a removal they can no longer be part of.
     *
     * @return Collection<int, int>
     */
    protected function electorate(Team $team, User $target): Collection
    {
        return $team->members()
            ->where('users.id', '!=', $target->id)
            ->pluck('users.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }

    /**
     * Who has said yes so far, among the members who still get a say.
     *
     * @param  Collection<int, int>  $electorate
     * @return Collection<int, int>
     */
    protected function approvals(Team $team, User $target, Collection $electorate): Collection
    {
        return $team->removalVotes()
            ->where('target_user_id', $target->id)
            ->whereIn('voter_id', $electorate)
            ->pluck('voter_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }

    /**
     * Refuse anybody without a say: a stranger, and the target themselves.
     *
     * @param  Collection<int, int>  $electorate
     */
    protected function ensureMayVote(Collection $electorate, User $target, User $voter): void
    {
        if ($voter->is($target)) {
            throw ValidationException::withMessages([
                'vote' => __('You cannot vote on removing yourself. Leave the team instead.'),
            ]);
        }

        if (! $electorate->contains($voter->id)) {
            throw ValidationException::withMessages([
                'vote' => __('Only the other members of this team vote on removing :name.', ['name' => $target->name]),
            ]);
        }
    }

    /**
     * Tell the member who was voted off, in the bell and on any page they have open.
     *
     * The bell row is also what EnsureTeamMembership reads to turn a visit to
     * the old team into the Team page with this message, instead of a 403.
     * The live pop-up is a courtesy: a broadcaster that is down is logged,
     * never allowed to fail a removal that has already happened.
     */
    protected function tellRemovedMember(Team $team, User $target): void
    {
        try {
            $target->notify(new RemovedFromTeam($team));
        } catch (Throwable $exception) {
            Log::warning('A member was removed from a team but could not be told live.', [
                'team_id' => $team->id,
                'user_id' => $target->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Refuse removing anybody while the team has an ongoing project.
     *
     * Since 2026-12-02 nobody is put off a team that is building for a
     * client (Team::isBuilding) — not by the leader, not by a vote — because
     * the client is relying on the team the contract was signed with. A
     * representative who is no longer available is replaced through an appeal
     * to the client instead (FileRepresentativeAppeal). A "no" still closes a
     * vote opened before the build, since that changes nobody's membership.
     */
    protected function ensureNotBuilding(Team $team): void
    {
        if ($team->isBuilding()) {
            throw ValidationException::withMessages([
                'vote' => self::ongoingProjectMessage(),
            ]);
        }
    }

    /**
     * What a member is told when the team's ongoing project stops a removal.
     */
    public static function ongoingProjectMessage(): string
    {
        return __('Your team has an ongoing project, so nobody can be removed from it until the client completes the project. If your representative is unavailable, appeal to the client to replace them from the Team page.');
    }

    /**
     * Take one member out, and clear every vote that named them.
     *
     * Both directions: the votes to remove them, and the votes they cast about
     * somebody else. Leaving either behind would let a decision made by a
     * person who is no longer on the team settle a later one.
     *
     * @return User|null The new leader, when the member removed led the team.
     */
    protected function remove(Team $team, User $target): ?User
    {
        $wasCurrent = $target->isCurrentTeam($team);

        /* Before the row goes: a leader voted out hands the team on, it is not left leaderless. */
        $newLeader = $this->passTeamLeadership->handle($team, $target);

        $team->memberships()->where('user_id', $target->id)->delete();

        /* Their own threads stop being this team's group chat. */
        Conversation::releaseFromTeam($target, $team);

        /*
         * Grouped. Left ungrouped, the orWhere escapes the relation's own
         * team_id constraint by operator precedence — `team_id = X AND target
         * = Y OR voter = Y` — and takes this person's votes out of every other
         * team they belong to as well.
         */
        $team->removalVotes()
            ->where(fn ($votes) => $votes
                ->where('target_user_id', $target->id)
                ->orWhere('voter_id', $target->id))
            ->delete();

        /*
         * Joining replaced the student's own team, so being removed from the
         * one they joined hands them a fresh one. See GiveOwnTeam.
         */
        if ($wasCurrent || $target->teams()->doesntExist()) {
            $this->giveOwnTeam->handle($target);
        }

        return $newLeader;
    }

    /**
     * The open votes on a team, for the Team page.
     *
     * One row per member somebody has asked to remove, with how far the vote
     * has got and what the viewer may still do about it.
     *
     * @return list<array{targetId: int, targetName: string, targetAvatarUrl: string|null, targetIsLeader: bool, openedBy: string|null, approvals: int, needed: int, approvedBy: list<string>, viewerHasVoted: bool, viewerIsTarget: bool, viewerCanVote: bool}>
     */
    public function openVotes(Team $team, User $viewer): array
    {
        $members = $team->members()->orderBy('team_members.id')->get()->keyBy('id');

        /** @var Collection<int, Collection<int, TeamRemovalVote>> $byTarget */
        $byTarget = $team->removalVotes()
            ->whereIn('target_user_id', $members->keys())
            ->whereIn('voter_id', $members->keys())
            ->orderBy('id')
            ->get()
            ->groupBy('target_user_id');

        return $members
            ->filter(fn (User $member): bool => $byTarget->has($member->id))
            ->map(function (User $target) use ($byTarget, $members, $viewer): array {
                $votes = $byTarget->get($target->id)->reject(fn (TeamRemovalVote $vote): bool => $vote->voter_id === $target->id);
                $approvedBy = $votes->map(fn (TeamRemovalVote $vote): string => $members->get($vote->voter_id)->name)->values();
                $viewerHasVoted = $votes->contains('voter_id', $viewer->id);
                $viewerIsTarget = $target->is($viewer);

                return [
                    'targetId' => $target->id,
                    'targetName' => $target->name,
                    'targetAvatarUrl' => $target->avatarUrl(),
                    'targetIsLeader' => $target->getRelation('pivot')->role === TeamRole::Owner,
                    'openedBy' => $approvedBy->first(),
                    'approvals' => $votes->count(),
                    'needed' => $members->count() - 1,
                    'approvedBy' => $approvedBy->all(),
                    'viewerHasVoted' => $viewerHasVoted,
                    'viewerIsTarget' => $viewerIsTarget,
                    'viewerCanVote' => ! $viewerIsTarget && ! $viewerHasVoted,
                ];
            })
            ->filter(fn (array $vote): bool => $vote['approvals'] > 0)
            ->values()
            ->all();
    }
}
