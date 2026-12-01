<?php

namespace App\Notifications\Messaging;

use App\Models\Meeting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification;

/**
 * A participant moved a scheduled call to a new time.
 *
 * Sent to everyone else in the thread when MeetingController::reschedule
 * saves the new time. The bell row leads to the conversation, where the
 * meeting now shows the new time.
 *
 * Bell only (database), and not ShouldQueue: a moved meeting is only useful
 * news before it starts.
 */
class MeetingRescheduled extends Notification
{
    public function __construct(
        public Meeting $meeting,
        public User $movedBy,
        public ?CarbonInterface $previousAt,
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
            'type' => 'meeting.rescheduled',
            'meeting_id' => $this->meeting->id,
            'conversation_id' => $this->meeting->conversation_id,
            'project_title' => $this->meeting->conversation->project->title,
            'scheduled_at' => $this->meeting->scheduled_at?->toIso8601String(),
            'previous_at' => $this->previousAt?->toIso8601String(),
            /* Read by PresentNotification as the row's sender and avatar. */
            'sender_id' => $this->movedBy->id,
            'sender_name' => $this->movedBy->name,
        ];
    }
}
