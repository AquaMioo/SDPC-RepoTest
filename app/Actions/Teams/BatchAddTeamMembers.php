<?php

namespace App\Actions\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\AddedToTeam;
use App\Services\Verification\SchoolEmailVerifier;
use App\Support\PersonName;
use App\Support\StudentTier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Add up to three teammates at once — the Multi-Row Batch Team Invite.
 *
 * The rows arrive already validated (BatchAddTeamMembersRequest). They are
 * written in ONE transaction, under a lock on the team, so a batch lands whole
 * or not at all and two batches cannot overfill the team between them:
 *
 * - A school email nobody has registered becomes a student account the way
 *   student registration makes one: role student, the school address as the
 *   account email, verified now (the Project Manager vouched for a teammate
 *   by their school address, exactly the address the code login proves),
 *   no password — they sign in with "Log in with a school email code" — and
 *   the school's verification recorded when its domain is on the list. They
 *   are seated straight on this team (current_team_id, so {current_team}
 *   routes open for them), with the row's role or none.
 * - An existing student joins through JoinTeam, the same path as accepting a
 *   team invitation: their own solo team is dissolved, their other team
 *   invitations are cancelled, and they are seated in the team's project chats.
 *
 * Nobody added here is ever the Project Manager; that role is the registering
 * student's own, and moves only by transfer. The emails go out after the
 * commit, and a failed send is logged, never allowed to undo the batch.
 */
class BatchAddTeamMembers
{
    public function __construct(
        private readonly JoinTeam $joinTeam,
        private readonly SchoolEmailVerifier $schoolEmailVerifier,
    ) {}

    /**
     * Add the rows to the team.
     *
     * @param  list<array{first_name: string, last_name: string, email: string, role?: string|null}>  $rows
     * @return list<User> the students added, in row order
     */
    public function handle(Team $team, User $projectManager, array $rows): array
    {
        $added = DB::transaction(function () use ($team, $projectManager, $rows): array {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            if (count($rows) > $team->remainingSeats()) {
                throw ValidationException::withMessages([
                    'members' => __('Your team has room for :count more. A team holds :max people including you.', [
                        'count' => $team->remainingSeats(),
                        'max' => Team::MAX_MEMBERS,
                    ]),
                ]);
            }

            $added = [];

            foreach ($rows as $index => $row) {
                $email = mb_strtolower(trim($row['email']));
                $role = StudentTeamRole::tryFrom((string) ($row['role'] ?? ''));

                if ($role === StudentTeamRole::ProjectManager) {
                    $role = null;
                }

                $existing = User::query()->whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();

                /* A new account starts at Tier I; Tier I and Tier II never share a team. */
                $tierRefusal = $existing === null ? $this->joinTeam->tierRefusal($team, StudentTier::TIER_ONE) : null;

                if ($tierRefusal !== null) {
                    throw ValidationException::withMessages(["members.{$index}.email" => $tierRefusal]);
                }

                $added[] = $existing === null
                    ? ['user' => $this->provision($team, $row, $email, $role), 'newAccount' => true]
                    : ['user' => $this->attach($team, $projectManager, $existing, $role, $index), 'newAccount' => false];
            }

            return $added;
        });

        foreach ($added as $entry) {
            try {
                $entry['user']->notify(new AddedToTeam($team, $projectManager, $entry['newAccount']));
            } catch (Throwable $exception) {
                Log::warning('A student was added to a team but could not be emailed.', [
                    'team_id' => $team->id,
                    'user_id' => $entry['user']->id,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }

        return array_map(fn (array $entry): User => $entry['user'], $added);
    }

    /**
     * Create the student account and seat it on the team.
     *
     * @param  array{first_name: string, last_name: string, email: string}  $row
     */
    protected function provision(Team $team, array $row, string $email, ?StudentTeamRole $role): User
    {
        /* Saved title-cased, the same as a sign up (PersonName). */
        $firstName = PersonName::format($row['first_name']);
        $lastName = PersonName::format($row['last_name']);

        $user = new User;
        $user->forceFill([
            'name' => trim($firstName.' '.$lastName),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'password' => null,
            'role' => UserRole::Student,
            'status' => UserStatus::Approved,
            'email_verified_at' => now(),
        ])->save();

        $team->memberships()->create([
            'user_id' => $user->id,
            'role' => TeamRole::Member,
            'team_role' => $role,
        ]);

        $user->switchTeam($team);

        $this->schoolEmailVerifier->confirmAtSignUp($user, $email);

        return $user;
    }

    /**
     * Bring an existing student onto the team through the usual join path.
     */
    protected function attach(Team $team, User $projectManager, User $student, ?StudentTeamRole $role, int $index): User
    {
        $refusal = $this->joinTeam->refusal($student, $team);

        if ($refusal !== null) {
            throw ValidationException::withMessages(["members.{$index}.email" => $refusal]);
        }

        /* An invitation accepted on the spot, so the join is recorded the way every other one is. */
        $invitation = TeamInvitation::query()->create([
            'team_id' => $team->id,
            'email' => $student->email,
            'role' => TeamRole::Member,
            'team_role' => $role,
            'invited_by' => $projectManager->id,
            'expires_at' => now()->addDays(3),
        ]);

        $this->joinTeam->handle($student, $invitation);

        return $student->fresh();
    }
}
