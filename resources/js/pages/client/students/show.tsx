import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    GithubLogoIcon,
    LinkSimpleIcon,
    StarIcon,
    UserIcon,
} from '@phosphor-icons/react';
import { useState } from 'react';
import ReportAccountDialog from '@/components/report-account-dialog';
import { Panel, PanelKicker } from '@/components/sdpc/panel';
import {
    DeactivatedTag,
    FeedbackList,
    RatingLine,
} from '@/components/sdpc/ratings';
import type { Review } from '@/components/sdpc/ratings';
import { Tag } from '@/components/sdpc/tag';
import UserAvatar from '@/components/sdpc/user-avatar';
import { Button } from '@/components/ui/button';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { REVIEW_ACCEPT, REVIEW_REJECT } from '@/lib/application-review';
import { update as applicationsUpdate } from '@/routes/applications';
import { store as messagesStore } from '@/routes/messages';
import { show as projectsShow } from '@/routes/projects';
import {
    destroy as invitationsDestroy,
    store as invitationsStore,
} from '@/routes/projects/invitations';
import type { StudentTierSummary } from '@/types';

type Props = {
    /**
     * The Tier I team this profile stands for (spec 2026-12-06), or null for
     * a Tier II student shown as an individual. Invitations and messages still
     * go to `student`, the team's representative.
     */
    group: {
        name: string;
        description: string | null;
        skills: string[];
        memberCount: number;
        schools: string[];
        members: {
            id: number;
            name: string;
            avatarUrl: string | null;
            role: string;
            isRepresentative: boolean;
        }[];
    } | null;
    student: {
        id: number;
        name: string;
        avatarUrl: string | null;
        headline: string | null;
        biography: string | null;
        school: string | null;
        course: string | null;
        yearLevel: number | null;
        githubUrl: string | null;
        isAvailable: boolean;
        rating: number;
        ratingCount: number;
        reviews: Review[];
        isDeactivated: boolean;
        completedProjects: number;
        skills: { name: string; type: string }[];
        location: string | null;
        weeklyHours: number | null;
        availabilityNote: string | null;
        responseTimeHours: number | null;
        educationNote: string | null;
        /** The schools the student saved on their own profile. */
        educations: {
            id: number;
            school: string;
            qualification: string | null;
            years: string | null;
            description: string | null;
        }[];
        /** The languages the student saved on their own profile. */
        languages: { id: number; name: string; proficiencyLabel: string }[];
        portfolio: {
            id: number;
            title: string;
            role: string | null;
            description: string | null;
            year: number | null;
            url: string | null;
            repositoryUrl: string | null;
            skills: string[];
        }[];
    };
    existingApplications: {
        id: number;
        projectId: number;
        projectSlug: string;
        projectTitle: string;
        statusLabel: string;
        isAccepted: boolean;
        /** A pending invitation this business sent, which it may take back (spec 2026-12-06). */
        canCancel: boolean;
    }[];
    /** The student's own applications to this business, still waiting for an answer. */
    pendingApplications: {
        id: number;
        projectTitle: string;
        projectSlug: string;
        statusLabel: string;
    }[];
    /**
     * pendingInvitee: the student whose invitation to this posting is still
     * pending; the posting cannot be picked until it is answered or expires.
     */
    invitableProjects: {
        id: number;
        slug: string;
        title: string;
        pendingInvitee: string | null;
    }[];
    canInvite: boolean;
    /** Every project slot the student's tier allows is in use. */
    isTaken: boolean;
    /** Tier I or II and the active-project slots in use. */
    capacity: StudentTierSummary;
    reportCategories: { value: string; label: string }[];
};

export default function StudentProfile({
    group,
    student,
    existingApplications,
    pendingApplications,
    invitableProjects,
    canInvite,
    isTaken,
    capacity,
    reportCategories,
}: Props) {
    const team = useCurrentTeam();
    const [responding, setResponding] = useState<number | null>(null);

    /*
     * Accept or reject the student's own application — the same endpoint and
     * the same two answers as the applicants screen (spec 2026-12-03).
     */
    const respond = (applicationId: number, status: 'accepted' | 'rejected') =>
        router.patch(
            applicationsUpdate.url({
                current_team: team.slug,
                application: applicationId,
            }),
            { status },
            {
                preserveScroll: true,
                onStart: () => setResponding(applicationId),
                onFinish: () => setResponding(null),
            },
        );
    /*
     * One pending invitation per posting (spec 2026-12-06): a posting still
     * waiting on another student is listed but cannot be picked, and the
     * server refuses it too (ProjectApplicationController::invite).
     */
    const selectableProjects = invitableProjects.filter(
        (project) => project.pendingInvitee === null,
    );
    const [projectId, setProjectId] = useState(
        selectableProjects[0]?.id.toString() ?? '',
    );
    const selectedProject =
        selectableProjects.find(
            (candidate) => candidate.id.toString() === projectId,
        ) ?? selectableProjects[0];

    const invite = useForm({ user_id: student.id });

    /** Puts the student on the posting's applicant list as an invitation. */
    const sendInvitation = () => {
        if (selectedProject === undefined) {
            return;
        }

        invite.post(
            invitationsStore.url({
                current_team: team.slug,
                project: selectedProject.slug,
            }),
            { preserveScroll: true },
        );
    };

    /* Take back a pending invitation; a refusal comes back as a toast. */
    const cancelInvitation = (projectSlug: string, applicationId: number) =>
        router.delete(
            invitationsDestroy.url({
                current_team: team.slug,
                project: projectSlug,
                application: applicationId,
            }),
            { preserveScroll: true },
        );

    /** Opens the thread for this student and one of your postings. */
    const message = (project: number) =>
        router.post(messagesStore.url(team.slug), {
            project_id: project,
            user_id: student.id,
        });

    return (
        <>
            <Head title={group?.name ?? student.name} />

            <div className="mx-auto grid max-w-[clamp(1060px,100vw_-_320px,1600px)] items-start gap-6 px-4 pt-6 pb-[72px] sm:px-6 lg:grid-cols-[minmax(0,1fr)_300px] lg:px-8">
                <div className="flex min-w-0 flex-col gap-4">
                    <Panel padding="lg" gap="lg">
                        <div className="flex items-center gap-4">
                            <StudentAvatar url={student.avatarUrl} />
                            <div className="mr-auto min-w-0">
                                {/* A Tier I team is shown under its Group Name (spec 2026-12-06). */}
                                <div className="flex flex-wrap items-center gap-2">
                                    <h3 className="m-0">
                                        {group?.name ?? student.name}
                                    </h3>
                                    {group && (
                                        <Tag
                                            variant="accent"
                                            data-test="team-badge"
                                        >
                                            Team · {group.memberCount}{' '}
                                            {group.memberCount === 1
                                                ? 'member'
                                                : 'members'}
                                        </Tag>
                                    )}
                                </div>
                                {group && (
                                    <div className="text-[12.5px] text-muted-foreground">
                                        Represented by {student.name}
                                    </div>
                                )}
                                {student.isDeactivated && <DeactivatedTag />}
                                <RatingLine
                                    rating={student.rating}
                                    count={student.ratingCount}
                                />
                                <div className="text-[13px] text-muted-foreground">
                                    {[
                                        student.headline,
                                        student.course,
                                        student.yearLevel
                                            ? `Year ${student.yearLevel}`
                                            : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                            </div>
                            <Tag
                                variant={
                                    student.isAvailable ? 'accent' : 'neutral'
                                }
                            >
                                {student.isAvailable
                                    ? 'Available'
                                    : 'Unavailable'}
                            </Tag>
                        </div>

                        {(group ? group.description : student.biography) && (
                            <div className="flex flex-col gap-1">
                                <PanelKicker>
                                    {group
                                        ? 'Group Description'
                                        : 'Description'}
                                </PanelKicker>
                                <p className="m-0 text-[13.5px] leading-relaxed opacity-85">
                                    {group
                                        ? group.description
                                        : student.biography}
                                </p>
                            </div>
                        )}

                        {(group
                            ? group.schools.length > 0
                            : student.school) && (
                            <div className="text-[12.5px] text-muted-foreground">
                                {group
                                    ? group.schools.join(', ')
                                    : student.school}
                            </div>
                        )}

                        <div className="flex justify-end">
                            <ReportAccountDialog
                                userId={student.id}
                                userName={student.name}
                                categories={reportCategories}
                            />
                        </div>
                    </Panel>

                    {group ? (
                        <>
                            {/* Every Tier I member's skills combined, each once and never capped. */}
                            {group.skills.length > 0 && (
                                <Panel
                                    padding="lg"
                                    gap="lg"
                                    data-test="group-skills"
                                >
                                    <h6 className="m-0">Group Skills</h6>
                                    <div className="flex flex-wrap gap-1.5">
                                        {group.skills.map((skill) => (
                                            <Tag key={skill} variant="accent">
                                                {skill}
                                            </Tag>
                                        ))}
                                    </div>
                                </Panel>
                            )}

                            <Panel
                                padding="lg"
                                gap="lg"
                                data-test="group-members"
                            >
                                <h6 className="m-0">Members</h6>
                                <div className="flex flex-col gap-2.5">
                                    {group.members.map((member) => (
                                        <div
                                            key={member.id}
                                            className="flex items-center gap-3"
                                        >
                                            <UserAvatar
                                                name={member.name}
                                                avatarUrl={member.avatarUrl}
                                                size={32}
                                            />
                                            <div className="mr-auto min-w-0">
                                                <div className="text-[13.5px]">
                                                    {member.name}
                                                </div>
                                                <div className="text-[11.5px] text-muted-foreground">
                                                    {member.role}
                                                </div>
                                            </div>
                                            {member.isRepresentative && (
                                                <Tag variant="outline">
                                                    Representative
                                                </Tag>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </Panel>
                        </>
                    ) : (
                        student.skills.length > 0 && (
                            <Panel padding="lg" gap="lg">
                                <h6 className="m-0">Skills</h6>
                                <div className="flex flex-wrap gap-1.5">
                                    {student.skills.map((skill) => (
                                        <Tag key={skill.name} variant="accent">
                                            {skill.name}
                                        </Tag>
                                    ))}
                                </div>
                            </Panel>
                        )
                    )}

                    {/*
                     * What the student saved under Education and Languages on
                     * their own profile (spec 2026-12-03): the enrolment the
                     * recruit filters read, then every school they attended.
                     */}
                    {(student.school !== null ||
                        student.course !== null ||
                        student.yearLevel !== null ||
                        student.educations.length > 0) && (
                        <Panel
                            padding="lg"
                            gap="lg"
                            data-test="student-education"
                        >
                            <h6 className="m-0">Education</h6>

                            {(student.school !== null ||
                                student.course !== null ||
                                student.yearLevel !== null) && (
                                <dl className="m-0 grid gap-x-6 gap-y-2 text-[12.5px] sm:grid-cols-3">
                                    <div>
                                        <dt className="text-muted-foreground">
                                            School
                                        </dt>
                                        <dd className="m-0">
                                            {student.school ?? '—'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-muted-foreground">
                                            Course
                                        </dt>
                                        <dd className="m-0">
                                            {student.course ?? '—'}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-muted-foreground">
                                            Year level
                                        </dt>
                                        <dd className="m-0">
                                            {student.yearLevel
                                                ? `Year ${student.yearLevel}`
                                                : '—'}
                                        </dd>
                                    </div>
                                </dl>
                            )}

                            {student.educations.length > 0 && (
                                <div className="flex flex-col gap-3">
                                    <PanelKicker>Schools attended</PanelKicker>
                                    {student.educations.map((education) => (
                                        <div
                                            key={education.id}
                                            data-test="student-education-entry"
                                            className="flex flex-col gap-0.5 border-t border-[var(--color-divider)] pt-3 first-of-type:border-0 first-of-type:pt-0"
                                        >
                                            <span className="text-[13.5px] font-medium">
                                                {education.school}
                                            </span>
                                            {education.qualification && (
                                                <span className="text-[12.5px] text-primary">
                                                    {education.qualification}
                                                </span>
                                            )}
                                            {education.years && (
                                                <span className="text-[11.5px] text-muted-foreground">
                                                    {education.years}
                                                </span>
                                            )}
                                            {education.description && (
                                                <p className="m-0 text-[12.5px] leading-relaxed text-muted-foreground">
                                                    {education.description}
                                                </p>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </Panel>
                    )}

                    {student.languages.length > 0 && (
                        <Panel
                            padding="lg"
                            gap="lg"
                            data-test="student-languages"
                        >
                            <h6 className="m-0">Languages</h6>
                            <div className="flex flex-col gap-1.5">
                                {student.languages.map((language) => (
                                    <div
                                        key={language.id}
                                        className="text-[12.5px]"
                                    >
                                        <span className="font-medium">
                                            {language.name}:
                                        </span>{' '}
                                        <span className="text-muted-foreground">
                                            {language.proficiencyLabel}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        </Panel>
                    )}

                    {student.portfolio.length > 0 && (
                        <Panel padding="lg" gap="lg">
                            <div>
                                <h6 className="m-0">Featured portfolio</h6>
                                <p className="m-0 text-[12.5px] text-muted-foreground">
                                    Work {student.name} has already shipped.
                                </p>
                            </div>

                            <div className="flex flex-col gap-4">
                                {student.portfolio.map((item) => (
                                    <div
                                        key={item.id}
                                        className="flex flex-col gap-1.5 border-t border-[var(--color-divider)] pt-3 first:border-0 first:pt-0"
                                    >
                                        <div className="flex items-center gap-2">
                                            <span className="font-heading text-[16px]">
                                                {item.title}
                                            </span>
                                            {item.role && (
                                                <Tag variant="neutral">
                                                    {item.role}
                                                </Tag>
                                            )}
                                            {item.year && (
                                                <span className="text-[11.5px] text-muted-foreground">
                                                    {item.year}
                                                </span>
                                            )}
                                        </div>

                                        {item.description && (
                                            <p className="m-0 text-[12.5px] leading-relaxed text-muted-foreground">
                                                {item.description}
                                            </p>
                                        )}

                                        <div className="flex flex-wrap items-center gap-1.5">
                                            {item.skills.map((skill) => (
                                                <Tag
                                                    key={skill}
                                                    variant="outline"
                                                >
                                                    {skill}
                                                </Tag>
                                            ))}
                                            {item.repositoryUrl && (
                                                <a
                                                    href={item.repositoryUrl}
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="flex items-center gap-1 text-[12px] hover:underline"
                                                >
                                                    <GithubLogoIcon />
                                                    Repository
                                                </a>
                                            )}
                                            {item.url && (
                                                <a
                                                    href={item.url}
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="flex items-center gap-1 text-[12px] hover:underline"
                                                >
                                                    <LinkSimpleIcon />
                                                    Live
                                                </a>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </Panel>
                    )}

                    {existingApplications.length > 0 && (
                        <Panel padding="lg" gap="lg">
                            <h6 className="m-0">With your projects</h6>
                            <div className="flex flex-col gap-2.5">
                                {existingApplications.map((application) => (
                                    <div
                                        key={application.projectSlug}
                                        className="flex items-center gap-3"
                                    >
                                        <Link
                                            href={projectsShow.url({
                                                current_team: team.slug,
                                                project:
                                                    application.projectSlug,
                                            })}
                                            className="mr-auto text-[13.5px] hover:underline"
                                        >
                                            {application.projectTitle}
                                        </Link>
                                        <Tag
                                            variant={
                                                application.isAccepted
                                                    ? 'accent'
                                                    : 'neutral'
                                            }
                                        >
                                            {application.statusLabel}
                                        </Tag>
                                        {/* A pending invitation can be taken
                                            back (spec 2026-12-06). */}
                                        {application.canCancel && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                data-test="cancel-invitation"
                                                onClick={() =>
                                                    cancelInvitation(
                                                        application.projectSlug,
                                                        application.id,
                                                    )
                                                }
                                            >
                                                Cancel invitation
                                            </Button>
                                        )}
                                        {/* Messaging opens once both sides
                                            have agreed (spec 2026-12-03). */}
                                        {application.isAccepted && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    message(
                                                        application.projectId,
                                                    )
                                                }
                                            >
                                                Message
                                            </Button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </Panel>
                    )}

                    {/*
                     * An applicant is answered, not invited (spec 2026-12-03):
                     * while their application waits on this business the
                     * invitation is replaced by its Accept and Reject, and the
                     * server refuses an invitation too (InviteStudentRequest).
                     */}
                    {pendingApplications.length > 0 ? (
                        <Panel
                            padding="lg"
                            gap="lg"
                            data-test="review-application"
                        >
                            <div>
                                <h6 className="m-0">Review application</h6>
                                <p className="m-0 text-[12.5px] text-muted-foreground">
                                    {student.name} applied to your posting.
                                    Accept to start the agreement, or reject the
                                    application.
                                </p>
                            </div>

                            {pendingApplications.map((application) => (
                                <div
                                    key={application.id}
                                    data-test="review-application-row"
                                    className="flex flex-wrap items-center gap-3"
                                >
                                    <Link
                                        href={projectsShow.url({
                                            current_team: team.slug,
                                            project: application.projectSlug,
                                        })}
                                        className="mr-auto text-[13.5px] hover:underline"
                                    >
                                        {application.projectTitle}
                                    </Link>
                                    <Tag variant="neutral">
                                        {application.statusLabel}
                                    </Tag>
                                    <Button
                                        size="sm"
                                        className={REVIEW_ACCEPT}
                                        disabled={responding !== null}
                                        data-test="review-application-accept"
                                        onClick={() =>
                                            respond(application.id, 'accepted')
                                        }
                                    >
                                        Accept
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className={REVIEW_REJECT}
                                        disabled={responding !== null}
                                        data-test="review-application-reject"
                                        onClick={() =>
                                            respond(application.id, 'rejected')
                                        }
                                    >
                                        Reject
                                    </Button>
                                </div>
                            ))}
                        </Panel>
                    ) : (
                        <Panel padding="lg" gap="lg">
                            <div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <h6 className="m-0">Invite to a project</h6>
                                    <Tag
                                        variant={
                                            capacity.atCapacity
                                                ? 'outline'
                                                : 'accent'
                                        }
                                        data-test="student-capacity"
                                    >
                                        {capacity.label} · {capacity.active}/
                                        {capacity.max} active
                                    </Tag>
                                </div>
                                <p className="m-0 text-[12.5px] text-muted-foreground">
                                    An invitation puts{' '}
                                    {group
                                        ? `the team ${group.name}`
                                        : student.name}{' '}
                                    on the posting's applicant list and opens a
                                    thread you can message them in.
                                </p>
                            </div>

                            {!canInvite ? (
                                <p className="m-0 text-[12.5px] text-muted-foreground">
                                    Your business needs to be verified before
                                    you can invite students.
                                </p>
                            ) : isTaken ? (
                                <p className="m-0 text-[12.5px] text-muted-foreground">
                                    {student.name} is at full capacity:{' '}
                                    {capacity.label}, {capacity.active}/
                                    {capacity.max} active{' '}
                                    {capacity.max === 1
                                        ? 'project'
                                        : 'projects'}
                                    . They can accept an invitation once one of
                                    their projects is completed.
                                </p>
                            ) : invitableProjects.length === 0 ? (
                                <p className="m-0 text-[12.5px] text-muted-foreground">
                                    {existingApplications.length > 0
                                        ? 'You have invited them to every posting you have open.'
                                        : 'You have no open postings to invite them to yet.'}
                                </p>
                            ) : (
                                <>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <select
                                            className="input"
                                            value={
                                                selectedProject?.id.toString() ??
                                                ''
                                            }
                                            onChange={(e) =>
                                                setProjectId(e.target.value)
                                            }
                                        >
                                            {invitableProjects.map(
                                                (project) => (
                                                    <option
                                                        key={project.id}
                                                        value={project.id}
                                                        disabled={
                                                            project.pendingInvitee !==
                                                            null
                                                        }
                                                    >
                                                        {project.pendingInvitee ===
                                                        null
                                                            ? project.title
                                                            : `${project.title} (invitation pending: ${project.pendingInvitee})`}
                                                    </option>
                                                ),
                                            )}
                                        </select>
                                        <Button
                                            disabled={
                                                invite.processing ||
                                                selectedProject === undefined
                                            }
                                            onClick={sendInvitation}
                                        >
                                            {invite.processing
                                                ? 'Inviting…'
                                                : 'Send invitation'}
                                        </Button>
                                    </div>
                                    {selectableProjects.length <
                                        invitableProjects.length && (
                                        <p
                                            className="m-0 text-[12.5px] text-muted-foreground"
                                            data-test="invitation-pending-note"
                                        >
                                            A posting can have one pending
                                            invitation at a time. It opens again
                                            when that student declines or the
                                            invitation expires after 72 hours.
                                        </p>
                                    )}
                                </>
                            )}

                            {invite.errors.user_id && (
                                <p className="m-0 text-[12.5px] text-destructive">
                                    {invite.errors.user_id}
                                </p>
                            )}
                        </Panel>
                    )}
                </div>

                <aside className="sticky top-[88px] flex flex-col gap-4">
                    <Panel padding="lg" gap="lg">
                        <PanelKicker>Track record</PanelKicker>
                        <div className="flex items-baseline gap-2.5">
                            <span className="font-heading text-[32px] leading-none">
                                {student.rating}
                            </span>
                            <StarIcon weight="fill" className="text-primary" />
                        </div>
                        <div className="text-[12px] text-muted-foreground">
                            {student.completedProjects} completed project
                            {student.completedProjects === 1 ? '' : 's'}
                        </div>
                    </Panel>

                    <Panel padding="lg" gap="sm">
                        <PanelKicker>Availability</PanelKicker>
                        <div className="flex items-center gap-2 text-[12.5px]">
                            <span
                                className={`size-2 rounded-full ${student.isAvailable ? 'bg-primary' : 'bg-muted-foreground'}`}
                            />
                            {student.availabilityNote ??
                                (student.isAvailable
                                    ? 'Open to a project this term'
                                    : 'Not taking new work')}
                        </div>
                        <div className="text-[11.5px] text-muted-foreground">
                            {[
                                student.weeklyHours
                                    ? `≈ ${student.weeklyHours} hrs/week`
                                    : null,
                                student.responseTimeHours
                                    ? `responds within ${student.responseTimeHours} hrs`
                                    : null,
                                student.location,
                            ]
                                .filter(Boolean)
                                .join(' · ') || 'Not stated yet'}
                        </div>
                    </Panel>

                    {student.githubUrl && (
                        <Panel padding="lg" gap="sm">
                            <PanelKicker>Links</PanelKicker>
                            {student.githubUrl && (
                                <a
                                    href={student.githubUrl}
                                    target="_blank"
                                    rel="noreferrer noopener"
                                    className="flex items-center gap-2 text-[13px] hover:underline"
                                >
                                    <GithubLogoIcon />
                                    GitHub
                                </a>
                            )}
                        </Panel>
                    )}

                    {/* Clients' ratings on completed builds (owner, 2026-10-09). */}
                    <Panel padding="lg" gap="sm">
                        <PanelKicker>Feedback</PanelKicker>
                        <FeedbackList reviews={student.reviews} />
                    </Panel>
                </aside>
            </div>
        </>
    );
}

/**
 * The student's photo, or a stand-in.
 *
 * `alt=""` on purpose: the name is in the heading right beside this, so the
 * picture is decorative and a screen reader announcing it twice is noise.
 * It also matters when the file is missing — a broken image with alt text
 * paints that text at the parent's 3xl size, which is what QA saw spilling
 * out of the circle and running under the name.
 *
 * onError covers the same case deliberately rather than by accident: uploads
 * live on the container filesystem, so on a host with no persistent volume
 * every avatar 404s after a redeploy while the column still points at it.
 */
function StudentAvatar({ url }: { url: string | null }) {
    const [failed, setFailed] = useState(false);
    const showImage = url !== null && !failed;

    return (
        <span className="grid size-16 shrink-0 place-items-center overflow-hidden rounded-full bg-primary/15 text-3xl text-primary">
            {showImage ? (
                <img
                    src={url}
                    alt=""
                    className="size-full object-cover"
                    onError={() => setFailed(true)}
                />
            ) : (
                <UserIcon />
            )}
        </span>
    );
}
