import { Link } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { cn } from '@/lib/utils';

type Props = ComponentProps<typeof Link>;

export default function TextLink({
    className = '',
    children,
    ...props
}: Props) {
    return (
        <Link
            className={cn(
                'font-medium text-brand-ink underline decoration-brand-control-border/75 underline-offset-4 transition-colors duration-200 hover:text-brand-accent-hover hover:decoration-brand-accent-hover focus-visible:rounded-xs focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-ink',
                className,
            )}
            {...props}
        >
            {children}
        </Link>
    );
}
