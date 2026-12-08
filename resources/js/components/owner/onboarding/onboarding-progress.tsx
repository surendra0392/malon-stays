import { Link } from '@inertiajs/react';
import { CheckCircle2, Circle, ClipboardCheck, FileCheck2 } from 'lucide-react';
import { cn } from '@/lib/utils';
import {
    businessProfile,
    cities,
    documents,
    index as onboardingIndex,
    review,
    status as statusRoute,
} from '@/routes/owner/onboarding';
import type { OnboardingWorkflowStep } from '@/types';

type OnboardingProgressProps = {
    steps: OnboardingWorkflowStep[];
    currentStepKey: string;
    isEditable?: boolean;
};

const stepRouteMap: Record<string, string> = {
    account_verification: onboardingIndex.url(),
    business_profile: businessProfile.url(),
    operating_cities: cities.url(),
    documents: documents.url(),
    review: review.url(),
};

export function OnboardingProgress({
    steps,
    currentStepKey,
    isEditable = true,
}: OnboardingProgressProps) {
    const isStatusView = currentStepKey === 'status';

    return (
        <nav
            aria-label="Partner onboarding steps"
            className="space-y-3 rounded-2xl border border-brand-surface/80 bg-white p-3 shadow-malon-card sm:p-4 dark:border-border dark:bg-card"
        >
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-brand-surface/75 pb-3 dark:border-border">
                <div className="inline-flex flex-wrap items-center gap-1.5 rounded-xl bg-brand-canvas/65 p-1 dark:bg-muted/50">
                    <Link
                        href={onboardingIndex.url()}
                        className={cn(
                            'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 font-heading text-xs font-semibold transition-colors',
                            !isStatusView
                                ? 'bg-brand-ink text-brand-canvas shadow-2xs dark:bg-malon-sand dark:text-malon-charcoal'
                                : 'text-brand-ink-muted hover:text-brand-ink dark:text-muted-foreground dark:hover:text-foreground',
                        )}
                    >
                        <ClipboardCheck
                            className="size-3.5"
                            aria-hidden="true"
                        />
                        <span>Application Setup</span>
                    </Link>
                    <Link
                        href={statusRoute.url()}
                        className={cn(
                            'inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 font-heading text-xs font-semibold transition-colors',
                            isStatusView
                                ? 'bg-brand-ink text-brand-canvas shadow-2xs dark:bg-malon-sand dark:text-malon-charcoal'
                                : 'text-brand-ink-muted hover:text-brand-ink dark:text-muted-foreground dark:hover:text-foreground',
                        )}
                    >
                        <FileCheck2 className="size-3.5" aria-hidden="true" />
                        <span>Status &amp; Timeline</span>
                    </Link>
                </div>

                <span className="font-heading text-xs font-semibold text-brand-ink-muted dark:text-muted-foreground">
                    {steps.filter((s) => s.completed).length} of {steps.length}{' '}
                    steps completed
                </span>
            </div>

            <ol className="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                {steps.map((step) => {
                    const isCurrent = step.key === currentStepKey;
                    const href =
                        stepRouteMap[step.key] ?? onboardingIndex.url();
                    const canNavigate =
                        isEditable ||
                        step.key === 'account_verification' ||
                        step.key === 'review';

                    const content = (
                        <div className="flex min-w-0 items-start gap-2.5">
                            <span
                                className={cn(
                                    'mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-full font-heading text-xs font-bold',
                                    step.completed
                                        ? 'bg-status-success-bg text-status-success-fg'
                                        : isCurrent
                                          ? 'bg-malon-charcoal text-malon-ivory dark:bg-malon-sand dark:text-malon-charcoal'
                                          : 'border border-brand-surface bg-brand-canvas text-brand-ink-muted dark:border-border dark:bg-muted dark:text-muted-foreground',
                                )}
                            >
                                {step.completed ? (
                                    <CheckCircle2
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                ) : isCurrent ? (
                                    step.number
                                ) : (
                                    <Circle
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                )}
                            </span>
                            <div className="min-w-0 flex-1">
                                <p className="truncate font-heading text-xs font-semibold text-brand-ink dark:text-foreground">
                                    Step {step.number} · {step.title}
                                </p>
                                <p className="mt-0.5 line-clamp-2 text-[11px] leading-snug text-brand-ink-muted dark:text-muted-foreground">
                                    {step.description}
                                </p>
                            </div>
                        </div>
                    );

                    return (
                        <li key={step.key} className="min-w-0">
                            {canNavigate ? (
                                <Link
                                    href={href}
                                    aria-current={
                                        isCurrent ? 'step' : undefined
                                    }
                                    className={cn(
                                        'block h-full rounded-xl border px-3 py-2.5 transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                        isCurrent
                                            ? 'border-brand-accent bg-brand-canvas/85 shadow-2xs dark:border-brand-accent dark:bg-brand-accent/15'
                                            : 'border-brand-surface/70 bg-white hover:border-brand-warm hover:bg-brand-canvas/40 dark:border-border dark:bg-card dark:hover:border-brand-accent/40 dark:hover:bg-accent/70',
                                    )}
                                >
                                    {content}
                                </Link>
                            ) : (
                                <div
                                    aria-current={
                                        isCurrent ? 'step' : undefined
                                    }
                                    className={cn(
                                        'h-full rounded-xl border px-3 py-2.5',
                                        isCurrent
                                            ? 'border-brand-warm bg-brand-canvas/60 dark:border-brand-accent/50 dark:bg-brand-accent/12'
                                            : 'border-brand-surface/70 bg-brand-surface/20 opacity-85 dark:border-border dark:bg-muted/40',
                                    )}
                                >
                                    {content}
                                </div>
                            )}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}
