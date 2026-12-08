import { Form, Head, Link } from '@inertiajs/react';
import { ArrowLeft, MailCheck, ShieldCheck } from 'lucide-react';
import { ResponsiveContainer } from '@/components/shared/responsive-container';
import { Button } from '@/components/ui/button';
import { home } from '@/routes';
import { search as publicSearch } from '@/routes/public';
import { unsubscribe } from '@/routes/public/newsletter';

interface Props {
    email: string;
    unsubscribed: boolean;
    token: string;
}

export default function NewsletterUnsubscribed({
    email,
    unsubscribed,
    token,
}: Props) {
    return (
        <>
            <Head title="MalonStays Email Preferences" />

            <section className="bg-brand-canvas py-16 sm:py-24">
                <ResponsiveContainer width="narrow">
                    <div className="space-y-6 rounded-[28px] border border-brand-surface bg-white p-8 text-center shadow-malon-soft sm:p-12">
                        <div className="mx-auto flex size-16 items-center justify-center rounded-2xl bg-brand-warm/30 text-brand-ink">
                            <MailCheck className="size-8" aria-hidden="true" />
                        </div>

                        <div className="space-y-2.5">
                            <h1 className="font-heading text-2xl font-bold tracking-tight text-balance text-brand-ink sm:text-3xl">
                                {unsubscribed
                                    ? 'You have been unsubscribed'
                                    : 'Unsubscribe from MalonStays emails?'}
                            </h1>
                            <p className="mx-auto max-w-md text-sm leading-relaxed text-brand-ink-subtle sm:text-base">
                                {unsubscribed
                                    ? 'We have removed '
                                    : 'Confirm to remove '}
                                <strong className="font-heading text-brand-ink">
                                    {email}
                                </strong>{' '}
                                from optional MalonStays promotional newsletters
                                and marketing emails.
                            </p>
                        </div>

                        {!unsubscribed && (
                            <Form {...unsubscribe.form.post(token)}>
                                {({ processing }) => (
                                    <Button type="submit" disabled={processing}>
                                        Confirm unsubscribe
                                    </Button>
                                )}
                            </Form>
                        )}

                        {/* Transactional notice */}
                        <div className="flex items-start gap-3.5 rounded-[20px] border border-brand-surface bg-brand-canvas/65 p-5 text-left">
                            <ShieldCheck
                                className="mt-0.5 size-5 shrink-0 text-brand-ink"
                                aria-hidden="true"
                            />
                            <div className="space-y-1 text-xs leading-relaxed text-brand-ink-subtle sm:text-sm">
                                <span className="block font-heading font-bold text-brand-ink">
                                    Reservation &amp; Security Alerts Still
                                    Active
                                </span>
                                <p>
                                    Essential transactional emails (booking
                                    confirmations, payment receipts, check-in
                                    instructions, and stay protection updates)
                                    will continue whenever you hold or book a
                                    stay.
                                </p>
                            </div>
                        </div>

                        <div className="flex flex-col items-center justify-center gap-3 pt-2 sm:flex-row">
                            <Button
                                size="lg"
                                className="w-full sm:w-auto"
                                asChild
                            >
                                <Link href={home()}>
                                    <ArrowLeft
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    <span>Return to Homepage</span>
                                </Link>
                            </Button>
                            <Button
                                size="lg"
                                variant="outline"
                                className="w-full sm:w-auto"
                                asChild
                            >
                                <Link href={publicSearch()}>
                                    Explore verified stays
                                </Link>
                            </Button>
                        </div>
                    </div>
                </ResponsiveContainer>
            </section>
        </>
    );
}
