<?php

namespace App\Notifications\Teams;

use App\Models\Team;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * The member was voted off a team.
 *
 * Before this the removed student heard nothing: their next click on a page
 * of the old team hit EnsureTeamMembership and showed a raw 403. Now the
 * bell says so, an open page pops the message up at once (broadcast), and
 * EnsureTeamMembership reads this row to turn any later visit to the old
 * team into a redirect to the Team page with the same message.
 *
 * Not ShouldQueue, and the broadcast rides the sync connection, like
 * AccountAccessBlocked. Sent through VoteToRemoveMember, which catches a
 * broadcaster that is down so the removal itself never fails.
 */
class RemovedFromTeam extends Notification
{
    public function __construct(public Team $team) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /**
     * Get the broadcastable representation of the notification.
     */
    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return (new BroadcastMessage($this->toArray($notifiable)))->onConnection('sync');
    }

    /**
     * The name the browser listens for.
     */
    public function broadcastType(): string
    {
        return 'team.removed';
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'team.removed',
            'team_id' => $this->team->id,
            'team_name' => $this->team->name,
            'message' => self::message(),
        ];
    }

    /**
     * What the removed member is told, wherever they are told it.
     */
    public static function message(): string
    {
        return __('You have been removed from your team. You are no longer a member of this team.');
    }
}
