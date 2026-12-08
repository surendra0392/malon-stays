import { formatMoney } from '@/lib/currency';
import { Link } from '@inertiajs/react';
import { ArrowUpRight, Check, Layers, MapPin, Utensils, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    clearCompare,
    getCompareItems,
    MAX_COMPARE,
    removeCompareItem,
    subscribeToCompare,
    type CompareItem,
} from '@/lib/compare';
import { show as propertyShow } from '@/routes/public/properties';

export function CompareDrawer() {
    const [items, setItems] = useState<CompareItem[]>([]);
    const [modalOpen, setModalOpen] = useState(false);

    useEffect(() => {
        setItems(getCompareItems());
        const unsub = subscribeToCompare((e) => {
            setItems(e.detail.items);
            if (e.detail.items.length === 0) {
                setModalOpen(false);
            }
        });
        return unsub;
    }, []);

    if (items.length === 0) {
        return null;
    }

    return (
        <>
            {/* Floating Comparison Tray */}
            <div
                role="region"
                aria-label="Property comparison tray"
                className="fixed right-4 bottom-4 left-4 z-40 mx-auto max-w-4xl animate-in duration-300 fade-in slide-in-from-bottom-4"
            >
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-[20px] border border-[#544C44] bg-malon-charcoal p-4 text-malon-ivory shadow-2xl backdrop-blur-md">
                    <div className="flex items-center gap-3">
                        <div className="flex size-10 items-center justify-center rounded-xl bg-malon-sand text-malon-charcoal">
                            <Layers className="size-5" />
                        </div>
                        <div>
                            <p className="font-heading text-sm font-bold text-malon-ivory">
                                Compare Stays ({items.length}/{MAX_COMPARE})
                            </p>
                            <p className="text-xs text-malon-ivory/75">
                                Side-by-side room options, meals, and pricing
                            </p>
                        </div>
                    </div>

                    {/* Property Chips */}
                    <div className="hidden items-center gap-2 md:flex">
                        {items.map((item) => (
                            <div
                                key={item.slug}
                                className="flex items-center gap-1.5 rounded-full border border-white/20 bg-white/10 py-1 pr-1.5 pl-3 text-xs text-malon-ivory"
                            >
                                <span className="max-w-[120px] truncate">
                                    {item.name}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => removeCompareItem(item.slug)}
                                    aria-label={`Remove ${item.name} from comparison`}
                                    className="flex size-5 items-center justify-center rounded-full hover:bg-white/20"
                                >
                                    <X className="size-3" />
                                </button>
                            </div>
                        ))}
                    </div>

                    <div className="flex items-center gap-2">
                        <Button
                            variant="secondary"
                            size="sm"
                            onClick={() => clearCompare()}
                            className="bg-white/15 text-xs text-malon-ivory hover:bg-white/25"
                        >
                            Clear
                        </Button>
                        <Button
                            variant="default"
                            size="sm"
                            onClick={() => setModalOpen(true)}
                            className="bg-malon-sand text-xs font-bold text-malon-charcoal hover:bg-malon-sand/90"
                        >
                            Compare Now
                        </Button>
                    </div>
                </div>
            </div>

            {/* Comparison Dialog / Modal */}
            <Dialog open={modalOpen} onOpenChange={setModalOpen}>
                <DialogContent className="max-h-[90vh] w-[95vw] max-w-6xl overflow-y-auto rounded-[20px] border-border bg-card p-6 text-foreground sm:p-8">
                    <DialogHeader className="border-b border-border pb-4">
                        <DialogTitle className="font-heading text-2xl font-bold text-foreground">
                            Side-by-Side Property Comparison
                        </DialogTitle>
                        <DialogDescription className="text-muted-foreground">
                            Compare meal inclusions, resident policies,
                            amenities, and transparent prices across your
                            selected stays.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="mt-6 overflow-x-auto">
                        <div
                            className="grid min-w-[640px] gap-4"
                            style={{
                                gridTemplateColumns: `160px repeat(${items.length}, minmax(220px, 1fr))`,
                            }}
                        >
                            {/* Header row: Property details */}
                            <div className="self-end pb-2 font-heading text-sm font-semibold text-muted-foreground">
                                Stay Profile
                            </div>
                            {items.map((item) => (
                                <div
                                    key={item.slug}
                                    className="space-y-3 rounded-2xl border border-border bg-[var(--surface-elevated)] p-4 shadow-sm"
                                >
                                    <div className="relative aspect-16/10 overflow-hidden rounded-xl bg-muted">
                                        {item.imageUrl ? (
                                            <img
                                                src={item.imageUrl}
                                                alt={item.name}
                                                className="h-full w-full object-cover"
                                            />
                                        ) : (
                                            <div className="flex h-full items-center justify-center text-xs text-muted-foreground">
                                                Image pending
                                            </div>
                                        )}
                                        {item.category && (
                                            <Badge className="absolute top-2 left-2 text-[10px]">
                                                {item.category}
                                            </Badge>
                                        )}
                                    </div>
                                    <h4 className="line-clamp-1 font-heading text-base font-bold text-foreground">
                                        {item.name}
                                    </h4>
                                    <p className="flex items-center gap-1 text-xs text-muted-foreground">
                                        <MapPin className="size-3 text-malon-sage dark:text-malon-sand" />
                                        {[item.locality, item.city]
                                            .filter(Boolean)
                                            .join(', ')}
                                    </p>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            removeCompareItem(item.slug)
                                        }
                                        className="text-xs font-medium text-malon-sage hover:underline dark:text-malon-sand"
                                    >
                                        Remove from comparison
                                    </button>
                                </div>
                            ))}

                            {/* Row: Price */}
                            <div className="flex items-center border-t border-border py-3 text-xs font-semibold text-foreground">
                                Starting Price
                            </div>
                            {items.map((item) => (
                                <div
                                    key={item.slug}
                                    className="border-t border-border py-3 font-heading text-lg font-bold text-foreground tabular-nums"
                                >
                                    {item.price ? (
                                        <>
                                            {formatMoney(
                                                item.price.amountMinor,
                                                item.price.currency,
                                            )}
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                {item.price.rateLabel}
                                            </span>
                                        </>
                                    ) : (
                                        <span className="text-xs text-muted-foreground">
                                            Pricing upon search
                                        </span>
                                    )}
                                </div>
                            ))}

                            {/* Row: Gender Policy */}
                            <div className="flex items-center border-t border-border py-3 text-xs font-semibold text-foreground">
                                Resident Eligibility
                            </div>
                            {items.map((item) => (
                                <div
                                    key={item.slug}
                                    className="border-t border-border py-3 text-xs text-foreground"
                                >
                                    {item.genderEligibility ||
                                        'All Genders Welcome'}
                                </div>
                            ))}

                            {/* Row: Meals / Food */}
                            <div className="flex items-center border-t border-border py-3 text-xs font-semibold text-foreground">
                                Meal Inclusions
                            </div>
                            {items.map((item) => (
                                <div
                                    key={item.slug}
                                    className="space-y-1 border-t border-border py-3 text-xs"
                                >
                                    <div className="flex items-center gap-1.5 font-medium text-foreground">
                                        <Utensils className="size-3.5 text-malon-sage dark:text-malon-sand" />
                                        {item.food.food_provided
                                            ? 'Meals Provided'
                                            : 'No Meals Included'}
                                    </div>
                                    {item.food.food_provided && (
                                        <p className="text-[11px] text-muted-foreground">
                                            {[
                                                item.food.breakfast_included &&
                                                    'Breakfast',
                                                item.food.lunch_included &&
                                                    'Lunch',
                                                item.food.dinner_included &&
                                                    'Dinner',
                                            ]
                                                .filter(Boolean)
                                                .join(', ') ||
                                                'Meals available on request'}
                                        </p>
                                    )}
                                </div>
                            ))}

                            {/* Row: Amenities */}
                            <div className="flex items-center border-t border-border py-3 text-xs font-semibold text-foreground">
                                Top Amenities
                            </div>
                            {items.map((item) => (
                                <div
                                    key={item.slug}
                                    className="space-y-1 border-t border-border py-3 text-xs"
                                >
                                    {(item.amenities || [])
                                        .slice(0, 4)
                                        .map((a) => (
                                            <div
                                                key={a.id}
                                                className="flex items-center gap-1 text-muted-foreground"
                                            >
                                                <Check className="size-3 text-emerald-600 dark:text-emerald-400" />
                                                <span>{a.name}</span>
                                            </div>
                                        ))}
                                    {(!item.amenities ||
                                        item.amenities.length === 0) && (
                                        <span className="text-[11px] text-muted-foreground">
                                            Standard amenities
                                        </span>
                                    )}
                                </div>
                            ))}

                            {/* Row: Action */}
                            <div className="flex items-center border-t border-border py-4 text-xs font-semibold text-foreground">
                                Action
                            </div>
                            {items.map((item) => (
                                <div
                                    key={item.slug}
                                    className="border-t border-border py-4"
                                >
                                    <Button
                                        variant="plum"
                                        size="sm"
                                        className="w-full"
                                        asChild
                                    >
                                        <Link href={propertyShow(item.slug)}>
                                            View Stay
                                            <ArrowUpRight className="size-3.5" />
                                        </Link>
                                    </Button>
                                </div>
                            ))}
                        </div>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
