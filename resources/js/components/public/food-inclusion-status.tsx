import { CircleCheck, CircleMinus, Utensils } from 'lucide-react';
import { cn } from '@/lib/utils';

export type FoodInclusion = {
    food_provided: boolean;
    breakfast_included: boolean;
    lunch_included: boolean;
    dinner_included: boolean;
};

type FoodInclusionStatusProps = {
    food: FoodInclusion;
    compact?: boolean;
    showLabel?: boolean;
    className?: string;
};

const mealItems: Array<{
    key: keyof FoodInclusion;
    label: string;
}> = [
    { key: 'food_provided', label: 'Food provided' },
    { key: 'breakfast_included', label: 'Breakfast' },
    { key: 'lunch_included', label: 'Lunch' },
    { key: 'dinner_included', label: 'Dinner' },
];

export function FoodInclusionStatus({
    food,
    compact = false,
    showLabel = true,
    className,
}: FoodInclusionStatusProps) {
    if (compact) {
        const includedMeals = mealItems
            .slice(1)
            .filter((item) => food[item.key])
            .map((item) => item.label);

        return (
            <div
                className={cn(
                    'flex items-center gap-2 text-brand-ink',
                    className,
                )}
            >
                <span
                    className={cn(
                        'flex size-6 shrink-0 items-center justify-center rounded-full',
                        food.food_provided
                            ? 'bg-brand-emerald/14 text-brand-emerald'
                            : 'bg-brand-surface/70 text-brand-ink-subtle',
                    )}
                >
                    <Utensils className="size-3" aria-hidden="true" />
                </span>
                <span className="leading-snug">
                    {showLabel ? (
                        <span className="text-xs sm:text-sm">
                            <strong className="font-heading font-semibold">
                                {food.food_provided
                                    ? 'Food available'
                                    : 'Food not provided'}
                            </strong>
                            {food.food_provided && includedMeals.length > 0 ? (
                                <span className="text-brand-ink-subtle">
                                    {' '}
                                    · {includedMeals.join(', ')}
                                </span>
                            ) : food.food_provided ? (
                                <span className="text-brand-ink-subtle">
                                    {' '}
                                    · No meals included in base rate
                                </span>
                            ) : null}
                        </span>
                    ) : (
                        <span className="text-[11.5px] leading-tight font-medium text-brand-ink/80">
                            {food.food_provided && includedMeals.length > 0 ? (
                                <span>{includedMeals.join(', ')}</span>
                            ) : food.food_provided ? (
                                <span className="text-brand-ink-subtle">
                                    Food available (on-demand)
                                </span>
                            ) : (
                                <span className="text-brand-ink-subtle">
                                    Food not provided
                                </span>
                            )}
                        </span>
                    )}
                </span>
            </div>
        );
    }

    return (
        <dl
            className={cn(
                'grid gap-2 sm:grid-cols-2 xl:grid-cols-4',
                className,
            )}
        >
            {mealItems.map((item) => {
                const included = food[item.key];
                const Icon = included ? CircleCheck : CircleMinus;

                return (
                    <div
                        key={item.key}
                        className={cn(
                            'grid min-h-11 grid-cols-[auto_1fr] items-center gap-x-2 rounded-xl border px-3 py-2.5',
                            included
                                ? 'border-brand-emerald/35 bg-brand-emerald/10'
                                : 'border-brand-surface bg-brand-surface/25',
                        )}
                    >
                        <Icon
                            className={cn(
                                'row-span-2 size-4 shrink-0',
                                included
                                    ? 'text-brand-emerald'
                                    : 'text-brand-ink-subtle',
                            )}
                            aria-hidden="true"
                        />
                        <dt className="font-heading text-xs font-semibold text-brand-ink">
                            {item.label}
                        </dt>
                        <dd className="text-xs text-brand-ink-subtle">
                            {included ? 'Included' : 'Not included'}
                        </dd>
                    </div>
                );
            })}
        </dl>
    );
}
