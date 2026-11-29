<?php

namespace Tests\Feature\Matching;

use App\Enums\ProjectCategory;
use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Matching\MatchingEngine;
use App\Services\Matching\ScopeProfile;
use App\Services\Matching\SkillInference;
use App\Services\Recommendation\ComputedRecommendationService;
use App\Services\Recommendation\RecommendationService;
use Database\Seeders\ClientModuleTaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The newer categories reach the right students, in both scorers.
 *
 * A posting filed under IoT or AR/VR usually says little about its stack, so
 * the category's own words have to carry it: into the "Building this takes"
 * chips, into the computed ranking, and into the brief the model reads.
 *
 * @see .ai/rules/matching.md for why every scored field is pinned
 */
class CapstoneCategoryMatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ClientModuleTaxonomySeeder::class);
    }

    /**
     * @return array<string, array{0: ProjectCategory, 1: list<string>}>
     */
    public static function categoriesAndTheirSkills(): array
    {
        return [
            'desktop' => [ProjectCategory::DesktopApplication, ['C#', '.NET', 'WinForms', 'WPF', 'Electron']],
            'iot' => [ProjectCategory::IotEmbeddedSmartSystems, ['Arduino', 'ESP32', 'Raspberry Pi', 'Embedded C/C++', 'MQTT', 'Sensors & Actuators']],
            'ar/vr' => [ProjectCategory::ArVrInteractiveSystems, ['AR/VR', 'Unity', 'C# (Unity)', 'ARCore', 'ARKit', 'Vuforia', 'Blender', '3D Modeling', 'Three.js']],
            'ai' => [ProjectCategory::AiMachineLearning, ['Machine Learning', 'Python', 'TensorFlow', 'PyTorch', 'Scikit-learn', 'Computer Vision']],
            'game' => [ProjectCategory::GameDevelopment, ['Unity', 'Godot', 'Unreal Engine', 'C# (Unity)', 'Blender']],
            'cybersecurity' => [ProjectCategory::CybersecurityNetworkTools, ['Network Security', 'Penetration Testing', 'OWASP', 'Linux', 'Cisco Networking']],
            'automation' => [ProjectCategory::AutomationApiIntegration, ['API Integration', 'REST APIs', 'Python']],
            /* The five that existed before keep implying what they did. */
            'mobile' => [ProjectCategory::MobileApplication, ['Flutter', 'Dart', 'React Native']],
            'inventory' => [ProjectCategory::ManagementInventorySystem, ['MySQL', 'Data Analytics']],
            'e-commerce' => [ProjectCategory::EcommerceOrBooking, ['Payment Integration', 'API Integration']],
            'data' => [ProjectCategory::DataAndAnalytics, ['Data Analytics']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('categoriesAndTheirSkills')]
    public function test_a_category_implies_the_skills_that_kind_of_system_takes(ProjectCategory $category, array $expected): void
    {
        $inference = app(SkillInference::class);
        $implied = $inference->namesFor($inference->fromText($category->value));

        foreach ($expected as $skill) {
            $this->assertContains($skill, $implied, "{$category->value} should imply {$skill}.");
        }
    }

    public function test_every_category_but_the_plain_web_one_implies_something(): void
    {
        $inference = app(SkillInference::class);

        foreach (ProjectCategory::cases() as $category) {
            if ($category === ProjectCategory::WebApplication) {
                continue;
            }

            $this->assertNotEmpty($inference->fromText($category->value)->all(), "{$category->value} implies no skills.");
        }
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function punctuatedNames(): array
    {
        return [
            'c sharp is not c' => ['We use C# and .NET', ['C#', '.NET'], ['C', 'C++']],
            'c plus plus is not c' => ['Firmware in C++', ['C++'], ['C', 'C#']],
            'plain c is only c' => ['C programming', ['C'], ['C#', 'C++']],
            'node, written either way' => ['NodeJS backend', ['Node.js'], []],
            'node with its dot' => ['A Node.js backend', ['Node.js'], []],
            'asp.net is also .net' => ['Built on ASP.NET', ['ASP.NET', '.NET'], []],
            'scikit-learn with or without the hyphen' => ['scikit learn models', ['Scikit-learn'], []],
            'ui/ux' => ['UI/UX design for the kiosk', ['UI/UX Design'], []],
            'ar/vr' => ['An AR/VR museum guide', ['AR/VR'], []],
            'ci/cd' => ['CICD pipeline', ['CI/CD'], []],
            'a plus between words still separates them' => ['Laravel+React', ['Laravel', 'React'], []],
        ];
    }

    /**
     * @param  list<string>  $present
     * @param  list<string>  $absent
     */
    #[DataProvider('punctuatedNames')]
    public function test_punctuation_in_a_skill_name_is_read_not_stripped(string $text, array $present, array $absent): void
    {
        $inference = app(SkillInference::class);
        $names = $inference->namesFor($inference->fromText($text));

        foreach ($present as $skill) {
            $this->assertContains($skill, $names, "\"{$text}\" should name {$skill}.");
        }

        foreach ($absent as $skill) {
            $this->assertNotContains($skill, $names, "\"{$text}\" should not name {$skill}.");
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ordinaryBusinessWords(): array
    {
        return [
            'a hardware store' => ['Counter and stock system for a hardware store'],
            'a website that works on desktop' => ['A website that works on desktop and phone'],
            'an embedded map' => ['A shop page with an embedded Google map'],
            'a security deposit' => ['Track each tenant security deposit'],
            'a branch network' => ['Inventory across our branch network'],
        ];
    }

    #[DataProvider('ordinaryBusinessWords')]
    public function test_everyday_business_words_do_not_imply_hardware_desktop_or_security_work(string $text): void
    {
        $implied = app(SkillInference::class)->fromText($text);

        foreach (['arduino', 'raspberry-pi', 'pcb-circuit-prototyping', 'embedded-cc', 'winforms', 'wpf', 'network-security', 'cisco-networking'] as $slug) {
            $this->assertNotContains($slug, $implied->all(), "\"{$text}\" should not imply {$slug}.");
        }
    }

    public function test_the_explanation_prints_names_not_slugs(): void
    {
        $scope = ScopeProfile::fromSearch('C# desktop app with Node.js and UI/UX design', app(SkillInference::class));

        $result = app(MatchingEngine::class)->score($scope, $this->student(['C#', 'Node.js', 'UI/UX Design']));

        $this->assertContains('C#', $result->matchedSkills);
        $this->assertContains('Node.js', $result->matchedSkills);
        $this->assertContains('UI/UX Design', $result->matchedSkills);
        $this->assertNotContains('Nodejs', $result->matchedSkills);
        $this->assertNotContains('Uiux Design', $result->matchedSkills);
    }

    /**
     * @return array<string, array{0: ProjectCategory, 1: list<string>, 2: list<string>}>
     */
    public static function specialistsAndGeneralists(): array
    {
        $web = ['HTML', 'CSS', 'JavaScript', 'PHP', 'Laravel', 'MySQL'];

        return [
            'iot' => [ProjectCategory::IotEmbeddedSmartSystems, ['Arduino', 'ESP32', 'Embedded C/C++', 'MQTT', 'Sensors & Actuators'], $web],
            'ar/vr' => [ProjectCategory::ArVrInteractiveSystems, ['Unity', 'C# (Unity)', 'ARCore', 'Blender', '3D Modeling'], $web],
            'ai' => [ProjectCategory::AiMachineLearning, ['Python', 'Machine Learning', 'TensorFlow', 'Scikit-learn', 'Pandas'], $web],
            'game' => [ProjectCategory::GameDevelopment, ['Unity', 'Godot', 'C# (Unity)', 'Blender'], $web],
            'cybersecurity' => [ProjectCategory::CybersecurityNetworkTools, ['Network Security', 'Penetration Testing', 'OWASP', 'Linux'], $web],
            'desktop' => [ProjectCategory::DesktopApplication, ['C#', '.NET', 'WinForms', 'WPF'], $web],
        ];
    }

    /**
     * @param  list<string>  $specialist
     * @param  list<string>  $generalist
     */
    #[DataProvider('specialistsAndGeneralists')]
    public function test_the_specialist_outranks_a_web_only_profile_on_their_kind_of_posting(
        ProjectCategory $category,
        array $specialist,
        array $generalist,
    ): void {
        $project = $this->posting($category, 'A system for our team.');

        $fit = $this->student($specialist);
        $webOnly = $this->student($generalist);

        $scores = app(ComputedRecommendationService::class)->scoresFor($project);

        $this->assertGreaterThan(
            $scores[$webOnly->user_id]['compatibility'] + 10,
            $scores[$fit->user_id]['compatibility'],
            "A {$category->value} specialist should clearly outrank a web-only profile.",
        );
        $this->assertGreaterThan(
            count($scores[$webOnly->user_id]['reason']['matchedSkills']),
            count($scores[$fit->user_id]['reason']['matchedSkills']),
        );
    }

    public function test_and_the_reverse_holds_on_a_web_posting(): void
    {
        $project = $this->posting(ProjectCategory::WebApplication, 'A Laravel and MySQL website for our shop.');

        $web = $this->student(['Laravel', 'MySQL', 'PHP']);
        $hardware = $this->student(['Arduino', 'ESP32', 'Unity']);

        $scores = app(ComputedRecommendationService::class)->scoresFor($project);

        $this->assertGreaterThan($scores[$hardware->user_id]['compatibility'], $scores[$web->user_id]['compatibility']);
    }

    public function test_the_board_ranks_a_students_own_kind_of_posting_first(): void
    {
        $iot = $this->posting(ProjectCategory::IotEmbeddedSmartSystems, 'A monitor for our water tanks.');
        $arvr = $this->posting(ProjectCategory::ArVrInteractiveSystems, 'A guide for our museum visitors.');

        $student = $this->student(['Arduino', 'ESP32', 'MQTT', 'Raspberry Pi']);

        $scores = app(ComputedRecommendationService::class)->scoresForStudent($student->user);

        $this->assertGreaterThan($scores[$arvr->id]['compatibility'], $scores[$iot->id]['compatibility']);
    }

    public function test_the_model_is_told_what_the_category_needs(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);

        $project = $this->posting(ProjectCategory::ArVrInteractiveSystems, 'A guide for our museum visitors.');
        $student = $this->student(['Unity', 'ARCore']);

        Http::fake(['*' => Http::response($this->reply([
            ['id' => $student->user_id, 'compatibility' => 84, 'insight' => 'Builds AR scenes in Unity.', 'matched_skills' => ['Unity', 'ARCore']],
        ]))]);

        $scores = $this->app->make(RecommendationService::class)->scoresFor($project);

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);
            $prompt = data_get($body, 'contents.0.parts.0.text');
            $instruction = data_get($body, 'systemInstruction.parts.0.text');

            $this->assertStringContainsString('Category: AR / VR & 3D interactive systems', $prompt);
            $this->assertMatchesRegularExpression('/Category usually needs: .*Unity.*ARCore/', $prompt);
            $this->assertStringContainsString('category usually needs', $instruction);

            return true;
        });

        $this->assertSame(84, $scores[$student->user_id]['compatibility']);
        $this->assertSame('gemini', $scores[$student->user_id]['reason']['source']);
        $this->assertSame(['Unity', 'ARCore'], $scores[$student->user_id]['reason']['matchedSkills']);
    }

    public function test_the_board_prompt_carries_the_category_needs_too(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);

        $project = $this->posting(ProjectCategory::IotEmbeddedSmartSystems, 'A monitor for our water tanks.');
        $student = $this->student(['ESP32']);

        Http::fake(['*' => Http::response($this->reply([
            ['id' => $project->id, 'compatibility' => 79, 'insight' => 'Your ESP32 work fits.'],
        ]))]);

        $scores = $this->app->make(RecommendationService::class)->scoresForStudent($student->user);

        Http::assertSent(function (Request $request): bool {
            $prompt = data_get(json_decode($request->body(), true), 'contents.0.parts.0.text');

            $this->assertStringContainsString('"category_usually_needs"', $prompt);
            $this->assertStringContainsString('"ESP32"', $prompt);
            $this->assertStringContainsString('"Arduino"', $prompt);

            return true;
        });

        $this->assertSame(79, $scores[$project->id]['compatibility']);
    }

    public function test_without_the_model_the_specialist_still_ranks_first(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);

        Http::fake(['*' => Http::response('unavailable', 503)]);

        $project = $this->posting(ProjectCategory::IotEmbeddedSmartSystems, 'A monitor for our water tanks.');
        $fit = $this->student(['Arduino', 'ESP32', 'MQTT']);
        $webOnly = $this->student(['Laravel', 'React', 'MySQL']);

        $scores = $this->app->make(RecommendationService::class)->scoresFor($project);

        $this->assertNotSame('gemini', $scores[$fit->user_id]['reason']['source'] ?? null);
        $this->assertGreaterThan($scores[$webOnly->user_id]['compatibility'], $scores[$fit->user_id]['compatibility']);
    }

    /**
     * An open posting whose only stack signal is its category.
     */
    private function posting(ProjectCategory $category, string $description): Project
    {
        return Project::factory()->create([
            'title' => 'Capstone brief',
            'category' => $category->value,
            'industry' => null,
            'description' => $description,
            'objectives' => null,
            'status' => ProjectStatus::Open,
            'applications_open' => true,
        ]);
    }

    /**
     * An available student holding the named skills.
     *
     * @param  list<string>  $skills
     */
    private function student(array $skills): StudentProfile
    {
        $profile = StudentProfile::factory()
            ->for(User::factory()->student()->approved())
            ->create(['is_available' => true, 'rating_average' => 0, 'completed_projects_count' => 0]);

        $profile->skills()->sync(Skill::whereIn('name', $skills)->pluck('id'));

        return $profile->load('skills');
    }

    /**
     * A Gemini generateContent reply carrying the given matches.
     *
     * @param  list<array<string, mixed>>  $matches
     * @return array<string, mixed>
     */
    private function reply(array $matches): array
    {
        return [
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode(['matches' => $matches])]]],
            ]],
        ];
    }
}
