<?php

namespace Tests\Feature\Student;

use App\Models\Skill;
use App\Models\StudentProfile;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Auth\AccountAccessBlocked;
use App\Notifications\Teams\RemovedFromTeam;
use App\Support\AuthHome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Mandatory student profile (spec 2026-12-03).
 *
 * A student needs a Description and at least one skill before the platform
 * opens. Until then the server keeps them on their profile and Settings, and
 * no notification reaches them; saving the second section unlocks everything
 * on the next response.
 */
class MandatoryProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_locked_module_sends_an_unfinished_student_back_to_their_profile(): void
    {
        $student = $this->incompleteStudent();
        $team = $student->currentTeam;
        $profile = route('student.profile.edit', ['current_team' => $team]);

        foreach ([
            'Dashboard' => route('dashboard', ['current_team' => $team]),
            'Get Client' => route('student.board.index', ['current_team' => $team]),
            'Project Management' => route('project-management', ['current_team' => $team]),
            'Agreement' => route('agreements.index', ['current_team' => $team]),
            'Team' => route('teams.index'),
            'Notifications' => route('notifications.index', ['current_team' => $team]),
            'Messaging' => route('messages.index', ['current_team' => $team]),
        ] as $module => $url) {
            $this->actingAs($student)
                ->get($url)
                ->assertRedirect($profile)
                ->assertInertiaFlash('toast.type', 'error');
        }
    }

    public function test_a_direct_json_request_is_refused_too(): void
    {
        $student = $this->incompleteStudent();

        $this->actingAs($student)
            ->postJson(route('messages.store', ['current_team' => $student->currentTeam]), [])
            ->assertForbidden();
    }

    public function test_the_profile_and_settings_stay_open_and_logging_out_still_works(): void
    {
        $student = $this->incompleteStudent();

        $this->actingAs($student)->get(route('student.profile.edit', ['current_team' => $student->currentTeam]))->assertOk();
        $this->actingAs($student)->get(route('profile.edit'))->assertOk();
        $this->actingAs($student)->get(route('billing.edit'))->assertOk();
        $this->actingAs($student)->get(route('home'))->assertOk();
        $this->actingAs($student)->get(route('about'))->assertOk();

        $this->actingAs($student)->post(route('logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_signing_in_lands_on_the_profile_with_both_sections_still_to_do(): void
    {
        $student = $this->incompleteStudent();

        $this->assertSame(
            route('student.profile.edit', ['current_team' => $student->currentTeam], absolute: false),
            AuthHome::for($student),
        );

        $this->actingAs($student)
            ->get(route('student.profile.edit', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('student/profile')
                ->where('auth.mustCompleteProfile', true)
                ->where('requiredSections', ['description' => false, 'skills' => false]));
    }

    public function test_finishing_the_walkthrough_leads_to_the_profile(): void
    {
        $student = $this->incompleteStudent();

        $this->actingAs($student)
            ->from(route('profile.edit'))
            ->post(route('onboarding.complete'))
            ->assertRedirect(route('student.profile.edit', ['current_team' => $student->currentTeam]));

        $this->assertTrue($student->fresh()->has_completed_onboarding);

        /* A student whose profile is done goes back where they were, as before. */
        $done = User::factory()->student()->create();

        $this->actingAs($done)
            ->from(route('profile.edit'))
            ->post(route('onboarding.complete'))
            ->assertRedirect(route('profile.edit'));
    }

    public function test_saving_the_description_and_a_skill_unlocks_everything_at_once(): void
    {
        $student = $this->incompleteStudent();
        $team = $student->currentTeam;
        $skill = Skill::factory()->create(['name' => 'Laravel']);

        /* One section is not enough. */
        $this->actingAs($student)
            ->patch(route('student.profile.update', ['current_team' => $team]), ['biography' => 'I build inventory systems for small shops.'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($student->fresh()->has_completed_profile);
        $this->actingAs($student->fresh())->get(route('dashboard', ['current_team' => $team]))->assertRedirect();

        $this->actingAs($student->fresh())
            ->get(route('student.profile.edit', ['current_team' => $team]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requiredSections', ['description' => true, 'skills' => false]));

        /* The second one unlocks it, with no refresh and no administrator. */
        $this->actingAs($student->fresh())
            ->patch(route('student.profile.update', ['current_team' => $team]), ['skills' => [$skill->name]])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.type', 'success');

        $student->refresh();

        $this->assertTrue($student->has_completed_profile);
        $this->assertFalse($student->mustCompleteProfile());

        $this->actingAs($student)->get(route('dashboard', ['current_team' => $team]))->assertOk();
        $this->actingAs($student)->get(route('teams.index'))->assertOk();
        $this->actingAs($student)
            ->get(route('student.profile.edit', ['current_team' => $team]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.mustCompleteProfile', false)
                ->where('requiredSections', null));
    }

    public function test_an_existing_complete_profile_is_recognised_without_editing_it(): void
    {
        $student = $this->incompleteStudent();
        $profile = StudentProfile::factory()->for($student)->create(['biography' => 'Saved long ago.']);
        $profile->skills()->attach(Skill::factory()->create());

        /* Opening the profile re-reads it, so an existing complete one unlocks with nothing re-entered. */
        $this->actingAs($student)
            ->get(route('student.profile.edit', ['current_team' => $student->currentTeam]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requiredSections', null));

        $this->assertTrue($student->fresh()->has_completed_profile);
        $this->assertSame('Saved long ago.', $profile->fresh()->biography);
    }

    public function test_a_blank_description_does_not_count(): void
    {
        $student = $this->incompleteStudent();
        $profile = StudentProfile::factory()->for($student)->create(['biography' => '   ']);
        $profile->skills()->attach(Skill::factory()->create());

        $this->assertFalse($student->syncProfileCompletion());
    }

    public function test_no_notification_reaches_an_unfinished_student_until_the_profile_is_done(): void
    {
        $student = $this->incompleteStudent();
        $team = Team::factory()->create(['name' => 'Old Team']);

        $student->notify(new RemovedFromTeam($team));

        $this->assertSame(0, $student->notifications()->count());

        $this->actingAs($student)
            ->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('unreadNotifications', 0)
                ->where('recentNotifications', [])
                ->where('unreadMessages', 0));

        /* The account's own security alert still goes out. */
        $student->notify(new AccountAccessBlocked('Chrome on Windows', '203.0.113.9'));
        $this->assertSame(1, $student->notifications()->count());

        /* Once complete, notifications flow again. */
        $student->forceFill(['has_completed_profile' => true])->save();
        $student->notify(new RemovedFromTeam($team));

        $this->assertSame(2, $student->fresh()->notifications()->count());
    }

    public function test_clients_are_never_asked_to_complete_a_student_profile(): void
    {
        $client = User::factory()->client()->create();

        $this->assertFalse($client->mustCompleteProfile());
        $this->actingAs($client)->get(route('client.dashboard', ['current_team' => $client->currentTeam]))->assertOk();
    }

    public function test_the_header_greys_out_everything_but_the_profile_and_settings(): void
    {
        $layout = (string) file_get_contents(resource_path('js/layouts/client/client-layout.tsx'));
        $profile = (string) file_get_contents(resource_path('js/pages/student/profile.tsx'));

        $this->assertStringContainsString('page.props.auth?.mustCompleteProfile === true', $layout);
        $this->assertStringContainsString('isLocked ? { label: item.label, pending: lockedBecause } : item', $layout);
        $this->assertStringContainsString('data-test="required-profile-sections"', $profile);
        $this->assertStringContainsString('Complete your profile to unlock SDPC', $profile);
    }

    private function incompleteStudent(): User
    {
        return User::factory()->student()->approved()->incompleteProfile()->create();
    }
}
