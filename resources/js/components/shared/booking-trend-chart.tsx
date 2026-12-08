import { useState } from 'react';
import { Badge } from '@/components/ui/badge';

export interface BookingTrendPoint {
    key: string;
    label: string;
    date: string;
    confirmed_bookings: number;
    gross_booking_value_minor: number;
}

interface BookingTrendChartProps {
    series: BookingTrendPoint[];
    granularity: 'daily' | 'weekly' | 'monthly';
}

function formatInrCompact(minor: number): string {
    return new Intl.NumberFormat('en-IN', {
        style: 'currency',
        currency: 'INR',
        maximumFractionDigits: 0,
    }).format(minor / 100);
}

export function BookingTrendChart({
    series,
    granularity,
}: BookingTrendChartProps) {
    const [activeIndex, setActiveIndex] = useState<number | null>(null);

    if (series.length === 0) {
        return (
            <div className="flex h-44 items-center justify-center rounded-xl border border-dashed border-border bg-[var(--surface-elevated)] text-xs text-muted-foreground">
                No trend buckets available for the selected date range.
            </div>
        );
    }

    const totalBookings = series.reduce(
        (sum, item) => sum + item.confirmed_bookings,
        0,
    );
    const totalGrossMinor = series.reduce(
        (sum, item) => sum + item.gross_booking_value_minor,
        0,
    );

    if (totalBookings === 0) {
        return (
            <div className="flex h-44 flex-col items-center justify-center gap-1 rounded-xl border border-dashed border-border bg-[var(--surface-elevated)] px-4 text-center">
                <p className="font-heading text-sm font-semibold text-foreground">
                    Zero confirmed bookings in this period
                </p>
                <p className="text-xs text-muted-foreground">
                    {series.length} {granularity} IST intervals evaluated (₹0
                    confirmed gross value).
                </p>
            </div>
        );
    }

    const width = 640;
    const height = 190;
    const padLeft = 28;
    const padRight = 14;
    const padTop = 18;
    const padBottom = 34;
    const plotWidth = width - padLeft - padRight;
    const plotHeight = height - padTop - padBottom;

    const maxBookings = Math.max(
        1,
        ...series.map((point) => point.confirmed_bookings),
    );
    const maxGross = Math.max(
        1,
        ...series.map((point) => point.gross_booking_value_minor),
    );

    const stepX = plotWidth / series.length;
    const barWidth = Math.max(6, Math.min(26, stepX * 0.56));

    const linePoints = series
        .map((point, index) => {
            const x = padLeft + index * stepX + stepX / 2;
            const ratio = point.gross_booking_value_minor / maxGross;
            const y = padTop + plotHeight - ratio * (plotHeight - 10);
            return `${x.toFixed(1)},${y.toFixed(1)}`;
        })
        .join(' ');

    const activePoint =
        activeIndex !== null && series[activeIndex]
            ? series[activeIndex]
            : series[series.length - 1];

    const labelStep =
        series.length > 16
            ? Math.ceil(series.length / 7)
            : series.length > 9
              ? 2
              : 1;

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                <div className="flex flex-wrap items-center gap-3 text-muted-foreground">
                    <span className="inline-flex items-center gap-1.5">
                        <span
                            className="inline-block size-2.5 rounded-xs"
                            style={{ backgroundColor: 'var(--chart-1)' }}
                        />
                        Confirmed Bookings ({totalBookings})
                    </span>
                    <span className="inline-flex items-center gap-1.5">
                        <span
                            className="inline-block h-0.5 w-3.5 rounded-full"
                            style={{ backgroundColor: 'var(--chart-2)' }}
                        />
                        Booking Gross ({formatInrCompact(totalGrossMinor)})
                    </span>
                </div>

                {activePoint && (
                    <Badge
                        variant="outline"
                        className="font-mono text-[11px] tabular-nums"
                    >
                        {activePoint.label}: {activePoint.confirmed_bookings}{' '}
                        {activePoint.confirmed_bookings === 1
                            ? 'booking'
                            : 'bookings'}{' '}
                        ·{' '}
                        {formatInrCompact(
                            activePoint.gross_booking_value_minor,
                        )}
                    </Badge>
                )}
            </div>

            <div className="w-full overflow-hidden rounded-xl border border-border bg-[var(--surface-elevated)] p-2">
                <svg
                    viewBox={`0 0 ${width} ${height}`}
                    className="h-44 w-full overflow-visible select-none"
                    role="img"
                    aria-label={`Confirmed bookings and gross value trend grouped ${granularity} in IST`}
                >
                    {[0.25, 0.5, 0.75, 1].map((tick) => {
                        const y = padTop + plotHeight * (1 - tick);
                        return (
                            <line
                                key={tick}
                                x1={padLeft}
                                y1={y}
                                x2={width - padRight}
                                y2={y}
                                className="stroke-border/60"
                                strokeDasharray="3 3"
                                strokeWidth={1}
                            />
                        );
                    })}

                    <line
                        x1={padLeft}
                        y1={padTop + plotHeight}
                        x2={width - padRight}
                        y2={padTop + plotHeight}
                        className="stroke-border"
                        strokeWidth={1}
                    />

                    <text
                        x={padLeft - 6}
                        y={padTop + 6}
                        textAnchor="end"
                        className="fill-muted-foreground text-[9px] tabular-nums"
                    >
                        {maxBookings}
                    </text>
                    <text
                        x={padLeft - 6}
                        y={padTop + plotHeight}
                        textAnchor="end"
                        className="fill-muted-foreground text-[9px] tabular-nums"
                    >
                        0
                    </text>

                    {series.map((point, index) => {
                        const centerX = padLeft + index * stepX + stepX / 2;
                        const x = centerX - barWidth / 2;
                        const barHeight =
                            point.confirmed_bookings > 0
                                ? Math.max(
                                      4,
                                      (point.confirmed_bookings / maxBookings) *
                                          (plotHeight - 10),
                                  )
                                : 0;
                        const y = padTop + plotHeight - barHeight;
                        const isHovered = activeIndex === index;

                        return (
                            <g
                                key={point.key}
                                className="cursor-pointer"
                                tabIndex={0}
                                role="button"
                                aria-label={`${point.label}: ${point.confirmed_bookings} bookings, ${formatInrCompact(point.gross_booking_value_minor)}`}
                                onMouseEnter={() => setActiveIndex(index)}
                                onMouseLeave={() => setActiveIndex(null)}
                                onFocus={() => setActiveIndex(index)}
                                onBlur={() => setActiveIndex(null)}
                            >
                                <rect
                                    x={padLeft + index * stepX}
                                    y={padTop}
                                    width={stepX}
                                    height={plotHeight}
                                    fill="transparent"
                                />
                                <rect
                                    x={x}
                                    y={y}
                                    width={barWidth}
                                    height={barHeight}
                                    rx={3}
                                    style={{
                                        fill: 'var(--chart-1)',
                                        opacity: isHovered ? 1 : 0.78,
                                    }}
                                />
                                {(index % labelStep === 0 ||
                                    index === series.length - 1) && (
                                    <text
                                        x={centerX}
                                        y={height - 10}
                                        textAnchor="middle"
                                        className="fill-muted-foreground text-[9px] tabular-nums"
                                    >
                                        {point.label}
                                    </text>
                                )}
                            </g>
                        );
                    })}

                    <polyline
                        fill="none"
                        strokeWidth={2}
                        strokeLinecap="round"
                        strokeLinejoin="round"
                        points={linePoints}
                        style={{ stroke: 'var(--chart-2)' }}
                    />

                    {series.map((point, index) => {
                        const cx = padLeft + index * stepX + stepX / 2;
                        const cy =
                            padTop +
                            plotHeight -
                            (point.gross_booking_value_minor / maxGross) *
                                (plotHeight - 10);
                        return (
                            <circle
                                key={`${point.key}-dot`}
                                cx={cx}
                                cy={cy}
                                r={activeIndex === index ? 4 : 2.5}
                                style={{ fill: 'var(--chart-2)' }}
                                className="pointer-events-none"
                            />
                        );
                    })}
                </svg>
            </div>
        </div>
    );
}
