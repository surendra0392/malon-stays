import { Head } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import AppearanceTabs from '@/components/appearance-tabs';
import { PageHeader } from '@/components/shared/page-header';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useAppearance } from '@/hooks/use-appearance';
import { cn } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';

export default function Appearance() {
    const { appearance, updateAppearance } = useAppearance();

    return (
        <>
            <Head title="Appearance settings" />

            <div className="space-y-6">
                <PageHeader
                    title="Appearance Settings"
                    description="Switch effortlessly between MalonStays Warm Ivory Light Mode and Charcoal Dark Mode."
                />

                <Card>
                    <CardHeader>
                        <CardTitle>Theme preference</CardTitle>
                        <CardDescription>
                            Customize your customer portal view with MalonStays
                            Warm Ivory Light, Charcoal Dark, or System sync.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <AppearanceTabs />

                        <div className="grid gap-4 sm:grid-cols-2">
                            <button
                                type="button"
                                onClick={() => updateAppearance('light')}
                                className={cn(
                                    'flex cursor-pointer flex-col gap-3 rounded-2xl border p-4 text-left transition-all',
                                    appearance === 'light'
                                        ? 'border-malon-sage bg-malon-sand/55 ring-2 ring-malon-sage/35 dark:bg-accent/50'
                                        : 'border-malon-taupe/70 bg-malon-ivory/70 hover:border-malon-sage/60 dark:border-border dark:bg-muted/30',
                                )}
                            >
                                <div className="flex items-center justify-between">
                                    <span className="inline-flex items-center gap-2 font-heading text-sm font-bold text-foreground">
                                        <Sun
                                            className="size-4 text-malon-sage dark:text-malon-sand"
                                            aria-hidden="true"
                                        />
                                        Warm Ivory Light
                                    </span>
                                    <span className="size-3 rounded-full border border-malon-taupe bg-malon-ivory" />
                                </div>
                                <div className="space-y-1.5 rounded-xl border border-malon-taupe bg-malon-ivory p-3">
                                    <div className="h-2 w-24 rounded-full bg-malon-charcoal" />
                                    <div className="h-6 rounded-lg border border-malon-sand bg-white px-2 py-1.5">
                                        <div className="h-2 w-16 rounded-full bg-malon-sage" />
                                    </div>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Daylight-first hospitality palette with
                                    crisp surfaces over Warm Ivory.
                                </p>
                            </button>

                            <button
                                type="button"
                                onClick={() => updateAppearance('dark')}
                                className={cn(
                                    'flex cursor-pointer flex-col gap-3 rounded-2xl border p-4 text-left transition-all',
                                    appearance === 'dark'
                                        ? 'border-malon-sage bg-malon-sand/55 ring-2 ring-malon-sage/35 dark:bg-accent/50'
                                        : 'border-border bg-muted/30 hover:border-malon-stone',
                                )}
                            >
                                <div className="flex items-center justify-between">
                                    <span className="inline-flex items-center gap-2 font-heading text-sm font-bold text-foreground">
                                        <Moon
                                            className="size-4 text-malon-sage dark:text-malon-sand"
                                            aria-hidden="true"
                                        />
                                        Charcoal Dark
                                    </span>
                                    <span className="size-3 rounded-full border border-malon-charcoal-border bg-malon-charcoal" />
                                </div>
                                <div className="space-y-1.5 rounded-xl border border-malon-charcoal-border bg-malon-charcoal p-3">
                                    <div className="h-2 w-24 rounded-full bg-malon-ivory" />
                                    <div className="h-6 rounded-lg border border-malon-charcoal-border bg-malon-charcoal-elevated px-2 py-1.5">
                                        <div className="h-2 w-16 rounded-full bg-malon-sage" />
                                    </div>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Charcoal surfaces tuned for comfortable
                                    low-light contrast and reduced glare.
                                </p>
                            </button>
                        </div>

                        <Alert variant="info">
                            <AlertTitle>Adaptive Hospitality Theme</AlertTitle>
                            <AlertDescription>
                                Switch cleanly between Warm Ivory Light and
                                Charcoal Dark across discovery, booking, and
                                your Customer Portal; your choice persists
                                automatically.
                            </AlertDescription>
                        </Alert>
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance settings',
            href: editAppearance(),
        },
    ],
};
