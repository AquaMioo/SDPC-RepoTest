<?php

namespace App\Actions\Student;

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Notifications\Client\InvitationClosed;
use App\Support\StudentTier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Close a student's other invitations once their project slots are full.
 *
 * A student takes on as many projects as their tier allows (StudentTier: one
 * for Tier I, three for Tier II), so the moment the last slot is filled — by
 * the student accepting an invitation, or by a client accepting their
 * application — every other invitation still open can no longer be taken up.
 * A Tier II student with a slot left keeps theirs. Leaving them open had those clients waiting on
 * an answer that could not come. They are closed here, and each business that
 * sent one is told by email and in the bell.
 *
 * Closed as Withdrawn with the student as the responder: taking another offer
 * is the student's decision, the same word RespondToInvitation::decline uses.
 */
class CloseOtherInvitations
{
    /**
     * Close the invitations and tell the businesses that sent them.
     *
     * @return int how many invitations were closed
     */
    public function handle(Application $taken): int
    {
        $student = $taken->student;

        if (! StudentTier::isAtCapacity($student)) {
            return 0;
        }

        $others = Application::query()
            ->openInvitationsFor($student)
            ->whereKeyNot($taken->id)
            ->with('project.team.members')
            ->get();

        foreach ($others as $invitation) {
            $invitation->update([
                'status' => ApplicationStatus::Withdrawn,
                'responded_by' => $student->id,
                'responded_at' => now(),
            ]);

            /*
             * One business at a time, and never allowed to fail the
             * acceptance: the student is already taken on, and a mail server
             * being down must not undo that.
             */
            try {
                Notification::send(
                    $invitation->project->team->members,
                    new InvitationClosed($invitation, $taken),
                );
            } catch (Throwable $exception) {
                Log::warning('An invitation was closed but its business could not be told.', [
                    'application_id' => $invitation->id,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return $others->count();
    }
}
