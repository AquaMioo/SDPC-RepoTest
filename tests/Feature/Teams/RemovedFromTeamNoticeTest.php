<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Models\User;
use App\Notifications\Teams\RemovedFromTeam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Teams\Concerns\BuildsStudentTeams;
use Tests\TestCase;

/**
 * A student voted off a team is told so, instead of meeting a raw 403/404 on
 * their next click (spec 2026-12-02).
 *
 * They get a bell row (and a live pop-up, broadcast), and any visit to the old
 * team's pages lands on the Team page — which shows the team they are on now
 * — with the message. The old team's pages and actions stay closed to them.
 */
class RemovedFromTeamNoticeTest extends TestCase
{
    use BuildsStudentTeams, RefreshDatabase;

    private const MESSAGE = 'You have been removed from your team. You are no longer a member of this team.';

    public function test_the_removed_member_is_notified(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);

        $this->actingAs($leader)->delete(route('teams.members.destroy', [$team, $member]));

        $notification = $member->fresh()->notifications()->where('type', RemovedFromTeam::class)->first();

        $this->assertNotNull($notification);
        $this->assertSame($team->id, $notification->data['team_id']);
        $this->assertSame(self::MESSAGE, $notification->data['message']);

        $this->actingAs($member->fresh())
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recentNotifications.0.title', "You have been removed from {$team->name}")
                ->where('recentNotifications.0.body', 'You are no longer a member of this team.')
                ->where('recentNotifications.0.url', route('teams.index')));
    }

    public function test_the_old_teams_pages_send_them_to_the_team_page_with_the_message(): void
    {
        [$team, $leader, [$member]] = $this->studentTeam([StudentTeamRole::Programmer]);

        $this->actingAs($leader)->delete(route('teams.members.destroy', [$team, $member]));

        $member = $member->fresh();

        /* A page that was open on the old team: its dashboard, and the team window. */
        foreach ([route('dashboard', ['current_team' => $team->slug]), route('teams.edit', $team)] as $oldPage) {
            $this->actingAs($member)
                ->get($oldPage)
                ->assertRedirect(route('teams.index'))
                ->assertInertiaFlash('toast.type', 'warning')
                ->assertInertiaFlash('toast.message', self::MESSAGE);
        }

        /* The Team page shows where they are now: a team of their own. */
        $this->actingAs($member)
            ->get(route('teams.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('teams/index')
                ->has('teams', 1)
                ->where('teams.0.id', $member->current_team_id)
                ->where('membership.kind', 'created'));

        $this->assertNotSame($team->id, $member->current_team_id);
    }

    public function test_they_can_no_longer_act_on_the_old_team(): void
    {
        [$team, $leader, [$member, $other]] = $this->studentTeam([StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst]);

        foreach ([$leader, $other] as $voter) {
            $this->actingAs($voter)->delete(route('teams.members.destroy', [$team, $member]));
        }

        $this->assertFalse($member->fresh()->belongsToTeam($team->fresh()));

        /* Trying to vote on the old team is turned into the same notice, and changes nothing. */
        $this->actingAs($member->fresh())
            ->delete(route('teams.members.destroy', [$team, $other]))
            ->assertRedirect(route('teams.index'))
            ->assertInertiaFlash('toast.message', self::MESSAGE);

        $this->assertSame(0, $team->removalVotes()->count());
        $this->assertTrue($other->fresh()->belongsToTeam($team));
    }

    public function test_somebody_who_was_never_on_the_team_still_gets_a_403(): void
    {
        [$team] = $this->studentTeam([StudentTeamRole::Programmer]);
        $stranger = User::factory()->student()->approved()->create();

        $this->actingAs($stranger)
            ->get(route('teams.edit', $team))
            ->assertForbidden();
    }
}
