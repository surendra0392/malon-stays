import type { CSSProperties } from 'react';
import { useState } from 'react';
import { MALON_BRAND, MALON_BRAND_ASSETS } from '@/config/brand-assets';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';

export { MALON_BRAND, MALON_BRAND_ASSETS };

export type BrandLogoVariant = 'primary' | 'horizontal' | 'stacked' | 'icon';
export type BrandLogoTone = 'light' | 'dark';
export type BrandLogoSize = 'sm' | 'md' | 'lg';

type BrandLogoProps = {
    variant?: BrandLogoVariant;
    tone?: BrandLogoTone;
    size?: BrandLogoSize;
    width?: number | string;
    height?: number | string;
    alt?: string;
    portalLabel?: string;
    showTagline?: boolean;
    loading?: 'eager' | 'lazy';
    assetSrc?: string;
    className?: string;
};

const sizeMap: Record<
    BrandLogoSize,
    {
        horizontalHeight: string;
        primaryHeight: string;
        badge: string;
        icon: string;
        iconText: string;
        tagline: string;
    }
> = {
    sm: {
        horizontalHeight: 'h-6 sm:h-7',
        primaryHeight: 'h-9 sm:h-10',
        badge: 'text-[10px] px-2 py-0.5',
        icon: 'size-8',
        iconText: 'text-xs',
        tagline: 'text-xs',
    },
    md: {
        horizontalHeight: 'h-7 sm:h-8',
        primaryHeight: 'h-11 sm:h-12',
        badge: 'text-[11px] px-2.5 py-0.5',
        icon: 'size-9',
        iconText: 'text-sm',
        tagline: 'text-xs',
    },
    lg: {
        horizontalHeight: 'h-9 sm:h-10',
        primaryHeight: 'h-12 sm:h-14',
        badge: 'text-xs px-3 py-1',
        icon: 'size-11',
        iconText: 'text-base',
        tagline: 'text-sm',
    },
};

export default function BrandLogo({
    variant = 'horizontal',
    tone,
    size = 'md',
    width,
    height,
    alt = MALON_BRAND.name,
    portalLabel,
    showTagline = false,
    loading = 'eager',
    assetSrc,
    className,
}: BrandLogoProps) {
    const { resolvedAppearance } = useAppearance();
    const [imageFailed, setImageFailed] = useState(false);

    const autoTheme = tone === undefined && !assetSrc;
    const isDarkSurface =
        tone !== undefined ? tone === 'dark' : resolvedAppearance === 'dark';
    const styles = sizeMap[size];
    const hasCustomBox = width !== undefined || height !== undefined;
    const boxStyle: CSSProperties | undefined = hasCustomBox
        ? { width, height }
        : undefined;

    // On light backgrounds when tagline lockup is requested (`primary` or tagline-less `stacked`),
    // use the approved Main Logo which already includes the official tagline cleanly.
    const lightTaglineAsset =
        variant === 'primary' || (variant === 'stacked' && showTagline);
    const useMainTaglineAsset =
        !assetSrc && !isDarkSurface && lightTaglineAsset;

    const lightImageSrc =
        variant === 'icon'
            ? MALON_BRAND_ASSETS.symbolLight
            : lightTaglineAsset
              ? MALON_BRAND_ASSETS.primaryMainLogo
              : MALON_BRAND_ASSETS.lightHorizontal;

    const darkImageSrc =
        variant === 'icon'
            ? MALON_BRAND_ASSETS.symbolDark
            : MALON_BRAND_ASSETS.darkHorizontal;

    const configuredImageSrc =
        assetSrc ?? (isDarkSurface ? darkImageSrc : lightImageSrc);

    const intrinsicWidth =
        variant === 'icon' ? 512 : useMainTaglineAsset ? 1400 : 1200;
    const intrinsicHeight =
        variant === 'icon' ? 512 : useMainTaglineAsset ? 241 : 188;

    if (variant === 'icon') {
        if (!imageFailed) {
            return (
                <span
                    style={boxStyle}
                    data-brand-asset-slot="icon"
                    className={cn(
                        'inline-flex shrink-0 items-center justify-center',
                        className,
                    )}
                >
                    {autoTheme ? (
                        <>
                            <img
                                src={MALON_BRAND_ASSETS.symbolLight}
                                alt={alt}
                                width={typeof width === 'number' ? width : 36}
                                height={
                                    typeof height === 'number' ? height : 36
                                }
                                loading={loading}
                                decoding="async"
                                onError={() => setImageFailed(true)}
                                className={cn(
                                    'shrink-0 object-contain select-none dark:hidden',
                                    hasCustomBox
                                        ? 'h-full w-full'
                                        : styles.icon,
                                )}
                            />
                            <img
                                src={MALON_BRAND_ASSETS.symbolDark}
                                alt={alt}
                                width={typeof width === 'number' ? width : 36}
                                height={
                                    typeof height === 'number' ? height : 36
                                }
                                loading={loading}
                                decoding="async"
                                onError={() => setImageFailed(true)}
                                className={cn(
                                    'hidden shrink-0 object-contain select-none dark:block',
                                    hasCustomBox
                                        ? 'h-full w-full'
                                        : styles.icon,
                                )}
                            />
                        </>
                    ) : (
                        <img
                            src={configuredImageSrc}
                            alt={alt}
                            width={typeof width === 'number' ? width : 36}
                            height={typeof height === 'number' ? height : 36}
                            loading={loading}
                            decoding="async"
                            onError={() => setImageFailed(true)}
                            className={cn(
                                'shrink-0 object-contain select-none',
                                hasCustomBox ? 'h-full w-full' : styles.icon,
                            )}
                        />
                    )}
                </span>
            );
        }

        return (
            <span
                role="img"
                aria-label={alt}
                style={boxStyle}
                className={cn(
                    'inline-flex shrink-0 items-center justify-center rounded-lg font-heading font-bold tracking-tight select-none',
                    hasCustomBox ? 'h-full w-full' : styles.icon,
                    styles.iconText,
                    autoTheme
                        ? 'bg-malon-charcoal text-malon-ivory dark:bg-malon-sand dark:text-malon-charcoal'
                        : isDarkSurface
                          ? 'bg-malon-sand text-malon-charcoal'
                          : 'bg-malon-charcoal text-malon-ivory',
                    className,
                )}
            >
                ms
            </span>
        );
    }

    const renderTaglineText = autoTheme
        ? showTagline
        : showTagline && !useMainTaglineAsset;

    return (
        <div
            style={boxStyle}
            data-brand-asset-slot={variant}
            className={cn(
                'inline-flex max-w-full',
                variant === 'stacked' || renderTaglineText
                    ? 'flex-col items-start gap-1.5'
                    : 'flex-wrap items-center gap-2.5',
                className,
            )}
        >
            <div className="inline-flex max-w-full flex-wrap items-center gap-2.5">
                {!imageFailed ? (
                    autoTheme ? (
                        <>
                            <img
                                src={lightImageSrc}
                                alt={alt}
                                width={
                                    typeof width === 'number'
                                        ? width
                                        : lightTaglineAsset
                                          ? 1400
                                          : 1200
                                }
                                height={
                                    typeof height === 'number'
                                        ? height
                                        : lightTaglineAsset
                                          ? 241
                                          : 188
                                }
                                loading={loading}
                                decoding="async"
                                onError={() => setImageFailed(true)}
                                className={cn(
                                    'w-auto max-w-full object-contain select-none dark:hidden',
                                    hasCustomBox
                                        ? 'max-h-full'
                                        : lightTaglineAsset
                                          ? styles.primaryHeight
                                          : styles.horizontalHeight,
                                )}
                            />
                            <img
                                src={darkImageSrc}
                                alt={alt}
                                width={typeof width === 'number' ? width : 1200}
                                height={
                                    typeof height === 'number' ? height : 188
                                }
                                loading={loading}
                                decoding="async"
                                onError={() => setImageFailed(true)}
                                className={cn(
                                    'hidden w-auto max-w-full object-contain select-none dark:block',
                                    hasCustomBox
                                        ? 'max-h-full'
                                        : styles.horizontalHeight,
                                )}
                            />
                        </>
                    ) : (
                        <img
                            src={configuredImageSrc}
                            alt={alt}
                            width={
                                typeof width === 'number'
                                    ? width
                                    : intrinsicWidth
                            }
                            height={
                                typeof height === 'number'
                                    ? height
                                    : intrinsicHeight
                            }
                            loading={loading}
                            decoding="async"
                            onError={() => setImageFailed(true)}
                            className={cn(
                                'w-auto max-w-full object-contain select-none',
                                hasCustomBox
                                    ? 'max-h-full'
                                    : useMainTaglineAsset
                                      ? styles.primaryHeight
                                      : styles.horizontalHeight,
                            )}
                        />
                    )
                ) : (
                    <span
                        aria-label={alt}
                        className={cn(
                            'font-heading text-xl font-bold tracking-[-0.03em] lowercase select-none',
                            autoTheme
                                ? 'text-malon-charcoal dark:text-malon-ivory'
                                : isDarkSurface
                                  ? 'text-malon-ivory'
                                  : 'text-malon-charcoal',
                        )}
                    >
                        {MALON_BRAND.wordmark}
                    </span>
                )}

                {portalLabel && (
                    <span
                        className={cn(
                            'rounded-full border font-heading font-semibold tracking-wide uppercase',
                            styles.badge,
                            autoTheme
                                ? 'border-malon-taupe bg-malon-sand text-malon-charcoal dark:border-malon-taupe/40'
                                : isDarkSurface
                                  ? 'border-malon-taupe/40 bg-malon-sand text-malon-charcoal'
                                  : 'border-malon-taupe bg-malon-sand text-malon-charcoal',
                        )}
                    >
                        {portalLabel}
                    </span>
                )}
            </div>

            {renderTaglineText && (
                <p
                    className={cn(
                        'leading-snug font-medium',
                        styles.tagline,
                        autoTheme
                            ? lightTaglineAsset
                                ? 'hidden text-malon-taupe dark:block'
                                : 'text-malon-muted dark:text-malon-taupe'
                            : isDarkSurface
                              ? 'text-malon-taupe'
                              : 'text-malon-muted',
                    )}
                >
                    {MALON_BRAND.tagline}
                </p>
            )}
        </div>
    );
}
