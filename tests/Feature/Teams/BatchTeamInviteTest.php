<?php

namespace Tests\Feature\Teams;

use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Enums\UserStatus;
use App\Models\Application;
use App\Models\Course;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Add Teammates on the Team tab (spec 2026-12-04).
 *
 * The team's one way to invite: Invite Member was merged into it. The Project
 * Manager invites up to three people at once — never past the team's open
 * seats — by "Username or Email" and an optional role; nobody types anybody's
 * name any more. Every row is validated before anything is written, with
 * errors on their own row. Each row becomes a team invitation: an existing
 * student gets it in their inbox and bell and accepts it as before; an address
 * nobody has registered is emailed a link to sign up with it. Nobody invited
 * this way is the Project Manager, and nobody joins until they accept.
 */
class BatchTeamInviteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_the_project_manager_invites_three_people_at_once_by_username_or_email(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $ana = User::factory()->student()->approved()->create(['name' => 'Ana Reyes', 'email' => 'ana.reyes@sti.edu.ph']);
        $ben = User::factory()->student()->approved()->create(['name' => 'Ben Cruz', 'email' => 'ben.cruz@sti.edu.ph']);

        $this->batch($manager, $team, [
            $this->row('ana reyes', StudentTeamRole::Programmer),
            $this->row('BEN.CRUZ@sti.edu.ph', StudentTeamRole::SystemAnalyst),
            $this->row('cara.lim@sti.edu.ph'),
        ])->assertSessionHasNoErrors()->assertRedirect(route('teams.edit', ['team' => $team->slug]));

        $expected = [
            'ana.reyes@sti.edu.ph' => StudentTeamRole::Programmer,
            'ben.cruz@sti.edu.ph' => StudentTeamRole::SystemAnalyst,
            'cara.lim@sti.edu.ph' => null,
        ];

        foreach ($expected as $email => $teamRole) {
            $invitation = TeamInvitation::query()->where('team_id', $team->id)->whereRaw('LOWER(email) = ?', [$email])->sole();

            $this->assertSame(TeamRole::Member, $invitation->role);
            $this->assertSame($teamRole, $invitation->team_role);
            $this->assertSame($manager->id, $invitation->invited_by);
            $this->assertTrue($invitation->isPending());
        }

        /* Existing students get it as themselves — inbox and bell. */
        Notification::assertSentTo($ana, TeamInvitationNotification::class, fn ($notification, array $channels) => $channels === ['mail', 'database']);
        Notification::assertSentTo($ben, TeamInvitationNotification::class);

        /* The unregistered address is emailed; no account is made for it. */
        Notification::assertSentOnDemand(
            TeamInvitationNotification::class,
            fn ($notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'cara.lim@sti.edu.ph',
        );
        $this->assertNull(User::query()->where('email', 'cara.lim@sti.edu.ph')->first());

        /* Nobody joins until they accept; the invitations hold the seats. */
        $this->assertSame(1, $team->members()->count());
        $this->assertSame(0, $team->fresh()->remainingSeats());
        $this->assertTrue($manager->is($team->fresh()->projectManager()));
    }

    public function test_an_invited_student_accepts_and_joins_with_the_promised_role(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $dee = User::factory()->student()->approved()->create(['email' => 'dee@sti.edu.ph']);
        $ownTeam = $dee->currentTeam;

        $this->batch($manager, $team, [$this->row('DEE@sti.edu.ph', StudentTeamRole::QualityAssuranceSpecialist)])
            ->assertSessionHasNoErrors();

        /* No second account: the invitation is the existing one's. */
        $this->assertSame(1, User::query()->where('email', 'dee@sti.edu.ph')->count());
        $this->assertFalse($dee->fresh()->belongsToTeam($team));

        $invitation = TeamInvitation::query()->where('team_id', $team->id)->sole();

        $this->actingAs($dee->fresh())
            ->post(route('invitations.accept', ['invitation' => $invitation->code]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertTrue($dee->fresh()->belongsToTeam($team));
        $this->assertSame($team->id, $dee->fresh()->current_team_id);
        $this->assertSame(StudentTeamRole::QualityAssuranceSpecialist, $team->memberships()->where('user_id', $dee->id)->sole()->team_role);
        /* Their solo team goes, as when accepting any team invitation. */
        $this->assertSoftDeleted($ownTeam);
    }

    public function test_a_picked_suggestion_invites_that_very_account(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        User::factory()->student()->approved()->create(['name' => 'Juan Santos']);
        $picked = User::factory()->student()->approved()->create(['name' => 'Juan Santos']);

        /* Two students share the name: typed alone it is ambiguous... */
        $this->batch($manager, $team, [$this->row('Juan Santos')])
            ->assertSessionHasErrors(['members.0.username_or_email' => 'More than one student goes by “Juan Santos”. Pick the right one from the suggestions, or enter their email.']);

        /* ...picked from the suggestions it is not. */
        $this->batch($manager, $team, [$this->row('Juan Santos', StudentTeamRole::Programmer, userId: $picked->id)])
            ->assertSessionHasNoErrors();

        $this->assertSame(mb_strtolower($picked->email), mb_strtolower(TeamInvitation::query()->where('team_id', $team->id)->sole()->email));
        Notification::assertSentTo($picked, TeamInvitationNotification::class);
    }

    public function test_a_username_is_the_account_name_or_the_school_email_before_the_at(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $juan = User::factory()->student()->approved()->create(['name' => 'Juan Dela Cruz', 'email' => 'jdelacruz@sti.edu.ph']);

        $this->batch($manager, $team, [$this->row('JDelaCruz')])->assertSessionHasNoErrors();
        $this->assertSame('jdelacruz@sti.edu.ph', TeamInvitation::query()->where('team_id', $team->id)->sole()->email);

        $this->batch($manager, $team, [$this->row('nobody.here')])
            ->assertSessionHasErrors(['members.0.username_or_email' => 'No student goes by “nobody.here”. Pick one from the suggestions, or enter their school email.']);

        Notification::assertSentTo($juan, TeamInvitationNotification::class);
    }

    public function test_the_form_no_longer_takes_names_and_needs_a_username_or_email(): void
    {
        [$manager, $team] = $this->managerAndTeam();

        $this->batch($manager, $team, [['first_name' => 'Ana', 'last_name' => 'Reyes', 'username_or_email' => '', 'role' => null]])
            ->assertSessionHasErrors(['members.0.username_or_email' => 'Enter their username or school email.'])
            ->assertSessionDoesntHaveErrors(['members.0.first_name', 'members.0.last_name']);

        $this->assertSame(0, TeamInvitation::query()->count());
    }

    public function test_suggestions_list_matching_students_without_their_email(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $course = Course::factory()->create(['abbreviation' => 'BSIT']);

        $ana = User::factory()->student()->approved()->create(['name' => 'Ana Reyes', 'email' => 'ana.reyes@sti.edu.ph']);
        StudentProfile::factory()->for($ana)->create(['course_id' => $course->id]);
        $byUsername = User::factory()->student()->approved()->create(['name' => 'Rhea Santos', 'email' => 'reyesrhea@sti.edu.ph']);

        $member = User::factory()->student()->approved()->create(['name' => 'Rey Member']);
        $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::Programmer->value]);
        $invited = User::factory()->student()->approved()->create(['name' => 'Reynaldo Invited']);
        $team->invitations()->create(['email' => $invited->email, 'role' => TeamRole::Member, 'invited_by' => $manager->id, 'expires_at' => now()->addDays(3)]);
        User::factory()->student()->create(['name' => 'Reyna Deactivated', 'status' => UserStatus::Deactivated]);
        User::factory()->client()->create(['name' => 'Reyes Hardware']);

        $response = $this->actingAs($manager)
            ->getJson(route('teams.members.suggestions', ['team' => $team->slug, 'query' => 'rey']))
            ->assertOk();

        $this->assertSame([$ana->id, $byUsername->id], array_column($response->json('students'), 'id'));
        $this->assertStringStartsWith('BSIT · ', (string) $response->json('students.0.detail'));
        $this->assertSame(['id', 'name', 'avatarUrl', 'detail'], array_keys($response->json('students.0')));
        $this->assertStringNotContainsString('@', $response->getContent());

        /* Nothing for a single character. */
        $this->actingAs($manager)
            ->getJson(route('teams.members.suggestions', ['team' => $team->slug, 'query' => 'r']))
            ->assertExactJson(['students' => []]);
    }

    public function test_more_rows_than_three_or_than_the_open_seats_are_refused(): void
    {
        [$manager, $team] = $this->managerAndTeam();

        $this->batch($manager, $team, [
            $this->row('a1@sti.edu.ph'),
            $this->row('b2@sti.edu.ph'),
            $this->row('c3@sti.edu.ph'),
            $this->row('d4@sti.edu.ph'),
        ])->assertSessionHasErrors('members');

        $team->members()->attach(User::factory()->student()->create(), ['role' => TeamRole::Member->value]);

        /* Two seats left now. */
        $this->batch($manager, $team, [
            $this->row('a1@sti.edu.ph'),
            $this->row('b2@sti.edu.ph'),
            $this->row('c3@sti.edu.ph'),
        ])->assertSessionHasErrors('members');

        $this->assertSame(0, TeamInvitation::query()->count());
    }

    /**
     * Each bad row is named, and one bad row writes nothing for the others.
     */
    public function test_every_row_is_validated_before_anything_is_written(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $manager->update(['email' => 'lead@sti.edu.ph']);
        User::factory()->client()->create(['email' => 'owner@shop.edu.ph']);
        User::factory()->student()->approved()->create(['name' => 'Twice Once', 'email' => 'twice@sti.edu.ph']);

        $this->batch($manager, $team, [
            $this->row('good.row@sti.edu.ph'),
            $this->row('not.school@gmail.com'),
            $this->row('not an email@'),
        ])->assertSessionHasErrors(['members.1.username_or_email', 'members.2.username_or_email'])
            ->assertSessionDoesntHaveErrors(['members.0.username_or_email']);

        /* The same student by name and by email is still the same student. */
        $this->batch($manager, $team, [
            $this->row('Twice Once'),
            $this->row('TWICE@sti.edu.ph'),
            $this->row('owner@shop.edu.ph'),
        ])->assertSessionHasErrors([
            'members.1.username_or_email' => 'This student is already in another row.',
            'members.2.username_or_email' => 'This address belongs to a client or administrator account, not a student.',
        ]);

        $this->batch($manager, $team, [$this->row('lead@sti.edu.ph')])
            ->assertSessionHasErrors('members.0.username_or_email');

        $this->assertSame(0, TeamInvitation::query()->count());
        $this->assertSame(1, $team->members()->count());
    }

    public function test_a_student_already_on_the_team_invited_or_tied_to_another_build_is_refused(): void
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
            $this->row('member@sti.edu.ph'),
            $this->row('busy@sti.edu.ph'),
        ])->assertSessionHasErrors(['members.0.username_or_email', 'members.1.username_or_email']);

        $this->batch($manager, $team, [$this->row('new.one@sti.edu.ph')])->assertSessionHasNoErrors();

        /* One invitation per address while it is waiting. */
        $this->batch($manager, $team, [$this->row('NEW.ONE@sti.edu.ph')])
            ->assertSessionHasErrors(['members.0.username_or_email' => 'An invitation has already been sent to this email address.']);

        $this->assertFalse($busy->fresh()->belongsToTeam($team));
        $this->assertSame(1, TeamInvitation::query()->count());
    }

    public function test_roles_are_free_distinct_and_never_project_manager(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $team->members()->attach(User::factory()->student()->create(), ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::SystemAnalyst->value]);

        $this->batch($manager, $team, [
            $this->row('a1@sti.edu.ph', StudentTeamRole::ProjectManager),
            $this->row('b2@sti.edu.ph', StudentTeamRole::SystemAnalyst),
        ])->assertSessionHasErrors(['members.0.role', 'members.1.role']);

        $this->batch($manager, $team, [
            $this->row('a1@sti.edu.ph', StudentTeamRole::Programmer),
            $this->row('b2@sti.edu.ph', StudentTeamRole::Programmer),
        ])->assertSessionHasErrors('members.1.role');

        $this->assertSame(0, TeamInvitation::query()->count());
    }

    public function test_only_the_project_manager_invites_or_sees_suggestions(): void
    {
        [, $team] = $this->managerAndTeam();
        $member = User::factory()->student()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::Programmer->value]);

        $this->batch($member, $team, [$this->row('ana.reyes@sti.edu.ph')])
            ->assertForbidden();

        $this->actingAs($member)
            ->getJson(route('teams.members.suggestions', ['team' => $team->slug, 'query' => 'ana']))
            ->assertForbidden();

        $this->assertSame(0, TeamInvitation::query()->count());
    }

    public function test_team_settings_offer_add_teammates_and_no_longer_invite_member(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/teams/edit.tsx'));
        $dialog = (string) file_get_contents(resource_path('js/components/teams/batch-invite-dialog.tsx'));

        $this->assertStringContainsString('data-test="batch-invite-button"', $page);
        $this->assertStringNotContainsString('invite-member-button', $page);
        $this->assertStringNotContainsString('InviteMemberModal', $page);
        $this->assertFileDoesNotExist(resource_path('js/components/invite-member-modal.tsx'));

        $this->assertStringContainsString('Username or Email', $dialog);
        $this->assertStringNotContainsString('first_name', $dialog);
        $this->assertStringNotContainsString('last_name', $dialog);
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
     * @param  list<array<string, mixed>>  $rows
     */
    private function batch(User $actor, Team $team, array $rows): TestResponse
    {
        return $this->actingAs($actor)->post(route('teams.members.batch', ['team' => $team->slug]), ['members' => $rows]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $usernameOrEmail, ?StudentTeamRole $role = null, ?int $userId = null): array
    {
        return ['username_or_email' => $usernameOrEmail, 'user_id' => $userId, 'role' => $role?->value];
    }
}
