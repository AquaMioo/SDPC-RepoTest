<?php

namespace Tests\Feature\Messaging;

use App\Enums\ApplicationStatus;
use App\Events\UnreadMessagesChanged;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The header's chat badge: how many messages are unread, live.
 *
 * It counts messages, not threads (Conversation::unreadMessageCountFor), and
 * App\Events\UnreadMessagesChanged tells each account's own channel when the
 * number moves, so the header can ask for it again on whatever screen it is.
 * The 99+ cap is drawn by resources/js/lib/unread-badge.ts, run here under
 * Node rather than copied into PHP.
 */
class UnreadMessageBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_unread_messages_means_no_badge(): void
    {
        [$client, $student] = $this->pair();

        $this->assertSame(0, $this->badgeFor($client));
        $this->assertSame(0, $this->badgeFor($student));
    }

    public function test_the_badge_counts_messages_not_threads(): void
    {
        [$client, $student, $thread] = $this->pair();
        [, $other, $otherThread] = $this->pair($client);

        foreach (range(1, 3) as $line) {
            $thread->messages()->create(['user_id' => $student->id, 'body' => "Line {$line}"]);
        }
        $otherThread->messages()->create(['user_id' => $other->id, 'body' => 'Hello']);

        /* Four messages in two threads: it used to say 2. */
        $this->assertSame(4, $this->badgeFor($client));
    }

    public function test_your_own_messages_and_read_messages_do_not_count(): void
    {
        [$client, $student, $thread] = $this->pair();

        $read = $thread->messages()->create(['user_id' => $student->id, 'body' => 'Seen already']);
        $thread->forceFill(['client_read_message_id' => $read->id])->save();
        $thread->messages()->create(['user_id' => $client->id, 'body' => 'My own reply']);
        $thread->messages()->create(['user_id' => $student->id, 'body' => 'New one']);

        $this->assertSame(1, $this->badgeFor($client));
    }

    public function test_a_line_taken_back_or_hidden_does_not_count(): void
    {
        [$client, $student, $thread] = $this->pair();

        $removed = $thread->messages()->create(['user_id' => $student->id, 'body' => 'Oops']);
        $removed->forceFill(['removed_at' => now(), 'body' => null])->save();

        $hidden = $thread->messages()->create(['user_id' => $student->id, 'body' => 'Not for me']);
        $hidden->hides()->create(['user_id' => $client->id]);

        $thread->messages()->create(['user_id' => $student->id, 'body' => 'Still here']);

        $this->assertSame(1, $this->badgeFor($client));
    }

    public function test_the_badge_carries_the_real_number_past_ninety_nine(): void
    {
        [$client, $student, $thread] = $this->pair();

        Message::query()->insert(collect(range(1, 120))->map(fn (int $line): array => [
            'conversation_id' => $thread->id,
            'user_id' => $student->id,
            'body' => "Line {$line}",
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());

        /* The server sends the actual count; the header draws 99+. */
        $this->assertSame(120, $this->badgeFor($client));
    }

    public function test_receiving_a_message_raises_the_badge_and_signals_the_recipient(): void
    {
        Event::fake([UnreadMessagesChanged::class]);

        [$client, $student, $thread] = $this->pair();

        $this->actingAs($student)
            ->post(route('messages.send', ['current_team' => $student->currentTeam, 'conversation' => $thread]), ['body' => 'Are you free Thursday?'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->badgeFor($client));
        $this->assertSame(0, $this->badgeFor($student->fresh()));

        Event::assertDispatched(UnreadMessagesChanged::class, fn (UnreadMessagesChanged $event): bool => $event->userIds === [$client->id]);
    }

    public function test_reading_the_thread_clears_the_badge_and_signals_that_side(): void
    {
        [$client, $student, $thread] = $this->pair();
        $thread->messages()->create(['user_id' => $student->id, 'body' => 'Hello']);
        $thread->messages()->create(['user_id' => $student->id, 'body' => 'Still there?']);

        Event::fake([UnreadMessagesChanged::class]);

        $this->actingAs($client)
            ->get(route('messages.index', ['current_team' => $client->currentTeam, 'conversation' => $thread]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('unreadMessages', 0));

        Event::assertDispatched(UnreadMessagesChanged::class, fn (UnreadMessagesChanged $event): bool => in_array($client->id, $event->userIds, true)
            && ! in_array($student->id, $event->userIds, true));

        /* Reading it again moves nothing, so nothing more is broadcast. */
        Event::fake([UnreadMessagesChanged::class]);

        $this->actingAs($client)
            ->get(route('messages.index', ['current_team' => $client->currentTeam, 'conversation' => $thread]));

        Event::assertNotDispatched(UnreadMessagesChanged::class);
    }

    public function test_the_signal_goes_out_on_each_accounts_own_channel(): void
    {
        $event = new UnreadMessagesChanged([7, 9]);

        $this->assertSame(
            ['private-App.Models.User.7', 'private-App.Models.User.9'],
            array_map(fn ($channel): string => $channel->name, $event->broadcastOn()),
        );
        $this->assertSame('unread.changed', $event->broadcastAs());
        $this->assertSame([], $event->broadcastWith());
    }

    /**
     * @return array<string, array{0: int, 1: string|null}>
     */
    public static function badgeLabels(): array
    {
        return [
            'none' => [0, null],
            'one' => [1, '1'],
            'twenty-five' => [25, '25'],
            'ninety-nine' => [99, '99'],
            'one hundred' => [100, '99+'],
            'well past' => [1250, '99+'],
        ];
    }

    #[DataProvider('badgeLabels')]
    public function test_the_header_prints_the_count_and_caps_it_at_99_plus(int $count, ?string $label): void
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('Node is not installed, so the badge label cannot be run.');
        }

        $script = <<<'JS'
            import { pathToFileURL } from 'node:url';
            const { unreadBadgeLabel } = await import(pathToFileURL(process.argv[1]).href);
            process.stdout.write(JSON.stringify(unreadBadgeLabel(Number(process.argv[2]))));
            JS;

        $result = Process::run([
            'node', '--input-type=module', '--disable-warning=ExperimentalWarning', '-e', $script,
            resource_path('js/lib/unread-badge.ts'), (string) $count,
        ]);

        $this->assertTrue($result->successful(), $result->errorOutput());
        $this->assertSame($label, json_decode($result->output(), true));
    }

    /**
     * A client and a student with an open, accepted thread between them.
     *
     * @return array{0: User, 1: User, 2: Conversation}
     */
    private function pair(?User $client = null): array
    {
        $client ??= User::factory()->client()->approved()->verifiedBusiness()->create();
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

    /**
     * The number the header's chat badge is given on a full page load.
     */
    private function badgeFor(User $user): int
    {
        $count = null;

        $this->actingAs($user)
            ->get(route('teams.index'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$count): void {
                $count = $page->toArray()['props']['unreadMessages'];
            });

        return (int) $count;
    }
}
