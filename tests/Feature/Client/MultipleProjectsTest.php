<?php

namespace Tests\Feature\Client;

use App\Enums\AgreementStatus;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\AgreementMilestone;
use App\Models\Application;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Agreements\Concerns\StartsCollaboration;
use Tests\TestCase;

/**
 * A client running several projects at once (2026-11-28).
 *
 * Each project has its own MOA and its own Project Management workspace. The
 * agreement list shows all of them, Project Management switches between them
 * by ?agreement=, the dashboard lists every running project with its own
 * team, and nothing done on one touches another.
 */
class MultipleProjectsTest extends TestCase
{
    use RefreshDatabase, StartsCollaboration;

    public function test_a_client_holds_two_agreements_and_sees_both_listed(): void
    {
        [$client, $first, $second] = $this->twoProjects();

        $this->actingAs($client)
            ->get(route('agreements.index', ['current_team' => $client->currentTeam]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('agreements/index')
                ->has('agreements', 2)
                ->where('agreements', function ($rows) use ($first, $second): bool {
                    $rows = collect($rows)->keyBy('id');

                    $this->assertSame($first->student->name, $rows[$first->id]['counterparty']);
                    $this->assertSame($second->student->name, $rows[$second->id]['counterparty']);
                    $this->assertNotSame($rows[$first->id]['reference'], $rows[$second->id]['reference']);

                    return true;
                }));
    }

    public function test_project_management_switches_between_the_workspaces(): void
    {
        [$client, $first, $second] = $this->twoProjects();

        foreach ([$first, $second] as $agreement) {
            $this->actingAs($client)
                ->get(route('project-management', ['current_team' => $client->currentTeam, 'agreement' => $agreement->id]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('project-management/index')
                    ->has('agreements', 2)
                    ->where('agreement.id', $agreement->id)
                    ->where('agreement.projectTitle', $agreement->project->title)
                    ->etc());
        }
    }

    /**
     * A student pointed at somebody else's workspace lands on their own.
     */
    public function test_a_student_only_reaches_their_own_workspace(): void
    {
        [, $first, $second] = $this->twoProjects();
        $student = $first->student;

        $this->actingAs($student)
            ->get(route('project-management', ['current_team' => $student->currentTeam, 'agreement' => $second->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('agreements', 1)
                ->where('agreement.id', $first->id)
                ->etc());

        $this->actingAs($student)
            ->get(route('agreements.show', ['current_team' => $student->currentTeam, 'agreement' => $second]))
            ->assertForbidden();
    }

    public function test_the_dashboard_lists_every_running_project_with_its_own_team(): void
    {
        [$client, $first, $second] = $this->twoProjects();

        $this->actingAs($client)
            ->get(route('client.dashboard', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(function ($reload) use ($first, $second) {
                $props = $reload->toArray()['props'];

                $this->assertEqualsCanonicalizing(
                    [$first->id, $second->id],
                    collect($props['currentProjects'])->pluck('agreementId')->all(),
                );

                $team = collect($props['projectTeam'])->keyBy('name');
                $this->assertSame([$first->project->slug], $team[$first->student->name]['projects']);
                $this->assertSame([$second->project->slug], $team[$second->student->name]['projects']);
            }));
    }

    public function test_completing_one_project_leaves_the_other_running(): void
    {
        [$client, $first, $second] = $this->twoProjects();

        $this->actingAs($client)
            ->post(route('agreements.completion.store', $this->asParty($client, $first)), ['rating' => 5])
            ->assertSessionHasNoErrors();

        $this->assertSame(AgreementStatus::Completed, $first->refresh()->status);
        $this->assertSame(ProjectStatus::Completed, $first->project->refresh()->status);
        $this->assertSame(AgreementStatus::Active, $second->refresh()->status);
        $this->assertSame(ProjectStatus::InProgress, $second->project->refresh()->status);
    }

    /**
     * Recruit with several postings: "Invite to job" offers each one the
     * student is not on, an invitation lands on the posting picked, and
     * "Match my project" ranks against whichever posting the URL names.
     */
    public function test_recruit_handles_several_open_postings(): void
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create()->fresh();
        $student = User::factory()->student()->approved()->create();
        StudentProfile::factory()->for($student)->create();
        $postings = collect(['Booking Portal', 'Inventory System', 'Payroll Tool'])
            ->map(fn (string $title): Project => Project::factory()->create([
                'team_id' => $client->current_team_id,
                'created_by' => $client->id,
                'title' => $title,
                'status' => ProjectStatus::Open,
            ]));

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('invitableProjects', 3)
                ->where('invitableProjects.1.title', 'Inventory System')
                ->etc());

        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $postings[1]]), ['user_id' => $student->id])
            ->assertSessionHasNoErrors();

        $this->assertSame([$postings[1]->id], Application::query()->where('user_id', $student->id)->pluck('project_id')->all());

        /* The posting invited to is no longer offered; the other two still are. */
        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $student]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('invitableProjects', 2)
                ->where('invitableProjects', fn ($rows): bool => ! collect($rows)->contains('id', $postings[1]->id))
                ->etc());

        foreach ($postings as $posting) {
            $this->actingAs($client)
                ->get(route('recruit.index', ['current_team' => $client->currentTeam, 'project' => $posting->slug]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('context.title', $posting->title)->etc());
        }
    }

    /**
     * One business, two projects, each built by a different student under its own signed MOA.
     *
     * @return array{0: User, 1: Agreement, 2: Agreement}
     */
    private function twoProjects(): array
    {
        ['client' => $client, 'agreement' => $first] = $this->collaboration();

        $student = User::factory()->student()->approved()->create();
        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'title' => 'Booking Portal',
            'status' => ProjectStatus::InProgress,
        ]);
        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);
        $second = Agreement::factory()->active()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $client->current_team_id,
            'student_id' => $student->id,
        ]);
        AgreementMilestone::factory()->create(['agreement_id' => $second->id, 'position' => 1, 'title' => 'Turnover']);

        return [$client->refresh(), $first->load('student', 'project'), $second->load('student', 'project')];
    }
}
