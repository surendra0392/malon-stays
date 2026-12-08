import { Link, useForm, usePage } from '@inertiajs/react';
import {
    Building2,
    Clock,
    Mail,
    MapPin,
    Phone,
    Scale,
    Send,
    ShieldCheck,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { MascotIllustration } from '@/components/brand/mascot-illustration';
import InputError from '@/components/input-error';
import { PublicPageHero } from '@/components/public/public-page-hero';
import { PublicSeoHead } from '@/components/public/public-seo-head';
import { SocialIcon, WhatsAppIcon } from '@/components/public/social-links';
import { ResponsiveContainer } from '@/components/shared/responsive-container';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { CONTACT_INFO, LAUNCH_CITIES } from '@/data/public-content';
import { faqs, grievanceRedressal } from '@/routes/public';
import { show as cityShow } from '@/routes/public/cities';
import type { SeoMetadata } from '@/types';

type ContactProps = {
    contact?: {
        phone: string;
        whatsapp: string;
        email: string;
        partners_email: string;
        hours: string;
        address: string;
    };
    social?: {
        facebook: { username: string; url: string };
        instagram: { username: string; url: string };
        whatsapp: { number: string; url: string };
    };
    seo?: SeoMetadata;
};

export default function Contact({ contact, social, seo }: ContactProps) {
    const { publicCities } = usePage().props;
    const activeCities =
        Array.isArray(publicCities) && publicCities.length > 0
            ? publicCities
            : LAUNCH_CITIES;
    const phoneDisplay = contact?.phone ?? CONTACT_INFO.phone.display;
    const whatsappDisplay = contact?.whatsapp ?? CONTACT_INFO.whatsapp.number;
    const whatsappHref = social?.whatsapp?.url ?? CONTACT_INFO.whatsapp.href;
    const supportEmail = contact?.email ?? CONTACT_INFO.emails.support;
    const partnersEmail =
        contact?.partners_email ?? CONTACT_INFO.emails.partners;
    const operatingHours = contact?.hours ?? CONTACT_INFO.hours;
    const officeAddress = contact?.address ?? CONTACT_INFO.officeAddress;

    // Contact form state (submitted to POST /contact)
    const contactForm = useForm<{
        name: string;
        email: string;
        mobile: string;
        subject: 'booking' | 'partner' | 'general';
        message: string;
    }>({
        name: '',
        email: '',
        mobile: '',
        subject: 'booking',
        message: '',
    });
    const [submitted, setSubmitted] = useState(false);

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        contactForm.post('/contact', {
            preserveScroll: true,
            onSuccess: () => {
                setSubmitted(true);
            },
        });
    };

    const handleWhatsAppPrefilled = () => {
        if (!whatsappHref) {
            return;
        }
        const text = encodeURIComponent(
            `Hi MalonStays Support,\nName: ${contactForm.data.name || 'Guest'}\nSubject: ${contactForm.data.subject}\nMessage: ${contactForm.data.message || 'I would like to inquire about stays.'}`,
        );
        window.open(
            `${whatsappHref}?text=${text}`,
            '_blank',
            'noopener,noreferrer',
        );
    };

    return (
        <>
            <PublicSeoHead
                seo={seo}
                fallbackTitle="Contact Us — Customer Support & Partner Desk | MalonStays"
                fallbackDescription="Contact MalonStays Customer Support or Partner Desk at support@malonstays.com, or connect with @malonstays across Hyderabad, Vijayawada, Guntur, and Visakhapatnam."
            />

            <PublicPageHero
                eyebrow="Contact &amp; Support"
                title="We’re here to help you find the right space for your story."
                description="Have questions about rooms, meal arrangements, or booking online? Reach our support desk via email, contact form, or official social channels."
                breadcrumbs={[{ label: 'Contact Us', current: true }]}
                badges={
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="peach">Customer Helpdesk</Badge>
                        <Badge
                            variant="outline"
                            className="border-brand-ink/20 text-brand-ink"
                        >
                            Launch Cities: HYD · VJA · GNT · VTZ
                        </Badge>
                    </div>
                }
            />

            {/* Quick Touchpoints Grid */}
            <section className="bg-brand-canvas py-12 sm:py-16">
                <ResponsiveContainer width="wide" className="space-y-10">
                    <div className="grid gap-6 sm:grid-cols-2 lg:grid-cols-4">
                        {/* WhatsApp Direct */}
                        <div className="flex flex-col justify-between rounded-2xl border border-emerald-200 bg-white p-6 shadow-malon-card transition-all duration-300 hover:shadow-malon-soft">
                            <div className="space-y-3">
                                <span className="flex size-11 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
                                    <WhatsAppIcon className="size-5" />
                                </span>
                                <h2 className="font-heading text-lg font-bold text-brand-ink">
                                    WhatsApp Chat
                                </h2>
                                <p className="text-xs leading-relaxed text-brand-ink-muted">
                                    Fastest response for booking inquiries, meal
                                    details, and reservation help.
                                </p>
                                <p className="font-heading text-base font-bold text-emerald-700">
                                    {whatsappDisplay ||
                                        'Pending owner confirmation'}
                                </p>
                            </div>
                            {whatsappHref ? (
                                <Button
                                    asChild
                                    variant="default"
                                    size="sm"
                                    className="mt-5 w-full bg-emerald-600 hover:bg-emerald-700 focus-visible:ring-emerald-500"
                                >
                                    <a
                                        href={whatsappHref}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        aria-label="Chat with MalonStays on WhatsApp"
                                    >
                                        <WhatsAppIcon className="size-4" />
                                        Chat on WhatsApp
                                    </a>
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled
                                    className="mt-5 w-full"
                                >
                                    <WhatsAppIcon className="size-4" />
                                    WhatsApp channel pending
                                </Button>
                            )}
                        </div>

                        {/* Phone Call */}
                        <div className="flex flex-col justify-between rounded-2xl border border-brand-surface bg-white p-6 shadow-malon-card transition-all duration-300 hover:shadow-malon-soft">
                            <div className="space-y-3">
                                <span className="flex size-11 items-center justify-center rounded-xl bg-brand-warm/30 text-brand-ink">
                                    <Phone
                                        className="size-5"
                                        aria-hidden="true"
                                    />
                                </span>
                                <h2 className="font-heading text-lg font-bold text-brand-ink">
                                    Phone Support
                                </h2>
                                <p className="text-xs leading-relaxed text-brand-ink-muted">
                                    Speak directly with our support desk during
                                    business hours.
                                </p>
                                <p className="font-heading text-base font-bold text-brand-ink">
                                    {phoneDisplay ||
                                        'Pending owner confirmation'}
                                </p>
                                <p className="text-[11px] text-brand-ink-muted">
                                    {operatingHours}
                                </p>
                            </div>
                            {phoneDisplay ? (
                                <Button
                                    asChild
                                    variant="outline"
                                    size="sm"
                                    className="mt-5 w-full"
                                >
                                    <a
                                        href={`tel:${phoneDisplay.replace(/\s+/g, '')}`}
                                    >
                                        <Phone
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Call {phoneDisplay}
                                    </a>
                                </Button>
                            ) : (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled
                                    className="mt-5 w-full"
                                >
                                    <Phone
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    Phone number pending
                                </Button>
                            )}
                        </div>

                        {/* Email Support */}
                        <div className="flex flex-col justify-between rounded-2xl border border-brand-surface bg-white p-6 shadow-malon-card transition-all duration-300 hover:shadow-malon-soft">
                            <div className="space-y-3">
                                <span className="flex size-11 items-center justify-center rounded-xl bg-brand-ink/10 text-brand-ink">
                                    <Mail
                                        className="size-5"
                                        aria-hidden="true"
                                    />
                                </span>
                                <h2 className="font-heading text-lg font-bold text-brand-ink">
                                    Email Helpdesk
                                </h2>
                                <p className="text-xs leading-relaxed text-brand-ink-muted">
                                    Send us your queries, partner proposals, or
                                    feedback.
                                </p>
                                <div className="space-y-1 text-xs">
                                    <p className="font-medium text-brand-ink">
                                        Guests:{' '}
                                        <a
                                            href={`mailto:${supportEmail}`}
                                            className="underline hover:text-brand-accent"
                                        >
                                            {supportEmail}
                                        </a>
                                    </p>
                                    <p className="font-medium text-brand-ink">
                                        Partners:{' '}
                                        <a
                                            href={`mailto:${partnersEmail}`}
                                            className="underline hover:text-brand-accent"
                                        >
                                            {partnersEmail}
                                        </a>
                                    </p>
                                </div>
                            </div>
                            <Button
                                asChild
                                variant="outline"
                                size="sm"
                                className="mt-5 w-full"
                            >
                                <a href={`mailto:${supportEmail}`}>
                                    <Mail
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    Send Email
                                </a>
                            </Button>
                        </div>

                        {/* Social Community */}
                        <div className="flex flex-col justify-between rounded-2xl border border-brand-warm/60 bg-white p-6 shadow-malon-card transition-all duration-300 hover:shadow-malon-soft">
                            <div className="space-y-3">
                                <span className="flex size-11 items-center justify-center rounded-xl bg-gradient-to-tr from-pink-500 via-rose-500 to-amber-500 text-white">
                                    <SocialIcon
                                        name="Instagram"
                                        className="size-5"
                                    />
                                </span>
                                <h2 className="font-heading text-lg font-bold text-brand-ink">
                                    Follow Socials
                                </h2>
                                <p className="text-xs leading-relaxed text-brand-ink-muted">
                                    Daily updates, hostel spotlights, and
                                    student living guides.
                                </p>
                                <div className="space-y-1 text-xs font-semibold text-brand-ink">
                                    <p>Instagram: @malonstays</p>
                                    <p>Facebook: @malonstays</p>
                                </div>
                            </div>
                            <div className="mt-5 flex gap-2">
                                <Button
                                    asChild
                                    size="sm"
                                    variant="outline"
                                    className="flex-1"
                                >
                                    <a
                                        href={
                                            social?.instagram?.url ??
                                            'https://instagram.com/malonstays'
                                        }
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        aria-label="Follow MalonStays on Instagram"
                                    >
                                        <SocialIcon
                                            name="Instagram"
                                            className="size-3.5"
                                        />
                                        Instagram
                                    </a>
                                </Button>
                                <Button
                                    asChild
                                    size="sm"
                                    variant="outline"
                                    className="flex-1"
                                >
                                    <a
                                        href={
                                            social?.facebook?.url ??
                                            'https://facebook.com/malonstays'
                                        }
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        aria-label="Follow MalonStays on Facebook"
                                    >
                                        <SocialIcon
                                            name="Facebook"
                                            className="size-3.5"
                                        />
                                        Facebook
                                    </a>
                                </Button>
                            </div>
                        </div>
                    </div>
                </ResponsiveContainer>
            </section>

            {/* Form & Operating Corridor Split */}
            <section className="bg-white py-14 sm:py-16 lg:py-20">
                <ResponsiveContainer width="wide" className="space-y-12">
                    <div className="grid gap-12 lg:grid-cols-12">
                        {/* Inquiry Form */}
                        <div className="lg:col-span-7">
                            <Card className="rounded-[24px] border-brand-surface shadow-malon-card">
                                <CardHeader className="space-y-2 pb-6">
                                    <Badge
                                        variant="peach"
                                        className="self-start"
                                    >
                                        Send a Message
                                    </Badge>
                                    <CardTitle className="font-heading text-2xl font-bold text-brand-ink">
                                        How can we help you today?
                                    </CardTitle>
                                    <CardDescription>
                                        Leave your details and message. Our
                                        customer team will reach back via phone,
                                        WhatsApp, or email.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    {submitted ? (
                                        <div className="space-y-5 rounded-2xl border border-emerald-200 bg-emerald-50/70 p-6 text-emerald-950">
                                            <div className="flex items-center gap-3">
                                                <span className="flex size-10 items-center justify-center rounded-xl bg-emerald-600 text-white">
                                                    <ShieldCheck className="size-5" />
                                                </span>
                                                <div>
                                                    <h3 className="font-heading text-lg font-bold">
                                                        Thank you,{' '}
                                                        {contactForm.data
                                                            .name ||
                                                            'valued customer'}
                                                        !
                                                    </h3>
                                                    <p className="text-xs text-emerald-800">
                                                        We have received your
                                                        message and will connect
                                                        within business hours.
                                                    </p>
                                                </div>
                                            </div>
                                            {whatsappHref && (
                                                <>
                                                    <p className="text-xs leading-relaxed text-emerald-800">
                                                        Need an urgent response?
                                                        You can send your
                                                        inquiry straight to our
                                                        active WhatsApp desk
                                                        right now:
                                                    </p>
                                                    <div className="flex flex-wrap items-center gap-3">
                                                        <Button
                                                            type="button"
                                                            onClick={
                                                                handleWhatsAppPrefilled
                                                            }
                                                            className="bg-emerald-600 hover:bg-emerald-700"
                                                        >
                                                            <WhatsAppIcon className="size-4" />
                                                            Forward Message to
                                                            WhatsApp Desk
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            onClick={() => {
                                                                contactForm.reset();
                                                                setSubmitted(
                                                                    false,
                                                                );
                                                            }}
                                                        >
                                                            Send another inquiry
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                            {!whatsappHref && (
                                                <div className="flex flex-wrap items-center gap-3">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        onClick={() => {
                                                            contactForm.reset();
                                                            setSubmitted(false);
                                                        }}
                                                    >
                                                        Send another inquiry
                                                    </Button>
                                                </div>
                                            )}
                                        </div>
                                    ) : (
                                        <form
                                            onSubmit={handleSubmit}
                                            className="space-y-5"
                                        >
                                            <div className="grid gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label htmlFor="contact-name">
                                                        Your Full Name *
                                                    </Label>
                                                    <Input
                                                        id="contact-name"
                                                        type="text"
                                                        value={
                                                            contactForm.data
                                                                .name
                                                        }
                                                        onChange={(e) =>
                                                            contactForm.setData(
                                                                'name',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="Enter your name"
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            contactForm.errors
                                                                .name
                                                        }
                                                    />
                                                </div>
                                                <div className="space-y-2">
                                                    <Label htmlFor="contact-mobile">
                                                        Mobile Number (WhatsApp)
                                                        *
                                                    </Label>
                                                    <Input
                                                        id="contact-mobile"
                                                        type="tel"
                                                        value={
                                                            contactForm.data
                                                                .mobile
                                                        }
                                                        onChange={(e) =>
                                                            contactForm.setData(
                                                                'mobile',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="+91 9876543210"
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            contactForm.errors
                                                                .mobile
                                                        }
                                                    />
                                                </div>
                                            </div>

                                            <div className="grid gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label htmlFor="contact-email">
                                                        Email Address *
                                                    </Label>
                                                    <Input
                                                        id="contact-email"
                                                        type="email"
                                                        value={
                                                            contactForm.data
                                                                .email
                                                        }
                                                        onChange={(e) =>
                                                            contactForm.setData(
                                                                'email',
                                                                e.target.value,
                                                            )
                                                        }
                                                        placeholder="you@example.com"
                                                        required
                                                    />
                                                    <InputError
                                                        message={
                                                            contactForm.errors
                                                                .email
                                                        }
                                                    />
                                                </div>
                                                <div className="space-y-2">
                                                    <Label htmlFor="contact-subject">
                                                        Topic / Purpose *
                                                    </Label>
                                                    <Select
                                                        value={
                                                            contactForm.data
                                                                .subject
                                                        }
                                                        onValueChange={(
                                                            value:
                                                                | 'booking'
                                                                | 'partner'
                                                                | 'general',
                                                        ) =>
                                                            contactForm.setData(
                                                                'subject',
                                                                value,
                                                            )
                                                        }
                                                    >
                                                        <SelectTrigger
                                                            id="contact-subject"
                                                            className="h-12 w-full text-base md:text-sm"
                                                        >
                                                            <SelectValue placeholder="Select topic / purpose" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="booking">
                                                                Stay / Booking
                                                                Assistance
                                                            </SelectItem>
                                                            <SelectItem value="partner">
                                                                List a Hostel,
                                                                PG or Homestay
                                                            </SelectItem>
                                                            <SelectItem value="general">
                                                                General Inquiry
                                                                or Feedback
                                                            </SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                    <InputError
                                                        message={
                                                            contactForm.errors
                                                                .subject
                                                        }
                                                    />
                                                </div>
                                            </div>

                                            <div className="space-y-2">
                                                <Label htmlFor="contact-message">
                                                    Your Message *
                                                </Label>
                                                <Textarea
                                                    id="contact-message"
                                                    value={
                                                        contactForm.data.message
                                                    }
                                                    onChange={(e) =>
                                                        contactForm.setData(
                                                            'message',
                                                            e.target.value,
                                                        )
                                                    }
                                                    rows={4}
                                                    placeholder="Tell us about the property, dates, food requirements, or questions you have..."
                                                    required
                                                />
                                                <InputError
                                                    message={
                                                        contactForm.errors
                                                            .message
                                                    }
                                                />
                                            </div>

                                            <div className="flex flex-wrap items-center justify-between gap-4 pt-2">
                                                <p className="text-xs text-brand-ink-muted">
                                                    Direct WhatsApp:{' '}
                                                    <span className="font-semibold text-brand-ink">
                                                        {whatsappDisplay ||
                                                            'Pending owner confirmation'}
                                                    </span>
                                                </p>
                                                <Button
                                                    type="submit"
                                                    disabled={
                                                        contactForm.processing
                                                    }
                                                    className="min-w-36"
                                                >
                                                    <Send
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                    {contactForm.processing
                                                        ? 'Sending…'
                                                        : 'Send Message'}
                                                </Button>
                                            </div>
                                        </form>
                                    )}
                                </CardContent>
                            </Card>
                        </div>

                        {/* Location, Operation & Statutory Box */}
                        <div className="space-y-6 lg:col-span-5">
                            {/* Friendly Helpdesk Companion */}
                            <Card className="rounded-[24px] border-brand-surface bg-white shadow-malon-card dark:border-border dark:bg-card">
                                <CardContent className="flex items-center gap-4 pt-6">
                                    <MascotIllustration
                                        variant="customer-support"
                                        size="xs"
                                        decorative
                                        className="w-24 shrink-0"
                                    />
                                    <div className="min-w-0 space-y-1">
                                        <p className="font-heading text-sm font-bold text-foreground">
                                            MalonStays Support Desk
                                        </p>
                                        <p className="text-xs leading-relaxed text-muted-foreground">
                                            Need booking updates, meal-schedule
                                            clarity, or partner help? Our team
                                            responds during active desk hours.
                                        </p>
                                    </div>
                                </CardContent>
                            </Card>

                            {/* Registered Office & Operating Hours */}
                            <Card className="rounded-[24px] border-brand-surface bg-brand-canvas/40 shadow-malon-card">
                                <CardHeader className="pb-3">
                                    <CardTitle className="flex items-center gap-2 font-heading text-lg font-bold text-brand-ink">
                                        <MapPin
                                            className="size-5 text-brand-accent"
                                            aria-hidden="true"
                                        />
                                        Corporate Office
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-4 text-xs leading-relaxed text-brand-ink-muted">
                                    <p className="font-medium text-brand-ink">
                                        {officeAddress}
                                    </p>
                                    <div className="flex items-center gap-2 border-t border-brand-surface/80 pt-3 text-brand-ink">
                                        <Clock
                                            className="size-4 text-brand-accent"
                                            aria-hidden="true"
                                        />
                                        <span>
                                            Operating Desk: {operatingHours}
                                        </span>
                                    </div>
                                </CardContent>
                            </Card>

                            {/* Launch Corridors */}
                            <Card className="rounded-[24px] border-brand-surface shadow-malon-card">
                                <CardHeader className="pb-3">
                                    <CardTitle className="flex items-center gap-2 font-heading text-base font-bold text-brand-ink">
                                        <Building2
                                            className="size-5 text-brand-ink"
                                            aria-hidden="true"
                                        />
                                        Our Launch Cities
                                    </CardTitle>
                                    <CardDescription>
                                        Verified stays with transparent food
                                        inclusions active in:
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <div className="flex flex-wrap gap-2">
                                        {activeCities.map((city) => (
                                            <Link
                                                key={city.slug}
                                                href={cityShow(city.slug)}
                                                className="inline-flex min-h-9 items-center rounded-full border border-brand-surface bg-white px-3.5 font-heading text-xs font-semibold text-brand-ink transition-colors hover:border-brand-accent hover:text-brand-accent"
                                            >
                                                {city.name}
                                            </Link>
                                        ))}
                                    </div>
                                </CardContent>
                            </Card>

                            {/* Statutory Grievance vs General Support Notice */}
                            <div className="rounded-2xl border border-amber-200 bg-amber-50/70 p-5 text-xs text-amber-950">
                                <div className="flex items-center gap-2 font-heading text-sm font-bold text-amber-900">
                                    <Scale
                                        className="size-4 text-amber-700"
                                        aria-hidden="true"
                                    />
                                    <span>Statutory Grievance Redressal</span>
                                </div>
                                <p className="mt-2 leading-relaxed text-amber-900/90">
                                    For unresolved disputes or regulatory
                                    escalations under the Consumer Protection
                                    Act, 2019 and E-Commerce Rules, 2020, visit
                                    our dedicated Grievance Redressal Cell with
                                    mandated statutory turnaround times.
                                </p>
                                <div className="mt-3 flex flex-wrap items-center gap-3">
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="sm"
                                        className="border-amber-300 bg-white hover:bg-amber-100"
                                    >
                                        <Link href={grievanceRedressal()}>
                                            View Grievance Officer &amp; SLAs →
                                        </Link>
                                    </Button>
                                    <Button asChild variant="ghost" size="sm">
                                        <Link href={faqs()}>Browse FAQs</Link>
                                    </Button>
                                </div>
                            </div>
                        </div>
                    </div>
                </ResponsiveContainer>
            </section>
        </>
    );
}
