<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Some accounts' unread-message counts have moved.
 *
 * Sent on each account's own private channel (App.Models.User.{id}, the one
 * the sign-in alert and the ringing phone already use), so the header's chat
 * badge updates on whatever screen the person is on — not only when the
 * thread is open. It carries no count and no text: each listener asks the
 * server for its own number (a partial reload of `unreadMessages`), because
 * what is unread differs for every person on the thread.
 *
 * Fired when a message arrives or is taken back (to the other participants),
 * and when a thread is read (to everyone sharing that side's read marker).
 * Always through App\Actions\Messaging\AnnounceUnreadChange, never directly.
 */
class UnreadMessagesChanged implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  list<int>  $userIds  The accounts whose badge should re-read its count.
     */
    public function __construct(public array $userIds) {}

    /**
     * Get the channels the event should broadcast on.
     *
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return array_map(
            fn (int $id): PrivateChannel => new PrivateChannel('App.Models.User.'.$id),
            $this->userIds,
        );
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'unread.changed';
    }

    /**
     * Nothing but the fact of the change; see the class docblock.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [];
    }
}
