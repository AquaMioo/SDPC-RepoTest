<?php

namespace App\Services\Recommendation;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Matching\MatchingEngine;
use App\Services\Matching\MatchResult;
use App\Services\Matching\ScopeProfile;
use App\Services\Matching\SkillInference;
use App\Support\StudentGroup;
use Illuminate\Support\Collection;

/**
 * Scores matches on the spot rather than reading stored rows.
 *
 * Computing per request is the right trade here: a client's recruit search
 * changes with every word they type, so a precomputed table could never answer
 * "who can build a POS" — it only knows about postings that already exist.
 *
 * Cheap enough to do inline: the work is set intersection over a page of
 * students, with no external call and nothing to keep warm.
 */
class ComputedRecommendationService implements RecommendationService, ScoresFreeText, ScoresProjectsForText
{
    public function __construct(
        protected MatchingEngine $engine,
        protected SkillInference $inference,
    ) {}

    /**
     * Score every student against a posting, keyed by student user id.
     *
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function scoresFor(Project $project): Collection
    {
        $scope = ScopeProfile::fromProject($project, $this->inference);

        if (! $scope->isMeaningful()) {
            return collect();
        }

        /* One candidate per Tier I team, judged on its Group Skills (spec 2026-12-06). */
        return StudentGroup::asCandidates(StudentProfile::query()->with('skills')->get())
            ->mapWithKeys(fn (StudentProfile $profile) => [
                $profile->user_id => $this->shape($this->engine->score($scope, $profile)),
            ]);
    }

    /**
     * Score every open posting against a student, keyed by project id.
     *
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function scoresForStudent(User $student): Collection
    {
        $profile = $student->studentProfile;

        if ($profile === null) {
            return collect();
        }

        $profile->loadMissing('skills');

        /*
         * A Tier I student is ranked as their team, on its Group Skills (spec
         * 2026-12-06). A copy, so the profile the page goes on to draw keeps
         * the student's own skills.
         */
        $group = StudentGroup::for($student);

        if ($group !== null) {
            $profile = (clone $profile)->representGroup($group);
        }

        return Project::query()
            ->where('status', ProjectStatus::Open)
            ->with('skills')
            ->get()
            ->mapWithKeys(function (Project $project) use ($profile) {
                $scope = ScopeProfile::fromProject($project, $this->inference);

                if (! $scope->isMeaningful()) {
                    return [];
                }

                return [$project->id => $this->shape($this->engine->score($scope, $profile))];
            });
    }

    /**
     * Score students against free text, e.g. "POS to my website system".
     *
     * The recruit search calls this: the client has not written a brief yet,
     * only described what they want built.
     *
     * @param  Collection<int, StudentProfile>  $students
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function scoresForSearch(string $query, Collection $students): Collection
    {
        $scope = ScopeProfile::fromSearch($query, $this->inference);

        if (! $scope->isMeaningful()) {
            return collect();
        }

        return $students->mapWithKeys(fn (StudentProfile $profile) => [
            $profile->user_id => $this->shape($this->engine->score($scope, $profile)),
        ]);
    }

    /**
     * Score open briefs against a described capstone, keyed by project id.
     *
     * Honest about what it can do. Stemming two sentences a student typed and
     * counting the overlap with each brief is a keyword search, not a reading
     * — so when the words are too thin to mean anything, this returns the
     * ranking against their saved profile instead of a page of zeroes.
     *
     * @return Collection<int, array{score: float, compatibility: int, reason: array<string, mixed>}>
     */
    public function projectScoresForText(string $title, string $description, User $student): Collection
    {
        $scope = ScopeProfile::fromSearch(trim($title.' '.$description), $this->inference);

        if (! $scope->isMeaningful()) {
            return $this->scoresForStudent($student);
        }

        return Project::query()
            ->where('status', ProjectStatus::Open)
            ->with('skills')
            ->get()
            ->mapWithKeys(function (Project $project) use ($scope): array {
                /*
                 * The capstone text describes the work, and the brief is the
                 * other description of work — so each posting is compared with
                 * the capstone itself. This used to score the capstone against
                 * the student's saved profile, the same number for every
                 * posting, so describing a capstone reordered nothing whenever
                 * the model was unavailable (testers, 2026-09-24).
                 */
                $brief = ScopeProfile::fromProject($project, $this->inference);

                return $brief->isMeaningful()
                    ? [$project->id => $this->shape($this->engine->compareScopes($scope, $brief))]
                    : [];
            });
    }

    /**
     * Real scoring is always available — it needs no model and no network.
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * Shape a result the way the recommendations table and screens expect.
     *
     * @return array{score: float, compatibility: int, reason: array<string, mixed>}
     */
    protected function shape(MatchResult $result): array
    {
        return [
            'score' => $result->score(),
            'compatibility' => $result->compatibility,
            'reason' => $result->toReason(),
        ];
    }
}
