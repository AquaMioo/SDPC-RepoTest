import { Head, Link } from '@inertiajs/react';
import { PlusIcon } from '@phosphor-icons/react';
import { useState } from 'react';

import {
    AnnouncementsPanel,
    CalendarPanel,
    ProjectProgressPanel,
    ProjectTeamPanel,
} from '@/components/client/overview-panels';
import type {
    Announcement,
    CalendarEvent,
    CurrentProject,
    TeamMemberCard,
} from '@/components/client/overview-panels';
import PendingInvitationsModal from '@/components/pending-invitations-modal';
import { Select } from '@/components/sdpc/input';
import { UpcomingMeetingsPanel } from '@/components/sdpc/upcoming-meetings';
import type { UpcomingMeeting } from '@/components/sdpc/upcoming-meetings';
import { Button } from '@/components/ui/button';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { usePendingInvitations } from '@/hooks/use-pending-invitations';
import { projectManagement } from '@/routes';
import { create as projectsCreate } from '@/routes/projects';
import type { DashboardInvitation } from '@/types';

type Props = {
    userName: string;
    pendingInvitations?: DashboardInvitation[];
    canPostProject: boolean;
    announcement: Announcement | null;
    /** Every project the business is running; deferred, so undefined until it arrives. */
    currentProjects?: CurrentProject[];
    projectTeam?: TeamMemberCard[];
    calendarEvents?: CalendarEvent[];
    /** Meetings booked in this business's threads, soonest first. */
    upcomingMeetings?: UpcomingMeeting[];
};

/**
 * The client workspace overview.
 *
 * Three panels: calendar, progress, team. The counts, activity feed and
 * shortlist that used to sit here were taken off on purpose — applications are
 * read on Recruit and on the posting itself, which is where a client acts on
 * them.
 */
export default function ClientDashboard({
    userName,
    pendingInvitations = [],
    canPostProject,
    announcement,
    currentProjects,
    projectTeam,
    calendarEvents,
    upcomingMeetings = [],
}: Props) {
    const team = useCurrentTeam();
    const [showInvitations, setShowInvitations] =
        usePendingInvitations(pendingInvitations);

    /*
     * A business can run several projects at once: the switcher picks which
     * one the progress and team panels show (the newest by default).
     */
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const currentProject =
        currentProjects === undefined
            ? undefined
            : (currentProjects.find(
                  (project) => project.agreementId === selectedId,
              ) ??
              currentProjects[0] ??
              null);

    // Both the progress panel and the team panel open the build on Project
    // Management, and neither has anywhere to go before one exists.
    const projectHref = currentProject
        ? projectManagement.url(team.slug, {
              query: { agreement: currentProject.agreementId },
          })
        : null;

    return (
        <>
            <Head title="Dashboard" />
            <PendingInvitationsModal
                invitations={pendingInvitations}
                open={showInvitations}
                onOpenChange={setShowInvitations}
            />

            <div className="mx-auto max-w-[clamp(1320px,100vw_-_320px,1600px)] px-4 pt-[30px] pb-[72px] sm:px-6 lg:px-8">
                <div className="mb-6 flex items-start gap-5">
                    <div className="mr-auto">
                        <h3 className="m-0 text-[22px]">Welcome, {userName}</h3>
                        <div className="text-[13.5px] text-muted-foreground">
                            Here's what's happening with your projects today.
                        </div>
                    </div>
                    {/* Clients post as many projects as they need. */}
                    {canPostProject && (
                        <Button
                            asChild
                            variant="outline"
                            data-tour="post-a-job"
                        >
                            <Link href={projectsCreate.url(team.slug)}>
                                <PlusIcon />
                                Post a Job
                            </Link>
                        </Button>
                    )}
                </div>

                {/*
                 * No items-start: the three panels stretch to the tallest of
                 * them — the calendar — so progress and team are the same
                 * height as it rather than shrinking to their own text, which
                 * is how the student dashboard has always drawn this row
                 * (QA 2026-09-20).
                 */}
                {currentProjects !== undefined &&
                    currentProjects.length > 1 && (
                        <div className="mb-3 flex flex-wrap items-center gap-2.5">
                            <span className="text-[12.5px] text-muted-foreground">
                                Showing
                            </span>
                            <Select
                                aria-label="Choose a project"
                                value={currentProject?.agreementId ?? ''}
                                onChange={(event) =>
                                    setSelectedId(Number(event.target.value))
                                }
                                style={{ width: 'auto', maxWidth: '100%' }}
                                data-test="dashboard-project-switcher"
                            >
                                {currentProjects.map((project) => (
                                    <option
                                        key={project.agreementId}
                                        value={project.agreementId}
                                    >
                                        {project.title} · {project.reference}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    )}

                <div className="grid gap-5 lg:grid-cols-[minmax(0,0.85fr)_minmax(0,1.2fr)_minmax(0,0.95fr)]">
                    <CalendarPanel
                        events={calendarEvents}
                        meetings={upcomingMeetings}
                    />
                    <ProjectProgressPanel
                        project={currentProject}
                        href={projectHref}
                    />
                    <ProjectTeamPanel
                        members={
                            projectTeam === undefined || !currentProject
                                ? projectTeam
                                : projectTeam.filter((member) =>
                                      member.projects.includes(
                                          currentProject.slug,
                                      ),
                                  )
                        }
                        workspaceHref={projectHref}
                    />
                </div>

                <div className="mt-5">
                    <UpcomingMeetingsPanel meetings={upcomingMeetings} />
                </div>

                <div className="mt-5">
                    <AnnouncementsPanel announcement={announcement} />
                </div>
            </div>
        </>
    );
}
