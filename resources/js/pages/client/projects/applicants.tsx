import { Head, Link, router } from '@inertiajs/react';
import { StarIcon } from '@phosphor-icons/react';
import { Panel, PanelKicker } from '@/components/sdpc/panel';
import { DeactivatedTag } from '@/components/sdpc/ratings';
import { Tag } from '@/components/sdpc/tag';
import UserAvatar from '@/components/sdpc/user-avatar';
import { Button } from '@/components/ui/button';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { REVIEW_ACCEPT, REVIEW_REJECT } from '@/lib/application-review';
import { update as applicationsUpdate } from '@/routes/applications';
import { destroy as invitationsDestroy } from '@/routes/projects/invitations';
import { show as studentsShow } from '@/routes/students';

type Applicant = {
    id: number;
    status: string;
    statusLabel: string;
    isActionable: boolean;
    awaitsStudentDecision: boolean;
    /** A pending invitation this business sent, which it may still take back. */
    canCancel: boolean;
    /**
     * The Tier I team this applicant is (spec 2026-12-06); null for a Tier II
     * applicant, shown with their own Description and Skills.
     */
    group: {
        name: string;
        memberCount: number;
        description: string | null;
        skills: string[];
    } | null;
    sourceLabel: string;
    coverLetter: string | null;
    student: {
        id: number;
        name: string;
        /** Resolved by User::avatarUrl(); null when they have no picture. */
        avatarUrl: string | null;
        headline: string | null;
        school: string | null;
        course: string | null;
        yearLevel: number | null;
        rating: number | null;
        completedProjects: number | null;
        isDeactivated: boolean;
        description: string | null;
        skills: string[];
    };
};

type Props = {
    project: { id: number; slug: string; title: string; teamSize: number };
    applications: Applicant[];
};

export default function Applicants({ project, applications }: Props) {
    const team = useCurrentTeam();

    /* Take back a pending invitation (spec 2026-12-06); a refusal comes back as a toast. */
    const cancelInvitation = (application: Applicant) =>
        router.delete(
            invitationsDestroy.url({
                current_team: team.slug,
                project: project.slug,
                application: application.id,
            }),
            { preserveScroll: true },
        );

    const respond = (application: Applicant, status: string) => {
        router.patch(
            applicationsUpdate.url({
                current_team: team.slug,
                application: application.id,
            }),
            { status },
            { preserveScroll: true },
        );
    };

    return (
        <>
            <Head title={`Applicants — ${project.title}`} />

            <div className="mx-auto max-w-[clamp(1160px,100vw_-_320px,1600px)] px-4 pt-[30px] pb-[72px] sm:px-6 lg:px-8">
                <div className="mb-5">
                    <h3 className="m-0">Applicants</h3>
                    <div className="text-[13px] text-muted-foreground">
                        {project.title}
                    </div>
                </div>

                {applications.length === 0 ? (
                    <Panel padding="lg" gap="lg" className="items-start">
                        <h6 className="m-0">No applicants yet</h6>
                        <p className="m-0 max-w-[52ch] text-[13px] leading-relaxed text-muted-foreground">
                            Students who apply — and any you invite from the
                            recruit screen — will appear here.
                        </p>
                    </Panel>
                ) : (
                    <div className="flex flex-col gap-4">
                        {applications.map((application) => (
                            <Panel key={application.id} padding="lg" gap="lg">
                                <div className="flex flex-wrap items-start gap-3">
                                    <UserAvatar
                                        name={application.student.name}
                                        avatarUrl={
                                            application.student.avatarUrl
                                        }
                                        size={40}
                                    />

                                    <div className="mr-auto min-w-0">
                                        <Link
                                            href={studentsShow.url({
                                                current_team: team.slug,
                                                user: application.student.id,
                                            })}
                                            className="text-[15px] font-semibold hover:underline"
                                        >
                                            {application.student.name}
                                        </Link>
                                        {application.student.isDeactivated && (
                                            <DeactivatedTag />
                                        )}
                                        {application.group && (
                                            <div
                                                className="text-[12px] text-primary"
                                                data-test="applicant-group"
                                            >
                                                Team {application.group.name} ·{' '}
                                                {application.group.memberCount}{' '}
                                                {application.group
                                                    .memberCount === 1
                                                    ? 'member'
                                                    : 'members'}
                                            </div>
                                        )}
                                        <div className="text-[12px] text-muted-foreground">
                                            {[
                                                application.student.headline,
                                                application.student.course,
                                                application.student.school,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </div>

                                    <Tag variant="outline">
                                        {application.sourceLabel}
                                    </Tag>
                                    <Tag
                                        variant={
                                            application.status === 'accepted'
                                                ? 'accent'
                                                : 'neutral'
                                        }
                                    >
                                        {application.statusLabel}
                                    </Tag>
                                </div>

                                <div className="flex flex-wrap items-center gap-4 text-[12px] text-muted-foreground">
                                    {application.student.rating !== null && (
                                        <span className="flex items-center gap-1.5">
                                            <StarIcon
                                                weight="fill"
                                                className="text-primary"
                                            />
                                            {application.student.rating}
                                        </span>
                                    )}
                                    <span>
                                        {application.student
                                            .completedProjects ?? 0}{' '}
                                        completed
                                    </span>
                                </div>

                                {/* Group Description and Group Skills for a Tier I team (spec 2026-12-06). */}
                                {(application.group?.description ??
                                    application.student.description) && (
                                    <>
                                        <PanelKicker>
                                            {application.group
                                                ? 'Group Description'
                                                : 'Description'}
                                        </PanelKicker>
                                        <p className="m-0 line-clamp-3 text-[13px] leading-relaxed opacity-85">
                                            {application.group?.description ??
                                                application.student.description}
                                        </p>
                                    </>
                                )}

                                {(
                                    application.group?.skills ??
                                    application.student.skills
                                ).length > 0 && (
                                    <>
                                        <PanelKicker>
                                            {application.group
                                                ? 'Group Skills'
                                                : 'Skills'}
                                        </PanelKicker>
                                        <div className="flex flex-wrap gap-1.5">
                                            {(
                                                application.group?.skills ??
                                                application.student.skills
                                            ).map((skill) => (
                                                <Tag
                                                    key={skill}
                                                    variant="neutral"
                                                >
                                                    {skill}
                                                </Tag>
                                            ))}
                                        </div>
                                    </>
                                )}

                                {application.coverLetter && (
                                    <>
                                        <PanelKicker>Cover letter</PanelKicker>
                                        <p className="m-0 text-[13px] leading-relaxed opacity-85">
                                            {application.coverLetter}
                                        </p>
                                    </>
                                )}

                                {/*
                                 * Accept and Reject only (spec 2026-12-03).
                                 * Messaging opens once both sides have agreed
                                 * (Conversation::isOpenForChat), so there is
                                 * no Message here, and no Shortlist step.
                                 */}
                                {application.isActionable && (
                                    <div className="flex flex-wrap gap-2">
                                        {/*
                                         * No Accept on an invitation this
                                         * business sent: inviting already
                                         * said yes, and the answer is the
                                         * student's to give.
                                         */}
                                        {!application.awaitsStudentDecision && (
                                            <Button
                                                className={REVIEW_ACCEPT}
                                                onClick={() =>
                                                    respond(
                                                        application,
                                                        'accepted',
                                                    )
                                                }
                                            >
                                                Accept
                                            </Button>
                                        )}
                                        <Button
                                            variant={
                                                application.awaitsStudentDecision
                                                    ? 'ghost'
                                                    : 'outline'
                                            }
                                            className={
                                                application.awaitsStudentDecision
                                                    ? undefined
                                                    : REVIEW_REJECT
                                            }
                                            onClick={() =>
                                                application.awaitsStudentDecision
                                                    ? cancelInvitation(
                                                          application,
                                                      )
                                                    : respond(
                                                          application,
                                                          'rejected',
                                                      )
                                            }
                                        >
                                            {application.awaitsStudentDecision
                                                ? 'Cancel invitation'
                                                : 'Reject'}
                                        </Button>
                                    </div>
                                )}

                                {application.awaitsStudentDecision && (
                                    <p className="text-sm text-muted-foreground">
                                        Waiting for {application.student.name}{' '}
                                        to accept or decline your invitation.
                                    </p>
                                )}
                            </Panel>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}
