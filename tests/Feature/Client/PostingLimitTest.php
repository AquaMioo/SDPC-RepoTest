<?php

namespace Tests\Feature\Client;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A client posts as many projects as it likes, but never the same one twice.
 *
 * The one-posting cap is gone (2026-11-28): every route that mints a posting
 * — the form, the store, the duplicate — stays open while other postings run.
 * What it may not do is post a title (trimmed, spaces collapsed, any case)
 * that one of its unfinished postings already has (App\Rules\UniquePostingTitle).
 * Finished, archived and removed postings do not count, and a posting being
 * edited is never a duplicate of itself.
 */
class PostingLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_client_posts_several_projects(): void
    {
        $user = User::factory()->verifiedBusiness()->create();

        foreach (['Inventory System', 'Booking Portal', 'Payroll Tool'] as $title) {
            $this->actingAs($user)
                ->post($this->url('projects.store', $user), $this->payload(['title' => $title]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(3, Project::query()->where('team_id', $user->current_team_id)->count());
    }

    #[DataProvider('unfinishedStateProvider')]
    public function test_an_unfinished_posting_no_longer_blocks_another(string $status): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Booking Portal', 'status' => $status]);

        $this->actingAs($user)
            ->get($this->url('projects.create', $user))
            ->assertOk();

        $this->actingAs($user)
            ->post($this->url('projects.store', $user), $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Project::query()->count());
    }

    #[DataProvider('unfinishedStateProvider')]
    public function test_the_same_title_is_refused_while_the_first_is_unfinished(string $status): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Inventory System', 'status' => $status]);

        /* Spaces and case do not make it a different job. */
        $this->actingAs($user)
            ->post($this->url('projects.store', $user), $this->payload(['title' => '  inventory   SYSTEM ']))
            ->assertSessionHasErrors('title');

        $this->assertSame(1, Project::query()->count());
    }

    #[DataProvider('finishedStateProvider')]
    public function test_a_finished_posting_may_be_posted_again(string $status): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Inventory System', 'status' => $status]);

        $this->actingAs($user)
            ->post($this->url('projects.store', $user), $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Project::query()->count());
    }

    public function test_a_removed_posting_may_be_posted_again(): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Inventory System'])->delete();

        $this->actingAs($user)
            ->post($this->url('projects.store', $user), $this->payload())
            ->assertSessionHasNoErrors();
    }

    public function test_editing_a_posting_is_never_a_duplicate_of_itself(): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        $project = Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Inventory System']);

        $this->actingAs($user)
            ->patch(
                $this->url('projects.update', $user, ['project' => $project]),
                $this->payload(['title' => 'Inventory System', 'description' => 'A sharper brief.']),
            )
            ->assertSessionHasNoErrors();

        $this->assertSame('A sharper brief.', $project->refresh()->description);
    }

    public function test_editing_a_posting_onto_another_ones_title_is_refused(): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Booking Portal']);
        $project = Project::factory()->create(['team_id' => $user->current_team_id, 'title' => 'Inventory System']);

        $this->actingAs($user)
            ->patch(
                $this->url('projects.update', $user, ['project' => $project]),
                $this->payload(['title' => 'booking portal']),
            )
            ->assertSessionHasErrors('title');

        $this->assertSame('Inventory System', $project->refresh()->title);
    }

    public function test_another_teams_posting_with_the_same_title_does_not_count(): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->create(['title' => 'Inventory System']);

        $this->actingAs($user)
            ->post($this->url('projects.store', $user), $this->payload())
            ->assertSessionHasNoErrors();
    }

    /**
     * Duplicating stays open while other postings run, and each copy gets a
     * title of its own so saving it is never refused as a duplicate.
     */
    public function test_duplicating_names_each_copy_apart(): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        $project = Project::factory()->inProgress()->create(['team_id' => $user->current_team_id, 'title' => 'Inventory System']);

        foreach (range(1, 2) as $ignored) {
            $this->actingAs($user)
                ->post($this->url('projects.duplicate', $user, ['project' => $project]))
                ->assertRedirect();
        }

        $this->assertEqualsCanonicalizing(
            ['Inventory System', 'Inventory System (copy)', 'Inventory System (copy 2)'],
            Project::query()->pluck('title')->all(),
        );
    }

    public function test_the_board_and_dashboard_offer_the_post_button_while_projects_run(): void
    {
        $user = User::factory()->verifiedBusiness()->create();
        Project::factory()->inProgress()->create(['team_id' => $user->current_team_id]);
        Project::factory()->create(['team_id' => $user->current_team_id]);

        $this->actingAs($user)
            ->get($this->url('projects.index', $user))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canCreate', true));

        $this->actingAs($user)
            ->get(route('client.dashboard', ['current_team' => $user->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canPostProject', true)
                ->missing('postingSlot'));
    }

    /**
     * The statuses of postings that are still running.
     *
     * @return array<string, array{string}>
     */
    public static function unfinishedStateProvider(): array
    {
        return [
            'draft' => [ProjectStatus::Draft->value],
            'pending review' => [ProjectStatus::PendingReview->value],
            'open' => [ProjectStatus::Open->value],
            'in progress' => [ProjectStatus::InProgress->value],
        ];
    }

    /**
     * The statuses of postings that are finished.
     *
     * @return array<string, array{string}>
     */
    public static function finishedStateProvider(): array
    {
        return [
            'completed' => [ProjectStatus::Completed->value],
            'archived' => [ProjectStatus::Archived->value],
        ];
    }

    /**
     * Build a URL with the acting user's team pinned explicitly.
     *
     * Model factories call switchTeam(), which overwrites the global
     * URL::defaults, so a bare route() here can point at a throwaway team.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function url(string $name, User $user, array $parameters = []): string
    {
        return route($name, [
            'current_team' => $user->currentTeam,
            ...$parameters,
        ]);
    }

    /**
     * Build a valid posting payload.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return [
            'title' => 'Inventory System',
            'description' => 'Replace the spreadsheet used across three branches.',
            'category' => 'Management / inventory system',
            'skills' => ['Laravel'],
            'status' => ProjectStatus::PendingReview->value,
            ...$overrides,
        ];
    }
}
