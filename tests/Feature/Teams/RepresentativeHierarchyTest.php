<?php

namespace Tests\Feature\Teams;

use App\Actions\Teams\ChooseTeamRepresentative;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Teams\Concerns\BuildsStudentTeams;
use Tests\TestCase;

/**
 * Who represents a team next (spec 2026-12-02): Project Manager, Programmer,
 * Quality Assurance Specialist, System Analyst — or, when every eligible
 * member is Unassigned, the first one invited. Nobody who has left is picked.
 */
class RepresentativeHierarchyTest extends TestCase
{
    use BuildsStudentTeams, RefreshDatabase;

    public function test_the_highest_role_wins_whatever_the_join_order(): void
    {
        [$team, $leader, [$analyst, $tester, $programmer]] = $this->studentTeam([
            StudentTeamRole::SystemAnalyst,
            StudentTeamRole::QualityAssuranceSpecialist,
            StudentTeamRole::Programmer,
        ]);

        $choose = app(ChooseTeamRepresentative::class);

        /* With the Project Manager still eligible, they come first. */
        $this->assertSame($leader->id, $choose->handle($team)->user_id);

        $this->assertSame($programmer->id, $choose->handle($team, [$leader->id])->user_id);
        $this->assertSame($tester->id, $choose->handle($team, [$leader->id, $programmer->id])->user_id);
        $this->assertSame($analyst->id, $choose->handle($team, [$leader->id, $programmer->id, $tester->id])->user_id);
    }

    public function test_any_role_comes_before_an_unassigned_member(): void
    {
        [$team, $leader, [, $analyst]] = $this->studentTeam([null, StudentTeamRole::SystemAnalyst]);

        $this->assertSame($analyst->id, app(ChooseTeamRepresentative::class)->handle($team, [$leader->id])->user_id);
    }

    public function test_when_everyone_is_unassigned_the_first_invited_wins(): void
    {
        [$team, $leader] = $this->studentTeam([]);

        /* Invited first, but accepted last. */
        $earlyInvitee = User::factory()->student()->approved()->create();
        $lateInvitee = User::factory()->student()->approved()->create();

        $this->invite($team->id, $earlyInvitee, $leader, now()->subDays(5));
        $this->invite($team->id, $lateInvitee, $leader, now()->subDays(2));

        $team->members()->attach($lateInvitee, ['role' => TeamRole::Member->value]);
        $team->members()->attach($earlyInvitee, ['role' => TeamRole::Member->value]);

        $this->assertSame($earlyInvitee->id, app(ChooseTeamRepresentative::class)->handle($team->refresh(), [$leader->id])->user_id);
    }

    public function test_without_invitations_the_first_seated_unassigned_member_wins(): void
    {
        [$team, $leader, [$first, $second]] = $this->studentTeam([null, null]);

        $this->assertSame($first->id, app(ChooseTeamRepresentative::class)->handle($team, [$leader->id])->user_id);
        $this->assertNotSame($second->id, app(ChooseTeamRepresentative::class)->handle($team, [$leader->id])->user_id);
    }

    public function test_a_member_who_left_is_never_picked(): void
    {
        [$team, $leader, [$programmer, $tester]] = $this->studentTeam([
            StudentTeamRole::Programmer,
            StudentTeamRole::QualityAssuranceSpecialist,
        ]);

        $team->memberships()->where('user_id', $programmer->id)->delete();

        $this->assertSame($tester->id, app(ChooseTeamRepresentative::class)->handle($team->refresh(), [$leader->id])->user_id);
    }

    public function test_nobody_is_picked_when_nobody_else_is_on_the_team(): void
    {
        [$team, $leader] = $this->studentTeam([]);

        $this->assertNull(app(ChooseTeamRepresentative::class)->handle($team, [$leader->id]));
    }

    private function invite(int $teamId, User $invitee, User $inviter, mixed $at): void
    {
        $invitation = TeamInvitation::query()->create([
            'team_id' => $teamId,
            'email' => $invitee->email,
            'role' => TeamRole::Member,
            'invited_by' => $inviter->id,
            'expires_at' => now()->addDays(3),
            'accepted_at' => now(),
        ]);

        $invitation->forceFill(['created_at' => $at])->save();
    }
}
