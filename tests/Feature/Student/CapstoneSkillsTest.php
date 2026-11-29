<?php

namespace Tests\Feature\Student;

use App\Enums\ProjectStatus;
use App\Http\Requests\Student\UpdateStudentProfileRequest;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Recommendation\RecommendationService;
use Database\Seeders\ClientModuleTaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The Skills card covers every kind of capstone, not only web work.
 *
 * Seeded and migrated, the way a live database is: the taxonomy seeder holds
 * System Analysis, and the 2026_11_29 migration adds the rest of the list.
 */
class CapstoneSkillsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ClientModuleTaxonomySeeder::class);
    }

    /**
     * Skills whose punctuation the old normaliser or a slug would lose.
     *
     * @var list<string>
     */
    private const SPECIAL_CHARACTER_SKILLS = ['C#', 'C++', 'Node.js', 'AR/VR', 'ESP32', 'Unity'];

    public function test_the_skills_dialog_offers_every_new_domain(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student)
            ->get(route('student.profile.edit', ['current_team' => $student->currentTeam]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page): void {
                $offered = collect($page->toArray()['props']['options']['skills'])->pluck('name');

                foreach ([
                    'Inertia.js', 'ASP.NET', 'WordPress',
                    'Java (Android)', 'Ionic', 'Android Studio',
                    'WinForms', 'WPF', 'Electron',
                    'GraphQL', 'WebSockets',
                    'Arduino', 'ESP32', 'ESP8266', 'Raspberry Pi', 'Embedded C/C++', 'MQTT', 'MicroPython',
                    'Sensors & Actuators', 'PCB / Circuit Prototyping', 'Serial / Bluetooth / LoRa Communication',
                    'AR/VR', 'Unreal Engine', 'Godot', 'C# (Unity)', 'Blender', '3D Modeling',
                    'ARCore', 'ARKit', 'Vuforia', 'WebXR', 'OpenXR', 'Three.js', 'WebGL',
                    'Machine Learning', 'Deep Learning', 'Natural Language Processing (NLP)', 'Computer Vision',
                    'OpenCV', 'TensorFlow', 'PyTorch', 'Scikit-learn', 'Pandas', 'Predictive Modeling',
                    'LLM / Gemini API Integration', 'OCR',
                    'CI/CD', 'Nginx', 'Cloudflare',
                    'Network Security', 'Penetration Testing', 'OWASP', 'Encryption & Auth (OAuth / 2FA)',
                    'Linux Administration', 'Cisco Networking',
                    'Wireframing', 'Manual Testing', 'Automated Testing', 'Playwright / Cypress', 'System Analysis', 'Agile / Scrum',
                ] as $skill) {
                    $this->assertContains($skill, $offered, "{$skill} should be on the student's list.");
                }

                /* Practices that are not a student's to claim stay off it. */
                $this->assertNotContains('Project Management', $offered);
                $this->assertNotContains('Technical Writing', $offered);
            });
    }

    public function test_nothing_already_on_the_list_is_added_twice(): void
    {
        $names = DB::table('skills')->pluck('name')->map(fn (string $name): string => mb_strtolower($name));

        $this->assertSame($names->count(), $names->unique()->count());

        /* The longer spellings of skills already listed did not become second rows. */
        foreach (['Vue.js', 'Express.js', 'Microsoft Azure', 'Google Cloud (GCP)', 'Oracle SQL', 'REST API', 'Git / GitHub'] as $alias) {
            $this->assertFalse(DB::table('skills')->where('name', $alias)->exists(), "{$alias} duplicates a skill already listed.");
        }
    }

    public function test_a_student_saves_skills_with_punctuation_intact(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student)
            ->patch(route('student.profile.update', ['current_team' => $student->currentTeam]), [
                'skills' => [...self::SPECIAL_CHARACTER_SKILLS, 'Embedded C/C++', 'System Analysis'],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(
            [...self::SPECIAL_CHARACTER_SKILLS, 'Embedded C/C++', 'System Analysis'],
            $student->refresh()->studentProfile->skills->pluck('name')->all(),
        );
    }

    public function test_the_c_family_stays_separate_skills(): void
    {
        $slugs = DB::table('skills')
            ->whereIn('name', ['C', 'C#', 'C++', 'C# (Unity)', 'Embedded C/C++'])
            ->pluck('slug', 'name');

        $this->assertCount(5, $slugs);
        $this->assertCount(5, $slugs->unique());

        $student = User::factory()->student()->create();

        $this->actingAs($student)
            ->patch(route('student.profile.update', ['current_team' => $student->currentTeam]), [
                'skills' => ['C#'],
            ])
            ->assertSessionHasNoErrors();

        /* Saving C# claims C# alone, not C or C++ as well. */
        $this->assertSame(['C#'], $student->refresh()->studentProfile->skills->pluck('name')->all());
    }

    public function test_a_skill_that_is_not_on_the_list_is_still_refused(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student)
            ->patch(route('student.profile.update', ['current_team' => $student->currentTeam]), [
                'skills' => ['Arduino', 'Microsoft Word'],
            ])
            ->assertSessionHasErrors('skills.1');

        $this->assertNull($student->refresh()->studentProfile?->skills->first());
    }

    public function test_the_skill_ceiling_still_holds(): void
    {
        $student = User::factory()->student()->create();

        $tooMany = DB::table('skills')
            ->where('is_technology', true)
            ->limit(UpdateStudentProfileRequest::MAXIMUM_SKILLS + 1)
            ->pluck('name')
            ->all();

        $this->actingAs($student)
            ->patch(route('student.profile.update', ['current_team' => $student->currentTeam]), [
                'skills' => $tooMany,
            ])
            ->assertSessionHasErrors('skills');
    }

    public function test_every_new_skill_reaches_the_model_spelled_as_saved(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'title' => 'Smart water level monitor',
            'category' => 'IoT / embedded & smart systems',
            'industry' => null,
            'description' => 'A sensor network that reports tank levels to a dashboard.',
            'objectives' => null,
            'status' => ProjectStatus::Open,
        ]);

        $student = User::factory()->student()->approved()->create();
        $profile = StudentProfile::factory()->for($student)->create();
        $profile->skills()->sync(DB::table('skills')->whereIn('name', self::SPECIAL_CHARACTER_SKILLS)->pluck('id'));

        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode(['matches' => [
                ['id' => $student->id, 'compatibility' => 88, 'insight' => 'Builds on ESP32.', 'matched_skills' => ['ESP32', 'C++']],
            ]])]]]]],
        ])]);

        $scores = $this->app->make(RecommendationService::class)->scoresFor($project);

        Http::assertSent(function (Request $request): bool {
            $prompt = data_get(json_decode($request->body(), true), 'contents.0.parts.0.text');

            foreach (self::SPECIAL_CHARACTER_SKILLS as $skill) {
                $this->assertStringContainsString(json_encode($skill, JSON_UNESCAPED_SLASHES), $prompt);
            }

            return true;
        });

        /* The model's own skill names come back as it wrote them. */
        $this->assertSame(['ESP32', 'C++'], $scores[$student->id]['reason']['matchedSkills']);
    }

    public function test_the_migration_claims_a_typed_in_row_and_rolls_back_cleanly(): void
    {
        $migration = require database_path('migrations/2026_11_29_230537_add_capstone_skills_to_skills_table.php');
        $migration->down();

        /* Typed on a portfolio piece before the list had it. */
        $typed = DB::table('skills')->insertGetId([
            'name' => 'arduino', 'slug' => 'arduino', 'type' => 'general', 'is_technology' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration->up();

        $this->assertSame(1, DB::table('skills')->where('slug', 'arduino')->count());
        $this->assertTrue((bool) DB::table('skills')->where('id', $typed)->value('is_technology'));
        $this->assertTrue((bool) DB::table('skills')->where('slug', 'system-analysis')->value('is_technology'));

        /* Rolling back keeps a skill somebody claims and removes the rest. */
        $profile = StudentProfile::factory()->for(User::factory()->student())->create();
        $profile->skills()->sync([DB::table('skills')->where('slug', 'esp32')->value('id')]);

        $migration->down();

        $this->assertTrue(DB::table('skills')->where('slug', 'esp32')->exists());
        $this->assertFalse(DB::table('skills')->where('slug', 'godot')->exists());
        $this->assertFalse((bool) DB::table('skills')->where('slug', 'system-analysis')->value('is_technology'));

        $migration->up();

        $this->assertTrue(DB::table('skills')->where('slug', 'godot')->exists());
    }
}
