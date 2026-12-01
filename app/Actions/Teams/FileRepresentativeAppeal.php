<?php

namespace App\Actions\Teams;

use App\Enums\AgreementStatus;
use App\Enums\AppealStatus;
use App\Models\Agreement;
use App\Models\RepresentativeAppeal;
use App\Models\User;
use App\Notifications\Teams\RepresentativeAppealFiled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A remaining member asks the client to replace the team's representative.
 *
 * For a project still in hand (a contract being negotiated, awaiting
 * signatures or active) whose representative left, abandoned the team or
 * became unavailable. Any member of the team that builds it may file, except
 * the representative themselves, with a reason; one appeal per contract waits
 * at a time. Filing changes nothing — the client decides
 * (DecideRepresentativeAppeal), and the MoA's own clause on a "Change of
 * Contract Administrator / Team Representative" says the transfer takes effect
 * on the client's confirmation.
 *
 * Membership changes are frozen while a team is building (VoteToRemoveMember,
 * TeamPolicy::leave), so this is the one way the team's side of a running
 * contract changes hands; it is never blocked by that freeze.
 */
class FileRepresentativeAppeal
{
    /**
     * File the appeal and tell the client.
     *
     * @throws ValidationException when the member may not appeal for this contract
     */
    public function handle(Agreement $agreement, User $member, string $reason): RepresentativeAppeal
    {
        $appeal = DB::transaction(function () use ($agreement, $member, $reason): RepresentativeAppeal {
            /* Locked, so two members filing at once cannot both get past "one waiting at a time". */
            $agreement = Agreement::query()->lockForUpdate()->findOrFail($agreement->id);

            $refusal = $this->refusal($agreement, $member);

            if ($refusal !== null) {
                throw ValidationException::withMessages(['reason' => $refusal]);
            }

            return RepresentativeAppeal::query()->create([
                'agreement_id' => $agreement->id,
                'team_id' => $agreement->student_team_id,
                'representative_id' => $agreement->currentRepresentativeId(),
                'submitted_by' => $member->id,
                'reason' => $reason,
                'status' => AppealStatus::Pending,
            ]);
        });

        $this->notifyClient($appeal);

        return $appeal;
    }

    /**
     * Why the member may not appeal for this contract, or null when they may.
     */
    public function refusal(Agreement $agreement, User $member): ?string
    {
        if (! in_array($agreement->status, [AgreementStatus::Draft, AgreementStatus::AwaitingSignatures, AgreementStatus::Active], true)) {
            return __('Only a project that is still ongoing can have its representative replaced.');
        }

        if ($agreement->student_team_id === null || ! $member->teams()->whereKey($agreement->student_team_id)->exists()) {
            return __('Only a member of the team on this project can appeal to replace its representative.');
        }

        if ($member->id === $agreement->currentRepresentativeId()) {
            return __('You are the representative on this project. A remaining teammate appeals when the representative is unavailable.');
        }

        if ($agreement->representativeAppeals()->pending()->exists()) {
            return __('An appeal for this project is already waiting for the client.');
        }

        return null;
    }

    /**
     * Tell everyone on the business, after the commit; a failed note never undoes the appeal.
     */
    protected function notifyClient(RepresentativeAppeal $appeal): void
    {
        try {
            $appeal->load(['agreement.team.members', 'agreement.project', 'team', 'representative', 'submitter']);

            Notification::send($appeal->agreement->team->members, new RepresentativeAppealFiled($appeal));
        } catch (Throwable $exception) {
            Log::warning('A representative appeal was filed but the client could not be notified.', [
                'appeal_id' => $appeal->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
