<?php

namespace App\Actions\Client;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\User;
use App\Notifications\Client\InvitationCancelled;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A business takes back an invitation before the student answers it (spec 2026-12-06).
 *
 * Only a pending invitation with no agreement drafted from it can go: the row
 * is locked first, so a student accepting at the same moment either lands
 * first — and the client is told, in words, that it was accepted — or finds
 * it cancelled (RespondToInvitation::accept locks the same row).
 *
 * The row is kept, marked Cancelled, with the business member as the
 * responder. Cancelled is the one closed state that reopens: inviting the
 * student again, or the student applying, reuses this row (the table holds
 * one per student per posting). The thread the invitation opened is left as
 * it is; messaging rules already keep it read-only until both sides agree.
 */
class CancelInvitation
{
    /**
     * Cancel the invitation and tell the student.
     *
     * @throws ValidationException when it can no longer be cancelled
     */
    public function handle(Application $application, User $client): Application
    {
        $cancelled = DB::transaction(function () use ($application, $client): Application {
            $locked = Application::query()->lockForUpdate()->findOrFail($application->id);

            if (! $locked->canBeCancelled()) {
                throw ValidationException::withMessages([
                    'application' => $this->refusal($locked),
                ]);
            }

            $locked->update([
                'status' => ApplicationStatus::Cancelled,
                'responded_by' => $client->id,
                'responded_at' => now(),
            ]);

            return $locked;
        });

        $cancelled->student->notify(new InvitationCancelled($cancelled));

        return $cancelled;
    }

    /**
     * Why the invitation can no longer be cancelled, in the business's words.
     */
    protected function refusal(Application $application): string
    {
        $name = $application->student->name;

        if ($application->hasLapsed()) {
            return __('This invitation has already expired.');
        }

        return match ($application->status) {
            ApplicationStatus::Accepted => __(':name has already accepted this invitation, so it can no longer be cancelled. The agreement is waiting on the Agreement page.', ['name' => $name]),
            ApplicationStatus::Withdrawn => __(':name has already declined this invitation.', ['name' => $name]),
            ApplicationStatus::Expired => __('This invitation has already expired.'),
            ApplicationStatus::Cancelled => __('This invitation was already cancelled.'),
            default => __('This invitation can no longer be cancelled.'),
        };
    }
}
