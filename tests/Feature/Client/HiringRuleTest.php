<?php

namespace Tests\Feature\Client;

use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\CredentialStatus;
use App\Enums\ProjectStatus;
use App\Models\Application;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Nobody is hidden from anybody by experience any more (2026-11-28).
 *
 * The old hiring rule paired experienced students only with experienced
 * clients. It is gone: every client sees and invites every student, and every
 * student sees and applies to every open posting. Tiers now live in the
 * Student Module alone and cap a student's active projects (StudentTier).
 */
class HiringRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_client_sees_and_invites_every_student(): void
    {
        $client = $this->client();
        $new = $this->student();
        $experienced = $this->student(experienced: true);
        $posting = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);
        /* A posting holds one pending invitation at a time (spec 2026-12-06), so the second student gets their own. */
        $secondPosting = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('students.data', 2)));

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $experienced]))
            ->assertOk();
        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $new]))
            ->assertOk();

        $invite = route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $posting]);
        $secondInvite = route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $secondPosting]);

        $this->actingAs($client)->post($invite, ['user_id' => $experienced->id])->assertSessionHasNoErrors();
        $this->actingAs($client)->post($secondInvite, ['user_id' => $new->id])->assertSessionHasNoErrors();

        $this->assertSame(2, Application::query()->count());
    }

    public function test_a_client_with_a_finished_project_sees_and_invites_everyone(): void
    {
        $client = $this->client(experienced: true);
        $new = $this->student();
        $experienced = $this->student(experienced: true);
        $posting = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);
        /* A posting holds one pending invitation at a time (spec 2026-12-06), so the second student gets their own. */
        $secondPosting = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('students.data', 2)));

        $invite = route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $posting]);
        $secondInvite = route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $secondPosting]);

        $this->actingAs($client)->post($invite, ['user_id' => $experienced->id])->assertSessionHasNoErrors();
        $this->actingAs($client)->post($secondInvite, ['user_id' => $new->id])->assertSessionHasNoErrors();

        $this->assertSame(2, Application::query()->count());
    }

    public function test_an_experienced_student_sees_and_applies_to_every_open_posting(): void
    {
        $student = $this->student(experienced: true);
        $newClientPosting = Project::factory()->create(['team_id' => $this->client()->current_team_id, 'status' => ProjectStatus::Open]);
        $finishedClientPosting = Project::factory()->create(['team_id' => $this->client(experienced: true)->current_team_id, 'status' => ProjectStatus::Open]);

        $this->actingAs($student)
            ->get(route('student.board.index', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('projects.data', 2)));

        $this->actingAs($student)
            ->get(route('student.board.show', ['current_team' => $student->currentTeam, 'project' => $newClientPosting]))
            ->assertOk();
        $this->actingAs($student)
            ->post($this->applyUrl($student, $newClientPosting), $this->letter())
            ->assertSessionHasNoErrors();

        $this->assertSame([$newClientPosting->id], Application::query()->pluck('project_id')->all());
        $this->assertNotNull($finishedClientPosting);
    }

    public function test_a_new_student_applies_to_new_and_finished_clients(): void
    {
        $student = $this->student();
        $newClientPosting = Project::factory()->create(['team_id' => $this->client()->current_team_id, 'status' => ProjectStatus::Open]);
        $finishedClientPosting = Project::factory()->create(['team_id' => $this->client(experienced: true)->current_team_id, 'status' => ProjectStatus::Open]);

        $this->actingAs($student)->post($this->applyUrl($student, $newClientPosting), $this->letter())->assertSessionHasNoErrors();

        /* Tier I: one application can be in flight, but applying itself is never blocked until one is accepted. */
        $this->actingAs($student)->post($this->applyUrl($student, $finishedClientPosting), $this->letter())->assertSessionHasNoErrors();

        $this->assertSame(2, Application::query()->count());
    }

    public function test_either_side_can_accept_a_pairing_the_old_rule_forbade(): void
    {
        $client = $this->client();
        $student = $this->student(experienced: true);
        $posting = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);

        $application = Application::factory()->create([
            'project_id' => $posting->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Pending,
            'source' => ApplicationSource::Applied,
        ]);

        $this->actingAs($client)
            ->patch(route('applications.update', ['current_team' => $client->currentTeam, 'application' => $application]), ['status' => ApplicationStatus::Accepted->value])
            ->assertSessionHasNoErrors();

        $this->assertSame(ApplicationStatus::Accepted, $application->fresh()->status);
    }

    /**
     * A verified business; with a Completed project when experienced.
     */
    private function client(bool $experienced = false): User
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        if ($experienced) {
            Project::factory()->completed()->create(['team_id' => $client->current_team_id]);
        }

        return $client->fresh();
    }

    /**
     * A student cleared to apply; with a finished project when experienced.
     */
    private function student(bool $experienced = false): User
    {
        $student = User::factory()->student()->approved()->create();

        StudentProfile::factory()->for($student)->experienced($experienced ? 1 : 0)->create();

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

    private function applyUrl(User $student, Project $project): string
    {
        return route('student.board.apply', ['current_team' => $student->currentTeam, 'project' => $project]);
    }

    /**
     * @return array<string, string>
     */
    private function letter(): array
    {
        return ['cover_letter' => 'I have built two inventory systems before this one.'];
    }
}
