<?php

namespace Tests\Feature\Admin;

use App\Actions\Notifications\PresentNotification;
use App\Enums\ApplicationStatus;
use App\Enums\CredentialStatus;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Project;
use App\Models\User;
use App\Notifications\Client\ProjectStatusChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Posting review, and the whole chain it unblocks.
 *
 * A client publishes into pending_review and the student board only lists open
 * postings, so without this queue nothing a client writes ever reaches anyone.
 */
class AdminPostingReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_sees_the_queue(): void
    {
        Project::factory()->create(['status' => ProjectStatus::PendingReview]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/dashboard')
                ->has('postings', 1)
                ->where('postings.0.awaitingDecision', true));
    }

    public function test_the_standalone_postings_screen_is_gone(): void
    {
        // The queue lives on the dashboard overview now. The decision endpoint
        // stayed put; only the screen was folded in.
        $this->actingAs(User::factory()->admin()->create())
            ->get('/admin/postings')
            ->assertNotFound();
    }

    public function test_content_management_is_its_own_tab_again(): void
    {
        // Owner, 2026-10-07: the copy moved off the dashboard to its own tab.
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('content')
                ->has('postings'));

        $this->actingAs($admin)
            ->get(route('admin.content.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/content')
                ->has('content'));

        $this->actingAs(User::factory()->client()->approved()->create())
            ->get(route('admin.content.index'))
            ->assertForbidden();
    }

    public function test_a_draft_is_not_in_the_queue(): void
    {
        Project::factory()->create(['status' => ProjectStatus::Draft]);

        // A draft has not been submitted, so there is nothing to decide.
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('postings', 0));
    }

    public function test_a_client_can_not_reach_the_queue(): void
    {
        $this->actingAs(User::factory()->client()->approved()->create())
            ->get(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_a_student_can_not_reach_the_queue(): void
    {
        $this->actingAs(User::factory()->student()->approved()->create())
            ->get(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_approving_opens_the_posting_and_tells_the_client(): void
    {
        Notification::fake();

        // The posting has to belong to a team with someone in it, or there is
        // nobody for the approval to notify.
        $client = User::factory()->client()->approved()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'status' => ProjectStatus::PendingReview,
            'published_at' => null,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.dashboard'))
            ->patch(route('admin.postings.update', ['posting' => $project]), [
                'status' => ProjectStatus::Open->value,
            ])
            ->assertSessionHasNoErrors();

        $project->refresh();

        $this->assertSame(ProjectStatus::Open, $project->status);
        $this->assertNotNull($project->published_at);

        Notification::assertSentTo(
            $project->team->members,
            ProjectStatusChanged::class,
        );
    }

    /**
     * Remove replaced Close (owner, 2026-10-07): the posting is deleted and
     * the client is told why, in their notifications.
     */
    public function test_removing_deletes_the_posting_and_tells_the_client_why(): void
    {
        $client = User::factory()->client()->approved()->create();
        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'title' => 'Inventory System',
            'status' => ProjectStatus::PendingReview,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.dashboard'))
            ->delete(route('admin.postings.destroy', ['posting' => $project]), [
                'reason' => 'The brief asks for unpaid work outside the platform rules.',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.dashboard'));

        $this->assertSoftDeleted($project);

        $row = $client->fresh()->notifications()->sole();
        $this->assertSame('project.removed', $row->data['type']);
        $this->assertSame('Inventory System', $row->data['project_title']);
        $this->assertSame('The brief asks for unpaid work outside the platform rules.', $row->data['reason']);

        $line = app(PresentNotification::class)->handle($row, $client->currentTeam);
        $this->assertSame('Inventory System was removed by an administrator', $line['title']);
        $this->assertSame('Reason: The brief asks for unpaid work outside the platform rules.', $line['body']);
    }

    public function test_removing_needs_a_reason_and_only_reaches_postings_still_under_review(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $waiting = Project::factory()->create(['status' => ProjectStatus::PendingReview]);

        $this->actingAs($admin)
            ->from(route('admin.dashboard'))
            ->delete(route('admin.postings.destroy', ['posting' => $waiting]), ['reason' => ''])
            ->assertSessionHasErrors(['reason' => 'Tell the client why the posting is being removed.']);

        $this->assertNotSoftDeleted($waiting);

        /* A build under way ends through Complete project, never here. */
        $running = Project::factory()->inProgress()->create();

        $this->actingAs($admin)
            ->from(route('admin.dashboard'))
            ->delete(route('admin.postings.destroy', ['posting' => $running]), ['reason' => 'Spam.'])
            ->assertSessionHasErrors('reason');

        $this->assertNotSoftDeleted($running);

        $this->actingAs(User::factory()->client()->approved()->create())
            ->delete(route('admin.postings.destroy', ['posting' => $waiting]), ['reason' => 'Mine now.'])
            ->assertForbidden();

        Notification::assertNothingSent();
    }

    public function test_closing_takes_a_posting_back_off_the_board(): void
    {
        Notification::fake();

        $project = Project::factory()->create(['status' => ProjectStatus::Open]);

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.dashboard'))
            ->patch(route('admin.postings.update', ['posting' => $project]), [
                'status' => ProjectStatus::Closed->value,
            ]);

        $this->assertSame(ProjectStatus::Closed, $project->refresh()->status);
    }

    public function test_a_closed_posting_can_be_reopened(): void
    {
        Notification::fake();

        $project = Project::factory()->create(['status' => ProjectStatus::Closed]);

        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.dashboard'))
            ->patch(route('admin.postings.update', ['posting' => $project]), [
                'status' => ProjectStatus::Open->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(ProjectStatus::Open, $project->refresh()->status);
    }

    public function test_a_build_under_way_delivered_or_withdrawn_is_not_the_queues_to_change(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();

        // Reopening or closing a running build left Complete project refusing
        // it (sdpc.tech, 2026-10-04); the other two are not the board's either.
        foreach ([ProjectStatus::InProgress, ProjectStatus::Completed, ProjectStatus::Archived] as $status) {
            $project = Project::factory()->create(['status' => $status]);

            foreach ([ProjectStatus::Open, ProjectStatus::Closed] as $decision) {
                $this->actingAs($admin)
                    ->from(route('admin.dashboard'))
                    ->patch(route('admin.postings.update', ['posting' => $project]), [
                        'status' => $decision->value,
                    ])
                    ->assertSessionHasErrors('status');
            }

            $this->assertSame($status, $project->refresh()->status);
        }

        Notification::assertNothingSent();
    }

    public function test_the_queue_offers_decisions_only_on_postings_still_the_boards(): void
    {
        Project::factory()->pendingReview()->create();
        Project::factory()->inProgress()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('postings.0.status', ProjectStatus::PendingReview->value)
                ->where('postings.0.isModeratable', true)
                ->where('postings.1.status', ProjectStatus::InProgress->value)
                ->where('postings.1.isModeratable', false));
    }

    public function test_an_administrator_can_not_set_an_arbitrary_status(): void
    {
        $project = Project::factory()->create(['status' => ProjectStatus::PendingReview]);

        // Completing a project is the client's call, not a review decision.
        $this->actingAs(User::factory()->admin()->create())
            ->from(route('admin.dashboard'))
            ->patch(route('admin.postings.update', ['posting' => $project]), [
                'status' => ProjectStatus::Completed->value,
            ])
            ->assertSessionHasErrors('status');

        $this->assertSame(ProjectStatus::PendingReview, $project->refresh()->status);
    }

    public function test_the_dashboard_carries_everything_the_client_entered_for_the_details_popup(): void
    {
        $description = str_repeat('Replace the spreadsheet used across three branches. ', 8);

        $project = Project::factory()->create([
            'status' => ProjectStatus::Open,
            'title' => 'Inventory System',
            'description' => $description,
            'objectives' => "Record stock in and out.\nFlag low stock.",
            'category' => 'Management / inventory system',
            'industry' => 'Retail',
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('postings.0.slug', $project->slug)
                /* The card keeps its short version; the popup gets the whole of it. */
                ->where('postings.0.fullDescription', $description)
                ->where('postings.0.objectives', "Record stock in and out.\nFlag low stock.")
                ->where('postings.0.industry', 'Retail')
                ->where('postings.0.category', 'Management / inventory system'));
    }

    public function test_the_details_popup_has_each_field_it_shows_for_a_new_category_posting(): void
    {
        $project = Project::factory()->create([
            'status' => ProjectStatus::Open,
            'category' => 'AR / VR & 3D interactive systems',
            'industry' => 'Education',
            'description' => 'An AR guide for our museum visitors.',
            'objectives' => 'Show each exhibit in 3D.',
            'published_at' => now()->subDays(2),
        ]);

        /*
         * Status, Category, Industry, Published, Project description and
         * Objectives. The popup no longer has a Skills section; the row's
         * chips still read `skills`, so the payload keeps it.
         */
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('postings.0.slug', $project->slug)
                ->where('postings.0.status', 'open')
                ->where('postings.0.statusLabel', ProjectStatus::Open->label())
                ->where('postings.0.category', 'AR / VR & 3D interactive systems')
                ->where('postings.0.industry', 'Education')
                ->where('postings.0.publishedAt', '2 days ago')
                ->where('postings.0.fullDescription', 'An AR guide for our museum visitors.')
                ->where('postings.0.objectives', 'Show each exhibit in 3D.')
                ->has('postings.0.skills'));
    }

    public function test_the_whole_chain_from_posting_to_application_works(): void
    {
        Notification::fake();

        /* The reviewed workflow, which projects.auto_approve=false brings back. */
        config(['projects.auto_approve' => false]);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $student = $this->verifiedStudent();
        $admin = User::factory()->admin()->create();

        // 1. The client publishes.
        $this->actingAs($client)
            ->post(route('projects.store', ['current_team' => $client->currentTeam]), [
                'title' => 'Inventory System',
                'description' => 'Replace the spreadsheet used across three branches.',
                'category' => 'Management / inventory system',
                'skills' => ['Laravel'],
                'status' => ProjectStatus::PendingReview->value,
            ])
            ->assertSessionHasNoErrors();

        $project = Project::firstOrFail();

        // 2. Before review, no student can see it.
        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload->has('projects.data', 0)));

        // 3. The administrator approves it.
        $this->actingAs($admin)
            ->from(route('admin.dashboard'))
            ->patch(route('admin.postings.update', ['posting' => $project]), [
                'status' => ProjectStatus::Open->value,
            ])
            ->assertSessionHasNoErrors();

        // 4. Now it is on the student's board.
        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('projects.data', 1)
                ->where('projects.data.0.title', 'Inventory System')));

        // 5. And the student can apply to it.
        $this->actingAs($student)
            ->from(route('student.board.show', [
                'current_team' => $student->currentTeam,
                'project' => $project,
            ]))
            ->post(route('student.board.apply', [
                'current_team' => $student->currentTeam,
                'project' => $project,
            ]), ['cover_letter' => 'I have built two inventory systems for shops nearby.'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('applications', [
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Pending->value,
        ]);

        // 6. And the client sees the applicant.
        $this->actingAs($client)
            ->get(route('projects.applicants.index', [
                'current_team' => $client->currentTeam,
                'project' => $project,
            ]))
            ->assertOk();

        $this->assertSame(1, Application::count());
    }

    /**
     * A student an administrator has cleared to apply for work.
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
}
