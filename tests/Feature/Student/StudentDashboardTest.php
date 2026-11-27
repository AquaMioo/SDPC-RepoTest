<?php

namespace Tests\Feature\Student;

use App\Enums\ApplicationStatus;
use App\Enums\MilestoneStatus;
use App\Enums\ProjectStatus;
use App\Enums\SiteContentKey;
use App\Enums\TaskStatus;
use App\Models\Agreement;
use App\Models\AgreementMilestone;
use App\Models\AgreementTask;
use App\Models\AnnouncementImage;
use App\Models\Application;
use App\Models\Project;
use App\Models\SiteContent;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The student's home screen. Everything on it is derived from real rows, so a
 * student who has not been hired yet sees empty states rather than someone
 * else's project.
 */
class StudentDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_student_lands_on_the_platform_dashboard(): void
    {
        $student = $this->student();

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('student/dashboard'));
    }

    public function test_a_client_is_still_handed_to_their_own_module(): void
    {
        $client = User::factory()->client()->approved()->create();

        $this->actingAs($client)
            ->get(route('dashboard', ['current_team' => $client->currentTeam]))
            ->assertRedirect(route('client.dashboard', ['current_team' => $client->currentTeam]));
    }

    public function test_a_student_with_no_project_gets_empty_states_rather_than_figures(): void
    {
        $student = $this->student();

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects', [])
                ->where('announcement', null)
                ->where('calendar.marks', []));
    }

    public function test_the_active_project_comes_from_an_accepted_application(): void
    {
        $student = $this->student();
        $project = $this->project(['title' => 'Parrot Inventory System']);

        $this->accept($student, $project);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects.0.title', 'Parrot Inventory System'));
    }

    public function test_an_application_still_pending_is_not_a_project_yet(): void
    {
        $student = $this->student();
        $project = $this->project();

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('projects', []));
    }

    public function test_progress_counts_the_tasks_the_client_verified(): void
    {
        $student = $this->student();
        $project = $this->project(['status' => ProjectStatus::InProgress]);
        $application = $this->accept($student, $project);

        $agreement = Agreement::factory()->active()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $project->team_id,
            'student_id' => $student->id,
            'ends_on' => '2026-05-22',
        ]);

        // Verified, submitted, open. Only the verified one counts: checking a
        // task off hands it to the client, it does not finish it. The last
        // phase is Turnover, which the figure leaves out: 1 of 2.
        foreach ([TaskStatus::Verified, TaskStatus::Submitted, TaskStatus::Open] as $index => $status) {
            $milestone = AgreementMilestone::factory()->create([
                'agreement_id' => $agreement->id,
                'position' => $index + 1,
                'status' => MilestoneStatus::Pending,
            ]);

            AgreementTask::factory()->create([
                'agreement_milestone_id' => $milestone->id,
                'status' => $status,
            ]);
        }

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects.0.progress', 50)
                ->where('projects.0.verifiedCount', 1)
                ->where('projects.0.taskCount', 2)
                ->where('projects.0.phases.2.isTurnover', true)
                ->where('projects.0.dueDate', '22 May 2026')
                ->where('projects.0.statusLabel', 'In progress'));
    }

    public function test_progress_is_a_dash_until_an_agreement_is_signed(): void
    {
        $student = $this->student();
        $project = $this->project(['status' => ProjectStatus::InProgress]);

        $this->accept($student, $project);

        // A posting carries no dates or milestones, and a lifecycle stage is
        // not a percentage. Null renders as a dash, which is honest.
        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects.0.progress', null));
    }

    public function test_the_calendar_marks_the_agreed_milestone_dates(): void
    {
        Carbon::setTestNow('2026-03-10');

        $student = $this->student();
        $project = $this->project(['status' => ProjectStatus::InProgress]);
        $application = $this->accept($student, $project);

        $agreement = Agreement::factory()->active()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $project->team_id,
            'student_id' => $student->id,
        ]);

        AgreementMilestone::factory()->create([
            'agreement_id' => $agreement->id,
            'position' => 1,
            'title' => 'Design',
            'starts_on' => '2026-03-09',
            'ends_on' => '2026-03-27',
        ]);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('calendar.marks', [
                    '2026-03-09' => 'Design starts',
                    '2026-03-27' => 'Design due',
                ]));

        Carbon::setTestNow();
    }

    public function test_the_project_team_lists_accepted_students_only(): void
    {
        $student = $this->student();
        $teammate = $this->student();
        $rejected = $this->student();
        $project = $this->project();

        StudentProfile::factory()->for($teammate)->create(['headline' => 'Backend · database']);

        $this->accept($student, $project);
        $this->accept($teammate, $project);

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $rejected->id,
            'status' => ApplicationStatus::Rejected,
        ]);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('projects.0.team', 2)
                ->where('projects.0.team.1.role', 'Backend · database'));
    }

    public function test_the_calendar_carries_milestones_from_other_months_for_paging(): void
    {
        // The card builds the grid in the browser and pages through months,
        // so a phase due next month has to be in the payload this month.
        Carbon::setTestNow('2026-03-10');

        $student = $this->student();
        $project = $this->project(['status' => ProjectStatus::InProgress]);
        $application = $this->accept($student, $project);

        $agreement = Agreement::factory()->active()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $project->team_id,
            'student_id' => $student->id,
        ]);

        AgreementMilestone::factory()->create([
            'agreement_id' => $agreement->id,
            'position' => 1,
            'title' => 'Build',
            'starts_on' => '2026-04-20',
            'ends_on' => '2026-05-15',
        ]);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('calendar.marks', [
                    '2026-04-20' => 'Build starts',
                    '2026-05-15' => 'Build due',
                ]));

        Carbon::setTestNow();
    }

    public function test_the_announcements_block_reaches_the_student(): void
    {
        $student = $this->student();

        /* The Announcement is pictures since 2026-10-18 (owner). */
        $image = AnnouncementImage::factory()->create(['position' => 1]);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('announcement.images.0.id', $image->id)
                ->where('announcement.images.0.url', route('announcements.images.show', $image)));
    }

    public function test_an_empty_announcements_block_is_not_an_announcement(): void
    {
        $student = $this->student();

        SiteContent::create(['key' => SiteContentKey::Announcements, 'body' => '']);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('announcement', null));
    }

    public function test_a_finished_project_drops_off_the_dashboard(): void
    {
        $student = $this->student();
        $project = $this->project(['status' => ProjectStatus::Completed]);

        $this->accept($student, $project);

        // Delivered work belongs on a history screen, not on today's dashboard.
        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('projects', []));
    }

    /**
     * Create an approved student sitting on their personal team.
     */
    private function student(): User
    {
        return User::factory()->student()->approved()->create();
    }

    /**
     * Create a live posting from some business.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function project(array $attributes = []): Project
    {
        return Project::factory()->create([
            'status' => ProjectStatus::InProgress,
            ...$attributes,
        ]);
    }

    /**
     * Put the student on the project the way the platform does it.
     */
    private function accept(User $student, Project $project): Application
    {
        return Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);
    }
}
