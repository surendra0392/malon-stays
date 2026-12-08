import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import { SectionHeading } from '@/components/public/section-heading';
import { ResponsiveContainer } from '@/components/shared/responsive-container';
import { ScrollReveal } from '@/components/shared/scroll-reveal';
import type { MascotAssetId } from '@/config/mascot-assets';
import { search } from '@/routes/public';

interface LifestyleStoryDef {
    readonly id: string;
    readonly mascot: MascotAssetId;
    readonly eyebrow: string;
    readonly title: string;
    readonly description: string;
    readonly ctaLabel: string;
    readonly buildHref: (defaults?: {
        city?: number | null;
        check_in?: string;
    }) => string;
}

const LIFESTYLE_STORIES: readonly LifestyleStoryDef[] = [
    {
        id: 'students',
        mascot: 'lifestyle-student',
        eyebrow: 'Students & Exam Prep',
        title: 'Quiet Hostels & PG routines',
        description:
            'Compare verified shared and private rooms near academic hubs with transparent monthly plans and meal schedules.',
        ctaLabel: 'Browse Hostels & PG',
        buildHref: () => search({ query: { category: 'hostels-pg' } }).url,
    },
    {
        id: 'wfh',
        mascot: 'lifestyle-wfh',
        eyebrow: 'Remote Sprints',
        title: 'Flexible weekly stays',
        description:
            'Book work-ready stays with clear weekly totals, check-in hours, and workspace amenities shown upfront.',
        ctaLabel: 'Explore weekly stays',
        buildHref: (defaults) =>
            defaults?.city && defaults?.check_in
                ? search({
                      query: {
                          city: defaults.city,
                          check_in: defaults.check_in,
                          duration_type: 'weekly',
                          duration_count: 1,
                          guests: 1,
                      },
                  }).url
                : search({ query: { category: 'co-living' } }).url,
    },
    {
        id: 'coliving',
        mascot: 'lifestyle-coliving',
        eyebrow: 'Shared & Co-Living',
        title: 'Warm community spaces',
        description:
            'Managed shared lounges and private suites designed for everyday living with clear house guidelines.',
        ctaLabel: 'View Co-Living stays',
        buildHref: () => search({ query: { category: 'co-living' } }).url,
    },
    {
        id: 'meals',
        mascot: 'lifestyle-dining',
        eyebrow: 'Food Transparency',
        title: 'Three-meal plan clarity',
        description:
            'Every property clearly discloses breakfast, lunch, and dinner availability before you lock your room.',
        ctaLabel: 'Filter 3-meal stays',
        buildHref: () => `${search().url}?food_meals=breakfast,lunch,dinner`,
    },
    {
        id: 'settling-in',
        mascot: 'lifestyle-settling-in',
        eyebrow: 'Homestays & Quiet Living',
        title: 'Settle in at your pace',
        description:
            'Home-style residential rooms for peaceful longer stays and solo transitions into a new neighbourhood.',
        ctaLabel: 'Browse Homestays',
        buildHref: () => search({ query: { category: 'homestays' } }).url,
    },
    {
        id: 'commute',
        mascot: 'lifestyle-commute',
        eyebrow: 'Working Relocations',
        title: 'Monthly commuter bases',
        description:
            'Lock predictable monthly room rates across Hyderabad, Vijayawada, Guntur, and Visakhapatnam.',
        ctaLabel: 'Explore monthly stays',
        buildHref: (defaults) =>
            defaults?.city && defaults?.check_in
                ? search({
                      query: {
                          city: defaults.city,
                          check_in: defaults.check_in,
                          duration_type: 'monthly',
                          duration_count: 1,
                          guests: 1,
                      },
                  }).url
                : search({ query: { category: 'hostels-pg' } }).url,
    },
];

export function LifestyleStoriesSection({
    searchDefaults,
}: {
    searchDefaults?: {
        city?: number | null;
        check_in?: string;
    };
} = {}) {
    return (
        <section
            aria-labelledby="lifestyle-stories-heading"
            className="border-t border-border bg-background py-14 sm:py-16"
        >
            <ResponsiveContainer
                width="wide"
                className="space-y-8 sm:space-y-10"
            >
                <ScrollReveal direction="up" distance={16} duration={0.6}>
                    <SectionHeading
                        id="lifestyle-stories-heading"
                        eyebrow="Designed around real stays"
                        title="With Mallow for every chapter of your move"
                        description="From university semesters and weekly work sprints to three-meal PG stays and calm monthly transitions, filter stays built around how you live."
                    />
                </ScrollReveal>

                <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                    {LIFESTYLE_STORIES.map((story) => (
                        <article
                            key={story.id}
                            className="group flex flex-col justify-between rounded-[22px] border border-border bg-card p-5 shadow-malon-card transition-colors duration-200 hover:border-malon-sand/80"
                        >
                            <div>
                                <div className="mb-4 flex items-center justify-center rounded-2xl bg-[var(--surface-elevated)] px-3 py-4">
                                    <MascotIllustration
                                        variant={story.mascot}
                                        size="md"
                                        decorative
                                        className="w-40 sm:w-44"
                                    />
                                </div>
                                <p className="font-heading text-[11px] font-semibold tracking-wider text-malon-sage uppercase dark:text-malon-sand">
                                    {story.eyebrow}
                                </p>
                                <h3 className="mt-1 font-heading text-base font-bold text-foreground">
                                    {story.title}
                                </h3>
                                <p className="mt-1.5 text-xs leading-relaxed text-muted-foreground">
                                    {story.description}
                                </p>
                            </div>

                            <Link
                                href={story.buildHref(searchDefaults)}
                                className="mt-4 inline-flex items-center gap-1.5 font-heading text-xs font-semibold text-foreground underline-offset-4 group-hover:text-malon-sage hover:underline dark:group-hover:text-malon-sand"
                            >
                                <span>{story.ctaLabel}</span>
                                <ArrowRight
                                    className="size-3.5 transition-transform duration-200 group-hover:translate-x-0.5"
                                    aria-hidden="true"
                                />
                            </Link>
                        </article>
                    ))}
                </div>
            </ResponsiveContainer>
        </section>
    );
}
