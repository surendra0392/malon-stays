import BrandLogo from '@/components/brand/brand-logo';

export default function AppLogo() {
    return (
        <div className="flex items-center gap-2.5 overflow-hidden">
            <span className="hidden shrink-0 group-data-[collapsible=icon]:inline-flex">
                <BrandLogo variant="icon" size="sm" />
            </span>
            <div className="grid flex-1 gap-0.5 text-left leading-tight group-data-[collapsible=icon]:hidden">
                <BrandLogo variant="horizontal" size="sm" />
                <span className="truncate font-heading text-[11px] font-medium text-malon-muted dark:text-muted-foreground">
                    Customer Portal
                </span>
            </div>
        </div>
    );
}
