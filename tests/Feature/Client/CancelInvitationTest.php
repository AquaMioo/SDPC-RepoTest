<?php

namespace Tests\Feature\Client;

use App\Actions\Notifications\PresentNotification;
use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Project;
use App\Models\ProjectRating;
use App\Models\StudentProfile;
use App\Models\User;
use App\Notifications\Client\ApplicationReceived;
use App\Notifications\Client\InvitationCancelled;
use App\Support\StudentTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A client takes back a pending invitation (spec 2026-12-06).
 *
 * Only the business that sent it, only while the student has not answered and
 * no agreement exists. The row is kept as Cancelled — the one closed state
 * that reopens, so the business can invite again and the student can apply —
 * and the student is told and can no longer accept it.
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class CancelInvitationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: bool}>
     */
    public static function tiers(): array
    {
        return [
            'a Tier I team' => [false],
            'a Tier II student' => [true],
        ];
    }

    #[DataProvider('tiers')]
    public function test_the_client_cancels_a_pending_invitation(bool $tierTwo): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->posting($client);
        $student = $this->student(tierTwo: $tierTwo);

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();

        $this->cancel($client, $project, $invitation)
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.type', 'success');

        $invitation->refresh();
        $this->assertSame(ApplicationStatus::Cancelled, $invitation->status);
        $this->assertSame('Cancelled', $invitation->status->label());
        $this->assertSame($client->id, $invitation->responded_by);

        Notification::assertSentTo(
            $student,
            InvitationCancelled::class,
            fn (InvitationCancelled $notification): bool => $notification->application->is($invitation),
        );

        /* The thread the invitation opened is left alone. */
        $this->assertTrue(Conversation::query()->where('project_id', $project->id)->where('user_id', $student->id)->exists());
    }

    public function test_the_student_cannot_accept_a_cancelled_invitation_and_is_told_why(): void
    {
        Notification::fake();

        [$client, $project, $student, $invitation] = $this->cancelled();

        $this->accept($student, $invitation)
            ->assertSessionHasErrors([
                'application' => 'The client cancelled this invitation, so it can no longer be accepted.',
            ])
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertSame(ApplicationStatus::Cancelled, $invitation->fresh()->status);
        $this->assertNull($invitation->fresh()->agreement);
    }

    public function test_the_cancelled_invitation_shows_as_closed_in_the_students_list(): void
    {
        Notification::fake();

        [, , $student, $invitation] = $this->cancelled();

        $this->actingAs($student)
            ->get(route('project-management', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('applications', fn ($applications): bool => ($row = collect($applications)->firstWhere('id', $invitation->id)) !== null
                    && $row['statusLabel'] === 'Cancelled'
                    && $row['awaitsMyDecision'] === false));
    }

    public function test_the_client_can_invite_the_same_student_again(): void
    {
        Notification::fake();

        [$client, $project, $student, $invitation] = $this->cancelled();

        $this->travel(5)->hours();

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('invitableProjects.0.id', $project->id));

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();

        $this->assertSame(1, $project->applications()->count());

        $invitation->refresh();
        $this->assertSame(ApplicationStatus::Pending, $invitation->status);
        $this->assertSame(ApplicationSource::Invited, $invitation->source);
        $this->assertNull($invitation->responded_by);
        /* Sent again now, so its 72 hours start now. */
        $this->assertTrue($invitation->created_at->greaterThan(now()->subMinute()));

        $this->accept($student, $invitation)->assertSessionHasNoErrors();
        $this->assertSame(ApplicationStatus::Accepted, $invitation->fresh()->status);
    }

    public function test_the_student_can_apply_after_the_invitation_was_cancelled(): void
    {
        Notification::fake();

        [$client, $project, $student, $invitation] = $this->cancelled();

        $this->actingAs($student)
            ->post(route('student.board.apply', ['current_team' => $student->currentTeam, 'project' => $project]), [
                'cover_letter' => 'I have built two booking systems before this one.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $project->applications()->count());

        $invitation->refresh();
        $this->assertSame(ApplicationStatus::Pending, $invitation->status);
        $this->assertSame(ApplicationSource::Applied, $invitation->source);
        $this->assertSame('I have built two booking systems before this one.', $invitation->cover_letter);

        Notification::assertSentTo($client, ApplicationReceived::class);
    }

    public function test_an_accepted_invitation_cannot_be_cancelled(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->posting($client);
        $student = $this->student();

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();
        $this->accept($student, $invitation)->assertSessionHasNoErrors();

        $this->cancel($client, $project, $invitation)
            ->assertSessionHasErrors([
                'application' => $student->name.' has already accepted this invitation, so it can no longer be cancelled. The agreement is waiting on the Agreement page.',
            ])
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertSame(ApplicationStatus::Accepted, $invitation->fresh()->status);
        $this->assertNotNull($invitation->fresh()->agreement);
        Notification::assertNotSentTo($student, InvitationCancelled::class);
    }

    public function test_a_declined_or_expired_invitation_cannot_be_cancelled(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->posting($client);
        $student = $this->student();

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();

        $this->actingAs($student)
            ->post(route('student.applications.decline', ['current_team' => $student->currentTeam, 'application' => $invitation]))
            ->assertSessionHasNoErrors();

        $this->cancel($client, $project, $invitation)->assertSessionHasErrors('application');
        $this->assertSame(ApplicationStatus::Withdrawn, $invitation->fresh()->status);

        $other = $this->posting($client, 'Inventory System');
        $this->invite($client, $other, $student)->assertSessionHasNoErrors();
        $late = $other->applications()->sole();

        $this->travel(72)->hours();

        $this->cancel($client, $other, $late)->assertSessionHasErrors([
            'application' => 'This invitation has already expired.',
        ]);
    }

    public function test_only_the_business_that_sent_it_can_cancel_it(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->posting($client);
        $student = $this->student();

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();

        $stranger = $this->client();

        $this->actingAs($stranger)
            ->delete(route('projects.invitations.destroy', [
                'current_team' => $stranger->currentTeam,
                'project' => $project,
                'application' => $invitation,
            ]))
            ->assertForbidden();

        /* The student's own application is not an invitation to take back. */
        $applicant = $this->student();
        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $applicant->id,
            'status' => ApplicationStatus::Pending,
            'source' => ApplicationSource::Applied,
        ]);

        $this->cancel($client, $project, $application)->assertForbidden();

        $this->assertSame(ApplicationStatus::Pending, $invitation->fresh()->status);
    }

    public function test_cancelling_frees_the_posting_for_another_invitation(): void
    {
        Notification::fake();

        [$client, $project] = $this->cancelled();

        $this->invite($client, $project, $this->student())->assertSessionHasNoErrors();
        $this->assertSame(2, $project->applications()->count());
    }

    public function test_every_client_screen_offers_cancel_for_a_pending_invitation(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->posting($client);
        $student = $this->student(tierTwo: true);

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();

        $this->actingAs($client)
            ->get(route('projects.applicants.index', ['current_team' => $client->currentTeam, 'project' => $project]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('applications.0.canCancel', true));

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('existingApplications.0.id', $invitation->id)
                ->where('existingApplications.0.canCancel', true));

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->where('students.data', fn ($cards): bool => collect($cards)->firstWhere('id', $student->id)['pendingInvitations'][0]['id'] === $invitation->id)));

        $this->cancel($client, $project, $invitation)->assertSessionHasNoErrors();

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('existingApplications.0.statusLabel', 'Cancelled')
                ->where('existingApplications.0.canCancel', false));
    }

    public function test_the_bell_says_the_invitation_was_cancelled(): void
    {
        [$client, $project, $student, $invitation] = $this->cancelled();

        $row = $student->notifications()->where('type', InvitationCancelled::class)->firstOrFail();
        $presented = app(PresentNotification::class)->handle($row, $student->currentTeam);

        $this->assertStringContainsString('cancelled their invitation to '.$project->title, $presented['title']);
    }

    /**
     * An invitation sent and then cancelled.
     *
     * @return array{0: User, 1: Project, 2: User, 3: Application}
     */
    private function cancelled(): array
    {
        $client = $this->client();
        $project = $this->posting($client);
        $student = $this->student();

        $this->invite($client, $project, $student)->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();
        $this->cancel($client, $project, $invitation)->assertSessionHasNoErrors();

        return [$client, $project, $student, $invitation->refresh()];
    }

    private function client(): User
    {
        return User::factory()->client()->approved()->verifiedBusiness()->create()->fresh();
    }

    private function student(bool $tierTwo = false): User
    {
        $student = User::factory()->student()->approved()->create();
        StudentProfile::factory()->for($student)->create();

        if ($tierTwo) {
            ProjectRating::factory()->create(['student_id' => $student->id]);
            $this->assertTrue(StudentTier::isTierTwo($student));
        }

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

    private function invite(User $client, Project $project, User $student): TestResponse
    {
        return $this->actingAs($client)
            ->from(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->post(route('projects.invitations.store', [
                'current_team' => $client->currentTeam,
                'project' => $project,
            ]), ['user_id' => $student->id]);
    }

    private function cancel(User $client, Project $project, Application $invitation): TestResponse
    {
        return $this->actingAs($client)
            ->from(route('projects.applicants.index', ['current_team' => $client->currentTeam, 'project' => $project]))
            ->delete(route('projects.invitations.destroy', [
                'current_team' => $client->currentTeam,
                'project' => $project,
                'application' => $invitation,
            ]));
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
