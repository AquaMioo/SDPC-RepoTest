<?php

namespace App\Notifications\Client;

use App\Models\Application;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the student when a client takes back an invitation (spec 2026-12-06).
 *
 * The other half of ProjectInvitation: the student was told they were
 * invited, so they are told when that is no longer on offer, rather than
 * finding a dead Accept button.
 */
class InvitationCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public Application $application) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $project = $this->application->project;

        return (new MailMessage)
            ->subject(__('Your invitation to :project was cancelled', ['project' => $project->title]))
            ->line(__(':business cancelled their invitation to work on :project.', [
                'business' => $this->business(),
                'project' => $project->title,
            ]))
            ->line(__('It can no longer be accepted. You can still apply to the posting while it is open.'))
            ->action(__('Open your workflow'), route('student.workflow', [
                'current_team' => $notifiable->currentTeam->slug,
            ]));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'project.invitation_cancelled',
            'application_id' => $this->application->id,
            'project_id' => $this->application->project_id,
            'project_slug' => $this->application->project->slug,
            'project_title' => $this->application->project->title,
            'client_name' => $this->business(),
        ];
    }

    /**
     * What the client is called on screen.
     */
    protected function business(): string
    {
        $team = $this->application->project->team;

        return $team->clientProfile?->business_name ?? $team->name;
    }
}
