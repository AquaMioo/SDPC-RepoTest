export type TeamRole = 'owner' | 'admin' | 'member';

/** The four jobs on a student team, one holder each (App\Enums\StudentTeamRole). */
export type StudentTeamRole =
    | 'project_manager'
    | 'programmer'
    | 'system_analyst'
    | 'quality_assurance_specialist';

export type Team = {
    id: number;
    name: string;
    slug: string;
    /** Where the team came from, not whether anybody else is in it. */
    isPersonal: boolean;
    role?: TeamRole;
    roleLabel?: string;
    isCurrent?: boolean;
    /** How many people are actually in it. */
    memberCount?: number;
};

export type TeamMember = {
    id: number;
    name: string;
    email: string;
    /** Resolved by User::avatarUrl(); null when the account has no picture. */
    avatarUrl?: string | null;
    role: TeamRole;
    role_label: string;
    /** Their student team role, or null while unassigned (and on a client's team). */
    teamRole?: StudentTeamRole | null;
    teamRoleLabel?: string;
};

export type TeamInvitation = {
    code: string;
    email: string;
    role: TeamRole;
    role_label: string;
    created_at: string;
};

export type TeamInvitationContext = {
    code: string;
    teamName: string;
};

export type DashboardInvitation = {
    code: string;
    inviterName: string;
    team: {
        name: string;
        slug: string;
    };
};

export type TeamPermissions = {
    canUpdateTeam: boolean;
    canDeleteTeam: boolean;
    canAddMember: boolean;
    canUpdateMember: boolean;
    canRemoveMember: boolean;
    canCreateInvitation: boolean;
    canCancelInvitation: boolean;
};

export type RoleOption = {
    value: TeamRole | StudentTeamRole;
    label: string;
};
