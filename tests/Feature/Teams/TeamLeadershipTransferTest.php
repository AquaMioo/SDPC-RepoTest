<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * The team passes on by the representative hierarchy when its leader goes.
 *
 * Leaving, being voted out or deleting the account all hand the team to the
 * remaining member with the highest role — Project Manager, Programmer,
 * Quality Assurance Specialist, System Analyst — or, when nobody left has a
 * role, the first one invited (spec 2026-12-02). Always the same team, never
 * a new one (App\Actions\Teams\PassTeamLeadership).
 */
class TeamLeadershipTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_leader_who_leaves_hands_the_team_to_the_first_member_who_joined(): void
    {
        [$team, $one, $two, $three] = $this->teamOfFour();
        $name = $team->name;
        $slug = $team->slug;

        $this->actingAs($one)
            ->delete(route('teams.leave', $team))
            ->assertRedirect(route('teams.index'));

        $team->refresh();

        $this->assertTrue($two->fresh()->ownsTeam($team));
        $this->assertSame(StudentTeamRole::ProjectManager, $this->membership($team, $two)->team_role);
        $this->assertFalse($three->fresh()->ownsTeam($team));

        /* The same team: name and identity intact, nothing new created. */
        $this->assertSame($name, $team->name);
        $this->assertSame($slug, $team->slug);
        $this->assertSame(3, $team->members()->count());

        /* The leaver is off it and back on a team of their own. */
        $one = $one->fresh();
        $this->assertFalse($one->belongsToTeam($team));
        $this->assertNotNull($one->currentTeam);
        $this->assertNotSame($team->id, $one->current_team_id);
        $this->assertTrue($one->ownsTeam($one->currentTeam));
        $this->assertSame(1, $one->currentTeam->members()->count());
    }

    public function test_leadership_follows_the_role_hierarchy_one_member_at_a_time(): void
    {
        /* two: Programmer, three: System Analyst, four: Quality Assurance Specialist. */
        [$team, $one, $two, $three, $four] = $this->teamOfFour();

        $this->actingAs($one)->delete(route('teams.leave', $team));
        $this->assertTrue($two->fresh()->ownsTeam($team->fresh()), 'The Programmer comes first.');

        /* The Quality Assurance Specialist outranks the System Analyst, who joined before them. */
        $this->actingAs($two->fresh())->delete(route('teams.leave', $team));
        $this->assertTrue($four->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(StudentTeamRole::ProjectManager, $this->membership($team, $four)->team_role);

        $this->actingAs($four->fresh())->delete(route('teams.leave', $team));
        $this->assertTrue($three->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(1, $team->fresh()->members()->count());

        /* The last one left leads a team of one, and has nobody to pass it to. */
        $this->actingAs($three->fresh())
            ->delete(route('teams.leave', $team))
            ->assertForbidden();
    }

    public function test_a_member_who_has_already_left_is_skipped(): void
    {
        [$team, $one, $two, $three, $four] = $this->teamOfFour();

        /* The Programmer leaves first, so the Quality Assurance Specialist is next in line. */
        $this->actingAs($two)->delete(route('teams.leave', $team));
        $this->actingAs($one)->delete(route('teams.leave', $team));

        $this->assertFalse($two->fresh()->belongsToTeam($team->fresh()));
        $this->assertTrue($four->fresh()->ownsTeam($team->fresh()));
        $this->assertFalse($three->fresh()->ownsTeam($team->fresh()));
    }

    public function test_a_leader_voted_out_hands_the_team_on_too(): void
    {
        [$team, $one, $two, $three, $four] = $this->teamOfFour();

        foreach ([$two, $three, $four] as $voter) {
            $this->actingAs($voter)->delete(route('teams.members.destroy', [$team, $one]));
        }

        $team->refresh();

        $this->assertFalse($one->fresh()->belongsToTeam($team));
        $this->assertTrue($two->fresh()->ownsTeam($team));
        $this->assertSame(StudentTeamRole::ProjectManager, $this->membership($team, $two)->team_role);
        $this->assertTrue($one->fresh()->ownsTeam($one->fresh()->currentTeam), 'Removed, they are back on a team of their own.');
    }

    public function test_the_new_leader_has_the_leaders_permissions(): void
    {
        [$team, $one, $two] = $this->teamOfFour();

        $this->actingAs($one)->delete(route('teams.leave', $team));

        $two = $two->fresh();
        $team = $team->fresh();

        $this->assertTrue(Gate::forUser($two)->allows('update', $team));
        $this->assertTrue(Gate::forUser($two)->allows('inviteMember', $team));
        $this->assertFalse(Gate::forUser($one->fresh())->allows('update', $team));

        $this->actingAs($two)
            ->patch(route('teams.update', $team), ['name' => 'Renamed by the new lead'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed by the new lead', $team->fresh()->name);
    }

    public function test_a_lone_leader_still_cannot_leave(): void
    {
        $leader = User::factory()->student()->create();

        $this->actingAs($leader)
            ->delete(route('teams.leave', $leader->currentTeam))
            ->assertForbidden();
    }

    public function test_deleting_the_leaders_account_hands_the_team_on(): void
    {
        [$team, $one, $two] = $this->teamOfFour();

        $this->actingAs($one)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertNull($one->fresh());
        $this->assertNotNull($team->fresh());
        $this->assertTrue($two->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(3, $team->fresh()->members()->count());
    }

    /**
     * A student's team with three others who joined it, in order.
     *
     * Each joiner is set up the way JoinTeam leaves them: on this team only,
     * their own solo team dissolved.
     *
     * @return array{0: Team, 1: User, 2: User, 3: User, 4: User}
     */
    private function teamOfFour(): array
    {
        $leader = User::factory()->student()->create();
        $team = $leader->currentTeam;
        $roles = [StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst, StudentTeamRole::QualityAssuranceSpecialist];
        $members = [];

        foreach ($roles as $role) {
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

    private function membership(Team $team, User $user): Membership
    {
        return Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->firstOrFail();
    }
}
