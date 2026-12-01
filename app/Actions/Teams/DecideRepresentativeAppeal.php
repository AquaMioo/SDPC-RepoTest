<?php

namespace App\Actions\Teams;

use App\Actions\Agreements\SupersedeAgreement;
use App\Enums\AgreementStatus;
use App\Enums\AppealStatus;
use App\Models\Agreement;
use App\Models\RepresentativeAppeal;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\RepresentativeAppealDecided;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The client grants or rejects a team's appeal to replace its representative.
 *
 * Granting picks the replacement by the representative hierarchy
 * (ChooseTeamRepresentative: Project Manager, Programmer, Quality Assurance
 * Specialist, System Analyst, else the first invited), makes them the team's
 * leader and Project Manager (PassTeamLeadership::promote), and then follows
 * one of the two MoA scenarios of the spec of 2026-12-02:
 *
 * - before_signing — the MoA is not yet signed by both (Draft or Awaiting
 *   signatures). The new representative becomes the contract's student, so
 *   the MoA names them and they are the one who signs. If anybody had already
 *   signed this version, it is superseded instead (SupersedeAgreement::
 *   forNewRepresentative): the given signature stays on the version it was
 *   given for, and the next version names the new representative unsigned.
 *
 * - after_signing — the MoA is signed (Active). Nothing on it changes:
 *   student_id and the signatures stay the original representative's, as the
 *   historical record of who signed. agreements.representative_id records the
 *   current representative, who acts for the team from then on — future
 *   addenda (Addendum::studentRepresentative), extensions and contract
 *   requests.
 *
 * Rejecting changes nothing but the appeal. Either way the student side hears
 * the outcome.
 */
class DecideRepresentativeAppeal
{
    public function __construct(
        private readonly ChooseTeamRepresentative $chooseTeamRepresentative,
        private readonly PassTeamLeadership $passTeamLeadership,
        private readonly SupersedeAgreement $supersedeAgreement,
    ) {}

    /**
     * Grant the appeal and hand the representative role over.
     *
     * @return User The new representative.
     *
     * @throws ValidationException when the appeal or the project can no longer be decided
     */
    public function approve(RepresentativeAppeal $appeal, User $client): User
    {
        [$decided, $replacement] = DB::transaction(function () use ($appeal, $client): array {
            [$appeal, $agreement] = $this->lockOpen($appeal);

            $team = Team::query()->lockForUpdate()->find($agreement->student_team_id);

            $successor = $team === null
                ? null
                : $this->chooseTeamRepresentative->handle($team, [$agreement->currentRepresentativeId()]);

            if ($successor === null) {
                throw ValidationException::withMessages([
                    'appeal' => __('Nobody else is on the team to take over as its representative.'),
                ]);
            }

            $this->passTeamLeadership->promote($team, $successor);

            $replacement = User::query()->findOrFail($successor->user_id);

            $scenario = $agreement->status === AgreementStatus::Active
                ? RepresentativeAppeal::AFTER_SIGNING
                : RepresentativeAppeal::BEFORE_SIGNING;

            if ($scenario === RepresentativeAppeal::AFTER_SIGNING) {
                /* The signed MoA keeps its signer; the replacement represents the team from here on. */
                $agreement->update([
                    'representative_id' => $replacement->id === $agreement->student_id ? null : $replacement->id,
                ]);
            } elseif ($agreement->signatures()->exists()) {
                $this->supersedeAgreement->forNewRepresentative($agreement, $replacement);
            } else {
                $agreement->update(['student_id' => $replacement->id, 'representative_id' => null]);
            }

            $appeal->update([
                'status' => AppealStatus::Granted,
                'replacement_id' => $replacement->id,
                'decided_by' => $client->id,
                'decided_at' => now(),
                'scenario' => $scenario,
            ]);

            return [$appeal, $replacement];
        });

        $this->notifyStudentSide($decided);

        return $replacement;
    }

    /**
     * Reject the appeal: the representative stays as they are.
     *
     * @throws ValidationException when the appeal was already decided
     */
    public function reject(RepresentativeAppeal $appeal, User $client): void
    {
        $decided = DB::transaction(function () use ($appeal, $client): RepresentativeAppeal {
            [$appeal] = $this->lockOpen($appeal, requireOngoing: false);

            $appeal->update([
                'status' => AppealStatus::Denied,
                'decided_by' => $client->id,
                'decided_at' => now(),
            ]);

            return $appeal;
        });

        $this->notifyStudentSide($decided);
    }

    /**
     * Lock the appeal and its contract, refusing one that is no longer open.
     *
     * @return array{0: RepresentativeAppeal, 1: Agreement}
     */
    protected function lockOpen(RepresentativeAppeal $appeal, bool $requireOngoing = true): array
    {
        $appeal = RepresentativeAppeal::query()->lockForUpdate()->findOrFail($appeal->id);
        $agreement = Agreement::query()->lockForUpdate()->findOrFail($appeal->agreement_id);

        if ($appeal->status !== AppealStatus::Pending) {
            throw ValidationException::withMessages([
                'appeal' => __('This appeal has already been decided.'),
            ]);
        }

        if ($requireOngoing && ! in_array($agreement->status, [AgreementStatus::Draft, AgreementStatus::AwaitingSignatures, AgreementStatus::Active], true)) {
            throw ValidationException::withMessages([
                'appeal' => __('This project is no longer ongoing, so its representative cannot be replaced.'),
            ]);
        }

        return [$appeal, $agreement];
    }

    /**
     * Tell the team — the representative it was about included — after the commit.
     */
    protected function notifyStudentSide(RepresentativeAppeal $appeal): void
    {
        try {
            $appeal->load(['agreement.project.team.clientProfile', 'team', 'representative', 'replacement']);

            $current = $appeal->agreement->successor ?? $appeal->agreement;

            $recipients = $current->studentSide()
                ->merge(array_filter([$appeal->representative, $appeal->submitter]))
                ->unique('id')
                ->values();

            Notification::send($recipients, new RepresentativeAppealDecided($appeal));
        } catch (Throwable $exception) {
            Log::warning('A representative appeal was decided but the team could not be notified.', [
                'appeal_id' => $appeal->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
