<?php

namespace Tests\Feature\Messaging;

use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Agreements\Concerns\StartsCollaboration;
use Tests\TestCase;

/**
 * Completing a project archives its conversation (spec 2026-12-02).
 *
 * The thread stays readable as history for the people who could read it, but
 * it is no longer an active project chat: nobody writes in it, and the inbox
 * lists it below the active ones. Only that project's thread is archived.
 */
class ProjectConversationArchiveTest extends TestCase
{
    use RefreshDatabase, StartsCollaboration;

    public function test_completing_a_project_archives_its_conversation(): void
    {
        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();
        $thread = $this->threadFor($agreement->project, $student, 'Here is the final build.');

        $this->complete($client, $agreement);

        $this->assertNotNull($thread->fresh()->archived_at);
        $this->assertTrue($thread->fresh()->isArchived());
        $this->assertFalse($thread->fresh()->isOpenForChat());
    }

    public function test_the_history_stays_readable_but_nobody_writes_in_it(): void
    {
        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();
        $thread = $this->threadFor($agreement->project, $student, 'Here is the final build.');

        $this->complete($client, $agreement);

        foreach ([$client, $student] as $participant) {
            $this->actingAs($participant)
                ->get(route('messages.show', ['current_team' => $participant->currentTeam, 'conversation' => $thread->id]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('active.id', $thread->id)
                    ->where('active.isArchived', true)
                    ->where('active.chatLock', 'This project is completed, so its conversation is archived. Its history stays here to read.')
                    ->where('active.messages.0.body', 'Here is the final build.'));
        }

        $this->actingAs($student)
            ->post(route('messages.send', ['current_team' => $student->currentTeam, 'conversation' => $thread->id]), ['body' => 'One more thing'])
            ->assertSessionHasErrors('body');

        $this->assertSame(1, $thread->messages()->count());
    }

    public function test_other_projects_conversations_are_left_alone(): void
    {
        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();
        $finished = $this->threadFor($agreement->project, $student, 'Done.');

        /* The same business on another project that is still running, with another student. */
        $otherStudent = User::factory()->student()->approved()->create();
        $running = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'status' => ProjectStatus::InProgress,
        ]);
        Application::factory()->create(['project_id' => $running->id, 'user_id' => $otherStudent->id, 'status' => ApplicationStatus::Accepted]);
        $active = $this->threadFor($running, $otherStudent, 'Still building.');

        $this->complete($client, $agreement);

        $this->assertNotNull($finished->fresh()->archived_at);
        $this->assertNull($active->fresh()->archived_at);
        $this->assertTrue($active->fresh()->isOpenForChat());

        /* The inbox opens on the active thread and lists the archived one after it. */
        $this->actingAs($client)
            ->get(route('messages.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('active.id', $active->id)
                ->where('threads.0.id', $active->id)
                ->where('threads.0.isArchived', false)
                ->where('threads.1.id', $finished->id)
                ->where('threads.1.isArchived', true));
    }

    public function test_no_call_can_be_booked_in_an_archived_thread(): void
    {
        config([
            'agora.enabled' => true,
            'agora.app_id' => '0123456789abcdef0123456789abcdef',
            'agora.app_certificate' => 'fedcba9876543210fedcba9876543210',
        ]);

        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();
        $thread = $this->threadFor($agreement->project, $student, 'Done.');

        $this->complete($client, $agreement);

        $this->actingAs($client)
            ->postJson(route('meetings.store', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]), [
                'scheduled_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertForbidden();
    }

    private function complete(User $client, Agreement $agreement): void
    {
        $this->actingAs($client)
            ->post(route('agreements.completion.store', $this->asParty($client, $agreement)), ['rating' => 5])
            ->assertSessionHasNoErrors();
    }

    private function threadFor(Project $project, User $student, string $firstLine): Conversation
    {
        $thread = Conversation::create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'last_message_at' => now(),
        ]);

        Message::factory()->create([
            'conversation_id' => $thread->id,
            'user_id' => $student->id,
            'body' => $firstLine,
        ]);

        return $thread;
    }
}
