/**
 * Canonical INR and minor-unit monetary formatting utilities for MalonStays web portals.
 * All monetary amounts from the backend are integer minor units (paise for INR).
 */

export function formatInr(minor: number | null | undefined): string {
    const safeMinor =
        typeof minor === 'number' && Number.isFinite(minor) ? minor : 0;

    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        maximumFractionDigits: 2,
    }).format(safeMinor / 100);
}

export function formatInrWhole(minor: number | null | undefined): string {
    const safeMinor =
        typeof minor === 'number' && Number.isFinite(minor) ? minor : 0;

    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        maximumFractionDigits: 0,
    }).format(safeMinor / 100);
}

export function formatMoney(
    amountMinor: number | null | undefined,
    currency = 'INR',
): string {
    const safeMinor =
        typeof amountMinor === 'number' && Number.isFinite(amountMinor)
            ? amountMinor
            : 0;
    const hasSubunits = safeMinor % 100 !== 0;

    try {
        return new Intl.NumberFormat('en-IN', {
            style: 'currency',
            currency,
            minimumFractionDigits: hasSubunits ? 2 : 0,
            maximumFractionDigits: hasSubunits ? 2 : 0,
        }).format(safeMinor / 100);
    } catch {
        return `${currency} ${(safeMinor / 100).toFixed(hasSubunits ? 2 : 0)}`;
    }
}

export function formatRupeePreview(raw: string): string | null {
    const trimmed = raw.trim();
    if (trimmed === '') {
        return null;
    }

    const parsed = Number(trimmed);
    if (!Number.isFinite(parsed) || parsed < 0) {
        return null;
    }

    return new Intl.NumberFormat('en-IN', {
        maximumFractionDigits: 2,
    }).format(parsed);
}
