<?php

namespace App\Http\Controllers\Client;

use App\Actions\Client\CancelInvitation;
use App\Actions\Client\RespondToApplication;
use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\InviteStudentRequest;
use App\Http\Requests\Client\RespondToApplicationRequest;
use App\Models\Application;
use App\Models\Conversation;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Notifications\Client\ProjectInvitation;
use App\Support\StudentGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectApplicationController extends Controller
{
    /**
     * Review the applicants on a posting.
     */
    public function index(Team $currentTeam, Project $project): Response
    {
        Gate::authorize('viewApplicants', $project);

        $applications = $project->applications()
            ->with(['student.studentProfile.school', 'student.studentProfile.course', 'student.studentProfile.skills'])
            ->latest()
            ->get();

        /* Each applicant's Tier I group, placed at once (spec 2026-12-06). */
        $groups = StudentGroup::forStudents($applications->pluck('user_id'));

        $applications = $applications->map(fn (Application $application) => $this->toApplicant($application, $groups->get($application->user_id)));

        return Inertia::render('client/projects/applicants', [
            'project' => [
                /* The messaging endpoint keys on the id, not the slug. */
                'id' => $project->id,
                'slug' => $project->slug,
                'title' => $project->title,
                'isAcceptingApplications' => $project->isAcceptingApplications(),
            ],
            'applications' => $applications,
            'groups' => $applications->groupBy('status')->map->count(),
        ]);
    }

    /**
     * Accept, reject or shortlist an applicant.
     */
    public function update(
        RespondToApplicationRequest $request,
        Team $currentTeam,
        Application $application,
        RespondToApplication $respondToApplication,
    ): RedirectResponse {
        $status = $request->status();

        $respondToApplication->handle($application, $status, $request->user());

        return back()->with('success', match ($status) {
            ApplicationStatus::Accepted => 'Applicant accepted.',
            ApplicationStatus::Rejected => 'Applicant rejected.',
            ApplicationStatus::Shortlisted => 'Applicant shortlisted.',
            default => 'Application updated.',
        });
    }

    /**
     * Invite a student directly onto a posting.
     */
    public function invite(InviteStudentRequest $request, Team $currentTeam, Project $project): RedirectResponse
    {
        $student = $request->integer('user_id');

        $application = DB::transaction(function () use ($project, $student): Application {
            /*
             * One pending invitation per posting (spec 2026-12-06): another
             * student can be invited once that one declines, the client
             * cancels it, or it expires after 72 hours. Checked under a lock
             * on the posting's row, so two tabs or a double click cannot both
             * find it free.
             */
            Project::query()->whereKey($project->id)->lockForUpdate()->first();

            $pending = $project->applications()
                ->pendingInvitations()
                ->with('student')
                ->first();

            if ($pending !== null) {
                throw ValidationException::withMessages([
                    'user_id' => __('Your invitation to :name for “:project” is still pending. You can invite another student once they decline it or it expires.', [
                        'name' => $pending->student->name,
                        'project' => $project->title,
                    ]),
                ]);
            }

            /*
             * A cancelled invitation is reopened rather than duplicated: the
             * table holds one row per student per posting, and cancelling
             * must not lock the business out of asking again (spec
             * 2026-12-06). Sent now, so its 72 hours start now.
             */
            $cancelled = $project->applications()
                ->where('user_id', $student)
                ->where('status', ApplicationStatus::Cancelled)
                ->first();

            if ($cancelled !== null) {
                $cancelled->forceFill([
                    'status' => ApplicationStatus::Pending,
                    'source' => ApplicationSource::Invited,
                    'responded_by' => null,
                    'responded_at' => null,
                    'created_at' => now(),
                ])->save();

                return $cancelled;
            }

            return $project->applications()->create([
                'user_id' => $student,
                'status' => ApplicationStatus::Pending,
                'source' => ApplicationSource::Invited,
            ]);
        });

        /*
         * Open the thread with the invitation rather than waiting for someone
         * to press Message. The invitation is the introduction, so the inbox
         * should hold it from that moment — otherwise a client who has just
         * invited a student opens Messages and finds nothing there.
         */
        Conversation::firstOrCreate([
            'project_id' => $project->id,
            'user_id' => $student,
        ]);

        /*
         * Inviting was silent until now: the row and the thread were both
         * created and the student was told neither, so an invitation only
         * surfaced to somebody who happened to open their workflow.
         */
        User::query()->find($student)?->notify(new ProjectInvitation($application));

        return back()->with('success', 'Invitation sent.');
    }

    /**
     * Take back an invitation before the student answers it (spec 2026-12-06).
     *
     * Refused in words — as a toast, since every client screen offering this
     * reads toasts — when the student has already answered, it has expired,
     * or an agreement was drafted from it.
     */
    public function cancelInvitation(
        Request $request,
        Team $currentTeam,
        Project $project,
        Application $application,
        CancelInvitation $cancelInvitation,
    ): RedirectResponse {
        abort_unless($application->project_id === $project->id, 404);

        Gate::authorize('cancelInvitation', $application);

        try {
            $cancelInvitation->handle($application, $request->user());
        } catch (ValidationException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => collect($exception->errors())->flatten()->first()]);

            return back()->withErrors($exception->errors());
        }

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Invitation to :name cancelled.', ['name' => $application->student->name]),
        ]);

        return back();
    }

    /**
     * Shape an application for the applicants screen.
     *
     * @return array<string, mixed>
     */
    protected function toApplicant(Application $application, ?StudentGroup $group = null): array
    {
        $profile = $application->student->studentProfile;

        return [
            'id' => $application->id,
            /*
             * A Tier I applicant is a team (spec 2026-12-06): the screen shows
             * its Group Name, Group Description and Group Skills. Null for a
             * Tier II applicant, shown with their own Description and Skills.
             */
            'group' => $group === null ? null : [
                'name' => $group->name(),
                'memberCount' => $group->members->count(),
                'description' => $group->description(),
                'skills' => $group->skills()->pluck('name')->values()->all(),
            ],
            /* A pending invitation this business sent, which it may still take back. */
            'canCancel' => $application->canBeCancelled(),
            'status' => $application->status->value,
            'statusLabel' => $application->status->label(),
            'isActionable' => $application->status->isActionable(),
            /*
             * Inviting already said yes, so the answer is the student's. The
             * row stays actionable — it can still be shortlisted or taken back
             * — but Accept belongs to the other side.
             */
            'awaitsStudentDecision' => $application->awaitsStudentDecision(),
            'source' => $application->source->value,
            'sourceLabel' => $application->source->label(),
            'coverLetter' => $application->cover_letter,
            'appliedAt' => $application->created_at?->toDateTimeString(),
            'student' => [
                'id' => $application->student->id,
                'name' => $application->student->name,
                /* Through avatarUrl(), like every other face on the platform. */
                'avatarUrl' => $application->student->avatarUrl(),
                'headline' => $profile?->headline,
                'school' => $profile?->school?->name,
                'course' => $profile?->course?->abbreviation ?? $profile?->course?->name,
                'yearLevel' => $profile?->year_level,
                'rating' => $profile?->rating_average,
                'completedProjects' => $profile?->completed_projects_count,
                /* Shown under the name to everybody (owner, 2026-10-09). */
                'isDeactivated' => $application->student->isDeactivated(),
                'isAvailable' => $profile?->is_available ?? false,
                'description' => $profile?->biography,
                'skills' => $profile?->skills->pluck('name') ?? collect(),
            ],
        ];
    }
}
