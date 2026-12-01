<?php

namespace App\Http\Requests\Teams;

use App\Models\RepresentativeAppeal;
use App\Models\Team;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A remaining member's appeal to replace the team's representative on one project.
 *
 * The contract must be one this team builds (agreements.student_team_id);
 * whether the member may appeal for it is FileRepresentativeAppeal's call,
 * which can say why not.
 */
class FileRepresentativeAppealRequest extends FormRequest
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
            'agreement_id' => [
                'required',
                'integer',
                Rule::exists('agreements', 'id')->where('student_team_id', $team->id)->whereNull('deleted_at'),
            ],
            'reason' => ['required', 'string', 'min:10', 'max:'.RepresentativeAppeal::MAX_REASON],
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
            'agreement_id.exists' => __('That project is not one your team is building.'),
            'reason.required' => __('Say why the representative needs to be replaced.'),
            'reason.min' => __('Say a little more about why the representative needs to be replaced (at least :min characters).'),
        ];
    }
}
