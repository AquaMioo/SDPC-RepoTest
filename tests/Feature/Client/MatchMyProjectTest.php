<?php

namespace Tests\Feature\Client;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Match my project: a dropdown of the client's own Open/Active projects in the
 * Recruit dialog, ranking students against the picked project's saved details
 * (spec 2026-12-02). Enforced server-side: a slug outside that list is ignored.
 */
class MatchMyProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dropdown_lists_only_the_clients_own_open_and_active_projects(): void
    {
        $client = User::factory()->client()->verifiedBusiness()->create();
        $open = $this->project($client, ProjectStatus::Open, 'Clinic Booking System');
        $building = $this->project($client, ProjectStatus::InProgress, 'Inventory Forecasting');
        $this->project($client, ProjectStatus::Archived, 'Withdrawn Posting');
        $this->project($client, ProjectStatus::Completed, 'Finished Payroll');
        $this->project($client, ProjectStatus::Draft, 'Unpublished Draft');

        $other = User::factory()->client()->verifiedBusiness()->create();
        $this->project($other, ProjectStatus::Open, 'Somebody Else’s Project');

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('client/recruit')
                ->where('matchableProjects', [
                    ['slug' => $open->slug, 'title' => 'Clinic Booking System', 'statusLabel' => 'Open'],
                    ['slug' => $building->slug, 'title' => 'Inventory Forecasting', 'statusLabel' => 'In progress'],
                ]));
    }

    public function test_picking_a_project_ranks_against_its_saved_details(): void
    {
        $client = User::factory()->client()->verifiedBusiness()->create();
        $open = $this->project($client, ProjectStatus::Open, 'Clinic Booking System');

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam, 'project' => $open->slug]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('context.slug', $open->slug)
                ->where('context.title', 'Clinic Booking System'));
    }

    public function test_archived_completed_and_other_clients_projects_cannot_be_matched(): void
    {
        $client = User::factory()->client()->verifiedBusiness()->create();
        $archived = $this->project($client, ProjectStatus::Archived, 'Withdrawn Posting');
        $completed = $this->project($client, ProjectStatus::Completed, 'Finished Payroll');
        $foreign = $this->project(User::factory()->client()->verifiedBusiness()->create(), ProjectStatus::Open, 'Not Yours');

        foreach ([$archived, $completed, $foreign] as $project) {
            $this->actingAs($client)
                ->get(route('recruit.index', ['current_team' => $client->currentTeam, 'project' => $project->slug]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('context', null));
        }
    }

    public function test_the_search_box_reads_search_students(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/client/recruit.tsx'));

        $this->assertStringContainsString('placeholder="Search Students"', $page);
        $this->assertStringNotContainsString('Search skills or school', $page);
    }

    private function project(User $client, ProjectStatus $status, string $title): Project
    {
        return Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'status' => $status,
            'title' => $title,
        ]);
    }
}
