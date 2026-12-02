import { Head } from '@inertiajs/react';
import {
    BuildingsIcon,
    SparkleIcon,
    StudentIcon,
    UserIcon,
} from '@phosphor-icons/react';
import type { ReactNode } from 'react';

import {
    FADING_RULE,
    LANDING_SHELL,
    LandingFooter,
    LandingNav,
} from '@/components/sdpc/landing-chrome';
import PublicLayout from '@/layouts/public-layout';

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

/** About Us, from the team's capstone manuscript (HomeController::aboutUs). */
type About = {
    title: string;
    summary: string;
    purpose: string[];
    forClients: string;
    forStudents: string;
    developers: string[];
    program: string;
    school: string;
    adviser: string;
};

/**
 * About Us, on a page of its own (spec 2026-12-03): the landing page's About
 * Us link opens it rather than scrolling to a section. Public, like the
 * landing page, and drawn the same way the section was.
 *
 * Every line comes from HomeController::aboutUs, which takes it from the
 * team's capstone manuscript: the purpose, the four developers and the
 * adviser.
 */
export default function AboutPage({ about }: { about: About }) {
    return (
        <PublicLayout>
            <Head title="About Us" />

            <div style={LANDING_SHELL}>
                <LandingNav />

                <div style={FADING_RULE} />
            </div>

            <section
                id="about"
                data-test="about-us"
                aria-labelledby="about-heading"
                style={{
                    maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
                    margin: '0 auto',
                    padding: '64px clamp(16px, 4vw, 32px) 72px',
                }}
            >
                <h3 id="about-heading" style={{ margin: '0 0 6px' }}>
                    About Us
                </h3>
                <p
                    style={{
                        fontSize: 13.5,
                        color: MUTED(55),
                        margin: '0 0 22px',
                    }}
                >
                    {about.title}
                </p>

                <p
                    style={{
                        fontSize: 16,
                        lineHeight: 1.6,
                        maxWidth: '70ch',
                        color: MUTED(72),
                        margin: '0 0 28px',
                        textWrap: 'pretty',
                    }}
                >
                    {about.summary}
                </p>

                <div
                    style={{
                        display: 'grid',
                        gridTemplateColumns:
                            'repeat(auto-fit, minmax(280px, 1fr))',
                        gap: 20,
                        marginBottom: 36,
                    }}
                >
                    <AboutCard icon={<SparkleIcon />} title="Our purpose">
                        <ul
                            style={{
                                margin: 0,
                                paddingLeft: 18,
                                display: 'grid',
                                gap: 8,
                            }}
                        >
                            {about.purpose.map((line) => (
                                <li key={line}>{line}</li>
                            ))}
                        </ul>
                    </AboutCard>
                    <AboutCard icon={<BuildingsIcon />} title="For clients">
                        <p style={{ margin: 0 }}>{about.forClients}</p>
                    </AboutCard>
                    <AboutCard
                        icon={<StudentIcon />}
                        title="For student developers"
                    >
                        <p style={{ margin: 0 }}>{about.forStudents}</p>
                    </AboutCard>
                </div>

                <h4 style={{ margin: '0 0 6px' }}>The team behind SDPC</h4>
                <p
                    style={{
                        fontSize: 13.5,
                        color: MUTED(55),
                        margin: '0 0 18px',
                    }}
                >
                    Built as a capstone project by {about.program} students of{' '}
                    {about.school}.
                </p>

                <div
                    style={{
                        display: 'grid',
                        gridTemplateColumns:
                            'repeat(auto-fit, minmax(220px, 1fr))',
                        gap: 14,
                    }}
                >
                    {about.developers.map((name) => (
                        <div
                            key={name}
                            data-test="about-developer"
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 12,
                                padding: '14px 16px',
                                borderRadius: 'var(--radius-md)',
                                background: 'var(--color-surface)',
                                boxShadow: 'var(--shadow-sm)',
                            }}
                        >
                            <span
                                style={{
                                    display: 'grid',
                                    placeItems: 'center',
                                    flex: 'none',
                                    width: 34,
                                    height: 34,
                                    borderRadius: '50%',
                                    color: 'var(--color-accent)',
                                    background:
                                        'color-mix(in srgb, var(--color-accent) 14%, transparent)',
                                }}
                            >
                                <UserIcon />
                            </span>
                            <div>
                                <div style={{ fontSize: 14, fontWeight: 600 }}>
                                    {name}
                                </div>
                                <div style={{ fontSize: 12, color: MUTED(55) }}>
                                    Developer
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                <p
                    style={{
                        fontSize: 13.5,
                        color: MUTED(60),
                        margin: '18px 0 0',
                    }}
                >
                    Capstone Project Adviser: {about.adviser}
                </p>
            </section>

            <LandingFooter />
        </PublicLayout>
    );
}

function AboutCard({
    icon,
    title,
    children,
}: {
    icon: ReactNode;
    title: string;
    children: ReactNode;
}) {
    return (
        <div
            style={{
                padding: '20px 22px',
                borderRadius: 'var(--radius-md)',
                background: 'var(--color-surface)',
                boxShadow: 'var(--shadow-sm)',
                fontSize: 14,
                lineHeight: 1.6,
                color: MUTED(72),
            }}
        >
            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 9,
                    marginBottom: 10,
                    fontWeight: 600,
                    color: 'var(--color-text)',
                }}
            >
                <span style={{ color: 'var(--color-accent)', display: 'flex' }}>
                    {icon}
                </span>
                {title}
            </div>
            {children}
        </div>
    );
}
