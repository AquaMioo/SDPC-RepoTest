<?php

namespace App\Actions\Teams;

use App\Enums\AgreementStatus;
use App\Enums\AppealStatus;
use App\Models\Agreement;
use App\Models\Membership;
use App\Models\RepresentativeAppeal;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What the Team page shows about representative appeals.
 *
 * A student sees their team's ongoing projects: who represents the team on
 * each, whether they may appeal to replace that person, who would take over,
 * and every appeal filed with its status. A client sees the appeals made to
 * their business, with Approve and Reject while one is waiting.
 */
class PresentRepresentativeAppeals
{
    public function __construct(
        private readonly FileRepresentativeAppeal $fileRepresentativeAppeal,
        private readonly ChooseTeamRepresentative $chooseTeamRepresentative,
    ) {}

    /**
     * The student team's ongoing projects, for the Team page's representative panel.
     *
     * @return list<array<string, mixed>>
     */
    public function forStudentTeam(User $viewer, Team $team): array
    {
        return Agreement::query()
            ->where('student_team_id', $team->id)
            ->whereIn('status', [AgreementStatus::Draft, AgreementStatus::AwaitingSignatures, AgreementStatus::Active])
            ->with(['project.team.clientProfile', 'student', 'representative'])
            ->latest('id')
            ->get()
            ->map(function (Agreement $agreement) use ($viewer, $team): array {
                $representative = $agreement->currentRepresentative();
                $refusal = $this->fileRepresentativeAppeal->refusal($agreement, $viewer);

                return [
                    'agreementId' => $agreement->id,
                    'reference' => $agreement->reference,
                    'projectTitle' => $agreement->project->title,
                    'business' => $agreement->project->team->clientProfile?->business_name ?? $agreement->project->team->name,
                    'isSigned' => $agreement->status === AgreementStatus::Active,
                    'representativeName' => $representative->name,
                    /* Shown when a replacement represents the team but the signed MoA keeps the original signer. */
                    'signedByName' => $agreement->hasReplacementRepresentative() ? $agreement->student->name : null,
                    'viewerIsRepresentative' => $representative->is($viewer),
                    'canAppeal' => $refusal === null,
                    'appealBlockedBecause' => $refusal,
                    'candidate' => $this->candidate($team, $agreement),
                    'appeals' => $this->appealsFor($agreement),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The appeals made to the client's business, waiting ones first.
     *
     * @return list<array<string, mixed>>
     */
    public function forClient(User $client): array
    {
        return RepresentativeAppeal::query()
            ->whereHas('agreement', fn ($agreement) => $agreement->whereIn('team_id', $client->teams()->select('teams.id')))
            ->with(['agreement.project', 'agreement.student', 'agreement.representative', 'agreement.team', 'team', 'representative', 'submitter', 'replacement', 'decider'])
            ->orderByRaw('case when status = ? then 0 else 1 end', [AppealStatus::Pending->value])
            ->latest('id')
            ->take(20)
            ->get()
            ->map(function (RepresentativeAppeal $appeal) use ($client): array {
                $isPending = $appeal->status === AppealStatus::Pending;

                return [
                    ...$this->present($appeal),
                    'teamName' => $appeal->team->name,
                    'projectTitle' => $appeal->agreement->project->title,
                    'reference' => $appeal->agreement->reference,
                    'isSigned' => $appeal->agreement->status === AgreementStatus::Active,
                    'candidate' => $isPending ? $this->candidate($appeal->team, $appeal->agreement) : null,
                    'canDecide' => $isPending && Gate::forUser($client)->allows('decideRepresentativeAppeal', $appeal->agreement),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Every appeal the team filed about this project, newest first.
     *
     * By project, so an appeal granted before signing — which redrew the
     * MoA as a new version — still shows beside the version it produced.
     *
     * @return list<array<string, mixed>>
     */
    protected function appealsFor(Agreement $agreement): array
    {
        return RepresentativeAppeal::query()
            ->where('team_id', $agreement->student_team_id)
            ->whereHas('agreement', fn ($query) => $query->where('project_id', $agreement->project_id))
            ->with(['representative', 'submitter', 'replacement', 'decider'])
            ->latest('id')
            ->get()
            ->map(fn (RepresentativeAppeal $appeal): array => $this->present($appeal))
            ->values()
            ->all();
    }

    /**
     * Who would take over if the client approved now, by the representative hierarchy.
     *
     * @return array{name: string, role: string}|null
     */
    protected function candidate(Team $team, Agreement $agreement): ?array
    {
        $membership = $this->chooseTeamRepresentative->handle($team, [$agreement->currentRepresentativeId()]);

        if (! $membership instanceof Membership) {
            return null;
        }

        return [
            'name' => $membership->user->name,
            'role' => $membership->jobTitle(),
        ];
    }

    /**
     * One appeal, as both sides read it.
     *
     * @return array<string, mixed>
     */
    protected function present(RepresentativeAppeal $appeal): array
    {
        return [
            'id' => $appeal->id,
            'status' => $appeal->status->value,
            'statusLabel' => match ($appeal->status) {
                AppealStatus::Pending => __('Waiting for the client'),
                AppealStatus::Granted => __('Approved'),
                AppealStatus::Denied => __('Rejected'),
            },
            'reason' => $appeal->reason,
            'representativeName' => $appeal->representative?->name ?? __('A former member'),
            'submittedBy' => $appeal->submitter?->name ?? __('A former member'),
            'submittedOn' => $appeal->created_at?->format('M j, Y'),
            'decidedOn' => $appeal->decided_at?->format('M j, Y'),
            'decidedBy' => $appeal->decider?->name,
            'replacementName' => $appeal->replacement?->name,
            'scenario' => $appeal->scenario,
        ];
    }
}
