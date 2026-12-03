<?php

namespace Tests\Feature\Auth;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Skill;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Auth\EmailOneTimePassword;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Auth\Concerns\CompletesRegistration;
use Tests\TestCase;

/**
 * Signing up from a team invitation (spec 2026-12-04).
 *
 * Add Teammates emails an address nobody has registered. Its link goes to
 * Sign Up — never Log in — with the school email filled in and proved, so the
 * student types only their own first and last name and a password. The
 * invitation (team and role) is waiting on their dashboard once the account
 * exists. Accounts the old batch invite made, which nobody ever finished,
 * register with their address too, set their password, and keep their team.
 */
class TeamInvitationSignUpTest extends TestCase
{
    use CompletesRegistration, RefreshDatabase;

    private const PASSWORD = 'a-Strong-password-2026';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_the_email_to_an_unregistered_address_links_to_sign_up_and_a_registered_one_to_log_in(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $registered = User::factory()->student()->approved()->create(['email' => 'ben.cruz@sti.edu.ph']);

        $this->invite($manager, $team, 'cara.lim@sti.edu.ph', StudentTeamRole::Programmer);
        $this->invite($manager, $team, 'ben.cruz@sti.edu.ph');

        Notification::assertSentOnDemand(
            TeamInvitationNotification::class,
            function (TeamInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool {
                $mail = $notification->toMail($notifiable);

                return $notifiable->routes['mail'] === 'cara.lim@sti.edu.ph'
                    && $mail->actionText === 'Sign up to join'
                    && str_contains($mail->actionUrl, '/register/invitation/'.$notification->invitation->code)
                    && str_contains($mail->actionUrl, 'signature=');
            },
        );

        Notification::assertSentTo($registered, TeamInvitationNotification::class, function (TeamInvitationNotification $notification) use ($registered): bool {
            $mail = $notification->toMail($registered);

            return $mail->actionText === 'Log in'
                && $mail->actionUrl === route('login', ['invitation' => $notification->invitation->code]);
        });
    }

    public function test_the_link_opens_sign_up_with_the_school_email_filled_in_and_proved(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $invitation = $this->invite($manager, $team, 'cara.lim@sti.edu.ph', StudentTeamRole::Programmer);

        $this->get($this->signUpLink($invitation))
            ->assertRedirect(route('register', ['invitation' => $invitation->code]));

        $this->get(route('register', ['invitation' => $invitation->code]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/register')
                /* Proved by the signed link: no code step, the address locked in. */
                ->where('schoolEmailProfile.email', 'cara.lim@sti.edu.ph')
                ->where('schoolEmailCode', null)
                /* The invitation stays on screen throughout. */
                ->where('teamInvitation.code', $invitation->code)
                ->where('teamInvitation.teamName', $team->name));

        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'cara.lim@sti.edu.ph')->count());
    }

    public function test_the_student_signs_up_with_their_own_name_and_accepts_the_invitation_with_its_role(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $invitation = $this->invite($manager, $team, 'cara.lim@sti.edu.ph', StudentTeamRole::SystemAnalyst);

        $this->get($this->signUpLink($invitation));

        $this->post(route('register.store'), [
            'first_name' => 'cara',
            'last_name' => 'lim',
            'role' => UserRole::Student->value,
            /* Ignored: the proved address comes from the session. */
            'school_email' => 'somebody.else@sti.edu.ph',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'terms' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $cara = User::query()->where('email', 'cara.lim@sti.edu.ph')->sole();

        $this->assertAuthenticatedAs($cara);
        $this->assertSame(UserRole::Student, $cara->role);
        $this->assertSame('Cara Lim', $cara->name);
        $this->assertTrue(Hash::check(self::PASSWORD, $cara->password));
        $this->assertNotNull($cara->email_verified_at);
        /* No code was needed: the signed link proved the address. */
        Notification::assertSentOnDemandTimes(EmailOneTimePassword::class, 0);

        /* The invitation waits on the dashboard once the profile is done. */
        $this->patch(route('student.profile.update', ['current_team' => $cara->currentTeam]), [
            'biography' => 'Systems analyst, I write the requirements first.',
            'skills' => [Skill::factory()->create(['name' => 'System Analysis'])->name],
        ])->assertSessionHasNoErrors();

        $this->get(route('dashboard', ['current_team' => $cara->fresh()->currentTeam]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pendingInvitations', 1)
                ->where('pendingInvitations.0.code', $invitation->code)
                ->where('pendingInvitations.0.team.name', $team->name));

        $this->post(route('invitations.accept', ['invitation' => $invitation->code]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertTrue($cara->fresh()->belongsToTeam($team));
        $this->assertSame(StudentTeamRole::SystemAnalyst, $team->memberships()->where('user_id', $cara->id)->sole()->team_role);
    }

    public function test_an_expired_or_tampered_link_goes_back_to_sign_up_with_a_reason(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $invitation = $this->invite($manager, $team, 'cara.lim@sti.edu.ph');
        $link = $this->signUpLink($invitation);

        $this->get(str_replace('signature=', 'signature=0', $link))
            ->assertRedirect(route('register'))
            ->assertInertiaFlash('toast.type', 'error');

        $this->travel(4)->days();

        $this->get($link)
            ->assertRedirect(route('register'))
            ->assertInertiaFlash('toast.type', 'error');

        $this->get(route('register'))
            ->assertInertia(fn (Assert $page) => $page->where('schoolEmailProfile', null));
    }

    public function test_an_address_that_already_has_an_account_is_sent_to_log_in(): void
    {
        [$manager, $team] = $this->managerAndTeam();
        $invitation = $this->invite($manager, $team, 'cara.lim@sti.edu.ph');

        /* Registered some other way since the email went out. */
        User::factory()->student()->approved()->create(['email' => 'cara.lim@sti.edu.ph']);

        $this->get($this->signUpLink($invitation))
            ->assertRedirect(route('login', ['invitation' => $invitation->code]));

        $this->get(route('register'))
            ->assertInertia(fn (Assert $page) => $page->where('schoolEmailProfile', null));
    }

    public function test_an_account_the_old_batch_invite_made_registers_sets_its_password_and_keeps_its_team(): void
    {
        [, $team] = $this->managerAndTeam();
        $earlier = $this->accountMadeByTheOldBatchInvite($team, 'ana.reyes@sti.edu.ph', StudentTeamRole::Programmer);

        $this->assertTrue($earlier->awaitsRegistration());

        /* Sign Up recognises the address instead of calling it taken. */
        $this->post(route('register.school-email'), ['school_email' => 'ana.reyes@sti.edu.ph'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('register'));

        $this->post(route('register.school-email.verify'), ['code' => $this->lastCodeSentTo('ana.reyes@sti.edu.ph')])
            ->assertRedirect(route('register'));

        $this->post(route('register.store'), [
            'first_name' => 'Ana Marie',
            'last_name' => 'Reyes',
            'role' => UserRole::Student->value,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'terms' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $ana = User::query()->where('email', 'ana.reyes@sti.edu.ph')->sole();

        $this->assertTrue($ana->is($earlier));
        $this->assertAuthenticatedAs($ana);
        $this->assertSame('Ana Marie Reyes', $ana->name);
        $this->assertTrue(Hash::check(self::PASSWORD, $ana->password));
        $this->assertTrue($ana->belongsToTeam($team));
        $this->assertSame($team->id, $ana->current_team_id);
        $this->assertSame(StudentTeamRole::Programmer, $team->memberships()->where('user_id', $ana->id)->sole()->team_role);
        $this->assertFalse($ana->awaitsRegistration());
    }

    public function test_a_finished_account_is_still_refused_at_sign_up(): void
    {
        User::factory()->student()->approved()->create(['email' => 'juan@sti.edu.ph']);

        $passwordless = User::factory()->student()->approved()->create(['email' => 'pedro@sti.edu.ph']);
        $passwordless->forceFill(['password' => null])->save();

        foreach (['juan@sti.edu.ph', 'pedro@sti.edu.ph'] as $email) {
            $this->from(route('register'))
                ->post(route('register.school-email'), ['school_email' => $email])
                ->assertSessionHasErrors(['school_email' => 'An account already uses this school email. Please log in instead.']);
        }

        $this->assertFalse($passwordless->fresh()->awaitsRegistration());
    }

    /**
     * The signed link the invitation email carries.
     */
    private function signUpLink(TeamInvitation $invitation): string
    {
        $link = null;

        Notification::assertSentOnDemand(
            TeamInvitationNotification::class,
            function (TeamInvitationNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$link, $invitation): bool {
                if ($notification->invitation->isNot($invitation)) {
                    return false;
                }

                $link = $notification->toMail($notifiable)->actionUrl;

                return true;
            },
        );

        $this->assertNotNull($link);

        return $link;
    }

    /**
     * Invite through Add Teammates, as the Project Manager would.
     */
    private function invite(User $manager, Team $team, string $email, ?StudentTeamRole $role = null): TeamInvitation
    {
        $this->actingAs($manager)
            ->post(route('teams.members.batch', ['team' => $team->slug]), ['members' => [
                ['username_or_email' => $email, 'user_id' => null, 'role' => $role?->value],
            ]])
            ->assertSessionHasNoErrors();

        $this->post(route('logout'));

        return TeamInvitation::query()->where('team_id', $team->id)->where('email', $email)->sole();
    }

    /**
     * What Add Teammates did before 2026-12-04 for an unregistered school
     * email: a passwordless, verified student account seated on the team.
     */
    private function accountMadeByTheOldBatchInvite(Team $team, string $email, StudentTeamRole $role): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Ana Reyes',
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'email' => $email,
            'password' => null,
            'role' => UserRole::Student,
            'status' => UserStatus::Approved,
            'email_verified_at' => now(),
        ])->save();

        $team->memberships()->create(['user_id' => $user->id, 'role' => TeamRole::Member, 'team_role' => $role]);
        $user->switchTeam($team);

        return $user->fresh();
    }

    /**
     * A student leading their own team of one.
     *
     * @return array{0: User, 1: Team}
     */
    private function managerAndTeam(): array
    {
        $manager = User::factory()->student()->approved()->create();

        return [$manager, $manager->currentTeam];
    }
}
