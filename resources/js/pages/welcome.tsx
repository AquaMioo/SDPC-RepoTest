import { Head, Link, usePage } from '@inertiajs/react';
import {
    BriefcaseIcon,
    BuildingsIcon,
    ChartLineUpIcon,
    ChatsCircleIcon,
    SealCheckIcon,
    SmileyIcon,
    SparkleIcon,
    StudentIcon,
    UserIcon,
    UsersThreeIcon,
} from '@phosphor-icons/react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';

import { Btn } from '@/components/sdpc/btn';
import PublicLayout from '@/layouts/public-layout';
import { legal, login, register } from '@/routes';
import type { Auth } from '@/types';

const SHELL: React.CSSProperties = {
    maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
    margin: '0 auto',
    padding: '0 clamp(16px, 4vw, 32px)',
};

const MUTED = (pct: number) =>
    `color-mix(in srgb, var(--color-text) ${pct}%, transparent)`;

/*
 * The stat band and footer sit on the page ground with hairline rules, rather
 * than the green gradient the dark theme used. On the light palette a
 * saturated band fights the page instead of seating into it.
 */
const STAT_BAND: React.CSSProperties = {
    background: 'var(--color-bg)',
    boxShadow:
        'inset 0 1px 0 var(--color-divider), inset 0 -1px 0 var(--color-divider)',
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

const FADING_RULE: React.CSSProperties = {
    height: 1,
    background:
        'linear-gradient(to right,transparent,var(--color-divider) 48px,var(--color-divider) calc(100% - 48px),transparent)',
};

type Stats = {
    students: number;
    projectsCompleted: number;
    clientSatisfaction: number | null;
    clients: number;
    /** Null until somebody has actually been rated. */
    studentRating: { average: number; rated: number } | null;
};

type TestimonialItem = {
    quote: string;
    name: string;
    role: string | null;
};

/** The About Us section, from the team's capstone manuscript (HomeController::about). */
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
 * The public landing page. Reachable signed out — it is the platform's shop
 * window, so it renders for guests and never redirects to login.
 *
 * Every figure comes from HomeController. Nothing here is written by hand.
 */
export default function Welcome({
    stats,
    testimonials,
    about,
}: {
    stats: Stats;
    testimonials: TestimonialItem[];
    about: About;
}) {
    const home = usePage<{ auth?: Auth }>().props.auth?.home ?? null;

    return (
        <PublicLayout>
            <Head title="SDPC — Student Developer Project Connection" />

            <div style={SHELL}>
                <nav
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        gap: 28,
                        padding: '22px 0',
                    }}
                >
                    <span
                        style={{
                            fontFamily: 'var(--font-heading)',
                            fontWeight: 600,
                            fontSize: 20,
                            letterSpacing: '-0.02em',
                            color: 'var(--color-accent)',
                            marginRight: 'auto',
                        }}
                    >
                        SDPC
                    </span>

                    {/* Colour lives on a[data-nav] in nocturne.css, as in the
                        signed-in header, where :hover can reach it. */}
                    {/* Scrolls to the About Us section further down the page. */}
                    <a
                        href="#about"
                        data-nav=""
                        data-test="about-link"
                        style={{
                            padding: '4px 0',
                            fontSize: 14,
                            textDecoration: 'none',
                            cursor: 'pointer',
                        }}
                    >
                        About Us
                    </a>

                    {/* Signed in, "Log in" would end the session (the login
                        screen does that on arrival), so it leads back into
                        the person's own portal instead. */}
                    {home ? (
                        <Btn asChild variant="primary">
                            <Link href={home}>Go to dashboard</Link>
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

                <div style={FADING_RULE} />

                {/* ── hero ── */}
                <div
                    className="stack"
                    style={{
                        ['--cols' as string]: '1fr 1.05fr',
                        gap: 56,
                        alignItems: 'center',
                        padding: '48px 0 56px',
                    }}
                >
                    <div>
                        <h1
                            style={{
                                fontSize: 58,
                                lineHeight: 1.03,
                                letterSpacing: '-0.03em',
                                margin: '0 0 20px',
                                maxWidth: '11ch',
                            }}
                        >
                            Build smarter projects with the{' '}
                            <span style={{ color: 'var(--color-accent)' }}>
                                right people.
                            </span>
                        </h1>

                        <p
                            style={{
                                fontSize: 16,
                                lineHeight: 1.6,
                                maxWidth: '46ch',
                                color: MUTED(62),
                                margin: '0 0 28px',
                                textWrap: 'pretty',
                            }}
                        >
                            SDPC connects tertiary students in San Jose Del
                            Monte with local clients who need real systems built
                            — matched by skill, tracked to delivery, documented
                            end to end.
                        </p>

                        <div
                            style={{
                                display: 'flex',
                                gap: 12,
                                marginBottom: 30,
                            }}
                        >
                            <Btn
                                asChild
                                variant="primary"
                                style={{ padding: '11px 22px', fontSize: 15 }}
                            >
                                <Link href={register.url()}>Get started</Link>
                            </Btn>
                            <Btn
                                asChild
                                variant="secondary"
                                style={{ padding: '11px 22px', fontSize: 15 }}
                            >
                                <Link href={login.url()}>Browse students</Link>
                            </Btn>
                        </div>

                        {/*
                         * Averaged from student_profiles.rating_average rather
                         * than written down. The stars were once a hard-coded
                         * "4.7" that no data supported; this draws them only
                         * when somebody has actually been rated, and falls
                         * back to a plain fact when nobody has.
                         */}
                        {stats.studentRating ? (
                            <div
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: 9,
                                    fontSize: 13,
                                    color: MUTED(60),
                                }}
                            >
                                <Stars value={stats.studentRating.average} />
                                {stats.studentRating.average.toFixed(1)} average
                                from{' '}
                                {stats.studentRating.rated.toLocaleString()}{' '}
                                rated student
                                {stats.studentRating.rated === 1 ? '' : 's'}
                            </div>
                        ) : (
                            <p
                                style={{
                                    fontSize: 13,
                                    color: MUTED(55),
                                    margin: 0,
                                }}
                            >
                                Free for students and for businesses in San Jose
                                Del Monte.
                            </p>
                        )}
                    </div>

                    <div
                        style={{
                            position: 'relative',
                            overflow: 'hidden',
                            padding: 14,
                            margin: -14,
                        }}
                    >
                        <div
                            style={{
                                position: 'absolute',
                                inset: 0,
                                background:
                                    'radial-gradient(60% 60% at 60% 40%, color-mix(in srgb, var(--color-accent) 26%, transparent), transparent 70%)',
                                filter: 'blur(18px)',
                            }}
                        />
                        <div
                            className="lighten"
                            style={{
                                position: 'relative',
                                borderRadius: 'var(--radius-lg)',
                                overflow: 'hidden',
                            }}
                        >
                            {/* A slideshow of teams at work (owner, 2026-10-08). */}
                            <HeroCarousel />

                            {/*
                             * The match, shown rather than described: a
                             * student's skills on one side, what a client
                             * asked for on the other, and the engine's verdict
                             * between them. Illustrative — these are not live
                             * rows — so it is kept to the shape of the thing
                             * and never dressed with a real name.
                             *
                             * Hidden below `md`: laid over a 343px-wide photo
                             * the two cards cover the people in it.
                             */}
                            <div className="hero-proof">
                                <MatchCard
                                    icon={<UserIcon />}
                                    title="Student"
                                    kicker="Key skills"
                                    items={['Laravel', 'React', 'MySQL']}
                                    chips
                                />

                                <span className="hero-proof-badge">
                                    <SparkleIcon />
                                    AI matched
                                </span>

                                <MatchCard
                                    icon={<BuildingsIcon />}
                                    title="Client"
                                    kicker="Project requirements"
                                    items={[
                                        'Inventory system',
                                        'Reorder forecasting',
                                    ]}
                                />
                            </div>
                        </div>
                    </div>
                </div>

                {/* ── value strip ── */}
                <div
                    style={{
                        display: 'grid',
                        gridTemplateColumns:
                            'repeat(auto-fit, minmax(190px, 1fr))',
                        gap: 1,
                        background: 'var(--color-divider)',
                        borderRadius: 'var(--radius-md)',
                        overflow: 'hidden',
                        boxShadow: 'var(--shadow-sm)',
                    }}
                >
                    <ValueCell
                        icon={<UsersThreeIcon />}
                        label="Find the right developer"
                    />
                    <ValueCell
                        icon={<ChatsCircleIcon />}
                        label="Collaborate in one place"
                    />
                    <ValueCell
                        icon={<SealCheckIcon />}
                        label="Verified with confidence"
                    />
                    <ValueCell
                        icon={<ChartLineUpIcon />}
                        label="Track every milestone"
                    />
                </div>
            </div>

            {/* ── stat band ── */}
            <div style={{ margin: '36px 0 0', ...STAT_BAND }}>
                <div
                    style={{
                        maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
                        margin: '0 auto',
                        padding: '34px clamp(16px, 4vw, 32px)',
                        display: 'grid',
                        gridTemplateColumns:
                            'repeat(auto-fit, minmax(190px, 1fr))',
                        gap: 24,
                    }}
                >
                    <Stat
                        icon={<StudentIcon />}
                        value={stats.students}
                        label={stats.students === 1 ? 'Student' : 'Students'}
                    />
                    <Stat
                        icon={<BriefcaseIcon />}
                        value={stats.projectsCompleted}
                        label="Projects completed"
                    />
                    <Stat
                        icon={<SmileyIcon />}
                        value={
                            stats.clientSatisfaction === null
                                ? null
                                : `${stats.clientSatisfaction}%`
                        }
                        label="Client satisfaction"
                    />
                    <Stat
                        icon={<BuildingsIcon />}
                        value={stats.clients}
                        label={
                            stats.clients === 1
                                ? 'Local client'
                                : 'Local clients'
                        }
                    />
                </div>
            </div>

            {/*
             * ── testimonials ──
             *
             * Absent entirely until a client writes one. An empty heading over
             * an empty row reads as something broken; no section reads as a
             * page that simply has not got there yet.
             */}
            {testimonials.length > 0 && (
                <div
                    style={{
                        maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
                        margin: '0 auto',
                        padding: '64px clamp(16px, 4vw, 32px) 72px',
                    }}
                >
                    <h3 style={{ margin: '0 0 6px' }}>What our clients say</h3>
                    <p
                        style={{
                            fontSize: 13.5,
                            color: MUTED(55),
                            margin: '0 0 26px',
                        }}
                    >
                        From businesses in San Jose Del Monte who hired a
                        student team.
                    </p>

                    <div
                        style={{
                            display: 'grid',
                            gridTemplateColumns:
                                'repeat(auto-fit,minmax(300px,1fr))',
                            gap: 20,
                        }}
                    >
                        {testimonials.map((testimonial, index) => (
                            <Testimonial key={index} {...testimonial} />
                        ))}
                    </div>
                </div>
            )}

            {/* ── about us ── */}
            <AboutUs about={about} />

            {/* ── footer ── */}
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
        </PublicLayout>
    );
}

/**
 * What SDPC is for and who built it, opened by the nav's About Us link.
 *
 * Every line comes from HomeController::about, which takes it from the team's
 * capstone manuscript: the purpose, the four developers and the adviser.
 */
function AboutUs({ about }: { about: About }) {
    return (
        <section
            id="about"
            data-test="about-us"
            aria-labelledby="about-heading"
            style={{
                maxWidth: 'clamp(1240px, 100vw - 320px, 1600px)',
                margin: '0 auto',
                padding: '64px clamp(16px, 4vw, 32px) 72px',
                scrollMarginTop: 24,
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
                    gridTemplateColumns: 'repeat(auto-fit, minmax(280px, 1fr))',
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
                    gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))',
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

function ValueCell({ icon, label }: { icon: ReactNode; label: string }) {
    return (
        <div
            style={{
                display: 'flex',
                alignItems: 'center',
                gap: 12,
                padding: '18px 20px',
                background: 'var(--color-surface)',
            }}
        >
            <span style={{ fontSize: 22, color: 'var(--color-accent)' }}>
                {icon}
            </span>
            <span style={{ fontSize: 13.5 }}>{label}</span>
        </div>
    );
}

/**
 * One figure in the stat band.
 *
 * A null value renders as a dash: it means nothing has been measured yet,
 * which is not the same claim as zero.
 */
function Stat({
    icon,
    value,
    label,
}: {
    icon: ReactNode;
    value: string | number | null;
    label: string;
}) {
    return (
        <div style={{ display: 'flex', alignItems: 'center', gap: 14 }}>
            <span style={{ fontSize: 28, color: 'var(--color-accent-200)' }}>
                {icon}
            </span>
            <div>
                <div
                    style={{
                        fontFamily: 'var(--font-heading)',
                        fontSize: 24,
                        lineHeight: 1,
                        opacity: value === null ? 0.45 : 1,
                    }}
                >
                    {value ?? '—'}
                </div>
                <div
                    style={{
                        fontSize: 12,
                        color: 'var(--color-accent-200)',
                        opacity: 0.8,
                    }}
                >
                    {label}
                </div>
            </div>
        </div>
    );
}

function Testimonial({ quote, name, role }: TestimonialItem) {
    return (
        <div className="card elev-sm" style={{ padding: 20, gap: 16 }}>
            <p
                className="card-body"
                style={{ fontSize: 14, lineHeight: 1.6, opacity: 0.85 }}
            >
                “{quote}”
            </p>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                <span
                    style={{
                        width: 34,
                        height: 34,
                        borderRadius: '50%',
                        background: 'var(--color-accent-800)',
                        display: 'grid',
                        placeItems: 'center',
                        color: 'var(--color-accent-200)',
                    }}
                >
                    <UserIcon />
                </span>
                <div>
                    <div style={{ fontSize: 13.5 }}>{name}</div>
                    {role !== null && (
                        <div style={{ fontSize: 11, color: MUTED(50) }}>
                            {role}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

/** The hero slideshow's photos, in /public/images/landing. */
const HERO_SLIDES = [
    {
        src: '/images/landing/team-1.jpg',
        alt: 'A team working on laptops around a round table',
    },
    {
        src: '/images/landing/team-2.jpg',
        alt: 'Three people sketching and designing together at a desk',
    },
    {
        src: '/images/landing/team-3.jpg',
        alt: 'Four people reviewing work together on one laptop',
    },
    {
        src: '/images/landing/team-4.jpg',
        alt: 'A team discussing ideas around a meeting table',
    },
    {
        src: '/images/landing/team-5.jpg',
        alt: 'A developer on a video call at a desk',
    },
    {
        src: '/images/landing/team-6.jpg',
        alt: 'A team planning a project around a table, seen from above',
    },
];

/** How long each photo stays before the next slides in. */
const SLIDE_MS = 5000;

/** How long one photo takes to slide across. */
const SLIDE_TRANSITION_MS = 800;

/** Whether the visitor asked their system for reduced motion. */
function prefersReducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/**
 * The hero picture as a slideshow: the photos slide in from the right every
 * few seconds, and the dots jump to one. A copy of the first photo trails the
 * last, so the strip keeps sliding forward past the end and then snaps back to
 * the real first photo unseen. It holds still while pointed at or focused, and
 * for anybody who asked their system for reduced motion.
 */
function HeroCarousel() {
    /* 0 to HERO_SLIDES.length; the last is the trailing copy of photo 1. */
    const [position, setPosition] = useState(0);
    const [animated, setAnimated] = useState(true);
    const [paused, setPaused] = useState(false);
    const current = position % HERO_SLIDES.length;

    useEffect(() => {
        if (paused || prefersReducedMotion()) {
            return;
        }

        const timer = window.setInterval(() => {
            setAnimated(true);
            setPosition((index) => Math.min(index + 1, HERO_SLIDES.length));
        }, SLIDE_MS);

        return () => window.clearInterval(timer);
    }, [paused]);

    useEffect(() => {
        if (position !== HERO_SLIDES.length) {
            return;
        }

        const timer = window.setTimeout(() => {
            setAnimated(false);
            setPosition(0);
        }, SLIDE_TRANSITION_MS);

        return () => window.clearTimeout(timer);
    }, [position]);

    return (
        <div
            data-test="hero-carousel"
            aria-roledescription="carousel"
            aria-label="Teams at work"
            onMouseEnter={() => setPaused(true)}
            onMouseLeave={() => setPaused(false)}
            onFocus={() => setPaused(true)}
            onBlur={() => setPaused(false)}
            style={{ position: 'relative', height: 380, overflow: 'hidden' }}
        >
            <div
                style={{
                    display: 'flex',
                    height: '100%',
                    transform: `translateX(-${position * 100}%)`,
                    transition: animated
                        ? `transform ${SLIDE_TRANSITION_MS}ms cubic-bezier(0.65, 0, 0.35, 1)`
                        : 'none',
                }}
            >
                {[...HERO_SLIDES, HERO_SLIDES[0]].map((slide, index) => (
                    <img
                        key={index}
                        src={slide.src}
                        alt={index < HERO_SLIDES.length ? slide.alt : ''}
                        aria-hidden={index !== position}
                        fetchPriority={index === 0 ? 'high' : 'low'}
                        style={{
                            flex: '0 0 100%',
                            width: '100%',
                            height: '100%',
                            objectFit: 'cover',
                        }}
                    />
                ))}
            </div>

            {/* Top right: the match cards sit along the bottom. */}
            <div
                style={{
                    position: 'absolute',
                    top: 12,
                    right: 14,
                    display: 'flex',
                    gap: 6,
                    padding: '6px 8px',
                    borderRadius: 999,
                    background: 'rgba(0, 0, 0, 0.32)',
                }}
            >
                {HERO_SLIDES.map((slide, index) => (
                    <button
                        key={slide.src}
                        type="button"
                        aria-label={`Show photo ${index + 1} of ${HERO_SLIDES.length}`}
                        aria-current={index === current}
                        onClick={() => {
                            setAnimated(!prefersReducedMotion());
                            setPosition(index);
                        }}
                        style={{
                            width: index === current ? 18 : 7,
                            height: 7,
                            padding: 0,
                            border: 0,
                            borderRadius: 999,
                            cursor: 'pointer',
                            background:
                                index === current
                                    ? '#ffffff'
                                    : 'rgba(255, 255, 255, 0.55)',
                            transition: 'width 0.3s ease',
                        }}
                    />
                ))}
            </div>
        </div>
    );
}

/**
 * One side of the match illustration over the hero photo.
 *
 * Skills read as chips because that is how they are shown everywhere else on
 * the platform; requirements read as lines, because a requirement is a
 * sentence and a chip would clip it.
 */
function MatchCard({
    icon,
    title,
    kicker,
    items,
    chips = false,
}: {
    icon: ReactNode;
    title: string;
    kicker: string;
    items: string[];
    chips?: boolean;
}) {
    return (
        <div className="hero-proof-card">
            <div className="hero-proof-head">
                <span className="hero-proof-icon">{icon}</span>
                {title}
            </div>

            <div className="hero-proof-kicker">{kicker}</div>

            <div className={chips ? 'hero-proof-chips' : 'hero-proof-lines'}>
                {items.map((item) => (
                    <span key={item}>{item}</span>
                ))}
            </div>
        </div>
    );
}

/**
 * Five stars filled to the average, halves included.
 *
 * Drawn from the figure rather than from a picked icon set so the row cannot
 * drift from the number printed beside it.
 */
function Stars({ value }: { value: number }) {
    return (
        <span
            className="hero-stars"
            role="img"
            aria-label={`${value.toFixed(1)} out of 5`}
        >
            <span
                style={{
                    width: `${Math.max(0, Math.min(value / 5, 1)) * 100}%`,
                }}
            >
                ★★★★★
            </span>
            ☆☆☆☆☆
        </span>
    );
}
