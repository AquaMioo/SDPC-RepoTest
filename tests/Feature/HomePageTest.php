<?php

namespace Tests\Feature;

use App\Enums\ProjectStatus;
use App\Enums\UserStatus;
use App\Enums\VerificationStatus;
use App\Models\ClientProfile;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\Team;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The landing page is the one screen the whole town can see, so nothing on it
 * is allowed to be decorative. Every figure is counted, and the wall of client
 * quotes is empty until a client writes one.
 */
class HomePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_signed_out_visitor_can_reach_it(): void
    {
        $this->get(route('home'))->assertOk();
    }

    public function test_about_us_describes_the_system_and_the_team_behind_it(): void
    {
        $this->get(route('about'))->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('about')
                ->where('about.title', 'Student Developer Project Connection')
                ->where('about.summary', fn (string $summary): bool => str_contains($summary, 'connects tertiary students')
                    && str_contains($summary, 'local businesses'))
                ->has('about.purpose', 3)
                /* The developers as the capstone manuscript's title page names them. */
                ->where('about.developers', [
                    'Nigen Andrei S. Bustamante',
                    'Jeremie G. Caasi',
                    'Jerry Boy I. Capiok',
                    'Adrian Seth B. Lagasca',
                ])
                ->where('about.school', 'STI College San Jose Del Monte')
                ->where('about.adviser', 'Enoch James C. Tayanguna')
        );
    }

    public function test_about_us_opens_a_page_of_its_own_rather_than_a_landing_page_section(): void
    {
        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('welcome')
                ->missing('about')
        );

        $nav = (string) file_get_contents(resource_path('js/components/sdpc/landing-chrome.tsx'));
        $landing = (string) file_get_contents(resource_path('js/pages/welcome.tsx'));

        $this->assertStringContainsString('href={about.url()}', $nav);
        $this->assertStringContainsString('<LandingNav />', $landing);
        $this->assertStringNotContainsString('#about', $landing);
        $this->assertStringNotContainsString('id="about"', $landing);
    }

    public function test_about_us_is_public_and_shows_the_same_content_signed_in(): void
    {
        $this->get('/about')->assertOk();

        $this->actingAs(User::factory()->student()->create())
            ->get(route('about'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('about')->has('about.developers', 4));
    }

    public function test_no_team_can_take_the_about_slug(): void
    {
        $this->assertContains('about', Team::RESERVED_SLUGS);
    }

    public function test_a_brand_new_platform_reports_zeroes_rather_than_invented_figures(): void
    {
        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page
                ->component('welcome')
                ->where('stats.students', 0)
                ->where('stats.projectsCompleted', 0)
                ->where('stats.clients', 0)
                ->where('testimonials', [])
        );
    }

    public function test_it_counts_registered_students(): void
    {
        User::factory()->student()->count(3)->create();
        // A client must not be counted among the students.
        User::factory()->client()->create();

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.students', 3)
        );
    }

    public function test_a_student_still_awaiting_approval_is_still_a_registered_student(): void
    {
        User::factory()->student()->create(['status' => UserStatus::Pending]);

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.students', 1)
        );
    }

    public function test_a_deactivated_student_stops_being_counted(): void
    {
        User::factory()->student()->count(2)->create();
        User::factory()->student()->create(['status' => UserStatus::Deactivated]);

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.students', 2)
        );
    }

    public function test_it_counts_businesses_rather_than_client_accounts(): void
    {
        $team = $this->business();
        // A second member of the same shop is not a second local client.
        $team->members()->attach(User::factory()->client()->create(), ['role' => 'member']);

        $this->business();

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.clients', 2)
        );
    }

    public function test_only_businesses_with_an_approved_client_count(): void
    {
        $this->business('Approved Shop');
        $this->business('Waiting Shop', UserStatus::Pending);
        $this->business('Deactivated Shop', UserStatus::Deactivated);

        /* A profile whose account is gone: nobody is on its team any more. */
        ClientProfile::create([
            'team_id' => Team::factory()->create(['name' => 'Ownerless'])->id,
            'business_name' => 'Ownerless',
            'verification_status' => VerificationStatus::Verified,
            'verified_at' => now(),
        ]);

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.clients', 1)
        );
    }

    public function test_a_closed_business_stops_being_counted(): void
    {
        $this->business('Still Trading');
        $closed = $this->business('Shut Down');

        // Team soft deletes, so its profile row outlives it.
        $closed->delete();

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.clients', 1)
        );
    }

    public function test_only_finished_projects_count_as_completed(): void
    {
        $team = $this->business();

        Project::factory()->for($team)->create(['status' => ProjectStatus::Completed]);
        Project::factory()->for($team)->create(['status' => ProjectStatus::InProgress]);
        Project::factory()->for($team)->create(['status' => ProjectStatus::Open]);

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.projectsCompleted', 1)
        );
    }

    /**
     * The hero's stars are averaged, never written down.
     *
     * They used to be a hard-coded "4.7 average from 205 surveyed students"
     * that no data supported. Nothing writes rating_average yet, so on a real
     * database the row is absent rather than confident.
     */
    public function test_the_hero_shows_no_rating_until_a_student_has_one(): void
    {
        StudentProfile::factory()->count(3)->create(['rating_average' => 0]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('stats.studentRating', null)
                ->etc());
    }

    public function test_the_hero_averages_the_students_who_are_rated(): void
    {
        StudentProfile::factory()->create(['rating_average' => 4.0]);
        StudentProfile::factory()->create(['rating_average' => 5.0]);
        // Unrated, and therefore not averaged — a default 0 would drag the
        // figure down and report an absent score as a poor one.
        StudentProfile::factory()->create(['rating_average' => 0]);

        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('stats.studentRating.average', 4.5)
                ->where('stats.studentRating.rated', 2)
                ->etc());
    }

    public function test_client_satisfaction_reads_as_no_data_rather_than_zero(): void
    {
        // Nothing measures it yet. Zero would be a claim; null is the truth.
        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('stats.clientSatisfaction', null)
        );
    }

    public function test_a_written_testimonial_appears_with_its_attribution(): void
    {
        $team = $this->business('Northwind Trading');
        $author = User::factory()->client()->create(['name' => 'Lolene Javier']);

        Testimonial::factory()->for($team)->create([
            'user_id' => $author->id,
            'body' => 'A student team scoped our point-of-sale system in a week.',
            'author_title' => 'Owner',
        ]);

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page
                ->has('testimonials', 1)
                ->where('testimonials.0.quote', 'A student team scoped our point-of-sale system in a week.')
                ->where('testimonials.0.name', 'Lolene Javier')
                ->where('testimonials.0.role', 'Owner, Northwind Trading')
        );
    }

    public function test_a_testimonial_falls_back_to_the_business_when_its_author_is_gone(): void
    {
        $team = $this->business('Bayview Logistics');
        $author = User::factory()->client()->create();

        $testimonial = Testimonial::factory()->for($team)->create(['user_id' => $author->id]);

        $author->delete();

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page
                ->has('testimonials', 1)
                ->where('testimonials.0.name', 'Bayview Logistics')
        );

        $this->assertNull($testimonial->fresh()->user_id);
    }

    public function test_a_testimonial_without_a_business_profile_is_not_shown(): void
    {
        // Nothing to attribute the quote to, so it stays off the page.
        Testimonial::factory()->for(Team::factory()->create())->create();

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('testimonials', [])
        );
    }

    public function test_the_most_recently_written_testimonial_leads(): void
    {
        $older = $this->business('Older Shop');
        $newer = $this->business('Newer Shop');

        Testimonial::factory()->for($older)->create(['updated_at' => now()->subWeek()]);
        Testimonial::factory()->for($newer)->create(['updated_at' => now()]);

        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('testimonials.0.role', fn (?string $role) => str_contains((string) $role, 'Newer Shop'))
        );
    }

    public function test_a_signed_out_visitor_has_no_home_to_go_back_to(): void
    {
        $this->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('auth.home', null)
        );
    }

    public function test_a_signed_in_student_is_pointed_back_to_their_own_dashboard(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student)->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where(
                'auth.home',
                route('dashboard', ['current_team' => $student->currentTeam], absolute: false),
            )
        );
    }

    public function test_an_administrator_is_pointed_back_to_the_admin_portal(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('auth.home', route('admin.dashboard', absolute: false))
        );
    }

    public function test_a_deactivated_account_is_pointed_back_to_settings(): void
    {
        $student = User::factory()->student()->deactivated()->create();

        $this->actingAs($student)->get(route('home'))->assertInertia(
            fn (AssertableInertia $page) => $page->where('auth.home', route('profile.edit', absolute: false))
        );
    }

    /**
     * Create a verified business with a profile to attribute quotes to.
     */
    /**
     * A business with its client account, approved unless told otherwise.
     */
    private function business(string $name = 'Northwind Trading', UserStatus $status = UserStatus::Approved): Team
    {
        $team = Team::factory()->create(['name' => $name]);
        $team->members()->attach(User::factory()->client()->create(['status' => $status]), ['role' => 'owner']);

        ClientProfile::create([
            'team_id' => $team->id,
            'business_name' => $name,
            'verification_status' => VerificationStatus::Verified,
            'verified_at' => now(),
        ]);

        return $team;
    }
}
