export interface StartingPriceInput {
    starting_price_monthly_paise?: number | null;
    starting_price_weekly_paise?: number | null;
    starting_price_daily_paise?: number | null;
}

export interface ResolvedStartingPrice {
    paise: number;
    amountRupees: number;
    formatted: string;
    unit: 'month' | 'week' | 'day';
}

export function resolveStartingPrice(
    property: StartingPriceInput,
): ResolvedStartingPrice | null {
    const candidates: {
        paise: number | null | undefined;
        unit: 'month' | 'week' | 'day';
    }[] = [
        { paise: property.starting_price_monthly_paise, unit: 'month' },
        { paise: property.starting_price_weekly_paise, unit: 'week' },
        { paise: property.starting_price_daily_paise, unit: 'day' },
    ];

    for (const candidate of candidates) {
        if (
            typeof candidate.paise === 'number' &&
            Number.isFinite(candidate.paise) &&
            candidate.paise > 0
        ) {
            const amountRupees = Math.round(candidate.paise / 100);
            return {
                paise: candidate.paise,
                amountRupees,
                formatted: `₹${amountRupees.toLocaleString('en-IN')}`,
                unit: candidate.unit,
            };
        }
    }

    return null;
}

export function formatPropertyDistance(property: {
    distance_label?: string | null;
    distance_km?: number | null;
}): string | null {
    if (
        typeof property.distance_label === 'string' &&
        property.distance_label.trim() !== ''
    ) {
        return property.distance_label.trim();
    }

    if (
        typeof property.distance_km === 'number' &&
        Number.isFinite(property.distance_km)
    ) {
        return `${property.distance_km} km`;
    }

    return null;
}

function todayIstIso(): string {
    try {
        return new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Kolkata',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).format(new Date());
    } catch {
        return new Date().toISOString().slice(0, 10);
    }
}

function isValidIsoCalendarDate(value: string): boolean {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return false;
    }

    const [yStr, mStr, dStr] = value.split('-');
    const year = Number(yStr);
    const month = Number(mStr);
    const day = Number(dStr);
    const utcDate = new Date(Date.UTC(year, month - 1, day));

    return (
        utcDate.getUTCFullYear() === year &&
        utcDate.getUTCMonth() === month - 1 &&
        utcDate.getUTCDate() === day
    );
}

export function validateStayDates(
    checkIn: string,
    checkOut: string,
    todayIso?: string,
): string | null {
    const start = checkIn.trim();
    const end = checkOut.trim();

    if (start === '' && end === '') {
        return null;
    }

    if (start === '' || end === '') {
        return 'Enter both Check-in Date and Check-out Date together.';
    }

    if (!isValidIsoCalendarDate(start) || !isValidIsoCalendarDate(end)) {
        return 'Use YYYY-MM-DD format for Check-in and Check-out dates.';
    }

    const today = todayIso ?? todayIstIso();
    if (start < today) {
        return 'Check-in date must be today or later.';
    }

    if (end <= start) {
        return 'Check-out date must be after Check-in date.';
    }

    return null;
}
