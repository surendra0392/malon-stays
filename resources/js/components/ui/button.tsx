import { Slot } from '@radix-ui/react-slot';
import { cva, type VariantProps } from 'class-variance-authority';
import * as React from 'react';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

const buttonVariants = cva(
    "font-heading inline-flex touch-manipulation items-center justify-center gap-2 whitespace-nowrap rounded-xl text-sm font-semibold transition-[color,background-color,border-color,box-shadow,transform] duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] active:translate-y-px active:scale-[0.985] disabled:pointer-events-none disabled:opacity-55 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 [&_svg]:shrink-0 outline-none focus-visible:border-ring focus-visible:ring-ring/35 focus-visible:ring-[3px] aria-invalid:ring-destructive/35 aria-invalid:border-destructive",
    {
        variants: {
            variant: {
                default:
                    'bg-primary text-primary-foreground shadow-malon-card hover:bg-primary/90 hover:-translate-y-0.5 active:translate-y-0',
                plum: 'bg-malon-sand text-malon-charcoal shadow-malon-card hover:bg-malon-taupe/75 hover:-translate-y-0.5 dark:bg-card dark:text-foreground dark:border dark:border-border dark:hover:bg-muted',
                destructive:
                    'bg-destructive text-destructive-foreground shadow-2xs hover:bg-destructive/90 focus-visible:ring-destructive/30',
                success:
                    'bg-emerald-600 text-white shadow-2xs hover:bg-emerald-700 focus-visible:ring-emerald-500/30 dark:bg-emerald-600 dark:hover:bg-emerald-500',
                outline:
                    'border border-malon-taupe dark:border-border bg-white dark:bg-card text-malon-charcoal dark:text-foreground hover:border-malon-charcoal/50 hover:bg-malon-sand/45 dark:hover:bg-accent',
                secondary:
                    'bg-secondary text-secondary-foreground shadow-2xs hover:bg-malon-taupe/70 dark:hover:bg-secondary/80',
                ghost: 'text-malon-charcoal dark:text-foreground hover:bg-malon-sand/50 dark:hover:bg-accent hover:text-malon-charcoal dark:hover:text-foreground',
                link: 'text-malon-charcoal dark:text-foreground underline-offset-4 hover:underline',
            },
            size: {
                default: 'h-10 px-4 py-2 has-[>svg]:px-3.5',
                sm: "h-8 gap-1.5 rounded-lg px-3 text-xs [&_svg:not([class*='size-'])]:size-3.5",
                lg: 'h-12 rounded-xl px-6 text-base has-[>svg]:px-5',
                icon: 'size-10',
            },
        },
        defaultVariants: {
            variant: 'default',
            size: 'default',
        },
    },
);

function Button({
    className,
    variant,
    size,
    asChild = false,
    loading = false,
    disabled,
    children,
    ...props
}: React.ComponentProps<'button'> &
    VariantProps<typeof buttonVariants> & {
        asChild?: boolean;
        loading?: boolean;
    }) {
    const Comp = asChild ? Slot : 'button';

    return (
        <Comp
            data-slot="button"
            disabled={disabled || loading}
            aria-busy={loading || undefined}
            className={cn(buttonVariants({ variant, size, className }))}
            {...props}
        >
            {asChild ? (
                children
            ) : (
                <>
                    {loading && <Spinner />}
                    {children}
                </>
            )}
        </Comp>
    );
}

export { Button, buttonVariants };
