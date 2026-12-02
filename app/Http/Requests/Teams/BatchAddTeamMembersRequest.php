<?php

namespace App\Http\Requests\Teams;

use App\Actions\Teams\JoinTeam;
use App\Enums\StudentTeamRole;
use App\Models\Team;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Rules\SchoolEmailAddress;
use App\Rules\UnclaimedTeamRole;
use App\Support\PersonName;
use App\Support\StudentTier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The Project Manager adding up to three teammates at once (Multi-Row Batch
 * Team Invite).
 *
 * Every row is checked before anything is written, and each failure is
 * reported on its own row (members.0.email, members.1.first_name, ...):
 *
 * - a first and last name, and a school email that passes the same rules as
 *   student registration (SchoolEmailAddress, NotDisposableEmail);
 * - no address twice in the batch, not the Project Manager's own, not anyone
 *   already on the team, never a client's or an administrator's account;
 * - an existing student must be free to join (JoinTeam::refusal: not on
 *   another team, not leading one others joined, not tied to a project, the
 *   same tier as the team); a new account is Tier I, so a Tier II team
 *   cannot create one;
 * - at most three rows, and never more than the team's open seats, so the
 *   team stays within Team::MAX_MEMBERS (four, the Project Manager included);
 * - a role, when picked, is Programmer, System Analyst or Quality Assurance
 *   Specialist, still free on the team, and not picked twice in the batch.
 */
class BatchAddTeamMembersRequest extends FormRequest
{
    /** Rows the form allows at most, before seats are counted. */
    public const MAX_ROWS = 3;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $team = $this->team();

        return [
            'members' => ['required', 'array', 'min:1', 'max:'.min(self::MAX_ROWS, $team->remainingSeats())],
            'members.*.first_name' => ['required', 'string', 'max:255', PersonName::rule()],
            'members.*.last_name' => ['required', 'string', 'max:255', PersonName::rule()],
            'members.*.email' => ['required', 'string', 'email', 'max:255', new SchoolEmailAddress, new NotDisposableEmail, 'distinct:ignore_case'],
            'members.*.role' => [
                'nullable',
                'string',
                Rule::enum(StudentTeamRole::class)->only(StudentTeamRole::assignableCases()),
                new UnclaimedTeamRole($team),
            ],
        ];
    }

    /**
     * Check each row against the accounts that already exist.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $team = $this->team();
                $leader = $this->user();
                $joinTeam = app(JoinTeam::class);
                $rolesPicked = [];

                foreach ((array) $this->input('members', []) as $index => $row) {
                    $email = mb_strtolower(trim((string) ($row['email'] ?? '')));
                    $role = $row['role'] ?? null;

                    if (filled($role)) {
                        if (in_array($role, $rolesPicked, true)) {
                            $validator->errors()->add("members.{$index}.role", __('Each role goes to one person. Pick a different role for this row.'));
                        }

                        $rolesPicked[] = $role;
                    }

                    if ($email === '' || $validator->errors()->has("members.{$index}.email")) {
                        continue;
                    }

                    if ($email === mb_strtolower((string) $leader?->email)) {
                        $validator->errors()->add("members.{$index}.email", __('That is your own address — you are already on the team.'));

                        continue;
                    }

                    $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

                    if ($existing === null) {
                        /* A new account starts at Tier I, so it never joins a Tier II team. */
                        $refusal = $joinTeam->tierRefusal($team, StudentTier::TIER_ONE);

                        if ($refusal !== null) {
                            $validator->errors()->add("members.{$index}.email", $refusal);
                        }

                        continue;
                    }

                    if ($existing->belongsToTeam($team)) {
                        $validator->errors()->add("members.{$index}.email", __(':name is already on this team.', ['name' => $existing->name]));

                        continue;
                    }

                    if (! $existing->isStudent()) {
                        $validator->errors()->add("members.{$index}.email", __('This address belongs to a client or administrator account, not a student.'));

                        continue;
                    }

                    if ($existing->isDeactivated()) {
                        $validator->errors()->add("members.{$index}.email", __(':name’s account is deactivated, so they cannot be added.', ['name' => $existing->name]));

                        continue;
                    }

                    $refusal = $joinTeam->refusal($existing, $team);

                    if ($refusal !== null) {
                        $validator->errors()->add("members.{$index}.email", $refusal);
                    }
                }
            },
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'members.max' => __('Your team has room for :max more. A team holds '.Team::MAX_MEMBERS.' people including you.'),
            'members.required' => __('Add at least one teammate.'),
            'members.*.first_name.required' => __('Enter their first name.'),
            'members.*.last_name.required' => __('Enter their last name.'),
            'members.*.first_name.regex' => __('A first name may only contain letters, spaces, periods, apostrophes and hyphens.'),
            'members.*.last_name.regex' => __('A last name may only contain letters, spaces, periods, apostrophes and hyphens.'),
            'members.*.email.required' => __('Enter their school email.'),
            'members.*.email.email' => __('Enter a valid email address.'),
            'members.*.email.distinct' => __('This address is already in another row.'),
        ];
    }

    /**
     * The team from the URL.
     */
    protected function team(): Team
    {
        $team = $this->route('team');

        abort_if(! $team instanceof Team, 404);

        return $team;
    }
}
