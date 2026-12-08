import { router } from '@inertiajs/react';
import { useState } from 'react';
import OtpInput from '@/components/otp-input';
import { Button } from '@/components/ui/button';
import * as customer from '@/routes/otp/register';
import * as partner from '@/routes/owner/otp/register';

export default function RegistrationPhoneVerification({
    phone,
    role,
}: {
    phone: string;
    role: 'customer' | 'partner';
}) {
    const [sent, setSent] = useState(false);
    const [verified, setVerified] = useState(false);
    const [busy, setBusy] = useState(false);
    const [code, setCode] = useState('');
    const [error, setError] = useState('');
    const routes = role === 'partner' ? partner : customer;

    function submit(verifying: boolean) {
        setError('');
        router.post(
            verifying ? routes.verify.url() : routes.request.url(),
            verifying ? { code } : { phone },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) =>
                    setError(
                        Object.values(errors)[0] ??
                            'Unable to verify your mobile number.',
                    ),
                onSuccess: () => {
                    setSent(true);
                    setVerified(verifying);
                    setCode('');
                },
            },
        );
    }

    if (verified) {
        return (
            <p role="status" className="text-sm">
                Mobile number verified
            </p>
        );
    }

    return (
        <div className="grid gap-2">
            {sent && (
                <>
                    <OtpInput value={code} onChange={setCode} disabled={busy} />
                    <Button
                        type="button"
                        disabled={busy || code.length !== 6}
                        onClick={() => submit(true)}
                    >
                        Confirm code
                    </Button>
                </>
            )}
            <Button
                type="button"
                variant="outline"
                disabled={busy || phone.replace(/\D/g, '').length < 10}
                onClick={() => submit(false)}
            >
                {sent ? 'Resend code' : 'Send verification code'}
            </Button>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
