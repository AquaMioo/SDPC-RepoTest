<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\ProjectRating;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Support\StudentTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Tier I and Tier II students never share a team (spec 2026-12-03).
 *
 * A Tier I team invites only Tier I students and a Tier II team only Tier II.
 * The rule is held on the server at every door — sending an invitation,
 * accepting one, and the batch invite for both existing and new accounts —
 * so a request made straight to the endpoint cannot get round it.
 *
 * Since 2026-12-06 a Tier II student works alone and has no team to manage
 * at all (EnsureStudentCanManageTeam, JoinTeam::refusal), so only Tier I
 * students invite anybody; see TierTwoIndependentTest.
 */
class TierSeparatedTeamsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_a_tier_two_student_cannot_invite_anybody_onto_a_team(): void
    {
        $leader = $this->tierTwo();
        $newcomer = User::factory()->student()->create();

        /* No team management for a Tier II student (spec 2026-12-06). */
        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $leader->currentTeam), [
                'email' => $newcomer->email,
                'role' => StudentTeamRole::Programmer->value,
            ])
            ->assertForbidden();

        $this->assertDatabaseCount('team_invitations', 0);
    }

    public function test_a_tier_one_team_cannot_invite_a_tier_two_student(): void
    {
        $leader = User::factory()->student()->create();
        $veteran = $this->tierTwo();

        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $leader->currentTeam), [
                'email' => $veteran->email,
                'role' => StudentTeamRole::Programmer->value,
            ])
            ->assertSessionHasErrors('email');

        $this->assertDatabaseCount('team_invitations', 0);
    }

    public function test_students_of_the_same_tier_are_invited_as_before(): void
    {
        /* Tier I: a Tier II student has no team to invite into (spec 2026-12-06). */
        $leader = User::factory()->student()->approved()->create();
        $peer = User::factory()->student()->approved()->create();

        $this->actingAs($leader)
            ->post(route('teams.invitations.store', $leader->currentTeam), [
                'email' => $peer->email,
                'role' => StudentTeamRole::Programmer->value,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('team_invitations', ['email' => $peer->email]);
    }

    public function test_accepting_an_invitation_across_tiers_is_refused_with_a_reason(): void
    {
        $leader = $this->tierTwo();
        $newcomer = User::factory()->student()->create();

        /* Written straight to the table, as if sent before the rule or by hand. */
        $invitation = $this->inviteDirectly($leader->currentTeam, $leader, $newcomer);

        $this->actingAs($newcomer)
            ->post(route('invitations.accept', $invitation))
            ->assertSessionHasErrors([
                'invitation' => "You are Tier I, but \"{$leader->currentTeam->name}\" is a Tier II team. Tier I and Tier II students cannot be on the same team, so you can only join a Tier I team.",
            ]);

        $this->assertFalse($newcomer->fresh()->belongsToTeam($leader->currentTeam));
        $this->assertNull($invitation->fresh()->accepted_at);
    }

    public function test_the_batch_invite_refuses_an_existing_student_of_the_other_tier(): void
    {
        $leader = User::factory()->student()->approved()->create();
        $veteran = $this->tierTwo(['email' => 'veteran@sti.edu.ph']);

        $this->actingAs($leader)
            ->post(route('teams.members.batch', ['team' => $leader->currentTeam->slug]), ['members' => [
                ['username_or_email' => $veteran->email, 'role' => null],
            ]])
            ->assertSessionHasErrors('members.0.username_or_email');

        $this->assertFalse($veteran->fresh()->belongsToTeam($leader->currentTeam));
    }

    /*
     * Add Teammates no longer creates accounts (spec 2026-12-04): an address
     * nobody has registered is invited to sign up, and that sign up is a new
     * Tier I account — so a Tier II team still cannot invite one.
     */
    public function test_a_tier_two_team_cannot_invite_an_unregistered_address_through_add_teammates(): void
    {
        $leader = $this->tierTwo();

        /* No team management for a Tier II student at all (spec 2026-12-06). */
        $this->actingAs($leader)
            ->post(route('teams.members.batch', ['team' => $leader->currentTeam->slug]), ['members' => [
                ['username_or_email' => 'nina.cruz@sti.edu.ph', 'role' => null],
            ]])
            ->assertForbidden();

        $this->assertDatabaseMissing('team_invitations', ['email' => 'nina.cruz@sti.edu.ph']);
        $this->assertDatabaseMissing('users', ['email' => 'nina.cruz@sti.edu.ph']);
    }

    public function test_a_tier_one_team_still_invites_unregistered_addresses_through_add_teammates(): void
    {
        $leader = User::factory()->student()->approved()->create();

        $this->actingAs($leader)
            ->post(route('teams.members.batch', ['team' => $leader->currentTeam->slug]), ['members' => [
                ['username_or_email' => 'nina.cruz@sti.edu.ph', 'role' => null],
            ]])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('team_invitations', ['team_id' => $leader->current_team_id, 'email' => 'nina.cruz@sti.edu.ph']);
        $this->assertDatabaseMissing('users', ['email' => 'nina.cruz@sti.edu.ph']);
    }

    /**
     * A student with one genuinely completed project, so Tier II.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function tierTwo(array $attributes = []): User
    {
        $student = User::factory()->student()->approved()->create($attributes);

        ProjectRating::factory()->create(['student_id' => $student->id]);

        $this->assertSame(StudentTier::TIER_TWO, StudentTier::tier($student));

        return $student;
    }

    private function inviteDirectly(Team $team, User $leader, User $invitee): TeamInvitation
    {
        return TeamInvitation::query()->create([
            'team_id' => $team->id,
            'email' => $invitee->email,
            'role' => TeamRole::Member,
            'team_role' => StudentTeamRole::Programmer,
            'invited_by' => $leader->id,
            'expires_at' => now()->addDays(3),
        ]);
    }
}
