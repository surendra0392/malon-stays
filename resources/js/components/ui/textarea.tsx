import * as React from 'react';
import { cn } from '@/lib/utils';

function Textarea({ className, ...props }: React.ComponentProps<'textarea'>) {
    return (
        <textarea
            data-slot="textarea"
            className={cn(
                'flex min-h-24 w-full rounded-xl border border-[var(--input-border)] bg-[var(--input-bg)] px-4 py-3 text-base text-foreground transition-[color,border-color,box-shadow,background-color] duration-200 outline-none selection:bg-malon-sand selection:text-malon-charcoal placeholder:text-muted-foreground hover:border-malon-stone dark:hover:border-malon-taupe disabled:pointer-events-none disabled:cursor-not-allowed disabled:bg-[var(--disabled-bg)] disabled:text-[var(--disabled-text)] disabled:opacity-70 md:text-sm',
                'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/25',
                'aria-invalid:border-destructive aria-invalid:ring-destructive/25',
                className,
            )}
            {...props}
        />
    );
}

export { Textarea };
