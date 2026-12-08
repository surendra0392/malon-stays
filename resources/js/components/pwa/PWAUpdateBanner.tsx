import { RefreshCw, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    applyPwaUpdate,
    isSensitiveTransactionRoute,
    useCurrentRoutePath,
    usePwaInstallState,
} from '@/lib/pwa';

export function PWAUpdateBanner() {
    const currentPath = useCurrentRoutePath();
    const { updateReady } = usePwaInstallState();
    const [dismissedForSession, setDismissedForSession] = useState(false);

    if (
        !updateReady ||
        dismissedForSession ||
        isSensitiveTransactionRoute(currentPath)
    ) {
        return null;
    }

    return (
        <aside
            role="status"
            aria-live="polite"
            className="malon-safe-bottom fixed right-3 bottom-3 left-3 z-50 flex max-w-sm items-center gap-3 rounded-2xl border border-brand-accent/40 bg-brand-ink px-4 py-3 text-brand-canvas shadow-xl sm:right-4 sm:bottom-4 sm:left-auto"
        >
            <RefreshCw
                className="size-4 shrink-0 text-brand-accent"
                aria-hidden="true"
            />
            <div className="min-w-0 flex-1 text-xs">
                <p className="font-semibold">
                    A new version of MalonStays is ready
                </p>
                <p className="text-brand-canvas/80">
                    Refresh to load the latest fixes and features.
                </p>
            </div>
            <div className="flex shrink-0 items-center gap-1">
                <Button
                    type="button"
                    size="sm"
                    onClick={applyPwaUpdate}
                    className="h-7 rounded-lg bg-malon-sand px-2.5 text-xs font-semibold text-malon-charcoal hover:bg-malon-sand/90"
                >
                    Update
                </Button>
                <button
                    type="button"
                    onClick={() => setDismissedForSession(true)}
                    aria-label="Dismiss update notification"
                    className="rounded-md p-1 text-brand-canvas/75 transition-colors hover:bg-white/10 hover:text-brand-canvas"
                >
                    <X className="size-3.5" aria-hidden="true" />
                </button>
            </div>
        </aside>
    );
}
