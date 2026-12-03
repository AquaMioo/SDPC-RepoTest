<?php

namespace Tests\Feature\Client;

use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Archiving and unarchiving a posting (spec 2026-12-04).
 *
 * Archived: off Student Module → Get Client, closed to applications and
 * invitations — enforced on the server, not only on the screen — but still
 * the client's to open and edit. Editing keeps it archived; only Unarchive
 * brings it back.
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class ArchivedPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_archived_posting_leaves_get_client_and_its_page(): void
    {
        [$client, $project] = $this->posting();
        $student = User::factory()->student()->approved()->create();

        $this->actingAs($client)->patch($this->url('projects.archive', $client, $project))->assertRedirect();

        $this->assertBoardTitles($student, []);

        $this->actingAs($student)
            ->get(route('student.board.show', ['current_team' => $student->currentTeam, 'project' => $project]))
            ->assertNotFound();

        $this->actingAs($student)
            ->post(route('student.board.apply', ['current_team' => $student->currentTeam, 'project' => $project]), [
                'cover_letter' => 'I would like to build this.',
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('applications', ['project_id' => $project->id]);
    }

    public function test_the_client_can_still_open_an_archived_posting_and_is_offered_unarchive(): void
    {
        [$client, $project] = $this->posting(['status' => ProjectStatus::Archived, 'applications_open' => false]);

        $this->actingAs($client)
            ->get($this->url('projects.index', $client))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('projects.data.0.slug', $project->slug)
                ->where('projects.data.0.status', ProjectStatus::Archived->value));

        $this->actingAs($client)
            ->get($this->url('projects.show', $client, $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('client/projects/show')
                ->where('project.isArchived', true)
                ->where('project.isArchivable', false)
                /* Edit, but no applications toggle: nobody can apply to it. */
                ->where('project.isEditable', false));

        $this->actingAs($client)
            ->get($this->url('projects.edit', $client, $project))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('client/projects/edit'));
    }

    public function test_editing_an_archived_posting_saves_the_changes_and_keeps_it_archived(): void
    {
        [$client, $project] = $this->posting(['status' => ProjectStatus::Archived, 'applications_open' => false]);
        $publishedAt = $project->published_at;

        /* The edit screen sends pending_review for anything that is not a draft. */
        $this->actingAs($client)
            ->patch($this->url('projects.update', $client, $project), $this->payload([
                'title' => 'Inventory System v2',
                'status' => ProjectStatus::PendingReview->value,
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $project->refresh();

        $this->assertSame('Inventory System v2', $project->title);
        $this->assertSame(ProjectStatus::Archived, $project->status);
        $this->assertFalse($project->applications_open);
        $this->assertTrue($publishedAt->equalTo($project->published_at));
        $this->assertBoardTitles(User::factory()->student()->approved()->create(), []);
    }

    public function test_editing_a_posting_archived_as_a_draft_does_not_stamp_it_published(): void
    {
        [$client, $project] = $this->posting([
            'status' => ProjectStatus::Archived,
            'applications_open' => false,
            'published_at' => null,
        ]);

        $this->actingAs($client)
            ->patch($this->url('projects.update', $client, $project), $this->payload(['status' => ProjectStatus::Draft->value]))
            ->assertSessionHasNoErrors();

        $this->assertSame(ProjectStatus::Archived, $project->refresh()->status);
        $this->assertNull($project->published_at);
    }

    public function test_unarchiving_puts_a_published_posting_back_on_get_client(): void
    {
        config(['projects.auto_approve' => true]);

        [$client, $project] = $this->posting(['title' => 'Inventory System']);
        $student = User::factory()->student()->approved()->create();

        $this->actingAs($client)->patch($this->url('projects.archive', $client, $project));
        $this->assertBoardTitles($student, []);

        $this->actingAs($client)
            ->patch($this->url('projects.unarchive', $client, $project))
            ->assertRedirect()
            ->assertInertiaFlash('toast.type', 'success');

        $project->refresh();

        $this->assertSame(ProjectStatus::Open, $project->status);
        $this->assertTrue($project->applications_open);
        $this->assertBoardTitles($student, ['Inventory System']);

        $this->actingAs($student)
            ->get(route('student.board.show', ['current_team' => $student->currentTeam, 'project' => $project]))
            ->assertOk();
    }

    public function test_unarchiving_follows_posting_review_when_it_is_switched_on(): void
    {
        config(['projects.auto_approve' => false]);

        [$client, $project] = $this->posting(['status' => ProjectStatus::Archived, 'applications_open' => false]);

        $this->actingAs($client)->patch($this->url('projects.unarchive', $client, $project))->assertRedirect();

        $this->assertSame(ProjectStatus::PendingReview, $project->refresh()->status);
    }

    public function test_a_posting_archived_as_a_draft_unarchives_as_a_draft(): void
    {
        [$client, $project] = $this->posting([
            'status' => ProjectStatus::Archived,
            'applications_open' => false,
            'published_at' => null,
        ]);

        $this->actingAs($client)->patch($this->url('projects.unarchive', $client, $project))->assertRedirect();

        $this->assertSame(ProjectStatus::Draft, $project->refresh()->status);
        $this->assertBoardTitles(User::factory()->student()->approved()->create(), []);
    }

    public function test_only_an_archived_posting_can_be_unarchived_and_only_by_its_business(): void
    {
        [$client, $open] = $this->posting();
        [, $foreign] = $this->posting(['status' => ProjectStatus::Archived]);

        $this->actingAs($client)->patch($this->url('projects.unarchive', $client, $open))->assertForbidden();
        $this->actingAs($client)->patch($this->url('projects.unarchive', $client, $foreign))->assertForbidden();

        $this->assertSame(ProjectStatus::Open, $open->refresh()->status);
        $this->assertSame(ProjectStatus::Archived, $foreign->refresh()->status);
    }

    public function test_unarchiving_is_refused_while_another_live_posting_has_the_same_title(): void
    {
        [$client, $archived] = $this->posting(['title' => 'Inventory System', 'status' => ProjectStatus::Archived]);
        Project::factory()->create(['team_id' => $client->current_team_id, 'title' => 'Inventory System']);

        $this->actingAs($client)
            ->patch($this->url('projects.unarchive', $client, $archived))
            ->assertRedirect()
            ->assertInertiaFlash('toast.type', 'error');

        $this->assertSame(ProjectStatus::Archived, $archived->refresh()->status);
    }

    public function test_a_student_cannot_be_invited_to_an_archived_posting(): void
    {
        Notification::fake();

        [$client, $project] = $this->posting(['status' => ProjectStatus::Archived, 'applications_open' => false]);
        $student = User::factory()->student()->approved()->create();

        $this->actingAs($client)
            ->post($this->url('projects.invitations.store', $client, $project), ['user_id' => $student->id])
            ->assertSessionHasErrors('user_id');

        $this->assertDatabaseMissing('applications', ['project_id' => $project->id]);
    }

    public function test_an_invitation_to_a_posting_archived_since_cannot_be_accepted_until_it_is_unarchived(): void
    {
        Notification::fake();
        config(['projects.auto_approve' => true]);

        [$client, $project] = $this->posting();
        $student = User::factory()->student()->approved()->create();
        StudentProfile::factory()->for($student)->create();

        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Pending,
            'source' => ApplicationSource::Invited,
        ]);

        $this->actingAs($client)->patch($this->url('projects.archive', $client, $project));

        $accept = fn () => $this->actingAs($student->fresh())
            ->post(route('student.applications.accept', ['current_team' => $student->currentTeam, 'application' => $application]));

        $accept()->assertSessionHasErrors('application');
        $this->assertSame(ApplicationStatus::Pending, $application->refresh()->status);

        $this->actingAs($client)->patch($this->url('projects.unarchive', $client, $project));

        $accept()->assertSessionHasNoErrors();
        $this->assertSame(ApplicationStatus::Accepted, $application->refresh()->status);
    }

    /**
     * The postings on a student's Get Client board, by title.
     *
     * @param  list<string>  $titles
     */
    private function assertBoardTitles(User $student, array $titles): void
    {
        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('projects.data', count($titles))
                ->where('projects.data', fn ($cards) => collect($cards)->pluck('title')->all() === $titles)));
    }

    /**
     * A verified business and one of its postings, open on the board unless told otherwise.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: Project}
     */
    private function posting(array $attributes = []): array
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'status' => ProjectStatus::Open,
            'applications_open' => true,
            ...$attributes,
        ]);

        return [$client->fresh(), $project->fresh()];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'title' => 'Inventory System',
            'description' => 'Replace the spreadsheet used across three branches.',
            'objectives' => 'Alert staff before stock runs out',
            'category' => 'Management / inventory system',
            'industry' => 'Retail & grocery',
            'skills' => ['Laravel'],
            'status' => ProjectStatus::PendingReview->value,
            ...$overrides,
        ];
    }

    private function url(string $name, User $client, ?Project $project = null): string
    {
        return route($name, array_filter([
            'current_team' => $client->currentTeam,
            'project' => $project,
        ]));
    }
}
