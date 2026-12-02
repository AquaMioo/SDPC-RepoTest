import { useForm, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';

import {
    ContractRequestBanner,
    DenyButton,
} from '@/components/agreements/contract-requests';
import InputError from '@/components/input-error';
import { Btn } from '@/components/sdpc/btn';
import { Textarea } from '@/components/sdpc/input';
import { Panel, PanelDivider } from '@/components/sdpc/panel';
import { useCurrentTeam } from '@/hooks/use-current-team';
import { store as changesStore } from '@/routes/agreements/changes';
import { store as agreementDenials } from '@/routes/agreements/denials';
import { store as signaturesStore } from '@/routes/agreements/signatures';
import type { Agreement } from '@/types/agreements';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

/** "Signing as" reads as a caption, the way a field's label does. */
const SIGNING_AS_LABEL: React.CSSProperties = {
    display: 'block',
    fontSize: 12,
    marginBottom: 5,
    color: 'color-mix(in srgb, var(--color-text) 70%, transparent)',
};

/**
 * The signatory's account name as a fixed value (spec 2026-12-03): no border
 * to suggest an input, no hover or focus, nothing to click or select.
 */
const SIGNING_AS: React.CSSProperties = {
    padding: '7px 10px',
    fontSize: 14,
    fontWeight: 500,
    color: 'var(--color-text)',
    background: 'color-mix(in srgb, var(--color-text) 5%, transparent)',
    borderRadius: 'var(--radius-md)',
    cursor: 'default',
    userSelect: 'none',
    pointerEvents: 'none',
};

type Props = {
    agreement: Agreement;
    /** The design paints this panel accent-washed on the Contract screen. */
    tone?: 'plain' | 'accent';
    /** Buttons placed before the built-in actions, e.g. "Read full contract". */
    leading?: ReactNode;
};

/**
 * The design's "Agreement acknowledgement" panel — four statements, the
 * signatory's account name and the two answers a party can give.
 *
 * Shared by the Agreement and Contract screens rather than written twice: they
 * put the same signature on the same document, and two copies of a signing
 * form is the fastest way to have one of them stop asking for something.
 */
export default function SignatureForm({
    agreement,
    tone = 'plain',
    leading,
}: Props) {
    const team = useCurrentTeam();
    const [isRequestingChanges, setIsRequestingChanges] = useState(false);

    const { viewer } = agreement;

    /* The name the server signs with: the signed-in account's own. */
    const accountName =
        usePage<{ auth?: { user?: { name: string } | null } }>().props.auth
            ?.user?.name ?? '';

    const signature = useForm<{
        acknowledgements: string[];
    }>({ acknowledgements: [] });

    /* Why the server refused to sign (SignAgreement reports it under signed_name). */
    const signingError = (signature.errors as Partial<Record<string, string>>)
        .signed_name;

    const changes = useForm({ note: '' });

    const isSigning = viewer.canSign && !viewer.hasSigned;

    const toggle = (key: string) => {
        signature.setData(
            'acknowledgements',
            signature.data.acknowledgements.includes(key)
                ? signature.data.acknowledgements.filter((k) => k !== key)
                : [...signature.data.acknowledgements, key],
        );
    };

    const sign = () => {
        signature.post(
            signaturesStore.url({
                current_team: team.slug,
                agreement: agreement.id,
            }),
            { preserveScroll: true },
        );
    };

    const requestChanges = () => {
        changes.post(
            changesStore.url({
                current_team: team.slug,
                agreement: agreement.id,
            }),
            { preserveScroll: true },
        );
    };

    return (
        <div style={{ display: 'grid', gap: 12 }}>
            {/* The denial that cancelled it, final (owner, 2026-10-18). */}
            {agreement.denial && (
                <ContractRequestBanner
                    request={agreement.denial}
                    teamSlug={team.slug}
                    agreementId={agreement.id}
                />
            )}
            <Panel
                padding="lg"
                gap="lg"
                style={{
                    padding: '22px 24px',
                    ...(tone === 'accent'
                        ? {
                              background:
                                  'color-mix(in srgb, var(--color-accent) 8%, var(--color-surface))',
                          }
                        : {}),
                }}
            >
                <h6 style={{ margin: 0 }}>Agreement acknowledgement</h6>

                <div
                    style={{
                        display: 'grid',
                        gridTemplateColumns:
                            'repeat(auto-fit, minmax(200px, 1fr))',
                        gap: '14px 32px',
                    }}
                >
                    {agreement.acknowledgements.map((acknowledgement) => (
                        <label
                            key={acknowledgement.key}
                            style={{
                                display: 'flex',
                                gap: 11,
                                alignItems: 'flex-start',
                                fontSize: 12.5,
                                lineHeight: 1.55,
                                cursor: isSigning ? 'pointer' : 'default',
                                color: isSigning ? undefined : MUTED(70),
                            }}
                        >
                            <input
                                type="checkbox"
                                style={{
                                    accentColor: 'var(--color-accent)',
                                    width: 16,
                                    height: 16,
                                    marginTop: 1,
                                    flex: 'none',
                                }}
                                disabled={!isSigning}
                                checked={
                                    viewer.hasSigned ||
                                    signature.data.acknowledgements.includes(
                                        acknowledgement.key,
                                    )
                                }
                                onChange={() => toggle(acknowledgement.key)}
                            />
                            {acknowledgement.label}
                        </label>
                    ))}
                </div>

                <InputError
                    message={signature.errors.acknowledgements}
                    className="text-[11px]"
                />

                <PanelDivider />

                {/*
                 * Said before anyone tries: on the SDPC memorandum neither side
                 * may sign while Section VII describes no service. The server
                 * refuses it too (SignAgreement).
                 */}
                {isSigning && viewer.signingBlockedBy && (
                    <div
                        role="status"
                        style={{
                            padding: '10px 12px',
                            borderRadius: 8,
                            fontSize: 12.5,
                            lineHeight: 1.5,
                            color: 'var(--destructive)',
                            background:
                                'color-mix(in srgb, var(--destructive) 8%, transparent)',
                        }}
                    >
                        Signing is blocked: {viewer.signingBlockedBy}
                    </div>
                )}

                {isSigning && (
                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'flex-end',
                            gap: 12,
                            flexWrap: 'wrap',
                        }}
                    >
                        {/*
                         * The signature is the account's registered name, read
                         * by the server from the signed-in account
                         * (AgreementSignatureController) — never typed here,
                         * so nobody can sign in another person's name. Shown
                         * read-only so the signatory sees what goes on the MoA.
                         */}
                        <div
                            className="field"
                            style={{ maxWidth: 320, flex: 1 }}
                        >
                            <span
                                id="signed-name-label"
                                style={SIGNING_AS_LABEL}
                            >
                                Signing as
                            </span>
                            {/*
                             * A fixed value, not a field (spec 2026-12-03): no
                             * hover, no focus, nothing to click or select.
                             */}
                            <div
                                id="signed-name"
                                role="note"
                                aria-labelledby="signed-name-label"
                                data-test="signature-account-name"
                                style={SIGNING_AS}
                            >
                                {accountName}
                            </div>
                            <span
                                style={{
                                    marginTop: 4,
                                    fontSize: 11,
                                    color: MUTED(60),
                                }}
                            >
                                Your account name is your signature on this
                                agreement.
                            </span>
                            <InputError
                                message={signingError}
                                className="mt-1 text-[11px]"
                            />
                        </div>
                    </div>
                )}

                {isRequestingChanges && (
                    <div
                        style={{
                            display: 'flex',
                            flexDirection: 'column',
                            gap: 8,
                        }}
                    >
                        <label
                            htmlFor="change-note"
                            style={{ fontSize: 12, color: MUTED(70) }}
                        >
                            What needs to move? The other party sees this
                            verbatim.
                        </label>
                        <Textarea
                            id="change-note"
                            value={changes.data.note}
                            maxLength={2000}
                            placeholder="The turnover milestone lands during finals week — could it move to the following Monday?"
                            aria-invalid={Boolean(changes.errors.note)}
                            onChange={(event) =>
                                changes.setData('note', event.target.value)
                            }
                        />
                        <InputError
                            message={changes.errors.note}
                            className="text-[11px]"
                        />
                        <div style={{ display: 'flex', gap: 10 }}>
                            <Btn
                                variant="primary"
                                disabled={changes.processing}
                                onClick={requestChanges}
                            >
                                {changes.processing
                                    ? 'Sending…'
                                    : 'Send request'}
                            </Btn>
                            <Btn
                                variant="ghost"
                                onClick={() => setIsRequestingChanges(false)}
                            >
                                Cancel
                            </Btn>
                        </div>
                    </div>
                )}

                <div
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        flexWrap: 'wrap',
                    }}
                >
                    <span
                        style={{
                            fontSize: 11.5,
                            color: MUTED(68),
                            marginRight: 'auto',
                        }}
                    >
                        {/*
                         * A teammate on the signing student's team reads the
                         * contract but never signs it, so neither line above is
                         * true for them — the one signature on the student side is
                         * the person the client took on.
                         */}
                        {viewer.party === null
                            ? 'You are reading this as a teammate on the project. Only the student the client took on signs it.'
                            : viewer.hasSigned
                              ? 'You have signed. Your name, account ID and timestamp are on the contract log.'
                              : 'Signing records your name, account ID and timestamp to the contract log.'}
                    </span>

                    {leading}

                    {/* Either party may turn it down, with a reason; it is final. */}
                    {viewer.canDeny && (
                        <DenyButton
                            url={agreementDenials.url({
                                current_team: team.slug,
                                agreement: agreement.id,
                            })}
                            subject="agreement"
                        />
                    )}

                    {viewer.canRequestChanges && !isRequestingChanges && (
                        <Btn onClick={() => setIsRequestingChanges(true)}>
                            Request changes
                        </Btn>
                    )}

                    {isSigning && (
                        <Btn
                            variant="primary"
                            disabled={
                                signature.processing ||
                                viewer.signingBlockedBy !== null
                            }
                            onClick={sign}
                        >
                            {signature.processing
                                ? 'Signing…'
                                : 'Sign agreement'}
                        </Btn>
                    )}
                </div>
            </Panel>
        </div>
    );
}
