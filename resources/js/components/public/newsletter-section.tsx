import { router, usePage } from '@inertiajs/react';
import { ArrowRight, Mail, MailCheck } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { ResponsiveContainer } from '@/components/shared/responsive-container';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { subscribe } from '@/routes/public/newsletter';

export function NewsletterSection() {
    const pageErrors =
        (usePage().props.errors as Record<string, string> | undefined) ?? {};
    const [email, setEmail] = useState('');
    const [marketingConsent, setMarketingConsent] = useState(false);
    const [subscribed, setSubscribed] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [localError, setLocalError] = useState<string | null>(null);

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!email || !marketingConsent) {
            return;
        }

        setProcessing(true);
        setLocalError(null);
        router.post(
            subscribe.url(),
            {
                email,
                marketing_consent: marketingConsent,
                source: 'homepage_newsletter',
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSubscribed(true);
                    setEmail('');
                    setMarketingConsent(false);
                },
                onError: (errors) => {
                    const firstError = Object.values(errors)[0];
                    setLocalError(
                        typeof firstError === 'string'
                            ? firstError
                            : 'Unable to subscribe with that email. Please check and try again.',
                    );
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <section
            aria-labelledby="newsletter-heading"
            className="border-t border-border bg-card pt-14 pb-6 sm:pt-16 sm:pb-8"
        >
            <ResponsiveContainer width="wide">
                <div className="rounded-[20px] border border-border bg-[var(--surface-elevated)] p-6 sm:p-8 lg:p-10">
                    <div className="grid gap-6 lg:grid-cols-12 lg:items-center lg:gap-10">
                        <div className="space-y-2.5 lg:col-span-5">
                            <div className="flex items-center gap-2.5">
                                <span className="flex size-9 shrink-0 items-center justify-center rounded-xl border border-border/60 bg-card text-foreground shadow-2xs">
                                    <Mail
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </span>
                                <h2
                                    id="newsletter-heading"
                                    className="font-heading text-xl font-bold tracking-tight text-foreground sm:text-2xl"
                                >
                                    City living guides &amp; new stays
                                </h2>
                            </div>
                            <p className="max-w-[46ch] text-sm leading-relaxed text-muted-foreground">
                                Occasional updates on new verified stays, city
                                guides, and seasonal offers. Unsubscribe
                                anytime.
                            </p>
                        </div>

                        <div className="lg:col-span-7">
                            {subscribed ? (
                                <div
                                    role="status"
                                    className="flex items-start gap-3 rounded-2xl border border-malon-sand bg-card p-5 text-foreground shadow-2xs dark:border-border"
                                >
                                    <MailCheck
                                        className="mt-0.5 size-5 shrink-0 text-malon-sage dark:text-malon-sand"
                                        aria-hidden="true"
                                    />
                                    <div>
                                        <p className="font-heading text-sm font-semibold">
                                            Subscription received
                                        </p>
                                        <p className="mt-0.5 text-xs text-brand-ink-subtle sm:text-sm">
                                            Check your inbox for confirmation.
                                        </p>
                                    </div>
                                </div>
                            ) : (
                                <form onSubmit={submit} className="space-y-3.5">
                                    <div className="grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                                        <div className="space-y-1.5">
                                            <Label
                                                htmlFor="newsletter-email"
                                                className="text-xs font-semibold text-brand-ink"
                                            >
                                                Email address
                                            </Label>
                                            <Input
                                                id="newsletter-email"
                                                name="email"
                                                type="email"
                                                value={email}
                                                onChange={(event) =>
                                                    setEmail(event.target.value)
                                                }
                                                placeholder="you@example.com"
                                                autoComplete="email"
                                                spellCheck={false}
                                                required
                                                className="h-11 bg-white"
                                            />
                                        </div>
                                        <Button
                                            type="submit"
                                            size="lg"
                                            className="h-11"
                                            disabled={
                                                processing || !marketingConsent
                                            }
                                        >
                                            {processing
                                                ? 'Subscribing…'
                                                : 'Subscribe'}
                                            {!processing && (
                                                <ArrowRight aria-hidden="true" />
                                            )}
                                        </Button>
                                    </div>

                                    <label className="flex cursor-pointer items-start gap-2.5 text-xs leading-relaxed text-brand-ink-subtle">
                                        <input
                                            id="homepage-marketing-consent"
                                            name="marketing_consent"
                                            type="checkbox"
                                            checked={marketingConsent}
                                            onChange={(event) =>
                                                setMarketingConsent(
                                                    event.target.checked,
                                                )
                                            }
                                            className="mt-0.5 size-4 shrink-0 accent-brand-accent"
                                        />
                                        <span>
                                            I agree to receive optional
                                            MalonStays marketing emails.
                                            Transactional booking updates are
                                            sent separately.
                                        </span>
                                    </label>
                                    <InputError
                                        message={
                                            localError ??
                                            pageErrors.email ??
                                            pageErrors.marketing_consent
                                        }
                                    />
                                </form>
                            )}
                        </div>
                    </div>
                </div>
            </ResponsiveContainer>
        </section>
    );
}
