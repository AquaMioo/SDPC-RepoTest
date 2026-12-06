<?php

namespace Tests\Feature\Client;

use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A posting holds one pending invitation at a time (spec 2026-12-06).
 *
 * While a client's invitation to one student waits for an answer, nobody else
 * can be invited to that posting. It opens again when the student declines,
 * the client cancels it, or it expires 72 hours after it was sent. Every
 * posting keeps its own restriction.
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class OnePendingInvitationPerProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_second_student_cannot_be_invited_while_the_first_invitation_is_pending(): void
    {
        $client = $this->client();
        $project = $this->posting($client, 'Clinic Records System');
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();

        $this->invite($client, $project, $nigen)->assertSessionHasErrors([
            'user_id' => 'Your invitation to Margarete Santos for “Clinic Records System” is still pending. You can invite another student once they decline it or it expires.',
        ]);

        $this->assertSame(1, $project->applications()->count());
        $this->assertFalse($project->applications()->where('user_id', $nigen->id)->exists());
    }

    public function test_once_the_student_declines_another_student_can_be_invited(): void
    {
        $client = $this->client();
        $project = $this->posting($client);
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();
        $invitation = $project->applications()->where('user_id', $margarete->id)->sole();

        $this->actingAs($margarete)
            ->post(route('student.applications.decline', [
                'current_team' => $margarete->currentTeam,
                'application' => $invitation,
            ]))
            ->assertSessionHasNoErrors();

        $this->invite($client, $project, $nigen)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('applications', [
            'project_id' => $project->id,
            'user_id' => $nigen->id,
            'source' => ApplicationSource::Invited->value,
            'status' => ApplicationStatus::Pending->value,
        ]);

        /* The declined invitation stays as history. */
        $this->assertSame(ApplicationStatus::Withdrawn, $invitation->fresh()->status);
    }

    public function test_once_the_client_cancels_the_invitation_another_student_can_be_invited(): void
    {
        $client = $this->client();
        $project = $this->posting($client);
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();
        $invitation = $project->applications()->where('user_id', $margarete->id)->sole();

        $this->actingAs($client)
            ->patch(route('applications.update', [
                'current_team' => $client->currentTeam,
                'application' => $invitation,
            ]), ['status' => ApplicationStatus::Rejected->value])
            ->assertSessionHasNoErrors();

        $this->invite($client, $project, $nigen)->assertSessionHasNoErrors();

        $this->assertSame(2, $project->applications()->count());
    }

    public function test_a_pending_invitation_on_one_posting_does_not_block_another_posting(): void
    {
        $client = $this->client();
        $medical = $this->posting($client, 'Clinic Records System');
        $inventory = $this->posting($client, 'Inventory System');
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $medical, $margarete)->assertSessionHasNoErrors();
        $this->invite($client, $inventory, $nigen)->assertSessionHasNoErrors();

        $this->assertSame(1, $medical->applications()->count());
        $this->assertSame(1, $inventory->applications()->count());
    }

    public function test_the_students_own_application_does_not_count_as_a_pending_invitation(): void
    {
        $client = $this->client();
        $project = $this->posting($client);
        $applicant = $this->student('Applicant Student');
        $nigen = $this->student('Nigen Reyes');

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $applicant->id,
            'status' => ApplicationStatus::Pending,
            'source' => ApplicationSource::Applied,
        ]);

        $this->invite($client, $project, $nigen)->assertSessionHasNoErrors();
    }

    public function test_the_scheduler_expires_an_invitation_left_unanswered_for_72_hours(): void
    {
        $this->travelTo(now()->setTime(9, 0));

        $client = $this->client();
        $project = $this->posting($client);
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();
        $invitation = $project->applications()->where('user_id', $margarete->id)->sole();

        /* One minute short of 72 hours: still pending, still blocking. */
        $this->travel(72 * 60 - 1)->minutes();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(ApplicationStatus::Pending, $invitation->fresh()->status);
        $this->invite($client, $project, $nigen)->assertSessionHasErrors('user_id');

        $this->travel(1)->minutes();
        $this->artisan('schedule:run')->assertSuccessful();

        $invitation->refresh();
        $this->assertSame(ApplicationStatus::Expired, $invitation->status);
        $this->assertSame('Expired', $invitation->status->label());
        /* Nobody answered it. */
        $this->assertNull($invitation->responded_by);
        $this->assertNull($invitation->responded_at);

        $this->invite($client, $project, $nigen)->assertSessionHasNoErrors();
        $this->assertSame(2, $project->applications()->count());
    }

    public function test_the_scheduler_leaves_answered_invitations_and_applications_alone(): void
    {
        $project = $this->posting($this->client());

        $declined = $this->application($project, ApplicationStatus::Withdrawn, ApplicationSource::Invited);
        $accepted = $this->application($project, ApplicationStatus::Accepted, ApplicationSource::Invited);
        $applied = $this->application($project, ApplicationStatus::Pending, ApplicationSource::Applied);

        $this->travel(4)->days();
        $this->artisan('schedule:run')->assertSuccessful();

        $this->assertSame(ApplicationStatus::Withdrawn, $declined->fresh()->status);
        $this->assertSame(ApplicationStatus::Accepted, $accepted->fresh()->status);
        $this->assertSame(ApplicationStatus::Pending, $applied->fresh()->status);
    }

    public function test_an_expired_invitation_can_no_longer_be_accepted(): void
    {
        $client = $this->client();
        $project = $this->posting($client);
        $margarete = $this->student('Margarete Santos');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();
        $invitation = $project->applications()->where('user_id', $margarete->id)->sole();

        $this->travel(72)->hours();
        $this->artisan('schedule:run')->assertSuccessful();

        /* Refused in words, not with a bare 403 (spec 2026-12-06). */
        $this->accept($margarete, $invitation)->assertSessionHasErrors([
            'application' => 'This invitation expired 72 hours after it was sent, so it can no longer be accepted.',
        ]);

        $this->assertSame(ApplicationStatus::Expired, $invitation->fresh()->status);
        $this->assertNull($invitation->fresh()->agreement);
    }

    public function test_an_invitation_past_72_hours_is_refused_even_before_the_scheduler_marks_it(): void
    {
        $client = $this->client();
        $project = $this->posting($client);
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();
        $invitation = $project->applications()->where('user_id', $margarete->id)->sole();

        $this->travel(72)->hours();

        /* It no longer holds the posting... */
        $this->invite($client, $project, $nigen)->assertSessionHasNoErrors();

        /* ...and the student cannot take it up. */
        $this->accept($margarete, $invitation)->assertSessionHasErrors([
            'application' => 'This invitation expired 72 hours after it was sent, so it can no longer be accepted.',
        ]);

        $this->assertSame(ApplicationStatus::Expired, $invitation->fresh()->status);
        $this->assertNull($invitation->fresh()->agreement);
    }

    public function test_an_invitation_still_inside_its_72_hours_can_be_accepted(): void
    {
        $client = $this->client();
        $project = $this->posting($client);
        $margarete = $this->student('Margarete Santos');

        $this->invite($client, $project, $margarete)->assertSessionHasNoErrors();
        $invitation = $project->applications()->where('user_id', $margarete->id)->sole();

        $this->travel(71)->hours();

        $this->accept($margarete, $invitation)->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Accepted, $invitation->fresh()->status);
    }

    public function test_the_profile_marks_a_posting_with_a_pending_invitation_as_unavailable(): void
    {
        $client = $this->client();
        $medical = $this->posting($client, 'Clinic Records System');
        $this->posting($client, 'Inventory System');
        $margarete = $this->student('Margarete Santos');
        $nigen = $this->student('Nigen Reyes');

        $this->invite($client, $medical, $margarete)->assertSessionHasNoErrors();

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $nigen]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('invitableProjects', 2)
                ->where('invitableProjects.0.title', 'Clinic Records System')
                ->where('invitableProjects.0.pendingInvitee', 'Margarete Santos')
                ->where('invitableProjects.1.title', 'Inventory System')
                ->where('invitableProjects.1.pendingInvitee', null));

        /* Once it expires the posting can be picked again. */
        $this->travel(72)->hours();

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $nigen]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invitableProjects.0.pendingInvitee', null));
    }

    public function test_the_profile_screen_disables_postings_with_a_pending_invitation(): void
    {
        $page = file_get_contents(resource_path('js/pages/client/students/show.tsx'));

        $this->assertStringContainsString('project.pendingInvitee !==', $page);
        $this->assertStringContainsString('invitation pending: ${project.pendingInvitee}', $page);
        $this->assertStringContainsString('selectedProject === undefined', $page);
    }

    /**
     * A verified business able to invite.
     */
    private function client(): User
    {
        return User::factory()->client()->approved()->verifiedBusiness()->create()->fresh();
    }

    /**
     * A student with a profile, as the invitation screens expect.
     */
    private function student(string $name): User
    {
        $student = User::factory()->student()->approved()->create(['name' => $name]);
        StudentProfile::factory()->for($student)->create();

        return $student->fresh();
    }

    private function posting(User $client, string $title = 'Clinic Records System'): Project
    {
        return Project::factory()->create([
            'team_id' => $client->current_team_id,
            'title' => $title,
            'status' => ProjectStatus::Open,
        ]);
    }

    private function application(Project $project, ApplicationStatus $status, ApplicationSource $source): Application
    {
        return Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $this->student(fake()->name())->id,
            'status' => $status,
            'source' => $source,
        ]);
    }

    private function invite(User $client, Project $project, User $student): TestResponse
    {
        return $this->actingAs($client)
            ->from(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->post(route('projects.invitations.store', [
                'current_team' => $client->currentTeam,
                'project' => $project,
            ]), ['user_id' => $student->id]);
    }

    private function accept(User $student, Application $invitation): TestResponse
    {
        return $this->actingAs($student)
            ->from(route('project-management', ['current_team' => $student->currentTeam]))
            ->post(route('student.applications.accept', [
                'current_team' => $student->currentTeam,
                'application' => $invitation,
            ]));
    }
}
