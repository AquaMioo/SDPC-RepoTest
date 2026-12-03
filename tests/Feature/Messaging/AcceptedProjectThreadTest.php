<?php

namespace Tests\Feature\Messaging;

use App\Enums\AgreementStatus;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Messaging opens the moment both sides have accepted (spec 2026-12-04).
 *
 * The case from the demo site: a Tier II student already building one
 * project under an Active MOA accepted a client's invitation to a second.
 * Both had accepted, the second MOA was still a draft, and the second
 * project's conversation was missing from both inboxes, because a contract
 * elsewhere closed every other thread the student had (Conversation::visibleTo).
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class AcceptedProjectThreadTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepting_an_invitation_opens_the_projects_conversation_for_both_sides_without_a_signed_moa(): void
    {
        Notification::fake();

        $student = $this->tierTwoStudentUnderContract();
        [$client, $project] = $this->posting('Clinic Booking System');

        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $project]), [
                'user_id' => $student->id,
            ])
            ->assertSessionHasNoErrors();

        $thread = Conversation::query()->where('project_id', $project->id)->where('user_id', $student->id)->sole();

        /* Not yet: the student has not answered, so the thread stays read-only. */
        $this->actingAs($student)
            ->post(route('messages.send', ['current_team' => $student->currentTeam, 'conversation' => $thread]), ['body' => 'Hello!'])
            ->assertSessionHasErrors('body');

        $application = Application::query()->where('project_id', $project->id)->where('user_id', $student->id)->sole();

        $this->actingAs($student)
            ->post(route('student.applications.accept', ['current_team' => $student->currentTeam, 'application' => $application]))
            ->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Accepted, $application->refresh()->status);
        /* The MOA is only drafted — messaging does not wait for it. */
        $this->assertSame(AgreementStatus::Draft, Agreement::query()->where('project_id', $project->id)->sole()->status);

        foreach ([$client, $student] as $person) {
            $this->actingAs($person)
                ->get(route('messages.index', ['current_team' => $person->currentTeam]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('threads', fn ($threads) => collect($threads)->contains(fn (array $row): bool => $row['id'] === $thread->id
                        /* The accepted posting is the thread's name in the list. */
                        && $row['subtitle'] === 'Clinic Booking System'))
                    ->etc());

            $this->actingAs($person)
                ->get(route('messages.show', ['current_team' => $person->currentTeam, 'conversation' => $thread]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('active.id', $thread->id)
                    ->where('active.project', 'Clinic Booking System')
                    ->where('active.chatLock', null)
                    ->etc());
        }

        $this->actingAs($student)
            ->post(route('messages.send', ['current_team' => $student->currentTeam, 'conversation' => $thread]), ['body' => 'Thanks for the invitation!'])
            ->assertSessionHasNoErrors();

        $this->actingAs($client)
            ->post(route('messages.send', ['current_team' => $client->currentTeam, 'conversation' => $thread]), ['body' => 'Welcome aboard.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $thread->messages()->count());
    }

    public function test_accepting_keeps_the_one_thread_the_invitation_opened_and_its_history(): void
    {
        Notification::fake();

        $student = $this->tierTwoStudentUnderContract();
        [$client, $project] = $this->posting('Clinic Booking System');

        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $project]), [
                'user_id' => $student->id,
            ]);

        $thread = Conversation::query()->where('project_id', $project->id)->where('user_id', $student->id)->sole();
        $thread->messages()->create(['user_id' => $client->id, 'body' => 'Written before the student answered.']);

        $application = Application::query()->where('project_id', $project->id)->where('user_id', $student->id)->sole();

        $this->actingAs($student)
            ->post(route('student.applications.accept', ['current_team' => $student->currentTeam, 'application' => $application]));

        $this->assertSame(1, Conversation::query()->where('project_id', $project->id)->where('user_id', $student->id)->count());

        $this->actingAs($student)
            ->get(route('messages.show', ['current_team' => $student->currentTeam, 'conversation' => $thread]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('active.messages', 1)
                ->where('active.messages.0.body', 'Written before the student answered.')
                ->etc());
    }

    public function test_a_thread_whose_application_was_never_accepted_is_still_closed_off_by_a_contract_elsewhere(): void
    {
        $student = $this->tierTwoStudentUnderContract();
        [, $project] = $this->posting('Clinic Booking System');

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $thread = Conversation::create(['project_id' => $project->id, 'user_id' => $student->id]);

        $this->assertFalse(Conversation::query()->visibleTo($student)->whereKey($thread->id)->exists());
    }

    /**
     * A Tier II student already building one project under an Active MOA.
     */
    private function tierTwoStudentUnderContract(): User
    {
        $student = User::factory()->student()->approved()->create();
        StudentProfile::factory()->for($student)->create();

        /* A completed project behind them makes them Tier II (StudentTier). */
        Agreement::factory()->create(['student_id' => $student->id, 'status' => AgreementStatus::Completed, 'completed_at' => now()]);

        $running = Project::factory()->inProgress()->create();
        Application::factory()->accepted()->create(['project_id' => $running->id, 'user_id' => $student->id]);
        Agreement::factory()->create([
            'team_id' => $running->team_id,
            'project_id' => $running->id,
            'student_id' => $student->id,
            'status' => AgreementStatus::Active,
        ]);
        Conversation::create(['project_id' => $running->id, 'user_id' => $student->id]);

        return $student->fresh();
    }

    /**
     * @return array{0: User, 1: Project}
     */
    private function posting(string $title): array
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'title' => $title,
            'status' => ProjectStatus::Open,
        ]);

        return [$client->fresh(), $project];
    }
}
