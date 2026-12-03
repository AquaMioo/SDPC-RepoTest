<?php

namespace Tests\Feature\Messaging;

use App\Enums\ApplicationStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The meeting scheduler's rules.
 *
 * One active scheduled meeting per project conversation, shared by everybody
 * in it, and every conversation on its own (spec 2026-12-04; it replaced the
 * per-person "three per 24-hour period" counter of 2026-12-03). Any future
 * time at any hour of the day; never in the past; at most 21 days ahead. All
 * of it is held on the server; the picker's looping wheels are checked by
 * running the real TypeScript under Node.
 */
class MeetingSchedulingRulesTest extends TestCase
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

    public function test_a_conversation_holds_one_active_scheduled_meeting_shared_by_everyone_in_it(): void
    {
        Notification::fake();

        [$client, $student, $thread] = $this->thread();
        $mate = $this->teammateInChat($student, $thread);

        foreach ([$client, $student, $mate] as $person) {
            $this->assertCanSchedule($person, $thread, true);
        }

        $this->book($student, $thread, now()->addDays(2))->assertCreated();

        $refusal = 'This conversation already has a scheduled meeting. Reschedule or cancel it to set a different time.';

        foreach ([$client, $student, $mate] as $person) {
            $this->book($person, $thread, now()->addDays(3))->assertJsonValidationErrors(['scheduled_at' => $refusal]);

            /* Everyone sees the one meeting, and nobody is offered Schedule. */
            $this->assertCanSchedule($person, $thread, false);
            $this->actingAs($person)
                ->get(route('messages.show', ['current_team' => $person->currentTeam, 'conversation' => $thread->id]))
                ->assertInertia(fn (AssertableInertia $page) => $page->has('active.meetings', 1));
        }

        $this->assertSame(1, Meeting::query()->count());
    }

    public function test_scheduling_on_one_conversation_never_holds_up_another(): void
    {
        [$client, , $projectA] = $this->thread();
        $projectB = $this->threadFor($client);

        $this->book($client, $projectA, now()->addDay())->assertCreated();

        $this->assertCanSchedule($client, $projectA, false);
        $this->assertCanSchedule($client, $projectB, true);

        $this->book($client, $projectB, now()->addDay())->assertCreated();

        $this->assertSame(1, $projectA->meetings()->count());
        $this->assertSame(1, $projectB->meetings()->count());
    }

    public function test_there_is_no_daily_counter_or_cooldown_any_more(): void
    {
        Notification::fake();

        [$client, , $thread] = $this->thread();

        /* Book and cancel five times in a row on one conversation, within minutes. */
        foreach (range(1, 5) as $day) {
            $id = $this->book($client, $thread, now()->addDays($day))->assertCreated()->json('meeting.id');

            $this->actingAs($client)
                ->patchJson(route('meetings.cancel', ['current_team' => $client->currentTeam, 'meeting' => $id]))
                ->assertOk();
        }

        /* And one each on four more conversations, still within the hour. */
        foreach (range(1, 4) as $other) {
            $this->book($client, $this->threadFor($client), now()->addDay())->assertCreated();
        }

        $this->assertSame(9, Meeting::query()->where('created_by', $client->id)->count());

        $this->actingAs($client)
            ->get(route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scheduling', ['maxDaysAhead' => 21])
                ->where('active.canSchedule', true));
    }

    public function test_cancelling_the_meeting_brings_schedule_back_for_everyone(): void
    {
        Notification::fake();

        [$client, $student, $thread] = $this->thread();

        $id = $this->book($client, $thread, now()->addDay())->assertCreated()->json('meeting.id');

        $this->actingAs($student)
            ->patchJson(route('meetings.cancel', ['current_team' => $student->currentTeam, 'meeting' => $id]))
            ->assertOk();

        $this->assertNotNull(Meeting::query()->findOrFail($id)->cancelled_at);

        foreach ([$client, $student] as $person) {
            $this->assertCanSchedule($person, $thread, true);
        }

        $this->book($student, $thread, now()->addDays(2))->assertCreated();

        /* The cancelled booking is kept as history. */
        $this->assertSame(2, $thread->meetings()->count());
    }

    public function test_rescheduling_moves_the_one_meeting_rather_than_adding_another(): void
    {
        Notification::fake();

        [$client, $student, $thread] = $this->thread();

        $id = $this->book($client, $thread, now()->addDay())->assertCreated()->json('meeting.id');
        $moved = now()->addDays(4)->setTime(15, 0);

        $this->actingAs($student)
            ->patchJson(route('meetings.reschedule', ['current_team' => $student->currentTeam, 'meeting' => $id]), [
                'scheduled_at' => $moved->toIso8601String(),
            ])
            ->assertOk();

        $this->assertSame(1, $thread->meetings()->count());
        $this->assertTrue(Meeting::query()->findOrFail($id)->scheduled_at->equalTo($moved));

        foreach ([$client, $student] as $person) {
            $this->assertCanSchedule($person, $thread, false);
            $this->actingAs($person)
                ->get(route('messages.show', ['current_team' => $person->currentTeam, 'conversation' => $thread->id]))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('active.meetings', 1)
                    ->where('active.meetings.0.id', $id)
                    ->where('active.meetings.0.scheduledAt', $moved->toIso8601String()));
        }
    }

    public function test_a_meeting_nobody_joined_frees_the_conversation_once_its_time_has_passed(): void
    {
        [$client, , $thread] = $this->thread();
        $at = now()->addDay()->setTime(14, 0);

        $first = $this->book($client, $thread, $at)->assertCreated()->json('meeting.id');

        /* Still on the thread for somebody running late, so still the one booking. */
        $this->travelTo($at->copy()->addMinutes(30));
        $this->assertCanSchedule($client, $thread, false);

        /* Past the hour of grace it is over, and the conversation can book again. */
        $this->travelTo($at->copy()->addMinutes(Meeting::LATE_GRACE_MINUTES + 1));
        $this->assertCanSchedule($client, $thread, true);

        $this->book($client, $thread, now()->addDay())->assertCreated();

        $this->assertDatabaseHas('meetings', ['id' => $first]);
        $this->assertSame(2, $thread->meetings()->count());
    }

    public function test_a_booked_call_somebody_joined_holds_the_conversation_until_it_ends(): void
    {
        [$client, $student, $thread] = $this->thread();
        $at = now()->addDay()->setTime(14, 0);

        $id = $this->book($client, $thread, $at)->assertCreated()->json('meeting.id');

        $this->travelTo($at->copy()->addMinutes(5));

        $this->actingAs($student)
            ->postJson(route('meetings.token', ['current_team' => $student->currentTeam, 'meeting' => $id]))
            ->assertOk();

        /* Running, long past nothing: still the conversation's meeting. */
        $this->travelTo($at->copy()->addMinutes(Meeting::LATE_GRACE_MINUTES + 10));
        $this->actingAs($student)
            ->postJson(route('meetings.heartbeat', ['current_team' => $student->currentTeam, 'meeting' => $id]))
            ->assertNoContent();
        $this->assertCanSchedule($client, $thread, false);

        /* The last person leaves: the call has ended, and Schedule is back. */
        $this->actingAs($student)
            ->patchJson(route('meetings.leave', ['current_team' => $student->currentTeam, 'meeting' => $id]))
            ->assertOk();

        $this->assertNotNull(Meeting::query()->findOrFail($id)->ended_at);
        $this->assertCanSchedule($client, $thread, true);
    }

    public function test_a_second_booking_waiting_on_the_lock_is_refused_once_the_first_has_landed(): void
    {
        [$client, $student, $thread] = $this->thread();

        /*
         * Two members pressing Send invitation together: the store runs
         * under a lock on the conversation row, so whichever is second finds
         * the first one's meeting already there. Simulated here by landing
         * the first one directly, then sending the second.
         */
        Meeting::factory()->create([
            'conversation_id' => $thread->id,
            'created_by' => $client->id,
            'scheduled_at' => now()->addDay(),
            'started_at' => null,
        ]);

        $this->book($student, $thread, now()->addDays(2))->assertJsonValidationErrors('scheduled_at');

        $this->assertSame(1, $thread->meetings()->count());
    }

    public function test_any_hour_of_the_day_may_be_booked_but_never_a_past_moment(): void
    {
        /* Late at night, booking for the small hours and for early tomorrow. */
        $this->travelTo(now()->setTime(23, 40));
        [$client, , $thread] = $this->thread();

        $this->book($client, $thread, now()->addMinutes(10))->assertCreated();
        /* A conversation holds one booking at a time, so the next goes on another. */
        $this->book($client, $this->threadFor($client), now()->addDay()->setTime(3, 15))->assertCreated();

        $this->book($client, $thread, now()->subMinute())
            ->assertJsonValidationErrors(['scheduled_at' => 'Pick a time in the future.']);
        $this->book($client, $thread, now()->subDays(2))
            ->assertJsonValidationErrors(['scheduled_at' => 'Pick a time in the future.']);
    }

    public function test_the_time_the_browser_sends_in_utc_is_stored_as_that_exact_moment(): void
    {
        $this->travelTo(now()->setTime(3, 20));
        [$client, , $thread] = $this->thread();

        /* What the picker sends: new Date('...T03:30').toISOString(), in UTC. */
        $at = now()->setTime(3, 30)->utc();

        $id = $this->actingAs($client)
            ->postJson(route('meetings.store', ['current_team' => $client->currentTeam, 'conversation' => $thread]), [
                'scheduled_at' => $at->format('Y-m-d\TH:i:s.v\Z'),
            ])
            ->assertCreated()
            ->json('meeting.id');

        $this->assertTrue(Meeting::query()->findOrFail($id)->scheduled_at->equalTo($at));

        /* A call booked minutes ahead is listed, not lost as already past. */
        $this->actingAs($client)
            ->get(route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('active.meetings', 1)
                ->where('active.meetings.0.scheduledAt', $at->setTimezone(config('app.timezone'))->toIso8601String()));

        /* Rescheduling the same way keeps the exact moment too. */
        $moved = now()->addDay()->setTime(16, 45)->utc();

        $this->actingAs($client)
            ->patchJson(route('meetings.reschedule', ['current_team' => $client->currentTeam, 'meeting' => $id]), [
                'scheduled_at' => $moved->format('Y-m-d\TH:i:s.v\Z'),
            ])
            ->assertOk();

        $this->assertTrue(Meeting::query()->findOrFail($id)->scheduled_at->equalTo($moved));
    }

    public function test_the_last_day_is_21_days_ahead_for_booking_and_rescheduling(): void
    {
        [$client, , $thread] = $this->thread();

        $this->book($client, $thread, now()->addDays(21)->setTime(22, 0))->assertCreated();
        $id = $this->book($client, $this->threadFor($client), now()->addDays(2))->assertCreated()->json('meeting.id');

        $this->book($client, $thread, now()->addDays(22)->setTime(0, 15))
            ->assertJsonValidationErrors(['scheduled_at' => 'Pick a date within the next 21 days.']);

        $this->actingAs($client)
            ->patchJson(route('meetings.reschedule', ['current_team' => $client->currentTeam, 'meeting' => $id]), [
                'scheduled_at' => now()->addDays(30)->toIso8601String(),
            ])
            ->assertJsonValidationErrors(['scheduled_at' => 'Pick a date within the next 21 days.']);
    }

    public function test_the_hour_wheel_loops_between_12_and_1_in_both_directions(): void
    {
        $result = $this->runPicker(<<<'JS'
            out.hours = {
                downFrom12: stepInCycle(12, 1, 1, 12),
                upFrom1: stepInCycle(1, -1, 1, 12),
                fullTurn: stepInCycle(5, 12, 1, 12),
                bigBurst: stepInCycle(11, 27, 1, 12),
                bigBurstUp: stepInCycle(2, -27, 1, 12),
            };
            JS);

        $this->assertSame(['downFrom12' => 1, 'upFrom1' => 12, 'fullTurn' => 5, 'bigBurst' => 2, 'bigBurstUp' => 11], $result['hours']);
    }

    public function test_the_minute_wheel_loops_between_59_and_the_top_of_the_hour_in_both_directions(): void
    {
        $result = $this->runPicker(<<<'JS'
            out.minutes = {
                downFrom59: stepInCycle(59, 1, 0, 59),
                twoDownFrom59: stepInCycle(59, 2, 0, 59),
                upFrom1: stepInCycle(1, -1, 0, 59),
                twoUpFrom1: stepInCycle(1, -2, 0, 59),
                fullTurn: stepInCycle(30, 60, 0, 59),
            };
            JS);

        $this->assertSame(['downFrom59' => 0, 'twoDownFrom59' => 1, 'upFrom1' => 0, 'twoUpFrom1' => 59, 'fullTurn' => 30], $result['minutes']);
    }

    public function test_the_picked_hour_minute_and_meridiem_become_the_booked_time(): void
    {
        $result = $this->runPicker(<<<'JS'
            out.composed = [
                composeMeetingTime({ date: '2026-12-10', hour: 12, minute: 5, meridiem: 'AM' }),
                composeMeetingTime({ date: '2026-12-10', hour: 12, minute: 0, meridiem: 'PM' }),
                composeMeetingTime({ date: '2026-12-10', hour: 1, minute: 59, meridiem: 'PM' }),
                composeMeetingTime({ date: '2026-12-10', hour: 11, minute: 30, meridiem: 'AM' }),
            ];
            out.split = splitMeetingTime('2026-12-10T00:05');
            out.splitPm = splitMeetingTime('2026-12-10T13:59');
            JS);

        $this->assertSame(['2026-12-10T00:05', '2026-12-10T12:00', '2026-12-10T13:59', '2026-12-10T11:30'], $result['composed']);
        $this->assertSame(['date' => '2026-12-10', 'hour' => 12, 'minute' => 5, 'meridiem' => 'AM'], $result['split']);
        $this->assertSame(['date' => '2026-12-10', 'hour' => 1, 'minute' => 59, 'meridiem' => 'PM'], $result['splitPm']);
    }

    public function test_the_picker_refuses_only_the_past_and_dates_past_21_days(): void
    {
        $result = $this->runPicker(<<<'JS'
            const now = new Date(2026, 11, 3, 23, 40);
            out.bounds = meetingDateBounds(now);
            out.problems = {
                earlierToday: meetingTimeProblem('2026-12-03T23:39', now),
                laterToday: meetingTimeProblem('2026-12-03T23:50', now),
                smallHoursTomorrow: meetingTimeProblem('2026-12-04T03:15', now),
                lastDay: meetingTimeProblem('2026-12-24T22:00', now),
                dayAfter: meetingTimeProblem('2026-12-25T00:05', now),
                yesterday: meetingTimeProblem('2026-12-02T10:00', now),
            };
            JS);

        $this->assertSame(['min' => '2026-12-03', 'max' => '2026-12-24'], $result['bounds']);
        $this->assertSame([
            'earlierToday' => 'Pick a time in the future.',
            'laterToday' => null,
            'smallHoursTomorrow' => null,
            'lastDay' => null,
            'dayAfter' => 'Pick a date within the next 21 days.',
            'yesterday' => 'Pick a time in the future.',
        ], $result['problems']);
    }

    public function test_the_scheduler_uses_the_looping_picker_in_both_forms(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/messaging/index.tsx'));
        $picker = (string) file_get_contents(resource_path('js/components/messaging/meeting-time-picker.tsx'));

        $this->assertStringNotContainsString('type="datetime-local"', $page);
        $this->assertSame(2, substr_count($page, '<MeetingTimePicker'));
        /* The per-person counter's screen is gone with the counter. */
        $this->assertStringNotContainsString('data-test="meeting-limit-reached"', $page);
        $this->assertStringContainsString("min={1}\n                    max={12}", $picker);
        $this->assertStringContainsString("min={0}\n                    max={59}", $picker);
        $this->assertStringContainsString('min={bounds.min}', $picker);
        $this->assertStringContainsString('max={bounds.max}', $picker);
    }

    /**
     * Run a snippet against resources/js/lib/meeting-schedule.ts under Node.
     *
     * @return array<string, mixed>
     */
    private function runPicker(string $snippet): array
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('Node is not installed, so the TypeScript picker cannot be run.');
        }

        $script = <<<JS
            import { pathToFileURL } from 'node:url';
            const { stepInCycle, composeMeetingTime, splitMeetingTime, meetingDateBounds, meetingTimeProblem } = await import(pathToFileURL(process.argv[1]).href);
            const out = {};
            {$snippet}
            process.stdout.write(JSON.stringify(out));
            JS;

        $result = Process::run([
            'node', '--input-type=module', '--disable-warning=ExperimentalWarning', '-e', $script,
            resource_path('js/lib/meeting-schedule.ts'),
        ]);

        $this->assertTrue($result->successful(), $result->errorOutput());

        return json_decode($result->output(), true);
    }

    /**
     * Whether the conversation offers this person Schedule right now.
     */
    private function assertCanSchedule(User $person, Conversation $thread, bool $expected): void
    {
        $this->actingAs($person)
            ->get(route('messages.show', ['current_team' => $person->currentTeam, 'conversation' => $thread->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('active.canSchedule', $expected));
    }

    /**
     * A teammate of the thread's student, invited into its group chat.
     */
    private function teammateInChat(User $student, Conversation $thread): User
    {
        $team = $student->currentTeam;
        $mate = User::factory()->student()->approved()->create();

        $team->memberships()->create([
            'user_id' => $mate->id,
            'role' => TeamRole::Member,
            'team_role' => StudentTeamRole::Programmer,
        ]);
        $mate->switchTeam($team);

        $thread->forceFill(['student_team_id' => $team->id])->save();
        $thread->members()->attach($mate->id, ['invited_by' => $student->id]);

        return $mate->fresh();
    }

    private function book(User $user, Conversation $thread, mixed $at): TestResponse
    {
        return $this->actingAs($user)->postJson(
            route('meetings.store', ['current_team' => $user->currentTeam, 'conversation' => $thread]),
            ['scheduled_at' => $at->toIso8601String()],
        );
    }

    /**
     * An accepted pair and the thread between them.
     *
     * @return array{0: User, 1: User, 2: Conversation}
     */
    private function thread(): array
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $thread = $this->threadFor($client);

        return [$client->fresh(), $thread->student->fresh(), $thread];
    }

    private function threadFor(User $client): Conversation
    {
        $student = User::factory()->student()->approved()->create();
        $project = Project::factory()->create(['team_id' => $client->current_team_id]);

        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        return Conversation::create(['project_id' => $project->id, 'user_id' => $student->id]);
    }
}
