import * as React from 'react';
import { cn } from '@/lib/utils';

function Skeleton({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot="skeleton"
            className={cn(
                'animate-pulse rounded-lg bg-malon-sand/70 dark:bg-malon-charcoal-surface',
                className,
            )}
            {...props}
        />
    );
}

export { Skeleton };
