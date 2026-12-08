/**
 * Semantic Light & Dark status badge classes for customer helpdesk tickets.
 */
export function getSupportTicketStatusBadgeClass(status: string): string {
    switch (status) {
        case 'open':
            return 'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-800/60 dark:bg-blue-950/40 dark:text-blue-300';
        case 'in_progress':
            return 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-300';
        case 'waiting_user':
            return 'border-brand-warm bg-brand-warm/25 text-brand-ink dark:border-brand-accent/40 dark:bg-brand-accent/15 dark:text-brand-warm';
        case 'resolved':
            return 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/40 dark:text-emerald-300';
        case 'closed':
            return 'border-brand-surface bg-brand-canvas text-brand-ink-muted dark:border-border dark:bg-muted dark:text-muted-foreground';
        default:
            return 'border-border bg-muted text-muted-foreground';
    }
}
