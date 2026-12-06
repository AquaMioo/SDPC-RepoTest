<?php

namespace Tests\Feature\Teams;

use App\Enums\AgreementStatus;
use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\ContractRequestStatus;
use App\Enums\ContractRequestType;
use App\Enums\ProjectStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Http\Middleware\EnsureStudentCanManageTeam;
use App\Models\Agreement;
use App\Models\Application;
use App\Models\ContractRequest;
use App\Models\Conversation;
use App\Models\Project;
use App\Models\ProjectRating;
use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Support\StudentGroup;
use App\Support\StudentTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A Tier II student is an independent developer (spec 2026-12-06).
 *
 * No Team section — the nav drops it and the team routes turn them away —
 * yet every {current_team} page keeps working, because the team record they
 * were on stays: their history is read through it. For new work they stand
 * alone: their agreements name no team, so former teammates are not locked
 * with them, counted against their slots, or seated in their chats, and they
 * are listed and matched under their own name and skills.
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class TierTwoIndependentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_a_tier_two_student_has_no_team_section(): void
    {
        $student = $this->tierTwo('Vera Santos');

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.studentTier', StudentTier::TIER_TWO)
                ->where('auth.canManageTeam', false));

        $this->actingAs($student)
            ->get(route('teams.index'))
            ->assertRedirect(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertiaFlash('toast.message', EnsureStudentCanManageTeam::MESSAGE);

        $this->actingAs($student)
            ->get(route('teams.edit', $student->currentTeam))
            ->assertRedirect(route('dashboard', ['current_team' => $student->currentTeam]));

        $this->actingAs($student)->getJson(route('teams.index'))->assertForbidden();

        $this->actingAs($student)
            ->patch(route('teams.update', $student->currentTeam), ['name' => 'New name'])
            ->assertForbidden();

        $this->actingAs($student)
            ->post(route('teams.manager.transfer', $student->currentTeam), ['user_id' => $student->id])
            ->assertForbidden();

        /* The team record stays: {current_team} still resolves through it. */
        $this->assertNotNull($student->fresh()->currentTeam);
    }

    public function test_every_current_team_page_still_works_for_a_tier_two_student(): void
    {
        $student = $this->tierTwo('Vera Santos');
        $team = $student->currentTeam;

        foreach ([
            route('dashboard', ['current_team' => $team]),
            route('student.board.index', ['current_team' => $team]),
            route('project-management', ['current_team' => $team]),
            route('agreements.index', ['current_team' => $team]),
            route('messages.index', ['current_team' => $team]),
            route('student.profile.edit', ['current_team' => $team]),
            route('profile.edit'),
        ] as $url) {
            $status = $this->actingAs($student)->get($url)->status();

            $this->assertLessThan(400, $status, "{$url} answered {$status}.");
        }

        $this->actingAs($student)
            ->get(route('student.profile.edit', ['current_team' => $team]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('group', null));
    }

    public function test_a_tier_two_student_works_alone_after_their_team_finishes_a_project(): void
    {
        $lead = $this->tierTwo('Lead Veteran');
        $teammate = $this->tierTwo('Teammate Veteran');
        $this->join($lead, $teammate, StudentTeamRole::Programmer);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create()->fresh();
        $project = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);

        $this->actingAs($client)
            ->post(route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $project]), ['user_id' => $lead->id])
            ->assertSessionHasNoErrors();
        $invitation = $project->applications()->sole();

        $this->actingAs($lead)
            ->post(route('student.applications.accept', ['current_team' => $lead->currentTeam, 'application' => $invitation]))
            ->assertSessionHasNoErrors();

        /* The agreement names no team: the build is the Tier II student's alone. */
        $agreement = Agreement::query()->where('application_id', $invitation->id)->sole();
        $this->assertNull($agreement->student_team_id);
        $this->assertTrue($invitation->fresh()->buildTeammates()->isEmpty());

        $this->assertTrue($lead->fresh()->isLockedToProject());
        $this->assertFalse($teammate->fresh()->isLockedToProject());
        $this->assertSame(0, StudentTier::activeProjects($teammate->fresh()));
        $this->assertFalse($lead->fresh()->currentTeam->isBuilding());

        $thread = Conversation::query()->where('project_id', $project->id)->where('user_id', $lead->id)->sole();
        $this->assertNull($thread->student_team_id);
        $this->assertFalse($thread->members()->whereKey($teammate->id)->exists());

        $teammate = $teammate->fresh();

        $this->actingAs($teammate)
            ->get(route('dashboard', ['current_team' => $teammate->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('projects', 0));
    }

    public function test_an_ongoing_build_the_team_signed_for_stays_the_whole_teams(): void
    {
        /* An older mixed team: a Tier I owner and a Tier II member holding the team's build. */
        $owner = $this->student('Tier One Owner');
        $veteran = $this->tierTwo('Tier Two Member');
        $this->join($owner, $veteran, StudentTeamRole::Programmer);

        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $project = Project::factory()->inProgress()->create(['team_id' => $client->current_team_id]);
        $application = Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $veteran->id,
            'status' => ApplicationStatus::Accepted,
            'source' => ApplicationSource::Invited,
        ]);
        Agreement::factory()->create([
            'project_id' => $project->id,
            'application_id' => $application->id,
            'team_id' => $client->current_team_id,
            'student_id' => $veteran->id,
            'student_team_id' => $owner->current_team_id,
        ]);

        $this->assertTrue($owner->fresh()->isLockedToProject());
        $this->assertSame(1, StudentTier::activeProjects($owner->fresh()));
        $this->assertTrue($owner->fresh()->currentTeam->isBuilding());
        $this->assertSame([$owner->id], $application->fresh()->buildTeammates()->pluck('id')->all());
    }

    public function test_a_tier_two_student_cannot_join_a_team(): void
    {
        $student = $this->tierTwo('Vera Santos');
        $lead = $this->student('Team Lead');

        $this->actingAs($lead)
            ->post(route('teams.invitations.store', $lead->currentTeam), [
                'email' => $student->email,
                'role' => StudentTeamRole::Programmer->value,
            ])
            ->assertSessionHasErrors([
                'email' => 'Vera Santos is Tier II, so they work as an independent developer and cannot join a team.',
            ]);

        /* One sent before they reached Tier II cannot pull them back in, and is not offered. */
        $invitation = TeamInvitation::query()->create([
            'team_id' => $lead->current_team_id,
            'email' => $student->email,
            'role' => TeamRole::Member,
            'team_role' => StudentTeamRole::Programmer,
            'invited_by' => $lead->id,
            'expires_at' => now()->addDays(3),
        ]);

        $this->actingAs($student)
            ->get(route('dashboard', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('pendingInvitations', 0));

        $this->actingAs($student)
            ->post(route('invitations.accept', ['current_team' => $student->currentTeam, 'invitation' => $invitation]))
            ->assertSessionHasErrors([
                'invitation' => 'You are Tier II now, so you work as an independent developer and cannot join a team.',
            ]);

        $this->assertFalse($student->fresh()->belongsToTeam($lead->currentTeam));
    }

    public function test_a_tier_two_student_is_listed_and_matched_as_an_individual(): void
    {
        $owner = $this->student('Tier One Owner', ['Laravel']);
        $veteran = $this->tierTwo('Vera Santos', ['Flutter'], biography: 'I build mobile apps on my own.');
        $this->join($owner, $veteran, StudentTeamRole::Programmer);
        $client = User::factory()->client()->approved()->verifiedBusiness()->create()->fresh();

        $this->assertNull(StudentGroup::for($veteran));
        /* Their Tier I teammate's group leaves them out of its Group Skills. */
        $this->assertSame(['Laravel'], StudentGroup::for($owner)->skills()->pluck('name')->all());

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam, 'sort' => 'name']))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('students.data', 2)
                ->where('students.data', function ($cards) use ($veteran): bool {
                    $card = collect($cards)->firstWhere('id', $veteran->id);

                    return $card['name'] === 'Vera Santos'
                        && $card['isTeam'] === false
                        && $card['description'] === 'I build mobile apps on my own.'
                        && collect($card['skills'])->all() === ['Flutter'];
                })));

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $veteran]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('group', null));
    }

    public function test_messages_show_no_team_banner_to_a_tier_two_student(): void
    {
        $student = $this->tierTwo('Vera Santos');
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();
        $project = Project::factory()->create(['team_id' => $client->current_team_id]);
        Application::factory()->create([
            'project_id' => $project->id,
            'user_id' => $student->id,
            'status' => ApplicationStatus::Accepted,
        ]);
        $thread = Conversation::create(['project_id' => $project->id, 'user_id' => $student->id]);

        $this->actingAs($student)
            ->get(route('messages.show', ['current_team' => $student->currentTeam, 'conversation' => $thread]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('group.needsTeam', false)
                ->where('group.canManage', false));
    }

    public function test_the_bulk_tier_lookup_agrees_with_the_one_student_answer(): void
    {
        $fresh = $this->student('New Student');
        $rated = $this->tierTwo('Rated Student');
        $signer = $this->student('Signer Student');
        Agreement::factory()->create(['student_id' => $signer->id, 'status' => AgreementStatus::Completed]);

        /* A build ended by an accepted termination never unlocks Tier II. */
        $terminated = $this->student('Terminated Student');
        $agreement = Agreement::factory()->create(['student_id' => $terminated->id, 'status' => AgreementStatus::Completed]);
        ProjectRating::factory()->create(['student_id' => $terminated->id, 'agreement_id' => $agreement->id]);
        ContractRequest::factory()->create([
            'subject_id' => $agreement->id,
            'type' => ContractRequestType::Termination,
            'status' => ContractRequestStatus::Accepted,
        ]);

        $students = collect([$fresh, $rated, $signer, $terminated]);

        $this->assertEqualsCanonicalizing(
            $students->filter(fn (User $student): bool => StudentTier::isTierTwo($student))->pluck('id')->all(),
            StudentTier::tierTwoIds($students->pluck('id')),
        );
        $this->assertEqualsCanonicalizing([$rated->id, $signer->id], StudentTier::tierTwoIds($students->pluck('id')));
    }

    /**
     * A Tier I student with a profile.
     *
     * @param  list<string>  $skills
     */
    private function student(string $name, array $skills = [], ?string $biography = null): User
    {
        $student = User::factory()->student()->approved()->create(['name' => $name]);

        $profile = StudentProfile::factory()->for($student)->create(['biography' => $biography ?? 'I build web systems.']);

        foreach ($skills as $skill) {
            $profile->skills()->attach(Skill::query()->firstOrCreate(
                ['slug' => str($skill)->slug()->toString()],
                ['name' => $skill, 'type' => 'general', 'is_technology' => true],
            ));
        }

        return $student->fresh();
    }

    /**
     * A student with one completed project, so Tier II.
     *
     * @param  list<string>  $skills
     */
    private function tierTwo(string $name, array $skills = [], ?string $biography = null): User
    {
        $student = $this->student($name, $skills, $biography);

        ProjectRating::factory()->create(['student_id' => $student->id]);

        $this->assertTrue(StudentTier::isTierTwo($student));

        return $student->fresh();
    }

    /**
     * Put the student on the lead's team, the way accepting an invitation did.
     */
    private function join(User $lead, User $member, StudentTeamRole $role): void
    {
        $member->currentTeam->members()->detach($member);
        $member->currentTeam->delete();

        $lead->currentTeam->members()->attach($member, [
            'role' => TeamRole::Member->value,
            'team_role' => $role->value,
        ]);

        $member->forceFill(['current_team_id' => $lead->current_team_id])->save();
    }
}
