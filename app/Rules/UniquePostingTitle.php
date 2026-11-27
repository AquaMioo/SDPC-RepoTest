<?php

namespace App\Rules;

use App\Models\Project;
use App\Models\Team;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * No second posting with the same title while the first is still running.
 *
 * Clients may post as many projects as they like (ProjectPolicy::create), so
 * the one thing that keeps a business from listing the same job twice is this:
 * a title, compared trimmed, with runs of spaces collapsed and ignoring case,
 * must not match one of the team's unfinished postings — a draft, one waiting
 * on review, one open, or one in progress. A same title + description is a
 * same title, so it is caught too.
 *
 * Completed, closed, archived or removed postings do not count, so a finished
 * job can be posted again. On edit the posting itself is left out, so saving
 * it unchanged is never a duplicate of itself.
 */
class UniquePostingTitle implements ValidationRule
{
    public function __construct(
        protected ?Team $team,
        protected ?int $ignoreProjectId = null,
    ) {}

    /**
     * Normalise a title the way the comparison sees it.
     */
    public static function normalise(string $title): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $title)));
    }

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->team === null) {
            return;
        }

        $wanted = self::normalise($value);

        $duplicate = Project::query()
            ->forTeam($this->team)
            ->unfinished()
            ->when($this->ignoreProjectId !== null, fn ($query) => $query->whereKeyNot($this->ignoreProjectId))
            ->get(['id', 'title', 'status'])
            ->first(fn (Project $project): bool => self::normalise($project->title) === $wanted);

        if ($duplicate !== null) {
            $fail(__('You already have a posting called “:title” that is :status. Give this one a different title, or edit that posting instead.', [
                'title' => $duplicate->title,
                'status' => mb_strtolower($duplicate->status->label()),
            ]));
        }
    }
}
