<?php

namespace App\Rules;

use App\Enums\StudentTeamRole;
use App\Models\Team;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A team role nobody on the team holds or has been promised yet.
 *
 * Each of the four roles (StudentTeamRole) has one holder per team, which the
 * unique index on team_members also enforces. Invitations still pending count
 * as holders (Team::takenRoles), because the seat they promise carries its role.
 */
class UnclaimedTeamRole implements ValidationRule
{
    public function __construct(
        protected Team $team,
        protected ?int $exceptUserId = null,
    ) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $role = StudentTeamRole::tryFrom((string) $value);

        if ($role === null) {
            return;
        }

        if (in_array($role->value, $this->team->takenRoles($this->exceptUserId), true)) {
            $fail(__('This team already has a :role. Each of the four roles is held by one person.', [
                'role' => $role->label(),
            ]));
        }
    }
}
