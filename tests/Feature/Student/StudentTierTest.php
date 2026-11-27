<?php

namespace Tests\Feature\Student;

use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\ContractRequest;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\StudentTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Agreements\Concerns\StartsCollaboration;
use Tests\TestCase;

/**
 * Student tiers (App\Support\StudentTier).
 *
 * Tier I, the default, runs one active project at a time; the first project
 * genuinely completed through Complete project unlocks Tier II, which runs up
 * to three. A termination never unlocks it. The cap holds at every door into
 * work: the student applying, the client accepting, and the student
 * accepting a client's invitation.
 */
class StudentTierTest extends TestCase
{
    use RefreshDatabase, StartsCollaboration;

    public function test_a_new_student_is_tier_one_with_one_slot(): void
    {
        $student = $this->student();

        $this->assertSame(StudentTier::TIER_ONE, StudentTier::tier($student));
        $this->assertSame(
            ['tier' => 1, 'label' => 'Tier I', 'active' => 0, 'max' => 1, 'atCapacity' => false],
            StudentTier::summary($student),
        );

        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tier.label', 'Tier I')
                ->where('tier.max', 1)
                ->where('holdsProjectInHand', false)
                ->etc());
    }

    public function test_a_tier_one_student_with_a_project_cannot_apply_for_another(): void
    {
        ['student' => $student] = $this->collaboration();

        $this->actingAs($student)
            ->post($this->applyUrl($student, $this->openPosting()), ['cover_letter' => 'I would like to help with this build.'])
            ->assertSessionHasErrors(['application' => StudentTier::refusal($student)]);

        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tier.active', 1)
                ->where('tier.atCapacity', true)
                ->where('holdsProjectInHand', true)
                ->etc());
    }

    public function test_a_client_cannot_accept_a_tier_one_student_who_has_a_project(): void
    {
        ['student' => $student] = $this->collaboration();
        [$client, $application] = $this->applicationFrom($student);

        $this->actingAs($client)
            ->patch(route('applications.update', ['current_team' => $client->currentTeam, 'application' => $application]), [
                'status' => ApplicationStatus::Accepted->value,
            ])
            ->assertSessionHasErrors('status');

        $this->assertNotSame(ApplicationStatus::Accepted, $application->fresh()->status);
    }

    public function test_a_tier_one_student_with_a_project_cannot_accept_an_invitation(): void
    {
        ['student' => $student] = $this->collaboration();
        $invitation = Application::factory()->invited()->create(['user_id' => $student->id]);

        $this->actingAs($student)
            ->post(route('student.applications.accept', ['current_team' => $student->currentTeam, 'application' => $invitation]))
            ->assertSessionHasErrors('application');

        $this->assertNotSame(ApplicationStatus::Accepted, $invitation->fresh()->status);
    }

    public function test_completing_a_project_unlocks_tier_two(): void
    {
        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();

        $this->actingAs($client)
            ->post(route('agreements.completion.store', $this->asParty($client, $agreement)), ['rating' => 5])
            ->assertSessionHasNoErrors();

        $student->refresh();

        $this->assertSame(StudentTier::TIER_TWO, StudentTier::tier($student));
        $this->assertSame(['tier' => 2, 'label' => 'Tier II', 'active' => 0, 'max' => 3, 'atCapacity' => false], StudentTier::summary($student));
    }

    /**
     * A build ended by an accepted termination is closed through the same
     * completion, rating and all, but it is not a finished project.
     */
    public function test_a_terminated_project_does_not_unlock_tier_two(): void
    {
        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();

        $this->actingAs($student)
            ->post(route('agreements.terminations.store', $this->asParty($student, $agreement)), ['reason' => 'I am transferring schools.'])
            ->assertSessionHasNoErrors();

        $this->actingAs($client)
            ->post(route('agreements.requests.accept', $this->asParty($client, $agreement, ['contractRequest' => ContractRequest::query()->sole()])), ['rating' => 3])
            ->assertSessionHasNoErrors();

        $student->refresh();

        $this->assertSame(0, StudentTier::completedProjects($student));
        $this->assertSame(StudentTier::TIER_ONE, StudentTier::tier($student));
        $this->assertFalse(StudentTier::isAtCapacity($student));
    }

    /**
     * Students who finished a project before tiers existed are Tier II at
     * once: a completed agreement they signed is enough, with no backfill.
     */
    public function test_an_earlier_completed_agreement_counts_without_a_rating(): void
    {
        $student = $this->student();
        Agreement::factory()->create(['student_id' => $student->id, 'status' => 'completed', 'completed_at' => now()]);

        $this->assertSame(StudentTier::TIER_TWO, StudentTier::tier($student));
    }

    public function test_a_tier_two_student_runs_up_to_three_projects_and_no_more(): void
    {
        $student = $this->tierTwoStudent();

        /* Two running already: applying for a third and being accepted is fine. */
        $this->activeProjectFor($student);
        $this->activeProjectFor($student);

        [$client, $application] = $this->applicationFrom($student);

        $this->actingAs($client)
            ->patch(route('applications.update', ['current_team' => $client->currentTeam, 'application' => $application]), [
                'status' => ApplicationStatus::Accepted->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Accepted, $application->fresh()->status);
        $this->assertSame(3, StudentTier::activeProjects($student));
        $this->assertTrue(StudentTier::isAtCapacity($student));

        /* A fourth is refused at every door. */
        $this->actingAs($student)
            ->post($this->applyUrl($student, $this->openPosting()), ['cover_letter' => 'I would like to help with this build.'])
            ->assertSessionHasErrors(['application' => StudentTier::refusal($student)]);

        [$fourthClient, $fourth] = $this->applicationFrom($student);

        $this->actingAs($fourthClient)
            ->patch(route('applications.update', ['current_team' => $fourthClient->currentTeam, 'application' => $fourth]), [
                'status' => ApplicationStatus::Accepted->value,
            ])
            ->assertSessionHasErrors('status');

        $invitation = Application::factory()->invited()->create(['user_id' => $student->id]);

        $this->actingAs($student)
            ->post(route('student.applications.accept', ['current_team' => $student->currentTeam, 'application' => $invitation]))
            ->assertSessionHasErrors('application');

        $this->assertSame(3, StudentTier::activeProjects($student));
    }

    public function test_a_tier_two_student_with_a_free_slot_may_apply(): void
    {
        $student = $this->tierTwoStudent();
        $this->activeProjectFor($student);
        $this->activeProjectFor($student);

        $this->actingAs($student)
            ->post($this->applyUrl($student, $this->openPosting()), ['cover_letter' => 'I would like to help with this build.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, Application::query()->where('user_id', $student->id)->count());
    }

    /**
     * A student with a completed project behind them and nothing running.
     */
    private function tierTwoStudent(): User
    {
        $student = $this->student();
        Agreement::factory()->create(['student_id' => $student->id, 'status' => 'completed', 'completed_at' => now()]);

        return $student;
    }

    /**
     * Put the student on one more running build.
     */
    private function activeProjectFor(User $student): Project
    {
        $project = Project::factory()->inProgress()->create();
        Application::factory()->accepted()->create(['project_id' => $project->id, 'user_id' => $student->id]);

        return $project;
    }

    /**
     * A pending application from the student to a new client's open posting.
     *
     * @return array{0: User, 1: Application}
     */
    private function applicationFrom(User $student): array
    {
        $client = User::factory()->client()->verifiedBusiness()->create();
        $posting = Project::factory()->create(['team_id' => $client->current_team_id, 'created_by' => $client->id, 'status' => ProjectStatus::Open]);
        $application = Application::factory()->create(['project_id' => $posting->id, 'user_id' => $student->id]);

        return [$client->refresh(), $application];
    }

    private function openPosting(): Project
    {
        $client = User::factory()->client()->verifiedBusiness()->create();

        return Project::factory()->create(['team_id' => $client->current_team_id, 'created_by' => $client->id, 'status' => ProjectStatus::Open]);
    }

    private function applyUrl(User $student, Project $project): string
    {
        return route('student.board.apply', ['current_team' => $student->currentTeam, 'project' => $project]);
    }

    private function student(): User
    {
        $student = User::factory()->student()->approved()->create();
        StudentProfile::factory()->for($student)->create();

        return $student->refresh();
    }
}
