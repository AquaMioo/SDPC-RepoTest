<?php

namespace App\Notifications\Teams;

use App\Models\TeamInvitation as TeamInvitationModel;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class TeamInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public TeamInvitationModel $invitation)
    {
        //
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        /*
         * An invitation is addressed to an email, not to an account — the
         * person may not have registered yet, in which case it goes out over
         * Notification::route('mail', ...) with nowhere to store a row. Only
         * a real account gets the bell as well.
         */
        return $notifiable instanceof User
            ? ['mail', 'database']
            : ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $team = $this->invitation->team;
        $inviter = $this->invitation->inviter;

        $message = (new MailMessage)
            ->subject(__("You've been invited to join :teamName", ['teamName' => $team->name]))
            ->line(__(':inviterName has invited you to join the :teamName team.', [
                'inviterName' => $inviter->name,
                'teamName' => $team->name,
            ]));

        if ($notifiable instanceof User && ! $notifiable->awaitsRegistration()) {
            return $message
                ->line(__('Log in and visit your dashboard to accept or decline this invitation.'))
                ->action(
                    __('Log in'),
                    route('login', ['invitation' => $this->invitation->code]),
                );
        }

        /*
         * Nobody has registered this address yet (Add Teammates, spec
         * 2026-12-04): the link goes to Sign Up, never to Log in, with this
         * school email already filled in. They type their own first and last
         * name and a password, and the invitation — team and role — is waiting
         * on their dashboard once the account exists.
         */
        return $message
            ->line(__('Create your SDPC student account to accept it. This school email is filled in for you: add your name and a password, then accept the invitation from your dashboard.'))
            ->action(__('Sign up to join'), $this->signUpUrl());
    }

    /**
     * The sign up link for this invitation, valid as long as the invitation is.
     *
     * Signed, because opening it stands in for the code a sign up would mail
     * to this address (RegistrationController::invitation): only this inbox
     * receives the signature. The invitation's own code alone is not proof —
     * the team's members see it on the Team page. Signed without the host so
     * a proxy in front of the site cannot invalidate it.
     */
    protected function signUpUrl(): string
    {
        return url(URL::temporarySignedRoute(
            'register.invitation',
            $this->invitation->expires_at ?? now()->addDays(3),
            ['invitation' => $this->invitation->code],
            absolute: false,
        ));
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'team.invitation',
            'invitation_id' => $this->invitation->id,
            'team_id' => $this->invitation->team_id,
            'team_name' => $this->invitation->team->name,
            'inviter_id' => $this->invitation->inviter->id,
            'inviter_name' => $this->invitation->inviter->name,
            'role' => $this->invitation->role->value,
        ];
    }
}
