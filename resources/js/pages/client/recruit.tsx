import { Head, Link, router } from '@inertiajs/react';
import {
    CheckCircleIcon,
    MagnifyingGlassIcon,
    SealCheckIcon,
    SparkleIcon,
    StarIcon,
} from '@phosphor-icons/react';
import { useState } from 'react';
import BriefDialog from '@/components/sdpc/brief-dialog';
import type { MatchableProject } from '@/components/sdpc/brief-dialog';
import { Btn } from '@/components/sdpc/btn';
import { ListSkeleton } from '@/components/sdpc/list-skeleton';
import { Panel, PanelAccent, PanelKicker } from '@/components/sdpc/panel';
import { DeactivatedTag, RatingLine } from '@/components/sdpc/ratings';
import { Tag } from '@/components/sdpc/tag';
import UserAvatar from '@/components/sdpc/user-avatar';
import { Input } from '@/components/ui/input';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { store as messagesStore } from '@/routes/messages';
import { destroy as invitationsDestroy } from '@/routes/projects/invitations';
import { index as recruitIndex } from '@/routes/recruit';
import { show as studentsShow } from '@/routes/students';
import type { Paginated, StudentCard } from '@/types/client';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

type Props = {
    /**
     * Deferred, with highlight and matchingEnabled: ranking waits on the
     * matching model, so the screen paints first and the list arrives after.
     * Undefined until it does.
     */
    students?: Paginated<StudentCard>;
    filters: {
        search: string | null;
        skills: string[];
        school: string | null;
        course: string | null;
        availableOnly: boolean;
        sort: string;
    };
    /** What the screen is ranking against, when a brief was described. */
    idea: { title: string; description: string };
    context: { slug: string; title: string } | null;
    /** The business's own Open/Active projects, for Match my project's dropdown. */
    matchableProjects: MatchableProject[];
    matchingEnabled?: boolean;
    /** What building the searched-for system actually takes. */
    scopeSkills: { slug: string; name: string; isRequired: boolean }[];
    /** The strongest match on this page, or null when nothing was scored. */
    highlight?: {
        name: string;
        compatibility: number;
        factors: { label: string; value: number }[];
        recommendation: string | null;
        matchedSkills: string[];
    } | null;
};

export default function Recruit({
    students,
    filters,
    idea,
    context,
    matchableProjects,
    matchingEnabled,
    scopeSkills,
    highlight,
}: Props) {
    const team = useCurrentTeam();
    const [search, setSearch] = useState(filters.search ?? '');
    const [ideaOpen, setIdeaOpen] = useState(false);

    const rankingByIdea = idea.title !== '' || idea.description !== '';

    const apply = (patch: Record<string, unknown>) => {
        router.get(
            recruitIndex.url(team.slug),
            {
                search: search || undefined,
                skills: filters.skills,
                school: filters.school ?? undefined,
                course: filters.course ?? undefined,
                available_only: filters.availableOnly || undefined,
                sort: filters.sort,
                project: context?.slug,
                /* Carried on every visit, or picking a sort would silently
                   drop the brief the page is ranked against. */
                idea_title: idea.title || undefined,
                idea_description: idea.description || undefined,
                ...patch,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    /*
     * A thread needs an application row behind it, so Message only opens one
     * for students already invited or hired. Everyone else goes to the
     * profile, which is where the invitation that unlocks messaging lives —
     * the button stays useful either way instead of 403ing.
     */
    const message = (student: StudentCard) => {
        const profile = studentsShow.url({
            current_team: team.slug,
            user: student.id,
        });

        if (student.messageableProjectId === null) {
            router.get(profile);

            return;
        }

        router.post(messagesStore.url(team.slug), {
            project_id: student.messageableProjectId,
            user_id: student.id,
        });
    };

    return (
        <>
            <Head title="Recruit" />

            <div className="mx-auto grid max-w-[clamp(1320px,100vw_-_320px,1600px)] items-start gap-6 px-4 pt-[30px] pb-[72px] sm:px-6 lg:grid-cols-[minmax(0,1fr)_320px] lg:px-8">
                <div className="min-w-0">
                    <div className="mb-5 flex flex-wrap items-end gap-3">
                        <div className="mr-auto">
                            <h3 className="m-0">
                                {context
                                    ? 'Recommended students'
                                    : 'Student developers'}
                            </h3>
                            <div className="text-[13px] text-muted-foreground">
                                {context
                                    ? `Ranked for "${context.title}"`
                                    : rankingByIdea && idea.title !== ''
                                      ? `Ranked for "${idea.title}"`
                                      : students === undefined
                                        ? 'Loading students…'
                                        : `${students.total} student${students.total === 1 ? '' : 's'} on the platform`}
                            </div>
                        </div>

                        {/* Its own button, the counterpart of the student's
                            "Match my capstone". The search box used to open
                            this form when clicked, so typing a name and
                            pressing Enter never searched — the student side
                            dropped that for the same reason (QA). */}
                        <Btn
                            variant="secondary"
                            onClick={() => setIdeaOpen(true)}
                        >
                            <SparkleIcon />
                            Match my project
                        </Btn>

                        <form
                            className="relative w-[260px]"
                            onSubmit={(event) => {
                                event.preventDefault();
                                apply({});
                            }}
                        >
                            <MagnifyingGlassIcon className="absolute top-2.5 left-2.5 text-muted-foreground" />
                            <Input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Search Students"
                                aria-label="Search students"
                                className="pl-8"
                            />
                        </form>
                    </div>

                    {(rankingByIdea || context) && (
                        <Panel
                            padding="md"
                            gap="sm"
                            className="mb-4 flex-row flex-wrap items-center"
                        >
                            <SparkleIcon className="text-[15px]" />
                            <span className="mr-auto text-[13px]">
                                Ranked by who can build
                                {context
                                    ? ` “${context.title}”`
                                    : idea.title !== ''
                                      ? ` “${idea.title}”`
                                      : ' your project'}
                            </span>
                            <button
                                type="button"
                                data-inline-link=""
                                className="text-[12.5px]"
                                onClick={() =>
                                    apply({
                                        project: undefined,
                                        idea_title: undefined,
                                        idea_description: undefined,
                                    })
                                }
                            >
                                Clear
                            </button>
                        </Panel>
                    )}

                    {students === undefined ? (
                        <ListSkeleton
                            rows={5}
                            label={
                                rankingByIdea || context
                                    ? 'Ranking students by who can build it…'
                                    : 'Loading students…'
                            }
                        />
                    ) : students.data.length === 0 ? (
                        <Panel padding="lg" gap="lg" className="items-start">
                            <h6 className="m-0">No students to show</h6>
                            <p className="m-0 max-w-[52ch] text-[13px] leading-relaxed text-muted-foreground">
                                Try describing the system you want built, or
                                search by a name or school.
                            </p>
                        </Panel>
                    ) : (
                        <Panel padding="lg" gap="none">
                            {students.data.map((student, index) => (
                                <StudentRow
                                    key={student.id}
                                    student={student}
                                    isFirst={index === 0}
                                    profileHref={studentsShow.url({
                                        current_team: team.slug,
                                        user: student.id,
                                    })}
                                    onMessage={() => message(student)}
                                    onCancelInvitation={(invitation) =>
                                        router.delete(
                                            invitationsDestroy.url({
                                                current_team: team.slug,
                                                project: invitation.projectSlug,
                                                application: invitation.id,
                                            }),
                                            { preserveScroll: true },
                                        )
                                    }
                                />
                            ))}
                        </Panel>
                    )}

                    {/*
                     * Page numbers, not a reload. `only` keeps the visit to
                     * the list — without it every prop is rebuilt and the
                     * whole set is re-scored through the model just to show
                     * five different people.
                     */}
                    {students !== undefined && students.links.length > 3 && (
                        <div className="mt-5 flex flex-wrap gap-1.5">
                            {students.links.map((link, index) =>
                                link.url === null ? (
                                    <span
                                        key={index}
                                        className="btn btn-ghost opacity-40"
                                        dangerouslySetInnerHTML={{
                                            __html: link.label,
                                        }}
                                    />
                                ) : (
                                    <Link
                                        key={index}
                                        href={link.url}
                                        only={['students']}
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

                    <BriefDialog
                        open={ideaOpen}
                        onOpenChange={setIdeaOpen}
                        heading="Your business idea"
                        description="Tell us about your business idea."
                        titleLabel="Project title"
                        titlePlaceholder="Ex: Inventory System with Predictive Analytics"
                        bodyLabel="Project description"
                        bodyPlaceholder="What should the system do, who will use it, and what stage are you at?"
                        value={{ ...idea, project: context?.slug ?? null }}
                        projects={matchableProjects}
                        onConfirm={(next) =>
                            apply({
                                /* A picked project replaces a written brief, and the other way round. */
                                project: next.project || undefined,
                                idea_title: next.title || undefined,
                                idea_description: next.description || undefined,
                            })
                        }
                    />
                </div>

                <aside className="sticky top-[88px] flex max-h-[calc(100vh-108px)] flex-col gap-4 overflow-y-auto">
                    {matchingEnabled && highlight ? (
                        <MatchingPanel
                            highlight={highlight}
                            context={context}
                            scopeSkills={scopeSkills}
                        />
                    ) : (
                        <Panel padding="lg" gap="lg">
                            <PanelKicker>Matching</PanelKicker>
                            <p className="m-0 text-[12.5px] leading-relaxed text-muted-foreground">
                                Describe the system you want built, in your own
                                words, and students are ranked by who can
                                actually build it. Filtering against one of your
                                postings does the same.
                            </p>
                        </Panel>
                    )}
                </aside>
            </div>
        </>
    );
}

/**
 * One student, as a full-width row.
 *
 * The rating clients gave on completed builds sits under the name (owner,
 * 2026-10-09); the quoted feedback is on the profile. A student nobody has
 * finished a project with says so instead of showing a 0.0.
 */
function StudentRow({
    student,
    profileHref,
    isFirst,
    onMessage,
    onCancelInvitation,
}: {
    student: StudentCard;
    profileHref: string;
    isFirst: boolean;
    onMessage: () => void;
    onCancelInvitation: (
        invitation: StudentCard['pendingInvitations'][number],
    ) => void;
}) {
    /*
     * "4th yr BSIT" is one fact, not two, so the year and the course are
     * joined by a space and only then separated from the headline.
     */
    const standing = [
        student.yearLevel === null ? null : `${ordinal(student.yearLevel)} yr`,
        student.course,
    ]
        .filter(Boolean)
        .join(' ');

    const credentials = [standing, student.headline]
        .filter(Boolean)
        .join(' · ');

    return (
        <article
            data-test="student-row"
            className={
                isFirst
                    ? 'flex flex-col gap-2.5 pb-5'
                    : 'flex flex-col gap-2.5 border-t border-[var(--color-divider)] py-5'
            }
        >
            <div className="flex flex-wrap items-start gap-3">
                <UserAvatar
                    name={student.name}
                    avatarUrl={student.avatarUrl}
                    size={44}
                />

                <div className="mr-auto min-w-0">
                    <div className="flex items-center gap-1.5">
                        <Link
                            href={profileHref}
                            className="text-[15px] font-semibold text-[var(--color-text)] no-underline"
                        >
                            {student.name}
                        </Link>
                        {student.isVerified && (
                            <SealCheckIcon
                                weight="fill"
                                className="text-primary"
                                aria-label="Verified student"
                            />
                        )}
                        {student.isTeam && (
                            <Tag variant="accent" data-test="team-badge">
                                Team · {student.memberCount}{' '}
                                {student.memberCount === 1
                                    ? 'member'
                                    : 'members'}
                            </Tag>
                        )}
                    </div>

                    {student.representative !== null && (
                        <div className="text-[11.5px] text-muted-foreground">
                            Represented by {student.representative}
                        </div>
                    )}

                    {student.isDeactivated && <DeactivatedTag />}
                    {/* Every student is listed; a full one says so here, so
                        a client knows why an invitation cannot be accepted
                        until a slot opens. */}
                    <Tag
                        variant={
                            student.capacity.atCapacity ? 'outline' : 'neutral'
                        }
                        data-test="student-capacity"
                        className="w-fit"
                    >
                        {student.capacity.atCapacity
                            ? `Full · ${student.capacity.active}/${student.capacity.max} active · ${student.capacity.label}`
                            : `${student.capacity.label} · ${student.capacity.active}/${student.capacity.max} active`}
                    </Tag>
                    <RatingLine
                        rating={student.rating}
                        count={student.ratingCount}
                    />

                    {credentials && (
                        <div className="text-[13px] text-primary">
                            {credentials}
                        </div>
                    )}

                    <div className="text-[11.5px] text-muted-foreground">
                        {[
                            student.location,
                            student.isTeam
                                ? student.schools.join(', ')
                                : student.school,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </div>
                </div>

                {/*
                 * Inviting happens on the profile: an invitation needs one of
                 * this team's postings picked, and that list lives there. The
                 * button is the way in rather than a second, half copy of it.
                 */}
                <Btn asChild variant="primary">
                    <Link href={profileHref}>Invite to job</Link>
                </Btn>
            </div>

            {/* Group Description for a team, Description for an individual (spec 2026-12-06). */}
            {student.description && (
                <div className="flex max-w-[76ch] flex-col gap-0.5">
                    <span className="text-[10px] tracking-[0.1em] text-muted-foreground uppercase">
                        {student.isTeam ? 'Group Description' : 'Description'}
                    </span>
                    <p className="m-0 line-clamp-2 text-[12.5px] leading-relaxed">
                        {student.description}
                    </p>
                </div>
            )}

            {student.skills.length > 0 && (
                <div className="flex flex-col gap-1">
                    <span className="text-[10px] tracking-[0.1em] text-muted-foreground uppercase">
                        {student.isTeam ? 'Group Skills' : 'Skills'}
                    </span>
                    <div className="flex flex-wrap gap-1.5">
                        {student.skills.map((skill) => (
                            <Tag key={skill} variant="outline">
                                {skill}
                            </Tag>
                        ))}
                        {student.skillCount > student.skills.length && (
                            <Tag variant="neutral">
                                +{student.skillCount - student.skills.length}{' '}
                                more
                            </Tag>
                        )}
                    </div>
                </div>
            )}

            {student.highlights.length > 0 && (
                <div className="flex flex-wrap gap-x-6 gap-y-1.5">
                    {student.highlights.map((highlight) => (
                        <span
                            key={highlight}
                            className="inline-flex items-center gap-1.5 text-[12px] text-muted-foreground"
                        >
                            <CheckCircleIcon
                                weight="fill"
                                className="flex-none text-primary"
                            />
                            {highlight}
                        </span>
                    ))}
                </div>
            )}

            {/*
             * An invitation this business sent that is still waiting on them,
             * so the client is never stuck with it (spec 2026-12-06): it says
             * so, and can be taken back here.
             */}
            {student.pendingInvitations.map((invitation) => (
                <div
                    key={invitation.id}
                    data-test="recruit-pending-invitation"
                    className="flex flex-wrap items-center gap-2 text-[12px] text-muted-foreground"
                >
                    <Tag variant="outline">Invitation pending</Tag>
                    <span className="mr-auto">{invitation.projectTitle}</span>
                    <Btn
                        variant="ghost"
                        onClick={() => onCancelInvitation(invitation)}
                    >
                        Cancel invitation
                    </Btn>
                </div>
            ))}

            {/* The reasoning, not just the number — a percentage alone
                decides nothing. */}
            {student.insight && (
                <div className="max-w-[76ch] rounded-md bg-primary/10 px-2.5 py-2 text-[11.5px] leading-relaxed">
                    <span className="text-primary">Why</span> ·{' '}
                    {student.insight}
                </div>
            )}

            <div className="mt-1 flex flex-wrap items-center gap-2.5 border-t border-[var(--color-divider)] pt-3">
                <span className="mr-auto inline-flex items-center gap-1.5 text-[12px] text-muted-foreground">
                    {student.completedProjects === 0 ? (
                        'No finished projects yet'
                    ) : (
                        <>
                            <StarIcon weight="fill" className="text-primary" />
                            {student.rating.toFixed(1)} rating ·{' '}
                            {student.completedProjects} project
                            {student.completedProjects === 1 ? '' : 's'}
                        </>
                    )}
                </span>

                {student.compatibility !== null && (
                    <Tag variant="accent">{student.compatibility}% match</Tag>
                )}

                <Btn
                    variant="ghost"
                    title={
                        student.messageableProjectId === null
                            ? `Invite this ${student.isTeam ? 'team' : 'student'} to one of your postings first — an invitation is what opens a thread.`
                            : undefined
                    }
                    onClick={onMessage}
                >
                    Message
                </Btn>

                <Btn asChild variant="secondary">
                    <Link href={profileHref}>View profile</Link>
                </Btn>
            </div>
        </article>
    );
}

/**
 * The matching rail: how the strongest fit on this page scored, and why.
 *
 * The per-factor bars are the half of the answer a single percentage cannot
 * give. Every figure comes from the matching engine — nothing here is a
 * placeholder, so a page with nothing scored gets no rail at all.
 */
function MatchingPanel({
    highlight,
    context,
    scopeSkills,
}: {
    highlight: NonNullable<Props['highlight']>;
    context: Props['context'];
    scopeSkills: Props['scopeSkills'];
}) {
    return (
        <PanelAccent>
            <div className="flex items-center gap-2">
                <SparkleIcon className="text-primary" />
                <PanelKicker className="mr-auto">Matching</PanelKicker>
                <span className="text-[11px] text-muted-foreground">
                    {highlight.compatibility}% top
                </span>
            </div>

            <p className="m-0 text-[12.5px] leading-relaxed opacity-85">
                {context
                    ? `Students are ranked against "${context.title}". ${highlight.name} fits best.`
                    : `Students are ranked against what you described. ${highlight.name} fits best.`}
            </p>

            {highlight.factors.length > 0 && (
                <div className="flex flex-col gap-2.5">
                    {highlight.factors.map((factor) => (
                        <div key={factor.label}>
                            <div className="mb-1 flex justify-between text-[11.5px]">
                                <span>{factor.label}</span>
                                <span style={{ color: MUTED(68) }}>
                                    {factor.value}%
                                </span>
                            </div>
                            <div
                                role="progressbar"
                                aria-label={factor.label}
                                aria-valuenow={factor.value}
                                aria-valuemin={0}
                                aria-valuemax={100}
                                className="h-[5px] rounded-full bg-[var(--color-divider)]"
                            >
                                <div
                                    className="h-full rounded-full bg-primary"
                                    style={{ width: `${factor.value}%` }}
                                />
                            </div>
                        </div>
                    ))}
                </div>
            )}

            {highlight.matchedSkills.length > 0 && (
                <>
                    <PanelKicker>Top matching skills</PanelKicker>
                    <div className="flex flex-wrap gap-1.5">
                        {highlight.matchedSkills.map((skill) => (
                            <Tag key={skill} variant="accent">
                                {skill}
                            </Tag>
                        ))}
                    </div>
                </>
            )}

            {highlight.recommendation && (
                <>
                    <PanelKicker>Strategic recommendation</PanelKicker>
                    <p className="m-0 text-[12px] leading-relaxed text-muted-foreground">
                        {highlight.recommendation}
                    </p>
                </>
            )}

            {scopeSkills.length > 0 && (
                <>
                    <PanelKicker>Building this takes</PanelKicker>
                    <div className="flex flex-wrap gap-1.5">
                        {scopeSkills.map((skill) => (
                            <Tag
                                key={skill.slug}
                                variant={
                                    skill.isRequired ? 'accent' : 'outline'
                                }
                            >
                                {skill.name}
                            </Tag>
                        ))}
                    </div>
                    <p className="m-0 text-[11.5px] leading-relaxed text-muted-foreground">
                        Read out of what you asked for. Filled chips were named
                        on the posting; outlined ones are implied by the kind of
                        system.
                    </p>
                </>
            )}
        </PanelAccent>
    );
}

/**
 * "4th" rather than "4" — the row reads as a sentence, not a data dump.
 */
function ordinal(value: number): string {
    const remainderTen = value % 10;
    const remainderHundred = value % 100;

    if (remainderTen === 1 && remainderHundred !== 11) {
        return `${value}st`;
    }

    if (remainderTen === 2 && remainderHundred !== 12) {
        return `${value}nd`;
    }

    if (remainderTen === 3 && remainderHundred !== 13) {
        return `${value}rd`;
    }

    return `${value}th`;
}
