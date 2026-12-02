<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A student team hands each of its four roles out once.
 *
 * Project Manager, Programmer, System Analyst and Quality Assurance
 * Specialist (StudentTeamRole), in team_members.team_role, and a team of at
 * most four. The student who registers is the Project Manager; only they
 * assign the other three, and the Project Manager role itself moves only by
 * transfer. The rule holds in validation (UnclaimedTeamRole, which counts
 * pending invitations) and in the database (unique team_id + team_role).
 * Testers first asked for one holder per role on 2026-09-23.
 */
class OneHolderPerRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_student_who_leads_the_team_is_its_project_manager(): void
    {
        [$leader, $team] = $this->teamLedBy();

        $membership = $team->memberships()->where('user_id', $leader->id)->sole();

        $this->assertSame(StudentTeamRole::ProjectManager, $membership->team_role);
        $this->assertSame(TeamRole::Owner, $membership->role);
        $this->assertTrue($leader->is($team->projectManager()));
    }

    public function test_a_role_somebody_already_holds_cannot_be_invited_again(): void
    {
        Notification::fake();

        [$leader, $team] = $this->teamLedBy();
        $this->seat($team, StudentTeamRole::QualityAssuranceSpecialist);

        $invitee = User::factory()->student()->create();

        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $team), [
                'email' => $invitee->email,
                'role' => StudentTeamRole::QualityAssuranceSpecialist->value,
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('team_invitations', ['email' => $invitee->email]);
    }

    public function test_an_invitation_still_waiting_holds_its_role(): void
    {
        Notification::fake();

        [$leader, $team] = $this->teamLedBy();

        $first = User::factory()->student()->create();
        $second = User::factory()->student()->create();

        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $team), [
                'email' => $first->email,
                'role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertSessionHasNoErrors();

        /* The seat is promised and the role goes with it. */
        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $team), [
                'email' => $second->email,
                'role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertSessionHasErrors('role');
    }

    public function test_an_expired_invitation_releases_its_role(): void
    {
        Notification::fake();

        [$leader, $team] = $this->teamLedBy();

        TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => 'lapsed@example.com',
            'role' => TeamRole::Member,
            'team_role' => StudentTeamRole::Programmer,
            'invited_by' => $leader->id,
            'expires_at' => now()->subDay(),
        ]);

        $invitee = User::factory()->student()->create();

        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $team), [
                'email' => $invitee->email,
                'role' => StudentTeamRole::Programmer->value,
            ])
            ->assertSessionHasNoErrors();
    }

    /**
     * Joining seats the student in the role their invitation promised.
     */
    public function test_accepting_an_invitation_takes_up_its_role(): void
    {
        [$leader, $team] = $this->teamLedBy();
        $invitee = User::factory()->student()->create();

        $invitation = TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => $invitee->email,
            'role' => TeamRole::Member,
            'team_role' => StudentTeamRole::SystemAnalyst,
            'invited_by' => $leader->id,
        ]);

        $this->actingAs($invitee)
            ->post(route('invitations.accept', $invitation))
            ->assertSessionHasNoErrors();

        $membership = $team->memberships()->where('user_id', $invitee->id)->sole();
        $this->assertSame(StudentTeamRole::SystemAnalyst, $membership->team_role);
        $this->assertSame(TeamRole::Member, $membership->role);
    }

    public function test_the_project_manager_assigns_and_clears_a_role(): void
    {
        [$leader, $team] = $this->teamLedBy();
        $member = $this->seat($team, null);

        $this->actingAs($leader)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $member->id]), [
                'role' => StudentTeamRole::Programmer->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(StudentTeamRole::Programmer, $this->roleOf($team, $member));

        /* A blank role leaves them unassigned. */
        $this->actingAs($leader)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $member->id]), [
                'role' => null,
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->roleOf($team, $member));
    }

    public function test_a_member_cannot_be_moved_onto_a_role_somebody_else_holds(): void
    {
        [$leader, $team] = $this->teamLedBy();

        $this->seat($team, StudentTeamRole::SystemAnalyst);
        $programmer = $this->seat($team, StudentTeamRole::Programmer);

        $this->actingAs($leader)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $programmer->id]), [
                'role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertSessionHasErrors('role');

        $this->assertSame(StudentTeamRole::Programmer, $this->roleOf($team, $programmer));
    }

    public function test_a_member_may_be_left_on_the_role_they_already_hold(): void
    {
        [$leader, $team] = $this->teamLedBy();
        $analyst = $this->seat($team, StudentTeamRole::SystemAnalyst);

        /* Their own role is not a clash with themselves. */
        $this->actingAs($leader)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $analyst->id]), [
                'role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertSessionHasNoErrors();
    }

    /**
     * Project Manager is never handed out by assignment, and the Project
     * Manager's own role is not changed that way either: both go through
     * the transfer.
     */
    public function test_the_project_manager_role_moves_only_by_transfer(): void
    {
        [$leader, $team] = $this->teamLedBy();
        $member = $this->seat($team, StudentTeamRole::Programmer);

        $this->actingAs($leader)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $member->id]), [
                'role' => StudentTeamRole::ProjectManager->value,
            ])
            ->assertSessionHasErrors('role');

        $this->actingAs($leader)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $leader->id]), [
                'role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertForbidden();

        $this->assertSame(StudentTeamRole::ProjectManager, $this->roleOf($team, $leader));
        $this->assertSame(StudentTeamRole::Programmer, $this->roleOf($team, $member));
    }

    public function test_only_the_project_manager_assigns_roles(): void
    {
        [, $team] = $this->teamLedBy();
        $programmer = $this->seat($team, StudentTeamRole::Programmer);
        $member = $this->seat($team, null);

        $this->actingAs($programmer)
            ->patch(route('teams.members.update', ['team' => $team->slug, 'user' => $member->id]), [
                'role' => StudentTeamRole::SystemAnalyst->value,
            ])
            ->assertForbidden();

        $this->assertNull($this->roleOf($team, $member));
    }

    /**
     * The unique index stops a second holder even if validation is skipped;
     * any number of members may be unassigned.
     */
    public function test_the_database_refuses_a_second_holder_of_a_role(): void
    {
        [, $team] = $this->teamLedBy();
        $this->seat($team, null);
        $this->seat($team, null);

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('team_members')->insert([
            'team_id' => $team->id,
            'user_id' => User::factory()->student()->create()->id,
            'role' => TeamRole::Member->value,
            'team_role' => StudentTeamRole::ProjectManager->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_team_screen_says_which_roles_are_gone(): void
    {
        Notification::fake();

        [$leader, $team] = $this->teamLedBy();
        $this->seat($team, StudentTeamRole::QualityAssuranceSpecialist);

        TeamInvitation::factory()->create([
            'team_id' => $team->id,
            'email' => 'waiting@example.com',
            'role' => TeamRole::Member,
            'team_role' => StudentTeamRole::Programmer,
            'invited_by' => $leader->id,
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($leader)
            ->get(route('teams.edit', $team))
            ->assertInertia(fn (Assert $page) => $page
                ->component('teams/edit')
                ->where('takenRoles', function ($taken): bool {
                    $this->assertEqualsCanonicalizing([
                        StudentTeamRole::ProjectManager->value,
                        StudentTeamRole::QualityAssuranceSpecialist->value,
                        StudentTeamRole::Programmer->value,
                    ], collect($taken)->all());

                    return true;
                })
                ->where('availableRoles', [
                    ['value' => 'programmer', 'label' => 'Programmer Specialist'],
                    ['value' => 'system_analyst', 'label' => 'System Analyst'],
                    ['value' => 'quality_assurance_specialist', 'label' => 'Quality Assurance'],
                ])
                ->where('isProjectManager', true)
                ->etc());
    }

    /**
     * Existing teams: every student team's owner becomes its Project Manager,
     * old job titles move across once each, and the rest wait unassigned.
     * Rolling back and running it again lands in the same place.
     */
    public function test_the_migration_backfills_existing_teams(): void
    {
        [$leader, $team] = $this->teamLedBy();
        $programmer = User::factory()->student()->create();
        $tester = User::factory()->student()->create();
        $secondProgrammer = User::factory()->student()->create();
        $titledManager = User::factory()->student()->create();
        $client = User::factory()->client()->create();

        $migration = require database_path('migrations/2026_11_28_005709_add_team_role_to_team_members_and_team_invitations.php');
        $migration->down();

        foreach ([
            [$programmer, 'lead_programmer'],
            [$tester, 'quality_assurance'],
            [$secondProgrammer, 'lead_programmer'],
            [$titledManager, 'project_manager'],
        ] as [$member, $title]) {
            DB::table('team_members')->insert(['team_id' => $team->id, 'user_id' => $member->id, 'role' => $title, 'created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('team_invitations')->insert([
            'team_id' => $team->id,
            'code' => 'legacy-invite',
            'email' => 'waiting@example.com',
            'role' => 'system_analyst',
            'invited_by' => $leader->id,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([1, 2] as $run) {
            $migration->up();

            $this->assertSame(StudentTeamRole::ProjectManager, $this->roleOf($team, $leader), "run {$run}");
            $this->assertSame(TeamRole::Owner, $team->memberships()->where('user_id', $leader->id)->sole()->role);
            $this->assertSame(StudentTeamRole::Programmer, $this->roleOf($team, $programmer));
            $this->assertSame(StudentTeamRole::QualityAssuranceSpecialist, $this->roleOf($team, $tester));
            /* A second holder of a title, and a member titled Project Manager, wait unassigned. */
            $this->assertNull($this->roleOf($team, $secondProgrammer));
            $this->assertNull($this->roleOf($team, $titledManager));
            $this->assertSame(0, $team->memberships()->where('user_id', '!=', $leader->id)->where('role', '!=', TeamRole::Member->value)->count());

            $invitation = TeamInvitation::query()->where('code', 'legacy-invite')->sole();
            $this->assertSame(StudentTeamRole::SystemAnalyst, $invitation->team_role);
            $this->assertSame(TeamRole::Member, $invitation->role);

            /* A business's owner is no Project Manager. */
            $this->assertNull($client->currentTeam->memberships()->where('user_id', $client->id)->sole()->team_role);

            if ($run === 1) {
                $migration->down();
            }
        }
    }

    /**
     * A student leading a team of their own.
     *
     * @return array{0: User, 1: Team}
     */
    private function teamLedBy(): array
    {
        $leader = User::factory()->student()->create();

        return [$leader, $leader->currentTeam];
    }

    /**
     * Seat a new student on the team as a Member holding the given role.
     */
    private function seat(Team $team, ?StudentTeamRole $role): User
    {
        $member = User::factory()->student()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => $role?->value]);

        return $member;
    }

    private function roleOf(Team $team, User $member): ?StudentTeamRole
    {
        return $team->memberships()->where('user_id', $member->id)->sole()->team_role;
    }
}
