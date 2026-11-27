import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeftIcon, CheckCircleIcon } from '@phosphor-icons/react';
import { useLayoutEffect, useRef } from 'react';

import ReportAccountDialog from '@/components/report-account-dialog';
import { Btn } from '@/components/sdpc/btn';
import Field from '@/components/sdpc/field';
import { Panel, PanelKicker } from '@/components/sdpc/panel';
import { Tag } from '@/components/sdpc/tag';
import { useCurrentTeam } from '@/hooks/use-current-team';
import {
    apply as boardApply,
    index as boardIndex,
} from '@/routes/student/board';
import type { StudentTierSummary } from '@/types';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

/** A cover letter's bounds, in words. ApplyToProjectRequest holds the server to the same. */
const COVER_LETTER_MIN_WORDS = 5;
const COVER_LETTER_MAX_WORDS = 50;

/** Words are runs of anything but whitespace, as the server counts them. */
function countWords(text: string): number {
    return text.trim() === '' ? 0 : text.trim().split(/\s+/).length;
}

type Props = {
    project: {
        slug: string;
        title: string;
        category: string;
        industry: string | null;
        client: string;
        applicants: number;
        isAcceptingApplications: boolean;
        hasApplied: boolean;
        description: string;
        objectives: string | null;
        businessDescription: string | null;
        city: string | null;
    };
    application: {
        status: string;
        statusLabel: string;
        appliedAt: string | null;
    } | null;
    canApply: boolean;
    /** True while every project slot the student's tier allows is in use. */
    holdsProjectInHand: boolean;
    /** Tier I or II and the active-project slots in use. */
    tier: StudentTierSummary;
    /** The posting's id, which is what a report names. */
    projectId: number;
    reportCategories: { value: string; label: string }[];
};

/**
 * One posting in full, with the form a student applies through.
 */
export default function StudentProject({
    project,
    application,
    canApply,
    holdsProjectInHand,
    tier,
    projectId,
    reportCategories,
}: Props) {
    const team = useCurrentTeam();

    const form = useForm({ cover_letter: '' });

    /* Words, not characters — ApplyToProjectRequest counts the same way. */
    const coverLetterWords = countWords(form.data.cover_letter);
    const coverLetterFits =
        coverLetterWords >= COVER_LETTER_MIN_WORDS &&
        coverLetterWords <= COVER_LETTER_MAX_WORDS;

    /* Grow the box to its content once the content is taller than the box. */
    const coverLetterBox = useRef<HTMLTextAreaElement>(null);

    useLayoutEffect(() => {
        const box = coverLetterBox.current;

        if (!box) {
            return;
        }

        box.style.height = 'auto';
        box.style.height = `${box.scrollHeight + 2}px`;
    }, [form.data.cover_letter]);

    const isOpen = project.isAcceptingApplications && application === null;

    return (
        <>
            <Head title={project.title} />

            <div
                className="page-shell split split-end"
                style={{
                    maxWidth: 'clamp(1060px, 100vw - 320px, 1600px)',
                    paddingTop: 24,
                    paddingBottom: 72,
                    ['--rail' as string]: '320px',
                    gap: 22,
                }}
            >
                <div
                    style={{
                        display: 'flex',
                        flexDirection: 'column',
                        gap: 16,
                    }}
                >
                    <Btn asChild variant="ghost" style={{ alignSelf: 'start' }}>
                        <Link href={boardIndex.url(team.slug)}>
                            <ArrowLeftIcon />
                            Back to the board
                        </Link>
                    </Btn>

                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'flex-start',
                            gap: 12,
                            flexWrap: 'wrap',
                        }}
                    >
                        <div style={{ marginRight: 'auto', minWidth: 0 }}>
                            <h3 style={{ margin: 0 }}>{project.title}</h3>
                            <div style={{ fontSize: 13, color: MUTED(60) }}>
                                {project.client}
                                {project.city
                                    ? ` · ${project.city}`
                                    : ''} · {project.category}
                            </div>
                        </div>

                        <ReportAccountDialog
                            projectId={projectId}
                            projectTitle={project.title}
                            categories={reportCategories}
                        />
                    </div>

                    <Panel padding="lg" gap="md">
                        <PanelKicker>The work</PanelKicker>
                        <p
                            style={{
                                margin: 0,
                                fontSize: 13,
                                lineHeight: 1.6,
                                whiteSpace: 'pre-line',
                            }}
                        >
                            {project.description}
                        </p>

                        {project.objectives && (
                            <>
                                <PanelKicker>Objectives</PanelKicker>
                                <p
                                    style={{
                                        margin: 0,
                                        fontSize: 13,
                                        lineHeight: 1.6,
                                        whiteSpace: 'pre-line',
                                        color: MUTED(78),
                                    }}
                                >
                                    {project.objectives}
                                </p>
                            </>
                        )}
                    </Panel>

                    {isOpen && canApply && !holdsProjectInHand && (
                        <Panel padding="lg" gap="lg">
                            <PanelKicker>Apply</PanelKicker>

                            <form
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    form.post(
                                        boardApply.url({
                                            current_team: team.slug,
                                            project: project.slug,
                                        }),
                                        { preserveScroll: true },
                                    );
                                }}
                                style={{
                                    display: 'flex',
                                    flexDirection: 'column',
                                    gap: 14,
                                }}
                            >
                                <Field
                                    label="Why you are a fit"
                                    hint={`${COVER_LETTER_MIN_WORDS} to ${COVER_LETTER_MAX_WORDS} words.`}
                                    error={
                                        form.errors.cover_letter ??
                                        // @ts-expect-error server-side guard key
                                        form.errors.application
                                    }
                                    required
                                >
                                    {(props) => (
                                        <textarea
                                            {...props}
                                            ref={coverLetterBox}
                                            rows={5}
                                            /*
                                             * Fills the panel, cannot be dragged,
                                             * and grows only once the words
                                             * outrun its starting height.
                                             */
                                            className="block min-h-[130px] w-full resize-none overflow-hidden rounded-md border border-input bg-background px-3 py-2 text-sm"
                                            style={{ resize: 'none' }}
                                            maxLength={2000}
                                            placeholder="What you have built before, and how you would approach this."
                                            value={form.data.cover_letter}
                                            onChange={(e) =>
                                                form.setData(
                                                    'cover_letter',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </Field>
                                <span
                                    aria-live="polite"
                                    style={{
                                        marginTop: -8,
                                        fontSize: 11.5,
                                        color: coverLetterFits
                                            ? MUTED(55)
                                            : 'var(--destructive)',
                                    }}
                                >
                                    {coverLetterWords} /{' '}
                                    {COVER_LETTER_MAX_WORDS} words
                                    {coverLetterWords > 0 &&
                                    coverLetterWords < COVER_LETTER_MIN_WORDS
                                        ? ` · at least ${COVER_LETTER_MIN_WORDS}`
                                        : coverLetterWords >
                                            COVER_LETTER_MAX_WORDS
                                          ? ' · too long'
                                          : ''}
                                </span>

                                <Btn
                                    variant="primary"
                                    type="submit"
                                    disabled={
                                        form.processing || !coverLetterFits
                                    }
                                    style={{ alignSelf: 'start' }}
                                >
                                    {form.processing
                                        ? 'Sending…'
                                        : 'Send application'}
                                </Btn>
                            </form>
                        </Panel>
                    )}
                </div>

                <aside
                    style={{
                        position: 'sticky',
                        top: 88,
                        display: 'flex',
                        flexDirection: 'column',
                        gap: 14,
                    }}
                >
                    <Panel padding="lg" gap="md">
                        {application !== null ? (
                            <div
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: 8,
                                }}
                            >
                                <CheckCircleIcon
                                    style={{ color: 'var(--color-accent)' }}
                                />
                                <span style={{ fontSize: 13 }}>
                                    Applied {application.appliedAt}
                                </span>
                                <Tag variant="accent">
                                    {application.statusLabel}
                                </Tag>
                            </div>
                        ) : !project.isAcceptingApplications ? (
                            <span style={{ fontSize: 12.5, color: MUTED(70) }}>
                                This posting is not taking applications.
                            </span>
                        ) : !canApply ? (
                            <span style={{ fontSize: 12.5, color: MUTED(70) }}>
                                Applying waits until an administrator has
                                verified your student credential.
                            </span>
                        ) : holdsProjectInHand ? (
                            <span style={{ fontSize: 12.5, color: MUTED(70) }}>
                                {tier.tier === 1
                                    ? `${tier.label}: ${tier.active}/${tier.max} active project. Complete it to unlock Tier II and take on up to 3 at once.`
                                    : `${tier.label}: ${tier.active}/${tier.max} active projects reached. Complete one before taking on another.`}
                            </span>
                        ) : (
                            <span style={{ fontSize: 12.5, color: MUTED(70) }}>
                                {project.applicants} student
                                {project.applicants === 1 ? '' : 's'} have
                                applied so far.
                            </span>
                        )}
                    </Panel>

                    {project.businessDescription && (
                        <Panel padding="lg" gap="sm">
                            <PanelKicker>About {project.client}</PanelKicker>
                            <p
                                style={{
                                    margin: 0,
                                    fontSize: 12.5,
                                    lineHeight: 1.55,
                                    color: MUTED(75),
                                }}
                            >
                                {project.businessDescription}
                            </p>
                        </Panel>
                    )}
                </aside>
            </div>
        </>
    );
}
