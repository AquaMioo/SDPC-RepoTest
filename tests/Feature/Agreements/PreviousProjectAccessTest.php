<?php

namespace Tests\Feature\Agreements;

use App\Enums\AddendumStatus;
use App\Enums\AgreementStatus;
use App\Enums\StudentTeamRole;
use App\Models\Addendum;
use App\Models\Agreement;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Teams\Concerns\BuildsStudentTeams;
use Tests\TestCase;

/**
 * A student's earlier projects stay with the team that built them (spec
 * 2026-12-02).
 *
 * Teammates used to be found through the signer's CURRENT team, so a student
 * who finished a project and joined another team handed that new team every
 * old contract, MoA and addendum. Access now follows the team that did the
 * work (agreements.student_team_id), and for a completed project only the
 * people on that team by the day it was completed — enforced on the server.
 */
class PreviousProjectAccessTest extends TestCase
{
    use BuildsStudentTeams, RefreshDatabase;

    public function test_a_new_team_cannot_open_a_members_earlier_contract(): void
    {
        ['signer' => $signer, 'agreement' => $agreement, 'addendum' => $addendum] = $this->finishedProject();
        [$newTeam, $newLeader] = $this->studentTeam([]);
        $this->moveTo($signer, $newTeam);

        $this->assertFalse(Gate::forUser($newLeader)->allows('view', $agreement));
        $this->assertFalse(Gate::forUser($newLeader)->allows('viewProgress', $agreement));
        $this->assertFalse(Gate::forUser($newLeader)->allows('view', $addendum));

        $this->actingAs($newLeader)
            ->get(route('agreements.show', ['current_team' => $newTeam, 'agreement' => $agreement]))
            ->assertForbidden();

        $this->actingAs($newLeader)
            ->get(route('agreements.printable', ['current_team' => $newTeam, 'agreement' => $agreement]))
            ->assertForbidden();

        $this->actingAs($newLeader)
            ->get(route('agreements.addenda.show', ['current_team' => $newTeam, 'agreement' => $agreement, 'addendum' => $addendum]))
            ->assertForbidden();
    }

    public function test_the_earlier_project_is_not_listed_for_the_new_team(): void
    {
        ['signer' => $signer, 'agreement' => $agreement] = $this->finishedProject();
        [$newTeam, $newLeader] = $this->studentTeam([]);
        $this->moveTo($signer, $newTeam);

        $this->actingAs($newLeader)
            ->get(route('agreements.index', ['current_team' => $newTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agreements', fn ($rows): bool => ! collect($rows)->contains('id', $agreement->id)));

        $this->actingAs($newLeader)
            ->get(route('project-management', ['current_team' => $newTeam, 'agreement' => $agreement->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agreement', null)
                ->where('completedAgreements', []));
    }

    public function test_the_original_team_and_the_signer_keep_it(): void
    {
        ['signer' => $signer, 'teammate' => $teammate, 'team' => $team, 'agreement' => $agreement] = $this->finishedProject();
        [$newTeam] = $this->studentTeam([]);
        $this->moveTo($signer, $newTeam);

        /* The teammate who built it with them. */
        $this->actingAs($teammate)
            ->get(route('agreements.show', ['current_team' => $team, 'agreement' => $agreement]))
            ->assertOk();

        $this->actingAs($teammate)
            ->get(route('project-management', ['current_team' => $team, 'agreement' => $agreement->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('completedAgreements.0.id', $agreement->id));

        /* The signer themselves, from their new team. */
        $this->actingAs($signer->fresh())
            ->get(route('agreements.show', ['current_team' => $newTeam, 'agreement' => $agreement]))
            ->assertOk();

        /* The record itself is untouched. */
        $this->assertSame($team->id, $agreement->fresh()->student_team_id);
        $this->assertSame($signer->id, $agreement->fresh()->student_id);
    }

    public function test_somebody_who_joins_the_old_team_afterwards_does_not_get_it_either(): void
    {
        ['team' => $team, 'agreement' => $agreement] = $this->finishedProject();

        $latecomer = $this->joinTeam($team, StudentTeamRole::SystemAnalyst);

        $this->assertFalse(Gate::forUser($latecomer)->allows('view', $agreement));

        $this->actingAs($latecomer)
            ->get(route('agreements.show', ['current_team' => $team, 'agreement' => $agreement]))
            ->assertForbidden();
    }

    public function test_a_teammate_who_joins_during_an_ongoing_build_works_on_it(): void
    {
        [$team, $leader] = $this->studentTeam([]);
        [, $agreement] = $this->contractFor($leader);

        $newcomer = $this->joinTeam($team, StudentTeamRole::Programmer);

        $this->assertTrue(Gate::forUser($newcomer)->allows('view', $agreement));
        $this->assertTrue(Gate::forUser($newcomer)->allows('manageTasks', $agreement));
    }

    /**
     * A signer and a teammate who completed a project two weeks ago, with an
     * addendum on it.
     *
     * @return array{signer: User, teammate: User, team: Team, agreement: Agreement, addendum: Addendum}
     */
    private function finishedProject(): array
    {
        $this->travelTo(now()->subWeeks(3));

        [$team, $signer, [$teammate]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [, $agreement] = $this->contractFor($signer);

        $addendum = $agreement->addenda()->create([
            'sequence' => 1,
            'reference' => $agreement->reference.'-A1',
            'status' => AddendumStatus::Completed,
        ]);

        $this->travelBack();

        $agreement->update(['status' => AgreementStatus::Completed, 'completed_at' => now()->subWeeks(2)]);
        $agreement->project->update(['status' => 'completed', 'completed_at' => now()->subWeeks(2)]);

        return [
            'signer' => $signer->fresh(),
            'teammate' => $teammate->fresh(),
            'team' => $team->fresh(),
            'agreement' => $agreement->fresh(),
            'addendum' => $addendum->fresh(),
        ];
    }

    /**
     * The signer leaves their old team and joins another, the way JoinTeam leaves them.
     */
    private function moveTo(User $signer, Team $newTeam): void
    {
        $signer->teams()->detach();
        $newTeam->members()->attach($signer, ['role' => 'member', 'team_role' => StudentTeamRole::Programmer->value]);
        $signer->switchTeam($newTeam);
    }
}
