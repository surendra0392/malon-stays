import { createInertiaApp, router } from '@inertiajs/react';
import { PWAInstallPrompt } from '@/components/pwa/PWAInstallPrompt';
import { PWAOfflineBanner } from '@/components/pwa/PWAOfflineBanner';
import { PWAUpdateBanner } from '@/components/pwa/PWAUpdateBanner';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import {
    clearAuthenticatedBrowserState,
    hasLoggedOutSessionMarker,
    initPwaClient,
    isProtectedAppPath,
    resolvePortalGuardFromPath,
    syncAuthSessionMarker,
    syncPortalAuthMarkers,
} from '@/lib/pwa';
import { clearCompare } from '@/lib/compare';
import { clearWishlistLocal, syncWishlistIds } from '@/lib/wishlist';
import AdminLayout from '@/layouts/admin-layout';
import AdminAuthLayout from '@/layouts/admin/admin-auth-layout';
import CustomerLayout from '@/layouts/customer-layout';
import CustomerAuthLayout from '@/layouts/customer/customer-auth-layout';
import OwnerLayout from '@/layouts/owner-layout';
import OwnerAuthLayout from '@/layouts/owner/owner-auth-layout';
import PublicLayout from '@/layouts/public-layout';
import SettingsLayout from '@/layouts/settings/layout';

const appName = import.meta.env.VITE_APP_NAME || 'MalonStays';

void createInertiaApp({
    title: (title) => {
        if (!title) {
            return appName;
        }

        return title.toLowerCase().includes('malonstays') ||
            title.toLowerCase().includes('malon stays')
            ? title
            : `${title} · ${appName}`;
    },
    layout: (name) => {
        switch (true) {
            case name === 'welcome' ||
                name.startsWith('public/') ||
                name === 'reservations/create' ||
                name === 'reservations/show':
                return PublicLayout;
            case name.startsWith('dev/'):
                return PublicLayout;
            case name.startsWith('owner/auth/'):
                return OwnerAuthLayout;
            case name.startsWith('owner/'):
                return OwnerLayout;
            case name.startsWith('admin/auth/'):
                return AdminAuthLayout;
            case name.startsWith('admin/'):
                return AdminLayout;
            case name.startsWith('auth/'):
                return CustomerAuthLayout;
            case name.startsWith('settings/'):
                return [CustomerLayout, SettingsLayout];
            default:
                return CustomerLayout;
        }
    },
    withApp(app) {
        return (
            <TooltipProvider delayDuration={0}>
                <PWAOfflineBanner />
                {app}
                <PWAUpdateBanner />
                <PWAInstallPrompt />
                <Toaster />
            </TooltipProvider>
        );
    },
    progress: {
        color: '#7A8166',
    },
});

// Initialize MalonStays light-first theme and PWA runtime on client boot
initializeTheme();
initPwaClient();
if (typeof window !== 'undefined') {
    window.dispatchEvent(new Event('malon:app-ready'));
}

let hadAuthenticatedActor = false;
router.on('success', (event) => {
    const auth = event.detail.page.props.auth as
        | { user?: unknown; owner?: unknown; admin?: unknown }
        | undefined;
    const guard = resolvePortalGuardFromPath(
        event.detail.page.url.split('?')[0].split('#')[0] || '/',
    );
    const hasActor = Boolean(auth?.user || auth?.owner || auth?.admin);

    if (hadAuthenticatedActor && !hasActor) {
        router.flushAll();
        clearAuthenticatedBrowserState(guard);
        if (guard === 'web') {
            clearCompare();
        }
    }

    syncPortalAuthMarkers(auth);
    if (!hasActor) {
        syncAuthSessionMarker(false, guard);
    }

    const wishlistIds = event.detail.page.props.wishlistIds as
        | number[]
        | undefined;
    if (!auth?.user) {
        clearWishlistLocal();
    } else if (Array.isArray(wishlistIds)) {
        syncWishlistIds(wishlistIds);
    }

    hadAuthenticatedActor = hasActor;
});

if (typeof window !== 'undefined') {
    const scrubStaleHistoryAfterLogout = (forceReload = false) => {
        const currentPath = window.location.pathname;
        const guard = resolvePortalGuardFromPath(currentPath);

        if (!hasLoggedOutSessionMarker(guard)) {
            return;
        }

        const historyAuth = (
            window.history.state as {
                props?: {
                    auth?: { user?: unknown; owner?: unknown; admin?: unknown };
                };
            } | null
        )?.props?.auth;
        const hasStaleGuardActorInHistory =
            guard === 'admin'
                ? Boolean(historyAuth?.admin)
                : guard === 'owner'
                  ? Boolean(historyAuth?.owner)
                  : Boolean(historyAuth?.user);
        const onProtectedPath = isProtectedAppPath(currentPath);

        if (onProtectedPath || hasStaleGuardActorInHistory) {
            router.flushAll();
            clearAuthenticatedBrowserState(guard);
            if (guard === 'web') {
                clearWishlistLocal();
                clearCompare();
            }
            const target =
                guard === 'admin'
                    ? '/admin/login'
                    : guard === 'owner'
                      ? '/owner/login'
                      : '/login';
            window.history.replaceState(null, '', target);
            window.location.replace(target);
            return;
        }

        if (forceReload) {
            window.location.reload();
        }
    };

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            scrubStaleHistoryAfterLogout(true);
        }
    });
    window.addEventListener('popstate', () => {
        scrubStaleHistoryAfterLogout(false);
    });
    router.on('navigate', (event) => {
        const navAuth = event.detail.page.props.auth as
            | { user?: unknown; owner?: unknown; admin?: unknown }
            | undefined;
        syncPortalAuthMarkers(navAuth);
    });
}
