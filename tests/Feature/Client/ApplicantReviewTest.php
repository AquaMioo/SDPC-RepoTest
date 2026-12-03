<?php

namespace Tests\Feature\Client;

use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\LanguageProficiency;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Project;
use App\Models\StudentEducation;
use App\Models\StudentLanguage;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Reviewing an applicant (spec 2026-12-03).
 *
 * The applicants screen answers with Accept and Reject only; the client's
 * view of the student shows what the student saved (education, schools,
 * languages); and a student who applied is answered, never invited again —
 * on the screen and on the server.
 */
class ApplicantReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_applicants_screen_offers_only_accept_and_reject(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/client/projects/applicants.tsx'));

        $flat = preg_replace('/\s+/', '', $page) ?? '';

        $this->assertStringNotContainsString('>Shortlist<', $flat);
        $this->assertStringNotContainsString("'shortlisted'", $page);
        $this->assertStringNotContainsString('messagesStore', $page);
        $this->assertStringNotContainsString('>Message<', $flat);
        $this->assertStringContainsString("'accepted'", $page);
        $this->assertStringContainsString("'rejected'", $page);
        /* The name still opens the student's profile. */
        $this->assertStringContainsString('studentsShow.url(', $page);
    }

    public function test_the_client_sees_the_education_schools_and_languages_the_student_saved(): void
    {
        [$client, $student, $profile] = $this->pair();

        StudentEducation::factory()->create([
            'student_profile_id' => $profile->id,
            'school' => 'STI College San Jose Del Monte',
            'area_of_study' => 'Information Technology',
            'from_year' => 2022,
            'to_year' => 2026,
        ]);
        StudentLanguage::factory()->create([
            'student_profile_id' => $profile->id,
            'name' => 'Filipino',
            'proficiency' => LanguageProficiency::cases()[0],
        ]);

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('student.educations', 1)
                ->where('student.educations.0.school', 'STI College San Jose Del Monte')
                ->where('student.educations.0.years', fn (?string $years): bool => $years !== null && str_contains($years, '2022'))
                ->has('student.languages', 1)
                ->where('student.languages.0.name', 'Filipino')
                ->where('student.languages.0.proficiencyLabel', LanguageProficiency::cases()[0]->label()));

        $screen = (string) file_get_contents(resource_path('js/pages/client/students/show.tsx'));

        $this->assertStringContainsString('data-test="student-education"', $screen);
        $this->assertStringContainsString('data-test="student-languages"', $screen);
    }

    public function test_an_applicants_profile_offers_accept_and_reject_instead_of_an_invitation(): void
    {
        [$client, $student] = $this->pair();
        $applied = $this->posting($client, 'Inventory System');
        $this->posting($client, 'Booking System');

        $application = Application::factory()->create([
            'project_id' => $applied->id,
            'user_id' => $student->id,
            'source' => ApplicationSource::Applied,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('pendingApplications', 1)
                ->where('pendingApplications.0.id', $application->id)
                ->where('pendingApplications.0.projectTitle', 'Inventory System'));

        $screen = (string) file_get_contents(resource_path('js/pages/client/students/show.tsx'));

        $this->assertStringContainsString('pendingApplications.length > 0 ?', $screen);
        $this->assertStringContainsString('data-test="review-application-accept"', $screen);
        $this->assertStringContainsString('data-test="review-application-reject"', $screen);
        $this->assertStringContainsString('REVIEW_ACCEPT', $screen);

        /* Accept in green, Reject in red, on both screens (owner, 2026-12-03). */
        $styles = (string) file_get_contents(resource_path('js/lib/application-review.ts'));

        $this->assertMatchesRegularExpression("/REVIEW_ACCEPT =\\s+'bg-green-600 text-white/", $styles);
        $this->assertMatchesRegularExpression("/REVIEW_REJECT =\\s+'border-destructive text-destructive/", $styles);
        $this->assertStringContainsString('className={REVIEW_ACCEPT}', (string) file_get_contents(resource_path('js/pages/client/projects/applicants.tsx')));
        /* Message only once both sides have agreed. */
        $this->assertStringContainsString('{application.isAccepted && (', $screen);
    }

    public function test_accepting_from_the_profile_answers_the_existing_application(): void
    {
        Notification::fake();

        [$client, $student] = $this->pair();
        $project = $this->posting($client, 'Inventory System');

        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'source' => ApplicationSource::Applied,
            'status' => ApplicationStatus::Pending,
        ]);

        $this->actingAs($client)
            ->from(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->patch(route('applications.update', ['current_team' => $client->currentTeam, 'application' => $application]), ['status' => 'rejected'])
            ->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Rejected, $application->fresh()->status);
        $this->assertSame(1, Application::query()->count());
    }

    public function test_the_server_refuses_to_invite_a_student_whose_application_is_waiting(): void
    {
        Notification::fake();

        [$client, $student] = $this->pair();
        $applied = $this->posting($client, 'Inventory System');
        $other = $this->posting($client, 'Booking System');

        Application::factory()->create([
            'project_id' => $applied->id,
            'user_id' => $student->id,
            'source' => ApplicationSource::Applied,
            'status' => ApplicationStatus::Pending,
        ]);

        /* The same posting: a duplicate. */
        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $applied]), ['user_id' => $student->id])
            ->assertSessionHasErrors('user_id');

        /* Another posting while the application waits: conflicting. */
        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $other]), ['user_id' => $student->id])
            ->assertSessionHasErrors([
                'user_id' => "{$student->name} has already applied to “Inventory System”. Accept or reject that application instead of sending an invitation.",
            ]);

        $this->assertSame(1, Application::query()->count());
    }

    public function test_once_the_application_is_answered_the_student_can_be_invited_elsewhere(): void
    {
        Notification::fake();

        [$client, $student] = $this->pair();
        $applied = $this->posting($client, 'Inventory System');
        $other = $this->posting($client, 'Booking System');

        Application::factory()->create([
            'project_id' => $applied->id,
            'user_id' => $student->id,
            'source' => ApplicationSource::Applied,
            'status' => ApplicationStatus::Rejected,
        ]);

        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $other]), ['user_id' => $student->id])
            ->assertSessionHasNoErrors();

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('pendingApplications', 0));
    }

    /**
     * @return array{0: User, 1: User, 2: StudentProfile}
     */
    private function pair(): array
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $student = User::factory()->student()->approved()->create();
        $profile = StudentProfile::factory()->for($student)->create();

        return [$client->fresh(), $student->fresh(), $profile];
    }

    private function posting(User $client, string $title): Project
    {
        return Project::factory()->create([
            'team_id' => $client->current_team_id,
            'title' => $title,
            'status' => ProjectStatus::Open,
        ]);
    }
}
