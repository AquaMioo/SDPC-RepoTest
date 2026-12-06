<?php

namespace App\Models;

use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Notifications\Client\ApplicationReceived;
use Carbon\CarbonInterface;
use Database\Factories\ApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * @property int $id
 * @property int $project_id
 * @property int $user_id
 * @property ApplicationStatus $status
 * @property ApplicationSource $source
 * @property string|null $cover_letter
 * @property int|null $proposed_rate
 * @property int|null $responded_by
 * @property Carbon|null $responded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read User $student
 * @property-read User|null $responder
 * @property-read Agreement|null $agreement
 */
#[Fillable([
    'project_id', 'user_id', 'status', 'source', 'cover_letter',
    'proposed_rate', 'responded_by', 'responded_at',
])]
class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use HasFactory;

    /**
     * How long a client's invitation waits for its student before it expires
     * (spec 2026-12-06), counted from the moment it was sent.
     */
    public const INVITATION_LIFETIME_HOURS = 72;

    /**
     * Bootstrap the model and its traits.
     */
    protected static function boot(): void
    {
        parent::boot();

        /*
         * Announced here rather than from a controller so the client is told
         * regardless of which module created the row — the Student Module
         * writes these too when a student applies.
         */
        static::created(function (Application $application) {
            if ($application->source !== ApplicationSource::Applied) {
                return;
            }

            Notification::send(
                $application->project->team->members,
                new ApplicationReceived($application),
            );
        });
    }

    /**
     * Get the project applied to.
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
     * Get the student behind the application.
     *
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the client-side user who accepted or rejected the application.
     *
     * @return BelongsTo<User, $this>
     */
    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by');
    }

    /**
     * Determine if this one is the student's to decide.
     *
     * Whoever did not open the conversation is the one who answers it. A
     * student applying is asking the client to say yes; a client inviting is
     * asking the student. Both arrive as a Pending row, and the source is the
     * only thing that says which way round it is.
     */
    public function awaitsStudentDecision(): bool
    {
        return $this->source === ApplicationSource::Invited
            && $this->status->isActionable();
    }

    /**
     * Determine if this is an invitation still waiting on its student after
     * its INVITATION_LIFETIME_HOURS have run out.
     *
     * The scheduler (routes/console.php) marks these Expired every minute;
     * this catches one acted on inside that minute.
     */
    public function hasLapsed(): bool
    {
        return $this->awaitsStudentDecision()
            && $this->created_at !== null
            && $this->created_at->lte(self::invitationCutoff());
    }

    /**
     * Determine if the business can still take this invitation back.
     *
     * Only while the student has not answered it, it has not expired, and no
     * agreement has been drafted from it (spec 2026-12-06). Once the student
     * accepts, there is a contract to protect instead.
     */
    public function canBeCancelled(): bool
    {
        return $this->awaitsStudentDecision()
            && ! $this->hasLapsed()
            && $this->agreements()->doesntExist();
    }

    /**
     * Determine if this one is the client's to decide: a student applied and
     * the business has not accepted or rejected them yet.
     */
    public function awaitsClientDecision(): bool
    {
        return $this->source !== ApplicationSource::Invited
            && $this->status->isActionable();
    }

    /**
     * Get the contract this application produced.
     *
     * Drafted the moment the client accepts, which is why an accepted
     * application always has one and a pending application never does.
     *
     * The latest version, not the first: a change request supersedes the terms
     * by writing a new row, and every screen wants the one in force.
     *
     * @return HasOne<Agreement, $this>
     */
    public function agreement(): HasOne
    {
        return $this->hasOne(Agreement::class)->latestOfMany('version');
    }

    /**
     * The students building this project beside the one it was accepted for.
     *
     * The members of the team its agreement names as the team building it
     * (agreements.student_team_id), in the order they joined — before an
     * agreement exists, the student's own build team (User::buildTeam). None
     * for a Tier II student, who works alone (spec 2026-12-06), so a former
     * teammate is not on their build.
     *
     * @return EloquentCollection<int, User>
     */
    public function buildTeammates(): EloquentCollection
    {
        $agreement = $this->agreement;
        $team = $agreement !== null ? $agreement->studentTeam : $this->student?->buildTeam();

        if ($team === null) {
            return new EloquentCollection;
        }

        return $team->members()
            ->where('users.id', '!=', $this->user_id)
            ->orderBy('team_members.id')
            ->with('studentProfile')
            ->get();
    }

    /**
     * Get every version of the contract, oldest first.
     *
     * @return HasMany<Agreement, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(Agreement::class)->orderBy('version');
    }

    /**
     * Scope the query to applications in the given status.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function withStatus(Builder $query, ApplicationStatus $status): void
    {
        $query->where('status', $status);
    }

    /**
     * Scope the query to applications still awaiting a client decision.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function awaitingDecision(Builder $query): void
    {
        $query->whereIn('status', [
            ApplicationStatus::Pending->value,
            ApplicationStatus::Shortlisted->value,
        ]);
    }

    /**
     * Scope the query to invitations the given student has not answered yet.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function openInvitationsFor(Builder $query, User $student): void
    {
        $query->where('user_id', $student->id)
            ->where('source', ApplicationSource::Invited)
            ->awaitingDecision();
    }

    /**
     * Scope the query to invitations still waiting on their student and not
     * yet past their INVITATION_LIFETIME_HOURS.
     *
     * A posting holds one of these at a time (spec 2026-12-06).
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function pendingInvitations(Builder $query): void
    {
        $query->where('source', ApplicationSource::Invited)
            ->awaitingDecision()
            ->where('created_at', '>', self::invitationCutoff());
    }

    /**
     * Scope the query to invitations nobody answered within their
     * INVITATION_LIFETIME_HOURS, which are due to be marked Expired.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function lapsedInvitations(Builder $query): void
    {
        $query->where('source', ApplicationSource::Invited)
            ->awaitingDecision()
            ->where('created_at', '<=', self::invitationCutoff());
    }

    /**
     * The moment before which an unanswered invitation has expired.
     */
    protected static function invitationCutoff(): CarbonInterface
    {
        return now()->subHours(self::INVITATION_LIFETIME_HOURS);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ApplicationStatus::class,
            'source' => ApplicationSource::class,
            'responded_at' => 'datetime',
        ];
    }
}
