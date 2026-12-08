import { Link, type InertiaLinkProps } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import { Button } from '@/components/ui/button';
import type { MascotAssetId } from '@/config/mascot-assets';
import { cn } from '@/lib/utils';

type CtaAction = {
    label: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

type PublicCtaBandProps = {
    eyebrow?: string;
    title: string;
    description?: string;
    mascotVariant?: MascotAssetId;
    primaryAction: CtaAction;
    secondaryAction?: CtaAction;
    className?: string;
};

export function PublicCtaBand({
    eyebrow,
    title,
    description,
    mascotVariant,
    primaryAction,
    secondaryAction,
    className,
}: PublicCtaBandProps) {
    return (
        <div
            className={cn(
                'flex flex-col items-start justify-between gap-6 rounded-[24px] border border-transparent bg-malon-charcoal p-7 text-malon-ivory shadow-malon-soft sm:p-10 lg:flex-row lg:items-center lg:p-12 dark:border-[#544C44] dark:bg-malon-charcoal-deep',
                className,
            )}
        >
            <div className="flex flex-col gap-5 sm:flex-row sm:items-center">
                {mascotVariant && (
                    <MascotIllustration
                        variant={mascotVariant}
                        size="sm"
                        decorative
                        className="hidden shrink-0 sm:inline-flex"
                    />
                )}
                <div className="max-w-2xl space-y-2">
                    {eyebrow && (
                        <p className="font-display text-xs font-semibold tracking-wider text-malon-sand uppercase">
                            {eyebrow}
                        </p>
                    )}
                    <h2 className="font-display text-xl leading-tight font-bold tracking-tight text-balance text-white sm:text-2xl lg:text-[28px]">
                        {title}
                    </h2>
                    {description && (
                        <p className="max-w-[60ch] text-sm leading-relaxed text-pretty text-malon-ivory/80 sm:text-base">
                            {description}
                        </p>
                    )}
                </div>
            </div>

            <div className="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:flex-wrap lg:shrink-0">
                <Button size="lg" variant="secondary" asChild>
                    <Link href={primaryAction.href}>
                        <span>{primaryAction.label}</span>
                        <ArrowRight className="size-4" aria-hidden="true" />
                    </Link>
                </Button>

                {secondaryAction && (
                    <Button
                        variant="outline"
                        size="lg"
                        className="border-white/35 bg-transparent text-malon-ivory hover:bg-white/10 hover:text-white"
                        asChild
                    >
                        <Link href={secondaryAction.href}>
                            <span>{secondaryAction.label}</span>
                        </Link>
                    </Button>
                )}
            </div>
        </div>
    );
}
