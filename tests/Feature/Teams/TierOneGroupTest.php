<?php

namespace Tests\Feature\Teams;

use App\Enums\ProjectStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\ProjectRating;
use App\Models\School;
use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Recommendation\GeminiRecommendationService;
use App\Support\StudentGroup;
use App\Support\StudentTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Every Tier I student is a team, alone or with others (spec 2026-12-06).
 *
 * Clients find, rank and invite the group once, under its Group Name, with its
 * Group Description and the Group Skills of every member combined — never
 * capped at the 20 one student may list. The Project Manager represents it,
 * so invitations, messages and the MOA keep running through one account.
 *
 * Routes are pinned with an explicit current_team; see .ai/rules/feature.md.
 */
class TierOneGroupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_a_solo_tier_one_student_is_a_team(): void
    {
        $student = $this->student('Ana Reyes', ['Laravel', 'MySQL'], biography: 'I build booking systems.');
        $student->currentTeam->update(['name' => 'SDPC']);
        $client = $this->client();

        $group = StudentGroup::for($student->fresh());

        $this->assertNotNull($group);
        $this->assertSame('SDPC', $group->name());
        $this->assertSame(['Laravel', 'MySQL'], $group->skills()->pluck('name')->all());
        /* No Group Description written yet: the student's own stands in. */
        $this->assertSame('I build booking systems.', $group->description());

        $this->actingAs($student)
            ->get(route('teams.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.studentTier', StudentTier::TIER_ONE)
                ->where('auth.canManageTeam', true)
                ->where('group.name', 'SDPC')
                ->where('group.skills', ['Laravel', 'MySQL']));

        $this->actingAs($student)
            ->get(route('student.profile.edit', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('group.name', 'SDPC')
                ->where('group.canEditDescription', true));

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('students.data', 1)
                ->where('students.data.0.id', $student->id)
                ->where('students.data.0.name', 'SDPC')
                ->where('students.data.0.isTeam', true)
                ->where('students.data.0.memberCount', 1)
                ->where('students.data.0.description', 'I build booking systems.')));
    }

    public function test_a_multi_member_team_appears_once_with_every_members_skills_combined(): void
    {
        $lead = $this->student('Lead Student', $this->names('Lead', 12));
        $member = $this->student('Member Student', [...$this->names('Member', 12), 'Lead skill 1']);
        $this->join($lead, $member, StudentTeamRole::Programmer);
        $lead->currentTeam->update(['name' => 'Byte Builders']);
        $client = $this->client();

        $group = StudentGroup::for($member);

        /* 24 skills, past one student's cap of 20, with the shared one counted once. */
        $this->assertSame(24, $group->skills()->count());
        $this->assertTrue($group->representative->is($lead));
        $this->assertTrue(StudentGroup::for($lead)->representative->is($lead));
        $this->assertSame([$member->id], StudentGroup::hiddenMemberIds());

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('students.data', 1)
                ->where('students.data.0.id', $lead->id)
                ->where('students.data.0.name', 'Byte Builders')
                ->where('students.data.0.memberCount', 2)
                ->where('students.data.0.representative', 'Lead Student')
                ->where('students.data.0.skillCount', 24)
                ->has('students.data.0.skills', 4)));
    }

    public function test_recruit_search_finds_a_team_by_group_name_group_skill_and_member_school(): void
    {
        $lead = $this->student('Lead Student', ['Laravel']);
        $member = $this->student('Member Student', ['Flutter'], school: 'Northgate Institute of Technology');
        $this->join($lead, $member, StudentTeamRole::Programmer);
        $lead->currentTeam->update(['name' => 'Byte Builders']);
        $this->student('Somebody Else', ['Unity']);
        $client = $this->client();

        foreach (['Byte', 'Flutter', 'Northgate'] as $search) {
            $this->actingAs($client)
                ->get(route('recruit.index', ['current_team' => $client->currentTeam, 'search' => $search]))
                ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                    ->has('students.data', 1)
                    ->where('students.data.0.id', $lead->id)));
        }
    }

    public function test_a_members_profile_leads_to_the_team_and_invitations_go_through_the_representative(): void
    {
        $lead = $this->student('Lead Student', ['Laravel']);
        $member = $this->student('Member Student', ['Flutter']);
        $this->join($lead, $member, StudentTeamRole::Programmer);
        $client = $this->client();
        $posting = Project::factory()->create(['team_id' => $client->current_team_id, 'status' => ProjectStatus::Open]);

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $member]))
            ->assertRedirect(route('students.show', ['current_team' => $client->currentTeam, 'user' => $lead]));

        $this->actingAs($client)
            ->get(route('students.show', ['current_team' => $client->currentTeam, 'user' => $lead]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('group.name', $lead->currentTeam->name)
                ->where('group.skills', ['Flutter', 'Laravel'])
                ->has('group.members', 2)
                ->where('group.members.0.id', $lead->id)
                ->where('group.members.0.isRepresentative', true));

        $invite = route('projects.invitations.store', ['current_team' => $client->currentTeam, 'project' => $posting]);

        $this->actingAs($client)->post($invite, ['user_id' => $member->id])->assertSessionHasErrors([
            'user_id' => 'Member Student is on the team “'.$lead->currentTeam->name.'”. Invite the team through its profile instead.',
        ]);
        $this->actingAs($client)->post($invite, ['user_id' => $lead->id])->assertSessionHasNoErrors();

        $this->assertSame([$lead->id], $posting->applications()->pluck('user_id')->all());
    }

    public function test_the_project_manager_writes_the_group_description(): void
    {
        $lead = $this->student('Lead Student', ['Laravel'], biography: 'My own description.');
        $member = $this->student('Member Student', ['Flutter']);
        $this->join($lead, $member, StudentTeamRole::Programmer);
        $team = $lead->currentTeam;
        $client = $this->client();

        $this->actingAs($lead)
            ->patch(route('teams.description.update', $team), ['description' => 'We build school systems together.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('We build school systems together.', $team->fresh()->description);

        $this->actingAs($member)
            ->patch(route('teams.description.update', $team), ['description' => 'Hijacked.'])
            ->assertForbidden();

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->where('students.data.0.description', 'We build school systems together.')));

        /* Cleared, it falls back to the representative's own Description. */
        $this->actingAs($lead)
            ->patch(route('teams.description.update', $team), ['description' => ''])
            ->assertSessionHasNoErrors();

        $this->assertNull($team->fresh()->description);
        $this->assertSame('My own description.', StudentGroup::for($lead)->description());
    }

    public function test_a_member_editing_their_skills_changes_the_group_skills(): void
    {
        $lead = $this->student('Lead Student', ['Laravel']);
        $member = $this->student('Member Student', ['Flutter']);
        $this->join($lead, $member, StudentTeamRole::Programmer);

        $this->assertSame(['Flutter', 'Laravel'], StudentGroup::for($lead)->skills()->pluck('name')->all());

        $member->studentProfile->skills()->attach(Skill::factory()->create(['name' => 'Firebase', 'slug' => 'firebase']));

        $this->assertSame(['Firebase', 'Flutter', 'Laravel'], StudentGroup::for($lead)->skills()->pluck('name')->all());
    }

    public function test_a_tier_one_group_keeps_a_lead_when_its_project_manager_reached_tier_two(): void
    {
        $owner = $this->student('Veteran Owner', ['Laravel']);
        ProjectRating::factory()->create(['student_id' => $owner->id]);
        $first = $this->student('Unassigned Member', ['Vue']);
        $second = $this->student('Programmer Member', ['Flutter']);
        $this->join($owner, $first, null);
        $this->join($owner, $second, StudentTeamRole::Programmer);
        $client = $this->client();

        $group = StudentGroup::for($first);

        /* The Tier II owner is not part of the group; the Programmer outranks the unassigned member. */
        $this->assertTrue($group->representative->is($second));
        $this->assertSame(['Flutter', 'Vue'], $group->skills()->pluck('name')->all());
        $this->assertNull(StudentGroup::for($owner));

        $this->actingAs($client)
            ->get(route('recruit.index', ['current_team' => $client->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->loadDeferredProps('ranking', fn (AssertableInertia $reload) => $reload
                ->has('students.data', 2)
                ->where('students.data', fn ($cards): bool => collect($cards)->pluck('id')->sort()->values()->all() === collect([$owner->id, $second->id])->sort()->values()->all())));
    }

    public function test_gemini_is_shown_a_team_once_with_its_group_name_and_combined_skills(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);

        $lead = $this->student('Lead Student', ['Laravel']);
        $member = $this->student('Member Student', ['MySQL']);
        $this->join($lead, $member, StudentTeamRole::Programmer);
        $lead->currentTeam->update(['name' => 'Byte Builders', 'description' => 'We build stock systems.']);
        $solo = $this->student('Veteran Developer', ['React']);
        ProjectRating::factory()->create(['student_id' => $solo->id]);

        $client = $this->client();
        $project = Project::factory()->create([
            'team_id' => $client->current_team_id,
            'title' => 'Inventory System',
            'category' => 'Web application',
            'industry' => 'Retail',
            'description' => 'We need a Laravel and MySQL system to track what is in the stockroom.',
            'objectives' => 'Record stock in and stock out.',
            'status' => ProjectStatus::Open,
        ]);

        Http::fake(['*generativelanguage*' => Http::response(['candidates' => [[
            'content' => ['parts' => [['text' => json_encode(['matches' => []])]]],
        ]]])]);

        $this->app->make(GeminiRecommendationService::class)->scoresFor($project);

        Http::assertSent(function (Request $request) use ($lead, $member, $solo): bool {
            $text = $request->data()['contents'][0]['parts'][0]['text'] ?? '';
            $candidates = collect(json_decode(substr($text, strpos($text, "CANDIDATES:\n") + 12), true));
            $team = $candidates->firstWhere('id', $lead->id);
            $individual = $candidates->firstWhere('id', $solo->id);

            return $candidates->firstWhere('id', $member->id) === null
                && $team['candidate_type'] === 'student_team'
                && $team['group_name'] === 'Byte Builders'
                && $team['about'] === 'We build stock systems.'
                && $team['skills'] === ['Laravel', 'MySQL']
                && $individual['candidate_type'] === 'independent_developer'
                && ! isset($individual['group_name'])
                && str_contains($request->data()['systemInstruction']['parts'][0]['text'], 'student team');
        });
    }

    public function test_match_my_capstone_reads_the_whole_teams_stack(): void
    {
        config()->set('recommendations.driver', 'gemini');
        config()->set('gemini.api_key', 'test-key');
        config()->set('gemini.fallback_models', []);

        $lead = $this->student('Lead Student', ['Laravel']);
        $member = $this->student('Member Student', ['Arduino']);
        $this->join($lead, $member, StudentTeamRole::Programmer);
        $lead->currentTeam->update(['name' => 'Byte Builders']);

        Project::factory()->create(['status' => ProjectStatus::Open]);

        Http::fake(['*generativelanguage*' => Http::response(['candidates' => [[
            'content' => ['parts' => [['text' => json_encode(['matches' => []])]]],
        ]]])]);

        $this->app->make(GeminiRecommendationService::class)
            ->projectScoresForText('Smart parking', 'Sensors that count free slots.', $member);

        Http::assertSent(fn (Request $request): bool => str_contains($text = $request->data()['contents'][0]['parts'][0]['text'] ?? '', 'THEY BUILD AS A STUDENT TEAM')
            && str_contains($text, 'Byte Builders')
            && str_contains($text, 'Arduino')
            && str_contains($text, 'Laravel'));
    }

    /**
     * A Tier I student with a profile, skills and optionally a school.
     *
     * @param  list<string>  $skills
     */
    private function student(string $name, array $skills, ?string $biography = null, ?string $school = null): User
    {
        $student = User::factory()->student()->approved()->create(['name' => $name]);

        $profile = StudentProfile::factory()->for($student)->create([
            'biography' => $biography ?? 'I build web systems.',
            'school_id' => $school === null ? null : School::query()->firstOrCreate(['name' => $school], ['slug' => str($school)->slug()])->id,
        ]);

        foreach ($skills as $skill) {
            $profile->skills()->attach(Skill::query()->firstOrCreate(
                ['slug' => str($skill)->slug()->toString()],
                ['name' => $skill, 'type' => 'general', 'is_technology' => true],
            ));
        }

        return $student->fresh();
    }

    /**
     * Put the student on the lead's team, the way accepting an invitation does.
     */
    private function join(User $lead, User $member, ?StudentTeamRole $role): void
    {
        $member->currentTeam->members()->detach($member);
        $member->currentTeam->delete();

        $lead->currentTeam->members()->attach($member, [
            'role' => TeamRole::Member->value,
            'team_role' => $role?->value,
        ]);

        $member->forceFill(['current_team_id' => $lead->current_team_id])->save();
    }

    /**
     * @return list<string>
     */
    private function names(string $prefix, int $count): array
    {
        return array_map(fn (int $i): string => "{$prefix} skill {$i}", range(1, $count));
    }

    private function client(): User
    {
        return User::factory()->client()->approved()->verifiedBusiness()->create()->fresh();
    }
}
