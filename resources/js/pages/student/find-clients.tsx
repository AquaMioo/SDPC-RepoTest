import { Head, Link, router } from '@inertiajs/react';
import {
    CheckCircleIcon,
    MagnifyingGlassIcon,
    SparkleIcon,
} from '@phosphor-icons/react';
import { useLayoutEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import BriefDialog from '@/components/sdpc/brief-dialog';
import { Btn } from '@/components/sdpc/btn';
import { ListSkeleton } from '@/components/sdpc/list-skeleton';
import { Panel } from '@/components/sdpc/panel';
import { Tag } from '@/components/sdpc/tag';
import WarningNotice from '@/components/sdpc/warning-notice';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { index as boardIndex, show as boardShow } from '@/routes/student/board';
import type { StudentTierSummary } from '@/types';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

type ProjectCard = {
    id: number;
    slug: string;
    title: string;
    summary: string;
    category: string;
    client: string;
    city: string | null;
    isBusinessVerified: boolean;
    postedAt: string | null;
    applicants: number;
    isAcceptingApplications: boolean;
    hasApplied: boolean;
    compatibility: number | null;
    insight: string | null;
};

type Props = {
    /**
     * Deferred, with highlight and matchingEnabled: ranking waits on the
     * matching model, so the board paints first and this arrives after.
     * Undefined until it does.
     */
    projects?: {
        data: ProjectCard[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    filters: { search: string; sort: string };
    /** What the board is ranking against, when a capstone was described. */
    capstone: { title: string; description: string };
    sorts: { value: string; label: string }[];
    canApply: boolean;
    /** True while every project slot the student's tier allows is in use. */
    holdsProjectInHand: boolean;
    /** Tier I or II and the active-project slots in use. */
    tier: StudentTierSummary;
    matchingEnabled?: boolean;
    highlight?: {
        title: string;
        client: string;
        compatibility: number;
        factors: { label: string; value: number }[];
        recommendation: string | null;
    } | null;
};

/**
 * "Get Client" — the board a student browses for work.
 *
 * The match ring, the per-factor bars and the per-card insight all come from
 * the recommendations table. Nothing writes to it until the AI module lands,
 * so the analysis panel is absent rather than showing a zeroed-out score, and
 * the cards simply carry no match tag.
 */
export default function FindClients({
    projects,
    filters,
    capstone,
    sorts,
    canApply,
    holdsProjectInHand,
    tier,
    matchingEnabled,
    highlight,
}: Props) {
    const team = useCurrentTeam();
    const [search, setSearch] = useState(filters.search);
    const [capstoneOpen, setCapstoneOpen] = useState(false);

    /*
     * The capstone rides in the query string rather than in state, so a
     * ranked board can be shared, reloaded and navigated back to. Every
     * filter change carries it along or the ranking would silently reset to
     * the profile the moment somebody picked a skill.
     */
    const go = (
        next: Partial<Props['filters']> & {
            capstone_title?: string;
            capstone_description?: string;
        },
        options: { onFinish?: () => void; onSuccess?: () => void } = {},
    ) =>
        router.get(
            boardIndex.url(team.slug),
            {
                ...filters,
                search,
                capstone_title: capstone.title,
                capstone_description: capstone.description,
                ...next,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                ...options,
            },
        );

    const rankingByCapstone =
        capstone.title !== '' || capstone.description !== '';

    return (
        <>
            <Head title="Get Client" />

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
                        marginBottom: 18,
                    }}
                >
                    <div style={{ marginRight: 'auto' }}>
                        <h3 style={{ margin: 0 }}>Find a client</h3>
                        <div style={{ fontSize: 13, color: MUTED(68) }}>
                            Projects posted by businesses in San Jose Del Monte
                        </div>
                    </div>

                    {/* The student's tier and slots, always in view. */}
                    <Tag
                        variant={tier.atCapacity ? 'outline' : 'accent'}
                        data-test="student-tier"
                    >
                        {tier.label} · {tier.active}/{tier.max} active{' '}
                        {tier.max === 1 ? 'project' : 'projects'}
                    </Tag>
                </div>

                {!canApply && (
                    <Panel padding="md" gap="sm" style={{ marginBottom: 18 }}>
                        <span style={{ fontSize: 12.5, color: MUTED(70) }}>
                            You can look through every project. You can apply
                            once an admin verifies your student credential.
                        </span>
                    </Panel>
                )}

                {/* Browsing stays open at capacity — applying does not.
                    Shown only once every slot the tier allows is in use. */}
                {canApply && holdsProjectInHand && (
                    <WarningNotice style={{ marginBottom: 18 }}>
                        {tier.tier === 1
                            ? `${tier.label}: ${tier.active}/${tier.max} active project. Complete it to unlock Tier II and work on up to 3 projects at once. You can still look around.`
                            : `${tier.label}: ${tier.active}/${tier.max} active projects reached. You can apply again once one of them is completed. You can still look around.`}
                    </WarningNotice>
                )}

                <BriefDialog
                    open={capstoneOpen}
                    onOpenChange={setCapstoneOpen}
                    heading="Your capstone project"
                    description="Tell us what you're building this term, and we'll show the projects that fit it best."
                    titleLabel="Capstone title"
                    titlePlaceholder="Ex: Inventory System with Predictive Analytics"
                    bodyLabel="Short description"
                    bodyPlaceholder="What does it do, who uses it, and how far along is it?"
                    value={capstone}
                    onConfirm={(next) =>
                        go(
                            {
                                capstone_title: next.title,
                                capstone_description: next.description,
                            },
                            {
                                /* Say it worked: re-sorting a short or empty
                                   list changed nothing you could see (QA). */
                                onSuccess: () =>
                                    toast.success(
                                        next.title !== ''
                                            ? `Showing projects that fit “${next.title}”`
                                            : 'Showing projects that fit your capstone',
                                    ),
                            },
                        )
                    }
                />

                {rankingByCapstone && (
                    <Panel padding="md" gap="sm" style={{ marginBottom: 18 }}>
                        <span style={{ fontSize: 12.5, color: MUTED(70) }}>
                            Showing projects that fit your capstone
                            {capstone.title !== ''
                                ? `, “${capstone.title}”`
                                : ''}
                            .{' '}
                            <button
                                type="button"
                                className="link"
                                onClick={() =>
                                    go({
                                        capstone_title: '',
                                        capstone_description: '',
                                    })
                                }
                            >
                                Use my profile instead
                            </button>
                        </span>
                    </Panel>
                )}

                {matchingEnabled && highlight && (
                    <MatchPanel highlight={highlight} />
                )}

                <div
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 8,
                        marginBottom: 16,
                        flexWrap: 'wrap',
                    }}
                >
                    <SortSwitch
                        sorts={sorts}
                        current={filters.sort}
                        onChange={(value, done) =>
                            go({ sort: value }, { onFinish: done })
                        }
                    />

                    {/* Its own button. The search box used to open this form
                        when clicked, so typing a search and pressing Enter
                        re-ranked by a "capstone" instead — which on a short
                        list changed nothing anybody could see (QA). */}
                    <Btn
                        variant="secondary"
                        onClick={() => setCapstoneOpen(true)}
                        style={{ marginLeft: 'auto' }}
                    >
                        <SparkleIcon />
                        Match my capstone
                    </Btn>

                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            go({ search });
                        }}
                        style={{
                            position: 'relative',
                            width: 260,
                        }}
                    >
                        <MagnifyingGlassIcon
                            style={{
                                position: 'absolute',
                                left: 10,
                                top: 9,
                                fontSize: 15,
                                color: MUTED(68),
                            }}
                        />
                        <input
                            className="input"
                            style={{ paddingLeft: 31, width: '100%' }}
                            placeholder="Search projects"
                            aria-label="Search projects"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </form>
                </div>

                {projects === undefined ? (
                    <ListSkeleton
                        rows={5}
                        label={
                            rankingByCapstone
                                ? 'Matching projects to your capstone…'
                                : 'Finding the projects that fit you best…'
                        }
                    />
                ) : projects.data.length === 0 ? (
                    <Panel padding="lg" gap="sm">
                        {rankingByCapstone ? (
                            <>
                                <span style={{ fontSize: 13 }}>
                                    No projects to match yet.
                                </span>
                                <span
                                    style={{ fontSize: 12.5, color: MUTED(65) }}
                                >
                                    When businesses post projects, the ones that
                                    best fit
                                    {capstone.title !== ''
                                        ? ` “${capstone.title}”`
                                        : ' your capstone'}{' '}
                                    will show first.
                                </span>
                            </>
                        ) : (
                            <>
                                <span style={{ fontSize: 13 }}>
                                    No projects yet.
                                </span>
                                <span
                                    style={{ fontSize: 12.5, color: MUTED(65) }}
                                >
                                    Projects appear here once a business posts
                                    one.
                                    {filters.search !== ''
                                        ? ' Try a different search.'
                                        : ''}
                                </span>
                            </>
                        )}
                    </Panel>
                ) : (
                    /* Keyed by the order, so a new order redraws the list and
                       fades it in (data-fade-in) rather than swapping rows
                       under the reader's eye. */
                    <Panel
                        key={filters.sort}
                        data-fade-in=""
                        padding="lg"
                        gap="none"
                    >
                        {projects.data.map((project, index) => (
                            <BriefRow
                                key={project.slug}
                                project={project}
                                isFirst={index === 0}
                                canApply={canApply && !holdsProjectInHand}
                                href={boardShow.url({
                                    current_team: team.slug,
                                    project: project.slug,
                                })}
                            />
                        ))}
                    </Panel>
                )}

                {projects !== undefined && projects.links.length > 3 && (
                    <div style={{ display: 'flex', gap: 6, marginTop: 20 }}>
                        {projects.links.map((link, index) =>
                            link.url === null ? (
                                <span
                                    key={index}
                                    className="btn btn-ghost"
                                    style={{ opacity: 0.4 }}
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ) : (
                                <Link
                                    key={index}
                                    href={link.url}
                                    /*
                                     * Only the list changes when the page
                                     * does. Without `only` every prop on the
                                     * screen is rebuilt and sent back — which
                                     * on this page means re-scoring the whole
                                     * board through the model for a change
                                     * that is purely which twelve rows to
                                     * show.
                                     */
                                    only={['projects']}
                                    preserveScroll
                                    preserveState
                                    className={
                                        link.active
                                            ? 'btn btn-primary'
                                            : 'btn btn-ghost'
                                    }
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ),
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

/**
 * Recommended / Newest: one segmented control, with a highlight that slides
 * to the choice (data-segment-thumb in nocturne.css).
 *
 * The slide starts on the click rather than when the reload lands, so the
 * control answers at once. Until the visit finishes the pending choice is
 * what shows; after it, the page's own sort does — so a visit that fails
 * slides back instead of showing an order the list is not in.
 * preserveState keeps this mounted across the reload, which is what lets the
 * highlight glide instead of jumping.
 */
function SortSwitch({
    sorts,
    current,
    onChange,
}: {
    sorts: Props['sorts'];
    current: string;
    onChange: (value: string, done: () => void) => void;
}) {
    const [pending, setPending] = useState<string | null>(null);
    const shown = pending ?? current;

    const tabs = useRef<Record<string, HTMLButtonElement | null>>({});
    const [thumb, setThumb] = useState<{ left: number; width: number } | null>(
        null,
    );

    /* Measured before paint, so the highlight never shows in the wrong place. */
    useLayoutEffect(() => {
        const measure = (): void => {
            const tab = tabs.current[shown];

            if (tab) {
                setThumb({ left: tab.offsetLeft, width: tab.offsetWidth });
            }
        };

        measure();
        window.addEventListener('resize', measure);

        return () => window.removeEventListener('resize', measure);
    }, [shown]);

    return (
        <div
            role="tablist"
            aria-label="Order briefs"
            style={{
                position: 'relative',
                display: 'flex',
                gap: 2,
                padding: 3,
                borderRadius: 'var(--radius-md)',
                border: '1px solid var(--color-divider)',
            }}
        >
            {thumb && (
                <span
                    aria-hidden="true"
                    data-segment-thumb=""
                    style={{
                        position: 'absolute',
                        top: 3,
                        bottom: 3,
                        left: 0,
                        width: thumb.width,
                        transform: `translateX(${thumb.left}px)`,
                        borderRadius: 'var(--radius-sm)',
                        background:
                            'color-mix(in srgb, var(--color-accent) 14%, transparent)',
                    }}
                />
            )}

            {sorts.map((sort) => {
                const isCurrent = shown === sort.value;

                return (
                    <button
                        key={sort.value}
                        ref={(element) => {
                            tabs.current[sort.value] = element;
                        }}
                        type="button"
                        role="tab"
                        aria-selected={isCurrent}
                        onClick={() => {
                            if (isCurrent) {
                                return;
                            }

                            setPending(sort.value);
                            onChange(sort.value, () => setPending(null));
                        }}
                        style={{
                            position: 'relative',
                            background: 'none',
                            border: 0,
                            font: 'inherit',
                            fontSize: 12.5,
                            padding: '6px 14px',
                            borderRadius: 'var(--radius-sm)',
                            cursor: 'pointer',
                            color: isCurrent
                                ? 'var(--color-accent)'
                                : MUTED(70),
                            transition: 'color 200ms ease',
                        }}
                    >
                        {sort.label}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * The AI analysis strip: match ring, per-factor bars, and the written
 * recommendation. Only rendered when there is a real score behind it.
 */
function MatchPanel({
    highlight,
}: {
    highlight: NonNullable<Props['highlight']>;
}) {
    const circumference = 2 * Math.PI * 46;

    return (
        <Panel
            elevation="md"
            padding="lg"
            style={{
                flexDirection: 'row',
                alignItems: 'center',
                gap: 20,
                marginBottom: 20,
                background:
                    'linear-gradient(120deg, color-mix(in srgb, var(--color-accent) 10%, var(--color-surface)), var(--color-surface) 60%)',
            }}
        >
            <div
                style={{
                    position: 'relative',
                    width: 104,
                    height: 104,
                    flex: '0 0 auto',
                }}
            >
                <svg
                    width={104}
                    height={104}
                    style={{ transform: 'rotate(-90deg)' }}
                >
                    <circle
                        cx={52}
                        cy={52}
                        r={46}
                        fill="none"
                        stroke="var(--color-divider)"
                        strokeWidth={8}
                    />
                    <circle
                        cx={52}
                        cy={52}
                        r={46}
                        fill="none"
                        stroke="var(--color-accent)"
                        strokeWidth={8}
                        strokeLinecap="round"
                        strokeDasharray={circumference}
                        strokeDashoffset={
                            circumference * (1 - highlight.compatibility / 100)
                        }
                    />
                </svg>
                <div
                    style={{
                        position: 'absolute',
                        inset: 0,
                        display: 'grid',
                        placeItems: 'center',
                        fontFamily: 'var(--font-heading)',
                        fontSize: 22,
                    }}
                >
                    {highlight.compatibility}%
                </div>
            </div>

            <div style={{ flex: '1 1 0', minWidth: 0 }}>
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 8,
                        marginBottom: 8,
                    }}
                >
                    <SparkleIcon style={{ color: 'var(--color-accent)' }} />
                    <span className="card-kicker">AI analysis</span>
                    <span style={{ fontSize: 13 }}>
                        Strongest match: {highlight.title} · {highlight.client}
                    </span>
                </div>

                {highlight.factors.length > 0 && (
                    <div
                        style={{
                            display: 'grid',
                            gridTemplateColumns:
                                'repeat(auto-fit, minmax(200px, 1fr))',
                            gap: '10px 22px',
                        }}
                    >
                        {highlight.factors.map((factor) => (
                            <div key={factor.label}>
                                <div
                                    style={{
                                        display: 'flex',
                                        justifyContent: 'space-between',
                                        fontSize: 11.5,
                                        marginBottom: 4,
                                    }}
                                >
                                    <span>{factor.label}</span>
                                    <span style={{ color: MUTED(68) }}>
                                        {factor.value}%
                                    </span>
                                </div>
                                <div
                                    style={{
                                        height: 5,
                                        borderRadius: 3,
                                        background: 'var(--color-divider)',
                                    }}
                                >
                                    <div
                                        style={{
                                            height: '100%',
                                            width: `${factor.value}%`,
                                            borderRadius: 3,
                                            background: 'var(--color-accent)',
                                        }}
                                    />
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {highlight.recommendation && (
                <div
                    style={{
                        width: 230,
                        flex: '0 0 auto',
                        paddingLeft: 20,
                        borderLeft: '1px solid var(--color-divider)',
                    }}
                >
                    <div
                        style={{
                            fontSize: 11,
                            letterSpacing: '0.08em',
                            textTransform: 'uppercase',
                            color: MUTED(68),
                            marginBottom: 6,
                        }}
                    >
                        Our suggestion
                    </div>
                    <p
                        style={{
                            margin: 0,
                            fontSize: 12.5,
                            lineHeight: 1.55,
                            color: MUTED(70),
                        }}
                    >
                        {highlight.recommendation}
                    </p>
                </div>
            )}
        </Panel>
    );
}

/**
 * One brief, as a full-width row.
 *
 * Everything drawn here is a column that exists. The design also sketched a
 * difficulty level and a "8-10 weeks" duration; both were dropped from
 * projects by an earlier migration, so they are absent rather than invented —
 * and there is no bookmark table behind the design's save icon, so that is
 * absent too.
 */
function BriefRow({
    project,
    href,
    isFirst,
    canApply,
}: {
    project: ProjectCard;
    href: string;
    isFirst: boolean;
    /** False while the student is unverified or already building something. */
    canApply: boolean;
}) {
    return (
        <article
            data-test="brief-row"
            style={{
                display: 'flex',
                flexDirection: 'column',
                gap: 8,
                padding: isFirst ? '0 0 20px' : '20px 0',
                borderTop: isFirst
                    ? undefined
                    : '1px solid var(--color-divider)',
            }}
        >
            <div style={{ fontSize: 11.5, color: MUTED(60) }}>
                {project.postedAt
                    ? `Posted ${project.postedAt}`
                    : 'Not yet published'}
                {' · '}
                {project.client}
                {project.city ? ` · ${project.city}` : ''}
            </div>

            <Link
                href={href}
                data-quiet=""
                style={{
                    fontFamily: 'var(--font-heading)',
                    fontSize: 19,
                    lineHeight: 1.25,
                    textDecoration: 'none',
                }}
            >
                {project.title}
            </Link>

            <div style={{ fontSize: 11.5, color: MUTED(60) }}>
                {project.category}
                {' · '}
                {project.applicants} applicant
                {project.applicants === 1 ? '' : 's'}
            </div>

            <p
                style={{
                    margin: 0,
                    maxWidth: '78ch',
                    fontSize: 13,
                    lineHeight: 1.6,
                    color: MUTED(72),
                }}
            >
                {project.summary}
            </p>

            {project.insight && (
                <div
                    style={{
                        padding: '8px 11px',
                        borderRadius: 'var(--radius-sm)',
                        background:
                            'color-mix(in srgb, var(--color-accent) 12%, transparent)',
                        fontSize: 11.5,
                        lineHeight: 1.5,
                        maxWidth: '78ch',
                    }}
                >
                    <span style={{ color: 'var(--color-accent)' }}>
                        Why it fits
                    </span>{' '}
                    · {project.insight}
                </div>
            )}

            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 10,
                    flexWrap: 'wrap',
                    marginTop: 2,
                }}
            >
                {project.isBusinessVerified && (
                    <span
                        style={{
                            display: 'inline-flex',
                            alignItems: 'center',
                            gap: 5,
                            fontSize: 11.5,
                            color: MUTED(70),
                        }}
                    >
                        <CheckCircleIcon
                            weight="fill"
                            style={{ color: 'var(--color-accent)' }}
                        />
                        Business verified
                    </span>
                )}

                {project.compatibility !== null && (
                    <Tag variant="accent">{project.compatibility}% match</Tag>
                )}

                <span style={{ marginLeft: 'auto' }}>
                    {project.hasApplied ? (
                        <Tag variant="accent">Applied</Tag>
                    ) : (
                        /*
                         * A link, not a one-click apply: applying needs a
                         * cover letter, and that form lives on the brief.
                         */
                        <Btn
                            asChild={canApply}
                            variant="secondary"
                            disabled={!canApply}
                            title={
                                canApply
                                    ? undefined
                                    : "You can apply once your credential is verified and you're not already working on a project."
                            }
                        >
                            {canApply ? (
                                <Link href={href}>Apply</Link>
                            ) : (
                                'Apply'
                            )}
                        </Btn>
                    )}
                </span>
            </div>
        </article>
    );
}
