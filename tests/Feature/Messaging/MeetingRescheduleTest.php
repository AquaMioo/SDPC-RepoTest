<?php

namespace Tests\Feature\Messaging;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Messaging\MeetingRescheduled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Moving a booked call to another time (spec 2026-12-02).
 *
 * The existing meeting row is updated through the existing meeting routes —
 * no second booking — so the old time stops being the schedule anywhere, and
 * everyone else in the thread hears about the move in the bell.
 */
class MeetingRescheduleTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_a_participant_moves_a_booked_call_and_the_other_side_is_told(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());
        $newTime = now()->addDays(3)->setTime(15, 30);

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting), ['scheduled_at' => $newTime->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('meeting.id', $meeting->id);

        /* The same row, now at the new time — nothing booked beside it. */
        $this->assertTrue($meeting->fresh()->scheduled_at->equalTo($newTime));
        $this->assertSame(1, Meeting::query()->count());

        /* The other side is told; the one who moved it is not. */
        $this->assertSame(1, $client->fresh()->notifications()->where('type', MeetingRescheduled::class)->count());
        $this->assertSame(0, $student->fresh()->notifications()->where('type', MeetingRescheduled::class)->count());

        $this->actingAs($client->fresh())
            ->get(route('messages.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recentNotifications', function ($rows) use ($student, $client, $thread, $newTime): bool {
                    $row = collect($rows)->firstWhere('title', "{$student->name} moved a call");

                    return $row !== null
                        && $row['url'] === route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id])
                        && str_contains((string) $row['body'], $newTime->format('M j, Y').' at '.$newTime->format('g:i A'));
                }));
    }

    public function test_the_thread_shows_only_the_new_time(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());
        $newTime = now()->addDays(5)->startOfMinute();

        $this->actingAs($client)->patchJson($this->url($client, $meeting), ['scheduled_at' => $newTime->toIso8601String()])->assertOk();

        $this->actingAs($student)
            ->get(route('messages.show', ['current_team' => $student->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('active.meetings', 1)
                ->where('active.meetings.0.id', $meeting->id)
                ->where('active.meetings.0.scheduledAt', $newTime->toIso8601String()));
    }

    public function test_somebody_outside_the_thread_cannot_move_it(): void
    {
        [$client, , $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());
        $stranger = User::factory()->student()->approved()->create();

        $this->actingAs($stranger)
            ->patchJson($this->url($stranger, $meeting), ['scheduled_at' => now()->addDays(2)->toIso8601String()])
            ->assertForbidden();
    }

    public function test_a_call_that_has_started_cannot_be_moved(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());
        $meeting->forceFill(['started_at' => now()])->save();

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting), ['scheduled_at' => now()->addDays(2)->toIso8601String()])
            ->assertJsonValidationErrors('scheduled_at');

        $this->assertSame(0, $client->fresh()->notifications()->where('type', MeetingRescheduled::class)->count());
    }

    public function test_the_new_time_must_be_in_the_future_and_within_a_year(): void
    {
        [$client, $student, $thread] = $this->thread();
        $meeting = $this->booked($thread, $client, now()->addDay());

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting), ['scheduled_at' => now()->subHour()->toIso8601String()])
            ->assertJsonValidationErrors(['scheduled_at' => 'Pick a time in the future.']);

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting), ['scheduled_at' => now()->addYear()->addDay()->toIso8601String()])
            ->assertJsonValidationErrors(['scheduled_at' => 'Pick a time within the next year.']);

        $this->actingAs($student)
            ->patchJson($this->url($student, $meeting), [])
            ->assertJsonValidationErrors('scheduled_at');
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
        return route('meetings.reschedule', ['current_team' => $user->currentTeam, 'meeting' => $meeting]);
    }
}
