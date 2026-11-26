<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Rules\GmailAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Auth\Concerns\CompletesRegistration;
use Tests\TestCase;

/**
 * Sign up takes real Gmail inboxes only.
 *
 * A disposable address from an email-generator site received its code, passed
 * it and opened an account: the code proves somebody can read the inbox, and
 * the disposable list only refuses domains it already knows. These pin the
 * domain, the two aliases Gmail generators hand out (dots and "+tags"), and
 * that one inbox can hold one account.
 */
class GmailRegistrationTest extends TestCase
{
    use CompletesRegistration;
    use RefreshDatabase;

    public function test_a_gmail_address_signs_up_and_the_account_exists_only_after_the_code(): void
    {
        Notification::fake();

        $this->post(route('register.store'), $this->client('ana.reyes@gmail.com'))
            ->assertRedirect(route('register.verify'));

        $this->assertSame(0, User::query()->count());

        $this->post(route('register.verify.store'), ['code' => $this->lastCodeSentTo('ana.reyes@gmail.com')])
            ->assertSessionHasNoErrors();

        $this->assertSame('ana.reyes@gmail.com', User::query()->sole()->email);
    }

    public function test_any_domain_other_than_gmail_is_refused_and_no_code_is_sent(): void
    {
        Notification::fake();

        /* The last is a temporary-mail domain the disposable list has never heard of. */
        foreach (['ana@yahoo.com', 'ana@outlook.com', 'ana@googlemail.com', 'ana@gmail.com.ph', 'ana@fresh-temp-inbox.net'] as $email) {
            $this->post(route('register.store'), $this->client($email))
                ->assertSessionHasErrors(['email' => 'Please use a Gmail address (ending in @gmail.com).']);
        }

        $this->assertSame(0, User::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_plus_alias_of_a_gmail_inbox_is_refused(): void
    {
        $this->post(route('register.store'), $this->client('anareyes+x7k2@gmail.com'))
            ->assertSessionHasErrors(['email' => 'Use your Gmail address without a "+" alias.']);
    }

    public function test_a_dotted_variant_of_a_generated_inbox_is_refused(): void
    {
        $this->post(route('register.store'), $this->client('a.n.a.r.e.y.e.s@gmail.com'))
            ->assertSessionHasErrors(['email' => 'Enter your Gmail address without the extra dots — Gmail delivers to it either way.']);
    }

    public function test_an_inbox_that_already_has_an_account_cannot_open_another_under_new_dots(): void
    {
        User::factory()->client()->create(['email' => 'anareyes@gmail.com']);

        foreach (['ana.reyes@gmail.com', 'an.areyes@gmail.com', 'AnaReyes@Gmail.com'] as $email) {
            $this->post(route('register.store'), $this->client($email))
                ->assertSessionHasErrors('email');
        }

        $this->assertSame(1, User::query()->count());
    }

    public function test_an_inbox_bound_as_a_google_sign_in_is_taken_too(): void
    {
        User::factory()->student()->create(['google_email' => 'ana.reyes@gmail.com']);

        $this->post(route('register.store'), $this->client('anareyes@gmail.com'))
            ->assertSessionHasErrors(['email' => 'An account already uses this Gmail address. Please log in instead.']);
    }

    public function test_a_username_gmail_could_never_issue_is_refused(): void
    {
        foreach (['ana@gmail.com', '.anareyes@gmail.com', 'anareyes.@gmail.com', 'ana..reyes@gmail.com', 'ana_reyes@gmail.com'] as $email) {
            $this->post(route('register.store'), $this->client($email))
                ->assertSessionHasErrors('email');
        }
    }

    public function test_the_code_step_checks_again_before_the_account_is_created(): void
    {
        Notification::fake();

        $this->post(route('register.store'), $this->client('ana.reyes@gmail.com'))
            ->assertRedirect(route('register.verify'));

        /* The same inbox is claimed under another spelling while the code is in the post. */
        User::factory()->client()->create(['email' => 'anareyes@gmail.com']);

        $this->post(route('register.verify.store'), ['code' => $this->lastCodeSentTo('ana.reyes@gmail.com')]);

        $this->assertSame(1, User::query()->count());
    }

    public function test_the_canonical_form_drops_dots_and_the_tag(): void
    {
        $this->assertSame('anareyes@gmail.com', GmailAddress::canonical(' Ana.Reyes+promo@Gmail.com '));
    }

    /**
     * @return array<string, mixed>
     */
    private function client(string $email): array
    {
        return [
            'first_name' => 'Ana',
            'last_name' => 'Reyes',
            'email' => $email,
            'password' => 'a-Strong-password-2026',
            'password_confirmation' => 'a-Strong-password-2026',
            'role' => UserRole::Client->value,
            'business_name' => 'Zenith Solutions Group',
            'terms' => '1',
        ];
    }
}
