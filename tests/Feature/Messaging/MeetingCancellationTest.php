<?php

namespace Tests\Feature\Messaging;

use App\Enums\ApplicationStatus;
use App\Events\MeetingCancelled as MeetingCancelledEvent;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Messaging\MeetingCancelled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Agreements\Concerns\StartsCollaboration;
use Tests\TestCase;

/**
 * Cancelling a scheduled call, by hand or by completing the project
 * (spec 2026-12-03).
 *
 * A cancelled call keeps its row: it reads Cancelled on the thread, is never
 * offered to join again, and everyone else in the conversation is told.
 */
class MeetingCancellationTest extends TestCase
{
    use RefreshDatabase, StartsCollaboration;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'agora.enabled' => true,
            'agora.app_id' => '0123456789abcdef0123456789abcdef',
            'agora.app_certificate' => 'fedcba9876543210fedcba9876543210',
            'agora.token_ttl' => 3600,
        ]);
    }

    public function test_a_participant_cancels_a_booked_call_and_everyone_else_is_told(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting))
            ->assertOk()
            ->assertJsonPath('meeting.id', $meeting->id)
            ->assertJsonPath('meeting.cancelledAt', fn (?string $at): bool => $at !== null);

        $meeting->refresh();

        $this->assertTrue($meeting->isCancelled());
        $this->assertSame($student->id, $meeting->cancelled_by);
        /* Ended too, so nothing treats it as an active schedule. */
        $this->assertNotNull($meeting->ended_at);
        $this->assertFalse($meeting->isJoinable());
        $this->assertSame(0, Meeting::query()->upcoming()->count());

        /* The bell: the other side, not the one who cancelled. */
        $this->assertSame(1, $client->fresh()->notifications()->where('type', MeetingCancelled::class)->count());
        $this->assertSame(0, $student->fresh()->notifications()->where('type', MeetingCancelled::class)->count());

        $this->actingAs($client->fresh())
            ->get(route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                /*
                 * Gone from the thread's list, and never a stored message: the
                 * conversation shows a three-second notice instead (owner,
                 * 2026-12-03).
                 */
                ->has('active.meetings', 0)
                ->has('active.messages', 0)
                ->where('recentNotifications', function ($rows) use ($student, $client, $thread): bool {
                    $row = collect($rows)->firstWhere('title', "{$student->name} cancelled a call");

                    return $row !== null
                        && $row['url'] === route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]);
                }));

        $this->assertSame(0, Message::query()->count());
    }

    public function test_a_cancelled_call_cannot_be_joined_moved_or_cancelled_again(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());

        $this->actingAs($client)->patchJson($this->url($client, $meeting))->assertOk();

        $this->actingAs($student)
            ->postJson(route('meetings.token', ['current_team' => $student->currentTeam, 'meeting' => $meeting]))
            ->assertStatus(410);

        $this->actingAs($student)
            ->patchJson(route('meetings.reschedule', ['current_team' => $student->currentTeam, 'meeting' => $meeting]), [
                'scheduled_at' => now()->addDays(2)->toIso8601String(),
            ])
            ->assertJsonValidationErrors('scheduled_at');

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting))
            ->assertJsonValidationErrors(['meeting' => 'This call was already cancelled.']);

        $this->assertSame(1, $student->fresh()->notifications()->where('type', MeetingCancelled::class)->count());
    }

    public function test_a_call_that_has_started_cannot_be_cancelled(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());
        $meeting->forceFill(['started_at' => now()])->save();

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting))
            ->assertJsonValidationErrors('meeting');

        $this->assertNull($meeting->fresh()->cancelled_at);
        $this->assertSame(0, $client->fresh()->notifications()->where('type', MeetingCancelled::class)->count());
    }

    public function test_somebody_outside_the_thread_cannot_cancel_it(): void
    {
        [$client, , $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());
        $stranger = User::factory()->student()->approved()->create();

        $this->actingAs($stranger)->patchJson($this->url($stranger, $meeting))->assertForbidden();

        $this->assertNull($meeting->fresh()->cancelled_at);
    }

    public function test_rescheduling_still_works_beside_cancelling(): void
    {
        [$client, $student, $thread] = $this->thread();
        $kept = $this->booked($thread, $client, now()->addDay());
        $dropped = $this->booked($thread, $client, now()->addDays(2));
        $newTime = now()->addDays(4)->startOfMinute();

        $this->actingAs($student)->patchJson($this->url($student, $dropped))->assertOk();
        $this->actingAs($student)
            ->patchJson(route('meetings.reschedule', ['current_team' => $student->currentTeam, 'meeting' => $kept]), [
                'scheduled_at' => $newTime->toIso8601String(),
            ])
            ->assertOk();

        $this->assertTrue($kept->fresh()->scheduled_at->equalTo($newTime));
        $this->assertSame([$kept->id], Meeting::query()->upcoming()->pluck('id')->all());
    }

    public function test_completing_the_project_cancels_the_calls_still_booked_on_its_thread(): void
    {
        ['client' => $client, 'student' => $student, 'agreement' => $agreement] = $this->collaboration();

        $thread = Conversation::create(['project_id' => $agreement->project_id, 'user_id' => $student->id]);
        $booked = $this->booked($thread, $client, now()->addDays(3));
        $held = $this->booked($thread, $client, now()->subDay());
        $held->forceFill(['started_at' => now()->subDay(), 'ended_at' => now()->subDay()->addHour()])->save();

        /* Another project's thread with the same student is not touched. */
        $other = Project::factory()->create(['team_id' => $client->current_team_id]);
        $otherThread = Conversation::create(['project_id' => $other->id, 'user_id' => $student->id]);
        $elsewhere = $this->booked($otherThread, $client, now()->addDays(3));

        $this->actingAs($client)
            ->post(route('agreements.completion.store', $this->asParty($client, $agreement)), ['rating' => 5])
            ->assertSessionHasNoErrors();

        $booked->refresh();

        $this->assertTrue($booked->isCancelled());
        $this->assertNull($booked->cancelled_by);
        $this->assertNotNull($booked->ended_at);
        /* A call that already took place keeps its history. */
        $this->assertFalse($held->fresh()->isCancelled());
        $this->assertFalse($elsewhere->fresh()->isCancelled());
        $this->assertSame([$elsewhere->id], Meeting::query()->upcoming()->pluck('id')->all());

        $this->actingAs($student->fresh())
            ->get(route('messages.show', ['current_team' => $student->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('active.isArchived', true)
                ->has('active.meetings', 0));

        $this->actingAs($student->fresh())
            ->postJson(route('meetings.token', ['current_team' => $student->currentTeam, 'meeting' => $booked]))
            ->assertStatus(410);
    }

    public function test_the_thread_offers_cancel_beside_reschedule(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/messaging/index.tsx'));

        $this->assertStringContainsString('data-test="meeting-cancel"', $page);
        $this->assertStringContainsString('Cancel schedule', $page);
        $this->assertStringContainsString('data-test="meeting-cancel-confirm"', $page);
        $this->assertStringContainsString('cancelMeeting.url(', $page);
    }

    public function test_the_conversation_is_told_live_and_the_notice_goes_after_three_seconds(): void
    {
        Event::fake([MeetingCancelledEvent::class]);

        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());

        $this->actingAs($student)->patchJson($this->url($student, $meeting))->assertOk();

        Event::assertDispatched(MeetingCancelledEvent::class, function (MeetingCancelledEvent $event) use ($meeting, $student, $thread): bool {
            $payload = $event->broadcastWith();

            return $event->broadcastAs() === 'meeting.cancelled'
                && $event->broadcastOn()[0]->name === 'private-conversations.'.$thread->id
                && $payload['id'] === $meeting->id
                && $payload['cancelledById'] === $student->id
                && $payload['cancelledByName'] === $student->name;
        });

        $page = (string) file_get_contents(resource_path('js/pages/messaging/index.tsx'));

        /* Page state only, gone after exactly three seconds. */
        $this->assertStringContainsString('const CANCEL_NOTICE_MS = 3000;', $page);
        $this->assertStringContainsString('}, CANCEL_NOTICE_MS);', $page);
        $this->assertStringContainsString('data-test="meeting-cancelled-notice"', $page);
        $this->assertStringContainsString("'.meeting.cancelled'", $page);
    }

    public function test_the_project_is_the_highlighted_name_of_a_conversation(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/messaging/index.tsx'));

        /* The list: the project first, in the accent; the person or business under it. */
        $this->assertMatchesRegularExpression('/data-test="thread-project"[\s\S]{0,800}\{thread\.subtitle\}/', $page);
        $this->assertMatchesRegularExpression('/data-test="thread-counterpart"[\s\S]{0,400}\{thread\.title\}/', $page);
        /* The open thread's header, the same way round. */
        $this->assertMatchesRegularExpression('/data-test="active-thread-project"[\s\S]{0,600}\{active\.project\}/', $page);
        $this->assertMatchesRegularExpression('/data-test="active-thread-counterpart"[\s\S]{0,600}\{active\.title\}/', $page);
    }

    /**
     * An accepted pair and the thread between them.
     *
     * @return array{0: User, 1: User, 2: Conversation}
     */
    private function thread(): array
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $student = User::factory()->student()->approved()->create();
        $project = Project::factory()->create(['team_id' => $client->current_team_id]);

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        $thread = Conversation::create(['project_id' => $project->id, 'user_id' => $student->id]);

        return [$client->fresh(), $student->fresh(), $thread];
    }

    private function booked(Conversation $thread, User $by, mixed $at): Meeting
    {
        return $thread->meetings()->create([
            'created_by' => $by->id,
            'channel_name' => Meeting::newChannelName(),
            'scheduled_at' => $at,
        ]);
    }

    private function url(User $user, Meeting $meeting): string
    {
        return route('meetings.cancel', ['current_team' => $user->currentTeam, 'meeting' => $meeting]);
    }
}
