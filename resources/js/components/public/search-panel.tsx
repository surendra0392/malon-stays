import { router } from '@inertiajs/react';
import {
    CalendarDays,
    MapPin,
    Minus,
    Plus,
    Search,
    UserCheck,
    UsersRound,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useId, useMemo, useState } from 'react';
import {
    LocationAutocomplete,
    type LocationSelection,
} from '@/components/public/location-autocomplete';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { todayIstIso } from '@/lib/stay-timing';
import { cn } from '@/lib/utils';
import { search } from '@/routes/public';
import type { SearchLocationOption } from '@/types/public-search';

export type SearchCityOption = {
    id: number;
    name: string;
};

export type SearchCategoryOption = {
    id: number;
    name: string;
    slug?: string;
};

export type SearchDurationOption = {
    value: string;
    label: string;
};

export type SearchTiming = {
    default_check_in: string;
    default_check_out: string;
    earliest_check_in: string;
    early_check_in_fee_minor: number;
    check_in_min?: string;
    check_in_max?: string;
};

export type SearchDefaults = {
    check_in: string;
    duration_type: string;
    duration_count: number;
    guests: number;
};

type SearchPanelProps = {
    cities: SearchCityOption[];
    locations?: SearchLocationOption[];
    categories?: SearchCategoryOption[];
    durations?: SearchDurationOption[];
    timing: SearchTiming;
    defaults: SearchDefaults;
    initial?: Partial<{
        city: string;
        category: string;
        locality: string;
        locationLabel: string;
        lat: number;
        lng: number;
        checkIn: string;
        durationType: string;
        durationCount: string;
        guests: string;
        genderPreference: string;
    }>;
    compact?: boolean;
    autoLocate?: boolean;
    autoSubmitOnLocate?: boolean;
    onDurationChange?: (duration: string) => void;
    className?: string;
};

const MAX_GUESTS = 20;
const MAX_DURATION_COUNT = 30;

export function SearchPanel({
    cities,
    locations = [],
    defaults,
    initial,
    compact = false,
    autoLocate = true,
    autoSubmitOnLocate = false,
    onDurationChange,
    className,
}: SearchPanelProps) {
    const id = useId();

    const resolveDurationType = (
        value?: string,
    ): 'daily' | 'weekly' | 'monthly' => {
        if (value === 'daily' || value === 'weekly' || value === 'monthly') {
            return value;
        }
        return 'daily';
    };

    // Duration Type tabs: daily | weekly | monthly
    const [durationType, setDurationType] = useState<
        'daily' | 'weekly' | 'monthly'
    >(resolveDurationType(initial?.durationType || defaults.duration_type));

    const resolveInitialLocationInput = () => {
        if (initial?.locationLabel?.trim()) {
            return initial.locationLabel.trim();
        }

        const matchedCityName = initial?.city
            ? cities.find(
                  (c) =>
                      String(c.id) === String(initial.city) ||
                      c.name.toLowerCase() ===
                          String(initial.city).toLowerCase(),
              )?.name || (isNaN(Number(initial.city)) ? initial.city : '')
            : '';

        if (initial?.locality && matchedCityName) {
            return `${initial.locality}, ${matchedCityName}`;
        }
        if (initial?.locality) {
            return initial.locality;
        }
        if (matchedCityName) {
            return matchedCityName;
        }
        return '';
    };

    const resolveInitialCity = () => {
        if (initial?.city) {
            const matched = cities.find(
                (c) =>
                    String(c.id) === String(initial.city) ||
                    c.name.toLowerCase() === String(initial.city).toLowerCase(),
            );
            if (matched) return matched.name.toLowerCase();
            if (isNaN(Number(initial.city))) return initial.city.toLowerCase();
        }
        return '';
    };

    // Location & City
    const [locationInput, setLocationInput] = useState(
        resolveInitialLocationInput,
    );
    const [selectedCity, setSelectedCity] = useState(resolveInitialCity);
    const [selectedLocality, setSelectedLocality] = useState(
        initial?.locality || '',
    );
    const [selectedLat, setSelectedLat] = useState<number | undefined>(
        initial?.lat,
    );
    const [selectedLng, setSelectedLng] = useState<number | undefined>(
        initial?.lng,
    );

    useEffect(() => {
        if (!initial) {
            return;
        }

        setLocationInput(resolveInitialLocationInput());
        setSelectedCity(resolveInitialCity());
        setSelectedLocality(initial.locality || '');
        setSelectedLat(initial.lat);
        setSelectedLng(initial.lng);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        initial?.city,
        initial?.locality,
        initial?.locationLabel,
        initial?.lat,
        initial?.lng,
    ]);

    // Dates
    const [checkIn, setCheckIn] = useState(
        initial?.checkIn || defaults.check_in,
    );

    // Duration count (number of days, weeks, or months)
    const [durationCount, setDurationCount] = useState<number>(() => {
        if (initial?.durationCount)
            return parseInt(initial.durationCount, 10) || 1;
        return defaults.duration_count || 1;
    });

    // Guests & Gender
    const [guests, setGuests] = useState(
        initial?.guests || String(defaults.guests || 1),
    );
    const [genderPreference, setGenderPreference] = useState(
        initial?.genderPreference || 'all',
    );

    // Category
    const category = initial?.category ?? 'any';
    const [errors, setErrors] = useState<string[]>([]);

    // Handle Top Pill Tab selection
    const handleDurationTab = (tab: 'daily' | 'weekly' | 'monthly') => {
        setDurationType(tab);
        setDurationCount(1);
        onDurationChange?.(tab);
    };

    const normalizeCitySlug = (rawCity: string): string => {
        if (!rawCity) return 'hyderabad';
        if (!isNaN(Number(rawCity)) || rawCity === '1') {
            const matchedCity = cities.find(
                (c) => String(c.id) === String(rawCity),
            );
            return matchedCity ? matchedCity.name.toLowerCase() : 'hyderabad';
        }
        return rawCity.toLowerCase();
    };

    const executeSearch = (params: {
        city: string;
        locality?: string;
        locationLabel?: string;
        lat?: number;
        lng?: number;
        replaceHistory?: boolean;
    }) => {
        router.get(
            search.url(),
            {
                city: normalizeCitySlug(params.city),
                locality: params.locality?.trim() || undefined,
                location_label: params.locationLabel?.trim() || undefined,
                lat: params.lat,
                lng: params.lng,
                check_in: checkIn || defaults.check_in,
                duration_type: durationType,
                duration_count: durationCount,
                guests,
                category: category !== 'any' ? [category] : undefined,
                gender_preference: genderPreference,
            },
            {
                preserveScroll: Boolean(params.replaceHistory),
                replace: Boolean(params.replaceHistory),
            },
        );
    };

    // Location selection from autocomplete (Google, Photon, Geolocation, or Local DB)
    const handleLocationSelect = (selection: LocationSelection) => {
        setLocationInput(selection.address);
        const nextCity = selection.city || selectedCity || 'hyderabad';
        const nextLocality = selection.locality || '';
        setSelectedCity(nextCity);
        setSelectedLocality(nextLocality);
        setSelectedLat(selection.lat);
        setSelectedLng(selection.lng);

        if (compact && (!selection.isAutoLocated || autoSubmitOnLocate)) {
            executeSearch({
                city: nextCity,
                locality: nextLocality,
                locationLabel: selection.address,
                lat: selection.lat,
                lng: selection.lng,
                replaceHistory: Boolean(selection.isAutoLocated),
            });
        }
    };

    const handleLocationInputChange = (nextValue: string) => {
        setLocationInput(nextValue);
        setSelectedCity('');
        setSelectedLocality('');
        setSelectedLat(undefined);
        setSelectedLng(undefined);
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const nextErrors: string[] = [];
        if (!selectedCity && !locationInput.trim()) {
            nextErrors.push('Please enter a location or select a destination.');
        }
        if (!checkIn) {
            nextErrors.push('Choose a check-in date.');
        }

        setErrors(nextErrors);
        if (nextErrors.length > 0) {
            return;
        }

        // Resolve city parameter (city slug, id, or fallback)
        let resolvedCity = selectedCity;
        let resolvedLocality = selectedLocality;
        let resolvedLat = selectedLat;
        let resolvedLng = selectedLng;

        if (!resolvedCity && locationInput) {
            const lower = locationInput.toLowerCase();
            const matchingLocation = locations.find((location) => {
                const name = location.name.toLowerCase();
                const fullAddress =
                    `${location.name}, ${location.secondary_text}`.toLowerCase();

                return (
                    name === lower ||
                    fullAddress === lower ||
                    name.startsWith(lower) ||
                    lower.includes(name)
                );
            });

            if (matchingLocation) {
                const isCityOnly = matchingLocation.type === 'city';
                resolvedCity = matchingLocation.city;
                resolvedLocality = isCityOnly
                    ? ''
                    : (matchingLocation.locality ?? '');
                resolvedLat = isCityOnly
                    ? undefined
                    : (matchingLocation.lat ?? undefined);
                resolvedLng = isCityOnly
                    ? undefined
                    : (matchingLocation.lng ?? undefined);
            } else {
                const matchingCity = cities.find((city) =>
                    lower.includes(city.name.toLowerCase()),
                );
                if (!matchingCity) {
                    setErrors([
                        'Select a supported MalonStays launch city or area from the suggestions.',
                    ]);
                    return;
                }
                resolvedCity = matchingCity.name.toLowerCase();
            }
        }

        executeSearch({
            city: resolvedCity,
            locality: resolvedLocality,
            locationLabel: locationInput,
            lat: resolvedLat,
            lng: resolvedLng,
        });
    };

    const maxDuration = MAX_DURATION_COUNT;
    const minCheckInDate = defaults.check_in || todayIstIso();

    const durationUnitSuffix = useMemo(() => {
        if (durationType === 'weekly') {
            return durationCount === 1 ? 'Week' : 'Weeks';
        }
        if (durationType === 'monthly') {
            return durationCount === 1 ? 'Month' : 'Months';
        }
        return durationCount === 1 ? 'Day' : 'Days';
    }, [durationType, durationCount]);

    const durationLabel = useMemo(() => {
        if (durationType === 'weekly') return 'No. of Weeks';
        if (durationType === 'monthly') return 'No. of Months';
        return 'No. of Days';
    }, [durationType]);

    return (
        <form
            onSubmit={submit}
            className={cn(
                'relative w-full rounded-2xl border border-border bg-card p-4 shadow-xl shadow-black/5 transition-all duration-300 sm:rounded-[20px] sm:p-5 lg:p-6',
                className,
            )}
            aria-label="Search MalonStays stays"
            noValidate
        >
            {/* Top Duration Tab Switcher */}
            <div className="mb-4 sm:mb-5">
                <div className="inline-flex items-center rounded-full border border-border bg-[var(--surface-elevated)] p-1 shadow-inner">
                    <button
                        type="button"
                        onClick={() => handleDurationTab('daily')}
                        className={cn(
                            'cursor-pointer rounded-full px-5 py-1.5 text-xs font-semibold transition-all duration-200 sm:px-6 sm:text-sm',
                            durationType === 'daily'
                                ? 'bg-malon-charcoal text-malon-ivory shadow-sm dark:bg-malon-sand dark:text-malon-charcoal'
                                : 'text-muted-foreground hover:bg-[var(--hover-surface)] hover:text-foreground',
                        )}
                    >
                        Daily
                    </button>
                    <button
                        type="button"
                        onClick={() => handleDurationTab('weekly')}
                        className={cn(
                            'cursor-pointer rounded-full px-5 py-1.5 text-xs font-semibold transition-all duration-200 sm:px-6 sm:text-sm',
                            durationType === 'weekly'
                                ? 'bg-malon-charcoal text-malon-ivory shadow-sm dark:bg-malon-sand dark:text-malon-charcoal'
                                : 'text-muted-foreground hover:bg-[var(--hover-surface)] hover:text-foreground',
                        )}
                    >
                        Weekly
                    </button>
                    <button
                        type="button"
                        onClick={() => handleDurationTab('monthly')}
                        className={cn(
                            'cursor-pointer rounded-full px-5 py-1.5 text-xs font-semibold transition-all duration-200 sm:px-6 sm:text-sm',
                            durationType === 'monthly'
                                ? 'bg-malon-charcoal text-malon-ivory shadow-sm dark:bg-malon-sand dark:text-malon-charcoal'
                                : 'text-muted-foreground hover:bg-[var(--hover-surface)] hover:text-foreground',
                        )}
                    >
                        Monthly
                    </button>
                </div>
            </div>

            {/* Fields Row: Desktop in ONE single row, tablet 2-cols, mobile stacked */}
            <div
                className={cn(
                    'flex flex-col gap-3 sm:grid sm:grid-cols-2 lg:flex lg:flex-row lg:items-start lg:gap-2.5 xl:gap-3',
                    compact ? 'lg:gap-2' : '',
                )}
            >
                {/* 1. Location with Autocomplete & Pin Icon */}
                <div className="relative z-30 space-y-1.5 sm:col-span-2 lg:min-w-[200px] lg:flex-[2.5]">
                    <Label
                        htmlFor={`${id}-location`}
                        className="flex h-5 items-center gap-1.5 font-heading text-xs font-semibold whitespace-nowrap text-foreground"
                    >
                        <MapPin
                            className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                            aria-hidden="true"
                        />
                        <span>Location</span>
                    </Label>
                    <LocationAutocomplete
                        id={`${id}-location`}
                        value={locationInput}
                        onChange={handleLocationInputChange}
                        onSelect={handleLocationSelect}
                        locations={locations}
                        autoLocate={autoLocate}
                        placeholder="Search exact area, address or landmark..."
                    />
                </div>

                {/* 2. Check-In Date */}
                <div className="space-y-1.5 sm:col-span-1 lg:min-w-[135px] lg:flex-[1.3]">
                    <Label
                        htmlFor={`${id}-checkin`}
                        className="flex h-5 items-center gap-1.5 font-heading text-xs font-semibold whitespace-nowrap text-foreground"
                    >
                        <CalendarDays
                            className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                            aria-hidden="true"
                        />
                        <span>Check-In</span>
                    </Label>
                    <input
                        id={`${id}-checkin`}
                        name="check_in"
                        type="date"
                        min={minCheckInDate}
                        value={checkIn}
                        onChange={(e) => setCheckIn(e.target.value)}
                        className="box-border h-12 w-full cursor-pointer rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-3 text-sm font-medium text-foreground transition-all duration-150 outline-none focus:border-ring focus:ring-2 focus:ring-ring/25"
                    />
                </div>

                {/* 3. Duration: No. of Days / Weeks / Months (Number Input) */}
                <div className="space-y-1.5 sm:col-span-1 lg:min-w-[130px] lg:flex-[1.25]">
                    <Label
                        htmlFor={`${id}-duration`}
                        className="flex h-5 items-center gap-1.5 font-heading text-xs font-semibold whitespace-nowrap text-foreground"
                    >
                        <CalendarDays
                            className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                            aria-hidden="true"
                        />
                        <span>{durationLabel}</span>
                    </Label>
                    <div className="box-border flex h-12 w-full items-center justify-between rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-1.5 transition-all duration-150 focus-within:border-ring focus-within:ring-2 focus-within:ring-ring/25">
                        <button
                            type="button"
                            onClick={() =>
                                setDurationCount((prev) =>
                                    Math.max(1, prev - 1),
                                )
                            }
                            disabled={durationCount <= 1}
                            aria-label={`Decrease ${durationLabel}`}
                            className="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg text-foreground transition-colors hover:bg-[var(--hover-surface)] active:scale-95 disabled:pointer-events-none disabled:opacity-30"
                        >
                            <Minus className="size-3.5" aria-hidden="true" />
                        </button>
                        <div className="flex min-w-0 flex-1 items-center justify-center gap-1 px-1">
                            <input
                                id={`${id}-duration`}
                                type="number"
                                min="1"
                                max={maxDuration}
                                value={durationCount}
                                onChange={(e) => {
                                    const v = parseInt(e.target.value, 10);
                                    setDurationCount(
                                        isNaN(v)
                                            ? 1
                                            : Math.max(
                                                  1,
                                                  Math.min(v, maxDuration),
                                              ),
                                    );
                                }}
                                onBlur={() => {
                                    if (!durationCount || durationCount < 1)
                                        setDurationCount(1);
                                }}
                                aria-label={durationLabel}
                                className="w-8 [appearance:textfield] bg-transparent text-center font-heading text-sm font-bold text-foreground tabular-nums outline-none [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                            />
                            <span className="truncate text-xs font-medium text-muted-foreground select-none">
                                {durationUnitSuffix}
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={() =>
                                setDurationCount((prev) =>
                                    Math.min(maxDuration, prev + 1),
                                )
                            }
                            disabled={durationCount >= maxDuration}
                            aria-label={`Increase ${durationLabel}`}
                            className="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg text-foreground transition-colors hover:bg-[var(--hover-surface)] active:scale-95 disabled:pointer-events-none disabled:opacity-30"
                        >
                            <Plus className="size-3.5" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                {/* 4. Guests (Number Input) */}
                <div className="space-y-1.5 sm:col-span-1 lg:min-w-[120px] lg:flex-[1.15]">
                    <Label
                        htmlFor={`${id}-guests`}
                        className="flex h-5 items-center gap-1.5 font-heading text-xs font-semibold whitespace-nowrap text-foreground"
                    >
                        <UsersRound
                            className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                            aria-hidden="true"
                        />
                        <span>Guests</span>
                    </Label>
                    <div className="box-border flex h-12 w-full items-center justify-between rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-1.5 transition-all duration-150 focus-within:border-ring focus-within:ring-2 focus-within:ring-ring/25">
                        <button
                            type="button"
                            onClick={() =>
                                setGuests((prev) =>
                                    String(
                                        Math.max(
                                            1,
                                            (parseInt(prev, 10) || 1) - 1,
                                        ),
                                    ),
                                )
                            }
                            disabled={(parseInt(guests, 10) || 1) <= 1}
                            aria-label="Decrease guests"
                            className="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg text-foreground transition-colors hover:bg-[var(--hover-surface)] active:scale-95 disabled:pointer-events-none disabled:opacity-30"
                        >
                            <Minus className="size-3.5" aria-hidden="true" />
                        </button>
                        <div className="flex min-w-0 flex-1 items-center justify-center gap-1 px-1">
                            <input
                                id={`${id}-guests`}
                                type="number"
                                min="1"
                                max={MAX_GUESTS}
                                value={guests}
                                onChange={(e) => {
                                    const v = parseInt(e.target.value, 10);
                                    setGuests(
                                        String(
                                            isNaN(v)
                                                ? 1
                                                : Math.max(
                                                      1,
                                                      Math.min(v, MAX_GUESTS),
                                                  ),
                                        ),
                                    );
                                }}
                                onBlur={() => {
                                    const v = parseInt(guests, 10);
                                    if (isNaN(v) || v < 1) setGuests('1');
                                }}
                                aria-label="Number of guests"
                                className="w-7 [appearance:textfield] bg-transparent text-center font-heading text-sm font-bold text-foreground tabular-nums outline-none [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                            />
                            <span className="truncate text-xs font-medium text-muted-foreground select-none">
                                {(parseInt(guests, 10) || 1) === 1
                                    ? 'Guest'
                                    : 'Guests'}
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={() =>
                                setGuests((prev) =>
                                    String(
                                        Math.min(
                                            MAX_GUESTS,
                                            (parseInt(prev, 10) || 1) + 1,
                                        ),
                                    ),
                                )
                            }
                            disabled={(parseInt(guests, 10) || 1) >= MAX_GUESTS}
                            aria-label="Increase guests"
                            className="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg text-foreground transition-colors hover:bg-[var(--hover-surface)] active:scale-95 disabled:pointer-events-none disabled:opacity-30"
                        >
                            <Plus className="size-3.5" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                {/* 5. Gender (Dropdown) */}
                <div className="space-y-1.5 sm:col-span-1 lg:min-w-[115px] lg:flex-[1.1]">
                    <Label
                        htmlFor={`${id}-gender`}
                        className="flex h-5 items-center gap-1.5 font-heading text-xs font-semibold whitespace-nowrap text-foreground"
                    >
                        <UserCheck
                            className="size-3.5 shrink-0 text-malon-sage dark:text-malon-sand"
                            aria-hidden="true"
                        />
                        <span>Gender</span>
                    </Label>
                    <Select
                        value={genderPreference}
                        onValueChange={setGenderPreference}
                    >
                        <SelectTrigger
                            id={`${id}-gender`}
                            aria-label="Gender preference"
                            className="box-border h-12 w-full cursor-pointer rounded-xl px-3.5 text-sm font-medium shadow-none"
                        >
                            <SelectValue placeholder="All" />
                        </SelectTrigger>
                        <SelectContent align="start">
                            <SelectItem value="all" className="cursor-pointer">
                                All
                            </SelectItem>
                            <SelectItem value="male" className="cursor-pointer">
                                Male
                            </SelectItem>
                            <SelectItem
                                value="female"
                                className="cursor-pointer"
                            >
                                Female
                            </SelectItem>
                            <SelectItem value="both" className="cursor-pointer">
                                Both
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </div>

                {/* 6. Action: Search Button with Top Spacer */}
                <div className="w-full space-y-1.5 sm:col-span-2 lg:w-auto lg:shrink-0">
                    <div
                        className="hidden h-5 items-center select-none lg:flex"
                        aria-hidden="true"
                    >
                        &nbsp;
                    </div>
                    <Button
                        type="submit"
                        size="lg"
                        className="box-border flex h-12 w-full shrink-0 cursor-pointer items-center justify-center gap-2 rounded-xl bg-malon-charcoal px-7 font-heading text-sm font-semibold text-malon-ivory shadow-md shadow-malon-charcoal/20 transition-all duration-200 hover:scale-[1.02] hover:bg-malon-charcoal/90 hover:shadow-lg hover:shadow-malon-charcoal/25 active:scale-[0.98] lg:w-auto dark:bg-malon-sand dark:text-malon-charcoal dark:hover:bg-malon-sand/90"
                        aria-label="Search available stays"
                    >
                        <Search
                            className="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>Search</span>
                    </Button>
                </div>
            </div>

            {/* Error notifications */}
            {errors.length > 0 && (
                <div
                    role="alert"
                    className="mt-3 rounded-xl border border-status-error-border bg-status-error-bg px-4 py-2.5 text-xs font-semibold text-status-error-fg sm:text-sm"
                >
                    {errors.join(' ')}
                </div>
            )}
        </form>
    );
}
