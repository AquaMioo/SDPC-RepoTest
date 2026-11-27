import { useForm } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { batch } from '@/routes/teams/members';
import type { RoleOption, Team } from '@/types';

type Row = {
    first_name: string;
    last_name: string;
    email: string;
    role: string;
};

type Props = {
    team: Team;
    /** Rows allowed: three at most, never past the team's open seats. */
    maxRows: number;
    availableRoles: RoleOption[];
    takenRoles: string[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

const EMPTY_ROW: Row = { first_name: '', last_name: '', email: '', role: '' };

const SELECT =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

/**
 * Multi-Row Batch Team Invite — the Project Manager adds up to three
 * teammates in one go.
 *
 * Each row is a first and last name, a school email (the same rules student
 * registration uses) and, optionally, one of the roles still free; a role
 * picked in one row is greyed out in the others. Nothing is saved unless
 * every row passes, and each error lands under the row it belongs to
 * (members.0.email, ...). A school email with no account becomes a student
 * account that signs in with a school email code; an existing student joins
 * as if they had accepted an invitation.
 */
export default function BatchInviteDialog({
    team,
    maxRows,
    availableRoles,
    takenRoles,
    open,
    onOpenChange,
}: Props) {
    const form = useForm<{ members: Row[] }>({ members: [{ ...EMPTY_ROW }] });
    const rows = form.data.members;
    const errors = form.errors as Record<string, string | undefined>;

    const setRow = (index: number, key: keyof Row, value: string) =>
        form.setData(
            'members',
            rows.map((row, at) =>
                at === index ? { ...row, [key]: value } : row,
            ),
        );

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
            <DialogContent
                className="max-h-[85vh] overflow-y-auto sm:max-w-2xl"
                data-test="batch-invite-dialog"
            >
                <form
                    className="space-y-6"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(batch.url(team.slug), {
                            preserveScroll: true,
                            onSuccess: () => {
                                form.reset();
                                onOpenChange(false);
                            },
                        });
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>Add teammates</DialogTitle>
                        <DialogDescription>
                            Add up to {maxRows}{' '}
                            {maxRows === 1 ? 'person' : 'people'} by their
                            school email. Anyone without an SDPC account gets
                            one and signs in with a school email code; we email
                            everyone you add.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4">
                        {rows.map((row, index) => {
                            const pickedElsewhere = rows
                                .filter((_, at) => at !== index)
                                .map((other) => other.role);

                            return (
                                <div
                                    key={index}
                                    className="grid gap-3 rounded-lg border p-3 sm:grid-cols-2"
                                    data-test="batch-invite-row"
                                >
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`first-name-${index}`}>
                                            First name
                                        </Label>
                                        <Input
                                            id={`first-name-${index}`}
                                            value={row.first_name}
                                            onChange={(event) =>
                                                setRow(
                                                    index,
                                                    'first_name',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[
                                                    `members.${index}.first_name`
                                                ]
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`last-name-${index}`}>
                                            Last name
                                        </Label>
                                        <Input
                                            id={`last-name-${index}`}
                                            value={row.last_name}
                                            onChange={(event) =>
                                                setRow(
                                                    index,
                                                    'last_name',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[
                                                    `members.${index}.last_name`
                                                ]
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`email-${index}`}>
                                            School email
                                        </Label>
                                        <Input
                                            id={`email-${index}`}
                                            type="email"
                                            placeholder="name@school.edu.ph"
                                            value={row.email}
                                            onChange={(event) =>
                                                setRow(
                                                    index,
                                                    'email',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[`members.${index}.email`]
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor={`role-${index}`}>
                                            Role
                                        </Label>
                                        <div className="flex gap-2">
                                            <select
                                                id={`role-${index}`}
                                                className={SELECT}
                                                value={row.role}
                                                onChange={(event) =>
                                                    setRow(
                                                        index,
                                                        'role',
                                                        event.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    Assign later
                                                </option>
                                                {availableRoles.map((role) => {
                                                    const taken =
                                                        takenRoles.includes(
                                                            role.value,
                                                        ) ||
                                                        pickedElsewhere.includes(
                                                            role.value,
                                                        );

                                                    return (
                                                        <option
                                                            key={role.value}
                                                            value={role.value}
                                                            disabled={taken}
                                                        >
                                                            {role.label}
                                                            {taken
                                                                ? ' · taken'
                                                                : ''}
                                                        </option>
                                                    );
                                                })}
                                            </select>
                                            {rows.length > 1 && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    aria-label="Remove this row"
                                                    onClick={() =>
                                                        form.setData(
                                                            'members',
                                                            rows.filter(
                                                                (_, at) =>
                                                                    at !==
                                                                    index,
                                                            ),
                                                        )
                                                    }
                                                >
                                                    <X className="h-4 w-4" />
                                                </Button>
                                            )}
                                        </div>
                                        <InputError
                                            message={
                                                errors[`members.${index}.role`]
                                            }
                                        />
                                    </div>
                                </div>
                            );
                        })}

                        <InputError message={errors.members} />

                        {rows.length < maxRows && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-test="batch-invite-add-row"
                                onClick={() =>
                                    form.setData('members', [
                                        ...rows,
                                        { ...EMPTY_ROW },
                                    ])
                                }
                            >
                                <Plus className="h-4 w-4" /> Add another row
                            </Button>
                        )}
                    </div>

                    <DialogFooter className="gap-3">
                        <DialogClose asChild>
                            <Button variant="secondary" type="button">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            data-test="batch-invite-submit"
                        >
                            Add {rows.length === 1 ? 'teammate' : 'teammates'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
