import { useForm } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import UserAvatar from '@/components/sdpc/user-avatar';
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
import { batch, suggestions } from '@/routes/teams/members';
import type { RoleOption, Team } from '@/types';

type Row = {
    /** What the Project Manager typed: a username or an email address. */
    username_or_email: string;
    /** The student picked from the suggestions, until the text is edited. */
    user_id: number | null;
    role: string;
};

/** A student offered under the field (TeamMemberController::suggestions). */
type Suggestion = {
    id: number;
    name: string;
    avatarUrl: string | null;
    /** Course and school, to tell two people of the same name apart. */
    detail: string | null;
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

const EMPTY_ROW: Row = { username_or_email: '', user_id: null, role: '' };

/** Characters typed before anything is suggested (LookUpStudents::MINIMUM_QUERY). */
const MINIMUM_QUERY = 2;

const SELECT =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';

/**
 * Add Teammates — the team's one way to invite (spec 2026-12-04; Invite
 * Member was merged into it).
 *
 * Up to three rows, each a "Username or Email" and, optionally, one of the
 * roles still free; a role picked in one row is greyed out in the others. The
 * Project Manager never types anybody's name. Typing suggests existing
 * students, like picking people for a group chat; picking one invites that
 * account. An email nobody has registered is invited too: they get an email
 * with a link to sign up with it. Everybody joins once they accept.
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

    const setRow = (index: number, changes: Partial<Row>) =>
        form.setData(
            'members',
            rows.map((row, at) =>
                at === index ? { ...row, ...changes } : row,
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
                            Invite up to {maxRows}{' '}
                            {maxRows === 1 ? 'person' : 'people'} by their
                            username or school email. A student with an SDPC
                            account accepts the invitation from their dashboard;
                            anyone else gets an email to sign up with that
                            address first.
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
                                        <Label htmlFor={`invitee-${index}`}>
                                            Username or Email
                                        </Label>
                                        <InviteeField
                                            id={`invitee-${index}`}
                                            team={team}
                                            value={row.username_or_email}
                                            onType={(text) =>
                                                setRow(index, {
                                                    username_or_email: text,
                                                    user_id: null,
                                                })
                                            }
                                            onPick={(student) =>
                                                setRow(index, {
                                                    username_or_email:
                                                        student.name,
                                                    user_id: student.id,
                                                })
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[
                                                    `members.${index}.username_or_email`
                                                ] ??
                                                errors[
                                                    `members.${index}.user_id`
                                                ]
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
                                                    setRow(index, {
                                                        role: event.target
                                                            .value,
                                                    })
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
                            Send{' '}
                            {rows.length === 1 ? 'invitation' : 'invitations'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * The "Username or Email" box, with existing students suggested under it.
 *
 * Asks TeamMemberController::suggestions a moment after typing stops. Picking
 * a student fills in their name and remembers their account; typing again
 * forgets it, so what is sent is always what the box shows. Arrow keys move
 * through the list, Enter picks, Escape closes it. An email address is sent
 * as typed, whether or not anybody has registered it.
 */
function InviteeField({
    id,
    team,
    value,
    onType,
    onPick,
}: {
    id: string;
    team: Team;
    value: string;
    onType: (text: string) => void;
    onPick: (student: Suggestion) => void;
}) {
    const [found, setFound] = useState<Suggestion[]>([]);
    const [open, setOpen] = useState(false);
    const [highlighted, setHighlighted] = useState(0);
    /* Only look up what was typed, never the name a pick filled in. */
    const [query, setQuery] = useState('');
    const latest = useRef(0);

    useEffect(() => {
        const typed = query.trim();

        if (typed.length < MINIMUM_QUERY) {
            return;
        }

        const ask = ++latest.current;
        const timer = window.setTimeout(() => {
            fetch(suggestions.url(team.slug, { query: { query: typed } }), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((body: { students: Suggestion[] } | null) => {
                    /* An older answer arriving late never replaces a newer one. */
                    if (ask !== latest.current) {
                        return;
                    }

                    setFound(body?.students ?? []);
                    setHighlighted(0);
                })
                .catch(() => setFound([]));
        }, 250);

        return () => window.clearTimeout(timer);
    }, [query, team.slug]);

    /* A close still waiting from the last blur. */
    const closeTimer = useRef<number | null>(null);

    const keepOpen = () => {
        if (closeTimer.current !== null) {
            window.clearTimeout(closeTimer.current);
            closeTimer.current = null;
        }

        setOpen(true);
    };

    useEffect(
        () => () => {
            if (closeTimer.current !== null) {
                window.clearTimeout(closeTimer.current);
            }
        },
        [],
    );

    const pick = (student: Suggestion) => {
        onPick(student);
        setQuery('');
        setFound([]);
        setOpen(false);
    };

    const showList =
        open && query.trim().length >= MINIMUM_QUERY && found.length > 0;

    return (
        <div className="relative">
            <Input
                id={id}
                value={value}
                autoComplete="off"
                placeholder="Username or name@school.edu.ph"
                role="combobox"
                aria-expanded={showList}
                aria-controls={`${id}-suggestions`}
                aria-autocomplete="list"
                data-test="batch-invite-username-or-email"
                onChange={(event) => {
                    keepOpen();
                    onType(event.target.value);
                    setQuery(event.target.value);

                    if (event.target.value.trim().length < MINIMUM_QUERY) {
                        setFound([]);
                    }
                }}
                onFocus={keepOpen}
                /*
                 * Late enough that a click on a suggestion still lands.
                 * Refocusing or typing cancels it (keepOpen): clicking the
                 * label blurs and refocuses the box, and the list used to
                 * close under whoever started typing straight away.
                 */
                onBlur={() => {
                    closeTimer.current = window.setTimeout(
                        () => setOpen(false),
                        150,
                    );
                }}
                onKeyDown={(event) => {
                    if (!showList) {
                        return;
                    }

                    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                        event.preventDefault();
                        setHighlighted(
                            (at) =>
                                (at +
                                    (event.key === 'ArrowDown' ? 1 : -1) +
                                    found.length) %
                                found.length,
                        );
                    } else if (event.key === 'Enter') {
                        event.preventDefault();
                        pick(found[highlighted]);
                    } else if (event.key === 'Escape') {
                        event.preventDefault();
                        setOpen(false);
                    }
                }}
            />

            {showList && (
                <ul
                    id={`${id}-suggestions`}
                    role="listbox"
                    data-test="batch-invite-suggestions"
                    className="absolute top-full right-0 left-0 z-50 mt-1 max-h-64 overflow-y-auto rounded-md border bg-popover p-1 text-popover-foreground shadow-md"
                >
                    {found.map((student, at) => (
                        <li
                            key={student.id}
                            role="option"
                            aria-selected={at === highlighted}
                            className={
                                'flex cursor-pointer items-center gap-2.5 rounded-sm px-2 py-1.5 text-sm ' +
                                (at === highlighted ? 'bg-accent' : '')
                            }
                            onMouseEnter={() => setHighlighted(at)}
                            onMouseDown={(event) => {
                                /* Keep the box focused until the pick is made. */
                                event.preventDefault();
                                pick(student);
                            }}
                        >
                            <UserAvatar
                                name={student.name}
                                avatarUrl={student.avatarUrl}
                                size={28}
                            />
                            <span className="min-w-0">
                                <span className="block truncate font-medium">
                                    {student.name}
                                </span>
                                {student.detail && (
                                    <span className="block truncate text-xs text-muted-foreground">
                                        {student.detail}
                                    </span>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
