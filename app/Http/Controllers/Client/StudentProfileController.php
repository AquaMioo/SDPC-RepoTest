<?php

namespace App\Http\Controllers\Client;

use App\Enums\ApplicationStatus;
use App\Enums\IssueCategory;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Project;
use App\Models\StudentEducation;
use App\Models\StudentLanguage;
use App\Models\StudentPortfolioItem;
use App\Models\Team;
use App\Models\User;
use App\Support\StudentGroup;
use App\Support\StudentTier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class StudentProfileController extends Controller
{
    /**
     * Show a student's public profile to a prospective client.
     */
    public function __invoke(Request $request, Team $currentTeam, User $user): Response|RedirectResponse
    {
        abort_unless($user->hasRole(UserRole::Student), 404);

        /*
         * A Tier I team is one profile, its representative's (spec
         * 2026-12-06): a member's own address leads there, so invitations,
         * messages and the MOA all run through the account that signs.
         */
        $group = StudentGroup::for($user);

        if ($group !== null && $group->representative->isNot($user)) {
            return to_route('students.show', [
                'current_team' => $currentTeam,
                'user' => $group->representative,
            ]);
        }

        $profile = $user->studentProfile;

        abort_if($profile === null, 404);

        $profile->load(['school', 'course', 'skills', 'portfolioItems.skills', 'educations.course', 'languages']);

        $links = $user->applications()
            ->whereHas('project', fn ($query) => $query->withoutTrashed()->where('team_id', $request->user()->current_team_id))
            ->with('project:id,slug,title')
            ->get();

        $awaitingDecision = $links->filter(fn (Application $application): bool => $application->awaitsClientDecision());

        /* Every client sees every student; tiers only cap a student's active projects. */
        $capacity = StudentTier::summary($user);

        return Inertia::render('client/students/show', [
            /*
             * The Tier I team this profile stands for — Group Name, Group
             * Description, the combined Group Skills and the member roster —
             * or null for a Tier II student, shown as an individual.
             */
            'group' => $group?->toArray(),
            'student' => [
                'id' => $user->id,
                'name' => $user->name,
                'avatarUrl' => $user->avatarUrl(),
                'headline' => $profile->headline,
                'biography' => $profile->biography,
                'school' => $profile->school?->name,
                'course' => $profile->course?->name,
                'yearLevel' => $profile->year_level,
                'githubUrl' => $profile->github_url,
                'isAvailable' => $profile->is_available,
                /** Deliberately not sent — see RecruitController::toCard(). */
                'rating' => (float) $profile->rating_average,
                'ratingCount' => $profile->ratings_count,
                /* Every rating clients gave, newest first; the screen shows a few and Show all. */
                'reviews' => $user->ratingsReceived()->latest('id')->get()->map->toReview()->values()->all(),
                'isDeactivated' => $user->isDeactivated(),
                'completedProjects' => $profile->completed_projects_count,
                'skills' => $profile->skills->map->only(['name', 'type']),
                // Composed, so a client reads "Towerville, Barangay Muzon,
                // San Jose Del Monte" rather than just the free-text half.
                'location' => $profile->displayLocation(),
                'weeklyHours' => $profile->weekly_hours,
                'availabilityNote' => $profile->availability_note,
                'responseTimeHours' => $profile->response_time_hours,
                'educationNote' => $profile->education_note,
                /*
                 * What the student saved on their own profile: the schools they
                 * went to and the languages they work in (spec 2026-12-03). The
                 * client's view used to show neither.
                 */
                'educations' => $profile->educations
                    ->map(fn (StudentEducation $education): array => [
                        'id' => $education->id,
                        'school' => $education->school,
                        'qualification' => $education->displayQualification(),
                        'years' => $education->displayYears(),
                        'description' => $education->description,
                    ])
                    ->values()
                    ->all(),
                'languages' => $profile->languages
                    ->map(fn (StudentLanguage $language): array => [
                        'id' => $language->id,
                        'name' => $language->name,
                        'proficiencyLabel' => $language->proficiency->label(),
                    ])
                    ->values()
                    ->all(),
                /*
                 * Student Background History. This is the evidence a client
                 * reads before hiring, and until the student module could
                 * write it there was nothing here but a single link.
                 */
                'portfolio' => $profile->portfolioItems
                    ->map(fn (StudentPortfolioItem $item): array => [
                        'id' => $item->id,
                        'title' => $item->title,
                        'role' => $item->role,
                        'description' => $item->description,
                        'year' => $item->year,
                        'url' => $item->url,
                        'repositoryUrl' => $item->repository_url,
                        'skills' => $item->skills->pluck('name')->values()->all(),
                    ])
                    ->values()
                    ->all(),
            ],
            /** Lets the profile screen show "already invited" instead of a dead invite button. */
            'existingApplications' => $links->map(fn (Application $application) => [
                'id' => $application->id,
                'projectId' => $application->project->id,
                'projectSlug' => $application->project->slug,
                'projectTitle' => $application->project->title,
                'status' => $application->status->value,
                'statusLabel' => $application->status->label(),
                'isAccepted' => $application->status === ApplicationStatus::Accepted,
                /* A pending invitation this business sent can be cancelled from here (spec 2026-12-06). */
                'canCancel' => $application->canBeCancelled(),
            ])->values(),

            /*
             * The student's own applications still waiting on this business
             * (spec 2026-12-03). While there is one, the screen offers Accept
             * and Reject for it instead of an invitation — the same answer the
             * applicants screen gives — and InviteStudentRequest refuses one.
             */
            'pendingApplications' => $awaitingDecision->map(fn (Application $application): array => [
                'id' => $application->id,
                'projectTitle' => $application->project->title,
                'projectSlug' => $application->project->slug,
                'statusLabel' => $application->status->label(),
            ])->values(),

            /*
             * The postings this student is not already on. Without these the
             * screen could show a profile but offer nothing to do with it,
             * which is what the recruit flow used to dead-end into.
             */
            'invitableProjects' => Project::query()
                ->forTeam($request->user()->currentTeam)
                ->whereIn('status', [ProjectStatus::Open, ProjectStatus::PendingReview, ProjectStatus::InProgress])
                /* A cancelled invitation can be sent again (spec 2026-12-06). */
                ->whereNotIn('id', $links
                    ->reject(fn (Application $application): bool => $application->status === ApplicationStatus::Cancelled)
                    ->pluck('project.id'))
                /*
                 * A posting with an invitation still pending to another
                 * student is listed but cannot be picked (spec 2026-12-06):
                 * one pending invitation per posting, which
                 * ProjectApplicationController::invite enforces.
                 */
                ->with(['applications' => fn ($applications) => $applications->pendingInvitations()->with('student')])
                ->orderBy('title')
                ->get(['id', 'slug', 'title'])
                ->map(fn (Project $project) => [
                    'id' => $project->id,
                    'slug' => $project->slug,
                    'title' => $project->title,
                    'pendingInvitee' => $project->applications->first()?->student->name,
                ])
                ->values(),

            'canInvite' => $request->user()->isVerifiedForOperating(),

            /*
             * Every project slot the student's tier allows is taken, so an
             * invitation could not be accepted yet. The screen says so, with
             * the slot count, instead of offering the form (StudentTier).
             */
            'isTaken' => $capacity['atCapacity'],
            'capacity' => $capacity,

            'reportCategories' => IssueCategory::options(),
        ]);
    }
}
