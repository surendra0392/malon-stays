import { Link, router, usePage } from '@inertiajs/react';
import {
    Bell,
    Building2,
    CalendarDays,
    ClipboardCheck,
    DoorOpen,
    FileCheck2,
    LayoutDashboard,
    LogOut,
    Star,
    UserRound,
    Wallet,
} from 'lucide-react';
import type { PropsWithChildren } from 'react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { Breadcrumbs } from '@/components/breadcrumbs';
import BrandLogo from '@/components/brand/brand-logo';
import { NotificationBell } from '@/components/notifications/notification-bell';
import {
    StatusBadge,
    type SemanticStatus,
} from '@/components/shared/status-badge';
import { ThemeToggle } from '@/components/theme-toggle';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarTrigger,
} from '@/components/ui/sidebar';
import { useInitials } from '@/hooks/use-initials';
import { clearAuthenticatedBrowserState } from '@/lib/pwa';
import { dashboard, logout } from '@/routes/owner';
import { index as notificationsIndex } from '@/routes/owner/notifications';
import {
    index as onboardingIndex,
    status as onboardingStatus,
} from '@/routes/owner/onboarding';
import { edit as profileEdit } from '@/routes/owner/profile';
import { index as propertiesIndex } from '@/routes/owner/properties';
import { index as reservationsIndex } from '@/routes/owner/reservations';
import type { BreadcrumbItem, OwnerStatus } from '@/types';

type OwnerLayoutProps = PropsWithChildren<{
    breadcrumbs?: BreadcrumbItem[];
}>;

const ownerStatusMap: Record<OwnerStatus, SemanticStatus> = {
    active: 'active',
    pending_verification: 'pending',
    pending_review: 'processing',
    rejected: 'rejected',
    suspended: 'suspended',
};

export default function OwnerLayout({
    children,
    breadcrumbs = [],
}: OwnerLayoutProps) {
    const page = usePage();
    const owner = page.props.auth?.owner;
    const getInitials = useInitials();
    const isOnboardingActive = page.url.startsWith('/owner/onboarding');
    const showVerificationInSidebar =
        !owner?.can_publish_properties ||
        owner?.status !== 'active' ||
        isOnboardingActive;

    const primaryNavItems = [
        {
            label: 'Overview',
            href: dashboard.url(),
            icon: LayoutDashboard,
            active: page.url.split('?')[0] === dashboard.url(),
        },
        ...(showVerificationInSidebar
            ? [
                  {
                      label: 'Partner Verification',
                      href: onboardingIndex.url(),
                      icon: ClipboardCheck,
                      active: isOnboardingActive,
                  },
              ]
            : []),
        {
            label: 'Bookings & Front Desk',
            href: '/owner/front-desk',
            icon: DoorOpen,
            active:
                page.url.startsWith('/owner/front-desk') ||
                page.url.startsWith(reservationsIndex.url()),
        },
        {
            label: 'My Properties',
            href: propertiesIndex.url(),
            icon: Building2,
            active: page.url.startsWith(propertiesIndex.url()),
        },
        {
            label: 'Rates, Meals & Blocks',
            href: '/owner/availability',
            icon: CalendarDays,
            active: page.url.startsWith('/owner/availability'),
        },
        {
            label: 'Earnings & Payouts',
            href: '/owner/settlements',
            icon: Wallet,
            active:
                page.url.startsWith('/owner/settlements') ||
                page.url.startsWith('/owner/financial-profile') ||
                page.url.startsWith('/owner/commission-agreements'),
        },
        {
            label: 'Reviews & Support',
            href: '/owner/reviews',
            icon: Star,
            active:
                page.url.startsWith('/owner/reviews') ||
                page.url.startsWith('/owner/complaints') ||
                page.url.startsWith('/owner/support'),
        },
        {
            label: 'Notifications',
            href: notificationsIndex.url(),
            icon: Bell,
            active:
                page.url.startsWith(notificationsIndex.url()) ||
                page.url.startsWith('/owner/settings/notifications'),
        },
    ];

    const ownerBadgeStatus: SemanticStatus = owner
        ? ownerStatusMap[owner.status]
        : 'neutral';

    return (
        <AppShell
            variant="sidebar"
            className="malon-owner min-h-svh w-full overflow-x-clip print:block"
        >
            <Sidebar
                collapsible="icon"
                variant="sidebar"
                className="print:hidden"
            >
                <SidebarHeader>
                    <SidebarMenu>
                        <SidebarMenuItem>
                            <SidebarMenuButton size="lg" asChild>
                                <Link href={dashboard.url()}>
                                    <div className="flex items-center gap-2.5 overflow-hidden">
                                        <span className="hidden shrink-0 group-data-[collapsible=icon]:inline-flex">
                                            <BrandLogo
                                                variant="icon"
                                                size="sm"
                                            />
                                        </span>
                                        <div className="grid flex-1 gap-0.5 text-left leading-tight group-data-[collapsible=icon]:hidden">
                                            <BrandLogo
                                                variant="horizontal"
                                                size="sm"
                                            />
                                            <span className="truncate font-heading text-[11px] font-medium text-brand-ink-muted dark:text-muted-foreground">
                                                Partner Portal
                                            </span>
                                        </div>
                                    </div>
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarHeader>

                <SidebarContent>
                    <SidebarGroup className="px-2 py-1.5">
                        <SidebarGroupLabel>Partner Workspace</SidebarGroupLabel>
                        <SidebarMenu className="space-y-0.5">
                            {primaryNavItems.map((item) => {
                                const Icon = item.icon;

                                return (
                                    <SidebarMenuItem key={item.label}>
                                        <SidebarMenuButton
                                            asChild
                                            isActive={item.active}
                                            tooltip={{ children: item.label }}
                                        >
                                            <Link href={item.href}>
                                                <Icon aria-hidden="true" />
                                                <span>{item.label}</span>
                                            </Link>
                                        </SidebarMenuButton>
                                    </SidebarMenuItem>
                                );
                            })}
                        </SidebarMenu>
                    </SidebarGroup>
                </SidebarContent>

                <SidebarFooter className="gap-1.5 border-t border-sidebar-border/60 py-3">
                    <p className="px-2 font-heading text-[10px] font-semibold tracking-[0.14em] text-muted-foreground uppercase group-data-[collapsible=icon]:hidden">
                        Space for Every Story.
                    </p>
                </SidebarFooter>
            </Sidebar>

            <AppContent
                variant="sidebar"
                className="relative flex min-h-svh min-w-0 flex-1 flex-col overflow-x-clip bg-background print:bg-white"
            >
                <header className="sticky top-0 z-40 flex h-16 shrink-0 items-center justify-between gap-3 border-b border-border bg-card/95 px-4 backdrop-blur-md sm:px-6 print:hidden">
                    <div className="flex min-w-0 items-center gap-2.5">
                        <SidebarTrigger className="-ml-1 text-foreground" />
                        <Breadcrumbs breadcrumbs={breadcrumbs} />
                    </div>

                    <div className="flex items-center gap-2.5">
                        <ThemeToggle />
                        <NotificationBell role="owner" />
                        {owner && (
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label="Open partner profile menu"
                                        data-test="header-owner-menu-trigger"
                                        className="size-9 shrink-0 cursor-pointer rounded-full border border-border bg-card/85 p-0 shadow-xs hover:border-malon-stone hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring"
                                    >
                                        <Avatar className="size-8 border border-border">
                                            <AvatarFallback className="bg-malon-sand font-heading text-xs font-bold text-malon-charcoal">
                                                {getInitials(owner.name)}
                                            </AvatarFallback>
                                        </Avatar>
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    align="end"
                                    className="w-60 rounded-xl border border-border bg-card text-foreground shadow-malon-card"
                                >
                                    <DropdownMenuLabel className="space-y-1">
                                        <p className="font-heading text-xs font-semibold text-foreground">
                                            {owner.name}
                                        </p>
                                        <p className="truncate text-xs font-normal text-muted-foreground">
                                            {owner.email}
                                        </p>
                                        <div className="flex items-center justify-between gap-2 pt-1.5">
                                            <span className="text-[11px] font-medium text-muted-foreground">
                                                Account status
                                            </span>
                                            <StatusBadge
                                                status={ownerBadgeStatus}
                                                label={owner.status_label}
                                            />
                                        </div>
                                    </DropdownMenuLabel>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={profileEdit.url()}
                                            className="cursor-pointer text-foreground"
                                        >
                                            <UserRound
                                                className="mr-2 size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Profile &amp; Settings
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={onboardingStatus.url()}
                                            className="cursor-pointer text-foreground"
                                        >
                                            <FileCheck2
                                                className="mr-2 size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Verification Record
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href="/owner/settings/notifications"
                                            className="cursor-pointer text-foreground"
                                        >
                                            <Bell
                                                className="mr-2 size-4 text-muted-foreground"
                                                aria-hidden="true"
                                            />
                                            Notification Preferences
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={logout.url()}
                                            method="post"
                                            as="button"
                                            onClick={() => {
                                                router.flushAll();
                                                clearAuthenticatedBrowserState();
                                            }}
                                            className="w-full cursor-pointer text-status-error-fg"
                                            data-test="owner-logout-button"
                                        >
                                            <LogOut
                                                className="mr-2 size-4"
                                                aria-hidden="true"
                                            />
                                            Sign out
                                        </Link>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                </header>

                <div className="flex flex-1 flex-col justify-between">
                    <div className="mx-auto w-full max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
                        {children}
                    </div>

                    <footer className="border-t border-border bg-card/90 px-6 py-3 text-xs text-muted-foreground print:hidden">
                        MalonStays Partner Portal — Space for Every Story.
                    </footer>
                </div>
            </AppContent>
        </AppShell>
    );
}
