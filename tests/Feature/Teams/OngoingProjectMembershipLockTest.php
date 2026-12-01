<?php

namespace Tests\Feature\Teams;

use App\Enums\AgreementStatus;
use App\Enums\ProjectStatus;
use App\Enums\StudentTeamRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Teams\Concerns\BuildsStudentTeams;
use Tests\TestCase;

/**
 * Nobody joins the exits while the team has an ongoing project (spec
 * 2026-12-02): no leaving, no removing — not by the leader, not by a vote —
 * and no deleting the account to get out. The server refuses with a warning;
 * the representative appeal stays open as the way to replace somebody.
 */
class OngoingProjectMembershipLockTest extends TestCase
{
    use BuildsStudentTeams, RefreshDatabase;

    private const WARNING = 'Your team has an ongoing project, so nobody can be removed from it until the client completes the project. If your representative is unavailable, appeal to the client to replace them from the Team page.';

    public function test_the_leader_cannot_remove_a_member_during_an_ongoing_project(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);
        $this->contractFor($leader);

        $this->actingAs($leader)
            ->from(route('teams.edit', $team))
            ->delete(route('teams.members.destroy', [$team, $member]))
            ->assertRedirect(route('teams.edit', $team))
            ->assertInertiaFlash('toast.type', 'error')
            ->assertInertiaFlash('toast.message', self::WARNING);

        $this->assertTrue($member->fresh()->belongsToTeam($team));
        $this->assertSame(0, $team->removalVotes()->count());
    }

    public function test_members_cannot_vote_anybody_out_during_an_ongoing_project(): void
    {
        [$team, $leader, [$one, $two]] = $this->studentTeam([StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst]);
        $this->contractFor($leader);

        foreach ([$one, $two] as $voter) {
            $this->actingAs($voter)
                ->delete(route('teams.members.destroy', [$team, $leader]))
                ->assertInertiaFlash('toast.message', self::WARNING);
        }

        $this->assertTrue($leader->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(0, $team->removalVotes()->count());
    }

    public function test_the_lock_also_holds_before_the_moa_is_signed(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);
        $this->contractFor($leader, AgreementStatus::AwaitingSignatures);

        $this->actingAs($leader)
            ->delete(route('teams.members.destroy', [$team, $member]))
            ->assertInertiaFlash('toast.message', self::WARNING);

        $this->actingAs($member)
            ->from(route('teams.index'))
            ->delete(route('teams.leave', $team))
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertTrue($member->fresh()->belongsToTeam($team));
    }

    public function test_a_teammate_cannot_delete_their_account_to_leave_an_ongoing_project(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);
        $this->contractFor($leader);

        $this->actingAs($member)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasErrors(['password' => 'Your account cannot be deleted while your team has an ongoing project.']);

        $this->assertNotNull($member->fresh());
        $this->assertTrue($member->fresh()->belongsToTeam($team));
    }

    public function test_membership_can_change_again_once_the_project_is_completed(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [, $agreement] = $this->contractFor($leader);

        $agreement->project->update(['status' => ProjectStatus::Completed]);

        $this->actingAs($leader)
            ->delete(route('teams.members.destroy', [$team, $member]))
            ->assertInertiaFlash('toast.type', 'success');

        $this->assertFalse($member->fresh()->belongsToTeam($team));
    }

    public function test_a_vote_opened_before_the_build_says_it_cannot_pass_during_it(): void
    {
        [$team, $leader, [$one, $two]] = $this->studentTeam([StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst]);

        /* Opened while the team was free... */
        $this->actingAs($one)->delete(route('teams.members.destroy', [$team, $two]));

        /* ...then the client took them on. */
        $this->contractFor($leader);

        $this->actingAs($leader)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('removalVotes', 1)
                ->where('removalVotes.0.teamIsBuilding', true));

        $this->actingAs($leader)
            ->delete(route('teams.members.destroy', [$team, $two]))
            ->assertInertiaFlash('toast.message', self::WARNING);

        $this->assertTrue($two->fresh()->belongsToTeam($team));
    }

    public function test_the_representative_appeal_stays_open_during_the_build(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [, $agreement] = $this->contractFor($leader);

        $this->actingAs($member)
            ->post(route('teams.representative-appeals.store', $team), [
                'agreement_id' => $agreement->id,
                'reason' => 'Our leader dropped the course and stopped answering.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $agreement->representativeAppeals()->count());
        $this->assertInstanceOf(User::class, $leader->fresh());
    }
}
