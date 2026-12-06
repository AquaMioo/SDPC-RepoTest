import { Head, Link, router, usePage } from '@inertiajs/react';
import { Eye, LogOut, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import CreateTeamModal from '@/components/create-team-modal';
import Heading from '@/components/heading';
import LeaveTeamModal from '@/components/leave-team-modal';
import UserAvatar from '@/components/sdpc/user-avatar';
import {
    ClientRepresentativeAppeals,
    TeamRepresentativePanel,
} from '@/components/teams/representative-appeals';
import type {
    ClientRepresentativeAppeal,
    RepresentativeProject,
} from '@/components/teams/representative-appeals';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { edit, index } from '@/routes/teams';
import {
    destroy as voteToRemove,
    keep as voteToKeep,
} from '@/routes/teams/members';
import type { Team } from '@/types';

/**
 * An open vote to remove somebody from the student's team, built by
 * App\Actions\Teams\VoteToRemoveMember::openVotes. Removal needs every other
 * member's yes; one no closes the vote and the member stays.
 */
type RemovalVote = {
    teamName: string;
    teamSlug: string;
    targetId: number;
    targetName: string;
    targetAvatarUrl: string | null;
    targetIsLeader: boolean;
    openedBy: string | null;
    approvals: number;
    needed: number;
    approvedBy: string[];
    viewerHasVoted: boolean;
    viewerIsTarget: boolean;
    viewerCanVote: boolean;
    /** The team has an ongoing project, so the vote cannot pass until it is completed. */
    teamIsBuilding: boolean;
};

/** A student team the signed-in client is under contract with. */
type CollaboratingTeam = {
    id: number;
    name: string;
    slug: string;
    student: string;
    members: string[];
};

type Props = {
    teams: Team[];
    /**
     * False for a client (their team is the business) and for a student who
     * already leads one (a student leads one group).
     */
    canCreateTeam?: boolean;
    /** Why the button is absent, shown in its place. */
    createBlockedBecause?: string | null;
    collaboratingTeams?: CollaboratingTeam[];
    /** How a student is on their one team. Null for a client. */
    membership?: {
        kind: 'created' | 'joined';
        team: string;
        lead: string | null;
        memberCount: number;
    } | null;
    /** Teams on a client's build: nobody leaves until the client completes it. */
    buildingTeamIds?: number[];
    /** Open votes to remove a member of the student's team. */
    removalVotes?: RemovalVote[];
    /** The student team's ongoing projects and who represents the team on each. */
    representativeProjects?: RepresentativeProject[];
    /** For a client: student teams' appeals to replace their representative. */
    representativeAppeals?: ClientRepresentativeAppeal[];
    /**
     * The student's Tier I group (spec 2026-12-06): Group Name, Group
     * Description and every member's skills combined. Null for a client.
     */
    group?: {
        teamSlug: string;
        name: string;
        description: string | null;
        hasOwnDescription: boolean;
        skills: string[];
        memberCount: number;
        canEditDescription: boolean;
    } | null;
};

export default function TeamsIndex({
    teams,
    canCreateTeam = true,
    createBlockedBecause = null,
    collaboratingTeams = [],
    membership = null,
    buildingTeamIds = [],
    removalVotes = [],
    representativeProjects = [],
    representativeAppeals = [],
    group = null,
}: Props) {
    /*
     * A client administers no team. Theirs is the business they registered
     * as — it holds only them and owns the postings — so renaming it,
     * inviting into it and deleting it are all closed to them by
     * HasTeams::hasTeamPermission(). The row's pencil offered an edit the
     * server would refuse, and the page behind it had nothing on it for a
     * client to read, so the whole action is dropped rather than softened
     * to an eye. Read from the shared auth props, the way SettingsShell
     * picks its chrome.
     */
    const role = usePage<{ auth?: { role?: string | null } }>().props.auth
        ?.role;
    const isClient = role === 'client';

    const currentTeam = teams.find((team) => team.isCurrent) ?? teams[0];

    const [leaveTeamDialogOpen, setLeaveTeamDialogOpen] = useState(false);
    const [teamLeaving, setTeamLeaving] = useState<Team | null>(null);

    const openLeaveTeamDialog = (team: Team) => {
        setTeamLeaving(team);
        setLeaveTeamDialogOpen(true);
    };

    return (
        <>
            <Head title="Teams" />

            <h1 className="sr-only">Teams</h1>

            {/*
             * Its own gutter. This page used to sit inside SettingsLayout,
             * which supplied the shell; it is reached from the header now, so
             * it carries one itself or renders flush against the window edge.
             * Same clamp formula as every other screen — see .ai/rules/pages.md.
             */}
            <div
                className="page-shell flex flex-col space-y-6"
                style={{
                    maxWidth: 'clamp(1320px, 100vw - 320px, 1600px)',
                    paddingTop: 30,
                    paddingBottom: 72,
                }}
            >
                <div className="flex items-center justify-between">
                    <Heading
                        variant="small"
                        title="Team"
                        description="Your team and who is in it"
                    />

                    {canCreateTeam ? (
                        <CreateTeamModal>
                            <Button data-test="teams-new-team-button">
                                <Plus /> New team
                            </Button>
                        </CreateTeamModal>
                    ) : (
                        /*
                         * Says why instead of leaving a gap. The rule is
                         * enforced server-side either way; without this the
                         * page just quietly lacked a button somebody had seen
                         * there a moment ago.
                         */
                        createBlockedBecause && (
                            <p className="max-w-xs text-right text-sm text-muted-foreground">
                                {createBlockedBecause}
                            </p>
                        )
                    )}
                </div>

                {membership && (
                    <div
                        data-test="team-membership-status"
                        className="rounded-lg border p-4"
                    >
                        <p className="font-medium">
                            {membership.kind === 'joined'
                                ? "You've joined the team"
                                : "You've created the team"}
                        </p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {membership.kind === 'joined'
                                ? `You're on ${membership.team}${membership.lead ? `, led by ${membership.lead}` : ''}. Your old team was removed when you joined, since you can only be on one team at a time.`
                                : membership.memberCount > 1
                                  ? `You lead ${membership.team}, and ${membership.memberCount - 1} ${membership.memberCount - 1 === 1 ? 'person has' : 'people have'} joined you. You can't join another team while you lead this one.`
                                  : `${membership.team} is yours. Invite others to join you, or accept an invite to someone else's team. If you do, it replaces this one.`}
                        </p>
                    </div>
                )}

                {/*
                 * Every Tier I student is a team, alone or with others (spec
                 * 2026-12-06): what clients see of it, under its Group Name.
                 * The Project Manager writes the Group Description in the team
                 * window; each member's own skills make up the Group Skills.
                 */}
                {group && (
                    <div
                        data-test="team-group"
                        className="flex flex-col gap-3 rounded-lg border p-4"
                    >
                        <div>
                            <p className="font-medium">{group.name}</p>
                            <p className="text-sm text-muted-foreground">
                                What clients see when they find your team.
                            </p>
                        </div>
                        <div className="flex flex-col gap-1">
                            <span className="text-xs tracking-wide text-muted-foreground uppercase">
                                Group Description
                            </span>
                            <p className="text-sm">
                                {group.description ??
                                    (group.canEditDescription
                                        ? 'Not written yet. Open your team to write one.'
                                        : 'Your Project Manager has not written one yet.')}
                            </p>
                        </div>
                        <div className="flex flex-col gap-1">
                            <span className="text-xs tracking-wide text-muted-foreground uppercase">
                                Group Skills
                            </span>
                            {group.skills.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No skills listed yet.
                                </p>
                            ) : (
                                <div className="flex flex-wrap gap-1.5">
                                    {group.skills.map((skill) => (
                                        <Badge key={skill} variant="secondary">
                                            {skill}
                                        </Badge>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/*
                 * Votes to remove a teammate, on the page itself rather than
                 * only inside the team window, so every member finds them.
                 * The bell's vote notification links to this anchor. A start
                 * is "Vote to remove" beside a member in the team window.
                 */}
                {removalVotes.length > 0 && (
                    <div
                        id="team-votes"
                        data-test="team-removal-votes"
                        className="scroll-mt-24 space-y-3"
                    >
                        <Heading
                            variant="small"
                            title="Votes to remove a member"
                            description="A member leaves once everyone else on the team agrees. One rejection closes the vote and they stay."
                        />

                        {removalVotes.map((vote) => (
                            <RemovalVoteCard
                                key={`${vote.teamSlug}-${vote.targetId}`}
                                vote={vote}
                            />
                        ))}
                    </div>
                )}

                {/*
                 * Who represents the team on each ongoing project, and the
                 * appeal to the client when that person is no longer
                 * available (spec 2026-12-02). The bell's appeal notices link
                 * to this anchor.
                 */}
                {!isClient && currentTeam && (
                    <TeamRepresentativePanel
                        teamSlug={currentTeam.slug}
                        projects={representativeProjects}
                    />
                )}

                {isClient && (
                    <ClientRepresentativeAppeals
                        appeals={representativeAppeals}
                    />
                )}

                <div className="space-y-3">
                    {teams.map((team) => {
                        /*
                         * Anyone may leave, the lead included once somebody
                         * else is on the team: it passes to the remaining
                         * member with the highest role, else the first
                         * invited (PassTeamLeadership). Never while the team
                         * has an ongoing project. A student who leaves is
                         * given a team of their own again.
                         */
                        const isBuilding = buildingTeamIds.includes(team.id);
                        const canLeaveTeam =
                            !isClient &&
                            !isBuilding &&
                            (team.role !== 'owner' ||
                                (team.memberCount ?? 1) > 1);

                        /*
                         * Neither action belongs on a client's row: the team
                         * page behind both is empty for them, and the pencil
                         * offered an edit hasTeamPermission() refuses.
                         */
                        const canViewTeam = !isClient && team.role === 'member';
                        const canEditTeam = !isClient && team.role !== 'member';

                        return (
                            <div
                                key={team.id}
                                data-test="team-row"
                                className="flex items-center justify-between gap-4 rounded-lg border p-4"
                            >
                                <div className="flex items-center gap-4">
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <span className="font-medium">
                                                {team.name}
                                            </span>
                                            {/*
                                             * How many people are in it, not
                                             * where it came from. "Personal"
                                             * read as a category and stopped
                                             * being true the moment somebody
                                             * was invited in.
                                             */}
                                            {typeof team.memberCount ===
                                            'number' ? (
                                                <Badge variant="secondary">
                                                    {team.memberCount === 1
                                                        ? 'Just you'
                                                        : `${team.memberCount} members`}
                                                </Badge>
                                            ) : null}
                                        </div>
                                        <span className="text-sm text-muted-foreground">
                                            {team.roleLabel}
                                            {isBuilding &&
                                                (team.role !== 'owner' ||
                                                    (team.memberCount ?? 1) >
                                                        1) &&
                                                ' · Ongoing project — nobody can leave or be removed until the client completes it'}
                                        </span>
                                    </div>
                                </div>

                                {/*
                                 * Nothing to offer a client here: they cannot
                                 * leave their own team and they cannot edit
                                 * it. The cluster is left out entirely so the
                                 * row does not carry a gap where the buttons
                                 * used to be.
                                 */}
                                {canLeaveTeam || canViewTeam || canEditTeam ? (
                                    <TooltipProvider>
                                        <div className="flex items-center gap-2">
                                            {canLeaveTeam ? (
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            data-test="team-leave-button"
                                                            onClick={() =>
                                                                openLeaveTeamDialog(
                                                                    team,
                                                                )
                                                            }
                                                        >
                                                            <LogOut className="h-4 w-4" />
                                                        </Button>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        <p>Leave team</p>
                                                    </TooltipContent>
                                                </Tooltip>
                                            ) : null}

                                            {canViewTeam ? (
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            data-test="team-view-button"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={edit(
                                                                    team.slug,
                                                                )}
                                                            >
                                                                <Eye className="h-4 w-4" />
                                                            </Link>
                                                        </Button>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        <p>View team</p>
                                                    </TooltipContent>
                                                </Tooltip>
                                            ) : canEditTeam ? (
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            data-test="team-edit-button"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={edit(
                                                                    team.slug,
                                                                )}
                                                            >
                                                                <Pencil className="h-4 w-4" />
                                                            </Link>
                                                        </Button>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        <p>Edit team</p>
                                                    </TooltipContent>
                                                </Tooltip>
                                            ) : null}
                                        </div>
                                    </TooltipProvider>
                                ) : null}
                            </div>
                        );
                    })}

                    {teams.length === 0 ? (
                        <p className="py-8 text-center text-muted-foreground">
                            You don't belong to any teams yet.
                        </p>
                    ) : null}
                </div>

                {/*
                 * The other side of the work. Read-only on purpose: this is
                 * somebody else's team, shown because a signed agreement makes
                 * the client entitled to know who is building for them — not
                 * because they have any say over it.
                 */}
                {collaboratingTeams.length > 0 ? (
                    <div className="space-y-3">
                        <Heading
                            variant="small"
                            title="Working with you"
                            description="The student teams building your projects"
                        />

                        {collaboratingTeams.map((team) => (
                            <div
                                key={team.id}
                                data-test="collaborating-team-row"
                                className="rounded-lg border p-4"
                            >
                                <div className="flex items-center gap-2">
                                    <span className="font-medium">
                                        {team.name}
                                    </span>
                                    <Badge variant="secondary">
                                        Under contract
                                    </Badge>
                                </div>

                                <span className="text-sm text-muted-foreground">
                                    {team.student}
                                </span>

                                {team.members.length > 0 ? (
                                    <div className="mt-2 text-sm text-muted-foreground">
                                        {team.members.join(' · ')}
                                    </div>
                                ) : null}
                            </div>
                        ))}
                    </div>
                ) : null}
            </div>

            <LeaveTeamModal
                team={teamLeaving}
                open={leaveTeamDialogOpen}
                onOpenChange={setLeaveTeamDialogOpen}
            />
        </>
    );
}

TeamsIndex.layout = {
    breadcrumbs: [
        {
            title: 'Teams',
            href: index(),
        },
    ],
};

/**
 * One open vote: who it is about, how far it has got, and the viewer's say.
 */
function RemovalVoteCard({ vote }: { vote: RemovalVote }) {
    const [processing, setProcessing] = useState(false);

    const cast = (approve: boolean) => {
        const target = [vote.teamSlug, vote.targetId] as [string, number];

        router.visit(approve ? voteToRemove(target) : voteToKeep(target), {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <div
            data-test="removal-vote"
            className="flex flex-wrap items-center justify-between gap-4 rounded-lg border p-4"
        >
            <div className="flex min-w-0 items-center gap-3">
                <UserAvatar
                    name={vote.targetName}
                    avatarUrl={vote.targetAvatarUrl}
                    size={36}
                />
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">
                            Remove {vote.targetName} from {vote.teamName}?
                        </span>
                        {vote.targetIsLeader && (
                            <Badge variant="secondary">Team lead</Badge>
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {vote.approvals} of {vote.needed}{' '}
                        {vote.needed === 1 ? 'member agrees' : 'members agree'}
                        {vote.openedBy ? ` · started by ${vote.openedBy}` : ''}
                        {vote.targetIsLeader
                            ? ' · if it passes, the remaining member with the highest role leads the team'
                            : ''}
                        {vote.teamIsBuilding
                            ? ' · the team has an ongoing project, so nobody can be removed until the client completes it'
                            : ''}
                    </p>
                </div>
            </div>

            {vote.viewerIsTarget ? (
                <span className="text-sm text-muted-foreground">
                    Your teammates are voting on this.
                </span>
            ) : !vote.viewerCanVote ? (
                <Badge variant="outline" data-test="removal-vote-cast">
                    You voted to remove
                </Badge>
            ) : (
                <div className="flex gap-2">
                    <Button
                        variant="secondary"
                        size="sm"
                        disabled={processing}
                        data-test="removal-vote-reject"
                        onClick={() => cast(false)}
                    >
                        Reject
                    </Button>
                    {/*
                     * A yes cannot pass while the team has an ongoing project
                     * (VoteToRemoveMember refuses it), so it is not offered;
                     * a no still closes the vote.
                     */}
                    {!vote.teamIsBuilding && (
                        <Button
                            variant="destructive"
                            size="sm"
                            disabled={processing}
                            data-test="removal-vote-approve"
                            onClick={() => cast(true)}
                        >
                            Approve removal
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}
