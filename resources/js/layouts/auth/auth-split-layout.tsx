import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    CalendarCheck,
    MapPin,
    ShieldCheck,
    Utensils,
} from 'lucide-react';
import BrandLogo from '@/components/brand/brand-logo';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import { ThemeToggle } from '@/components/theme-toggle';
import { cn } from '@/lib/utils';
import { home } from '@/routes';
import { login as ownerLogin } from '@/routes/owner';
import { faqs, privacy, terms } from '@/routes/public';
import type { AuthLayoutProps } from '@/types';

type FormWidth = 'default' | 'comfortable' | 'wide';

type AuthSplitLayoutProps = AuthLayoutProps & {
    maxWidth?: FormWidth;
};

const CUSTOMER_PILLARS = [
    {
        icon: Utensils,
        title: 'Meals disclosed',
        detail: 'Breakfast, lunch & dinner shown clearly',
        accentClass: 'text-malon-sand',
    },
    {
        icon: CalendarCheck,
        title: 'Flexible stays',
        detail: 'Daily, weekly & monthly room rates',
        accentClass: 'text-malon-sand',
    },
    {
        icon: ShieldCheck,
        title: 'Verified stays',
        detail: 'Direct booking with zero guesswork',
        accentClass: 'text-brand-emerald',
    },
] as const;

export default function AuthSplitLayout({
    children,
    title = '',
    description = '',
    maxWidth = 'default',
}: AuthSplitLayoutProps) {
    const formWidthClass =
        maxWidth === 'wide'
            ? 'max-w-[38rem]'
            : maxWidth === 'comfortable'
              ? 'max-w-[31rem]'
              : 'max-w-[25.5rem]';

    return (
        <div className="malon-auth min-h-dvh bg-background text-foreground lg:grid lg:grid-cols-12">
            {/* Mobile compact brand bar */}
            <header className="sticky top-0 z-30 border-b border-border bg-card/95 px-4 py-3.5 backdrop-blur-md sm:px-6 lg:hidden">
                <div className="mx-auto flex max-w-xl items-center justify-between gap-4">
                    <Link
                        href={home()}
                        aria-label="MalonStays home"
                        className="rounded-lg focus-visible:outline-ring"
                    >
                        <BrandLogo variant="horizontal" size="sm" />
                    </Link>

                    <div className="flex items-center gap-2">
                        <ThemeToggle />
                        <Link
                            href={home()}
                            className="group inline-flex items-center gap-1.5 rounded-full border border-border bg-[var(--surface-elevated)] px-3 py-1.5 font-heading text-xs font-semibold text-foreground transition-colors hover:border-malon-stone hover:bg-[var(--hover-surface)]"
                        >
                            <ArrowLeft
                                className="size-3.5 text-muted-foreground transition-transform group-hover:-translate-x-0.5"
                                aria-hidden="true"
                            />
                            <span>Explore stays</span>
                        </Link>
                    </div>
                </div>
            </header>

            {/* Left editorial photography showcase (Desktop only — Customer Portal) */}
            <aside className="hidden bg-background p-3 lg:sticky lg:top-0 lg:col-span-5 lg:block lg:h-dvh xl:col-span-6 xl:p-4">
                <div className="relative flex h-full w-full flex-col justify-between overflow-hidden rounded-[24px] bg-malon-charcoal text-malon-ivory shadow-malon-soft">
                    {/* Full-bleed MalonStays stay photography */}
                    <picture className="pointer-events-none absolute inset-0 h-full w-full">
                        <source
                            srcSet="/images/public/hero-stay-600w.webp 600w, /images/public/hero-stay-1200w.webp 1200w"
                            sizes="(min-width: 1280px) 50vw, 42vw"
                            type="image/webp"
                        />
                        <img
                            src="/images/public/hero-stay-1200w.jpg"
                            alt="Sunlit MalonStays stay room with warm timber framing and clean linens"
                            width={1200}
                            height={900}
                            loading="eager"
                            decoding="async"
                            className="h-full w-full object-cover object-center"
                        />
                    </picture>

                    {/* Editorial warm Charcoal scrim for crisp legibility */}
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-0 bg-linear-to-b from-[#2E2A26]/70 via-[#2E2A26]/25 to-[#24201D]/95"
                    />
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-x-0 bottom-0 h-3/5 bg-linear-to-t from-[#24201D]/96 via-[#2E2A26]/70 to-transparent"
                    />

                    {/* Top logo & cities bar */}
                    <div className="relative z-10 flex items-center justify-between gap-4 p-7 xl:p-9">
                        <Link
                            href={home()}
                            aria-label="MalonStays home"
                            className="w-fit rounded-lg focus-visible:outline-malon-sand"
                        >
                            <BrandLogo
                                variant="horizontal"
                                tone="dark"
                                size="md"
                            />
                        </Link>

                        <span className="inline-flex items-center gap-1.5 rounded-full border border-white/15 bg-[#2E2A26]/70 px-3.5 py-1.5 text-xs font-medium text-malon-ivory/95 backdrop-blur-md">
                            <MapPin
                                className="size-3.5 shrink-0 text-malon-sand"
                                aria-hidden="true"
                            />
                            <span>Hyderabad · Guntur · Vijayawada · Vizag</span>
                        </span>
                    </div>

                    {/* Bottom editorial story & honest pillars */}
                    <div className="relative z-10 space-y-6 p-7 xl:p-9">
                        <div className="max-w-lg animate-in space-y-3 duration-500 fade-in slide-in-from-bottom-2">
                            <h2 className="font-display text-3xl leading-[1.08] font-bold tracking-[-0.025em] text-balance text-malon-ivory xl:text-[2.35rem]">
                                Space for Every{' '}
                                <span className="text-malon-sand">Story.</span>
                            </h2>
                            <p className="max-w-md text-sm leading-relaxed text-pretty text-malon-ivory/85 xl:text-[15px]">
                                Discover verified Hostels/PG, Homestays, and
                                Co-Living rooms with upfront meal flags and
                                transparent duration pricing.
                            </p>
                        </div>

                        <div className="grid animate-in grid-cols-3 gap-3 border-t border-white/15 pt-5 delay-75 duration-500 fade-in slide-in-from-bottom-2">
                            {CUSTOMER_PILLARS.map((pillar) => {
                                const Icon = pillar.icon;

                                return (
                                    <div
                                        key={pillar.title}
                                        className="rounded-2xl border border-white/12 bg-[#2E2A26]/55 p-3.5 backdrop-blur-md"
                                    >
                                        <Icon
                                            className={cn(
                                                'size-4',
                                                pillar.accentClass,
                                            )}
                                            aria-hidden="true"
                                        />
                                        <p className="mt-2 font-heading text-xs font-semibold text-malon-ivory">
                                            {pillar.title}
                                        </p>
                                        <p className="mt-0.5 text-[11px] leading-snug text-malon-ivory/75">
                                            {pillar.detail}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </div>
            </aside>

            {/* Right clean form workspace */}
            <div className="flex min-h-[calc(100dvh-4rem)] flex-col bg-background lg:col-span-7 lg:min-h-dvh xl:col-span-6">
                {/* Desktop utility navigation */}
                <nav
                    className="hidden items-center justify-between gap-4 px-8 pt-7 lg:flex xl:px-12"
                    aria-label="Authentication navigation"
                >
                    <Link
                        href={home()}
                        className="group inline-flex items-center gap-1.5 font-heading text-xs font-semibold text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft
                            className="size-3.5 transition-transform group-hover:-translate-x-0.5"
                            aria-hidden="true"
                        />
                        <span>Back to MalonStays</span>
                    </Link>

                    <div className="flex items-center gap-2.5">
                        <ThemeToggle />
                        <Link
                            href={ownerLogin.url()}
                            className="group inline-flex items-center gap-1.5 rounded-full border border-border bg-card px-3.5 py-1.5 font-heading text-xs font-semibold text-foreground shadow-2xs transition-all hover:border-malon-stone hover:bg-[var(--hover-surface)]"
                        >
                            <span className="font-normal text-muted-foreground">
                                Hosting a property?
                            </span>
                            <span>Partner Portal</span>
                            <ArrowRight
                                className="size-3 text-malon-sage transition-transform group-hover:translate-x-0.5"
                                aria-hidden="true"
                            />
                        </Link>
                    </div>
                </nav>

                {/* Main centered auth content */}
                <main className="flex flex-1 items-center justify-center px-5 py-8 sm:px-8 sm:py-10 lg:px-12 xl:px-16">
                    <section
                        className={cn(
                            'mx-auto w-full animate-in duration-500 fade-in slide-in-from-bottom-2',
                            formWidthClass,
                        )}
                    >
                        {(title || description) && (
                            <div className="mb-7 flex items-start justify-between gap-4">
                                <div className="min-w-0 flex-1 space-y-2">
                                    {title && (
                                        <h1 className="font-heading text-[1.75rem] leading-[1.15] font-bold tracking-[-0.025em] text-balance text-foreground sm:text-[2rem]">
                                            {title}
                                        </h1>
                                    )}
                                    {description && (
                                        <p className="text-sm leading-relaxed text-pretty text-muted-foreground">
                                            {description}
                                        </p>
                                    )}
                                </div>
                                <MascotIllustration
                                    variant="welcome"
                                    size="xs"
                                    decorative
                                    className="w-18 shrink-0 sm:w-20"
                                />
                            </div>
                        )}

                        <div>{children}</div>
                    </section>
                </main>

                {/* Minimal footer */}
                <footer className="flex flex-wrap items-center justify-center gap-x-4 gap-y-1.5 px-5 pt-2 pb-6 text-center text-xs text-muted-foreground sm:px-8 lg:px-12">
                    <span>MalonStays · Space for Every Story.</span>
                    <span aria-hidden="true">·</span>
                    <div className="inline-flex flex-wrap items-center justify-center gap-3.5">
                        <Link
                            href={faqs()}
                            className="font-medium transition-colors hover:text-foreground"
                        >
                            FAQs
                        </Link>
                        <Link
                            href={terms()}
                            className="font-medium transition-colors hover:text-foreground"
                        >
                            Terms
                        </Link>
                        <Link
                            href={privacy()}
                            className="font-medium transition-colors hover:text-foreground"
                        >
                            Privacy
                        </Link>
                        <Link
                            href={ownerLogin.url()}
                            className="font-medium text-foreground transition-colors hover:text-malon-sage lg:hidden"
                        >
                            Partner Portal
                        </Link>
                    </div>
                </footer>
            </div>
        </div>
    );
}
