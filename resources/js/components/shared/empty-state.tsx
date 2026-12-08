import type { LucideIcon } from 'lucide-react';
import { Inbox } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

type EmptyStateProps = {
    title: string;
    description: string;
    icon?: LucideIcon;
    illustration?: ReactNode;
    action?: ReactNode;
    className?: string;
};

export function EmptyState({
    title,
    description,
    icon: Icon = Inbox,
    illustration,
    action,
    className,
}: EmptyStateProps) {
    return (
        <div
            data-slot="empty-state"
            className={cn(
                'flex flex-col items-center justify-center gap-3 rounded-2xl border border-dashed border-border bg-card px-6 py-10 text-center shadow-malon-card',
                className,
            )}
        >
            {illustration ?? (
                <span className="flex size-12 items-center justify-center rounded-full border border-malon-sand bg-malon-ivory-subtle text-malon-charcoal dark:border-border dark:bg-muted dark:text-malon-sand">
                    <Icon className="size-5" aria-hidden="true" />
                </span>
            )}
            <div className="max-w-md space-y-1">
                <h2 className="font-heading text-base font-semibold text-foreground">
                    {title}
                </h2>
                <p className="text-sm leading-relaxed text-muted-foreground">
                    {description}
                </p>
            </div>
            {action && <div className="pt-1">{action}</div>}
        </div>
    );
}
