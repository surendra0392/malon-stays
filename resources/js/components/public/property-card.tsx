import { formatMoney } from '@/lib/currency';
import { Link, router, usePage } from '@inertiajs/react';
import { ArrowUpRight, Heart, Layers, MapPin, Star } from 'lucide-react';
import type { ComponentProps } from 'react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import BrandLogo from '@/components/brand/brand-logo';
import { AmenityList } from '@/components/public/amenity-list';
import {
    FoodInclusionStatus,
    type FoodInclusion,
} from '@/components/public/food-inclusion-status';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { isComparing, subscribeToCompare, toggleCompare } from '@/lib/compare';
import { cn } from '@/lib/utils';
import {
    isWishlisted,
    subscribeToWishlist,
    toggleWishlist,
} from '@/lib/wishlist';
import { login } from '@/routes';
import type { PublicAmenityItem } from '@/types/public-search';

export type PublicPropertyCardData = {
    id?: number;
    name: string;
    slug: string;
    category?: string | null;
    city?: string | null;
    locality?: string | null;
    genderEligibility?: string | null;
    imageUrl?: string | null;
    imageAlt?: string | null;
    food: FoodInclusion;
    amenities?: PublicAmenityItem[];
    amenityMoreCount?: number;
    roomTypes?: string[];
    price?: {
        amountMinor: number;
        totalMinor?: number | null;
        currency?: string;
        rateLabel: string;
        totalLabel?: string | null;
    } | null;
    rating?: number | null;
    reviewCount?: number;
    distanceKm?: number | null;
    distanceLabel?: string | null;
};

type PropertyCardProps = {
    property: PublicPropertyCardData;
    href: ComponentProps<typeof Link>['href'];
    layout?: 'horizontal' | 'vertical';
    className?: string;
    initialWishlisted?: boolean;
    onWishlistRemove?: () => void;
};

function FemaleGenderIcon({ className }: { className?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2.2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden="true"
        >
            <circle cx="12" cy="8" r="5" />
            <path d="M12 13v8" />
            <path d="M9 17h6" />
        </svg>
    );
}

function MaleGenderIcon({ className }: { className?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2.2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden="true"
        >
            <circle cx="10" cy="14" r="5" />
            <path d="M19 5l-5.4 5.4" />
            <path d="M19 5h-5" />
            <path d="M19 5v5" />
        </svg>
    );
}

function BothGenderIcon({ className }: { className?: string }) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
            strokeLinejoin="round"
            className={className}
            aria-hidden="true"
        >
            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
            <circle cx="9" cy="7" r="4" />
            <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
            <path d="M16 3.13a4 4 0 0 1 0 7.75" />
        </svg>
    );
}

function renderGenderBadge(genderEligibility?: string | null) {
    if (!genderEligibility) return null;
    const lower = genderEligibility.toLowerCase();

    if (lower.includes('female') || lower.includes('women')) {
        return (
            <span className="malon-gender-badge-female inline-flex items-center gap-1 rounded-full border border-pink-200/90 bg-pink-50 px-2.5 py-0.5 text-[11px] font-semibold text-pink-700 dark:border-pink-800/60 dark:bg-pink-950/40 dark:text-pink-200">
                <FemaleGenderIcon className="size-3.5 shrink-0 text-pink-600 dark:text-pink-300" />
                <span>Female Only</span>
            </span>
        );
    }

    if (lower.includes('male') || lower.includes('men')) {
        return (
            <span className="malon-gender-badge-male inline-flex items-center gap-1 rounded-full border border-sky-200/90 bg-sky-50 px-2.5 py-0.5 text-[11px] font-semibold text-sky-700 dark:border-sky-800/60 dark:bg-sky-950/40 dark:text-sky-200">
                <MaleGenderIcon className="size-3.5 shrink-0 text-sky-600 dark:text-sky-300" />
                <span>Male Only</span>
            </span>
        );
    }

    return (
        <span className="malon-gender-badge-both inline-flex items-center gap-1 rounded-full border border-malon-sand bg-malon-ivory-subtle px-2.5 py-0.5 text-[11px] font-semibold text-malon-charcoal dark:border-border dark:bg-muted dark:text-malon-sand">
            <BothGenderIcon className="size-3.5 shrink-0" />
            <span>
                {lower.includes('all')
                    ? 'All Genders'
                    : 'Men & Women (Separate)'}
            </span>
        </span>
    );
}

export function PropertyCard({
    property,
    href,
    layout = 'horizontal',
    className,
    initialWishlisted = false,
    onWishlistRemove,
}: PropertyCardProps) {
    const page = usePage();
    const isAuthenticated = Boolean(page.props.auth?.user);
    const serverWishlisted =
        isAuthenticated &&
        typeof property.id === 'number' &&
        Array.isArray(page.props.wishlistIds) &&
        page.props.wishlistIds.includes(property.id);
    const resolvedHref =
        typeof href === 'object' && href !== null && 'url' in href
            ? (href as { url: string }).url
            : (href as string);

    const hasRating =
        property.rating != null && (property.reviewCount ?? 0) > 0;
    const uniqueRoomTypes = property.roomTypes
        ? Array.from(new Set(property.roomTypes))
        : [];
    const visibleRoomTypes = uniqueRoomTypes.slice(0, 3);
    const extraRoomTypesCount = Math.max(
        0,
        uniqueRoomTypes.length - visibleRoomTypes.length,
    );

    const [wishlisted, setWishlisted] = useState(
        () => isAuthenticated && (initialWishlisted || serverWishlisted),
    );
    const [justWishlisted, setJustWishlisted] = useState(false);
    const [comparing, setComparing] = useState(false);
    const [imageError, setImageError] = useState(false);

    useEffect(() => {
        setImageError(false);
    }, [property.imageUrl]);

    useEffect(() => {
        if (!isAuthenticated) {
            setWishlisted(false);
        } else if (typeof property.id === 'number') {
            setWishlisted(initialWishlisted || serverWishlisted);
        }
        setComparing(isComparing(property.slug));

        const unsubWishlist = subscribeToWishlist((e) => {
            if (!isAuthenticated) {
                setWishlisted(false);
                return;
            }
            if (typeof property.id !== 'number') {
                return;
            }
            if (e.detail.propertyId === property.id) {
                setWishlisted(e.detail.wishlisted);
            } else if (e.detail.propertyId === 0) {
                setWishlisted(isWishlisted(property.id));
            }
        });
        const unsubCompare = subscribeToCompare((e) => {
            setComparing(
                e.detail.items.some((item) => item.slug === property.slug),
            );
        });

        return () => {
            unsubWishlist();
            unsubCompare();
        };
    }, [
        isAuthenticated,
        property.id,
        property.slug,
        initialWishlisted,
        serverWishlisted,
    ]);

    return (
        <article
            className={cn(
                'group overflow-hidden rounded-2xl border border-border bg-card shadow-malon-card transition-all duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] hover:-translate-y-1 hover:border-malon-taupe hover:shadow-malon-soft',
                layout === 'horizontal' &&
                    'grid md:grid-cols-[minmax(16.5rem,0.82fr)_minmax(0,1.45fr)]',
                className,
            )}
        >
            <div className="relative">
                <Link
                    href={resolvedHref}
                    className={cn(
                        'relative block overflow-hidden bg-muted/60 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset',
                        layout === 'horizontal'
                            ? 'aspect-4/3 md:aspect-auto md:h-full md:min-h-[16.5rem]'
                            : 'aspect-4/3',
                    )}
                    aria-label={`View ${property.name}`}
                >
                    {property.imageUrl && !imageError ? (
                        <img
                            src={property.imageUrl}
                            alt={
                                property.imageAlt ||
                                `${property.name} accommodation`
                            }
                            width={800}
                            height={600}
                            className="malon-image-zoom h-full w-full object-cover"
                            loading="lazy"
                            decoding="async"
                            onError={() => setImageError(true)}
                        />
                    ) : (
                        <div className="flex h-full min-h-56 flex-col items-center justify-center gap-2.5 bg-[var(--surface-elevated)] p-4 text-center">
                            <div className="opacity-70 transition-opacity duration-300 group-hover:opacity-95">
                                <BrandLogo variant="icon" size="md" />
                            </div>
                            <span className="font-heading text-xs font-semibold text-muted-foreground">
                                Property image coming soon
                            </span>
                        </div>
                    )}
                    {property.category && (
                        <Badge className="absolute top-3.5 left-3.5 border border-white/25 bg-[#2E2A26]/85 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur-md">
                            {property.category}
                        </Badge>
                    )}
                </Link>

                <button
                    type="button"
                    onClick={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        if (!isAuthenticated) {
                            toast.info(
                                'Please log in to save stays to your wishlist.',
                            );
                            router.visit(login().url);
                            return;
                        }
                        if (onWishlistRemove) {
                            setWishlisted(false);
                            onWishlistRemove();
                            return;
                        }
                        if (property.id) {
                            const next = toggleWishlist(
                                property.id,
                                property.slug,
                                { syncServer: true },
                            );
                            setWishlisted(next);
                            if (next) {
                                setJustWishlisted(true);
                                setTimeout(() => setJustWishlisted(false), 450);
                            }
                        }
                    }}
                    aria-label={
                        wishlisted
                            ? `Remove ${property.name} from wishlist`
                            : `Save ${property.name} to wishlist`
                    }
                    className={cn(
                        'absolute top-3.5 right-3.5 z-10 flex size-9 cursor-pointer items-center justify-center rounded-full border border-border/80 bg-card/90 shadow-xs backdrop-blur-md transition-transform duration-200 hover:scale-105 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none active:scale-95',
                        wishlisted
                            ? 'text-malon-sage dark:text-malon-sand'
                            : 'text-foreground/75 hover:text-malon-sage dark:hover:text-malon-sand',
                    )}
                >
                    <Heart
                        className={cn(
                            'size-4.5 transition-all duration-300',
                            wishlisted &&
                                'fill-malon-sage text-malon-sage dark:fill-malon-sand dark:text-malon-sand',
                            justWishlisted && 'animate-heart-pop',
                        )}
                        aria-hidden="true"
                    />
                </button>
            </div>

            {layout === 'horizontal' ? (
                /* List View Layout */
                <div className="flex min-w-0 flex-col justify-between gap-5 p-5 sm:p-6">
                    <div className="space-y-3.5">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div className="min-w-0 space-y-2">
                                <div className="flex flex-wrap items-center gap-2">
                                    {renderGenderBadge(
                                        property.genderEligibility,
                                    )}
                                    <p className="flex items-center gap-1.5 text-xs font-medium text-muted-foreground sm:text-sm">
                                        <MapPin
                                            className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                                            aria-hidden="true"
                                        />
                                        <span>
                                            {[property.locality, property.city]
                                                .filter(Boolean)
                                                .join(', ')}
                                            {property.distanceLabel && (
                                                <span className="ml-1 font-semibold text-malon-sage dark:text-malon-sand">
                                                    · {property.distanceLabel}
                                                </span>
                                            )}
                                        </span>
                                    </p>
                                </div>

                                <h3 className="font-heading text-lg leading-snug font-bold text-foreground sm:text-xl">
                                    <Link
                                        href={href}
                                        className="rounded-sm transition-colors hover:text-malon-sage focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:hover:text-malon-sand"
                                    >
                                        {property.name}
                                    </Link>
                                </h3>
                            </div>

                            {property.price && (
                                <div className="shrink-0 sm:text-right">
                                    <p className="font-heading text-2xl font-bold text-foreground tabular-nums">
                                        {formatMoney(
                                            property.price.amountMinor,
                                            property.price.currency,
                                        )}
                                    </p>
                                    <p className="text-xs font-medium text-muted-foreground">
                                        {property.price.rateLabel}
                                    </p>
                                    {property.price.totalMinor != null &&
                                        property.price.totalLabel && (
                                            <p className="mt-1 text-xs font-semibold text-foreground tabular-nums">
                                                {property.price.totalLabel}{' '}
                                                {formatMoney(
                                                    property.price.totalMinor,
                                                    property.price.currency,
                                                )}
                                            </p>
                                        )}
                                </div>
                            )}
                        </div>

                        {visibleRoomTypes.length > 0 && (
                            <div className="flex flex-wrap items-center gap-1.5">
                                {visibleRoomTypes.map((roomLabel) => (
                                    <span
                                        key={roomLabel}
                                        className="rounded-lg border border-border bg-[var(--surface-elevated)] px-2.5 py-0.5 text-[11px] font-semibold text-foreground"
                                    >
                                        {roomLabel}
                                    </span>
                                ))}
                                {extraRoomTypesCount > 0 && (
                                    <span className="text-[11px] font-medium text-muted-foreground">
                                        +{extraRoomTypesCount} more
                                    </span>
                                )}
                            </div>
                        )}

                        <FoodInclusionStatus
                            food={property.food}
                            compact
                            showLabel={true}
                        />

                        <AmenityList
                            amenities={property.amenities ?? []}
                            variant="compact"
                            limit={3}
                            moreCount={property.amenityMoreCount}
                            emptyMessage="Amenities not listed yet."
                        />
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-4">
                        {hasRating ? (
                            <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                <Star
                                    className="size-4 fill-malon-sage text-malon-sage dark:fill-malon-sand dark:text-malon-sand"
                                    aria-hidden="true"
                                />
                                <strong className="font-heading text-sm font-bold text-foreground tabular-nums">
                                    {Number(property.rating).toFixed(1)}
                                </strong>
                                <span>
                                    ({property.reviewCount}{' '}
                                    {property.reviewCount === 1
                                        ? 'review'
                                        : 'reviews'}
                                    )
                                </span>
                            </p>
                        ) : (
                            <span className="inline-flex items-center rounded-full bg-[var(--surface-elevated)] px-2.5 py-1 text-[11px] font-semibold text-muted-foreground">
                                New listing
                            </span>
                        )}

                        <div className="flex items-center gap-2">
                            <Button
                                type="button"
                                variant={comparing ? 'plum' : 'outline'}
                                size="sm"
                                onClick={(e) => {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    const next = toggleCompare(property);
                                    setComparing(next);
                                }}
                                className="h-9 gap-1.5 rounded-xl px-3.5 text-xs font-semibold"
                            >
                                <Layers
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                <span>
                                    {comparing ? 'Comparing' : 'Compare'}
                                </span>
                            </Button>

                            <Button
                                variant="plum"
                                size="sm"
                                asChild
                                className="h-9 gap-1.5 rounded-xl px-4 text-xs font-semibold"
                            >
                                <Link href={resolvedHref}>
                                    <span>View stay</span>
                                    <ArrowUpRight
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            ) : (
                /* Grid View Layout */
                <div className="flex min-w-0 flex-1 flex-col justify-between gap-4 p-5">
                    <div className="space-y-3.5">
                        <div className="space-y-2">
                            <div className="flex flex-wrap items-center gap-2">
                                {renderGenderBadge(property.genderEligibility)}
                                <p className="flex min-w-0 items-center gap-1 text-xs text-muted-foreground">
                                    <MapPin
                                        className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                                        aria-hidden="true"
                                    />
                                    <span className="truncate font-medium">
                                        {[property.locality, property.city]
                                            .filter(Boolean)
                                            .join(', ')}
                                        {property.distanceLabel && (
                                            <span className="ml-1 font-semibold text-malon-sage dark:text-malon-sand">
                                                · {property.distanceLabel}
                                            </span>
                                        )}
                                    </span>
                                </p>
                            </div>

                            <h3 className="font-heading text-base leading-snug font-bold text-foreground sm:text-lg">
                                <Link
                                    href={href}
                                    className="rounded-sm transition-colors hover:text-malon-sage focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none dark:hover:text-malon-sand"
                                >
                                    {property.name}
                                </Link>
                            </h3>

                            {property.price && (
                                <div className="flex flex-wrap items-baseline gap-1.5 pt-0.5">
                                    <span className="font-heading text-xl font-bold text-foreground tabular-nums">
                                        {formatMoney(
                                            property.price.amountMinor,
                                            property.price.currency,
                                        )}
                                    </span>
                                    <span className="text-xs font-medium text-muted-foreground">
                                        {property.price.rateLabel}
                                    </span>
                                </div>
                            )}
                        </div>

                        <FoodInclusionStatus
                            food={property.food}
                            compact
                            showLabel={false}
                        />

                        <AmenityList
                            amenities={property.amenities ?? []}
                            variant="icons-only"
                            limit={4}
                            moreCount={property.amenityMoreCount}
                            emptyMessage="Amenities coming soon."
                        />
                    </div>

                    <div className="space-y-3 border-t border-border pt-3.5">
                        {hasRating ? (
                            <p className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                <Star
                                    className="size-3.5 fill-malon-sage text-malon-sage dark:fill-malon-sand dark:text-malon-sand"
                                    aria-hidden="true"
                                />
                                <strong className="font-heading font-bold text-foreground tabular-nums">
                                    {Number(property.rating).toFixed(1)}
                                </strong>
                                <span>
                                    ({property.reviewCount}{' '}
                                    {property.reviewCount === 1
                                        ? 'review'
                                        : 'reviews'}
                                    )
                                </span>
                            </p>
                        ) : (
                            <span className="inline-flex items-center rounded-full bg-[var(--surface-elevated)] px-2.5 py-0.5 text-[11px] font-semibold text-muted-foreground">
                                New listing
                            </span>
                        )}

                        <div className="grid grid-cols-2 gap-2">
                            <Button
                                type="button"
                                variant={comparing ? 'plum' : 'outline'}
                                size="sm"
                                onClick={(e) => {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    const next = toggleCompare(property);
                                    setComparing(next);
                                }}
                                className="h-9 w-full gap-1.5 rounded-xl text-xs font-semibold"
                            >
                                <Layers
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                <span>{comparing ? 'Added' : 'Compare'}</span>
                            </Button>

                            <Button
                                variant="plum"
                                size="sm"
                                asChild
                                className="h-9 w-full gap-1.5 rounded-xl text-xs font-semibold"
                            >
                                <Link href={resolvedHref}>
                                    <span>View stay</span>
                                    <ArrowUpRight
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                </Link>
                            </Button>
                        </div>
                    </div>
                </div>
            )}
        </article>
    );
}
