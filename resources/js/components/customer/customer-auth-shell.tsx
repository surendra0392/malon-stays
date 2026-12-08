import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    CalendarCheck,
    MapPin,
    ShieldCheck,
    Utensils,
    Wallet,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import BrandLogo from '@/components/brand/brand-logo';
import { home } from '@/routes';
import { login as ownerLogin } from '@/routes/owner';

type CustomerAuthShellProps = PropsWithChildren<{
    title: string;
    description?: string;
    footerNote?: string;
    homeUrl?: string;
}>;

type ValuePoint = {
    icon: LucideIcon;
    title: string;
    description: string;
};

const VALUE_POINTS: readonly ValuePoint[] = [
    {
        icon: MapPin,
        title: 'Four cities, one marketplace',
        description:
            'Compare Hostels/PG, Homestays, and Co-Living accommodations across Hyderabad, Guntur, Vijayawada, and Visakhapatnam.',
    },
    {
        icon: Utensils,
        title: 'Meals shown per stay',
        description:
            'See exactly which meals are included before you hold inventory and pay.',
    },
    {
        icon: Wallet,
        title: 'Transparent listed rates',
        description:
            'Review listed nightly and monthly rates with the stay duration shown up front.',
    },
];

const CATEGORY_THUMBS: readonly {
    srcSet: string;
    fallback: string;
    alt: string;
    label: string;
}[] = [
    {
        srcSet: '/images/public/category-hostel-480w.webp 480w, /images/public/category-hostel-800w.webp 800w',
        fallback: '/images/public/category-hostel-480w.jpg',
        alt: 'Bunk beds and single beds in a bright, tidy hostel and PG room',
        label: 'Hostels/PG',
    },
    {
        srcSet: '/images/public/category-homestay-480w.webp 480w, /images/public/category-homestay-800w.webp 800w',
        fallback: '/images/public/category-homestay-480w.jpg',
        alt: 'A warm homestay bedroom with soft natural light',
        label: 'Homestays',
    },
    {
        srcSet: '/images/public/category-pg-480w.webp 480w, /images/public/category-pg-800w.webp 800w',
        fallback: '/images/public/category-pg-480w.jpg',
        alt: 'A modern co-living space with private workstation and communal vibe',
        label: 'Co-Living',
    },
];

const CITIES = ['Hyderabad', 'Guntur', 'Vijayawada', 'Visakhapatnam'] as const;

function ValuePointRow({ point }: { point: ValuePoint }) {
    const Icon = point.icon;

    return (
        <div className="flex items-start gap-3">
            <span className="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-lg border border-brand-canvas/15 bg-brand-accent/20 text-brand-warm">
                <Icon className="size-4" aria-hidden="true" />
            </span>
            <div className="min-w-0 space-y-0.5">
                <p className="font-heading text-sm font-semibold text-brand-canvas">
                    {point.title}
                </p>
                <p className="text-xs leading-relaxed text-pretty text-brand-canvas/75">
                    {point.description}
                </p>
            </div>
        </div>
    );
}

function CategoryThumb({
    thumb,
    eager,
}: {
    thumb: (typeof CATEGORY_THUMBS)[number];
    eager?: boolean;
}) {
    return (
        <figure className="group relative overflow-hidden rounded-xl border border-brand-canvas/15 bg-brand-canvas/5">
            <picture>
                <source srcSet={thumb.srcSet} sizes="160px" type="image/webp" />
                <img
                    src={thumb.fallback}
                    alt={thumb.alt}
                    width={800}
                    height={600}
                    loading={eager ? 'eager' : 'lazy'}
                    decoding="async"
                    className="aspect-[4/3] w-full object-cover transition-transform duration-500 group-hover:scale-[1.04]"
                />
            </picture>
            <figcaption className="absolute inset-x-0 bottom-0 bg-brand-ink px-2.5 py-1.5 font-heading text-[11px] font-semibold text-brand-canvas">
                {thumb.label}
            </figcaption>
        </figure>
    );
}

export default function CustomerAuthShell({
    children,
    title,
    description,
    footerNote,
    homeUrl = home.url(),
}: CustomerAuthShellProps) {
    const resolvedFooterNote =
        footerNote ?? 'MalonStays — Space for Every Story.';

    return (
        <div className="malon-portal min-h-dvh bg-brand-canvas text-brand-ink selection:bg-brand-accent/30 selection:text-brand-ink lg:grid lg:grid-cols-12">
            {/* Mobile / tablet brand header */}
            <div className="bg-brand-ink px-5 py-6 text-brand-canvas sm:px-8 sm:py-8 lg:hidden">
                <div className="mx-auto flex max-w-lg flex-col gap-4">
                    <div className="flex items-center justify-between gap-3">
                        <Link
                            href={homeUrl}
                            aria-label="MalonStays home"
                            className="rounded-lg transition-transform focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-warm"
                        >
                            <BrandLogo
                                variant="horizontal"
                                tone="dark"
                                size="sm"
                            />
                        </Link>
                        <Link
                            href={ownerLogin.url()}
                            className="inline-flex items-center gap-1 rounded-full border border-brand-canvas/25 px-3 py-1 font-heading text-[11px] font-semibold text-brand-warm transition-colors hover:border-brand-warm hover:text-brand-canvas focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-warm"
                        >
                            Partner Portal
                            <ArrowRight className="size-3" aria-hidden="true" />
                        </Link>
                    </div>

                    <div className="space-y-1.5">
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-brand-warm/80 bg-brand-canvas px-2.5 py-0.5 font-heading text-[10px] font-semibold tracking-wider text-brand-ink uppercase">
                            <span
                                className="size-1.5 rounded-full bg-current"
                                aria-hidden="true"
                            />
                            Customer Portal
                        </span>
                        <h2 className="font-heading text-xl leading-snug font-bold tracking-tight text-balance text-brand-canvas">
                            Space for Every Story.
                        </h2>
                        <p className="text-xs leading-relaxed text-brand-canvas/80">
                            Stays with transparent meal information across
                            Hyderabad, Guntur, Vijayawada &amp; Visakhapatnam.
                        </p>
                    </div>
                </div>
            </div>

            {/* Desktop editorial brand column */}
            <aside className="relative hidden flex-col justify-between overflow-y-auto bg-brand-ink p-8 text-brand-canvas lg:col-span-5 lg:flex xl:p-12">
                <div className="flex items-center justify-between gap-4">
                    <Link
                        href={homeUrl}
                        aria-label="MalonStays home"
                        className="rounded-lg transition-transform focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-warm"
                    >
                        <BrandLogo variant="horizontal" tone="dark" size="lg" />
                    </Link>
                    <span className="inline-flex items-center gap-1.5 rounded-full border border-brand-warm/80 bg-brand-canvas px-2.5 py-0.5 font-heading text-[10px] font-semibold tracking-wider text-brand-ink uppercase">
                        <span
                            className="size-1.5 rounded-full bg-current"
                            aria-hidden="true"
                        />
                        Customer Portal
                    </span>
                </div>

                <div className="my-auto w-full max-w-lg space-y-6 py-8">
                    <div className="space-y-2">
                        <p className="font-heading text-xs font-semibold tracking-[0.18em] text-brand-warm uppercase">
                            Stays with transparent meal information
                        </p>
                        <h2 className="font-display text-3xl leading-[1.08] font-bold tracking-tight text-balance text-brand-canvas">
                            Space for Every Story.
                        </h2>
                        <p className="text-sm leading-relaxed text-pretty text-brand-canvas/80">
                            Compare listings, meal arrangements, and stay
                            durations across our launch cities — all in one
                            place.
                        </p>
                    </div>

                    {/* Editorial photography */}
                    <div className="space-y-3">
                        <div className="group relative overflow-hidden rounded-2xl border border-brand-canvas/20 bg-brand-canvas/5 shadow-malon-card">
                            <picture>
                                <source
                                    srcSet="/images/public/hero-stay-600w.webp 600w, /images/public/hero-stay-1200w.webp 1200w"
                                    sizes="(min-width: 1280px) 420px, 360px"
                                    type="image/webp"
                                />
                                <img
                                    src="/images/public/hero-stay-600w.jpg"
                                    alt="Warm sunlit accommodation room with clean beds and wooden furniture"
                                    width={1200}
                                    height={900}
                                    loading="eager"
                                    decoding="async"
                                    className="aspect-[16/10] w-full object-cover transition-transform duration-500 group-hover:scale-[1.02]"
                                />
                            </picture>
                            <div className="absolute bottom-3 left-3 inline-flex items-center gap-1.5 rounded-full border border-brand-warm/40 bg-brand-ink px-3 py-1 font-heading text-[11px] font-semibold text-brand-canvas">
                                <CalendarCheck
                                    className="size-3 text-brand-warm"
                                    aria-hidden="true"
                                />
                                Reserve with a clear stay duration
                            </div>
                        </div>

                        <div className="grid grid-cols-3 gap-2.5">
                            {CATEGORY_THUMBS.map((thumb) => (
                                <CategoryThumb
                                    key={thumb.label}
                                    thumb={thumb}
                                />
                            ))}
                        </div>
                    </div>

                    <div className="space-y-3">
                        {VALUE_POINTS.map((point) => (
                            <ValuePointRow key={point.title} point={point} />
                        ))}
                    </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-brand-canvas/15 pt-5 text-xs text-brand-canvas/75">
                    <div className="flex items-center gap-1.5 text-brand-canvas/70">
                        <MapPin
                            className="size-3.5 shrink-0 text-brand-warm"
                            aria-hidden="true"
                        />
                        <span>{CITIES.join(' · ')}</span>
                    </div>
                    <div className="flex items-center gap-1.5">
                        <span className="text-brand-canvas/55">
                            Operating a stay?
                        </span>
                        <Link
                            href={ownerLogin.url()}
                            className="inline-flex items-center gap-1 font-heading font-semibold text-brand-warm underline-offset-4 transition-colors hover:text-brand-canvas hover:underline focus-visible:rounded-xs focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-warm"
                        >
                            <span>Partner Portal</span>
                            <ArrowRight
                                className="size-3.5"
                                aria-hidden="true"
                            />
                        </Link>
                    </div>
                </div>
            </aside>

            {/* Form column */}
            <div className="flex flex-1 flex-col justify-between px-4 py-8 sm:px-8 sm:py-10 lg:col-span-7 lg:px-12 xl:px-16">
                <header className="mx-auto hidden w-full max-w-[480px] items-center justify-between gap-4 lg:flex">
                    <Link
                        href={homeUrl}
                        className="group inline-flex items-center gap-1.5 font-heading text-xs font-semibold text-brand-ink-subtle transition-colors hover:text-brand-ink focus-visible:rounded-xs focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-ink"
                    >
                        <ArrowLeft
                            className="size-3.5 transition-transform group-hover:-translate-x-0.5"
                            aria-hidden="true"
                        />
                        <span>Back to MalonStays</span>
                    </Link>

                    <Link
                        href={ownerLogin.url()}
                        className="inline-flex items-center gap-1 rounded-full border border-brand-surface bg-brand-canvas px-3 py-1 font-heading text-xs font-semibold text-brand-ink transition-colors hover:border-brand-accent hover:bg-brand-accent/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-ink"
                    >
                        <span>Partner Portal</span>
                        <ArrowRight className="size-3.5" aria-hidden="true" />
                    </Link>
                </header>

                <main className="mx-auto my-auto w-full max-w-[480px] py-4 sm:py-6">
                    <div className="relative overflow-hidden rounded-3xl border border-brand-surface bg-brand-canvas p-6 shadow-malon-soft sm:p-9">
                        <div
                            className="absolute inset-x-0 top-0 h-1.5 bg-brand-accent"
                            aria-hidden="true"
                        />

                        <div className="mb-6 space-y-2.5">
                            <div className="flex items-center justify-between gap-2">
                                <span className="inline-flex items-center gap-1.5 rounded-full border border-brand-warm bg-brand-surface px-2.5 py-0.5 font-heading text-[11px] font-semibold tracking-wider text-brand-ink uppercase">
                                    <span
                                        className="size-1.5 rounded-full bg-current"
                                        aria-hidden="true"
                                    />
                                    Customer Portal
                                </span>
                                <span className="inline-flex items-center gap-1 font-heading text-[11px] font-medium text-brand-ink-subtle">
                                    <ShieldCheck
                                        className="size-3.5 text-brand-accent"
                                        aria-hidden="true"
                                    />
                                    Customer account
                                </span>
                            </div>

                            {title && (
                                <h1 className="font-heading text-2xl font-bold tracking-tight text-balance text-brand-ink sm:text-[26px]">
                                    {title}
                                </h1>
                            )}

                            {description && (
                                <p className="text-sm leading-relaxed text-pretty text-brand-ink-subtle">
                                    {description}
                                </p>
                            )}
                        </div>

                        {children}

                        <div className="mt-6 flex items-start justify-center gap-2 border-t border-brand-surface pt-4 text-[11px] leading-relaxed text-brand-ink-subtle">
                            <ShieldCheck
                                className="mt-0.5 size-3.5 shrink-0 text-brand-accent"
                                aria-hidden="true"
                            />
                            <span className="text-pretty">
                                Use your MalonStays customer account credentials
                                to continue.
                            </span>
                        </div>
                    </div>
                </main>

                <footer className="mx-auto w-full max-w-[480px] space-y-1.5 text-center text-xs text-balance text-brand-ink-subtle">
                    <p className="font-heading font-medium tracking-wide text-brand-ink">
                        MalonStays — Space for Every Story.
                    </p>
                    <p className="text-[11px] text-brand-ink-subtle">
                        {resolvedFooterNote}
                    </p>
                </footer>
            </div>
        </div>
    );
}
