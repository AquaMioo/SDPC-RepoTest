<?php

namespace Tests\Feature\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The Team page fixes of 2026-12-03: role labels, the removal vote, the
 * representative appeal's layout — and the agreement's Signing As line.
 */
class TeamPageUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_members_read_programmer_specialist_and_quality_assurance(): void
    {
        $manager = User::factory()->student()->create();
        $team = $manager->currentTeam;
        $programmer = User::factory()->student()->create();
        $tester = User::factory()->student()->create();

        $team->members()->attach($programmer, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::Programmer->value]);
        $team->members()->attach($tester, ['role' => TeamRole::Member->value, 'team_role' => StudentTeamRole::QualityAssuranceSpecialist->value]);

        $this->actingAs($manager)
            ->get(route('teams.edit', $team))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('members', function ($members) use ($manager, $programmer, $tester): bool {
                    $labels = collect($members)->pluck('teamRoleLabel', 'id');

                    return $labels[$manager->id] === 'Project Manager'
                        && $labels[$programmer->id] === 'Programmer Specialist'
                        && $labels[$tester->id] === 'Quality Assurance';
                }));

        /* Only the labels moved: the stored values are the ones every existing row holds. */
        $this->assertSame('programmer', StudentTeamRole::Programmer->value);
        $this->assertSame('quality_assurance_specialist', StudentTeamRole::QualityAssuranceSpecialist->value);
        $this->assertSame('System Analyst', StudentTeamRole::SystemAnalyst->label());
    }

    public function test_the_vote_card_offers_no_yes_the_server_would_refuse(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/teams/index.tsx'));

        /* While the team is building a yes cannot pass; a no still closes the vote. */
        $this->assertStringContainsString('{!vote.teamIsBuilding && (', $page);
        $this->assertStringContainsString('!vote.viewerCanVote ?', $page);
    }

    public function test_the_team_window_does_not_reopen_a_vote_already_cast(): void
    {
        $window = (string) file_get_contents(resource_path('js/pages/teams/edit.tsx'));
        $modal = (string) file_get_contents(resource_path('js/components/remove-member-modal.tsx'));

        $this->assertStringContainsString('alreadyVotedOn.has(member.id)', $window);
        /* Leadership follows the role hierarchy (ChooseTeamRepresentative), not join order. */
        $this->assertStringNotContainsString('next member to have joined', $modal);
        $this->assertStringContainsString('the remaining member with the highest role leads it', $modal);
    }

    public function test_the_representative_appeal_explains_itself_and_what_follows(): void
    {
        $panel = (string) file_get_contents(resource_path('js/components/teams/representative-appeals.tsx'));

        $this->assertStringContainsString('data-test="representative-appeal-explainer"', $panel);
        $this->assertStringContainsString('When can you request a new representative?', $panel);
        $this->assertStringContainsString('Request a new representative', $panel);
        $this->assertStringContainsString('Appeal history', $panel);
        $this->assertStringContainsString('Takes over if approved', $panel);
        /* The endpoint and payload are the ones the appeal always used. */
        $this->assertStringContainsString('form.post(fileAppeal.url(teamSlug)', $panel);
        $this->assertStringContainsString('agreement_id: project.agreementId', $panel);
    }

    public function test_signing_as_is_a_fixed_value_not_a_field(): void
    {
        foreach ([
            'js/components/agreements/signature-form.tsx' => 'signature-account-name',
            'js/pages/agreements/addendum.tsx' => 'addendum-signature-account-name',
        ] as $file => $testId) {
            $source = (string) file_get_contents(resource_path($file));

            $this->assertMatchesRegularExpression('/<div\s+id="[a-z-]+"\s+role="note"[^>]*data-test="'.$testId.'"/', $source, $file);
            $this->assertDoesNotMatchRegularExpression('/<Input[^>]*data-test="'.$testId.'"/', $source, $file);
            $this->assertStringContainsString("pointerEvents: 'none'", $source, $file);
        }
    }
}
