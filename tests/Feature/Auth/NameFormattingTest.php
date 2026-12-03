<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\ClientProfile;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Support\PersonName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Auth\Concerns\CompletesRegistration;
use Tests\TestCase;

/**
 * Names are saved capitalised, wherever they are entered.
 *
 * "nigen andrei" is stored as "Nigen Andrei" — in the database, not only on
 * screen — at sign up, in Settings, for a batch-added teammate and for a
 * business owner's name (App\Support\PersonName). Email addresses are never
 * touched by it.
 */
class NameFormattingTest extends TestCase
{
    use CompletesRegistration;
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function names(): array
    {
        return [
            'two lower-case first names' => ['nigen andrei', 'Nigen Andrei'],
            'all capitals' => ['JUAN DELA CRUZ', 'Juan Dela Cruz'],
            'three lower-case words' => ['maria clara santos', 'Maria Clara Santos'],
            'stray spaces' => ['  maria   CLARA  ', 'Maria Clara'],
            'already correct' => ['Nigen Andrei', 'Nigen Andrei'],
            'deliberate inner capital' => ['McDonald', 'McDonald'],
            'apostrophe' => ["o'neil", "O'Neil"],
            'hyphen' => ['maria-clara', 'Maria-Clara'],
            'accents' => ['ñino josé', 'Ñino José'],
            'initials' => ['a. b. reyes', 'A. B. Reyes'],
            'generational suffix' => ['juan dela cruz iii', 'Juan Dela Cruz III'],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_is_title_cased(string $typed, string $saved): void
    {
        $this->assertSame($saved, PersonName::format($typed));
    }

    public function test_sign_up_saves_the_formatted_name(): void
    {
        $this->completeRegistration([
            'first_name' => 'nigen andrei',
            'last_name' => 'DELA CRUZ',
            'email' => 'nigen.andrei@gmail.com',
            'password' => 'a-Strong-password-2026',
            'password_confirmation' => 'a-Strong-password-2026',
            'role' => UserRole::Client->value,
            'business_name' => 'abc hardware',
            'terms' => '1',
        ])->assertSessionHasNoErrors();

        $user = User::query()->sole();

        $this->assertSame('Nigen Andrei', $user->first_name);
        $this->assertSame('Dela Cruz', $user->last_name);
        $this->assertSame('Nigen Andrei Dela Cruz', $user->name);
        $this->assertSame('nigen.andrei@gmail.com', $user->email, 'Email is not a name field.');
        /* A business name is not a person's name: left as typed. The owner's name is the person's. */
        $profile = ClientProfile::query()->where('team_id', $user->current_team_id)->sole();
        $this->assertSame('abc hardware', $profile->business_name);
        $this->assertSame('Nigen Andrei Dela Cruz', $profile->owner_name);
    }

    public function test_sign_up_refuses_a_name_with_digits_or_symbols(): void
    {
        Notification::fake();

        $this->post(route('register.store'), [
            'first_name' => 'R2-D2',
            'last_name' => 'Reyes!',
            'email' => 'droid.reyes@gmail.com',
            'password' => 'a-Strong-password-2026',
            'password_confirmation' => 'a-Strong-password-2026',
            'role' => UserRole::Client->value,
            'business_name' => 'Droids',
            'terms' => '1',
        ])->assertSessionHasErrors(['first_name', 'last_name']);

        Notification::assertNothingSent();
    }

    public function test_editing_the_profile_saves_the_formatted_name(): void
    {
        $user = User::factory()->client()->create();

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'MARIA CLARA SANTOS',
                'email' => $user->email,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Maria Clara Santos', $user->fresh()->name);
        $this->assertSame($user->email, $user->fresh()->email);
    }

    /*
     * Add Teammates no longer takes a name (spec 2026-12-04): the invited
     * student types their own when they sign up from the invitation, and it
     * is formatted like any other sign up.
     */
    public function test_a_teammate_who_signs_up_from_an_invitation_gets_a_formatted_name(): void
    {
        Notification::fake();

        $manager = User::factory()->student()->approved()->create();

        $this->actingAs($manager)
            ->post(route('teams.members.batch', ['team' => $manager->currentTeam->slug]), ['members' => [
                ['username_or_email' => 'ana.reyes@sti.edu.ph', 'role' => null],
            ]])
            ->assertSessionHasNoErrors();

        $this->post(route('logout'));

        $invitation = TeamInvitation::query()->where('email', 'ana.reyes@sti.edu.ph')->sole();

        $this->get(URL::temporarySignedRoute('register.invitation', $invitation->expires_at, ['invitation' => $invitation->code], absolute: false))
            ->assertRedirect(route('register', ['invitation' => $invitation->code]));

        $this->post(route('register.store'), [
            'first_name' => 'ana marie',
            'last_name' => 'REYES',
            'role' => UserRole::Student->value,
            'password' => 'a-Strong-password-2026',
            'password_confirmation' => 'a-Strong-password-2026',
            'terms' => '1',
        ])->assertSessionHasNoErrors();

        $added = User::query()->where('email', 'ana.reyes@sti.edu.ph')->sole();

        $this->assertSame('Ana Marie Reyes', $added->name);
        $this->assertSame('Ana Marie', $added->first_name);
        $this->assertSame('Reyes', $added->last_name);
    }

    public function test_the_business_owners_name_is_formatted_too(): void
    {
        $client = User::factory()->client()->approved()->verifiedBusiness()->create();

        $this->actingAs($client)
            ->patch(route('client-profile.update', ['current_team' => $client->currentTeam]), [
                'business_name' => $client->currentTeam->clientProfile?->business_name ?? 'Zenith Solutions',
                'owner_name' => 'juan dela cruz',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('Juan Dela Cruz', $client->currentTeam->fresh()->clientProfile->owner_name);
    }

    public function test_the_migration_formats_names_already_saved_and_leaves_correct_ones_alone(): void
    {
        $lower = User::factory()->student()->create(['name' => 'jeboy capiok', 'first_name' => 'jeboy', 'last_name' => 'capiok']);
        $correct = User::factory()->student()->create(['name' => 'Ana McDonald', 'first_name' => 'Ana', 'last_name' => 'McDonald']);
        $admin = User::factory()->admin()->create(['name' => 'SDPC Administrator']);

        $migration = require database_path('migrations/2026_11_30_232127_standardize_person_names.php');
        $migration->up();

        $this->assertSame('Jeboy Capiok', $lower->fresh()->name);
        $this->assertSame('Jeboy', $lower->fresh()->first_name);
        $this->assertSame('Capiok', $lower->fresh()->last_name);
        $this->assertSame('Ana McDonald', $correct->fresh()->name);
        $this->assertSame('SDPC Administrator', $admin->fresh()->name, 'The platform account is not a person.');
        $this->assertSame($lower->email, DB::table('users')->where('id', $lower->id)->value('email'));
    }
}
