<?php

namespace App\Http\Controllers\Client;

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
use Illuminate\Http\RedirectResponse;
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
            ->get()
            ->map(fn (Application $application) => $this->toApplicant($application));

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
     * Shape an application for the applicants screen.
     *
     * @return array<string, mixed>
     */
    protected function toApplicant(Application $application): array
    {
        $profile = $application->student->studentProfile;

        return [
            'id' => $application->id,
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
                'skills' => $profile?->skills->pluck('name') ?? collect(),
            ],
        ];
    }
}
