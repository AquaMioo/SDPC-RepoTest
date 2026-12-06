import { Form, Head, router, usePage } from '@inertiajs/react';
import { ChevronDown, Mail, UserPlus, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import type { ComponentProps } from 'react';
import { toast } from 'sonner';
import CancelInvitationModal from '@/components/cancel-invitation-modal';
import DeleteTeamModal from '@/components/delete-team-modal';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import RemoveMemberModal from '@/components/remove-member-modal';
import UserAvatar from '@/components/sdpc/user-avatar';
import BatchInviteDialog from '@/components/teams/batch-invite-dialog';
import TransferManagerDialog from '@/components/teams/transfer-manager-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import TeamsIndex from '@/pages/teams/index';
import { edit, index, update } from '@/routes/teams';
import { update as updateDescription } from '@/routes/teams/description';
import { update as updateMember } from '@/routes/teams/members';
import type {
    RoleOption,
    Team,
    TeamInvitation,
    TeamMember,
    TeamPermissions,
} from '@/types';

/** Said when somebody tries to remove a member while the team is building. */
const ONGOING_PROJECT_WARNING =
    'Your team has an ongoing project, so nobody can be removed from it until the client completes the project. If your representative is unavailable, appeal to the client to replace them from the Team page.';

type Props = {
    team: Team;
    members: TeamMember[];
    invitations: TeamInvitation[];
    permissions: TeamPermissions;
    availableRoles: RoleOption[];
    /** Team roles somebody already holds, or a pending invitation promises. */
    takenRoles: string[];
    /** Only the Project Manager assigns roles, transfers the role and batch-invites. */
    isProjectManager: boolean;
    /** Rows the batch invite may show: three at most, never past the open seats. */
    batchInviteSlots: number;
    /** The Team page, drawn behind this floating window. */
    background: ComponentProps<typeof TeamsIndex>;
};

export default function TeamEdit({
    team,
    members,
    invitations,
    permissions,
    availableRoles,
    takenRoles,
    isProjectManager,
    batchInviteSlots,
    background,
}: Props) {
    const [batchDialogOpen, setBatchDialogOpen] = useState(false);
    const [transferDialogOpen, setTransferDialogOpen] = useState(false);
    /* A student team has a Project Manager; a client's team never does. */
    const isStudentTeam = members.some(
        (member) => member.teamRole === 'project_manager',
    );
    const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
    const [removeMemberDialogOpen, setRemoveMemberDialogOpen] = useState(false);
    const [memberToRemove, setMemberToRemove] = useState<TeamMember | null>(
        null,
    );
    /*
     * Every member may start or join a vote to remove anybody else — the lead
     * included (the team then passes to the remaining member with the highest
     * role). Nobody votes on themselves; they leave instead. Not while the
     * team has an ongoing project: the server refuses, so the button says why.
     */
    const isBuilding = (background.buildingTeamIds ?? []).includes(team.id);
    /*
     * Members this viewer has already voted to remove. A second yes is
     * refused by the server, so the button says so instead of opening the
     * vote again.
     */
    const alreadyVotedOn = new Set(
        (background.removalVotes ?? [])
            .filter(
                (vote) => vote.teamSlug === team.slug && vote.viewerHasVoted,
            )
            .map((vote) => vote.targetId),
    );
    const viewerId = usePage<{ auth?: { user?: { id: number } | null } }>()
        .props.auth?.user?.id;
    const [cancelInvitationDialogOpen, setCancelInvitationDialogOpen] =
        useState(false);
    const [invitationToCancel, setInvitationToCancel] =
        useState<TeamInvitation | null>(null);

    const pageTitle = useMemo(
        () =>
            permissions.canUpdateTeam
                ? `Edit ${team.name}`
                : `View ${team.name}`,
        [permissions.canUpdateTeam, team.name],
    );

    const updateMemberRole = (member: TeamMember, newRole: string | null) => {
        router.visit(updateMember([team.slug, member.id]), {
            data: { role: newRole },
            preserveScroll: true,
        });
    };

    const confirmRemoveMember = (member: TeamMember) => {
        if (isBuilding) {
            toast.warning(ONGOING_PROJECT_WARNING);

            return;
        }

        if (alreadyVotedOn.has(member.id)) {
            toast.info(
                `You already voted to remove ${member.name}. The rest of the team votes on the Team page.`,
            );

            return;
        }

        setMemberToRemove(member);
        setRemoveMemberDialogOpen(true);
    };

    const confirmCancelInvitation = (invitation: TeamInvitation) => {
        setInvitationToCancel(invitation);
        setCancelInvitationDialogOpen(true);
    };

    /*
     * A floating window over the Team page rather than a page of its own
     * (QA 2026-09-19). The address and every redirect to it stay as they
     * were; the controller sends the Team page's own payload as `background`,
     * so what shows behind the window is the real Team page. Closing the
     * window goes back to it.
     */
    return (
        <>
            <TeamsIndex {...background} />

            {/* After the page behind, so this title wins. */}
            <Head title={pageTitle} />

            <Dialog
                open
                onOpenChange={(open) => {
                    if (!open) {
                        router.visit(index(), { preserveScroll: true });
                    }
                }}
            >
                <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-2xl">
                    <DialogTitle className="sr-only">{pageTitle}</DialogTitle>
                    <DialogDescription className="sr-only">
                        Rename the team, and manage its members and invitations.
                    </DialogDescription>

                    <div className="flex flex-col space-y-10 pt-2">
                        <div className="space-y-6">
                            {permissions.canUpdateTeam ? (
                                <>
                                    <Heading
                                        variant="small"
                                        title="Team settings"
                                        description="Update your team name and settings"
                                    />

                                    <Form
                                        {...update.form(team.slug)}
                                        className="space-y-6"
                                    >
                                        {({ errors, processing }) => (
                                            <>
                                                <div className="grid gap-2">
                                                    <Label htmlFor="name">
                                                        {isStudentTeam
                                                            ? 'Group name'
                                                            : 'Team name'}
                                                    </Label>
                                                    <Input
                                                        id="name"
                                                        name="name"
                                                        data-test="team-name-input"
                                                        defaultValue={team.name}
                                                        required
                                                    />
                                                    <InputError
                                                        message={errors.name}
                                                    />
                                                </div>

                                                <div className="flex items-center gap-4">
                                                    <Button
                                                        type="submit"
                                                        data-test="team-save-button"
                                                        disabled={processing}
                                                    >
                                                        Save
                                                    </Button>
                                                </div>
                                            </>
                                        )}
                                    </Form>

                                    {/*
                                     * A Tier I team's Group Description (spec
                                     * 2026-12-06): what clients read on its
                                     * card, written by the Project Manager.
                                     */}
                                    {background.group?.canEditDescription &&
                                        background.group.teamSlug ===
                                            team.slug && (
                                            <Form
                                                {...updateDescription.form(
                                                    team.slug,
                                                )}
                                                options={{
                                                    preserveScroll: true,
                                                }}
                                                className="space-y-6"
                                            >
                                                {({ errors, processing }) => (
                                                    <>
                                                        <div className="grid gap-2">
                                                            <Label htmlFor="description">
                                                                Group
                                                                description
                                                            </Label>
                                                            <textarea
                                                                id="description"
                                                                name="description"
                                                                data-test="team-description-input"
                                                                rows={4}
                                                                maxLength={2000}
                                                                defaultValue={
                                                                    background
                                                                        .group
                                                                        ?.hasOwnDescription
                                                                        ? (background
                                                                              .group
                                                                              .description ??
                                                                          '')
                                                                        : ''
                                                                }
                                                                placeholder="What your team builds, who you build it for, and how you work together."
                                                                className="rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                                            />
                                                            <InputError
                                                                message={
                                                                    errors.description
                                                                }
                                                            />
                                                        </div>

                                                        <Button
                                                            type="submit"
                                                            variant="outline"
                                                            disabled={
                                                                processing
                                                            }
                                                        >
                                                            Save description
                                                        </Button>
                                                    </>
                                                )}
                                            </Form>
                                        )}
                                </>
                            ) : (
                                <>
                                    <Heading
                                        variant="small"
                                        title={team.name}
                                    />
                                </>
                            )}
                        </div>

                        <div className="space-y-6">
                            <div className="flex items-center justify-between">
                                <Heading
                                    variant="small"
                                    title="Team members"
                                    description={
                                        isBuilding
                                            ? 'Your team has an ongoing project, so nobody can leave or be removed until the client completes it.'
                                            : permissions.canCreateInvitation
                                              ? 'Manage who belongs to this team'
                                              : ''
                                    }
                                />

                                {/* The one way to invite: Invite member was
                                    merged into it (spec 2026-12-04). */}
                                <div className="flex flex-wrap justify-end gap-2">
                                    {isProjectManager &&
                                    batchInviteSlots > 0 ? (
                                        <Button
                                            variant="outline"
                                            data-test="batch-invite-button"
                                            onClick={() =>
                                                setBatchDialogOpen(true)
                                            }
                                        >
                                            <UserPlus /> Add teammates
                                        </Button>
                                    ) : null}
                                </div>
                            </div>

                            {isProjectManager && members.length > 1 ? (
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed p-3 text-sm text-muted-foreground">
                                    <span>
                                        You are the Project Manager. You can
                                        hand the role to a teammate.
                                    </span>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        data-test="transfer-manager-button"
                                        onClick={() =>
                                            setTransferDialogOpen(true)
                                        }
                                    >
                                        Transfer Project Manager role
                                    </Button>
                                </div>
                            ) : null}

                            <div className="space-y-3">
                                {members.map((member) => (
                                    <div
                                        key={member.id}
                                        data-test="member-row"
                                        className="flex items-center justify-between rounded-lg border p-4"
                                    >
                                        <div className="flex items-center gap-4">
                                            <UserAvatar
                                                name={member.name}
                                                avatarUrl={member.avatarUrl}
                                                size={40}
                                            />
                                            <div>
                                                <div className="font-medium">
                                                    {member.name}
                                                </div>
                                                <div className="text-sm text-muted-foreground">
                                                    {member.email}
                                                </div>
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-2">
                                            {isStudentTeam ? (
                                                isProjectManager &&
                                                member.teamRole !==
                                                    'project_manager' ? (
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger
                                                            asChild
                                                        >
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                data-test="member-role-trigger"
                                                            >
                                                                {
                                                                    member.teamRoleLabel
                                                                }
                                                                <ChevronDown className="ml-2 h-4 w-4 opacity-50" />
                                                            </Button>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent>
                                                            {availableRoles.map(
                                                                (role) => {
                                                                    /* One holder per role, except the one this member already has. */
                                                                    const taken =
                                                                        takenRoles.includes(
                                                                            role.value,
                                                                        ) &&
                                                                        role.value !==
                                                                            member.teamRole;

                                                                    return (
                                                                        <DropdownMenuItem
                                                                            key={
                                                                                role.value
                                                                            }
                                                                            data-test="member-role-option"
                                                                            disabled={
                                                                                taken
                                                                            }
                                                                            onSelect={() =>
                                                                                updateMemberRole(
                                                                                    member,
                                                                                    role.value,
                                                                                )
                                                                            }
                                                                        >
                                                                            {
                                                                                role.label
                                                                            }
                                                                            {taken
                                                                                ? ' · taken'
                                                                                : ''}
                                                                        </DropdownMenuItem>
                                                                    );
                                                                },
                                                            )}
                                                            <DropdownMenuItem
                                                                data-test="member-role-option"
                                                                onSelect={() =>
                                                                    updateMemberRole(
                                                                        member,
                                                                        null,
                                                                    )
                                                                }
                                                            >
                                                                Unassigned
                                                            </DropdownMenuItem>
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                ) : (
                                                    <Badge variant="secondary">
                                                        {member.teamRoleLabel}
                                                    </Badge>
                                                )
                                            ) : (
                                                <Badge variant="secondary">
                                                    {member.role_label}
                                                </Badge>
                                            )}

                                            {isStudentTeam &&
                                            member.id !== viewerId ? (
                                                <TooltipProvider>
                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                data-test="member-remove-button"
                                                                onClick={() =>
                                                                    confirmRemoveMember(
                                                                        member,
                                                                    )
                                                                }
                                                            >
                                                                <X className="h-4 w-4" />
                                                            </Button>
                                                        </TooltipTrigger>
                                                        <TooltipContent>
                                                            <p>
                                                                {alreadyVotedOn.has(
                                                                    member.id,
                                                                )
                                                                    ? 'You voted to remove'
                                                                    : 'Vote to remove'}
                                                            </p>
                                                        </TooltipContent>
                                                    </Tooltip>
                                                </TooltipProvider>
                                            ) : null}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>

                        {invitations.length > 0 ? (
                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title="Pending invitations"
                                    description="Invitations that haven't been accepted yet"
                                />

                                <div className="space-y-3">
                                    {invitations.map((invitation) => (
                                        <div
                                            key={invitation.code}
                                            data-test="invitation-row"
                                            className="flex items-center justify-between rounded-lg border p-4"
                                        >
                                            <div className="flex items-center gap-4">
                                                <div className="flex h-10 w-10 items-center justify-center rounded-full bg-muted">
                                                    <Mail className="h-5 w-5 text-muted-foreground" />
                                                </div>
                                                <div>
                                                    <div className="font-medium">
                                                        {invitation.email}
                                                    </div>
                                                    <div className="text-sm text-muted-foreground">
                                                        {invitation.role_label}
                                                    </div>
                                                </div>
                                            </div>

                                            {permissions.canCancelInvitation ? (
                                                <TooltipProvider>
                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Button
                                                                variant="ghost"
                                                                size="sm"
                                                                data-test="invitation-cancel-button"
                                                                onClick={() =>
                                                                    confirmCancelInvitation(
                                                                        invitation,
                                                                    )
                                                                }
                                                            >
                                                                <X className="h-4 w-4" />
                                                            </Button>
                                                        </TooltipTrigger>
                                                        <TooltipContent>
                                                            <p>
                                                                Cancel
                                                                invitation
                                                            </p>
                                                        </TooltipContent>
                                                    </Tooltip>
                                                </TooltipProvider>
                                            ) : null}
                                        </div>
                                    ))}
                                </div>
                            </div>
                        ) : null}

                        {permissions.canDeleteTeam && !team.isPersonal ? (
                            <div className="space-y-6">
                                <Heading
                                    variant="small"
                                    title="Delete team"
                                    description="Permanently delete your team"
                                />
                                <div className="space-y-4 rounded-lg border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10">
                                    <div className="relative space-y-0.5 text-red-600 dark:text-red-100">
                                        <p className="font-medium">Warning</p>
                                        <p className="text-sm">
                                            Please proceed with caution, this
                                            cannot be undone.
                                        </p>
                                    </div>
                                    <Button
                                        variant="destructive"
                                        data-test="delete-team-button"
                                        onClick={() =>
                                            setDeleteDialogOpen(true)
                                        }
                                    >
                                        Delete team
                                    </Button>
                                </div>
                            </div>
                        ) : null}
                    </div>

                    {isProjectManager ? (
                        <>
                            <BatchInviteDialog
                                team={team}
                                maxRows={batchInviteSlots}
                                availableRoles={availableRoles}
                                takenRoles={takenRoles}
                                open={batchDialogOpen}
                                onOpenChange={setBatchDialogOpen}
                            />
                            <TransferManagerDialog
                                team={team}
                                members={members.filter(
                                    (member) =>
                                        member.teamRole !== 'project_manager',
                                )}
                                availableRoles={availableRoles}
                                takenRoles={takenRoles}
                                open={transferDialogOpen}
                                onOpenChange={setTransferDialogOpen}
                            />
                        </>
                    ) : null}

                    <RemoveMemberModal
                        team={team}
                        member={memberToRemove}
                        open={removeMemberDialogOpen}
                        onOpenChange={setRemoveMemberDialogOpen}
                    />

                    <CancelInvitationModal
                        team={team}
                        invitation={invitationToCancel}
                        open={cancelInvitationDialogOpen}
                        onOpenChange={setCancelInvitationDialogOpen}
                    />

                    {permissions.canDeleteTeam && !team.isPersonal ? (
                        <DeleteTeamModal
                            team={team}
                            open={deleteDialogOpen}
                            onOpenChange={setDeleteDialogOpen}
                        />
                    ) : null}
                </DialogContent>
            </Dialog>
        </>
    );
}

TeamEdit.layout = (props: { team: { name: string; slug: string } }) => ({
    breadcrumbs: [
        {
            title: 'Teams',
            href: index(),
        },
        {
            title: props.team.name,
            href: edit(props.team.slug),
        },
    ],
});
