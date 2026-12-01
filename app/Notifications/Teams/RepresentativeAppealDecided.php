<?php

namespace App\Notifications\Teams;

use App\Enums\AppealStatus;
use App\Models\RepresentativeAppeal;
use Illuminate\Notifications\Notification;

/**
 * The client answered a team's appeal to replace its representative.
 *
 * Sent to the student side of the contract — the team, the representative it
 * was about and whoever filed it — when the client grants or rejects it
 * (DecideRepresentativeAppeal). The bell row leads to the Team page, where
 * the appeal's status is shown.
 *
 * Bell only (database), and not ShouldQueue.
 */
class RepresentativeAppealDecided extends Notification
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
        $business = $agreement->project->team;

        return [
            'type' => 'team.representative_appeal_decided',
            'outcome' => $this->appeal->status === AppealStatus::Granted ? 'granted' : 'denied',
            'appeal_id' => $this->appeal->id,
            'agreement_id' => $agreement->id,
            'project_title' => $agreement->project->title,
            'business_name' => $business->clientProfile?->business_name ?? $business->name,
            'team_name' => $this->appeal->team->name,
            'representative_name' => $this->appeal->representative?->name,
            'new_representative_name' => $this->appeal->replacement?->name,
            'scenario' => $this->appeal->scenario,
        ];
    }
}
