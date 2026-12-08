import * as React from 'react';
import { cn } from '@/lib/utils';

function Input({ className, type, ...props }: React.ComponentProps<'input'>) {
    const isTemporalInput =
        type === 'date' ||
        type === 'time' ||
        type === 'datetime-local' ||
        type === 'month' ||
        type === 'week';

    return (
        <input
            type={type}
            data-slot="input"
            className={cn(
                isTemporalInput
                    ? 'block cursor-pointer [&::-webkit-calendar-picker-indicator]:cursor-pointer'
                    : 'flex',
                'h-12 w-full min-w-0 rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-4 py-2 text-base text-foreground transition-[color,border-color,box-shadow,background-color] duration-200 ease-[cubic-bezier(0.22,1,0.36,1)] outline-none selection:bg-malon-sand selection:text-malon-charcoal file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium file:text-foreground placeholder:text-muted-foreground hover:border-malon-stone dark:hover:border-malon-taupe read-only:bg-[var(--surface-elevated)] read-only:text-muted-foreground disabled:pointer-events-none disabled:cursor-not-allowed disabled:bg-[var(--disabled-bg)] disabled:text-[var(--disabled-text)] disabled:opacity-70 md:text-sm',
                'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25',
                'aria-invalid:border-destructive aria-invalid:ring-destructive/25',
                className,
            )}
            {...props}
        />
    );
}

export { Input };
