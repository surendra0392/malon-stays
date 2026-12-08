import { Link } from '@inertiajs/react';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import BrandLogo from '@/components/brand/brand-logo';
import { cn } from '@/lib/utils';
import { home } from '@/routes';
import { faqs, privacy, terms } from '@/routes/public';

type FormWidth = 'default' | 'comfortable' | 'wide';

type AuthCardLayoutProps = PropsWithChildren<{
    name?: string;
    title?: string;
    description?: string;
    maxWidth?: FormWidth;
    portalLabel?: string;
    switchPrompt?: string;
    switchLabel?: string;
    switchHref?: string;
}>;

export default function AuthCardLayout({
    children,
    title = '',
    description = '',
    maxWidth = 'default',
    portalLabel = 'Partner Portal',
    switchPrompt,
    switchLabel,
    switchHref,
}: AuthCardLayoutProps) {
    const formWidthClass =
        maxWidth === 'wide'
            ? 'max-w-[44rem]'
            : maxWidth === 'comfortable'
              ? 'max-w-[35rem]'
              : 'max-w-[30rem]';

    return (
        <div className="malon-auth flex min-h-dvh flex-col bg-brand-canvas text-brand-ink">
            <header className="border-b border-brand-surface/75 bg-white/90 px-4 py-4 backdrop-blur-md sm:px-6 lg:px-10">
                <div className="mx-auto flex max-w-6xl items-center justify-between gap-4">
                    <Link
                        href={home()}
                        aria-label="MalonStays home"
                        className="rounded-lg focus-visible:outline-brand-accent"
                    >
                        <BrandLogo
                            variant="horizontal"
                            tone="light"
                            size="sm"
                        />
                    </Link>

                    <div className="flex items-center gap-3">
                        <Link
                            href={home()}
                            className="group hidden items-center gap-1.5 font-heading text-xs font-semibold text-brand-ink-muted transition-colors hover:text-brand-ink sm:inline-flex"
                        >
                            <ArrowLeft
                                className="size-3.5 transition-transform group-hover:-translate-x-0.5"
                                aria-hidden="true"
                            />
                            <span>Back to MalonStays</span>
                        </Link>

                        {switchHref && switchLabel && (
                            <Link
                                href={switchHref}
                                className="group inline-flex items-center gap-1.5 rounded-full border border-brand-surface bg-white px-3.5 py-1.5 font-heading text-xs font-semibold text-brand-ink shadow-2xs transition-colors hover:border-brand-accent/60 hover:bg-brand-canvas/80"
                            >
                                {switchPrompt && (
                                    <span className="hidden font-normal text-brand-ink-muted sm:inline">
                                        {switchPrompt}
                                    </span>
                                )}
                                <span>{switchLabel}</span>
                                <ArrowRight
                                    className="size-3 text-brand-accent transition-transform group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </Link>
                        )}
                    </div>
                </div>
            </header>

            <main className="flex flex-1 items-center justify-center px-4 py-8 sm:px-6 sm:py-12">
                <section
                    className={cn(
                        'mx-auto w-full rounded-[24px] border border-brand-surface bg-white p-6 shadow-malon-card sm:p-9',
                        formWidthClass,
                    )}
                >
                    <div className="mb-6 space-y-2.5 border-b border-brand-surface/80 pb-5">
                        {portalLabel && (
                            <span className="inline-flex items-center gap-2 rounded-full border border-brand-surface bg-brand-canvas px-3 py-1 font-heading text-[11px] font-semibold tracking-[0.12em] text-brand-ink uppercase">
                                <span
                                    className="size-1.5 rounded-full bg-brand-accent"
                                    aria-hidden="true"
                                />
                                {portalLabel}
                            </span>
                        )}
                        {title && (
                            <h1 className="font-heading text-2xl leading-tight font-bold tracking-tight text-balance text-brand-ink sm:text-[28px]">
                                {title}
                            </h1>
                        )}
                        {description && (
                            <p className="max-w-2xl text-sm leading-relaxed text-pretty text-brand-ink-muted">
                                {description}
                            </p>
                        )}
                    </div>

                    {children}
                </section>
            </main>

            <footer className="flex flex-wrap items-center justify-center gap-x-4 gap-y-1 px-4 pb-6 text-center text-xs text-brand-ink-muted sm:px-6">
                <span>MalonStays · Space for Every Story.</span>
                <span aria-hidden="true">·</span>
                <div className="inline-flex items-center gap-3">
                    <Link
                        href={faqs()}
                        className="font-medium transition-colors hover:text-brand-ink"
                    >
                        FAQs
                    </Link>
                    <Link
                        href={terms()}
                        className="font-medium transition-colors hover:text-brand-ink"
                    >
                        Terms
                    </Link>
                    <Link
                        href={privacy()}
                        className="font-medium transition-colors hover:text-brand-ink"
                    >
                        Privacy
                    </Link>
                </div>
            </footer>
        </div>
    );
}
