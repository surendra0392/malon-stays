import { Link, usePage } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { useState } from 'react';
import { PWAInstallButton } from '@/components/pwa/PWAInstallPrompt';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { becomeAPartner } from '@/routes/public';

const HIDDEN_RAIL_PREFIXES = [
    '/search',
    '/reservations',
    '/checkout',
    '/payments',
    '/dashboard',
    '/settings',
    '/support',
    '/my-support',
    '/rewards',
    '/wishlist',
    '/customer',
    '/identity-verification',
    '/reviews',
    '/owner',
    '/admin',
    '/login',
    '/register',
];

export function MobileAppFloating() {
    const [open, setOpen] = useState(false);
    const { url } = usePage();
    const currentPath = (url || '/').split('?')[0].split('#')[0] || '/';

    const shouldHideRail =
        HIDDEN_RAIL_PREFIXES.some(
            (prefix) =>
                currentPath === prefix || currentPath.startsWith(prefix + '/'),
        ) || currentPath.includes('/reserve');

    if (shouldHideRail) {
        return null;
    }

    return (
        <>
            {/* Floating Right-Edge Actions Dock: shown only at 2xl (>=1536px) outside max-w-7xl content gutters so controls never overlap */}
            <div className="pointer-events-none fixed top-1/2 right-0 z-40 hidden -translate-y-1/2 flex-col items-end gap-3 2xl:flex">
                {/* 1. Floating App Pill Trigger */}
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    aria-label="Download MalonStays Mobile App"
                    style={{ cursor: 'pointer' }}
                    className="group pointer-events-auto flex cursor-pointer items-center gap-2 rounded-l-full border border-r-0 border-border bg-card/95 py-1.5 pr-2.5 pl-3.5 shadow-md backdrop-blur-sm transition-all duration-300 hover:border-malon-stone hover:shadow-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <span className="font-heading text-xs font-bold tracking-wider text-foreground transition-colors duration-300 group-hover:text-malon-sage dark:group-hover:text-malon-sand">
                        APP
                    </span>
                    <span className="h-5 w-px bg-border" aria-hidden="true" />
                    {/* Realistic modern smartphone frame with centered MalonStays app logo */}
                    <span className="relative flex h-9 w-6 shrink-0 items-center justify-center">
                        <svg
                            viewBox="0 0 24 38"
                            fill="none"
                            xmlns="http://www.w3.org/2000/svg"
                            className="size-full text-foreground/85 transition-colors duration-300 group-hover:text-malon-sage dark:group-hover:text-malon-sand"
                            aria-hidden="true"
                        >
                            {/* Smartphone Chassis */}
                            <rect
                                x="1.5"
                                y="1.5"
                                width="21"
                                height="35"
                                rx="5"
                                stroke="currentColor"
                                strokeWidth="1.8"
                            />
                            {/* Top Speaker Grill / Camera Earpiece */}
                            <line
                                x1="9"
                                y1="4.5"
                                x2="15"
                                y2="4.5"
                                stroke="currentColor"
                                strokeWidth="1.5"
                                strokeLinecap="round"
                            />
                            {/* Bottom Home Indicator Bar */}
                            <line
                                x1="8.5"
                                y1="33"
                                x2="15.5"
                                y2="33"
                                stroke="currentColor"
                                strokeWidth="1.5"
                                strokeLinecap="round"
                            />
                        </svg>
                        <span
                            aria-hidden="true"
                            className="pointer-events-none absolute z-10 font-heading text-[7px] font-extrabold tracking-tight text-foreground"
                        >
                            ms
                        </span>
                    </span>
                </button>

                {/* 2. Floating Vertical Edge Tab: LIST YOUR PROPERTY (Inverts colors on hover, stays pinned to right edge without movement) */}
                <Link
                    href={becomeAPartner()}
                    aria-label="List your property on MalonStays"
                    style={{ cursor: 'pointer' }}
                    className="group pointer-events-auto flex cursor-pointer flex-col items-center justify-center rounded-l-2xl border border-r-0 border-malon-taupe/45 bg-malon-charcoal px-2.5 py-4 shadow-md transition-all duration-300 hover:border-malon-sand hover:bg-malon-sand hover:shadow-lg focus-visible:ring-2 focus-visible:ring-malon-sage focus-visible:outline-none"
                >
                    <Building2
                        className="size-3.5 text-malon-sand transition-all duration-300 group-hover:scale-110 group-hover:text-malon-charcoal"
                        aria-hidden="true"
                    />
                    <span
                        className="mt-2.5 font-heading text-[10px] font-bold tracking-[0.16em] text-malon-ivory uppercase transition-colors duration-300 group-hover:text-malon-charcoal"
                        style={{
                            writingMode: 'vertical-rl',
                            transform: 'rotate(180deg)',
                        }}
                    >
                        LIST YOUR PROPERTY
                    </span>
                </Link>
            </div>

            {/* Mobile App Coming Soon Modal (Image 2) */}
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-w-[calc(100%-2rem)] rounded-[20px] border border-border bg-card p-7 text-center text-foreground shadow-2xl sm:max-w-md sm:p-9">
                    <DialogHeader className="items-center text-center">
                        {/* Large Smartphone Outline with MalonStays symbol */}
                        <div
                            className="relative mx-auto flex h-20 w-13 items-center justify-center"
                            aria-hidden="true"
                        >
                            <svg
                                viewBox="0 0 44 70"
                                fill="none"
                                xmlns="http://www.w3.org/2000/svg"
                                className="size-full text-foreground/85"
                            >
                                <rect
                                    x="2"
                                    y="2"
                                    width="40"
                                    height="66"
                                    rx="9"
                                    stroke="currentColor"
                                    strokeWidth="2.8"
                                />
                                <line
                                    x1="17"
                                    y1="8"
                                    x2="27"
                                    y2="8"
                                    stroke="currentColor"
                                    strokeWidth="2.4"
                                    strokeLinecap="round"
                                />
                                <line
                                    x1="16"
                                    y1="61"
                                    x2="28"
                                    y2="61"
                                    stroke="currentColor"
                                    strokeWidth="2.4"
                                    strokeLinecap="round"
                                />
                            </svg>
                            <span
                                aria-hidden="true"
                                className="pointer-events-none absolute z-10 font-heading text-xs font-extrabold tracking-tight text-foreground"
                            >
                                ms
                            </span>
                        </div>

                        <DialogTitle className="mt-4 font-heading text-2xl font-bold tracking-tight text-foreground sm:text-[26px]">
                            Mobile App Coming Soon
                        </DialogTitle>

                        <p className="mt-1 text-xs font-bold tracking-widest text-malon-sage uppercase dark:text-malon-sand">
                            iOS & Android
                        </p>

                        <DialogDescription className="mx-auto mt-3 max-w-sm text-xs leading-relaxed text-muted-foreground sm:text-sm">
                            Our mobile application is currently in development.
                            Get ready to experience seamless room booking, daily
                            & monthly flexible stays, and verified
                            food-inclusive hostels and co-living right from your
                            pocket.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="mt-6 space-y-2.5">
                        <PWAInstallButton
                            className="h-11 w-full rounded-full"
                            label="Install Web App now"
                            onActionComplete={() => setOpen(false)}
                        />
                        <Button
                            type="button"
                            onClick={() => setOpen(false)}
                            style={{ cursor: 'pointer' }}
                            className="h-12 w-full cursor-pointer rounded-xl font-heading text-xs font-bold tracking-widest transition-all duration-300 hover:shadow-md"
                        >
                            UNDERSTOOD
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
