<?php

namespace App\Models;

use App\Support\StudentGroup;
use Database\Factories\StudentProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Read-only from the Client Module's perspective — the recruit grid and the
 * student profile screen consume it, the Student Module owns writing it.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $headline
 * @property string|null $biography
 * @property string|null $location
 * @property string|null $barangay
 * @property string|null $photo_path
 * @property int|null $school_id
 * @property int|null $course_id
 * @property int|null $year_level
 * @property Carbon|null $education_started_on
 * @property string|null $education_note
 * @property string|null $github_url
 * @property string|null $portfolio_url
 * @property bool $is_available
 * @property int|null $weekly_hours
 * @property string|null $availability_note
 * @property int|null $response_time_hours
 * @property int|null $hourly_rate
 * @property string $rating_average
 * @property int $ratings_count
 * @property int $completed_projects_count
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 * @property-read School|null $school
 * @property-read Course|null $course
 * @property-read Collection<int, Skill> $skills
 * @property-read Collection<int, StudentPortfolioItem> $portfolioItems
 * @property-read Collection<int, StudentEducation> $educations
 * @property-read Collection<int, StudentLanguage> $languages
 */
#[Fillable([
    'user_id', 'headline', 'biography', 'location', 'barangay', 'photo_path', 'school_id',
    'course_id', 'year_level', 'education_started_on', 'education_note',
    'github_url', 'portfolio_url', 'is_available', 'weekly_hours',
    'availability_note', 'response_time_hours', 'hourly_rate',
    'rating_average', 'ratings_count', 'completed_projects_count',
])]
class StudentProfile extends Model
{
    /** @use HasFactory<StudentProfileFactory> */
    use HasFactory;

    /**
     * The Tier I group this profile stands for while it is being matched,
     * set by StudentGroup::asCandidates (spec 2026-12-06). Never saved.
     */
    protected ?StudentGroup $candidateGroup = null;

    /**
     * Stand for a Tier I group while being matched.
     *
     * The group's combined skills replace this student's own on the loaded
     * relation, so every scorer — the model and the keyword fallback alike —
     * judges the whole team without knowing groups exist. In memory only:
     * nothing that matches ever saves the profile.
     */
    public function representGroup(StudentGroup $group): static
    {
        $this->candidateGroup = $group;
        $this->setRelation('skills', $group->skills());

        return $this;
    }

    /**
     * The Tier I group this profile stands for while being matched, if any.
     */
    public function candidateGroup(): ?StudentGroup
    {
        return $this->candidateGroup;
    }

    /**
     * The location as a client reads it.
     *
     * Narrowest part first, the way an address is spoken: "Towerville, San
     * Jose Del Monte". Each piece is optional, so a profile carrying only one
     * of them still reads as a place rather than as a string with stray commas
     * in it.
     *
     * The barangay itself is no longer shown (2026-10-02) — it left the
     * profile screens — but a stored one still tells us the city, since every
     * barangay on the list is San Jose Del Monte's.
     */
    public function displayLocation(): ?string
    {
        $parts = array_filter([
            $this->location,
            $this->barangay === null ? null : 'San Jose Del Monte',
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * Whether the profile holds the two sections every student must fill in.
     *
     * The Description (the "About you" paragraphs) and at least one skill
     * (spec 2026-12-03). User::syncProfileCompletion() records the answer.
     */
    public function isComplete(): bool
    {
        return $this->hasDescription() && $this->skills()->exists();
    }

    /**
     * Whether the Description card has been written.
     */
    public function hasDescription(): bool
    {
        return trim((string) $this->biography) !== '';
    }

    /**
     * Get the student the profile describes.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the student's school.
     *
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /**
     * Get the student's course.
     *
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Get the skills the student claims.
     *
     * @return BelongsToMany<Skill, $this>
     */
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class)->withTimestamps();
    }

    /**
     * Get the work the student has already shipped, in their chosen order.
     *
     * @return HasMany<StudentPortfolioItem, $this>
     */
    public function portfolioItems(): HasMany
    {
        return $this->hasMany(StudentPortfolioItem::class)
            ->orderBy('position')
            ->orderByDesc('year');
    }

    /**
     * Get the schools the student went to, most recent first.
     *
     * Separate from school_id / course_id above, which stay because the client
     * recruit filters run through them. This is the list a reader sees.
     *
     * @return HasMany<StudentEducation, $this>
     */
    public function educations(): HasMany
    {
        return $this->hasMany(StudentEducation::class)
            ->orderByDesc('to_year')
            ->orderByDesc('from_year')
            ->orderByDesc('id');
    }

    /**
     * Get the languages the student can work in.
     *
     * @return HasMany<StudentLanguage, $this>
     */
    public function languages(): HasMany
    {
        return $this->hasMany(StudentLanguage::class)->orderBy('id');
    }

    /**
     * Scope the query to students open to new work.
     *
     * @param  Builder<$this>  $query
     */
    #[Scope]
    protected function available(Builder $query): void
    {
        $query->where('is_available', true);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_available' => 'boolean',
            'rating_average' => 'decimal:2',
            'education_started_on' => 'date',
        ];
    }
}
