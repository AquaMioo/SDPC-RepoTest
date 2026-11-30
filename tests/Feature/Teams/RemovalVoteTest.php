<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\RemovalVoteStarted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Voting a member off the team: found on the Team page, announced in the bell.
 *
 * Every member except the target has a say; removal needs all of them, so one
 * rejection closes the vote. The others are notified once when it opens, and
 * those same bell rows say how it ended.
 */
class RemovalVoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_a_vote_notifies_the_other_voters_in_the_bell(): void
    {
        [$team, $leader, $two, $three, $four] = $this->teamOfFour();

        $this->actingAs($two)->delete(route('teams.members.destroy', [$team, $four]));

        /* Everyone with a say except the one who opened it — not the target. */
        $this->assertSame(1, $leader->fresh()->notifications()->where('type', RemovalVoteStarted::class)->count());
        $this->assertSame(1, $three->fresh()->notifications()->where('type', RemovalVoteStarted::class)->count());
        $this->assertSame(0, $two->fresh()->notifications()->count());
        $this->assertSame(0, $four->fresh()->notifications()->count());

        $this->actingAs($three->fresh())
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('unreadNotifications', 1)
                ->where('recentNotifications.0.title', "{$two->name} started a vote to remove {$four->name} from {$team->name}")
                ->where('recentNotifications.0.url', route('teams.index').'#team-votes'));
    }

    public function test_a_second_vote_on_the_same_question_sends_nothing_more(): void
    {
        [$team, $leader, $two, $three, $four] = $this->teamOfFour();

        $this->actingAs($two)->delete(route('teams.members.destroy', [$team, $four]));
        $this->actingAs($three)->delete(route('teams.members.destroy', [$team, $four]));

        $this->assertSame(1, $leader->fresh()->notifications()->where('type', RemovalVoteStarted::class)->count());
        $this->assertSame(1, $three->fresh()->notifications()->where('type', RemovalVoteStarted::class)->count());
        $this->assertSame(0, $two->fresh()->notifications()->count());
    }

    public function test_every_member_finds_the_vote_on_the_team_page(): void
    {
        [$team, $leader, $two, $three, $four] = $this->teamOfFour();

        $this->actingAs($two)->delete(route('teams.members.destroy', [$team, $four]));

        /* A member who is not the leader sees it and may vote. */
        $this->actingAs($three)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('teams/index')
                ->has('removalVotes', 1)
                ->where('removalVotes.0.targetName', $four->name)
                ->where('removalVotes.0.openedBy', $two->name)
                ->where('removalVotes.0.approvals', 1)
                ->where('removalVotes.0.needed', 3)
                ->where('removalVotes.0.viewerCanVote', true)
                ->where('removalVotes.0.viewerHasVoted', false));

        /* The one who voted sees that they have. */
        $this->actingAs($two)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('removalVotes.0.viewerHasVoted', true)
                ->where('removalVotes.0.viewerCanVote', false));

        /* The member being voted on sees it but cannot vote. */
        $this->actingAs($four)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('removalVotes.0.viewerIsTarget', true)
                ->where('removalVotes.0.viewerCanVote', false));
    }

    public function test_a_duplicate_vote_is_refused(): void
    {
        [$team, , $two, , $four] = $this->teamOfFour();

        $this->actingAs($two)->delete(route('teams.members.destroy', [$team, $four]));

        $this->actingAs($two)
            ->from(route('teams.index'))
            ->delete(route('teams.members.destroy', [$team, $four]))
            ->assertRedirect(route('teams.index'))
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertSame(1, $team->removalVotes()->count());

        /* A no after a yes is a second vote too. */
        $this->actingAs($two)
            ->post(route('teams.members.keep', [$team, $four]))
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertSame(1, $team->removalVotes()->count());
        $this->assertTrue($four->fresh()->belongsToTeam($team));
    }

    public function test_one_rejection_keeps_the_member_and_closes_the_vote(): void
    {
        [$team, $leader, $two, $three, $four] = $this->teamOfFour();

        $this->actingAs($two)->delete(route('teams.members.destroy', [$team, $four]));
        $this->actingAs($three)->delete(route('teams.members.destroy', [$team, $four]));

        $this->actingAs($leader)
            ->from(route('teams.index'))
            ->post(route('teams.members.keep', [$team, $four]))
            ->assertRedirect(route('teams.index'))
            ->assertInertiaFlash('toast.type', 'success');

        $this->assertTrue($four->fresh()->belongsToTeam($team));
        $this->assertSame(0, $team->removalVotes()->count());

        /* The bell rows now say it did not pass, and the team is unchanged. */
        $row = $three->fresh()->notifications()->where('type', RemovalVoteStarted::class)->sole();
        $this->assertSame(RemovalVoteStarted::REJECTED, $row->data['outcome']);
        $this->assertNull($row->read_at);

        $this->actingAs($three->fresh())
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('removalVotes', 0)
                ->where('recentNotifications.0.title', "The vote to remove {$four->name} did not pass"));

        $this->assertTrue($leader->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(4, $team->fresh()->members()->count());
    }

    public function test_a_unanimous_vote_removes_the_member_and_updates_the_bell(): void
    {
        [$team, $leader, $two, $three, $four] = $this->teamOfFour();

        foreach ([$two, $three, $leader] as $voter) {
            $this->actingAs($voter)->delete(route('teams.members.destroy', [$team, $four]));
        }

        $this->assertFalse($four->fresh()->belongsToTeam($team));
        $this->assertSame(0, $team->removalVotes()->count());

        foreach ([$leader, $three] as $member) {
            $row = $member->fresh()->notifications()->where('type', RemovalVoteStarted::class)->sole();
            $this->assertSame(RemovalVoteStarted::PASSED, $row->data['outcome']);
        }

        $this->actingAs($three->fresh())
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('removalVotes', 0)
                ->where('recentNotifications.0.title', "{$four->name} was removed from {$team->name}"));

        /* Removed, they are back on a team of their own. */
        $this->assertTrue($four->fresh()->ownsTeam($four->fresh()->currentTeam));
    }

    public function test_voting_out_the_leader_says_who_leads_now(): void
    {
        [$team, $leader, $two, $three, $four] = $this->teamOfFour();

        foreach ([$two, $three, $four] as $voter) {
            $this->actingAs($voter)->delete(route('teams.members.destroy', [$team, $leader]));
        }

        $this->assertTrue($two->fresh()->ownsTeam($team->fresh()));

        $row = $three->fresh()->notifications()->where('type', RemovalVoteStarted::class)->sole();
        $this->assertSame(RemovalVoteStarted::PASSED, $row->data['outcome']);
        $this->assertSame($two->name, $row->data['new_leader_name']);
    }

    public function test_nobody_votes_on_themselves_and_strangers_have_no_say(): void
    {
        [$team, , $two, , $four] = $this->teamOfFour();
        $stranger = User::factory()->student()->create();

        $this->actingAs($four)
            ->delete(route('teams.members.destroy', [$team, $four]))
            ->assertForbidden();

        $this->actingAs($stranger)
            ->delete(route('teams.members.destroy', [$team, $four]))
            ->assertForbidden();

        $this->actingAs($stranger)
            ->post(route('teams.members.keep', [$team, $four]))
            ->assertForbidden();

        $this->assertSame(0, $team->removalVotes()->count());
    }

    public function test_there_is_nothing_to_reject_before_a_vote_opens(): void
    {
        [$team, , $two, , $four] = $this->teamOfFour();

        $this->actingAs($two)
            ->post(route('teams.members.keep', [$team, $four]))
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertTrue($four->fresh()->belongsToTeam($team));
    }

    public function test_a_vote_ends_when_its_target_leaves(): void
    {
        [$team, $leader, $two, , $four] = $this->teamOfFour();

        $this->actingAs($two)->delete(route('teams.members.destroy', [$team, $four]));
        $this->actingAs($four)->delete(route('teams.leave', $team));

        $this->assertSame(0, $team->removalVotes()->count());
        $this->assertSame(
            RemovalVoteStarted::LEFT,
            $leader->fresh()->notifications()->where('type', RemovalVoteStarted::class)->sole()->data['outcome'],
        );
    }

    /**
     * A student's team with three others who joined it, in order.
     *
     * @return array{0: Team, 1: User, 2: User, 3: User, 4: User}
     */
    private function teamOfFour(): array
    {
        $leader = User::factory()->student()->create();
        $team = $leader->currentTeam;
        $members = [];

        foreach ([StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst, StudentTeamRole::QualityAssuranceSpecialist] as $role) {
            $member = User::factory()->student()->create();
            $ownTeam = $member->currentTeam;

            $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => $role->value]);
            $member->switchTeam($team);
            $ownTeam->memberships()->delete();
            $ownTeam->delete();

            $members[] = $member->refresh();
        }

        return [$team->refresh(), $leader->refresh(), ...$members];
    }
}
