import { useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { transfer } from '@/routes/teams/manager';
import type { RoleOption, Team, TeamMember } from '@/types';

type Props = {
    team: Team;
    /** Everyone else on the team: who the role can go to. */
    members: TeamMember[];
    availableRoles: RoleOption[];
    takenRoles: string[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

const SELECT =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

/**
 * Hand the Project Manager role to another member, confirmed first.
 *
 * Giving it away gives away the Project Manager's controls — renaming the
 * team, assigning roles, inviting and removing — so the dialog says so before
 * the button is pressed. The outgoing Project Manager swaps roles with the new
 * one by default, or picks a free role, or takes none
 * (App\Actions\Teams\TransferProjectManager, which runs it in one transaction).
 */
export default function TransferManagerDialog({
    team,
    members,
    availableRoles,
    takenRoles,
    open,
    onOpenChange,
}: Props) {
    const form = useForm<{ user_id: string; former_role: string }>({
        user_id: members[0] ? String(members[0].id) : '',
        former_role: '',
    });

    const target = members.find(
        (member) => String(member.id) === form.data.user_id,
    );

    /* Roles still free once the new Project Manager's current one is counted as theirs. */
    const freeRoles = availableRoles.filter(
        (role) =>
            !takenRoles.includes(role.value) || role.value === target?.teamRole,
    );

    const submit = () =>
        form.transform((data) => ({
            user_id: Number(data.user_id),
            former_role: data.former_role === '' ? null : data.former_role,
        }));

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                onOpenChange(next);

                if (!next) {
                    form.reset();
                    form.clearErrors();
                }
            }}
        >
            <DialogContent data-test="transfer-manager-dialog">
                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        submit();
                        form.post(transfer.url(team.slug), {
                            preserveScroll: true,
                            onSuccess: () => onOpenChange(false),
                        });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>
                            Transfer the Project Manager role
                        </DialogTitle>
                        <DialogDescription>
                            The new Project Manager takes over renaming the
                            team, assigning roles and adding or removing
                            members. You keep working on every project as a
                            member, and signed agreements are not affected.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="transfer-to">
                                New Project Manager
                            </Label>
                            <select
                                id="transfer-to"
                                className={SELECT}
                                value={form.data.user_id}
                                onChange={(event) =>
                                    form.setData('user_id', event.target.value)
                                }
                                data-test="transfer-to"
                            >
                                {members.map((member) => (
                                    <option key={member.id} value={member.id}>
                                        {member.name} ·{' '}
                                        {member.teamRoleLabel ?? 'Unassigned'}
                                    </option>
                                ))}
                            </select>
                            <InputError message={form.errors.user_id} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="former-role">
                                Your role afterwards
                            </Label>
                            <select
                                id="former-role"
                                className={SELECT}
                                value={form.data.former_role}
                                onChange={(event) =>
                                    form.setData(
                                        'former_role',
                                        event.target.value,
                                    )
                                }
                                data-test="transfer-former-role"
                            >
                                <option value="">
                                    {target?.teamRole
                                        ? `Swap: take ${target.teamRoleLabel}`
                                        : 'Swap: no role, like them'}
                                </option>
                                {freeRoles.map((role) => (
                                    <option key={role.value} value={role.value}>
                                        {role.label}
                                    </option>
                                ))}
                                <option value="none">Unassigned</option>
                            </select>
                            <InputError message={form.errors.former_role} />
                        </div>
                    </div>

                    <DialogFooter className="gap-3">
                        <DialogClose asChild>
                            <Button variant="secondary" type="button">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing || target === undefined}
                            data-test="transfer-confirm"
                        >
                            Transfer the role
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
