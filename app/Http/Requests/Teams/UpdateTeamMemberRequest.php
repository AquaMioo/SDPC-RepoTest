<?php

namespace App\Http\Requests\Teams;

use App\Enums\StudentTeamRole;
use App\Models\Team;
use App\Models\User;
use App\Rules\UnclaimedTeamRole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The Project Manager assigning, changing or clearing a member's team role.
 *
 * Only Programmer, System Analyst and Quality Assurance Specialist are handed
 * out here; Project Manager moves only through a transfer
 * (TeamManagerController), and nobody changes the Project Manager's own role
 * this way. A blank role leaves the member unassigned.
 */
class UpdateTeamMemberRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $team = $this->route('team');
        $member = $this->route('user');

        abort_if(! $team instanceof Team, 404);

        return [
            'role' => [
                'nullable',
                'string',
                Rule::enum(StudentTeamRole::class)->only(StudentTeamRole::assignableCases()),
                // One holder per role; the member's own role is theirs to keep.
                new UnclaimedTeamRole($team, $member instanceof User ? $member->id : null),
            ],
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
            'role.enum' => __('Choose Programmer, System Analyst or Quality Assurance Specialist. The Project Manager role moves only by transfer.'),
        ];
    }
}
