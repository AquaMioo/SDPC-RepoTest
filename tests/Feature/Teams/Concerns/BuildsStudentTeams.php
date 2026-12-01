<?php

namespace Tests\Feature\Teams\Concerns;

use App\Enums\AgreementStatus;
use App\Enums\AgreementTemplate;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;

/**
 * Student teams and the contracts they build, for the representative and
 * membership tests.
 */
trait BuildsStudentTeams
{
    /**
     * A leader (owner and Project Manager) and the members joined after them,
     * each with the role given (null = Unassigned), in that order.
     *
     * Every member joins the way JoinTeam leaves them: on the leader's team,
     * with their own solo team gone.
     *
     * @param  list<StudentTeamRole|null>  $roles
     * @return array{0: Team, 1: User, 2: list<User>}
     */
    protected function studentTeam(array $roles): array
    {
        $leader = User::factory()->student()->approved()->create();
        $team = $leader->currentTeam;
        $members = [];

        foreach ($roles as $role) {
            $members[] = $this->joinTeam($team, $role);
        }

        return [$team->refresh(), $leader->refresh(), $members];
    }

    /**
     * One more student on the team, with the role given.
     */
    protected function joinTeam(Team $team, ?StudentTeamRole $role = null): User
    {
        $member = User::factory()->student()->approved()->create();
        $ownTeam = $member->currentTeam;

        $team->members()->attach($member, ['role' => TeamRole::Member->value, 'team_role' => $role?->value]);
        $member->switchTeam($team);
        $ownTeam->memberships()->delete();
        $ownTeam->delete();

        return $member->refresh();
    }

    /**
     * A client's contract with the student, as the team's representative.
     *
     * Active: both signed, the project in progress. Draft or Awaiting
     * signatures: accepted but the MoA not yet signed, the posting still open.
     * Either way the team is on a build (Team::isBuilding).
     *
     * @return array{0: User, 1: Agreement}
     */
    protected function contractFor(User $representative, AgreementStatus $status = AgreementStatus::Active, ?User $client = null): array
    {
        $client ??= User::factory()->client()->verifiedBusiness()->create();

        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'created_by' => $client->id,
            'status' => $status === AgreementStatus::Active ? ProjectStatus::InProgress : ProjectStatus::Open,
        ]);

        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $representative->id,
            'status' => ApplicationStatus::Accepted,
        ]);

        $agreement = Agreement::factory()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $client->current_team_id,
            'student_id' => $representative->id,
            'status' => $status,
            'activated_at' => $status === AgreementStatus::Active ? now() : null,
            /* Every agreement drafted today reads as the SDPC Memorandum of Agreement. */
            'template' => AgreementTemplate::SdpcMemorandum,
            'moa_revision' => config('agreements.sdpc_memorandum.revision'),
        ]);

        return [$client->refresh(), $agreement->refresh()];
    }
}
