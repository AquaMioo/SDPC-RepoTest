import type { StudentTierSummary } from './tier';

export type SelectOption = {
    value: string;
    label: string;
};

export type ProjectFormOptions = {
    schools: { id: number; name: string }[];
    courses: { id: number; name: string; abbreviation: string | null }[];
    skills: { name: string; type: string }[];
};

export type ProjectListItem = {
    slug: string;
    title: string;
    category: string;
    status: string;
    statusLabel: string;
    applicationsOpen: boolean;
    applicationsCount: number;
    pendingApplicationsCount: number;
    skills: string[];
};

export type StudentCard = {
    /** The student's user id — for a team, its representative's. */
    id: number;
    /** The Group Name for a Tier I team, the student's own name otherwise. */
    name: string;
    /** A Tier I student is a team, alone or with others (spec 2026-12-06). */
    isTeam: boolean;
    /** Who invitations and messages reach on a team card; null for an individual. */
    representative: string | null;
    memberCount: number | null;
    /** The Group Description for a team, the student's own Description otherwise. */
    description: string | null;
    /** Every member's school for a team, the student's own otherwise. */
    schools: string[];
    /** How many skills in all; the card shows four and "+N more". */
    skillCount: number;
    /** Resolved by User::avatarUrl(); null when the account has no picture. */
    avatarUrl: string | null;
    headline: string | null;
    school: string | null;
    course: string | null;
    yearLevel: number | null;
    rating: number;
    ratingCount: number;
    completedProjects: number;
    isDeactivated: boolean;
    isAvailable: boolean;
    /** Presentation only — what they may do answers to the credential. */
    isVerified: boolean;
    location: string | null;
    /** Up to two documented portfolio titles, or empty. */
    highlights: string[];
    skills: string[];
    /**
     * The posting a thread can already be opened against, or null when the
     * client has to invite them first. Messaging needs an application row.
     */
    messageableProjectId: number | null;
    /** This business's invitations still waiting on them; each can be cancelled. */
    pendingInvitations: {
        id: number;
        projectSlug: string;
        projectTitle: string;
    }[];
    compatibility: number | null;
    /** One line on why this student fits, from the matching engine. */
    insight: string | null;
    matchedSkills: string[];
    missingSkills: string[];
    /** Tier and active-project slots; a full student stays listed. */
    capacity: StudentTierSummary;
};

export type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page: number;
    last_page: number;
    total: number;
};

/*
 * Mirrors the industry list the design's posting form offers.
 *
 * Typed as readonly string[] rather than `as const`: it feeds a free-text
 * column, so the form state is a plain string and a narrowed literal union
 * would just fight every assignment.
 *
 * Categories are not listed here: App\Enums\ProjectCategory owns them and the
 * create and edit screens receive them as the `categories` prop, so the form,
 * the validation and the matching read one list.
 */
export const INDUSTRIES: readonly string[] = [
    'Retail & grocery',
    'Logistics',
    'Food service',
    'Healthcare',
    'Education',
    'Other',
];

export const TEAM_SIZES = [
    { value: 1, label: '1 student' },
    { value: 3, label: '2–3 students' },
    { value: 5, label: '4–5 students (capstone group)' },
] as const;

type CompletionInput = {
    title: string;
    description: string;
    objectives: string;
    skills: string[];
};

/**
 * Drives the posting form's completeness meter.
 *
 * Deliberately client-side and advisory: it reflects brief quality, not
 * validity, so it must not be confused with the server's validation rules.
 *
 * There is no "add the required skills" line any more. Clients come from every
 * trade and mostly cannot name the stack their system needs — asking them to
 * produced tag lists that were guesses, and the matcher was reading those
 * guesses. It reads the title, description and objectives instead, which is
 * what the client actually knows.
 */
export function projectFormCompletion(data: CompletionInput): {
    percentage: number;
    checklist: { label: string; done: boolean }[];
} {
    const checklist = [
        {
            label: 'Title and description written',
            done: Boolean(data.title && data.description),
        },
        {
            label: 'Describe the users of the system',
            done: describesSystemUsers(data.description),
        },
        { label: 'List the objectives', done: Boolean(data.objectives.trim()) },
    ];

    const done = checklist.filter((item) => item.done).length;

    return {
        percentage: Math.round((done / checklist.length) * 100),
        checklist,
    };
}

/**
 * Who a description can say will use the system: roles, and the phrases that
 * introduce them ("used by our cashiers", "for our staff").
 *
 * Whole words, any case, singular or plural. "user-friendly" and
 * "client-side" are left out: they describe the software, not its users.
 */
const SYSTEM_USER_PATTERN = new RegExp(
    [
        String.raw`\b(?:end[- ])?users?\b(?!-friendly)`,
        String.raw`\b(?:staff|employees?|personnel|faculty|teams?|members?)\b`,
        String.raw`\b(?:managers?|admins?|administrators?|owners?|operators?|supervisors?)\b`,
        String.raw`\b(?:cashiers?|clerks?|receptionists?|accountants?|secretar(?:y|ies)|encoders?)\b`,
        String.raw`\b(?:customers?|clients?(?!-side)|buyers?|sellers?|tenants?|guests?|visitors?|residents?)\b`,
        String.raw`\b(?:students?|teachers?|instructors?|parents?)\b`,
        String.raw`\b(?:patients?|doctors?|nurses?|pharmacists?)\b`,
        String.raw`\b(?:drivers?|riders?|couriers?|technicians?)\b`,
        String.raw`\b(?:branch(?:es)?|warehouses?)\b`,
        String.raw`\b(?:used|utili[sz]ed|accessed|operated)\s+by\b`,
        String.raw`\bfor\s+our\b`,
        String.raw`\bwho\s+will\s+use\b`,
    ].join('|'),
    'i',
);

/**
 * Whether a project description says who will use the system.
 *
 * This used to be `description.length >= 160` — a length check under a label
 * about users — so a short brief naming its cashiers stayed unlit and capped
 * the meter at 67%, while a long one naming nobody passed.
 */
export function describesSystemUsers(description: string): boolean {
    return SYSTEM_USER_PATTERN.test(description);
}
