<?php

namespace App\Models;

use App\Enums\AgreementParty;
use App\Enums\AgreementStatus;
use App\Enums\AgreementTemplate;
use App\Enums\ContractRequestStatus;
use App\Enums\ContractRequestType;
use App\Enums\MemorandumSection;
use App\Enums\TaskStatus;
use Carbon\CarbonInterface;
use Database\Factories\AgreementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * The negotiated contract for one project and one student.
 *
 * Everything a posting stopped carrying — scope, money, dates — is agreed here
 * after acceptance and signed by both sides. Signing is what starts the work:
 * the project only moves into progress when the second signature lands, which
 * is the platform's reading of "the Terms and Agreements Form is displayed for
 * confirmation before collaboration begins".
 *
 * @property int $id
 * @property int $project_id
 * @property int $application_id
 * @property int $team_id
 * @property int $student_id
 * @property int|null $student_team_id The student team that built it: the signer's team when it was drafted.
 * @property int|null $representative_id Who represents the team now, after the client approved a replacement; null = the signer.
 * @property string $reference
 * @property int $version
 * @property AgreementTemplate $template
 * @property int $moa_revision Which revision of the SDPC memorandum's wording it reads (config agreements.sdpc_memorandum.revision).
 * @property AgreementStatus $status
 * @property string|null $scope_summary
 * @property list<string>|null $deliverables
 * @property string|null $intellectual_property_terms
 * @property string|null $confidentiality_terms
 * @property string|null $academic_terms
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property int $total_amount
 * @property Carbon|null $activated_at
 * @property Carbon|null $completed_at
 * @property int|null $superseded_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Project $project
 * @property-read Application $application
 * @property-read Team $team
 * @property-read User $student
 * @property-read Team|null $studentTeam
 * @property-read User|null $representative
 * @property-read Agreement|null $successor
 * @property-read Collection<int, AgreementMilestone> $milestones
 * @property-read Collection<int, AgreementSignature> $signatures
 * @property-read Collection<int, AgreementRequirement> $requirements
 * @property-read Collection<int, Transaction> $transactions
 */
#[Fillable([
    'project_id', 'application_id', 'team_id', 'student_id', 'student_team_id', 'representative_id', 'reference',
    'version', 'template', 'moa_revision', 'status', 'scope_summary', 'deliverables',
    'intellectual_property_terms', 'confidentiality_terms', 'academic_terms',
    'starts_on', 'ends_on', 'total_amount', 'activated_at', 'completed_at', 'superseded_by',
])]
class Agreement extends Model
{
    /** @use HasFactory<AgreementFactory> */
    use HasFactory, SoftDeletes;

    /**
     * New agreements are written as the school's Memorandum of Agreement.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'template' => 'memorandum',
    ];

    /**
     * Remember the team the signer builds with, when the caller did not say.
     *
     * The team at drafting time is the team that does the work: a team on a
     * build cannot be left, so it stays that team until the client completes
     * the project. Teammate access follows it (hasTeammate), never the
     * signer's current team, or a student's next team would inherit every
     * contract they had before.
     */
    protected static function booted(): void
    {
        static::creating(function (Agreement $agreement): void {
            if ($agreement->student_team_id === null && $agreement->student_id !== null) {
                /* None for a Tier II signer, who works alone (User::buildTeam, spec 2026-12-06). */
                $agreement->student_team_id = User::query()->find($agreement->student_id)?->buildTeam()?->id;
            }
        });
    }

    /**
     * Get the project the agreement covers.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        /*
         * Deleted postings included: a posting is soft-deleted (by its client,
         * or removed by an administrator) while this row still points at it,
         * and every screen that read its title answered 500 (demo, 2026-11-07).
         * A query that means "a live posting" says ->withoutTrashed() itself.
         */
        return $this->belongsTo(Project::class)->withTrashed();
    }

    /**
     * Get the accepted application that produced this agreement.
     *
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * Get the business on the client side.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the student on the other side.
     *
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        /* Named for the role it plays, so the column has to be spelled out. */
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * Get the student team that built it: the signer's team when it was drafted.
     *
     * @return BelongsTo<Team, $this>
     */
    public function studentTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'student_team_id');
    }

    /**
     * Get the replacement representative the client approved, if there is one.
     *
     * Only ever set on a signed contract (RepresentativeAppeal scenario
     * after_signing): the MoA keeps its signer in student_id, and this is who
     * acts for the team from then on. Use currentRepresentative() to read it.
     *
     * @return BelongsTo<User, $this>
     */
    public function representative(): BelongsTo
    {
        return $this->belongsTo(User::class, 'representative_id');
    }

    /**
     * Get the appeals to replace the team's representative on this contract, newest first.
     *
     * @return HasMany<RepresentativeAppeal, $this>
     */
    public function representativeAppeals(): HasMany
    {
        return $this->hasMany(RepresentativeAppeal::class)->latest('id');
    }

    /**
     * Get the student who represents the team now.
     *
     * The original signer until the client approves a replacement on a signed
     * contract; the replacement after that. Before signing, a replacement
     * becomes the contract's student outright, so this is the student again.
     * The student side acts through this person — signing addenda, answering
     * termination requests, denying — while the signed MoA keeps its signer.
     */
    public function currentRepresentative(): User
    {
        return $this->representative ?? $this->student;
    }

    /**
     * The id of the student who represents the team now.
     */
    public function currentRepresentativeId(): int
    {
        return $this->representative_id ?? $this->student_id;
    }

    /**
     * Whether a replacement now represents the team instead of the signer.
     */
    public function hasReplacementRepresentative(): bool
    {
        return $this->representative_id !== null && $this->representative_id !== $this->student_id;
    }

    /**
     * Whether the user is on the team that built this contract, and may read it as a teammate.
     *
     * A member of the build team (student_team_id) — but for a completed
     * contract only somebody who was on that team by the day it was
     * completed. A student who joins afterwards, or a team the signer moves
     * to later, gets none of the work done before them: the contract, its MoA
     * and its addenda stay with the people who did it.
     */
    public function hasTeammate(User $user): bool
    {
        if ($this->student_team_id === null) {
            return false;
        }

        $joinedAt = Membership::query()
            ->where('team_id', $this->student_team_id)
            ->where('user_id', $user->id)
            ->first(['id', 'created_at']);

        if ($joinedAt === null) {
            return false;
        }

        return $this->status !== AgreementStatus::Completed
            || $this->completed_at === null
            || $joinedAt->created_at === null
            || $joinedAt->created_at->lte($this->completed_at);
    }

    /**
     * Scope to the contracts the user may read as a teammate: hasTeammate(), in one query.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function sharedWithTeammate(Builder $query, User $user): void
    {
        $query->whereExists(fn ($membership) => $membership
            ->selectRaw('1')
            ->from('team_members')
            ->whereColumn('team_members.team_id', $query->qualifyColumn('student_team_id'))
            ->where('team_members.user_id', $user->id)
            ->where(fn ($joined) => $joined
                ->where($query->qualifyColumn('status'), '!=', AgreementStatus::Completed->value)
                ->orWhereNull($query->qualifyColumn('completed_at'))
                ->orWhereNull('team_members.created_at')
                ->orWhereColumn('team_members.created_at', '<=', $query->qualifyColumn('completed_at'))));
    }

    /**
     * Get the version that replaced this one, if a change request was accepted.
     *
     * @return BelongsTo<Agreement, $this>
     */
    public function successor(): BelongsTo
    {
        return $this->belongsTo(Agreement::class, 'superseded_by');
    }

    /**
     * Get the agreed pieces of work, in the order they were agreed.
     *
     * @return HasMany<AgreementMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(AgreementMilestone::class)->orderBy('position');
    }

    /**
     * Get the signatures on the contract log.
     *
     * @return HasMany<AgreementSignature, $this>
     */
    public function signatures(): HasMany
    {
        return $this->hasMany(AgreementSignature::class);
    }

    /**
     * Get what either side added to the memorandum, Section VII included.
     *
     * @return HasMany<AgreementRequirement, $this>
     */
    public function requirements(): HasMany
    {
        return $this->hasMany(AgreementRequirement::class)->orderBy('id');
    }

    /**
     * Get the Section VII services: each an Objective (title) and a Scope
     * (body). They never become phases; when the agreement starts, each
     * objective is a task in the Objective phase and each scope a task in the
     * Scope phase (SeedServiceTasks).
     *
     * @return HasMany<AgreementRequirement, $this>
     */
    public function services(): HasMany
    {
        return $this->requirements()->where('section', MemorandumSection::Services);
    }

    /**
     * Get the Payment & Project Extension Addenda on this agreement, oldest first.
     *
     * @return HasMany<Addendum, $this>
     */
    public function addenda(): HasMany
    {
        return $this->hasMany(Addendum::class)->orderBy('sequence');
    }

    /**
     * Get the denials and termination requests asked of this agreement, newest first.
     *
     * @return MorphMany<ContractRequest, $this>
     */
    public function contractRequests(): MorphMany
    {
        return $this->morphMany(ContractRequest::class, 'subject')->latest('id');
    }

    /**
     * Whether a project extension on this agreement was denied (owner,
     * 2026-10-18). A denial is final, so the project cannot be extended again.
     * Accepted counts too: that is how a denial was carried out before denials
     * became final.
     */
    public function hasDeniedExtension(): bool
    {
        return $this->addenda()
            ->whereHas('contractRequests', fn (Builder $query) => $query
                ->where('type', ContractRequestType::Denial)
                ->whereIn('status', [ContractRequestStatus::Denied, ContractRequestStatus::Accepted]))
            ->exists();
    }

    /**
     * Get the money recorded against this agreement.
     *
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Determine if the given party has signed.
     */
    public function isSignedBy(AgreementParty $party): bool
    {
        return $this->signatures->contains(
            fn (AgreementSignature $signature): bool => $signature->party === $party,
        );
    }

    /**
     * Determine if both sides have signed.
     */
    public function isFullySigned(): bool
    {
        return $this->isSignedBy(AgreementParty::Client)
            && $this->isSignedBy(AgreementParty::Student);
    }

    /**
     * Get how far the agreed work has moved, as a percentage.
     *
     * Granular Task Completion: the tasks the client has verified over every
     * task in every phase but Turnover. Nothing a student types in, and
     * nothing a status merely claims — a task checked off by the student but
     * not yet verified counts for nothing here, because only the client can
     * say it is done.
     *
     * Turnover is left out of the figure entirely: the percentage measures
     * the agreed services (the Section VII objectives), and handing the
     * finished work over is not a share of building it.
     *
     * No tasks is 0%, not a division by zero: a checklist nobody has written
     * yet has nothing done on it.
     *
     * Every caller that reports progress — both dashboards, the agreement
     * screen, the messaging panel — goes through here or through
     * SummariseProgress, which counts the same way, so no two screens can
     * disagree about the figure.
     */
    public function progress(): int
    {
        $total = $this->taskCount();

        return $total === 0
            ? 0
            : (int) round($this->verifiedTaskCount() / $total * 100);
    }

    /**
     * Count the tasks progress is measured over: every phase but Turnover.
     */
    public function taskCount(): int
    {
        return $this->progressPhases()->sum(fn (AgreementMilestone $milestone): int => $milestone->tasks->count());
    }

    /**
     * Count the tasks the client has verified, outside Turnover.
     */
    public function verifiedTaskCount(): int
    {
        return $this->progressPhases()->sum(fn (AgreementMilestone $milestone): int => $milestone->tasks
            ->filter(fn (AgreementTask $task): bool => $task->status === TaskStatus::Verified)
            ->count());
    }

    /**
     * Get the phases progress is measured over: all of them but Turnover.
     *
     * @return Collection<int, AgreementMilestone>
     */
    public function progressPhases(): Collection
    {
        $this->loadMissing('milestones.tasks');

        $turnover = $this->turnoverPhase();

        return $this->milestones
            ->reject(fn (AgreementMilestone $milestone): bool => $turnover !== null && $milestone->is($turnover))
            ->values();
    }

    /**
     * Recalculate the denormalised total from the milestones.
     */
    public function syncTotalAmount(): void
    {
        $this->forceFill([
            'total_amount' => (int) $this->milestones()->sum('amount'),
        ])->save();
    }

    /**
     * Get the Turnover phase: the last one, whatever the client named it.
     *
     * Read from the loaded phases when they are there, so the screen can ask
     * per task without a query each.
     */
    public function turnoverPhase(): ?AgreementMilestone
    {
        return $this->milestones->sortBy('position')->last();
    }

    /**
     * Get the final deadline: the end of the Turnover phase.
     *
     * The working schedule's date, which only moves with the client's
     * approval. Every task deadline must fall on or before it, and it is the
     * day the project is due to end.
     */
    public function finalDeadline(): ?CarbonInterface
    {
        return $this->turnoverPhase()?->scheduledEndsOn();
    }

    /**
     * Get every ask to move one of this agreement's deadlines, newest first.
     *
     * @return HasMany<DeadlineChangeRequest, $this>
     */
    public function deadlineRequests(): HasMany
    {
        return $this->hasMany(DeadlineChangeRequest::class)->latest('id');
    }

    /**
     * Get the students working on this build: the signer, the current
     * representative and the team that builds it.
     *
     * The build team (student_team_id), not whatever team the signer is on
     * today, so a team the signer joins later hears nothing about this one.
     *
     * @return Collection<int, User>
     */
    public function studentSide(): Collection
    {
        return User::query()
            ->whereKey(array_values(array_unique([$this->student_id, $this->currentRepresentativeId()])))
            ->when($this->student_team_id !== null, fn ($query) => $query->orWhereIn('id', Membership::query()
                ->select('user_id')
                ->where('team_id', $this->student_team_id)))
            ->get();
    }

    /**
     * Scope to the agreements that govern work in flight.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', AgreementStatus::Active);
    }

    /**
     * Scope to the agreements whose project the client completed.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function completed(Builder $query): void
    {
        $query->where('status', AgreementStatus::Completed);
    }

    /**
     * Scope to the agreements neither side has walked away from.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query->whereIn('status', [
            AgreementStatus::Draft,
            AgreementStatus::AwaitingSignatures,
            AgreementStatus::Active,
        ]);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AgreementStatus::class,
            'template' => AgreementTemplate::class,
            'moa_revision' => 'integer',
            'deliverables' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'activated_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
