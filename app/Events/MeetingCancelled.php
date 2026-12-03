<?php

namespace App\Events;

use App\Models\Meeting;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Somebody called off a booked call (owner, 2026-12-03).
 *
 * Rides the conversation's own private channel like MeetingScheduled. The
 * thread shows it as a notice for three seconds and re-reads its meeting
 * list; nothing about it is written to the conversation's messages.
 */
class MeetingCancelled implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public readonly Meeting $meeting) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('conversations.'.$this->meeting->conversation_id)];
    }

    public function broadcastAs(): string
    {
        return 'meeting.cancelled';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->meeting->id,
            'conversationId' => $this->meeting->conversation_id,
            'scheduledAt' => $this->meeting->scheduled_at?->toIso8601String(),
            'cancelledById' => $this->meeting->cancelled_by,
            'cancelledByName' => $this->meeting->canceller?->name,
        ];
    }
}
