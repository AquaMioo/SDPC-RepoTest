import { Head, Link, usePage } from '@inertiajs/react';
import {
    CalendarBlankIcon,
    CaretLeftIcon,
    CaretRightIcon,
    CircleIcon,
    MegaphoneIcon,
    PlusIcon,
    UserIcon,
} from '@phosphor-icons/react';
import { useState } from 'react';

import { AnnouncementCarousel } from '@/components/announcement-carousel';
import type { AnnouncementImage } from '@/components/announcement-carousel';
import PendingInvitationsModal from '@/components/pending-invitations-modal';
import { Btn } from '@/components/sdpc/btn';
import { Select } from '@/components/sdpc/input';
import { Panel } from '@/components/sdpc/panel';
import { Tag } from '@/components/sdpc/tag';
import { UpcomingMeetingsPanel } from '@/components/sdpc/upcoming-meetings';
import type { UpcomingMeeting } from '@/components/sdpc/upcoming-meetings';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { usePendingInvitations } from '@/hooks/use-pending-invitations';
import { localDateKey, whenLabel } from '@/lib/meeting-time';
import { projectManagement } from '@/routes';
import { index as studentBoard } from '@/routes/student/board';
import type { DashboardInvitation, StudentTierSummary } from '@/types';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

const DAY_INITIALS = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];

/** The announcements box's fixed height; the client dashboard uses the same. */
const ANNOUNCEMENTS_HEIGHT = 280;

type CalendarDay = {
    day: number;
    /** YYYY-MM-DD on the viewer's own calendar. */
    date: string;
    isToday: boolean;
    isOutsideMonth: boolean;
};

/** A date as YYYY-MM-DD in the viewer's time zone, like localDateKey. */
function dayKey(date: Date): string {
    return [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0'),
    ].join('-');
}

/**
 * Six weeks from the Sunday on or before the first of the month, so the card
 * keeps its height as the months are paged.
 */
function monthGrid(first: Date, today: string): CalendarDay[] {
    return Array.from({ length: 42 }, (_, index) => {
        const date = new Date(
            first.getFullYear(),
            first.getMonth(),
            1 - first.getDay() + index,
        );
        const key = dayKey(date);

        return {
            day: date.getDate(),
            date: key,
            isToday: key === today,
            isOutsideMonth: date.getMonth() !== first.getMonth(),
        };
    });
}

type DashboardProject = {
    title: string;
    slug: string;
    client: string;
    dueDate: string | null;
    statusLabel: string;
    /** Tasks the client verified over every task; null before signing. */
    progress: number | null;
    verifiedCount: number | null;
    submittedCount: number | null;
    taskCount: number | null;
    currentPhase: string | null;
    nextMilestone: { title: string; dueOn: string | null } | null;
    phases: {
        id: number;
        title: string;
        /** Turnover: never counted in the percentage, so it gets no bar. */
        isTurnover: boolean;
        progress: number;
        isDone: boolean;
    }[];
    team: { name: string; role: string | null; isAvailable: boolean }[];
    agreementId: number | null;
};

type Props = {
    /**
     * Every project the student and their team are on, newest first. A Tier
     * II student can be on up to three; the panels switch between them.
     */
    projects: DashboardProject[];
    /** Tier I or II and the active-project slots in use. */
    tier: StudentTierSummary;
    /** The agreed milestone dates, every month's, as YYYY-MM-DD → label. */
    calendar: { marks: Record<string, string> };
    /** The pictures the administrator posted (owner, 2026-10-18). */
    announcement: {
        images: AnnouncementImage[];
        updatedAt: string | null;
    } | null;
    pendingInvitations?: DashboardInvitation[];
    /** Meetings booked in this student's threads, soonest first. */
    upcomingMeetings?: UpcomingMeeting[];
};

/**
 * The student's home screen.
 *
 * Mirrors the design's student dashboard: calendar, progress ring, project
 * team, then the announcements row. Every panel reads from the database and
 * falls back to an empty state — a student who has not been hired yet sees
 * what is missing rather than someone else's numbers.
 */
export default function StudentDashboard({
    projects,
    tier,
    calendar,
    announcement,
    pendingInvitations = [],
    upcomingMeetings = [],
}: Props) {
    const page = usePage<{ auth?: { user?: { name: string } | null } }>();
    const currentTeam = useCurrentTeam();
    const [showInvitations, setShowInvitations] =
        usePendingInvitations(pendingInvitations);
    const [selectedSlug, setSelectedSlug] = useState(projects[0]?.slug ?? '');
    const project =
        projects.find((each) => each.slug === selectedSlug) ??
        projects[0] ??
        null;

    return (
        <>
            <Head title="Dashboard" />

            <PendingInvitationsModal
                invitations={pendingInvitations}
                open={showInvitations}
                onOpenChange={setShowInvitations}
            />

            <div
                style={{
                    maxWidth: 'clamp(1320px, 100vw - 320px, 1600px)',
                    margin: '0 auto',
                    padding: '30px clamp(16px, 4vw, 32px) 72px',
                }}
            >
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'flex-end',
                        gap: 16,
                        marginBottom: 20,
                    }}
                >
                    <div style={{ marginRight: 'auto' }}>
                        <h3 style={{ margin: 0 }}>Welcome,</h3>
                        <div style={{ fontSize: 15, color: MUTED(60) }}>
                            {page.props.auth?.user?.name}
                        </div>
                    </div>

                    {/* Tier and slots, beside the way to more work. */}
                    <Tag
                        variant={tier.atCapacity ? 'outline' : 'accent'}
                        data-test="student-tier"
                    >
                        {tier.label} · {tier.active}/{tier.max} active{' '}
                        {tier.max === 1 ? 'project' : 'projects'}
                    </Tag>

                    {/* The student module this was waiting for shipped; the
                        board is the screen it always meant to open. */}
                    <Btn asChild variant="primary">
                        <Link href={studentBoard.url(currentTeam.slug)}>
                            <PlusIcon />
                            Find Client
                        </Link>
                    </Btn>
                </div>

                {/*
                 * One card per row on a phone, two once there is room, and the
                 * design's calendar-plus-two only on a desktop. Three fixed
                 * columns at 375px put the whole row past the viewport edge.
                 */}
                {/* Several projects at once (Tier II): pick which one the
                    progress and team panels show. The calendar and meetings
                    already cover all of them. */}
                {projects.length > 1 && (
                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 10,
                            marginBottom: 14,
                            flexWrap: 'wrap',
                        }}
                    >
                        <span style={{ fontSize: 12.5, color: MUTED(65) }}>
                            Showing
                        </span>
                        <Select
                            aria-label="Choose a project"
                            value={project?.slug ?? ''}
                            onChange={(event) =>
                                setSelectedSlug(event.target.value)
                            }
                            style={{ width: 'auto', maxWidth: '100%' }}
                            data-test="dashboard-project-switcher"
                        >
                            {projects.map((each) => (
                                <option key={each.slug} value={each.slug}>
                                    {each.title} · {each.client}
                                </option>
                            ))}
                        </Select>
                    </div>
                )}

                <div className="grid gap-[18px] sm:grid-cols-2 lg:grid-cols-[320px_1fr_1fr]">
                    <CalendarCard
                        calendar={calendar}
                        meetings={upcomingMeetings}
                    />
                    <ProgressCard project={project} />
                    <TeamCard project={project} />
                </div>

                <div style={{ marginTop: 18 }}>
                    <UpcomingMeetingsPanel meetings={upcomingMeetings} />
                </div>

                <AnnouncementsCard announcement={announcement} />
            </div>
        </>
    );
}

/**
 * The month, and what the agreement has scheduled in it.
 *
 * A day is a button rather than a span: the milestone used to be reachable
 * only through the `title` tooltip, which a touch screen never shows and a
 * keyboard never reaches. Selecting a day writes it into the line under the
 * grid, so every day says what it holds without a pointer hovering over it.
 *
 * The grid is built here rather than sent by the server, so the arrows can
 * page to any month and "today" is the viewer's own date — the server runs in
 * UTC and marked yesterday as today until 8 AM in the Philippines.
 */
function CalendarCard({
    calendar,
    meetings,
}: {
    calendar: Props['calendar'];
    meetings: UpcomingMeeting[];
}) {
    const now = new Date();
    const today = dayKey(now);
    const [offset, setOffset] = useState(0);
    const [selected, setSelected] = useState<string | null>(null);

    const first = new Date(now.getFullYear(), now.getMonth() + offset, 1);
    const days = monthGrid(first, today);
    const label = first.toLocaleString(undefined, {
        month: 'short',
        year: 'numeric',
    });

    /* A selection belongs to the month it was made in. */
    const page = (step: number): void => {
        setOffset((value) => value + step);
        setSelected(null);
    };

    /*
     * Meetings keyed on the viewer's own calendar day — a meeting's day has to
     * be read in the browser's time zone, see localDateKey.
     */
    const meetingsOn = new Map<string, string[]>();

    for (const meeting of meetings) {
        const key = localDateKey(meeting.scheduledAt);
        const line = `${whenLabel(meeting.scheduledAt)} with ${meeting.with}`;

        meetingsOn.set(key, [...(meetingsOn.get(key) ?? []), line]);
    }

    /** Everything on a day: its milestone, then any meetings. */
    const describe = (date: string): string | null => {
        const milestone = calendar.marks[date];
        const parts = [
            ...(milestone === undefined ? [] : [milestone]),
            ...(meetingsOn.get(date) ?? []),
        ];

        return parts.length === 0 ? null : parts.join(' · ');
    };

    const nothingScheduled = days.every((day) => describe(day.date) === null);

    /* "Sat, 19 Sep" for the line under the grid. */
    const dateLabel = (date: string): string =>
        new Date(`${date}T00:00:00`).toLocaleDateString(undefined, {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
        });

    /* Colours and hover live on button[data-calendar-arrow] in nocturne.css. */
    const arrow: React.CSSProperties = {
        display: 'grid',
        placeItems: 'center',
        width: 22,
        height: 22,
        border: 0,
        borderRadius: 6,
        cursor: 'pointer',
    };

    return (
        <Panel padding="md" gap="md">
            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                <CalendarBlankIcon style={{ color: 'var(--color-accent)' }} />
                <span style={{ fontSize: 13, marginRight: 'auto' }}>
                    Calendar
                </span>
                <span style={{ fontSize: 12, color: MUTED(68) }}>{label}</span>
                <button
                    type="button"
                    aria-label="Previous month"
                    data-calendar-arrow=""
                    onClick={() => page(-1)}
                    style={arrow}
                >
                    <CaretLeftIcon />
                </button>
                <button
                    type="button"
                    aria-label="Next month"
                    data-calendar-arrow=""
                    onClick={() => page(1)}
                    style={arrow}
                >
                    <CaretRightIcon />
                </button>
            </div>

            <div
                style={{
                    display: 'grid',
                    gridTemplateColumns: 'repeat(7, minmax(0, 1fr))',
                    gap: 3,
                    fontSize: 10,
                    letterSpacing: '0.06em',
                    color: MUTED(60),
                    textAlign: 'center',
                }}
            >
                {DAY_INITIALS.map((initial, index) => (
                    <span key={index}>{initial}</span>
                ))}
            </div>

            <div
                style={{
                    display: 'grid',
                    gridTemplateColumns: 'repeat(7, minmax(0, 1fr))',
                    gap: 3,
                }}
            >
                {days.map((day) => {
                    const isSelected = day.date === selected;
                    const scheduled = describe(day.date);

                    return (
                        <button
                            key={day.date}
                            type="button"
                            data-day=""
                            data-today={day.isToday ? 'true' : undefined}
                            data-muted={day.isOutsideMonth ? 'true' : undefined}
                            aria-pressed={isSelected}
                            aria-label={
                                scheduled === null
                                    ? day.date
                                    : `${day.date} — ${scheduled}`
                            }
                            onClick={() =>
                                setSelected(isSelected ? null : day.date)
                            }
                            /* The button reset, the hover tint and the
                               selection ring live in nocturne.css: an inline
                               background here would outrank the today pill. */
                            style={{
                                aspectRatio: '1 / 1',
                                display: 'grid',
                                placeItems: 'center',
                                fontSize: 11.5,
                                borderRadius: '50%',
                                position: 'relative',
                            }}
                        >
                            {day.day}
                            {scheduled !== null && (
                                <span
                                    aria-hidden="true"
                                    style={{
                                        position: 'absolute',
                                        bottom: 2,
                                        width: 4,
                                        height: 4,
                                        borderRadius: 2,
                                        background: 'var(--color-accent)',
                                    }}
                                />
                            )}
                        </button>
                    );
                })}
            </div>

            {selected !== null ? (
                <span style={{ fontSize: 11, color: MUTED(70) }}>
                    <strong style={{ fontWeight: 500 }}>
                        {dateLabel(selected)}
                    </strong>
                    {': '}
                    {describe(selected) ?? 'nothing scheduled.'}
                </span>
            ) : (
                nothingScheduled && (
                    <span style={{ fontSize: 11, color: MUTED(55) }}>
                        Milestones and booked meetings appear here.
                    </span>
                )
            )}
        </Panel>
    );
}

function ProgressCard({ project }: { project: DashboardProject | null }) {
    const progress = project?.progress ?? null;
    const circumference = 2 * Math.PI * 58;

    return (
        <Panel
            padding="md"
            gap="sm"
            style={{ alignItems: 'center', justifyContent: 'center' }}
        >
            <div style={{ position: 'relative', width: 132, height: 132 }}>
                <svg
                    width={132}
                    height={132}
                    style={{ transform: 'rotate(-90deg)' }}
                >
                    <circle
                        cx={66}
                        cy={66}
                        r={58}
                        fill="none"
                        stroke="var(--color-divider)"
                        strokeWidth={9}
                    />
                    {progress !== null && (
                        <circle
                            cx={66}
                            cy={66}
                            r={58}
                            fill="none"
                            stroke="var(--color-accent)"
                            strokeWidth={9}
                            strokeLinecap="round"
                            strokeDasharray={circumference}
                            strokeDashoffset={
                                circumference * (1 - progress / 100)
                            }
                            className="progress-ring-offset"
                            style={
                                {
                                    '--ring-circumference': circumference,
                                } as React.CSSProperties
                            }
                        />
                    )}
                </svg>
                <div
                    style={{
                        position: 'absolute',
                        inset: 0,
                        display: 'grid',
                        placeItems: 'center',
                        fontFamily: 'var(--font-heading)',
                        fontSize: 26,
                        opacity: progress === null ? 0.45 : 1,
                    }}
                >
                    {progress === null ? '—' : `${progress}%`}
                </div>
            </div>

            {/*
             * Named for what it counts: tasks the client verified. Checking a
             * task off does not move this — only the client's verification
             * does — so it is never the student's own estimate.
             */}
            <div style={{ fontSize: 13.5 }}>
                {project?.taskCount
                    ? `${project.verifiedCount} of ${project.taskCount} tasks verified`
                    : 'Tasks verified'}
            </div>
            <div
                style={{
                    fontSize: 11,
                    color: MUTED(68),
                    textAlign: 'center',
                }}
            >
                {project === null
                    ? 'No active project yet'
                    : project.progress === null
                      ? `${project.title} · ${project.statusLabel} · awaiting a signed agreement`
                      : `${project.title}${project.dueDate ? ` · due ${project.dueDate}` : ''}`}
            </div>

            {project !== null && project.progress !== null && (
                <div
                    style={{
                        width: '100%',
                        display: 'grid',
                        gap: 10,
                        marginTop: 6,
                    }}
                >
                    {(project.currentPhase || project.nextMilestone) && (
                        <div
                            style={{
                                display: 'grid',
                                gridTemplateColumns:
                                    'repeat(auto-fit, minmax(110px, 1fr))',
                                gap: 8,
                                padding: '8px 10px',
                                borderRadius: 'var(--radius-md)',
                                background: MUTED(5),
                                fontSize: 11,
                            }}
                        >
                            {project.currentPhase && (
                                <div>
                                    <div style={{ color: MUTED(55) }}>
                                        Current phase
                                    </div>
                                    <div style={{ fontSize: 12.5 }}>
                                        {project.currentPhase}
                                    </div>
                                </div>
                            )}
                            {project.nextMilestone && (
                                <div>
                                    <div style={{ color: MUTED(55) }}>
                                        Next milestone
                                    </div>
                                    <div style={{ fontSize: 12.5 }}>
                                        {project.nextMilestone.title}
                                    </div>
                                    {project.nextMilestone.dueOn && (
                                        <div style={{ color: MUTED(55) }}>
                                            Due {project.nextMilestone.dueOn}
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    )}

                    {project.phases
                        .filter((phase) => !phase.isTurnover)
                        .map((phase) => (
                            <div
                                key={phase.id}
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: 8,
                                    fontSize: 11.5,
                                }}
                            >
                                <span style={{ width: 64, flex: 'none' }}>
                                    {phase.title}
                                </span>
                                <span
                                    role="progressbar"
                                    aria-valuenow={phase.progress}
                                    aria-valuemin={0}
                                    aria-valuemax={100}
                                    aria-label={`${phase.title} verified`}
                                    style={{
                                        flex: 1,
                                        height: 5,
                                        borderRadius: 3,
                                        background: 'var(--color-divider)',
                                        overflow: 'hidden',
                                    }}
                                >
                                    <span
                                        style={{
                                            display: 'block',
                                            width: `${phase.progress}%`,
                                            height: '100%',
                                            background: 'var(--color-accent)',
                                        }}
                                    />
                                </span>
                                <span
                                    style={{
                                        width: 32,
                                        textAlign: 'right',
                                        color: MUTED(65),
                                    }}
                                >
                                    {phase.progress}%
                                </span>
                            </div>
                        ))}
                </div>
            )}
        </Panel>
    );
}

function TeamCard({ project }: { project: DashboardProject | null }) {
    const currentTeam = useCurrentTeam();
    /* A Tier II student works alone (spec 2026-12-06): no teammates to wait for. */
    const worksAlone =
        usePage<{ auth?: { canManageTeam?: boolean } }>().props.auth
            ?.canManageTeam === false;

    const team = project?.team ?? [];

    return (
        <Panel padding="md" gap="md">
            <div style={{ display: 'flex', alignItems: 'center' }}>
                <span style={{ fontSize: 13, marginRight: 'auto' }}>
                    Project team
                </span>
                {team.length > 0 && (
                    <Tag variant="accent">{team.length} active</Tag>
                )}
            </div>

            {team.length === 0 ? (
                <div style={{ fontSize: 11.5, color: MUTED(55) }}>
                    {worksAlone
                        ? 'You are not on a project yet. Once a client accepts you, your project shows up here.'
                        : 'You are not on a project yet. Once a client accepts you, your teammates show up here.'}
                </div>
            ) : (
                team.map((member) => (
                    <div
                        key={member.name}
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 10,
                        }}
                    >
                        <span
                            style={{
                                width: 34,
                                height: 34,
                                borderRadius: '50%',
                                background: 'var(--color-accent-800)',
                                display: 'grid',
                                placeItems: 'center',
                                color: 'var(--color-accent-200)',
                                flex: 'none',
                            }}
                        >
                            <UserIcon />
                        </span>
                        <div style={{ marginRight: 'auto', minWidth: 0 }}>
                            <div style={{ fontSize: 13 }}>{member.name}</div>
                            <div style={{ fontSize: 11, color: MUTED(68) }}>
                                {member.role ?? 'Student developer'}
                            </div>
                        </div>
                        <CircleIcon
                            weight="fill"
                            style={{
                                fontSize: 8,
                                color: member.isAvailable
                                    ? 'var(--color-accent)'
                                    : 'var(--color-neutral-700)',
                            }}
                        />
                    </div>
                ))
            )}

            {/*
             * The workspace is Project Management — the checklist and timeline
             * for the build in hand. Without a project there is nothing to
             * open.
             */}
            <Btn
                asChild={project !== null}
                variant="secondary"
                block
                disabled={project === null}
                style={{ marginTop: 'auto' }}
                title={
                    project === null
                        ? 'Opens once you have been accepted onto a project.'
                        : undefined
                }
            >
                {project !== null ? (
                    /* The selected project's own workspace, when it has a signed agreement. */
                    <Link
                        href={projectManagement.url(currentTeam.slug, {
                            query:
                                project.agreementId !== null
                                    ? { agreement: project.agreementId }
                                    : {},
                        })}
                    >
                        Open workspace
                    </Link>
                ) : (
                    'Open workspace'
                )}
            </Btn>
        </Panel>
    );
}

function AnnouncementsCard({
    announcement,
}: {
    announcement: Props['announcement'];
}) {
    /*
     * A fixed height rather than one that follows the text: a one-line post
     * left a thin strip over a screenful of nothing, and a long one pushed the
     * page down. It fills the space under the cards, and a long post scrolls
     * inside it. Kept equal to the client dashboard's AnnouncementsPanel.
     */
    return (
        <Panel
            padding="lg"
            gap="md"
            style={{ marginTop: 18, height: ANNOUNCEMENTS_HEIGHT }}
        >
            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                <MegaphoneIcon style={{ color: 'var(--color-accent)' }} />
                <span style={{ fontSize: 13, marginRight: 'auto' }}>
                    Announcement
                </span>
                {announcement?.updatedAt && (
                    <span style={{ fontSize: 11, color: MUTED(68) }}>
                        Updated {announcement.updatedAt}
                    </span>
                )}
            </div>

            <div style={{ flex: 1, minHeight: 0 }}>
                {announcement === null ? (
                    <div style={{ fontSize: 12.5, color: MUTED(55) }}>
                        No announcements yet. Anything the administrators post
                        appears here.
                    </div>
                ) : (
                    /* One picture still, more than one sliding. */
                    <AnnouncementCarousel images={announcement.images} />
                )}
            </div>
        </Panel>
    );
}
