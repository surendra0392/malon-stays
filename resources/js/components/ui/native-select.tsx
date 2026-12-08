import * as React from 'react';
import { cn } from '@/lib/utils';

type NativeSelectProps = React.ComponentProps<'select'> & {
    uiSize?: 'default' | 'sm';
};

/**
 * MalonStays-styled native select aligned with `<Input />` surface, height, focus ring, and dark mode scheme.
 */
function NativeSelect({
    className,
    uiSize = 'default',
    ...props
}: NativeSelectProps) {
    return (
        <select
            data-slot="native-select"
            className={cn(
                'w-full min-w-0 cursor-pointer rounded-xl border border-brand-surface/80 bg-white px-4 text-sm text-brand-ink transition-[color,border-color,box-shadow,background-color] duration-200 outline-none hover:border-brand-ink/55 focus-visible:border-brand-accent focus-visible:ring-[3px] focus-visible:ring-brand-accent/25 disabled:pointer-events-none disabled:cursor-not-allowed disabled:bg-brand-surface/40 disabled:opacity-60 dark:border-border dark:bg-card dark:text-foreground dark:[color-scheme:dark] dark:hover:border-brand-accent/50 dark:disabled:bg-muted/40',
                uiSize === 'sm' ? 'h-10' : 'h-12',
                className,
            )}
            {...props}
        />
    );
}

export { NativeSelect };
