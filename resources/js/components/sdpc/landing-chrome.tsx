import { Link, usePage } from '@inertiajs/react';

import { Btn } from '@/components/sdpc/btn';
import { about, home, legal, login, register } from '@/routes';
import type { Auth } from '@/types';

/** The public pages' column: the landing page and About Us share it. */
export const LANDING_SHELL: React.CSSProperties = {
    maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
    margin: '0 auto',
    padding: '0 clamp(16px, 4vw, 32px)',
};

export const FADING_RULE: React.CSSProperties = {
    height: 1,
    background:
        'linear-gradient(to right,transparent,var(--color-divider) 48px,var(--color-divider) calc(100% - 48px),transparent)',
};

/**
 * The Terms of Service and Privacy Policy links: set exactly like the "STI
 * College San Jose Del Monte" line beside them, with no chip and no underline.
 * The colour and its hover fade come from `data-quiet` (nocturne.css), since an
 * inline colour would shut :hover out.
 */
const LEGAL_LINK: React.CSSProperties = {
    fontSize: 13.5,
    textDecoration: 'none',
};

const FOOTER_BAND: React.CSSProperties = {
    background: 'var(--color-bg)',
    boxShadow: 'inset 0 1px 0 var(--color-divider)',
};

/**
 * The public pages' top bar: the wordmark, About Us, and the way in.
 *
 * About Us opens a page of its own (spec 2026-12-03) rather than scrolling
 * the landing page to a section.
 */
export function LandingNav() {
    const page = usePage<{ auth?: Auth }>();
    const signedInHome = page.props.auth?.home ?? null;
    const onAbout = page.url.split('?')[0] === about.url();

    return (
        <nav
            style={{
                display: 'flex',
                alignItems: 'center',
                gap: 28,
                padding: '22px 0',
            }}
        >
            <Link
                href={home.url()}
                style={{
                    fontFamily: 'var(--font-heading)',
                    fontWeight: 600,
                    fontSize: 20,
                    letterSpacing: '-0.02em',
                    color: 'var(--color-accent)',
                    textDecoration: 'none',
                    marginRight: 'auto',
                }}
            >
                SDPC
            </Link>

            {/* Colour lives on a[data-nav] in nocturne.css, as in the
                signed-in header, where :hover can reach it. */}
            <Link
                href={about.url()}
                data-nav=""
                data-test="about-link"
                aria-current={onAbout ? 'page' : undefined}
                style={{
                    padding: '4px 0',
                    fontSize: 14,
                    textDecoration: 'none',
                    cursor: 'pointer',
                }}
            >
                About Us
            </Link>

            {/* Signed in, "Log in" would end the session (the login
                screen does that on arrival), so it leads back into
                the person's own portal instead. */}
            {signedInHome ? (
                <Btn asChild variant="primary">
                    <Link href={signedInHome}>Go to dashboard</Link>
                </Btn>
            ) : (
                <>
                    <Btn asChild variant="ghost">
                        <Link href={login.url()}>Log in</Link>
                    </Btn>
                    <Btn asChild variant="primary">
                        <Link href={register.url()}>Sign up</Link>
                    </Btn>
                </>
            )}
        </nav>
    );
}

/** The public pages' footer: the school and the four legal documents. */
export function LandingFooter() {
    return (
        <div style={FOOTER_BAND}>
            <div
                style={{
                    maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
                    margin: '0 auto',
                    padding: '26px clamp(16px, 4vw, 32px)',
                    display: 'flex',
                    alignItems: 'center',
                    flexWrap: 'wrap',
                    gap: 20,
                }}
            >
                {/* No way into the admin console from here: it is reached
                    only by typing /admin/login. */}
                <div style={{ marginRight: 'auto', fontSize: 13.5 }}>
                    STI College San Jose Del Monte
                </div>

                {/* All four legal documents, read from the copy saved on
                    Content Management. Wraps on a phone. */}
                <div
                    style={{
                        display: 'flex',
                        flexWrap: 'wrap',
                        gap: '8px 20px',
                    }}
                >
                    {/* The same type as the school's name, with a subtle
                        hover (owner, 2026-10-10). */}
                    <a
                        href={legal.url('terms-of-service')}
                        target="_blank"
                        rel="noopener noreferrer"
                        data-test="legal-link"
                        data-quiet
                        style={LEGAL_LINK}
                    >
                        Terms of Service
                    </a>
                    <a
                        href={legal.url('privacy-policy')}
                        target="_blank"
                        rel="noopener noreferrer"
                        data-test="legal-link"
                        data-quiet
                        style={LEGAL_LINK}
                    >
                        Privacy Policy
                    </a>
                    <a
                        href={legal.url('terms-of-use')}
                        target="_blank"
                        rel="noopener noreferrer"
                        data-test="legal-link"
                        data-quiet
                        style={LEGAL_LINK}
                    >
                        Terms of Use
                    </a>
                    <a
                        href={legal.url('user-agreement')}
                        target="_blank"
                        rel="noopener noreferrer"
                        data-test="legal-link"
                        data-quiet
                        style={LEGAL_LINK}
                    >
                        User Agreement
                    </a>
                </div>
            </div>
        </div>
    );
}
