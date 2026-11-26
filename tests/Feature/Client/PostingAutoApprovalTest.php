<?php

namespace Tests\Feature\Client;

use App\Enums\CredentialStatus;
use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * projects.auto_approve approves a posting the moment the client publishes it:
 * no admin step between the client and the student board. Administrators still
 * see every posting and can remove one.
 *
 * It is on by default, and it must not become a way to move a posting
 * anywhere other than out of the review queue.
 */
class PostingAutoApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_suite_runs_against_automatic_approval(): void
    {
        // Pinned in phpunit.xml, so a developer's own .env cannot quietly
        // move the suite off the shipped workflow.
        $this->assertTrue(config('projects.auto_approve'));
    }

    public function test_the_shipped_default_is_on(): void
    {
        // A fresh clone that never sets the variable approves on publishing.
        $this->assertStringContainsString(
            'PROJECTS_AUTO_APPROVE=true',
            (string) file_get_contents(base_path('.env.example')),
        );
    }

    public function test_an_administrator_can_still_remove_an_automatically_approved_posting(): void
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->post(route('projects.store', ['current_team' => $client->currentTeam]), $this->payload())
            ->assertSessionHasNoErrors();

        $project = Project::firstOrFail();
        $this->assertSame(ProjectStatus::Open, $project->status);

        $admin = User::factory()->admin()->create();

        /* It is on the admin's posting list, and Remove still takes it down. */
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('postings.0.slug', $project->slug)
                ->where('postings.0.isModeratable', true));

        $this->actingAs($admin)
            ->delete(route('admin.postings.destroy', $project), ['reason' => 'Reported as a duplicate listing.'])
            ->assertSessionHasNoErrors();

        $this->assertSoftDeleted($project);
    }

    public function test_without_the_flag_a_posting_waits_for_review(): void
    {
        config(['projects.auto_approve' => false]);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->post(
                route('projects.store', ['current_team' => $client->currentTeam]),
                $this->payload(),
            )
            ->assertSessionHasNoErrors();

        $this->assertSame(ProjectStatus::PendingReview, Project::firstOrFail()->status);
    }

    public function test_with_the_flag_a_posting_opens_immediately(): void
    {
        config(['projects.auto_approve' => true]);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->post(
                route('projects.store', ['current_team' => $client->currentTeam]),
                $this->payload(),
            )
            ->assertSessionHasNoErrors();

        $project = Project::firstOrFail();

        $this->assertSame(ProjectStatus::Open, $project->status);
        $this->assertNotNull($project->published_at);
    }

    public function test_the_flag_never_promotes_a_draft(): void
    {
        config(['projects.auto_approve' => true]);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        // Saving a draft is "not finished yet", not "publish this for me".
        $this->actingAs($client)
            ->post(
                route('projects.store', ['current_team' => $client->currentTeam]),
                $this->payload(['status' => ProjectStatus::Draft->value]),
            )
            ->assertSessionHasNoErrors();

        $project = Project::firstOrFail();

        $this->assertSame(ProjectStatus::Draft, $project->status);
        $this->assertNull($project->published_at);
    }

    public function test_a_posted_project_reaches_the_student_board_with_the_flag_on(): void
    {
        config(['projects.auto_approve' => true]);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $student = $this->verifiedStudent();

        $this->actingAs($client)
            ->post(
                route('projects.store', ['current_team' => $client->currentTeam]),
                $this->payload(['title' => 'Inventory System']),
            )
            ->assertSessionHasNoErrors();

        // No admin step in between — that is the whole point of the flag.
        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('projects.data', 1)
                ->where('projects.data.0.title', 'Inventory System')));
    }

    /**
     * A student cleared to apply for work.
     */
    private function verifiedStudent(): User
    {
        $student = User::factory()->student()->approved()->create();

        $student->studentCredentials()->create([
            'school' => 'City College of Technology',
            'disk' => 'local',
            'path' => 'credentials/'.$student->id.'.pdf',
            'original_name' => 'registration.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
            'checksum' => hash('sha256', (string) $student->id),
        ])->forceFill(['status' => CredentialStatus::Verified])->save();

        return $student->fresh();
    }

    /**
     * A posting that satisfies SaveProjectRequest.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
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
