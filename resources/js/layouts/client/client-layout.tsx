import { Link, router, usePage } from '@inertiajs/react';
import { useEcho, useEchoNotification } from '@laravel/echo-react';
import {
    BellIcon,
    ChatCircleIcon,
    GearSixIcon,
    UserCircleIcon,
} from '@phosphor-icons/react';
import type { CSSProperties, ReactNode } from 'react';
import { toast } from 'sonner';

import AccountStatusBanner from '@/components/account-status-banner';
import IncomingCallAlert from '@/components/messaging/incoming-call-alert';
import { OnboardingTour } from '@/components/onboarding-tour';
import AccountSessionGuard from '@/components/sdpc/account-session-guard';
import { Btn } from '@/components/sdpc/btn';
import {
    NAV_BADGE_DOT,
    NotificationMenu,
} from '@/components/sdpc/notification-menu';
import type { NotificationRow } from '@/components/sdpc/notification-menu';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { useMod } from '@/hooks/use-mod';
import { unreadBadgeLabel } from '@/lib/unread-badge';
import { dashboard, projectManagement } from '@/routes';
import { index as agreementsIndex } from '@/routes/agreements';
import { dashboard as clientDashboard } from '@/routes/client';
import { edit as clientProfileEdit } from '@/routes/client-profile';
import { index as messagesIndex } from '@/routes/messages';
import { edit as profileEdit } from '@/routes/profile';
import { index as recruitIndex } from '@/routes/recruit';
import { index as studentBoard } from '@/routes/student/board';
import { edit as studentProfileEdit } from '@/routes/student/profile';
import { index as teamsIndex } from '@/routes/teams';
import { index as transactionsIndex } from '@/routes/transactions';

type SharedProps = {
    auth?: {
        user?: {
            id: number;
            name: string;
            role: string;
            has_completed_onboarding?: boolean;
        } | null;
        role?: string | null;
        /** UserStatus value; "deactivated" confines the account to settings. */
        status?: string | null;
        /** A student without a Description and skills yet (spec 2026-12-03). */
        mustCompleteProfile?: boolean;
        /**
         * False for a Tier II student, who works alone and has no Team
         * section (spec 2026-12-06); true for clients and Tier I students.
         */
        canManageTeam?: boolean;
    };
    /** Unread MESSAGES (not threads), counted by Conversation::unreadMessageCountFor. */
    unreadMessages?: number;
    unreadNotifications?: number;
    /** The bell's menu, shared by HandleInertiaRequests on every screen. */
    recentNotifications?: NotificationRow[];
    /** False on a normal boot — the ledger is built but switched off. */
    billingEnabled?: boolean;
};

type NavItem = {
    label: string;
    href?: string;
    /** Set when the destination belongs to a module that is not built yet. */
    pending?: string;
    /**
     * Also lit on any page under href. Agreement needs it: with a standing
     * agreement its link redirects to /agreements/{id}, so an exact match
     * never lit it during an active collaboration (owner, 2026-10-20).
     */
    nested?: boolean;
};

/*
 * Header icon size, passed to each icon explicitly.
 *
 * It cannot be set by font-size on the row: Phosphor icons draw at 1em, and
 * .btn in nocturne.css sets font-size: 14px on the button wrapping each one, so
 * anything inherited from above is overridden and the icons stayed at 14px.
 * .btn-icon is a 36px box, which is what made them look mis-sized inside it.
 */
const NAV_ICON = 22;

/** The header icons sit in these so the first-login walkthrough can point at each. */
const TOUR_SLOT: CSSProperties = { display: 'inline-flex' };

const BRAND: CSSProperties = {
    fontFamily: 'var(--font-heading)',
    fontWeight: 600,
    fontSize: 20,
    letterSpacing: '-0.02em',
    color: 'var(--color-accent)',
    textDecoration: 'none',
};

/*
 * A small tag beside the wordmark rather than a second word as big as it: at
 * the wordmark's size the pair read as one shouting name (QA 2026-09-19), and
 * the admin portal already draws its label this way.
 */
const ROLE_LABEL: CSSProperties = {
    fontSize: 11,
    fontWeight: 500,
    letterSpacing: '.16em',
    textTransform: 'uppercase',
    color: 'color-mix(in srgb, var(--color-text) 50%, transparent)',
};

/*
 * The dash between the wordmark and the label. It carries no letter-spacing of
 * its own: .14em is trailing space after a character, which on a single dash
 * lands entirely on its right and reads as an off-centre separator.
 */
const ROLE_SEPARATOR: CSSProperties = {
    fontSize: ROLE_LABEL.fontSize,
    color: ROLE_LABEL.color,
};

/*
 * Colour is deliberately absent: it lives on a[data-nav] in nocturne.css,
 * with the hover and current-page states an inline value made unreachable.
 */
const NAV_LINK: CSSProperties = {
    background: 'none',
    border: 0,
    padding: '4px 0',
    font: 'inherit',
    fontSize: 14,
    cursor: 'pointer',
    textDecoration: 'none',
};

const MUTED = 'color-mix(in srgb, var(--color-text) 45%, transparent)';

/** Why every destination is greyed out for a deactivated account. */
const DEACTIVATED =
    'Unavailable while your account is deactivated. Settings is still open.';

/** Why a destination is greyed out for a student whose profile is unfinished. */
const INCOMPLETE_PROFILE =
    'Complete your profile first: add your Description and at least one skill to unlock this.';

/**
 * The signed-in shell for clients and students.
 *
 * Wears the design's `data-mod="user"` palette (#e3e3e3 ground, olive accent).
 * The design's role toggle in this header is a prototype control for previewing
 * both navs; a real user's role is fixed, so the nav is chosen from auth.role
 * instead of being switchable.
 */
export default function ClientLayout({ children }: { children: ReactNode }) {
    const page = usePage<SharedProps>();
    const team = useCurrentTeam();
    const user = page.props.auth?.user ?? null;
    const isStudent = (page.props.auth?.role ?? user?.role) === 'student';
    const billingEnabled = page.props.billingEnabled ?? false;

    /*
     * A deactivated account signs in only to reach Settings and its appeal
     * (ConfineDeactivatedAccounts on the server). Every destination here is
     * still drawn, greyed out with the reason, so the account can see what it
     * has lost rather than wonder where the navigation went.
     */
    const isDeactivated = page.props.auth?.status === 'deactivated';

    /*
     * A student who has not filled in their Description and skills yet
     * (spec 2026-12-03). Their profile and Settings stay open; everything
     * else is drawn greyed out with the reason, and the server
     * (RequireCompleteStudentProfile) holds the doors whatever is clicked.
     */
    const isProfileLocked =
        !isDeactivated &&
        isStudent &&
        page.props.auth?.mustCompleteProfile === true;

    /** Why the locked destinations are greyed out, if they are. */
    const lockedBecause = isDeactivated ? DEACTIVATED : INCOMPLETE_PROFILE;
    const isLocked = isDeactivated || isProfileLocked;

    /** Whether the open page is `path` or somewhere under it. */
    const currentPath = page.url.split('?')[0];
    const isAt = (path: string): boolean =>
        currentPath === path || currentPath.startsWith(`${path}/`);

    useMod('user');

    /** Each role's own front door — the client module 403s a student. */
    const home = isDeactivated
        ? profileEdit.url()
        : isProfileLocked
          ? studentProfileEdit.url(team.slug)
          : isStudent
            ? dashboard.url(team.slug)
            : clientDashboard.url(team.slug);

    /*
     * The student links point at routes/student.php, never at the client
     * module's — everything under routes/client.php sits behind
     * EnsureUserIsClient, so sending a student to Recruit or Projects would
     * abort with a 403.
     */
    /*
     * The ledger ships dormant, so while config('billing.enabled') is off its
     * nav item is absent rather than present-and-greyed. The routes and the
     * screen are still there and still 404 behind EnsureBillingIsEnabled —
     * switching the flag on is what puts the link back, and nothing here was
     * deleted to make that harder.
     */
    const billing: NavItem | null = billingEnabled
        ? { label: 'Transaction', href: transactionsIndex.url(team.slug) }
        : null;

    const navigation: NavItem[] = (
        isStudent
            ? [
                  { label: 'Dashboard', href: dashboard.url(team.slug) },
                  { label: 'Get Client', href: studentBoard.url(team.slug) },
                  /*
                   * Was "Workflow". Both sides now land on the same
                   * Project Management screen for a signed build; the
                   * applications list lives on as a section of it.
                   */
                  {
                      label: 'Project Management',
                      href: projectManagement.url(team.slug),
                  },
                  billing === null
                      ? null
                      : { ...billing, label: 'Performance' },
                  {
                      label: 'Agreement',
                      href: agreementsIndex.url(team.slug),
                      nested: true,
                  },
                  /*
                   * Teams is a destination of its own now rather than a row
                   * under Settings. Last on both navs, after Agreement, so the
                   * two sides read the same way round.
                   *
                   * teamsIndex takes no team argument: settings/teams is one of
                   * the few screens not mounted on the {current_team} prefix,
                   * because it is where you go to change which team that is.
                   *
                   * Absent for a Tier II student, who works as an independent
                   * developer with no team to manage (spec 2026-12-06).
                   */
                  page.props.auth?.canManageTeam === false
                      ? null
                      : { label: 'Team', href: teamsIndex.url() },
              ]
            : [
                  { label: 'Dashboard', href: clientDashboard.url(team.slug) },
                  { label: 'Recruit', href: recruitIndex.url(team.slug) },
                  billing,
                  /*
                   * Was "Project Process", the postings list. The postings
                   * are still one click away from the new screen's "Your
                   * postings" button and from the dashboard.
                   */
                  {
                      label: 'Project Management',
                      href: projectManagement.url(team.slug),
                  },
                  {
                      label: 'Agreement',
                      href: agreementsIndex.url(team.slug),
                      nested: true,
                  },
                  { label: 'Team', href: teamsIndex.url() },
              ]
    )
        .filter((item): item is NavItem => item !== null)
        .map((item) =>
            isLocked ? { label: item.label, pending: lockedBecause } : item,
        );

    return (
        <div
            data-mod="user"
            style={{
                minHeight: '100vh',
                background: 'var(--color-bg)',
                color: 'var(--color-text)',
                fontFamily: 'var(--font-body)',
            }}
        >
            <header
                style={{
                    position: 'sticky',
                    top: 0,
                    zIndex: 20,
                    background:
                        'color-mix(in srgb, var(--color-bg) 88%, transparent)',
                    backdropFilter: 'blur(10px)',
                }}
            >
                <div
                    className="page-shell app-bar"
                    style={{
                        maxWidth: 'clamp(1320px, 100vw - 320px, 1600px)',
                        paddingBlock: 14,
                    }}
                >
                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'baseline',
                            gap: 8,
                            flex: 'none',
                        }}
                    >
                        <Link href={home} style={BRAND}>
                            SDPC
                        </Link>

                        {/*
                         * Which side of the platform you are on. This layout
                         * serves students and clients both — the nav is picked
                         * from auth.role — so without a label the only clue is
                         * which links happen to be present, which is no clue at
                         * all to somebody seeing the screen for the first time.
                         * Same treatment as the wordmark on the admin portal.
                         */}
                        <span aria-hidden="true" style={ROLE_SEPARATOR}>
                            -
                        </span>

                        <span style={ROLE_LABEL}>
                            {isStudent ? 'Student' : 'Client'}
                        </span>
                    </div>

                    <nav className="app-bar-nav">
                        {navigation.map((item) => (
                            <NavLink
                                key={item.label}
                                item={item}
                                currentPath={page.url}
                            />
                        ))}
                    </nav>

                    <div className="app-bar-actions" style={{ fontSize: 18 }}>
                        <span data-tour="icon-messages" style={TOUR_SLOT}>
                            <IconAction
                                label="Messages"
                                href={
                                    isLocked
                                        ? undefined
                                        : messagesIndex.url(team.slug)
                                }
                                pending={lockedBecause}
                                badge={
                                    isLocked
                                        ? 0
                                        : (page.props.unreadMessages ?? 0)
                                }
                                showCount
                                active={isAt(messagesIndex.url(team.slug))}
                            >
                                <ChatCircleIcon size={NAV_ICON} />
                            </IconAction>
                        </span>
                        {/*
                         * The bell opens its own menu rather than navigating.
                         * Everything else on this row is still a plain link.
                         */}
                        <span data-tour="icon-notifications" style={TOUR_SLOT}>
                            {isLocked ? (
                                <IconAction
                                    label="Notifications"
                                    pending={lockedBecause}
                                >
                                    <BellIcon size={NAV_ICON} />
                                </IconAction>
                            ) : (
                                <NotificationMenu
                                    rows={page.props.recentNotifications ?? []}
                                    unread={page.props.unreadNotifications ?? 0}
                                    teamSlug={team.slug}
                                />
                            )}
                        </span>
                        <span data-tour="icon-profile" style={TOUR_SLOT}>
                            {isStudent ? (
                                <IconAction
                                    label="Your profile"
                                    href={
                                        isDeactivated
                                            ? undefined
                                            : studentProfileEdit.url(team.slug)
                                    }
                                    pending={DEACTIVATED}
                                    active={isAt(
                                        studentProfileEdit.url(team.slug),
                                    )}
                                >
                                    <UserCircleIcon size={NAV_ICON} />
                                </IconAction>
                            ) : (
                                <IconAction
                                    label="Business profile"
                                    href={
                                        isDeactivated
                                            ? undefined
                                            : clientProfileEdit.url(team.slug)
                                    }
                                    pending={DEACTIVATED}
                                    active={isAt(
                                        clientProfileEdit.url(team.slug),
                                    )}
                                >
                                    <UserCircleIcon size={NAV_ICON} />
                                </IconAction>
                            )}
                        </span>
                        <span data-tour="icon-settings" style={TOUR_SLOT}>
                            <IconAction
                                label="Settings"
                                href={profileEdit.url()}
                                /*
                                 * The Team page lives at /settings/teams, so a
                                 * bare "under /settings" check lit this up too.
                                 * Team has its own link in the nav.
                                 */
                                active={
                                    isAt('/settings') && !isAt(teamsIndex.url())
                                }
                            >
                                <GearSixIcon size={NAV_ICON} />
                            </IconAction>
                        </span>
                    </div>
                </div>

                <div
                    style={{
                        height: 1,
                        background:
                            'linear-gradient(to right,transparent,var(--color-divider) 48px,var(--color-divider) calc(100% - 48px),transparent)',
                    }}
                />
            </header>

            <AccountStatusBanner />
            <AccountSessionGuard />
            {/* Calls happen in messages, which a locked account cannot open. */}
            {!isLocked && <IncomingCallAlert />}
            {!isLocked && user !== null && (
                <UnreadMessagesListener userId={user.id} />
            )}
            {isStudent && user !== null && (
                <RemovedFromTeamListener userId={user.id} />
            )}
            {/* The first-login walkthrough, once per account (owner, 2026-10-18). */}
            {!isDeactivated &&
                user !== null &&
                user.has_completed_onboarding === false && (
                    <OnboardingTour role={isStudent ? 'student' : 'client'} />
                )}

            <main>{children}</main>
        </div>
    );
}

/** Where the first-login walkthrough points for a nav item: "nav-project-management". */
function tourAnchor(label: string): string {
    return `nav-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
}

function NavLink({
    item,
    currentPath,
}: {
    item: NavItem;
    currentPath: string;
}) {
    if (!item.href) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <span
                        data-tour={tourAnchor(item.label)}
                        style={{
                            ...NAV_LINK,
                            color: MUTED,
                            cursor: 'not-allowed',
                        }}
                    >
                        {item.label}
                    </span>
                </TooltipTrigger>
                <TooltipContent>{item.pending}</TooltipContent>
            </Tooltip>
        );
    }

    const path = currentPath.split('?')[0];
    const href = item.href.split('?')[0];
    const isCurrent =
        path === href || (item.nested === true && path.startsWith(`${href}/`));

    return (
        <Link
            href={item.href}
            data-nav=""
            data-tour={tourAnchor(item.label)}
            aria-current={isCurrent ? 'page' : undefined}
            style={NAV_LINK}
        >
            {item.label}
        </Link>
    );
}

function IconAction({
    label,
    href,
    pending,
    badge = 0,
    showCount = false,
    active = false,
    children,
}: {
    label: string;
    href?: string;
    pending?: string;
    /** Unread count; anything above zero paints a dot on the icon. */
    badge?: number;
    /**
     * Print the count in the badge instead of a dot — the chat icon, the
     * way a messenger shows how many are waiting; 99+ past ninety-nine.
     */
    showCount?: boolean;
    /**
     * This icon's own screen is open. It turns the accent, the way a nav link
     * keeps its bar on its own page, so the header says where you are.
     */
    active?: boolean;
    children: ReactNode;
}) {
    if (!href) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <span
                        aria-label={label}
                        className="btn btn-icon"
                        style={{ color: MUTED, cursor: 'not-allowed' }}
                    >
                        {children}
                    </span>
                </TooltipTrigger>
                <TooltipContent>{pending}</TooltipContent>
            </Tooltip>
        );
    }

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Btn
                    asChild
                    icon
                    variant="bare"
                    style={{
                        position: 'relative',
                        color: active
                            ? 'var(--color-accent)'
                            : 'var(--color-text)',
                        ...(active
                            ? {
                                  background:
                                      'color-mix(in srgb, var(--color-accent) 12%, transparent)',
                              }
                            : {}),
                    }}
                >
                    <Link
                        href={href}
                        aria-current={active ? 'page' : undefined}
                        aria-label={
                            badge > 0 ? `${label} (${badge} unread)` : label
                        }
                    >
                        {children}
                        {badge > 0 &&
                            (showCount ? (
                                <span
                                    aria-hidden="true"
                                    data-test="unread-messages-badge"
                                    style={NAV_BADGE_COUNT}
                                >
                                    {unreadBadgeLabel(badge)}
                                </span>
                            ) : (
                                <span
                                    aria-hidden="true"
                                    style={NAV_BADGE_DOT}
                                />
                            ))}
                    </Link>
                </Btn>
            </TooltipTrigger>
            <TooltipContent>
                {badge > 0 ? `${label} · ${badge} unread` : label}
            </TooltipContent>
        </Tooltip>
    );
}

/*
 * The chat icon's count. Same accent and corner as the dot it replaces,
 * grown into a pill so a number fits; min-width keeps one digit round.
 */
const NAV_BADGE_COUNT: CSSProperties = {
    position: 'absolute',
    top: 2,
    right: 0,
    minWidth: 16,
    height: 16,
    padding: '0 4px',
    borderRadius: 999,
    background: 'var(--color-accent)',
    /* The site's text-on-accent, as on today's calendar day and active tags. */
    color: 'var(--color-bg)',
    fontSize: 10,
    fontWeight: 600,
    lineHeight: '16px',
    textAlign: 'center',
    pointerEvents: 'none',
};

/**
 * Keeps the chat badge current on every screen.
 *
 * App\Events\UnreadMessagesChanged arrives on the account's own channel when a
 * message comes in or is taken back, and when a thread is read here or by a
 * teammate sharing the read marker. It carries no number, so the header asks
 * for its own (a partial reload of the shared `unreadMessages`).
 */
/**
 * The pop-up a student sees the moment their team votes them off.
 *
 * App\Notifications\Teams\RemovedFromTeam arrives on the account's own
 * channel. The page they have open belongs to the team they just left, so it
 * goes to the Team page, which shows the team they are on now — instead of
 * their next click landing on a 403. One toast id, shared with the flash the
 * server sends on that same redirect, so the message shows once.
 */
function RemovedFromTeamListener({ userId }: { userId: number }) {
    useEchoNotification<{ message?: string }>(
        `App.Models.User.${userId}`,
        (notification) => {
            toast.warning(
                notification.message ??
                    'You have been removed from your team. You are no longer a member of this team.',
                { id: 'team-removed' },
            );

            router.visit(teamsIndex.url());
        },
        'team.removed',
        [userId],
    );

    return null;
}

function UnreadMessagesListener({ userId }: { userId: number }) {
    useEcho(
        `App.Models.User.${userId}`,
        '.unread.changed',
        () => {
            router.reload({ only: ['unreadMessages'] });
        },
        [userId],
    );

    return null;
}
