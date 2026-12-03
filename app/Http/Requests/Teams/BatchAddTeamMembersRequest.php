<?php

namespace App\Http\Requests\Teams;

use App\Actions\Teams\JoinTeam;
use App\Actions\Teams\LookUpStudents;
use App\Enums\StudentTeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Rules\SchoolEmailAddress;
use App\Rules\UnclaimedTeamRole;
use App\Support\StudentTier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator as ValidatorFactory;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Add Teammates: the Project Manager invites up to three people at once.
 *
 * Since 2026-12-04 it is the team's only way to invite (Invite Member was
 * merged into it). A row is a "Username or Email" and, optionally, a role —
 * the inviter no longer types anybody's name. Every row is checked before
 * anything is written, and each failure is reported on its own row
 * (members.0.username_or_email, members.1.role, ...):
 *
 * - a picked suggestion (user_id), a username (LookUpStudents::byUsername —
 *   matched whole, and refused when it matches nobody or more than one
 *   student) or an email address;
 * - an email nobody has registered must pass the same rules as student
 *   registration (SchoolEmailAddress, NotDisposableEmail), and a new account
 *   starts at Tier I, so a Tier II team cannot invite one;
 * - an existing account must be a student who is not deactivated, not the
 *   Project Manager, not on the team already, not already invited to it, and
 *   free to join (JoinTeam::refusal: not on another team, not leading one
 *   others joined, not tied to a project, the same tier as the team);
 * - nobody twice in the batch, at most three rows and never more than the
 *   team's open seats (Team::MAX_MEMBERS counts pending invitations);
 * - a role, when picked, is Programmer, System Analyst or Quality Assurance
 *   Specialist, still free on the team, and not picked twice in the batch.
 */
class BatchAddTeamMembersRequest extends FormRequest
{
    /** Rows the form allows at most, before seats are counted. */
    public const MAX_ROWS = 3;

    /**
     * The account or address each row resolved to, by row index.
     *
     * @var array<int, array{email: string, user: User|null}>
     */
    protected array $resolved = [];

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
            'members.*.username_or_email' => ['required', 'string', 'max:255'],
            /* Set when a suggestion was picked from the list. */
            'members.*.user_id' => ['nullable', 'integer'],
            'members.*.role' => [
                'nullable',
                'string',
                Rule::enum(StudentTeamRole::class)->only(StudentTeamRole::assignableCases()),
                new UnclaimedTeamRole($team),
            ],
        ];
    }

    /**
     * Resolve each row to an account or an address, and check it.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $team = $this->team();
                $rolesPicked = [];
                $emailsPicked = [];

                foreach ((array) $this->input('members', []) as $index => $row) {
                    $role = $row['role'] ?? null;

                    if (filled($role)) {
                        if (in_array($role, $rolesPicked, true)) {
                            $validator->errors()->add("members.{$index}.role", __('Each role goes to one person. Pick a different role for this row.'));
                        }

                        $rolesPicked[] = $role;
                    }

                    $field = "members.{$index}.username_or_email";

                    if ($validator->errors()->has($field)) {
                        continue;
                    }

                    $resolved = $this->resolve($row, $field, $validator);

                    if ($resolved === null) {
                        continue;
                    }

                    if (in_array($resolved['email'], $emailsPicked, true)) {
                        $validator->errors()->add($field, __('This student is already in another row.'));

                        continue;
                    }

                    $emailsPicked[] = $resolved['email'];

                    $refusal = $resolved['user'] === null
                        ? $this->newAddressRefusal($team, $resolved['email'])
                        : $this->accountRefusal($team, $resolved['user']);

                    if ($refusal !== null) {
                        $validator->errors()->add($field, $refusal);

                        continue;
                    }

                    $this->resolved[$index] = $resolved;
                }
            },
        ];
    }

    /**
     * The rows as accounts or addresses to invite, each with its role.
     *
     * @return list<array{email: string, user: User|null, role: StudentTeamRole|null}>
     */
    public function invitees(): array
    {
        $rows = (array) $this->validated('members');

        return array_values(array_map(fn (int $index): array => [
            ...$this->resolved[$index],
            'role' => StudentTeamRole::tryFrom((string) ($rows[$index]['role'] ?? '')),
        ], array_keys($rows)));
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
            'members.*.username_or_email.required' => __('Enter their username or school email.'),
        ];
    }

    /**
     * Work out which account or address a row means.
     *
     * @param  array<string, mixed>  $row
     * @return array{email: string, user: User|null}|null
     */
    protected function resolve(array $row, string $field, Validator $validator): ?array
    {
        $typed = trim((string) ($row['username_or_email'] ?? ''));

        if (filled($row['user_id'] ?? null)) {
            $picked = User::query()->find((int) $row['user_id']);

            if ($picked === null) {
                $validator->errors()->add($field, __('That student account could not be found. Pick them again from the suggestions.'));

                return null;
            }

            return ['email' => mb_strtolower($picked->email), 'user' => $picked];
        }

        if (str_contains($typed, '@')) {
            $email = mb_strtolower($typed);

            $check = ValidatorFactory::make(['email' => $email], ['email' => ['email', 'max:255']]);

            if ($check->fails()) {
                $validator->errors()->add($field, __('Enter a valid email address.'));

                return null;
            }

            return [
                'email' => $email,
                'user' => User::query()->whereRaw('LOWER(email) = ?', [$email])->first(),
            ];
        }

        $matches = app(LookUpStudents::class)->byUsername($typed);

        if ($matches->count() !== 1) {
            $validator->errors()->add($field, $matches->isEmpty()
                ? __('No student goes by “:username”. Pick one from the suggestions, or enter their school email.', ['username' => $typed])
                : __('More than one student goes by “:username”. Pick the right one from the suggestions, or enter their email.', ['username' => $typed]));

            return null;
        }

        $student = $matches->sole();

        return ['email' => mb_strtolower($student->email), 'user' => $student];
    }

    /**
     * Why an address nobody has registered cannot be invited, or null.
     */
    protected function newAddressRefusal(Team $team, string $email): ?string
    {
        $check = ValidatorFactory::make(
            ['email' => $email],
            ['email' => [new SchoolEmailAddress, new NotDisposableEmail]],
        );

        if ($check->fails()) {
            return $check->errors()->first('email');
        }

        if ($this->alreadyInvited($team, $email)) {
            return __('An invitation has already been sent to this email address.');
        }

        /* A new account starts at Tier I, so it never joins a Tier II team. */
        return app(JoinTeam::class)->tierRefusal($team, StudentTier::TIER_ONE);
    }

    /**
     * Why an existing account cannot be invited, or null.
     */
    protected function accountRefusal(Team $team, User $account): ?string
    {
        return match (true) {
            $account->is($this->user()) => __('That is you — you are already on the team.'),
            $account->belongsToTeam($team) => __(':name is already on this team.', ['name' => $account->name]),
            ! $account->isStudent() => __('This address belongs to a client or administrator account, not a student.'),
            $account->isDeactivated() => __(':name’s account is deactivated, so they cannot be invited.', ['name' => $account->name]),
            $this->alreadyInvited($team, $account->email) => __(':name already has an invitation to this team.', ['name' => $account->name]),
            default => app(JoinTeam::class)->refusal($account, $team),
        };
    }

    /**
     * Whether an invitation to this team is still waiting on the address.
     */
    protected function alreadyInvited(Team $team, string $email): bool
    {
        return TeamInvitation::query()
            ->where('team_id', $team->id)
            ->pendingFor($email)
            ->exists();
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
