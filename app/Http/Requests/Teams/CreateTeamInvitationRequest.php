<?php

namespace App\Http\Requests\Teams;

use App\Enums\StudentTeamRole;
use App\Models\Team;
use App\Rules\RegisteredStudent;
use App\Rules\UnclaimedTeamRole;
use App\Rules\UniqueTeamInvitation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTeamInvitationRequest extends FormRequest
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
            // Only somebody who already has a student account: an invitation
            // cannot be accepted by an address nobody has signed up with.
            'email' => ['required', 'string', 'email', 'max:255', new RegisteredStudent, new UniqueTeamInvitation($team)],
            // Programmer, System Analyst or Quality Assurance Specialist —
            // never Project Manager, which moves only by transfer.
            'role' => ['required', 'string', Rule::enum(StudentTeamRole::class)->only(StudentTeamRole::assignableCases()), new UnclaimedTeamRole($team)],
        ];
    }
}
