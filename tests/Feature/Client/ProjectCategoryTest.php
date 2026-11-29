<?php

namespace Tests\Feature\Client;

use App\Enums\ProjectCategory;
use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A posting's category comes from one list, App\Enums\ProjectCategory.
 *
 * The first five values are the ones postings were saved with before the list
 * existed, so those have to stay valid word for word; the seven after them are
 * the capstone domains the list grew to cover.
 */
class ProjectCategoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The values projects.category held before 2026-11-29.
     *
     * @var list<string>
     */
    private const LEGACY = [
        'Web application',
        'Mobile application',
        'Management / inventory system',
        'E-commerce or booking',
        'Data & analytics',
    ];

    public function test_the_list_keeps_the_original_five_and_grows_to_twelve(): void
    {
        $values = ProjectCategory::values();

        $this->assertCount(12, $values);

        foreach (self::LEGACY as $legacy) {
            $this->assertContains($legacy, $values);
        }

        $this->assertContains('IoT / embedded & smart systems', $values);
        $this->assertContains('AR / VR & 3D interactive systems', $values);
    }

    public function test_the_posting_form_is_given_the_list(): void
    {
        $client = User::factory()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->get(route('projects.create', ['current_team' => $client->currentTeam]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('client/projects/create')
                ->where('categories', ProjectCategory::values()));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function everyCategory(): array
    {
        return collect(ProjectCategory::cases())
            ->mapWithKeys(fn (ProjectCategory $category): array => [$category->value => [$category->value]])
            ->all();
    }

    #[DataProvider('everyCategory')]
    public function test_a_client_can_post_under_every_category(string $category): void
    {
        $client = User::factory()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->post(route('projects.store', ['current_team' => $client->currentTeam]), $this->payload(['category' => $category]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($category, Project::query()->sole()->category);
    }

    #[DataProvider('everyCategory')]
    public function test_a_client_can_move_a_posting_to_every_category(string $category): void
    {
        $client = User::factory()->verifiedBusiness()->create();
        $project = Project::factory()->create(['team_id' => $client->current_team_id, 'category' => 'Web application']);

        $this->actingAs($client)
            ->patch(route('projects.update', ['current_team' => $client->currentTeam, 'project' => $project]), $this->payload([
                'title' => $project->title,
                'category' => $category,
            ]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($category, $project->refresh()->category);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidCategories(): array
    {
        return [
            'not on the list' => ['Blockchain wallet'],
            'a near miss in case' => ['web application'],
            'empty' => [''],
            'not a string' => [['Web application']],
        ];
    }

    #[DataProvider('invalidCategories')]
    public function test_a_category_off_the_list_is_refused(mixed $category): void
    {
        $client = User::factory()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->post(route('projects.store', ['current_team' => $client->currentTeam]), $this->payload(['category' => $category]))
            ->assertSessionHasErrors('category');

        $this->assertSame(0, Project::query()->count());
    }

    public function test_a_posting_from_before_the_list_keeps_its_category_through_an_edit(): void
    {
        $client = User::factory()->verifiedBusiness()->create();
        /* The demo seed files one posting this way. */
        $project = Project::factory()->create(['team_id' => $client->current_team_id, 'category' => 'Web system']);

        $this->actingAs($client)
            ->get(route('projects.edit', ['current_team' => $client->currentTeam, 'project' => $project]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('project.category', 'Web system')
                ->where('categories', [...ProjectCategory::values(), 'Web system']));

        $this->actingAs($client)
            ->patch(route('projects.update', ['current_team' => $client->currentTeam, 'project' => $project]), $this->payload([
                'title' => $project->title,
                'description' => 'Updated text, category untouched.',
                'category' => 'Web system',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('Web system', $project->refresh()->category);
        $this->assertSame('Updated text, category untouched.', $project->description);
    }

    public function test_an_old_posting_cannot_be_moved_to_another_off_list_category(): void
    {
        $client = User::factory()->verifiedBusiness()->create();
        $project = Project::factory()->create(['team_id' => $client->current_team_id, 'category' => 'Web system']);

        $this->actingAs($client)
            ->patch(route('projects.update', ['current_team' => $client->currentTeam, 'project' => $project]), $this->payload([
                'title' => $project->title,
                'category' => 'Blockchain wallet',
            ]))
            ->assertSessionHasErrors('category');

        $this->assertSame('Web system', $project->refresh()->category);
    }

    public function test_a_listed_posting_is_offered_only_the_list(): void
    {
        $client = User::factory()->verifiedBusiness()->create();
        $project = Project::factory()->create(['team_id' => $client->current_team_id, 'category' => 'E-commerce or booking']);

        $this->actingAs($client)
            ->get(route('projects.edit', ['current_team' => $client->currentTeam, 'project' => $project]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('categories', ProjectCategory::values()));
    }

    public function test_postings_under_the_new_categories_render_for_students_and_admins(): void
    {
        $client = User::factory()->verifiedBusiness()->create();

        Project::factory()->create([
            'team_id' => $client->current_team_id,
            'category' => ProjectCategory::IotEmbeddedSmartSystems->value,
            'status' => ProjectStatus::Open,
        ]);

        $student = User::factory()->student()->approved()->create();

        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertOk();

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('postings.0.category', 'IoT / embedded & smart systems'));
    }

    /**
     * A valid posting payload.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Smart water level monitor',
            'description' => 'Sensors on each tank report the level to our staff.',
            'objectives' => 'Alert the caretaker before a tank runs dry',
            'category' => ProjectCategory::WebApplication->value,
            'industry' => 'Other',
            'skills' => [],
            'status' => ProjectStatus::PendingReview->value,
        ], $overrides);
    }
}
