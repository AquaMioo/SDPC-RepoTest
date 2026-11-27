<?php

namespace App\Notifications\Teams;

use App\Models\Team;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "You have been added to a team" — the email a Batch Team Invite sends.
 *
 * Sent through the app's mailer (Brevo in production) after the batch has
 * committed, and never allowed to undo it: BatchAddTeamMembers catches and
 * logs a failed send. Not queued, because a student told to "log in with a
 * school email code" is waiting on it.
 */
class AddedToTeam extends Notification
{
    use Queueable;

    public function __construct(
        public Team $team,
        public User $projectManager,
        public bool $newAccount,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('You have been added to :team on SDPC', ['team' => $this->team->name]))
            ->line(__(':manager, the Project Manager of :team, added you to the team on SDPC.', [
                'manager' => $this->projectManager->name,
                'team' => $this->team->name,
            ]));

        return $this->newAccount
            ? $message
                ->line(__('An SDPC student account was created for this school email. No password is needed: on the login page choose "Log in with a school email code", and we will email you a code.'))
                ->action(__('Log in'), route('login'))
            : $message
                ->line(__('Log in as usual to see your team and its projects.'))
                ->action(__('Log in'), route('login'));
    }
}
