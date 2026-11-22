<?php

namespace Tests\Feature\Matching;

use App\Models\Project;
use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Recommendation\RecommendationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A match percentage is about the profile as it is saved now.
 *
 * A student who removed every skill kept the 85% the model had given the
 * profile they used to have: the judgement was cached under the posting alone,
 * and saving only skills syncs a pivot without touching the profile's
 * timestamp. Every test here saves skills the way the profile screen does and
 * checks what gets scored afterwards.
 *
 * @see .ai/rules/matching.md for why every scored field is pinned
 */
class RecommendationFreshnessTest extends TestCase
{
    use RefreshDatabase;

    /* ---------------------------------------------------------------------
     | The model (the driver every site runs)
     * ------------------------------------------------------------------ */

    public function test_a_student_who_removes_every_skill_is_not_shown_the_old_score(): void
    {
        $this->useGemini();
        [$client, $project, $student] = $this->postingAndStudent(['Laravel', 'MySQL']);

        Http::fake(['*' => Http::sequence()
            ->push($this->reply($student, 85))
            ->push($this->reply($student, 12))]);

        $this->assertRecommended($client, $project, $student, 85);

        $this->saveSkills($student, []);

        /* Revisiting the posting asks again about the profile as it is now. */
        $this->assertRecommended($client, $project, $student, 12);
        Http::assertSentCount(2);
        $this->assertSame([], $this->candidateSkillsSent());
    }

    public function test_an_unchanged_profile_is_still_answered_from_the_cache(): void
    {
        $this->useGemini();
        [$client, $project, $student] = $this->postingAndStudent(['Laravel', 'MySQL']);

        Http::fake(['*' => Http::response($this->reply($student, 85))]);

        $this->assertRecommended($client, $project, $student, 85);
        $this->assertRecommended($client, $project, $student, 85);

        /* Nothing changed, so nothing is re-asked: the free quota is shared by both sites. */
        Http::assertSentCount(1);
    }

    public function test_an_added_skill_is_put_to_the_model(): void
    {
        $this->useGemini();
        [, $project, $student] = $this->postingAndStudent(['Laravel']);

        Http::fake(['*' => Http::sequence()
            ->push($this->reply($student, 50))
            ->push($this->reply($student, 90))]);

        $service = $this->app->make(RecommendationService::class);
        $this->assertSame(50, $service->scoresFor($project)[$student->id]['compatibility']);

        $this->saveSkills($student, ['Laravel', 'MySQL']);

        $this->assertSame(90, $service->scoresFor($project->fresh())[$student->id]['compatibility']);
        $this->assertSame(['Laravel', 'MySQL'], $this->candidateSkillsSent());
    }

    public function test_a_changed_skill_is_put_to_the_model(): void
    {
        $this->useGemini();
        [, $project, $student] = $this->postingAndStudent(['Laravel', 'MySQL']);

        Http::fake(['*' => Http::sequence()
            ->push($this->reply($student, 90))
            ->push($this->reply($student, 45))]);

        $service = $this->app->make(RecommendationService::class);
        $this->assertSame(90, $service->scoresFor($project)[$student->id]['compatibility']);

        $this->saveSkills($student, ['Laravel', 'Flutter']);

        $this->assertSame(45, $service->scoresFor($project->fresh())[$student->id]['compatibility']);
        $this->assertSame(['Flutter', 'Laravel'], $this->candidateSkillsSent());
    }

    public function test_the_board_asks_again_after_the_student_saves_new_skills(): void
    {
        $this->useGemini();
        [, $project, $student] = $this->postingAndStudent(['Laravel', 'MySQL']);

        Http::fake(['*' => Http::sequence()
            ->push($this->briefReply($project, 85))
            ->push($this->briefReply($project, 12))]);

        $service = $this->app->make(RecommendationService::class);
        $this->assertSame(85, $service->scoresForStudent($student->fresh())[$project->id]['compatibility']);

        /* Only the pivot changes here — the profile's updated_at does not. */
        $this->saveSkills($student, []);

        $this->assertSame(12, $service->scoresForStudent($student->fresh())[$project->id]['compatibility']);
        Http::assertSentCount(2);
    }

    public function test_the_model_is_shown_the_skills_the_posting_requires(): void
    {
        $this->useGemini();
        [, $project, $student] = $this->postingAndStudent(['Laravel']);

        Http::fake(['*' => Http::response($this->reply($student, 50))]);

        $this->app->make(RecommendationService::class)->scoresFor($project);

        Http::assertSent(fn (Request $request): bool => str_contains(
            (string) data_get($request->data(), 'contents.0.parts.0.text'),
            'Required skills: Laravel, MySQL',
        ));
    }

    /* ---------------------------------------------------------------------
     | The computed scorer (what answers while the model is busy)
     |
     | Required skills weigh 45, skills read from the brief 30, availability
     | 12 and track record 13. This brief requires Laravel and MySQL, and its
     | words imply MySQL among five skills, so the skill parts move exactly as
     | the saved skills do and nothing else changes between steps.
     * ------------------------------------------------------------------ */

    public function test_a_student_with_every_required_skill_scores_highest(): void
    {
        [, $project, $student] = $this->postingAndStudent(['Laravel', 'MySQL']);

        $this->assertComputed($project, $student, compatibility: 70, required: 100);
    }

    public function test_a_student_with_some_required_skills_scores_part_of_it(): void
    {
        [, $project, $student] = $this->postingAndStudent(['Laravel']);

        $this->assertComputed($project, $student, compatibility: 41, required: 50);
    }

    public function test_a_student_who_removes_every_skill_gets_nothing_for_skills(): void
    {
        [$client, $project, $student] = $this->postingAndStudent(['Laravel', 'MySQL']);

        $this->saveSkills($student, []);

        /* Only availability (12) and a newcomer's track record (6.5) are left. */
        $result = $this->assertComputed($project, $student, compatibility: 19, required: 0);
        $this->assertSame([], $result['reason']['matchedSkills']);

        $this->assertRecommended($client, $project, $student, 19);
    }

    public function test_adding_and_changing_skills_moves_the_score(): void
    {
        [$client, $project, $student] = $this->postingAndStudent(['Laravel']);
        $this->assertRecommended($client, $project, $student, 41);

        $this->saveSkills($student, ['Laravel', 'MySQL']);
        $this->assertComputed($project, $student, compatibility: 70, required: 100);
        $this->assertRecommended($client, $project, $student, 70);

        /* An unrelated skill in MySQL's place counts for nothing. */
        $this->saveSkills($student, ['Laravel', 'Flutter']);
        $this->assertComputed($project, $student, compatibility: 41, required: 50);
        $this->assertRecommended($client, $project, $student, 41);
    }

    /* ---------------------------------------------------------------------
     | Helpers
     * ------------------------------------------------------------------ */

    private function useGemini(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);
    }

    /**
     * An open posting requiring Laravel and MySQL, and one student.
     *
     * @param  list<string>  $skills  What the student starts with.
     * @return array{0: User, 1: Project, 2: User}
     */
    private function postingAndStudent(array $skills): array
    {
        foreach (['Laravel', 'MySQL', 'Flutter'] as $name) {
            Skill::query()->firstOrCreate(['name' => $name], ['slug' => str($name)->slug()->toString(), 'is_technology' => true]);
        }

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'title' => 'Inventory System',
            'category' => 'Web application',
            'industry' => 'Retail',
            'description' => 'We need a way to track what is in the stockroom.',
            'objectives' => 'Record stock in and stock out.',
        ]);
        $project->skills()->sync(Skill::query()->whereIn('name', ['Laravel', 'MySQL'])->pluck('id'));

        $student = User::factory()->student()->approved()->create();
        $profile = StudentProfile::factory()->for($student)->create([
            'headline' => 'Web developer',
            'biography' => 'I build web applications.',
            'is_available' => true,
            'rating_average' => 0,
            'completed_projects_count' => 0,
        ]);
        $profile->skills()->sync(Skill::query()->whereIn('name', $skills)->pluck('id'));

        return [$client, $project->fresh(), $student->fresh()];
    }

    /**
     * Save skills the way the profile's skills dialog does.
     *
     * @param  list<string>  $skills
     */
    private function saveSkills(User $student, array $skills): void
    {
        $this->actingAs($student)
            ->patch(route('student.profile.update', ['current_team' => $student->currentTeam]), ['skills' => $skills])
            ->assertSessionHasNoErrors();
    }

    /**
     * The posting screen's recommended list shows this student at this score.
     */
    private function assertRecommended(User $client, Project $project, User $student, int $compatibility): void
    {
        $this->actingAs($client)
            ->get(route('projects.show', ['current_team' => $client->currentTeam, 'project' => $project]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps(
                fn (AssertableInertia $reload) => $reload
                    ->where('recommended.0.id', $student->id)
                    ->where('recommended.0.compatibility', $compatibility),
            ));
    }

    /**
     * Score through the computed driver and check the figure and the skills bar.
     *
     * @return array{score: float, compatibility: int, reason: array<string, mixed>}
     */
    private function assertComputed(Project $project, User $student, int $compatibility, int $required): array
    {
        $result = $this->app->make(RecommendationService::class)->scoresFor($project->fresh())[$student->id];

        $this->assertSame($compatibility, $result['compatibility']);
        $this->assertContains(['label' => 'Required skills', 'value' => $required], $result['reason']['factors']);

        return $result;
    }

    /**
     * The skills of the one candidate in the last question put to the model.
     *
     * @return list<string>
     */
    private function candidateSkillsSent(): array
    {
        $request = Http::recorded()->last()[0];
        $text = (string) data_get($request->data(), 'contents.0.parts.0.text');
        $candidates = json_decode(substr($text, strpos($text, 'CANDIDATES:') + strlen('CANDIDATES:')), true);

        $skills = $candidates[0]['skills'];
        sort($skills);

        return $skills;
    }

    /**
     * A reply scoring one student.
     *
     * @return array<string, mixed>
     */
    private function reply(User $student, int $compatibility): array
    {
        return $this->geminiReply([['id' => $student->id, 'compatibility' => $compatibility, 'insight' => 'Judged on the saved skills.']]);
    }

    /**
     * A reply scoring one brief for the student's board.
     *
     * @return array<string, mixed>
     */
    private function briefReply(Project $project, int $compatibility): array
    {
        return $this->geminiReply([['id' => $project->id, 'compatibility' => $compatibility, 'insight' => 'Judged on the saved skills.']]);
    }

    /**
     * A Gemini generateContent reply carrying the given matches.
     *
     * @param  list<array<string, mixed>>  $matches
     * @return array<string, mixed>
     */
    private function geminiReply(array $matches): array
    {
        return [
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode(['matches' => $matches])]]],
            ]],
        ];
    }
}
