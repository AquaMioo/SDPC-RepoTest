<?php

namespace App\Enums;

/**
 * What someone may do to a team (team_members.role): its permissions.
 *
 * Owner holds every permission and, on a student team, is always the Project
 * Manager; everyone else is a Member. The job on the team lives apart, in
 * team_members.team_role (StudentTeamRole), since 2026-11-28. The four old
 * job-title cases and Admin are kept only so rows from before still cast —
 * migration 2026_11_28_005709 moved the titles across — and nothing hands
 * them out any more.
 */
enum TeamRole: string
{
    case Owner = 'owner';

    /** @deprecated Job titles moved to StudentTeamRole (team_members.team_role). */
    case ProjectManager = 'project_manager';

    /** @deprecated Job titles moved to StudentTeamRole (team_members.team_role). */
    case QualityAssurance = 'quality_assurance';

    /** @deprecated Job titles moved to StudentTeamRole (team_members.team_role). */
    case SystemAnalyst = 'system_analyst';

    /** @deprecated Job titles moved to StudentTeamRole (team_members.team_role). */
    case LeadProgrammer = 'lead_programmer';

    /** @deprecated Legacy value; kept so existing memberships still cast. */
    case Admin = 'admin';

    /** Everyone on a team who is not its owner. */
    case Member = 'member';

    /**
     * Get the display label for the role.
     */
    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::ProjectManager => 'Project Manager',
            self::QualityAssurance => 'Quality Assurance',
            self::SystemAnalyst => 'System Analyst',
            self::LeadProgrammer => 'Lead Programmer',
            self::Admin => 'Admin',
            self::Member => 'Member',
        };
    }

    /**
     * Get all the permissions for this role.
     *
     * @return array<TeamPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner => TeamPermission::cases(),
            self::Admin => [
                TeamPermission::UpdateTeam,
                TeamPermission::CreateInvitation,
                TeamPermission::CancelInvitation,
                TeamPermission::ManageProjects,
                TeamPermission::ManageApplications,
                TeamPermission::UpdateClientProfile,
            ],
            /*
             * The job titles describe what someone does on the team, not what
             * they may do to the team account. Team management stays with the
             * owner until someone asks for it to be shared.
             */
            self::ProjectManager,
            self::QualityAssurance,
            self::SystemAnalyst,
            self::LeadProgrammer,
            self::Member => [],
        };
    }

    /**
     * Determine if the role has the given permission.
     */
    public function hasPermission(TeamPermission $permission): bool
    {
        return in_array($permission, $this->permissions());
    }

    /**
     * Get the hierarchy level for this role.
     * Higher numbers indicate higher privileges.
     */
    public function level(): int
    {
        return match ($this) {
            self::Owner => 3,
            self::Admin => 2,
            self::ProjectManager,
            self::QualityAssurance,
            self::SystemAnalyst,
            self::LeadProgrammer,
            self::Member => 1,
        };
    }

    /**
     * Check if this role is at least as privileged as another role.
     */
    public function isAtLeast(TeamRole $role): bool
    {
        return $this->level() >= $role->level();
    }
}
