<?php

namespace Tests\Feature\Client;

use App\Enums\AgreementStatus;
use App\Enums\AgreementTemplate;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Support\StudentTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Deleting a posting that students are linked to must not break their pages.
 *
 * A posting is soft-deleted (by its client, or removed by an administrator),
 * but the applications, agreement and conversation that point at it stay. The
 * relations used to drop the deleted posting, so every screen that read the
 * project's title from one of them answered 500 — the students' Agreements,
 * Project Management and applications list among them (found on the demo,
 * 2026-11-07). They now still read the posting, deleted or not.
 */
class DeletedPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_page_still_opens_after_the_client_deletes_a_posting_with_students_on_it(): void
    {
        ['client' => $client, 'accepted' => $accepted, 'applicant' => $applicant, 'project' => $project, 'agreement' => $agreement, 'thread' => $thread] = $this->postingWithStudents();

        $this->actingAs($client)
            ->delete(route('projects.destroy', ['current_team' => $client->currentTeam, 'project' => $project]))
            ->assertRedirect();

        $this->assertSoftDeleted($project);

        $this->assertPagesOpen($client, $accepted, $applicant, $agreement, $thread);
    }

    public function test_every_page_still_opens_after_an_administrator_removes_the_posting(): void
    {
        ['client' => $client, 'accepted' => $accepted, 'applicant' => $applicant, 'project' => $project, 'agreement' => $agreement, 'thread' => $thread] = $this->postingWithStudents();

        /* What the admin queue's Remove does: a soft delete. */
        $project->delete();

        $this->assertPagesOpen($client, $accepted, $applicant, $agreement, $thread);
    }

    public function test_the_contract_still_names_the_deleted_posting(): void
    {
        ['client' => $client, 'accepted' => $accepted, 'project' => $project, 'agreement' => $agreement] = $this->postingWithStudents();

        $project->delete();

        $this->assertSame($project->title, $agreement->fresh()->project->title);

        $this->actingAs($accepted)
            ->get(route('agreements.show', ['current_team' => $accepted->currentTeam, 'agreement' => $agreement]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('agreement.project.title', $project->title));
    }

    public function test_a_deleted_posting_still_frees_its_students(): void
    {
        ['accepted' => $accepted, 'project' => $project] = $this->postingWithStudents();

        $this->assertTrue($accepted->holdsProjectInHand());
        $this->assertSame(1, StudentTier::activeProjects($accepted));

        $project->delete();

        /* Reading a deleted posting's title is allowed; counting it as work in hand is not. */
        $accepted = $accepted->fresh();
        $this->assertFalse($accepted->holdsProjectInHand());
        $this->assertFalse($accepted->isLockedToProject());
        $this->assertSame(0, StudentTier::activeProjects($accepted));
    }

    private function assertPagesOpen(User $client, User $accepted, User $applicant, Agreement $agreement, Conversation $thread): void
    {
        foreach ([
            [$accepted, route('dashboard', ['current_team' => $accepted->currentTeam])],
            [$accepted, route('agreements.index', ['current_team' => $accepted->currentTeam])],
            [$accepted, route('agreements.show', ['current_team' => $accepted->currentTeam, 'agreement' => $agreement])],
            [$accepted, route('project-management', ['current_team' => $accepted->currentTeam])],
            [$accepted, route('messages.show', ['current_team' => $accepted->currentTeam, 'conversation' => $thread->id])],
            [$applicant, route('dashboard', ['current_team' => $applicant->currentTeam])],
            [$applicant, route('project-management', ['current_team' => $applicant->currentTeam])],
            [$client, route('dashboard', ['current_team' => $client->currentTeam])],
            [$client, route('agreements.index', ['current_team' => $client->currentTeam])],
            [$client, route('agreements.show', ['current_team' => $client->currentTeam, 'agreement' => $agreement])],
            [$client, route('project-management', ['current_team' => $client->currentTeam])],
            [$client, route('messages.index', ['current_team' => $client->currentTeam])],
        ] as [$user, $url]) {
            $status = $this->actingAs($user)->get($url)->getStatusCode();

            $this->assertTrue(in_array($status, [200, 302], true), "{$url} answered {$status} for {$user->role->value}.");
        }
    }

    /**
     * A client's posting with a student accepted onto it (signed contract,
     * a conversation) and another student still applying.
     *
     * @return array{client: User, accepted: User, applicant: User, project: Project, agreement: Agreement, thread: Conversation}
     */
    private function postingWithStudents(): array
    {
        $client = User::factory()->client()->verifiedBusiness()->create();
        $accepted = User::factory()->student()->approved()->create();
        $applicant = User::factory()->student()->approved()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'status' => ProjectStatus::InProgress,
        ]);

        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $accepted->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $applicant->id,
            'status' => ApplicationStatus::Pending,
        ]);

        $agreement = Agreement::factory()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $client->current_team_id,
            'student_id' => $accepted->id,
            'status' => AgreementStatus::Active,
            'activated_at' => now(),
            'template' => AgreementTemplate::SdpcMemorandum,
            'moa_revision' => config('agreements.sdpc_memorandum.revision'),
        ]);

        $thread = Conversation::create([
            'project_id' => $project->id,
            'user_id' => $accepted->id,
            'last_message_at' => now(),
        ]);

        Message::factory()->create(['conversation_id' => $thread->id, 'user_id' => $accepted->id, 'body' => 'Hello']);

        return [
            'client' => $client->refresh(),
            'accepted' => $accepted->refresh(),
            'applicant' => $applicant->refresh(),
            'project' => $project,
            'agreement' => $agreement,
            'thread' => $thread,
        ];
    }
}
