<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Agreement;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Agreements\Concerns\StartsCollaboration;
use Tests\TestCase;

/**
 * Handing the Project Manager role on (TransferProjectManager).
 *
 * The Project Manager is the team's owner, so a transfer moves the role and
 * the team's permissions together, in one locked transaction: the new one
 * can invite and assign roles straight away, the former one cannot. The
 * former Project Manager swaps into the new one's role, picks a free one, or
 * takes none. Contracts keep the student who signed them, and both students
 * keep working on the team's builds.
 */
class ProjectManagerTransferTest extends TestCase
{
    use RefreshDatabase, StartsCollaboration;

    public function test_the_project_manager_hands_the_role_on_and_swaps_into_the_new_ones_role(): void
    {
        [$manager, $team, $programmer] = $this->teamWith(StudentTeamRole::Programmer);

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), ['user_id' => $programmer->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('teams.edit', ['team' => $team->slug]));

        $this->assertMembership($team, $programmer, StudentTeamRole::ProjectManager, TeamRole::Owner);
        $this->assertMembership($team, $manager, StudentTeamRole::Programmer, TeamRole::Member);
        $this->assertTrue($programmer->is($team->fresh()->projectManager()));
    }

    public function test_the_former_project_manager_may_pick_a_free_role_or_none(): void
    {
        [$manager, $team, $programmer] = $this->teamWith(StudentTeamRole::Programmer);

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), [
                'user_id' => $programmer->id,
                'former_role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertMembership($team, $manager, StudentTeamRole::SystemAnalyst, TeamRole::Member);

        /* And back again, this time taking no role. */
        $this->actingAs($programmer)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), [
                'user_id' => $manager->id,
                'former_role' => 'none',
            ])
            ->assertSessionHasNoErrors();

        $this->assertMembership($team, $manager, StudentTeamRole::ProjectManager, TeamRole::Owner);
        $this->assertMembership($team, $programmer, null, TeamRole::Member);
    }

    public function test_the_former_project_manager_cannot_take_a_role_somebody_holds(): void
    {
        [$manager, $team, $programmer] = $this->teamWith(StudentTeamRole::Programmer);
        $analyst = User::factory()->student()->create();
        $team->members()->attach($analyst, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::SystemAnalyst->value]);

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), [
                'user_id' => $programmer->id,
                'former_role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertSessionHasErrors('former_role');

        /* Nothing moved. */
        $this->assertMembership($team, $manager, StudentTeamRole::ProjectManager, TeamRole::Owner);
        $this->assertMembership($team, $programmer, StudentTeamRole::Programmer, TeamRole::Member);
    }

    public function test_only_the_project_manager_transfers_and_only_to_a_member(): void
    {
        [$manager, $team, $programmer] = $this->teamWith(StudentTeamRole::Programmer);
        $outsider = User::factory()->student()->create();

        $this->actingAs($programmer)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), ['user_id' => $manager->id])
            ->assertForbidden();

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), ['user_id' => $outsider->id])
            ->assertSessionHasErrors('user_id');

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), ['user_id' => $manager->id])
            ->assertSessionHasErrors('user_id');

        $this->assertMembership($team, $manager, StudentTeamRole::ProjectManager, TeamRole::Owner);
    }

    /**
     * The permissions travel with the role: the new Project Manager invites
     * and assigns at once, the former one no longer can.
     */
    public function test_the_permissions_move_with_the_role(): void
    {
        Notification::fake();

        [$manager, $team, $programmer] = $this->teamWith(StudentTeamRole::Programmer);
        $invitee = User::factory()->student()->create();

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), ['user_id' => $programmer->id])
            ->assertSessionHasNoErrors();

        $this->actingAs($manager)
            ->post(route('teams.invitations.store', $team), ['email' => $invitee->email, 'role' => StudentTeamRole::QualityAssuranceSpecialist->value])
            ->assertForbidden();

        $this->actingAs($manager)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $programmer->id]), ['role' => StudentTeamRole::SystemAnalyst->value])
            ->assertForbidden();

        $this->actingAs($programmer)
            ->post(route('teams.invitations.store', $team), ['email' => $invitee->email, 'role' => StudentTeamRole::QualityAssuranceSpecialist->value])
            ->assertSessionHasNoErrors();

        $this->actingAs($programmer)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $manager->id]), ['role' => StudentTeamRole::SystemAnalyst->value])
            ->assertSessionHasNoErrors();

        $this->assertMembership($team, $manager, StudentTeamRole::SystemAnalyst, TeamRole::Member);
    }

    /**
     * A transfer mid-build changes nobody's contract: the signer stays the
     * signer, and both students keep the contract, the workspace and their
     * team's URLs.
     */
    public function test_a_transfer_keeps_the_running_contract_working_for_both(): void
    {
        ['student' => $manager, 'agreement' => $agreement] = $this->collaboration();
        $team = $manager->currentTeam;
        $programmer = User::factory()->student()->approved()->create();
        $team->members()->attach($programmer, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::Programmer->value]);
        $programmer->switchTeam($team);

        $this->actingAs($manager)
            ->post(route('teams.manager.transfer', ['team' => $team->slug]), ['user_id' => $programmer->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($manager->id, $agreement->fresh()->student_id);

        foreach ([$manager->fresh(), $programmer->fresh()] as $student) {
            $this->assertSame($team->id, $student->current_team_id);

            $this->actingAs($student)
                ->get(route('dashboard', ['current_team' => $team->slug]))
                ->assertOk();

            $this->actingAs($student)
                ->get(route('agreements.show', ['current_team' => $team->slug, 'agreement' => $agreement]))
                ->assertOk();

            $this->actingAs($student)
                ->get(route('project-management', ['current_team' => $team->slug, 'agreement' => $agreement->id]))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('agreement.id', $agreement->id)->etc());
        }

        $this->assertTrue(Agreement::query()->find($agreement->id)->studentSide()->contains('id', $programmer->id));
    }

    /**
     * A student leading their own team, plus one member in the given role.
     *
     * @return array{0: User, 1: Team, 2: User}
     */
    private function teamWith(StudentTeamRole $role): array
    {
        $manager = User::factory()->student()->approved()->create();
        $team = $manager->currentTeam;
        $team->update(['is_personal' => false]);

        $member = User::factory()->student()->approved()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => $role->value]);
        $member->switchTeam($team);

        return [$manager->refresh(), $team->refresh(), $member->refresh()];
    }

    private function assertMembership(Team $team, User $user, ?StudentTeamRole $teamRole, TeamRole $role): void
    {
        $membership = $team->memberships()->where('user_id', $user->id)->sole();

        $this->assertSame($teamRole, $membership->team_role);
        $this->assertSame($role, $membership->role);
    }
}
