<?php

namespace Tests\Feature\Messaging;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The meeting scheduler's rules (owner, 2026-12-03).
 *
 * Three bookings per person per scheduling period — a period starts with the
 * first booking and lasts 24 hours, not until midnight; any future time at
 * any hour of the day; never in the past; at most 21 days ahead. All of it is
 * held on the server; the picker's looping wheels are checked by running the
 * real TypeScript under Node.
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

    public function test_three_bookings_are_allowed_in_a_period_and_the_fourth_is_refused(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        [$client, , $thread] = $this->thread();

        foreach ([1, 2, 3] as $day) {
            $this->book($client, $thread, now()->addDays($day))->assertCreated();
        }

        $this->book($client, $thread, now()->addDays(4))
            ->assertJsonValidationErrors([
                'scheduled_at' => 'You have already scheduled 3 meetings in your current 24-hour scheduling period. You can schedule again from '.now()->addDay()->format('M j, Y g:i A').'.',
            ]);

        $this->assertSame(3, Meeting::query()->count());

        $this->actingAs($client)
            ->get(route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scheduling.used', 3)
                ->where('scheduling.remaining', 0)
                ->where('scheduling.max', 3)
                ->where('scheduling.maxDaysAhead', 21)
                ->where('scheduling.resetsAt', now()->addDay()->toIso8601String()));
    }

    public function test_the_period_resets_24_hours_after_its_first_booking_not_at_midnight(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $start = now();
        [$client, , $thread] = $this->thread();

        $this->book($client, $thread, now()->addDays(2))->assertCreated();

        $this->travelTo($start->copy()->addHours(5));
        $this->book($client, $thread, now()->addDays(2))->assertCreated();
        $this->book($client, $thread, now()->addDays(3))->assertCreated();

        /* Past midnight, still inside the period that began at 10:00. */
        $this->travelTo($start->copy()->addDay()->setTime(0, 30));
        $this->book($client, $thread, now()->addDays(2))->assertJsonValidationErrors('scheduled_at');

        /* 24 hours after the first booking, a new period begins with the next one. */
        $this->travelTo($start->copy()->addDay()->addMinute());
        $this->book($client, $thread, now()->addDays(2))->assertCreated();

        $this->actingAs($client)
            ->get(route('messages.show', ['current_team' => $client->currentTeam, 'conversation' => $thread->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('scheduling.used', 1)
                ->where('scheduling.remaining', 2)
                ->where('scheduling.resetsAt', $start->copy()->addDay()->addMinute()->addDay()->toIso8601String()));
    }

    public function test_the_limit_is_per_person_across_threads_and_survives_signing_out(): void
    {
        [$client, $student, $thread] = $this->thread();
        $otherThread = $this->threadFor($client);

        $this->book($client, $thread, now()->addDay())->assertCreated();
        $this->book($client, $otherThread, now()->addDay())->assertCreated();
        $this->book($client, $thread, now()->addDays(2))->assertCreated();

        /* Signing out and back in changes nothing: the count is read from the meetings table. */
        $this->post(route('logout'));
        $this->book($client->fresh(), $otherThread, now()->addDays(2))->assertJsonValidationErrors('scheduled_at');

        /* The other side of the thread has their own three. */
        $this->book($student, $thread, now()->addDays(3))->assertCreated();
    }

    public function test_a_cancelled_booking_still_counts_and_rescheduling_or_calling_now_does_not(): void
    {
        [$client, , $thread] = $this->thread();

        $first = $this->book($client, $thread, now()->addDay())->assertCreated()->json('meeting.id');

        $this->actingAs($client)
            ->patchJson(route('meetings.cancel', ['current_team' => $client->currentTeam, 'meeting' => $first]))
            ->assertOk();

        $second = $this->book($client, $thread, now()->addDays(2))->assertCreated()->json('meeting.id');

        $this->actingAs($client)
            ->patchJson(route('meetings.reschedule', ['current_team' => $client->currentTeam, 'meeting' => $second]), [
                'scheduled_at' => now()->addDays(5)->toIso8601String(),
            ])
            ->assertOk();

        /* A call started now is not a booking. */
        $this->actingAs($client)
            ->postJson(route('meetings.store', ['current_team' => $client->currentTeam, 'conversation' => $thread]))
            ->assertCreated();

        $this->book($client, $thread, now()->addDays(3))->assertCreated();
        $this->book($client, $thread, now()->addDays(4))->assertJsonValidationErrors('scheduled_at');
    }

    public function test_any_hour_of_the_day_may_be_booked_but_never_a_past_moment(): void
    {
        /* Late at night, booking for the small hours and for early tomorrow. */
        $this->travelTo(now()->setTime(23, 40));
        [$client, , $thread] = $this->thread();

        $this->book($client, $thread, now()->addMinutes(10))->assertCreated();
        $this->book($client, $thread, now()->addDay()->setTime(3, 15))->assertCreated();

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
        $id = $this->book($client, $thread, now()->addDays(2))->assertCreated()->json('meeting.id');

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
        $this->assertStringContainsString('data-test="meeting-limit-reached"', $page);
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
