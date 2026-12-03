<?php

namespace App\Actions\Teams;

use App\Enums\StudentTeamRole;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\TeamInvitation as TeamInvitationNotification;
use App\Support\StudentTier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Add Teammates — the team's one way to invite (spec 2026-12-04).
 *
 * Invite Member was merged into it: every row, whoever it names, becomes a
 * team invitation carrying the role the Project Manager picked, and the
 * invitee answers it through the usual invitation workflow
 * (TeamInvitationController::accept → JoinTeam).
 *
 * - An existing student is invited as their own account — no second account
 *   is made — and gets the invitation in their inbox and their bell.
 * - An address nobody has registered gets the same invitation by email, with
 *   a signed link to the sign up screen that fills in and proves that school
 *   address (RegistrationController::invitation). Once they have registered,
 *   the invitation is waiting for them on their dashboard, still carrying its
 *   team and role: it is keyed by the address.
 *
 * The rows arrive already validated (BatchAddTeamMembersRequest). They are
 * written in ONE transaction, under a lock on the team, so a batch lands
 * whole or not at all and two batches cannot overfill the team between them
 * (a pending invitation holds a seat and its role). The emails go out after
 * the commit, and a failed send is logged, never allowed to undo the batch.
 * Nobody invited here is ever the Project Manager; that role moves only by
 * transfer.
 */
class BatchAddTeamMembers
{
    public function __construct(private readonly JoinTeam $joinTeam) {}

    /**
     * Invite the rows to the team.
     *
     * @param  list<array{email: string, user: User|null, role: StudentTeamRole|null}>  $rows
     * @return list<TeamInvitation> the invitations sent, in row order
     */
    public function handle(Team $team, User $projectManager, array $rows): array
    {
        $invitations = DB::transaction(function () use ($team, $projectManager, $rows): array {
            Team::query()->whereKey($team->id)->lockForUpdate()->first();

            if (count($rows) > $team->remainingSeats()) {
                throw ValidationException::withMessages([
                    'members' => __('Your team has room for :count more. A team holds :max people including you.', [
                        'count' => $team->remainingSeats(),
                        'max' => Team::MAX_MEMBERS,
                    ]),
                ]);
            }

            $invitations = [];

            foreach ($rows as $index => $row) {
                $role = $row['role'] === StudentTeamRole::ProjectManager ? null : $row['role'];

                /* Looked up again: the address may have been registered since the form was checked. */
                $account = $row['user'] ?? User::query()->whereRaw('LOWER(email) = ?', [$row['email']])->first();

                $refusal = $account === null
                    /* A new account starts at Tier I; Tier I and Tier II never share a team. */
                    ? $this->joinTeam->tierRefusal($team, StudentTier::TIER_ONE)
                    : $this->joinTeam->refusal($account, $team);

                if ($refusal !== null) {
                    throw ValidationException::withMessages(["members.{$index}.username_or_email" => $refusal]);
                }

                $invitations[] = [
                    'invitation' => $team->invitations()->create([
                        'email' => $account?->email ?? $row['email'],
                        /* A Member, promised the team role the Project Manager picked. */
                        'role' => TeamRole::Member,
                        'team_role' => $role,
                        'invited_by' => $projectManager->id,
                        'expires_at' => now()->addDays(3),
                    ]),
                    'account' => $account,
                ];
            }

            return $invitations;
        });

        foreach ($invitations as $sent) {
            $this->send($sent['invitation'], $sent['account']);
        }

        return array_map(fn (array $sent): TeamInvitation => $sent['invitation'], $invitations);
    }

    /**
     * Email the invitation: to the account when there is one (and its bell),
     * otherwise to the address, with the link to sign up.
     */
    protected function send(TeamInvitation $invitation, ?User $account): void
    {
        try {
            $account !== null
                ? $account->notify(new TeamInvitationNotification($invitation))
                : Notification::route('mail', $invitation->email)->notify(new TeamInvitationNotification($invitation));
        } catch (Throwable $exception) {
            Log::warning('A team invitation was saved but could not be emailed.', [
                'team_id' => $invitation->team_id,
                'invitation_id' => $invitation->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
