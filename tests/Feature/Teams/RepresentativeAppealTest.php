<?php

namespace Tests\Feature\Teams;

use App\Enums\AgreementParty;
use App\Enums\AgreementStatus;
use App\Enums\AppealStatus;
use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Agreement;
use App\Models\AgreementSignature;
use App\Models\Membership;
use App\Models\RepresentativeAppeal;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Teams\RepresentativeAppealDecided;
use App\Notifications\Teams\RepresentativeAppealFiled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Teams\Concerns\BuildsStudentTeams;
use Tests\TestCase;

/**
 * Replacing a team representative who left, abandoned the team or became
 * unavailable (spec 2026-12-02).
 *
 * A remaining member appeals to the client; nothing changes until the client
 * approves. The replacement is chosen by the hierarchy (Project Manager,
 * Programmer, Quality Assurance Specialist, System Analyst, else the first
 * invited) and then, depending on the MoA:
 *
 * - not yet signed — the MoA is updated to name the new representative, who
 *   is the one to sign it;
 * - already signed — the signed MoA keeps its original signer and signature,
 *   and the new representative handles future addenda and extensions.
 */
class RepresentativeAppealTest extends TestCase
{
    use BuildsStudentTeams, RefreshDatabase;

    private const REASON = 'Our representative dropped the course and has not answered in three weeks.';

    public function test_a_remaining_member_files_an_appeal_and_the_client_is_told(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader);

        $this->actingAs($programmer)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => self::REASON])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.type', 'success');

        $appeal = RepresentativeAppeal::query()->sole();

        $this->assertSame(AppealStatus::Pending, $appeal->status);
        $this->assertSame($agreement->id, $appeal->agreement_id);
        $this->assertSame($team->id, $appeal->team_id);
        $this->assertSame($leader->id, $appeal->representative_id);
        $this->assertSame($programmer->id, $appeal->submitted_by);
        $this->assertSame(self::REASON, $appeal->reason);

        /* Filing changes nothing yet. */
        $this->assertTrue($leader->fresh()->ownsTeam($team));
        $this->assertSame($leader->id, $agreement->fresh()->currentRepresentativeId());

        $this->assertSame(1, $client->notifications()->where('type', RepresentativeAppealFiled::class)->count());

        /* The team sees it waiting. */
        $this->actingAs($programmer)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('representativeProjects.0.agreementId', $agreement->id)
                ->where('representativeProjects.0.representativeName', $leader->name)
                ->where('representativeProjects.0.canAppeal', false)
                ->where('representativeProjects.0.appealBlockedBecause', 'An appeal for this project is already waiting for the client.')
                ->where('representativeProjects.0.appeals.0.status', 'pending')
                ->where('representativeProjects.0.appeals.0.reason', self::REASON));

        /* The client reviews it on their Team page, with who would take over. */
        $this->actingAs($client)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('representativeAppeals.0.id', $appeal->id)
                ->where('representativeAppeals.0.reason', self::REASON)
                ->where('representativeAppeals.0.representativeName', $leader->name)
                ->where('representativeAppeals.0.submittedBy', $programmer->name)
                ->where('representativeAppeals.0.candidate.name', $programmer->name)
                ->where('representativeAppeals.0.candidate.role', 'Programmer Specialist')
                ->where('representativeAppeals.0.canDecide', true));
    }

    public function test_only_a_remaining_member_may_appeal(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [, $agreement] = $this->contractFor($leader);
        $outsider = User::factory()->student()->approved()->create();

        /* The representative themselves. */
        $this->actingAs($leader)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => self::REASON])
            ->assertSessionHasErrors('reason');

        /* Somebody not on the team. */
        $this->actingAs($outsider)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => self::REASON])
            ->assertForbidden();

        /* A reason is required. */
        $this->actingAs($programmer)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(0, RepresentativeAppeal::query()->count());
    }

    public function test_one_appeal_waits_at_a_time_and_only_for_an_ongoing_project(): void
    {
        [$team, $leader, [$programmer, $analyst]] = $this->studentTeam([StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst]);
        [, $agreement] = $this->contractFor($leader);

        $this->actingAs($programmer)->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => self::REASON]);

        $this->actingAs($analyst)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => self::REASON])
            ->assertSessionHasErrors(['reason' => 'An appeal for this project is already waiting for the client.']);

        [, $finished] = $this->contractFor($leader, AgreementStatus::Completed);

        $this->actingAs($analyst)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $finished->id, 'reason' => self::REASON])
            ->assertSessionHasErrors(['reason' => 'Only a project that is still ongoing can have its representative replaced.']);

        $this->assertSame(1, RepresentativeAppeal::query()->count());
    }

    public function test_before_the_moa_is_signed_approval_puts_the_new_representative_on_it(): void
    {
        [$team, $leader, [$analyst, $programmer]] = $this->studentTeam([StudentTeamRole::SystemAnalyst, StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader, AgreementStatus::AwaitingSignatures);
        $appeal = $this->appeal($team, $analyst, $agreement);

        $this->actingAs($client)
            ->post(route('representative-appeals.approve', $appeal))
            ->assertInertiaFlash('toast.type', 'success');

        $agreement->refresh();
        $appeal->refresh();

        /* The Programmer outranks the System Analyst who filed it. */
        $this->assertSame(AppealStatus::Granted, $appeal->status);
        $this->assertSame($programmer->id, $appeal->replacement_id);
        $this->assertSame(RepresentativeAppeal::BEFORE_SIGNING, $appeal->scenario);
        $this->assertSame($client->id, $appeal->decided_by);

        /* The MoA names the new representative, and they are the one who signs. */
        $this->assertSame($programmer->id, $agreement->student_id);
        $this->assertNull($agreement->representative_id);
        $this->assertSame(AgreementStatus::AwaitingSignatures, $agreement->status);

        $this->actingAs($programmer)
            ->get(route('agreements.contract', ['current_team' => $programmer->currentTeam, 'agreement' => $agreement]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agreement.moa.ca2', $programmer->name)
                ->where('agreement.moa.ca2Representative', $programmer->name)
                ->where('agreement.moa.signatories.student.printName', $programmer->name));

        $this->assertTrue(Gate::forUser($programmer)->allows('sign', $agreement));
        $this->assertFalse(Gate::forUser($leader->fresh())->allows('sign', $agreement));

        /* The team role moves too: the new representative leads the team as its Project Manager. */
        $this->assertTrue($programmer->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(StudentTeamRole::ProjectManager, $this->membership($team, $programmer)->team_role);
        $this->assertSame(TeamRole::Member, $this->membership($team, $leader)->role);
    }

    public function test_before_full_signing_a_signature_already_given_stays_on_its_version(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader, AgreementStatus::AwaitingSignatures);

        AgreementSignature::factory()->create([
            'agreement_id' => $agreement->id,
            'user_id' => $leader->id,
            'party' => AgreementParty::Student,
            'signed_name' => $leader->name,
        ]);

        $appeal = $this->appeal($team, $programmer, $agreement);

        $this->actingAs($client)->post(route('representative-appeals.approve', $appeal));

        $agreement->refresh();

        /* The version the old representative signed keeps that signature, unchanged. */
        $this->assertSame(AgreementStatus::Superseded, $agreement->status);
        $this->assertSame($leader->id, $agreement->student_id);
        $this->assertSame($leader->name, $agreement->signatures()->sole()->signed_name);

        /* The next version names the new representative, unsigned. */
        $next = Agreement::query()->findOrFail($agreement->superseded_by);
        $this->assertSame($programmer->id, $next->student_id);
        $this->assertSame($agreement->version + 1, $next->version);
        $this->assertSame(0, $next->signatures()->count());
        $this->assertSame($team->id, $next->student_team_id);
    }

    public function test_after_the_moa_is_signed_the_original_signature_is_kept(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader);

        $signatures = collect([
            AgreementSignature::factory()->client()->create(['agreement_id' => $agreement->id, 'user_id' => $client->id, 'signed_name' => $client->name]),
            AgreementSignature::factory()->create(['agreement_id' => $agreement->id, 'user_id' => $leader->id, 'signed_name' => $leader->name]),
        ]);

        $appeal = $this->appeal($team, $programmer, $agreement);

        $this->actingAs($client)->post(route('representative-appeals.approve', $appeal));

        $agreement->refresh();

        $this->assertSame(RepresentativeAppeal::AFTER_SIGNING, $appeal->fresh()->scenario);

        /* The signed MoA is the historical record: same signer, same signatures, same status. */
        $this->assertSame($leader->id, $agreement->student_id);
        $this->assertSame(AgreementStatus::Active, $agreement->status);
        $this->assertSame(
            $signatures->map(fn (AgreementSignature $signature): array => [$signature->id, $signature->user_id, $signature->signed_name])->all(),
            $agreement->signatures()->orderBy('id')->get()->map(fn (AgreementSignature $signature): array => [$signature->id, $signature->user_id, $signature->signed_name])->all(),
        );

        /* The current representative is the replacement. */
        $this->assertSame($programmer->id, $agreement->representative_id);
        $this->assertTrue($agreement->currentRepresentative()->is($programmer));
        $this->assertTrue($programmer->fresh()->ownsTeam($team->fresh()));

        /* Both shown, never confused: the MoA keeps who signed, the screen says who represents the team now. */
        $this->actingAs($client)
            ->get(route('agreements.contract', ['current_team' => $client->currentTeam, 'agreement' => $agreement]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('agreement.student.name', $leader->name)
                ->where('agreement.moa.ca2Representative', $leader->name)
                ->where('agreement.moa.signatories.student.printName', $leader->name)
                ->where('agreement.currentRepresentative.name', $programmer->name));
    }

    public function test_after_signing_future_addenda_use_the_new_representative(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader);
        $appeal = $this->appeal($team, $programmer, $agreement);

        $this->actingAs($client)->post(route('representative-appeals.approve', $appeal));

        $agreement->refresh();

        /* The new representative acts for the team on the running contract; the original signer no longer does. */
        $this->assertTrue(Gate::forUser($programmer)->allows('terminate', $agreement));
        $this->assertFalse(Gate::forUser($leader->fresh())->allows('terminate', $agreement));

        $addendum = $agreement->addenda()->create([
            'sequence' => 1,
            'reference' => $agreement->reference.'-A1',
            'status' => 'draft',
        ]);

        /* CA1, the Student Team Lead on the extension, is the new representative. */
        $this->assertTrue($addendum->fresh()->studentRepresentative()->is($programmer));
        $this->assertTrue(Gate::forUser($programmer)->allows('sign', $addendum->fresh()));
        $this->assertFalse(Gate::forUser($leader->fresh())->allows('sign', $addendum->fresh()));
    }

    public function test_rejecting_changes_nothing_and_the_team_is_told(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader);
        $appeal = $this->appeal($team, $programmer, $agreement);

        $this->actingAs($client)
            ->post(route('representative-appeals.reject', $appeal))
            ->assertInertiaFlash('toast.type', 'success');

        $this->assertSame(AppealStatus::Denied, $appeal->fresh()->status);
        $this->assertSame($leader->id, $agreement->fresh()->currentRepresentativeId());
        $this->assertTrue($leader->fresh()->ownsTeam($team->fresh()));

        foreach ([$leader, $programmer] as $student) {
            $this->assertSame(1, $student->notifications()->where('type', RepresentativeAppealDecided::class)->count());
        }

        $this->actingAs($programmer)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('representativeProjects.0.appeals.0.status', 'denied')
                ->where('representativeProjects.0.canAppeal', true));
    }

    public function test_approving_notifies_the_team_with_the_new_representative(): void
    {
        [$team, $leader, [$programmer, $analyst]] = $this->studentTeam([StudentTeamRole::Programmer, StudentTeamRole::SystemAnalyst]);
        [$client, $agreement] = $this->contractFor($leader);
        $appeal = $this->appeal($team, $analyst, $agreement);

        $this->actingAs($client)->post(route('representative-appeals.approve', $appeal));

        foreach ([$leader, $programmer, $analyst] as $student) {
            $this->assertSame(1, $student->notifications()->where('type', RepresentativeAppealDecided::class)->count());
        }

        $this->actingAs($analyst)
            ->get(route('teams.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recentNotifications', fn ($rows): bool => collect($rows)->contains(
                    fn (array $row): bool => str_contains($row['title'], "approved replacing {$leader->name}")
                        && str_contains((string) $row['body'], "{$programmer->name} represents the team now")
                        && $row['url'] === route('teams.index').'#representative-appeals',
                )));
    }

    public function test_only_the_client_on_the_contract_may_decide(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [, $agreement] = $this->contractFor($leader);
        $appeal = $this->appeal($team, $programmer, $agreement);

        $otherClient = User::factory()->client()->verifiedBusiness()->create();

        foreach ([$programmer, $leader, $otherClient] as $notTheClient) {
            $this->actingAs($notTheClient)->post(route('representative-appeals.approve', $appeal))->assertForbidden();
            $this->actingAs($notTheClient)->post(route('representative-appeals.reject', $appeal))->assertForbidden();
        }

        $this->assertSame(AppealStatus::Pending, $appeal->fresh()->status);
    }

    public function test_a_decided_appeal_cannot_be_decided_again(): void
    {
        [$team, $leader, [$programmer]] = $this->studentTeam([StudentTeamRole::Programmer]);
        [$client, $agreement] = $this->contractFor($leader);
        $appeal = $this->appeal($team, $programmer, $agreement);

        $this->actingAs($client)->post(route('representative-appeals.reject', $appeal));

        $this->actingAs($client)
            ->post(route('representative-appeals.approve', $appeal))
            ->assertInertiaFlash('toast.type', 'error')
            ->assertInertiaFlash('toast.message', 'This appeal has already been decided.');

        $this->assertSame(AppealStatus::Denied, $appeal->fresh()->status);
        $this->assertSame($leader->id, $agreement->fresh()->currentRepresentativeId());
    }

    public function test_when_everyone_left_is_unassigned_the_first_invited_takes_over(): void
    {
        [$team, $leader, [$first, $second]] = $this->studentTeam([null, null]);
        [$client, $agreement] = $this->contractFor($leader);
        $appeal = $this->appeal($team, $second, $agreement);

        $this->actingAs($client)->post(route('representative-appeals.approve', $appeal));

        $this->assertSame($first->id, $appeal->fresh()->replacement_id);
        $this->assertSame($first->id, $agreement->fresh()->representative_id);
    }

    private function appeal(Team $team, User $member, Agreement $agreement): RepresentativeAppeal
    {
        $this->actingAs($member)
            ->post(route('teams.representative-appeals.store', $team), ['agreement_id' => $agreement->id, 'reason' => self::REASON])
            ->assertSessionHasNoErrors();

        return RepresentativeAppeal::query()->latest('id')->firstOrFail();
    }

    private function membership(Team $team, User $user): Membership
    {
        return Membership::query()->where('team_id', $team->id)->where('user_id', $user->id)->firstOrFail();
    }
}
