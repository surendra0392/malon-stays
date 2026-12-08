import type { ReservationSummary } from '@/types';

export function formatReservationMoney(
    amountMinor: number,
    currencyCode = 'INR',
): string {
    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: currencyCode,
        maximumFractionDigits: 2,
    }).format(amountMinor / 100);
}

export function formatReservationMoneyCompact(
    amountMinor: number,
    currencyCode = 'INR',
): string {
    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: currencyCode,
        maximumFractionDigits: 0,
    }).format(amountMinor / 100);
}

export function formatEffectiveStayDuration(
    reservation: Pick<
        ReservationSummary,
        | 'duration_label'
        | 'effective_total_stay_days'
        | 'confirmed_extension_days'
    >,
): string {
    const extDays = reservation.confirmed_extension_days ?? 0;
    const effectiveDays = reservation.effective_total_stay_days;

    if (extDays > 0 && effectiveDays !== undefined && effectiveDays > 0) {
        const unit = effectiveDays === 1 ? 'day' : 'days';

        return `${effectiveDays} ${unit} (+${extDays}d ext.)`;
    }

    return reservation.duration_label;
}

export function getCombinedTotalAmountMinor(
    reservation: Pick<
        ReservationSummary,
        'total_amount_minor' | 'combined_total_amount_minor'
    >,
): number {
    return (
        reservation.combined_total_amount_minor ??
        reservation.total_amount_minor
    );
}

export function formatReservationDate(value: string): string {
    return new Intl.DateTimeFormat('en-IN', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'Asia/Kolkata',
    }).format(new Date(`${value}T00:00:00+05:30`));
}

export function formatReservationDateShort(value: string): string {
    return new Intl.DateTimeFormat('en-IN', {
        day: 'numeric',
        month: 'short',
        timeZone: 'Asia/Kolkata',
    }).format(new Date(`${value}T00:00:00+05:30`));
}

export function getTodayIsoIST(): string {
    return new Intl.DateTimeFormat('en-CA', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        timeZone: 'Asia/Kolkata',
    }).format(new Date());
}

export function formatReservationDateTimeShort(
    iso?: string | null,
): string | null {
    if (!iso) {
        return null;
    }

    try {
        return new Date(iso).toLocaleString('en-IN', {
            day: 'numeric',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
            timeZone: 'Asia/Kolkata',
        });
    } catch {
        return null;
    }
}

export type UnifiedLifecycleKey =
    | 'checked_out'
    | 'in_house'
    | 'no_show'
    | 'review_required'
    | 'awaiting_check_in'
    | 'awaiting_payment'
    | 'cancelled'
    | 'expired';

export type UnifiedLifecycleMeta = {
    key: UnifiedLifecycleKey;
    label: string;
    shortLabel: string;
    badgeClass: string;
    dotClass: string;
};

export function getUnifiedStayLifecycle(
    reservation: Pick<
        ReservationSummary,
        | 'status'
        | 'is_checked_in'
        | 'is_checked_out'
        | 'is_no_show'
        | 'fulfillment_status'
        | 'fulfillment'
    >,
): UnifiedLifecycleMeta {
    if (reservation.status === 'cancelled') {
        return {
            key: 'cancelled',
            label: 'Cancelled',
            shortLabel: 'Cancelled',
            badgeClass:
                'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-500/40 dark:bg-rose-950/60 dark:text-rose-200',
            dotClass: 'bg-rose-500',
        };
    }

    if (reservation.status === 'expired') {
        return {
            key: 'expired',
            label: 'Expired',
            shortLabel: 'Expired',
            badgeClass:
                'border-rose-200 bg-rose-50/80 text-rose-700 dark:border-rose-500/35 dark:bg-rose-950/50 dark:text-rose-300',
            dotClass: 'bg-rose-400',
        };
    }

    if (reservation.status === 'awaiting_payment') {
        return {
            key: 'awaiting_payment',
            label: 'Awaiting Payment',
            shortLabel: 'Unpaid',
            badgeClass:
                'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-500/40 dark:bg-amber-950/60 dark:text-amber-200',
            dotClass: 'bg-amber-500',
        };
    }

    const fulfillmentStatus =
        reservation.fulfillment?.fulfillment_status ??
        reservation.fulfillment_status;

    if (fulfillmentStatus === 'no_show' || reservation.is_no_show) {
        return {
            key: 'no_show',
            label: 'No-Show',
            shortLabel: 'No-Show',
            badgeClass:
                'border-amber-400 bg-amber-100 text-amber-950 dark:border-amber-500/50 dark:bg-amber-950/70 dark:text-amber-200',
            dotClass: 'bg-amber-600',
        };
    }

    if (fulfillmentStatus === 'review_required') {
        return {
            key: 'review_required',
            label: 'Fulfillment Review',
            shortLabel: 'Review',
            badgeClass:
                'border-orange-300 bg-orange-100 text-orange-950 dark:border-orange-500/40 dark:bg-orange-950/70 dark:text-orange-200',
            dotClass: 'bg-orange-600',
        };
    }

    if (reservation.is_checked_out) {
        return {
            key: 'checked_out',
            label: 'Checked Out',
            shortLabel: 'Checked Out',
            badgeClass:
                'border-slate-300 bg-slate-100 text-slate-900 dark:border-slate-500/40 dark:bg-slate-900/60 dark:text-slate-200',
            dotClass: 'bg-slate-600',
        };
    }

    if (reservation.is_checked_in) {
        return {
            key: 'in_house',
            label: 'In-House',
            shortLabel: 'In-House',
            badgeClass:
                'border-emerald-300 bg-emerald-100 text-emerald-900 dark:border-emerald-500/40 dark:bg-emerald-950/70 dark:text-emerald-200',
            dotClass: 'bg-emerald-600',
        };
    }

    return {
        key: 'awaiting_check_in',
        label: 'Awaiting Check-In',
        shortLabel: 'Awaiting Arrival',
        badgeClass:
            'border-sky-300 bg-sky-100 text-sky-900 dark:border-sky-400/40 dark:bg-sky-950/70 dark:text-sky-200',
        dotClass: 'bg-sky-600',
    };
}

export function getRoomTrailSummary(
    reservation: Pick<
        ReservationSummary,
        | 'status'
        | 'quantity'
        | 'allocated_quantity'
        | 'allocated_rooms'
        | 'room_history'
        | 'is_checked_out'
        | 'is_no_show'
    >,
) {
    const historyEntries = reservation.room_history ?? [];
    const currentRooms = reservation.allocated_rooms ?? [];
    const allocatedQuantity = reservation.allocated_quantity ?? 0;
    const isFullyAllocated =
        allocatedQuantity >= reservation.quantity && currentRooms.length > 0;
    const needsRoom =
        reservation.status === 'confirmed' &&
        !reservation.is_checked_out &&
        !reservation.is_no_show &&
        !isFullyAllocated;

    const historyTrail: string[] = [];
    for (const entry of historyEntries) {
        if (
            entry.room_number &&
            historyTrail[historyTrail.length - 1] !== entry.room_number
        ) {
            historyTrail.push(entry.room_number);
        }
    }

    const hadRoomChange = historyEntries.some(
        (entry) =>
            entry.status === 'changed' || entry.action === 'room_changed',
    );

    const primaryRoomLabel =
        currentRooms.length > 0
            ? `Room ${currentRooms.join(', ')}`
            : historyTrail.length > 0
              ? `Room ${historyTrail[historyTrail.length - 1]}`
              : null;

    const fullTrailLabel =
        hadRoomChange && historyTrail.length > 1
            ? `Room ${historyTrail.join(' → ')}`
            : primaryRoomLabel;

    return {
        allocatedQuantity,
        isFullyAllocated,
        needsRoom,
        hadRoomChange,
        currentRooms,
        historyTrail,
        primaryRoomLabel,
        fullTrailLabel,
    };
}
