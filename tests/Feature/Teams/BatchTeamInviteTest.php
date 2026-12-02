<?php

namespace Tests\Feature\Teams;

use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Project;
use App\Models\Skill;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\AddedToTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\Concerns\CompletesRegistration;
use Tests\TestCase;

/**
 * The Multi-Row Batch Team Invite on the Team tab.
 *
 * The Project Manager adds up to three teammates at once — never past the
 * team's open seats — by name and school email. Every row is validated
 * before anything is written, with errors on their own row. A school email
 * nobody has registered becomes a verified student account with no password,
 * seated on the team, who signs in with a school email code; a free existing
 * student is linked through the usual join instead of duplicated. Nobody
 * added this way is the Project Manager.
 */
class BatchTeamInviteTest extends TestCase
{
    use CompletesRegistration, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_the_project_manager_adds_three_new_teammates_at_once(): void
    {
        [$manager, $team] = $this->managerAndTeam();

        $this->batch($manager, $team, [
            $this->row('Ana', 'Reyes', 'Ana.Reyes@sti.edu.ph', StudentTeamRole::Programmer),
            $this->row('Ben', 'Cruz', 'ben.cruz@sti.edu.ph', StudentTeamRole::SystemAnalyst),
            $this->row('Cara', 'Lim', 'cara.lim@sti.edu.ph'),
        ])->assertSessionHasNoErrors()->assertRedirect(route('teams.edit', ['team' => $team->slug]));

        $expected = [
            'ana.reyes@sti.edu.ph' => StudentTeamRole::Programmer,
            'ben.cruz@sti.edu.ph' => StudentTeamRole::SystemAnalyst,
            'cara.lim@sti.edu.ph' => null,
        ];

        foreach ($expected as $email => $teamRole) {
            $student = User::query()->where('email', $email)->sole();

            $this->assertSame(UserRole::Student, $student->role);
            $this->assertSame(UserStatus::Approved, $student->status);
            $this->assertNotNull($student->email_verified_at);
            $this->assertNull($student->password);
            $this->assertSame($team->id, $student->current_team_id);

            $membership = $team->memberships()->where('user_id', $student->id)->sole();
            $this->assertSame(TeamRole::Member, $membership->role);
            $this->assertSame($teamRole, $membership->team_role);

            Notification::assertSentTo($student, AddedToTeam::class);
        }

        $this->assertSame('Ana Reyes', User::query()->where('email', 'ana.reyes@sti.edu.ph')->value('name'));
        $this->assertSame(Team::MAX_MEMBERS, $team->members()->count());
        $this->assertTrue($manager->is($team->fresh()->projectManager()));
    }

    /**
     * The new account signs in with "Log in with a school email code" and
     * lands inside the team: every {current_team} route opens for them.
     */
    public function test_a_new_teammate_signs_in_with_a_code_and_opens_the_team(): void
    {
        [$manager, $team] = $this->managerAndTeam();

        $this->batch($manager, $team, [$this->row('Ana', 'Reyes', 'ana.reyes@sti.edu.ph', StudentTeamRole::Programmer)])
            ->assertSessionHasNoErrors();

        $this->post(route('logout'));
        $this->assertGuest();

        $this->post(route('login.code'), ['email' => 'ana.reyes@sti.edu.ph'])->assertRedirect(route('login'));
        $this->post(route('login.code.verify'), ['code' => $this->lastCodeSentTo('ana.reyes@sti.edu.ph')])->assertRedirect();

        $student = User::query()->where('email', 'ana.reyes@sti.edu.ph')->sole();
        $this->assertAuthenticatedAs($student);

        /*
         * A new account fills in its Description and skills first (spec
         * 2026-12-03): until then the team is behind the profile.
         */
        $this->get(route('teams.edit', ['team' => $team->slug]))
            ->assertRedirect(route('student.profile.edit', ['current_team' => $team->slug]));

        $this->patch(route('student.profile.update', ['current_team' => $team->slug]), [
            'biography' => 'Programmer on the team, building the inventory module.',
            'skills' => [Skill::factory()->create(['name' => 'Laravel'])->name],
        ])->assertSessionHasNoErrors();

        $this->get(route('dashboard', ['current_team' => $team->slug]))->assertOk();
        $this->get(route('student.board.index', ['current_team' => $team->slug]))->assertOk();
        $this->get(route('project-management', ['current_team' => $team->slug]))->assertOk();
        $this->get(route('teams.edit', ['team' => $team->slug]))->assertOk();
    }

    public function test_a_free_existing_student_is_linked_rather_than_duplicated(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $existing = User::factory()->student()->approved()->create(['email' => 'dee@sti.edu.ph']);
        $ownTeam = $existing->currentTeam;

        $this->batch($manager, $team, [$this->row('Dee', 'Santos', 'DEE@sti.edu.ph', StudentTeamRole::QualityAssuranceSpecialist)])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, User::query()->where('email', 'dee@sti.edu.ph')->count());
        $this->assertTrue($existing->fresh()->belongsToTeam($team));
        $this->assertSame($team->id, $existing->fresh()->current_team_id);
        $this->assertSame(StudentTeamRole::QualityAssuranceSpecialist, $team->memberships()->where('user_id', $existing->id)->sole()->team_role);
        /* Their solo team goes, as when accepting any team invitation. */
        $this->assertSoftDeleted($ownTeam);
        Notification::assertSentTo($existing, AddedToTeam::class);
    }

    public function test_more_rows_than_three_or_than_the_open_seats_are_refused(): void
    {
        [$manager, $team] = $this->managerAndTeam();

        $this->batch($manager, $team, [
            $this->row('A', 'One', 'a1@sti.edu.ph'),
            $this->row('B', 'Two', 'b2@sti.edu.ph'),
            $this->row('C', 'Three', 'c3@sti.edu.ph'),
            $this->row('D', 'Four', 'd4@sti.edu.ph'),
        ])->assertSessionHasErrors('members');

        $team->members()->attach(User::factory()->student()->create(), ['role' => TeamRole::Member->value]);

        /* Two seats left now. */
        $this->batch($manager, $team, [
            $this->row('A', 'One', 'a1@sti.edu.ph'),
            $this->row('B', 'Two', 'b2@sti.edu.ph'),
            $this->row('C', 'Three', 'c3@sti.edu.ph'),
        ])->assertSessionHasErrors('members');

        $this->assertSame(0, User::query()->where('email', 'like', '%@sti.edu.ph')->count());
    }

    /**
     * Each bad row is named, and one bad row writes nothing for the others.
     */
    public function test_every_row_is_validated_before_anything_is_written(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $manager->update(['email' => 'lead@sti.edu.ph']);
        User::factory()->client()->create(['email' => 'owner@shop.edu.ph']);

        $this->batch($manager, $team, [
            $this->row('Good', 'Row', 'good.row@sti.edu.ph'),
            $this->row('', 'Nameless', 'nameless@sti.edu.ph'),
            $this->row('Not', 'School', 'not.school@gmail.com'),
        ])->assertSessionHasErrors(['members.1.first_name', 'members.2.email'])
            ->assertSessionDoesntHaveErrors(['members.0.email', 'members.0.first_name']);

        $this->batch($manager, $team, [
            $this->row('Twice', 'Once', 'twice@sti.edu.ph'),
            $this->row('Twice', 'Again', 'TWICE@sti.edu.ph'),
            $this->row('A', 'Client', 'owner@shop.edu.ph'),
        ])->assertSessionHasErrors(['members.1.email', 'members.2.email']);

        $this->batch($manager, $team, [$this->row('My', 'Self', 'lead@sti.edu.ph')])
            ->assertSessionHasErrors('members.0.email');

        $this->assertNull(User::query()->where('email', 'good.row@sti.edu.ph')->first());
        $this->assertNull(User::query()->where('email', 'twice@sti.edu.ph')->first());
        $this->assertSame(1, $team->members()->count());
    }

    public function test_a_student_already_on_the_team_or_tied_to_another_build_is_refused(): void
    {
        [$manager, $team] = $this->managerAndTeam();

        $member = User::factory()->student()->create(['email' => 'member@sti.edu.ph']);
        $team->members()->attach($member, ['role' => TeamRole::Member->value]);

        $busy = User::factory()->student()->approved()->create(['email' => 'busy@sti.edu.ph']);
        Application::factory()->create([
            'project_id' => Project::factory()->create(['status' => ProjectStatus::InProgress])->id,
            'user_id' => $busy->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        $this->batch($manager, $team, [
            $this->row('Mem', 'Ber', 'member@sti.edu.ph'),
            $this->row('Bu', 'Sy', 'busy@sti.edu.ph'),
        ])->assertSessionHasErrors(['members.0.email', 'members.1.email']);

        $this->assertFalse($busy->fresh()->belongsToTeam($team));
    }

    public function test_roles_are_free_distinct_and_never_project_manager(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $team->members()->attach(User::factory()->student()->create(), ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::SystemAnalyst->value]);

        $this->batch($manager, $team, [
            $this->row('A', 'One', 'a1@sti.edu.ph', StudentTeamRole::ProjectManager),
            $this->row('B', 'Two', 'b2@sti.edu.ph', StudentTeamRole::SystemAnalyst),
        ])->assertSessionHasErrors(['members.0.role', 'members.1.role']);

        $this->batch($manager, $team, [
            $this->row('A', 'One', 'a1@sti.edu.ph', StudentTeamRole::Programmer),
            $this->row('B', 'Two', 'b2@sti.edu.ph', StudentTeamRole::Programmer),
        ])->assertSessionHasErrors('members.1.role');

        $this->assertSame(0, User::query()->where('email', 'like', '%@sti.edu.ph')->count());
    }

    public function test_only_the_project_manager_batch_adds(): void
    {
        [, $team] = $this->managerAndTeam();
        $member = User::factory()->student()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::Programmer->value]);

        $this->batch($member, $team, [$this->row('Ana', 'Reyes', 'ana.reyes@sti.edu.ph')])
            ->assertForbidden();

        $this->assertNull(User::query()->where('email', 'ana.reyes@sti.edu.ph')->first());
    }

    /**
     * A student leading their own team of one.
     *
     * @return array{0: User, 1: Team}
     */
    private function managerAndTeam(): array
    {
        $manager = User::factory()->student()->approved()->create();

        return [$manager, $manager->currentTeam];
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     */
    private function batch(User $actor, Team $team, array $rows): TestResponse
    {
        return $this->actingAs($actor)->post(route('teams.members.batch', ['team' => $team->slug]), ['members' => $rows]);
    }

    /**
     * @return array<string, string|null>
     */
    private function row(string $firstName, string $lastName, string $email, ?StudentTeamRole $role = null): array
    {
        return ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'role' => $role?->value];
    }
}
