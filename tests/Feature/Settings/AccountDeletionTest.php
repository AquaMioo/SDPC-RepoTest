<?php

namespace Tests\Feature\Settings;

use App\Enums\AgreementStatus;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\ClientProfile;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Deleting your own account once your projects are finished.
 *
 * A completed project no longer holds the account (User::hasOngoingContract);
 * one still running does. What goes with the account follows the database:
 * its profile, its own team, and the completed project records it signed or
 * owns — nothing left behind pointing at nobody.
 */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_client_with_only_completed_projects_can_delete_their_account(): void
    {
        [$client, $student, $project, $agreement] = $this->completedBuild();
        $business = $client->currentTeam;
        $profileId = ClientProfile::query()->where('team_id', $business->id)->value('id');

        $this->actingAs($client)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertNull($client->fresh());

        /* The business goes with its only member: profile, posting and its completed record. */
        $this->assertNull(Team::withTrashed()->find($business->id));
        $this->assertNull(Project::withTrashed()->find($project->id));
        $this->assertNull($agreement->fresh());
        if ($profileId !== null) {
            $this->assertNull(ClientProfile::query()->find($profileId));
        }

        /* The student is untouched. */
        $this->assertNotNull($student->fresh());
        $this->assertNoTeamIsLeftWithoutMembers();
    }

    public function test_a_student_with_only_completed_projects_can_delete_their_account(): void
    {
        [$client, $student, $project, $agreement] = $this->completedBuild();
        $ownTeam = $student->currentTeam;

        $this->actingAs($student)
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertNull($student->fresh());
        $this->assertNull($agreement->fresh(), 'The completed record they signed goes with the account.');
        $this->assertNull(Team::withTrashed()->find($ownTeam->id), 'Their own team does not linger with nobody on it.');
        $this->assertSame(0, Application::query()->where('user_id', $student->id)->count());

        /* The client keeps their account and their posting. */
        $this->assertNotNull($client->fresh());
        $this->assertNotNull($project->fresh());
        $this->assertNoTeamIsLeftWithoutMembers();
    }

    public function test_an_ongoing_project_still_holds_the_account(): void
    {
        [$client, $student, , $agreement] = $this->completedBuild();
        $agreement->update(['status' => AgreementStatus::Active, 'completed_at' => null]);

        foreach ([$client, $student] as $party) {
            $this->actingAs($party)
                ->delete(route('profile.destroy'), ['password' => 'password'])
                ->assertSessionHasErrors('password');

            $this->assertNotNull($party->fresh());
        }
    }

    /**
     * A finished build: a client's posting, the student taken on, a completed agreement.
     *
     * @return array{0: User, 1: User, 2: Project, 3: Agreement}
     */
    private function completedBuild(): array
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $student = User::factory()->student()->approved()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'status' => ProjectStatus::Completed,
            'completed_at' => now(),
        ]);

        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        $agreement = Agreement::factory()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $client->current_team_id,
            'student_id' => $student->id,
            'status' => AgreementStatus::Completed,
            'completed_at' => now(),
        ]);

        return [$client->fresh(), $student->fresh(), $project, $agreement];
    }

    private function assertNoTeamIsLeftWithoutMembers(): void
    {
        $orphans = Team::withTrashed()
            ->whereNull('deleted_at')
            ->whereNotIn('id', DB::table('team_members')->select('team_id'))
            ->pluck('name');

        $this->assertEmpty($orphans->all(), 'Teams left with nobody on them: '.$orphans->implode(', '));
    }
}
