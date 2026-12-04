<?php

namespace Tests\Feature\Settings;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Contracts\Factory;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

/**
 * A client who signed up with Google creates their first password under
 * Settings → Security (spec 2026-12-04).
 *
 * They reach the Client Module without one. Security lets them in without the
 * "confirm your password" screen they could never pass, asks for no current
 * password, applies the sign-up rules (12 to 32 characters on top of the
 * site's rules), and once the password is saved the page is the ordinary one:
 * confirm to enter, current password to change it. Google sign-in keeps
 * working, and accounts that already have a password are untouched.
 */
class FirstPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'a-Strong-password-2026';

    public function test_a_google_client_creates_a_first_password_and_security_returns_to_normal(): void
    {
        $client = $this->signUpWithGoogle();

        $this->assertNull($client->password);
        $this->assertTrue($client->needsFirstPassword());

        /* The Client Module opens without a password. */
        $this->get(route('client.dashboard', ['current_team' => $client->currentTeam]))->assertOk();

        /* Security opens straight away, in its first-password state. */
        $this->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('createsFirstPassword', true));

        /* The sign-up rules, with their messages. */
        $this->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => 'Short-1!', 'password_confirmation' => 'Short-1!'])
            ->assertSessionHasErrors(['password' => 'Password must be between 12 and 32 characters long.']);

        $this->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => self::PASSWORD.'-too-long-for-the-rule', 'password_confirmation' => self::PASSWORD.'-too-long-for-the-rule'])
            ->assertSessionHasErrors(['password' => 'Password must be between 12 and 32 characters long.']);

        $this->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => self::PASSWORD, 'password_confirmation' => 'a-Different-password-1'])
            ->assertSessionHasErrors('password');

        $this->assertNull($client->fresh()->password);

        /* No current password asked for. */
        $this->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('security.edit'))
            ->assertInertiaFlash('toast.type', 'success');

        $client->refresh();

        /* Hashed, not stored as typed. */
        $this->assertNotSame(self::PASSWORD, $client->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $client->password));
        $this->assertFalse($client->needsFirstPassword());

        /* Security reloads straight into the ordinary page: the new password counts as confirmed. */
        $this->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('createsFirstPassword', false));

        /* And later it asks for it, like any account's. */
        $this->travel((int) config('auth.password_timeout') + 60)->seconds();
        $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));

        /* ...and the current password to change it. */
        $this->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => 'b-Strong-password-2026', 'password_confirmation' => 'b-Strong-password-2026'])
            ->assertSessionHasErrors('current_password');

        $this->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => self::PASSWORD,
                'password' => 'b-Strong-password-2026',
                'password_confirmation' => 'b-Strong-password-2026',
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('b-Strong-password-2026', $client->fresh()->password));
    }

    public function test_the_new_password_logs_in_and_google_sign_in_keeps_working(): void
    {
        $client = $this->signUpWithGoogle();

        $this->put(route('user-password.update'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasNoErrors();

        $this->post(route('logout'));
        $this->assertGuest();

        $this->post(route('login.store'), ['email' => 'adalovelace@gmail.com', 'password' => self::PASSWORD]);
        $this->assertAuthenticatedAs($client);

        $this->post(route('logout'));
        $this->assertGuest();

        /* Signing in again: the same Google identity, both legs answered by the double. */
        $this->mockGoogleReturns(answersRedirect: true);
        $this->get(route('google.redirect'))->assertRedirectContains('accounts.google.com');
        $this->get(route('google.callback'));

        $this->assertAuthenticatedAs($client);
        $this->assertSame('1234567890', $client->fresh()->google_id);
        $this->assertTrue(Hash::check(self::PASSWORD, $client->fresh()->password));
    }

    public function test_an_account_with_a_password_still_confirms_it_and_needs_the_current_one(): void
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $this->assertFalse($client->needsFirstPassword());

        $this->actingAs($client)->get(route('security.edit'))->assertRedirect(route('password.confirm'));

        $this->actingAs($client)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('password', $client->fresh()->password));
    }

    public function test_a_student_without_a_password_keeps_their_own_route(): void
    {
        $student = User::factory()->student()->approved()->create();
        $student->forceFill(['password' => null])->save();

        $this->assertFalse($student->fresh()->needsFirstPassword());

        $this->actingAs($student->fresh())->get(route('security.edit'))->assertRedirect(route('password.confirm'));

        $this->actingAs($student->fresh())
            ->from(route('security.edit'))
            ->put(route('user-password.update'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertSessionHasErrors('current_password');

        $this->assertNull($student->fresh()->password);
    }

    public function test_the_security_page_hides_the_current_password_only_for_a_first_password(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/settings/security.tsx'));

        $this->assertStringContainsString('createsFirstPassword', $page);
        $this->assertStringContainsString('{!firstPassword && (', $page);
        $this->assertStringContainsString('title="Create password"', $page);
        $this->assertStringContainsString('title="Update password"', $page);
    }

    /**
     * Sign up as a client through "Continue with Google", as the screens do.
     */
    private function signUpWithGoogle(): User
    {
        $this->enableGoogle();
        $this->get(route('google.redirect', ['intent' => 'register']))->assertRedirectContains('accounts.google.com');
        $this->mockGoogleReturns();
        $this->get(route('google.callback'));

        $this->post(route('register.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'role' => 'client',
            'business_name' => 'Analytical Engines',
            'terms' => 'on',
        ])->assertSessionHasNoErrors();

        $client = User::query()->where('email', 'adalovelace@gmail.com')->sole();

        $this->assertSame(UserRole::Client, $client->role);
        $this->assertAuthenticatedAs($client);

        return $client;
    }

    private function enableGoogle(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
            'services.google.enabled' => true,
        ]);
    }

    /**
     * Make the callback resolve to Ada's Google identity instead of calling Google.
     */
    private function mockGoogleReturns(bool $answersRedirect = false): void
    {
        $provider = Mockery::mock(Provider::class);

        if ($answersRedirect) {
            $provider->shouldReceive('redirect')->once()->andReturn(redirect()->away('https://accounts.google.com/o/oauth2/auth'));
        }

        $provider->shouldReceive('user')->once()->andReturn((new SocialiteUser)->map([
            'id' => '1234567890',
            'name' => 'Ada Lovelace',
            'nickname' => null,
            'email' => 'adalovelace@gmail.com',
            'avatar' => 'https://example.com/avatar.jpg',
        ]));

        /* A fresh factory each time, so a second sign-in never reuses the first double. */
        $factory = Mockery::mock(Factory::class);
        $factory->shouldReceive('driver')->with('google')->andReturn($provider);

        Socialite::swap($factory);
    }
}
