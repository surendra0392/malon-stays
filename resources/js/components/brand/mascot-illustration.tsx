import { useState } from 'react';
import type { MascotAssetId } from '@/config/mascot-assets';
import { resolveMascotAsset } from '@/config/mascot-assets';
import { cn } from '@/lib/utils';

type MascotSize = 'xs' | 'sm' | 'md' | 'lg' | 'feature';

type MascotIllustrationProps = {
    variant: MascotAssetId | (string & {});
    size?: MascotSize;
    alt?: string;
    decorative?: boolean;
    priority?: boolean;
    softBackdrop?: boolean;
    className?: string;
    imgClassName?: string;
};

const SIZE_CLASSES: Record<MascotSize, string> = {
    xs: 'w-20 max-w-full',
    sm: 'w-28 sm:w-32 max-w-full',
    md: 'w-36 sm:w-44 max-w-full',
    lg: 'w-44 sm:w-52 max-w-full',
    feature: 'w-52 sm:w-64 max-w-full',
};

export function MascotIllustration({
    variant,
    size = 'md',
    alt,
    decorative,
    priority = false,
    softBackdrop = false,
    className,
    imgClassName,
}: MascotIllustrationProps) {
    const spec = resolveMascotAsset(variant);
    const [failed, setFailed] = useState(false);

    if (failed) {
        return null;
    }

    const isDecorative =
        decorative ?? (alt === '' ? true : spec.decorativeByDefault);
    const resolvedAlt = isDecorative ? '' : (alt ?? spec.defaultAlt);

    return (
        <div
            data-slot="mascot-illustration"
            data-mascot-id={spec.id}
            aria-hidden={isDecorative ? true : undefined}
            className={cn(
                'relative inline-flex shrink-0 items-center justify-center select-none',
                SIZE_CLASSES[size],
                softBackdrop &&
                    'rounded-3xl bg-radial from-malon-sand/35 via-transparent to-transparent p-2 dark:from-white/[0.06] dark:via-transparent',
                className,
            )}
            style={{ aspectRatio: `${spec.width} / ${spec.height}` }}
        >
            <img
                src={spec.src}
                width={spec.width}
                height={spec.height}
                alt={resolvedAlt}
                loading={priority ? 'eager' : 'lazy'}
                decoding="async"
                fetchPriority={priority ? 'high' : 'low'}
                draggable={false}
                onError={() => setFailed(true)}
                className={cn(
                    'h-full w-full object-contain drop-shadow-[0_10px_22px_rgba(38,31,26,0.08)] motion-safe:transition-opacity motion-safe:duration-300 dark:drop-shadow-[0_12px_24px_rgba(0,0,0,0.34)]',
                    imgClassName,
                )}
            />
        </div>
    );
}
