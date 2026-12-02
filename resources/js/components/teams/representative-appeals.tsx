import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import { approve, reject } from '@/routes/representative-appeals';
import { store as fileAppeal } from '@/routes/teams/representative-appeals';

/**
 * One appeal to replace a team's representative, as both sides read it
 * (App\Actions\Teams\PresentRepresentativeAppeals::present).
 */
export type RepresentativeAppealRow = {
    id: number;
    status: 'pending' | 'granted' | 'denied';
    statusLabel: string;
    reason: string;
    representativeName: string;
    submittedBy: string;
    submittedOn: string | null;
    decidedOn: string | null;
    decidedBy: string | null;
    replacementName: string | null;
    /** Which MoA rule applied once granted: redrawn before signing, or kept after. */
    scenario: 'before_signing' | 'after_signing' | null;
};

/** Who takes over if the client approves now, by the representative hierarchy. */
type Candidate = { name: string; role: string } | null;

/** One of the student team's ongoing projects (forStudentTeam). */
export type RepresentativeProject = {
    agreementId: number;
    reference: string;
    projectTitle: string;
    business: string;
    isSigned: boolean;
    representativeName: string;
    /** The original signer, when a replacement represents the team on a signed MoA. */
    signedByName: string | null;
    viewerIsRepresentative: boolean;
    canAppeal: boolean;
    appealBlockedBecause: string | null;
    candidate: Candidate;
    appeals: RepresentativeAppealRow[];
};

/** An appeal made to the client's business (forClient). */
export type ClientRepresentativeAppeal = RepresentativeAppealRow & {
    teamName: string;
    projectTitle: string;
    reference: string;
    isSigned: boolean;
    candidate: Candidate;
    canDecide: boolean;
};

const STATUS_VARIANT: Record<
    RepresentativeAppealRow['status'],
    'secondary' | 'default' | 'outline'
> = {
    pending: 'secondary',
    granted: 'default',
    denied: 'outline',
};

const TEXTAREA =
    'min-h-28 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';

/** What approving does to the MoA, in the words the spec uses for each case. */
function scenarioLine(isSigned: boolean, name: string): string {
    return isSigned
        ? `The MoA is already signed, so it keeps the original representative's signature. ${name} handles future addenda and extensions.`
        : `The MoA is not signed yet, so it will name ${name} as the student representative, and ${name} signs it.`;
}

/** The appeal's longest reason (RepresentativeAppeal::MAX_REASON) and shortest (FileRepresentativeAppealRequest). */
const MAX_REASON = 2000;
const MIN_REASON = 10;

/** What a remaining member is told the appeal is for and what follows it. */
const APPEAL_STEPS = [
    'Your appeal and your reason go to the client, who is notified in their bell.',
    'If the client approves, the remaining member with the highest role becomes the team representative.',
    'If the client rejects it, the representative stays as they are. You can send a new appeal later.',
];

/**
 * The student's side: who represents the team on each ongoing project, the
 * appeal to replace them, and every appeal's status. Remaining members file;
 * nothing changes until the client approves.
 *
 * Laid out as a card per project (spec 2026-12-03): the project's details,
 * then the request button with what it does, then the appeal history. The
 * workflow behind it is unchanged.
 */
export function TeamRepresentativePanel({
    teamSlug,
    projects,
}: {
    teamSlug: string;
    projects: RepresentativeProject[];
}) {
    const [appealing, setAppealing] = useState<RepresentativeProject | null>(
        null,
    );

    if (projects.length === 0) {
        return null;
    }

    return (
        <div
            id="representative-appeals"
            data-test="team-representative-panel"
            className="scroll-mt-24 space-y-4"
        >
            <Heading
                variant="small"
                title="Team representative"
                description="The team member who signs and speaks for your team on each ongoing project."
            />

            {/* What an appeal is for, before anybody reaches for the button. */}
            <div
                data-test="representative-appeal-explainer"
                className="rounded-lg border border-dashed p-4 text-sm"
            >
                <p className="font-medium">
                    When can you request a new representative?
                </p>
                <p className="mt-1 text-muted-foreground">
                    If your representative left the team or is no longer
                    available, any remaining member can ask the client to
                    replace them. Nobody can be removed from a team during an
                    ongoing project, so this appeal is the way to change who
                    represents you.
                </p>
                <ol className="mt-3 grid gap-1.5 text-muted-foreground">
                    {APPEAL_STEPS.map((step, index) => (
                        <li key={step} className="flex gap-2">
                            <span className="flex size-5 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-medium text-foreground">
                                {index + 1}
                            </span>
                            <span>{step}</span>
                        </li>
                    ))}
                </ol>
            </div>

            {projects.map((project) => (
                <div
                    key={project.agreementId}
                    data-test="representative-project"
                    className="rounded-lg border"
                >
                    <div className="flex flex-wrap items-start justify-between gap-3 border-b p-4">
                        <div className="min-w-0">
                            <p className="text-xs tracking-wide text-muted-foreground uppercase">
                                Ongoing project
                            </p>
                            <p className="mt-0.5 font-medium">
                                {project.projectTitle}
                            </p>
                        </div>
                        <Badge variant="secondary">
                            {project.isSigned
                                ? 'MoA signed'
                                : 'MoA not signed yet'}
                        </Badge>
                    </div>

                    <dl className="grid gap-x-6 gap-y-3 p-4 text-sm sm:grid-cols-3">
                        <div>
                            <dt className="text-muted-foreground">Client</dt>
                            <dd className="mt-0.5 font-medium">
                                {project.business}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                MoA reference
                            </dt>
                            <dd className="mt-0.5 font-medium">
                                {project.reference}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                Current representative
                            </dt>
                            <dd className="mt-0.5 font-medium">
                                {project.representativeName}
                                {project.viewerIsRepresentative ? ' (you)' : ''}
                            </dd>
                            {project.signedByName && (
                                <dd className="text-xs text-muted-foreground">
                                    The MoA was signed by {project.signedByName}
                                </dd>
                            )}
                        </div>
                    </dl>

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t bg-muted/30 p-4">
                        {project.canAppeal ? (
                            <>
                                <p className="max-w-xl text-sm text-muted-foreground">
                                    {project.representativeName} no longer
                                    available? Ask {project.business} to replace
                                    them.
                                </p>
                                <Button
                                    size="sm"
                                    data-test="representative-appeal-open"
                                    onClick={() => setAppealing(project)}
                                >
                                    Request a new representative
                                </Button>
                            </>
                        ) : (
                            <p
                                data-test="representative-appeal-blocked"
                                className="text-sm text-muted-foreground"
                            >
                                {project.viewerIsRepresentative
                                    ? 'You represent the team on this project. A remaining member can request a new representative if you become unavailable.'
                                    : (project.appealBlockedBecause ??
                                      'A new representative cannot be requested for this project right now.')}
                            </p>
                        )}
                    </div>

                    {project.appeals.length > 0 && (
                        <div className="space-y-2 border-t p-4">
                            <p className="text-sm font-medium">
                                Appeal history
                            </p>
                            {project.appeals.map((appeal) => (
                                <AppealLine key={appeal.id} appeal={appeal} />
                            ))}
                        </div>
                    )}
                </div>
            ))}

            <AppealDialog
                teamSlug={teamSlug}
                project={appealing}
                onClose={() => setAppealing(null)}
            />
        </div>
    );
}

/** One filed appeal and where it stands, under the project it is about. */
function AppealLine({ appeal }: { appeal: RepresentativeAppealRow }) {
    return (
        <div
            data-test="representative-appeal"
            className="rounded-md border bg-background p-3 text-sm"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="text-muted-foreground">
                    {appeal.submittedBy} asked to replace{' '}
                    <span className="font-medium text-foreground">
                        {appeal.representativeName}
                    </span>
                    {appeal.submittedOn ? ` on ${appeal.submittedOn}` : ''}
                </span>
                <Badge variant={STATUS_VARIANT[appeal.status]}>
                    {appeal.statusLabel}
                </Badge>
            </div>
            <blockquote className="mt-2 border-l-2 pl-3 text-foreground/90">
                {appeal.reason}
            </blockquote>
            {appeal.status === 'pending' && (
                <p className="mt-2 text-muted-foreground">
                    Waiting for the client to approve or reject it. Nothing
                    changes until they do.
                </p>
            )}
            {appeal.status === 'granted' && appeal.replacementName && (
                <p className="mt-2 text-muted-foreground">
                    Approved
                    {appeal.decidedOn ? ` on ${appeal.decidedOn}` : ''}.{' '}
                    {appeal.replacementName} represents the team now
                    {appeal.scenario === 'after_signing'
                        ? '; the signed MoA keeps the original signature.'
                        : '; the MoA names them as the student representative.'}
                </p>
            )}
            {appeal.status === 'denied' && (
                <p className="mt-2 text-muted-foreground">
                    The client rejected it
                    {appeal.decidedOn ? ` on ${appeal.decidedOn}` : ''}. The
                    representative stays as they are.
                </p>
            )}
        </div>
    );
}

/** The appeal itself: who is replaced, who takes over, and the reason. */
function AppealDialog({
    teamSlug,
    project,
    onClose,
}: {
    teamSlug: string;
    project: RepresentativeProject | null;
    onClose: () => void;
}) {
    const form = useForm<{ agreement_id: number; reason: string }>({
        agreement_id: 0,
        reason: '',
    });

    const reasonLength = form.data.reason.trim().length;

    return (
        <Dialog
            open={project !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                    form.reset();
                    form.clearErrors();
                }
            }}
        >
            <DialogContent
                data-test="representative-appeal-dialog"
                className="sm:max-w-lg"
            >
                {project && (
                    <form
                        className="space-y-5"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.transform((data) => ({
                                ...data,
                                agreement_id: project.agreementId,
                            }));
                            form.post(fileAppeal.url(teamSlug), {
                                preserveScroll: true,
                                onSuccess: () => {
                                    onClose();
                                    form.reset();
                                },
                            });
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>
                                Request a new representative
                            </DialogTitle>
                            <DialogDescription>
                                For {project.projectTitle}. Your appeal goes to{' '}
                                {project.business}; nothing changes until they
                                approve it.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-3 text-sm sm:grid-cols-2">
                            <div className="rounded-md border p-3">
                                <p className="text-xs tracking-wide text-muted-foreground uppercase">
                                    Being replaced
                                </p>
                                <p className="mt-1 font-medium">
                                    {project.representativeName}
                                </p>
                                <p className="text-muted-foreground">
                                    Current representative
                                </p>
                            </div>
                            <div className="rounded-md border p-3">
                                <p className="text-xs tracking-wide text-muted-foreground uppercase">
                                    Takes over if approved
                                </p>
                                <p className="mt-1 font-medium">
                                    {project.candidate?.name ?? '—'}
                                </p>
                                <p className="text-muted-foreground">
                                    {project.candidate?.role ??
                                        'Decided when the client approves'}
                                </p>
                            </div>
                        </div>

                        {project.candidate && (
                            <p className="rounded-md bg-muted/40 p-3 text-sm text-muted-foreground">
                                The replacement is the remaining member with the
                                highest role: Project Manager, Programmer
                                Specialist, Quality Assurance, then System
                                Analyst.{' '}
                                {scenarioLine(
                                    project.isSigned,
                                    project.candidate.name,
                                )}
                            </p>
                        )}

                        <div className="grid gap-2">
                            <Label htmlFor="representative-appeal-reason">
                                Why does the representative need to be replaced?
                            </Label>
                            <textarea
                                id="representative-appeal-reason"
                                className={TEXTAREA}
                                maxLength={MAX_REASON}
                                value={form.data.reason}
                                onChange={(event) =>
                                    form.setData('reason', event.target.value)
                                }
                                placeholder="For example: they left the course and have not answered the team or the client for three weeks."
                                data-test="representative-appeal-reason"
                            />
                            <div className="flex items-start justify-between gap-3 text-xs text-muted-foreground">
                                <span>
                                    The client reads this when deciding. At
                                    least {MIN_REASON} characters.
                                </span>
                                <span className="shrink-0 tabular-nums">
                                    {form.data.reason.length}/{MAX_REASON}
                                </span>
                            </div>
                            <InputError
                                message={
                                    form.errors.reason ??
                                    form.errors.agreement_id
                                }
                            />
                        </div>

                        {/* Nested in the form: its own top margin (.ai/rules/components.md). */}
                        <DialogFooter className="mt-4 gap-3">
                            <DialogClose asChild>
                                <Button type="button" variant="secondary">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button
                                type="submit"
                                disabled={
                                    form.processing || reasonLength < MIN_REASON
                                }
                                data-test="representative-appeal-submit"
                            >
                                Send appeal to the client
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}

/**
 * The client's side: appeals from the student teams on their projects,
 * waiting ones first, with Approve and Reject.
 */
export function ClientRepresentativeAppeals({
    appeals,
}: {
    appeals: ClientRepresentativeAppeal[];
}) {
    const [processing, setProcessing] = useState<number | null>(null);

    if (appeals.length === 0) {
        return null;
    }

    const decide = (appeal: ClientRepresentativeAppeal, granted: boolean) => {
        router.visit(granted ? approve(appeal.id) : reject(appeal.id), {
            preserveScroll: true,
            onStart: () => setProcessing(appeal.id),
            onFinish: () => setProcessing(null),
        });
    };

    return (
        <div
            id="representative-appeals"
            data-test="client-representative-appeals"
            className="scroll-mt-24 space-y-3"
        >
            <Heading
                variant="small"
                title="Representative appeals"
                description="Student teams asking you to replace a representative who left or is no longer available. Nothing changes until you approve."
            />

            {appeals.map((appeal) => (
                <div
                    key={appeal.id}
                    data-test="client-representative-appeal"
                    className="space-y-2 rounded-lg border p-4"
                >
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-medium">
                            {appeal.teamName} · {appeal.projectTitle}
                        </span>
                        <Badge variant={STATUS_VARIANT[appeal.status]}>
                            {appeal.statusLabel}
                        </Badge>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {appeal.submittedBy} asked to replace{' '}
                        {appeal.representativeName}
                        {appeal.submittedOn
                            ? ` on ${appeal.submittedOn}`
                            : ''}{' '}
                        · {appeal.reference}
                    </p>
                    <p className="text-sm">“{appeal.reason}”</p>

                    {appeal.status === 'pending' && appeal.candidate && (
                        <p className="text-sm text-muted-foreground">
                            If you approve, {appeal.candidate.name} (
                            {appeal.candidate.role}) becomes the team's
                            representative.{' '}
                            {scenarioLine(
                                appeal.isSigned,
                                appeal.candidate.name,
                            )}
                        </p>
                    )}
                    {appeal.status === 'granted' && appeal.replacementName && (
                        <p className="text-sm text-muted-foreground">
                            Approved
                            {appeal.decidedOn
                                ? ` on ${appeal.decidedOn}`
                                : ''}. {appeal.replacementName} represents the
                            team now.
                        </p>
                    )}
                    {appeal.status === 'denied' && (
                        <p className="text-sm text-muted-foreground">
                            Rejected
                            {appeal.decidedOn ? ` on ${appeal.decidedOn}` : ''}.
                        </p>
                    )}

                    {appeal.canDecide && (
                        <div className="flex gap-2 pt-1">
                            <Button
                                variant="secondary"
                                size="sm"
                                disabled={processing !== null}
                                data-test="representative-appeal-reject"
                                onClick={() => decide(appeal, false)}
                            >
                                Reject
                            </Button>
                            <Button
                                size="sm"
                                disabled={processing !== null}
                                data-test="representative-appeal-approve"
                                onClick={() => decide(appeal, true)}
                            >
                                Approve
                            </Button>
                        </div>
                    )}
                </div>
            ))}
        </div>
    );
}
