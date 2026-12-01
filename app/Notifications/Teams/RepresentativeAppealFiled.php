<?php

namespace App\Notifications\Teams;

use App\Models\RepresentativeAppeal;
use Illuminate\Notifications\Notification;

/**
 * A student team asked the client to replace its representative.
 *
 * Sent to everyone on the business when a remaining member files the appeal
 * (FileRepresentativeAppeal). The bell row leads to the client's Team page,
 * where the appeal is reviewed and approved or rejected.
 *
 * Bell only (database), and not ShouldQueue: the team is waiting on the
 * client's answer.
 */
class RepresentativeAppealFiled extends Notification
{
    public function __construct(public RepresentativeAppeal $appeal) {}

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
        $agreement = $this->appeal->agreement;

        return [
            'type' => 'team.representative_appeal',
            'appeal_id' => $this->appeal->id,
            'agreement_id' => $agreement->id,
            'agreement_reference' => $agreement->reference,
            'project_title' => $agreement->project->title,
            'team_name' => $this->appeal->team->name,
            'representative_name' => $this->appeal->representative?->name,
            /* Read by PresentNotification as the row's sender and avatar. */
            'sender_id' => $this->appeal->submitted_by,
            'sender_name' => $this->appeal->submitter?->name,
        ];
    }
}
