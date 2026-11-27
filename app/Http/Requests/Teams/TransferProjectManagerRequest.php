<?php

namespace App\Http\Requests\Teams;

use App\Enums\StudentTeamRole;
use App\Models\Team;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The Project Manager handing the role to another member of the team.
 *
 * `former_role` is what the outgoing Project Manager takes: one of the three
 * other roles, "none" to stay unassigned, or left out to swap with the new
 * Project Manager's current role.
 */
class TransferProjectManagerRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $team = $this->route('team');

        abort_if(! $team instanceof Team, 404);

        return [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('team_members', 'user_id')->where('team_id', $team->id),
                Rule::notIn([$this->user()?->id]),
            ],
            'former_role' => [
                'nullable',
                'string',
                Rule::in([...array_map(fn (StudentTeamRole $role): string => $role->value, StudentTeamRole::assignableCases()), 'none']),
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
            'user_id.exists' => __('Choose another member of this team.'),
            'user_id.not_in' => __('Choose another member of this team.'),
        ];
    }
}
