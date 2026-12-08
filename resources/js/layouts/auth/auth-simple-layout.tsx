import { Link } from '@inertiajs/react';
import { ArrowLeft, Lock, ShieldCheck } from 'lucide-react';
import BrandLogo from '@/components/brand/brand-logo';
import { ThemeToggle } from '@/components/theme-toggle';
import { useAppearance } from '@/hooks/use-appearance';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title = '',
    description = '',
}: AuthLayoutProps) {
    const { resolvedAppearance } = useAppearance();
    const isDark = resolvedAppearance === 'dark';

    return (
        <div className="malon-admin relative min-h-dvh overflow-x-clip bg-background px-4 py-6 text-foreground sm:px-6 sm:py-8">
            <div
                className="pointer-events-none fixed inset-0 overflow-hidden"
                aria-hidden="true"
            >
                <div className="absolute -top-32 -right-24 size-96 rounded-full bg-brand-accent/8 blur-3xl dark:bg-brand-accent/10" />
                <div className="absolute -bottom-32 -left-24 size-96 rounded-full bg-brand-ink/6 blur-3xl dark:bg-brand-warm/6" />
            </div>

            <div className="relative mx-auto flex min-h-[calc(100dvh-3rem)] max-w-5xl flex-col sm:min-h-[calc(100dvh-4rem)]">
                <header className="flex items-center justify-between gap-4">
                    <Link
                        href={home()}
                        aria-label="MalonStays home"
                        className="rounded-xl focus-visible:outline-brand-accent"
                    >
                        <BrandLogo
                            variant="horizontal"
                            tone={isDark ? 'dark' : 'light'}
                            size="md"
                        />
                    </Link>

                    <div className="flex items-center gap-2.5">
                        <ThemeToggle />
                        <Link
                            href={home()}
                            className="group inline-flex h-9 items-center gap-1.5 rounded-full border border-brand-surface/80 bg-white/90 px-3.5 font-heading text-xs font-semibold text-brand-ink shadow-xs transition-colors hover:border-brand-accent/50 hover:text-brand-accent dark:border-border dark:bg-card/90 dark:text-foreground dark:hover:border-brand-accent/60 dark:hover:text-brand-warm"
                        >
                            <ArrowLeft
                                className="size-3.5 transition-transform group-hover:-translate-x-0.5"
                                aria-hidden="true"
                            />
                            <span>Public website</span>
                        </Link>
                    </div>
                </header>

                <main className="flex flex-1 items-center justify-center py-8 sm:py-12">
                    <section className="relative w-full max-w-[30rem] overflow-hidden rounded-[20px] border border-border bg-card text-card-foreground shadow-malon-soft">
                        <div className="flex h-1.5 w-full" aria-hidden="true">
                            <div className="flex-1 bg-malon-charcoal dark:bg-malon-sand" />
                            <div className="w-24 bg-malon-sage" />
                        </div>

                        <div className="p-6 sm:p-8">
                            <div className="mb-6 space-y-3.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="inline-flex items-center gap-1.5 rounded-full border border-malon-sand bg-malon-ivory-subtle px-3 py-1 font-heading text-[11px] font-semibold tracking-[0.12em] text-malon-charcoal uppercase dark:border-border dark:bg-muted dark:text-malon-sand">
                                        <ShieldCheck
                                            className="size-3.5 text-malon-sage"
                                            aria-hidden="true"
                                        />
                                        <span>Admin Console</span>
                                    </span>

                                    <span className="inline-flex items-center gap-1 font-heading text-[11px] font-medium text-muted-foreground">
                                        <Lock
                                            className="size-3"
                                            aria-hidden="true"
                                        />
                                        <span>TOTP Protected</span>
                                    </span>
                                </div>

                                <div className="space-y-1.5">
                                    {title && (
                                        <h1 className="font-heading text-2xl leading-tight font-bold tracking-tight text-balance text-foreground sm:text-[1.75rem]">
                                            {title}
                                        </h1>
                                    )}
                                    {description && (
                                        <p className="text-sm leading-relaxed text-pretty text-muted-foreground">
                                            {description}
                                        </p>
                                    )}
                                </div>
                            </div>

                            {children}
                        </div>
                    </section>
                </main>

                <footer className="text-center text-xs leading-relaxed text-muted-foreground">
                    MalonStays Administration Console · Isolated admin guard ·
                    Authorised administrators only
                </footer>
            </div>
        </div>
    );
}
