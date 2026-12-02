<?php

namespace App\Http\Controllers;

use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\ClientProfile;
use App\Models\Project;
use App\Models\StudentProfile;
use App\Models\Testimonial;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public landing page.
 *
 * Every number on this screen is counted from the database rather than
 * written into the markup. A platform that has not run a project yet should
 * say so — an invented figure on the one page the whole town can see is the
 * kind of thing that gets noticed in a panel.
 */
class HomeController extends Controller
{
    /**
     * Show the landing page with its live counts.
     */
    public function __invoke(): Response
    {
        return Inertia::render('welcome', [
            'stats' => $this->stats(),
            'testimonials' => $this->testimonials(),
        ]);
    }

    /**
     * Show About Us on a page of its own (spec 2026-12-03).
     *
     * The landing page's About Us link opens this rather than scrolling to a
     * section further down; the content is unchanged.
     */
    public function about(): Response
    {
        return Inertia::render('about', [
            'about' => $this->aboutUs(),
        ]);
    }

    /**
     * About Us: what SDPC is for, and who built it.
     *
     * Taken from the team's own capstone manuscript (Student Developer Project
     * Connection, STI College San Jose Del Monte, 2026): the purpose and
     * objectives, the four developers as the title page names them, and the
     * capstone adviser. Nothing is added that the manuscript does not say —
     * no roles, photos or contact details.
     *
     * @return array{title: string, summary: string, purpose: list<string>, forClients: string, forStudents: string, developers: list<string>, program: string, school: string, adviser: string}
     */
    protected function aboutUs(): array
    {
        return [
            'title' => 'Student Developer Project Connection',
            'summary' => 'SDPC is a web-based collaborative platform with AI client matching for students in San Jose Del Monte. It connects tertiary students who need a real client for their capstone project with local businesses that need a system built.',
            'purpose' => [
                'Make it easier for students to find a client for their capstone, instead of relying on personal connections, social media and physical visits.',
                'Improve communication, coordination and collaboration between students and clients, with messaging, online meetings, task management and progress tracking in one place.',
                'Strengthen clients’ trust in working with students, through profiles that present their skills and previous project experience.',
            ],
            'forClients' => 'Clients post the system they need, find student developers recommended by AI matching, and follow the work through a signed Memorandum of Agreement, project management and messaging.',
            'forStudents' => 'Students find clients and projects matched to their skills, work on them as a team, and build a record of completed capstone projects.',
            'developers' => [
                'Nigen Andrei S. Bustamante',
                'Jeremie G. Caasi',
                'Jerry Boy I. Capiok',
                'Adrian Seth B. Lagasca',
            ],
            'program' => 'Bachelor of Science in Information Technology',
            'school' => 'STI College San Jose Del Monte',
            'adviser' => 'Enoch James C. Tayanguna',
        ];
    }

    /**
     * Get what clients have actually said, newest first.
     *
     * Returns an empty list until a business writes one, and the section
     * stays off the page while it is empty. There is no sample copy to fall
     * back on — an invented quote attributed to a named local business is a
     * different kind of wrong from an invented statistic.
     *
     * @return list<array{quote: string, name: string, role: string|null}>
     */
    protected function testimonials(): array
    {
        return Testimonial::query()
            ->publishable()
            ->with(['team.clientProfile', 'author'])
            ->latest('updated_at')
            ->take(6)
            ->get()
            ->map(fn (Testimonial $testimonial): array => [
                'quote' => $testimonial->body,
                'name' => $testimonial->author?->name
                    ?? $testimonial->team->clientProfile->owner_name
                    ?? $testimonial->team->clientProfile->business_name,
                'role' => collect([
                    $testimonial->author_title,
                    $testimonial->team->clientProfile->business_name,
                ])->filter()->implode(', ') ?: null,
            ])
            ->all();
    }

    /**
     * Build the stat band's four figures.
     *
     * A null reads as "nothing to report yet" and renders as a dash, which is
     * different from a zero: no project has been marked complete is a fact,
     * while no one has rated anything is an absence of data.
     *
     * @return array{students: int, projectsCompleted: int, clientSatisfaction: int|null, clients: int, studentRating: array{average: float, rated: int}|null}
     */
    protected function stats(): array
    {
        return [
            'students' => User::query()
                ->where('role', UserRole::Student)
                ->where('status', '!=', UserStatus::Deactivated)
                ->count(),

            'projectsCompleted' => Project::query()
                ->where('status', ProjectStatus::Completed)
                ->count(),

            /*
             * Nothing collects a satisfaction score yet. Rather than dress up
             * a zero as 0%, the band shows a dash until there is something to
             * average.
             */
            'clientSatisfaction' => null,

            /*
             * Counted as businesses, not user accounts: a client is a team, so
             * two staff from the same shop are one local client. Only a
             * business with an approved client account on it counts: Team
             * soft deletes, so a closed business leaves its profile row
             * behind, and a business whose account was deleted, is still
             * pending, or was deactivated is not a client on the platform.
             * Counting every profile row showed 23 on the demo while 4 clients
             * were approved (2026-12-02).
             */
            'clients' => ClientProfile::query()
                ->whereHas('team.members', fn ($member) => $member
                    ->where('users.role', UserRole::Client)
                    ->where('users.status', UserStatus::Approved))
                ->count(),

            'studentRating' => $this->studentRating(),
        ];
    }

    /**
     * The average rating across students who have one, and how many that is.
     *
     * Averaged over rated profiles only. rating_average defaults to 0, so
     * including the unrated would drag the figure toward zero and report it as
     * a poor score rather than as an absent one.
     *
     * Null until somebody has been rated at all, which is what the hero checks
     * before it draws stars. Nothing writes this column yet — no rating
     * feature exists — so on a fresh database the row is simply absent rather
     * than showing a number the platform cannot stand behind.
     *
     * @return array{average: float, rated: int}|null
     */
    protected function studentRating(): ?array
    {
        $rated = StudentProfile::query()
            ->where('rating_average', '>', 0)
            ->whereHas('user', fn ($query) => $query
                ->where('status', '!=', UserStatus::Deactivated));

        $count = (clone $rated)->count();

        if ($count === 0) {
            return null;
        }

        return [
            'average' => round((float) (clone $rated)->avg('rating_average'), 1),
            'rated' => $count,
        ];
    }
}
