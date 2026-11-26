export type UserStatus = 'pending' | 'approved' | 'monitored' | 'deactivated';

export type AdminUserRow = {
    id: number;
    name: string;
    avatarUrl: string | null;
    email: string;
    role: string;
    roleLabel: string;
    status: UserStatus;
    verified: boolean;
    isSelf: boolean;
    credentialStatus: string | null;
    credentialStatusLabel: string | null;
};

export type StatusOption = {
    value: UserStatus;
    label: string;
};

export type AdminStats = {
    totalUsers: number;
    byStatus: Record<UserStatus, number>;
    byRole: Record<string, number>;
    approvedPercentage: number;
    pendingReview: number;
    deactivated: number;
    /** Every posting that has not been removed, for the summary's bars. */
    totalProjects: number;
    projectsByStatus: { open: number; archived: number; completed: number };
};

/** A row in the posting review queue, built by App\Support\AdminPostingQueue. */
export type AdminPosting = {
    slug: string;
    title: string;
    description: string;
    category: string;
    /** The client's own description, untruncated, for the details popup. */
    fullDescription: string;
    objectives: string | null;
    industry: string | null;
    business: string;
    city: string | null;
    skills: string[];
    status: string;
    statusLabel: string;
    publishedAt: string | null;
    awaitingDecision: boolean;
    /** False once it is in progress, completed or archived by the client. */
    isModeratable: boolean;
};

/** The legal documents Content Management edits, keyed by their landing-page slug. */
export type LegalDocumentKey =
    'terms-of-service' | 'privacy-policy' | 'terms-of-use' | 'user-agreement';

/** The blocks of copy an administrator maintains. */
export type SiteContentDraft = {
    announcements: string;
} & Record<LegalDocumentKey, string>;
