import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, Phone } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import OtpInput from '@/components/otp-input';
import { login, register } from '@/routes';
import { request as requestCode, verify as verifyCode } from '@/routes/otp';

export default function OtpLogin() {
    const [step, setStep] = useState<'phone' | 'otp'>('phone');
    const [phone, setPhone] = useState('');
    const [otp, setOtp] = useState('');
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [countdown, setCountdown] = useState(0);

    useEffect(() => {
        if (countdown <= 0) return;
        const timer = setTimeout(() => setCountdown(countdown - 1), 1000);
        return () => clearTimeout(timer);
    }, [countdown]);

    const requestOtp = () => {
        setError('');
        router.post(
            requestCode.url(),
            { phone },
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
                onError: (errors) =>
                    setError(errors.phone ?? 'Unable to send a code.'),
                onSuccess: () => {
                    setOtp('');
                    setStep('otp');
                    setCountdown(60);
                },
            },
        );
    };

    const verifyOtp = () => {
        setError('');
        router.post(
            verifyCode.url(),
            { code: otp },
            {
                preserveScroll: true,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
                onError: (errors) =>
                    setError(errors.code ?? 'Unable to verify the code.'),
            },
        );
    };
    return (
        <>
            <Head title="Log in with OTP" />
            <div className="mb-6 grid grid-cols-2 rounded-xl border p-1">
                <Link
                    href={login()}
                    className="inline-flex h-10 items-center justify-center rounded-lg bg-white text-sm font-semibold"
                >
                    Log in
                </Link>
                <Link
                    href={register()}
                    className="inline-flex h-10 items-center justify-center rounded-lg text-sm"
                >
                    Create account
                </Link>
            </div>

            {step === 'phone' ? (
                <div className="flex flex-col gap-5">
                    <div className="grid gap-2">
                        <Label htmlFor="phone">Mobile number</Label>
                        <div className="relative">
                            <Phone className="absolute top-1/2 left-3.5 size-4 -translate-y-1/2" />
                            <Input
                                id="phone"
                                type="tel"
                                value={phone}
                                onChange={(e) => setPhone(e.target.value)}
                                placeholder="10-digit mobile number"
                                className="pl-10"
                                maxLength={10}
                            />
                        </div>
                    </div>
                    {error && <p className="text-sm text-red-500">{error}</p>}
                    <Button
                        onClick={requestOtp}
                        disabled={loading || phone.length !== 10}
                    >
                        {loading ? 'Sending...' : 'Send OTP'}
                        <ArrowRight className="ml-2 size-4" />
                    </Button>
                </div>
            ) : (
                <div className="flex flex-col gap-5">
                    <p className="text-center text-sm">
                        Enter the code sent to {phone}
                    </p>
                    <OtpInput
                        value={otp}
                        onChange={setOtp}
                        disabled={loading}
                    />
                    {error && (
                        <p className="text-center text-sm text-red-500">
                            {error}
                        </p>
                    )}
                    <Button
                        onClick={verifyOtp}
                        disabled={loading || otp.length !== 6}
                    >
                        {loading ? 'Verifying...' : 'Verify OTP'}
                    </Button>
                    <div className="flex justify-between text-sm">
                        <button
                            onClick={() => setStep('phone')}
                            className="text-blue-600"
                        >
                            Change number
                        </button>
                        {countdown > 0 ? (
                            <span className="text-gray-500">
                                Resend in {countdown}s
                            </span>
                        ) : (
                            <button
                                onClick={requestOtp}
                                className="text-blue-600"
                            >
                                Resend OTP
                            </button>
                        )}
                    </div>
                </div>
            )}
        </>
    );
}
