<?php

namespace App\Actions\Client;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use App\Rules\UniquePostingTitle;
use Illuminate\Support\Facades\DB;

class DuplicateProject
{
    /**
     * Copy a posting into a fresh draft.
     *
     * Applications, attachments and the publication stamp are deliberately
     * left behind — only the brief itself is reusable.
     */
    public function handle(Project $project, User $author): Project
    {
        return DB::transaction(function () use ($project, $author) {
            $copy = $project->replicate([
                'slug', 'status', 'published_at', 'applications_open',
                'created_at', 'updated_at', 'deleted_at',
            ]);

            $copy->title = $this->freeTitle($project);
            $copy->slug = Project::generateUniqueSlug($copy->title);
            $copy->status = ProjectStatus::Draft;
            $copy->published_at = null;
            $copy->applications_open = true;
            $copy->created_by = $author->id;
            $copy->save();

            $copy->skills()->sync(
                $project->skills->mapWithKeys(fn ($skill) => [
                    $skill->id => ['is_required' => $skill->pivot->is_required],
                ])->all(),
            );

            return $copy->refresh();
        });
    }

    /**
     * "Title (copy)", or "(copy 2)", "(copy 3)"… when the team already has an
     * unfinished posting by that name, so a copy is never a duplicate the
     * posting form would refuse (App\Rules\UniquePostingTitle).
     */
    protected function freeTitle(Project $project): string
    {
        $taken = Project::query()
            ->forTeam($project->team)
            ->unfinished()
            ->pluck('title')
            ->map(fn (string $title): string => UniquePostingTitle::normalise($title));

        for ($copy = 1; ; $copy++) {
            $title = $copy === 1 ? "{$project->title} (copy)" : "{$project->title} (copy {$copy})";

            if (! $taken->contains(UniquePostingTitle::normalise($title))) {
                return $title;
            }
        }
    }
}
