<?php

namespace App\Actions\Student;

use App\Actions\Agreements\DraftAgreement;
use App\Actions\Messaging\SeatTeammatesInProjectChat;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Conversation;
use App\Notifications\Client\InvitationAccepted;
use App\Support\StudentTier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * The student's half of RespondToApplication.
 *
 * A client inviting a student has already said yes, so the invitation is
 * answered by the student rather than by the business that sent it. Accepting
 * has to land in exactly the same place as a client accepting an application —
 * same status, same tier cap (StudentTier), same drafted agreement — or an invited
 * student would reach the contract stage by a different route with different
 * rules.
 */
class RespondToInvitation
{
    /**
     * Create a new action instance.
     */
    public function __construct(
        private DraftAgreement $draftAgreement,
        private CloseOtherInvitations $closeOtherInvitations,
        private SeatTeammatesInProjectChat $seatTeammates,
    ) {}

    /**
     * Take the invitation up.
     */
    public function accept(Application $application): Application
    {
        /*
         * An invitation expires 72 hours after it was sent (spec 2026-12-06).
         * The scheduler marks it within the minute; one accepted inside that
         * minute is marked here, outside the transaction so the mark stays,
         * and refused all the same.
         */
        if ($application->hasLapsed()) {
            $application->update(['status' => ApplicationStatus::Expired]);

            throw ValidationException::withMessages([
                'application' => __('This invitation expired 72 hours after it was sent, so it can no longer be accepted.'),
            ]);
        }

        return DB::transaction(function () use ($application): Application {
            /*
             * An archived posting is not available for invitations (spec
             * 2026-12-04): one sent before the client archived it waits until
             * they unarchive it, rather than starting work on a posting that
             * is off the board.
             */
            if ($application->project->status === ProjectStatus::Archived) {
                throw ValidationException::withMessages([
                    'application' => __('The client has archived “:project”, so this invitation cannot be accepted while it is archived.', [
                        'project' => $application->project->title,
                    ]),
                ]);
            }

            /*
             * The same tier cap RespondToApplication enforces, asked from the
             * other side and under the same lock: a student at their limit of
             * active projects cannot take another on, however the offer
             * reached them (StudentTier).
             */
            StudentTier::lockFor($application->student);

            if (StudentTier::isAtCapacity($application->student)) {
                throw ValidationException::withMessages([
                    'application' => StudentTier::refusal($application->student),
                ]);
            }

            $application->update([
                'status' => ApplicationStatus::Accepted,
                /* The student decided it, so the student is the responder. */
                'responded_by' => $application->user_id,
                'responded_at' => now(),
            ]);

            Notification::send(
                $application->project->team->members,
                new InvitationAccepted($application),
            );

            /* Acceptance produces the contract, not the start of the work. */
            $this->draftAgreement->handle($application);

            /*
             * Both sides have now accepted each other, which is what opens
             * the thread for chat (Conversation::isOpenForChat). The invitation
             * normally opened it already; one sent before that, or a thread
             * that is gone, is made here so the chat is there to unlock.
             */
            Conversation::firstOrCreate([
                'project_id' => $application->project_id,
                'user_id' => $application->user_id,
            ]);

            /*
             * The student's own team joins the thread the invitation opened:
             * from here they all build this project together.
             */
            $this->seatTeammates->handle($application->student);

            /*
             * Once the student's slots are full, every other invitation is
             * closed, and the businesses that sent them are told rather than
             * left waiting.
             */
            $this->closeOtherInvitations->handle($application);

            return $application->refresh();
        });
    }

    /**
     * Turn the invitation down.
     *
     * Recorded as Withdrawn rather than Rejected: both are terminal, and
     * Rejected is the client's word for a decision they made. This one is the
     * student's.
     */
    public function decline(Application $application): Application
    {
        $application->update([
            'status' => ApplicationStatus::Withdrawn,
            'responded_by' => $application->user_id,
            'responded_at' => now(),
        ]);

        return $application->refresh();
    }
}
