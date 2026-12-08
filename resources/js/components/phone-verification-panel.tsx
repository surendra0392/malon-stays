import { router } from '@inertiajs/react';
import { useState } from 'react';
import OtpInput from '@/components/otp-input';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import * as partnerRoutes from '@/routes/owner/profile/phone';
import * as customerRoutes from '@/routes/profile/phone';

type Props = {
    phone: string;
    verified: boolean;
    role?: 'customer' | 'partner';
};

export function PhoneVerificationPanel({
    phone,
    verified,
    role = 'customer',
}: Props) {
    const [step, setStep] = useState<
        'idle' | 'verify' | 'change' | 'verify-change'
    >('idle');
    const [newPhone, setNewPhone] = useState('');
    const [code, setCode] = useState('');
    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const routes = role === 'partner' ? partnerRoutes : customerRoutes;

    function submit(
        url: string,
        data: Record<string, string>,
        next: typeof step,
    ) {
        setError('');
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
            onError: (errors) =>
                setError(
                    Object.values(errors)[0] ??
                        'Unable to complete the request.',
                ),
            onSuccess: () => {
                setStep(next);
                setCode('');
                setPassword('');
                if (next === 'idle') setNewPhone('');
            },
        });
    }

    return (
        <div className="space-y-4">
            <p className="text-sm">
                Mobile {phone || 'not set'} ·{' '}
                {verified ? 'Verified' : 'Unverified'}
            </p>
            {step === 'idle' && (
                <div className="flex flex-wrap gap-2">
                    {phone && !verified && (
                        <Button
                            type="button"
                            size="sm"
                            disabled={busy}
                            onClick={() =>
                                submit(
                                    routes.requestVerification.url(),
                                    {},
                                    'verify',
                                )
                            }
                        >
                            Send verification code
                        </Button>
                    )}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => {
                            setError('');
                            setStep('change');
                        }}
                    >
                        Change number
                    </Button>
                </div>
            )}

            {step === 'change' && (
                <div className="grid gap-2">
                    <Label htmlFor="verification-new-phone">
                        New mobile number
                    </Label>
                    <Input
                        id="verification-new-phone"
                        type="tel"
                        autoComplete="tel"
                        value={newPhone}
                        onChange={(event) => setNewPhone(event.target.value)}
                    />
                    <Label htmlFor="verification-password">
                        Current password
                    </Label>
                    <PasswordInput
                        id="verification-password"
                        autoComplete="current-password"
                        value={password}
                        onChange={(event) => setPassword(event.target.value)}
                    />
                    <Button
                        type="button"
                        disabled={busy || !newPhone.trim() || !password}
                        onClick={() =>
                            submit(
                                routes.requestChange.url(),
                                {
                                    new_phone: newPhone,
                                    current_password: password,
                                },
                                'verify-change',
                            )
                        }
                    >
                        Send code
                    </Button>
                </div>
            )}

            {(step === 'verify' || step === 'verify-change') && (
                <div className="grid gap-2">
                    <p className="text-sm">
                        Enter the code sent to{' '}
                        {step === 'verify' ? phone : newPhone}.
                    </p>
                    <OtpInput value={code} onChange={setCode} disabled={busy} />
                    <Button
                        type="button"
                        disabled={busy || code.length !== 6}
                        onClick={() =>
                            submit(
                                step === 'verify'
                                    ? routes.verify.url()
                                    : routes.verifyChange.url(),
                                { code },
                                'idle',
                            )
                        }
                    >
                        Confirm code
                    </Button>
                </div>
            )}

            {step !== 'idle' && (
                <Button
                    type="button"
                    variant="ghost"
                    disabled={busy}
                    onClick={() => {
                        setStep('idle');
                        setCode('');
                        setPassword('');
                        setError('');
                    }}
                >
                    Cancel
                </Button>
            )}
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
