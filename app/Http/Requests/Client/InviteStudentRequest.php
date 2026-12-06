<?php

namespace App\Http\Requests\Client;

use App\Enums\ApplicationSource;
use App\Enums\ApplicationStatus;
use App\Enums\ProjectStatus;
use App\Enums\TeamPermission;
use App\Enums\UserRole;
use App\Models\Application;
use App\Models\Project;
use App\Models\User;
use App\Support\StudentGroup;
use App\Support\StudentTier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InviteStudentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $project = $this->route('project');
        $user = $this->user();

        return $project instanceof Project
            && $user !== null
            && $user->belongsToTeam($project->team)
            && $user->hasTeamPermission($project->team, TeamPermission::ManageApplications);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $project = $this->route('project');

        return [
            'user_id' => [
                'required',
                'integer',
                /** Only students can be invited onto a project. */
                Rule::exists('users', 'id')->where('role', UserRole::Student->value),
                /*
                 * One link per student per project — the table enforces it too.
                 * A cancelled invitation does not count: inviting again reopens
                 * that row (spec 2026-12-06).
                 */
                Rule::unique('applications', 'user_id')
                    ->where('project_id', $project instanceof Project ? $project->id : null)
                    ->whereNot('status', ApplicationStatus::Cancelled->value),
            ],
        ];
    }

    /**
     * Refuse a student whose project slots are all taken.
     *
     * A student works on as many projects as their tier allows (StudentTier),
     * so an invitation to somebody at that limit could never be accepted.
     * Said now, to the business asking, rather than left open for them to
     * wait on. The student stays visible on Recruit with the same status.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /*
             * An archived posting is off the student board, and invitations to
             * it are refused here as well (spec 2026-12-04) — hiding it from
             * the screen's list alone would leave the door open to a crafted
             * request. Unarchiving it makes it invitable again.
             */
            $project = $this->route('project');

            if ($project instanceof Project && $project->status === ProjectStatus::Archived) {
                $validator->errors()->add('user_id', __('“:project” is archived. Unarchive it before inviting students to it.', [
                    'project' => $project->title,
                ]));

                return;
            }

            $student = User::query()->find($this->integer('user_id'));

            /*
             * A Tier I team is invited once, through its representative (spec
             * 2026-12-06): the account that signs the MOA. Its other members
             * are not invited on their own, however the request was made.
             */
            $group = $student === null ? null : StudentGroup::for($student);

            if ($group !== null && $group->representative->isNot($student)) {
                $validator->errors()->add('user_id', __(':name is on the team “:team”. Invite the team through its profile instead.', [
                    'name' => $student->name,
                    'team' => $group->name(),
                ]));

                return;
            }

            /*
             * A student who has applied to this business is answered, not
             * invited (spec 2026-12-03): the client accepts or rejects the
             * application they already sent rather than opening a second,
             * conflicting thread of the same conversation.
             */
            $application = $this->applicationAwaitingDecision();

            if ($student !== null && $application !== null) {
                $validator->errors()->add(
                    'user_id',
                    __(':name has already applied to “:project”. Accept or reject that application instead of sending an invitation.', [
                        'name' => $student->name,
                        'project' => $application->project->title,
                    ]),
                );

                return;
            }

            if ($student !== null && StudentTier::isAtCapacity($student)) {
                $validator->errors()->add(
                    'user_id',
                    StudentTier::refusal($student, toThemselves: false).' '.__('They can be invited once a slot opens.'),
                );
            }
        });
    }

    /**
     * The student's own application to one of this business's live postings
     * that is still waiting for the business to accept or reject it.
     */
    protected function applicationAwaitingDecision(): ?Application
    {
        $project = $this->route('project');

        if (! $project instanceof Project) {
            return null;
        }

        return Application::query()
            ->where('user_id', $this->integer('user_id'))
            ->where('source', '!=', ApplicationSource::Invited)
            ->whereIn('status', [ApplicationStatus::Pending, ApplicationStatus::Shortlisted])
            ->whereHas('project', fn ($projects) => $projects->withoutTrashed()->where('team_id', $project->team_id))
            ->with('project:id,title')
            ->first();
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.unique' => 'That student is already linked to this project.',
            'user_id.exists' => 'That student account could not be found.',
        ];
    }
}
