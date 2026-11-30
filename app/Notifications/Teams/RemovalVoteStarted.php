<?php

namespace App\Notifications\Teams;

use App\Models\Team;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

/**
 * A teammate has opened a vote to remove somebody from the team.
 *
 * Sent once per vote, when its first "yes" is cast, to every member who gets
 * a say in it — everyone on the team except the person being voted on and the
 * one who opened it. A second or third vote on the same question sends
 * nothing more. The bell row links to the Team page's vote panel, where the
 * vote is approved or rejected.
 *
 * When the vote ends, the same rows are rewritten with how it ended
 * (conclude()) instead of a second notification being sent: the bell then
 * reads "… was removed", "… did not pass" or "… left the team".
 *
 * Bell only (database), and deliberately NOT ShouldQueue: the vote is waiting
 * on these people, and a row that appears whenever a worker gets round to it
 * is the delay that made this feature look missing.
 */
class RemovalVoteStarted extends Notification
{
    /** The vote passed and the member is off the team. */
    public const PASSED = 'passed';

    /** Somebody said no, so the member stays. */
    public const REJECTED = 'rejected';

    /** The member left (or deleted their account) before the vote ended. */
    public const LEFT = 'left';

    public function __construct(
        public Team $team,
        public User $target,
        public User $openedBy,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'team.removal_vote',
            'team_id' => $this->team->id,
            'team_name' => $this->team->name,
            'team_slug' => $this->team->slug,
            'target_id' => $this->target->id,
            'target_name' => $this->target->name,
            /* Read by PresentNotification as the row's sender and avatar. */
            'sender_id' => $this->openedBy->id,
            'sender_name' => $this->openedBy->name,
        ];
    }

    /**
     * Rewrite every open notification of this vote with how it ended.
     *
     * The rows come back unread for everyone but the person whose action
     * ended it, so the result is seen rather than buried under a row already
     * read. Only rows still open are touched: an earlier vote on the same
     * person, which ended long ago, keeps its own outcome.
     *
     * @param  self::PASSED|self::REJECTED|self::LEFT  $outcome
     */
    public static function conclude(Team $team, User $target, string $outcome, ?User $endedBy = null, ?User $newLeader = null): void
    {
        DatabaseNotification::query()
            ->where('type', self::class)
            ->where('data->team_id', $team->id)
            ->where('data->target_id', $target->id)
            ->get()
            ->filter(fn (DatabaseNotification $row): bool => ! isset($row->data['outcome']))
            ->each(function (DatabaseNotification $row) use ($outcome, $endedBy, $newLeader): void {
                $row->forceFill([
                    'data' => array_filter([
                        ...$row->data,
                        'outcome' => $outcome,
                        'ended_by_name' => $endedBy?->name,
                        'new_leader_name' => $newLeader?->name,
                    ], fn (mixed $value): bool => $value !== null),
                    'read_at' => $endedBy !== null && (int) $row->notifiable_id === $endedBy->id ? $row->read_at : null,
                ])->save();
            });
    }
}
