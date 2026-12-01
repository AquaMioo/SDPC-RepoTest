<?php

namespace App\Models;

use App\Enums\AppealStatus;
use Database\Factories\RepresentativeAppealFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A student team's appeal to the client to replace its representative.
 *
 * Filed by a remaining member when the representative on a contract left,
 * abandoned the team or became unavailable while the project is ongoing
 * (App\Actions\Teams\FileRepresentativeAppeal). Nothing changes until the
 * client grants it (App\Actions\Teams\DecideRepresentativeAppeal), which
 * records who took over and which MoA rule applied.
 *
 * @property int $id
 * @property int $agreement_id
 * @property int $team_id
 * @property int|null $representative_id
 * @property int|null $submitted_by
 * @property string $reason
 * @property AppealStatus $status
 * @property int|null $replacement_id
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $scenario
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Agreement $agreement
 * @property-read Team $team
 * @property-read User|null $representative
 * @property-read User|null $submitter
 * @property-read User|null $replacement
 * @property-read User|null $decider
 */
#[Fillable([
    'agreement_id', 'team_id', 'representative_id', 'submitted_by', 'reason',
    'status', 'replacement_id', 'decided_by', 'decided_at', 'scenario',
])]
class RepresentativeAppeal extends Model
{
    /** @use HasFactory<RepresentativeAppealFactory> */
    use HasFactory;

    /**
     * The MoA was not fully signed: it was redrawn with the new representative.
     */
    public const BEFORE_SIGNING = 'before_signing';

    /**
     * The MoA was signed: it keeps its signer, the new representative handles what comes after.
     */
    public const AFTER_SIGNING = 'after_signing';

    /**
     * The longest reason a team may give.
     */
    public const MAX_REASON = 2000;

    /**
     * Get the contract the appeal is about.
     *
     * @return BelongsTo<Agreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    /**
     * Get the student team that appealed.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * Get the representative the team asked to replace.
     *
     * @return BelongsTo<User, $this>
     */
    public function representative(): BelongsTo
    {
        return $this->belongsTo(User::class, 'representative_id');
    }

    /**
     * Get the member who filed the appeal.
     *
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Get the member who took over, once the client granted it.
     *
     * @return BelongsTo<User, $this>
     */
    public function replacement(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replacement_id');
    }

    /**
     * Get the client who decided.
     *
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Scope to the appeals still waiting for the client.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->where('status', AppealStatus::Pending);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AppealStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
