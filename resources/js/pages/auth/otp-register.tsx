import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowRight, Phone, User, Mail, Lock } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import OtpInput from '@/components/otp-input';
import { login } from '@/routes';
import {
    request as requestCode,
    verify as verifyCode,
    complete,
} from '@/routes/otp/register';

export default function OtpRegister() {
    const [step, setStep] = useState<'phone' | 'otp' | 'details'>('phone');
    const [phone, setPhone] = useState('');
    const [otp, setOtp] = useState('');
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [countdown, setCountdown] = useState(0);
    const [form, setForm] = useState({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        terms: false,
    });

    useEffect(() => {
        if (countdown <= 0) return;
        const timer = setTimeout(() => setCountdown(countdown - 1), 1000);
        return () => clearTimeout(timer);
    }, [countdown]);

    const submit = (
        url: string,
        data: Record<string, string | boolean>,
        onSuccess?: () => void,
    ) => {
        setError('');
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
            onError: (errors) =>
                setError(
                    Object.values(errors)[0] ??
                        'Unable to complete the request.',
                ),
            onSuccess,
        });
    };

    const requestOtp = () =>
        submit(requestCode.url(), { phone }, () => {
            setOtp('');
            setStep('otp');
            setCountdown(60);
        });

    const verifyOtp = () =>
        submit(verifyCode.url(), { code: otp }, () => setStep('details'));

    const completeRegistration = (event: React.FormEvent) => {
        event.preventDefault();
        submit(complete.url(), form);
    };
    return (
        <>
            <Head title="Register" />
            <div className="mb-6 text-center">
                <h1 className="text-2xl font-bold">Create account</h1>
                <p className="text-sm text-gray-500">
                    Verify your mobile number to register
                </p>
            </div>

            {step === 'phone' && (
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
                        {loading ? 'Sending...' : 'Send OTP'}{' '}
                        <ArrowRight className="ml-2 size-4" />
                    </Button>
                    <p className="text-center text-sm">
                        Already have an account?{' '}
                        <Link href={login()} className="text-blue-600">
                            Log in
                        </Link>
                    </p>
                </div>
            )}

            {step === 'otp' && (
                <div className="flex flex-col gap-5">
                    <p className="text-center text-sm">OTP sent to {phone}</p>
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

            {step === 'details' && (
                <form
                    onSubmit={completeRegistration}
                    className="flex flex-col gap-5"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <div className="relative">
                            <User className="absolute top-1/2 left-3.5 size-4 -translate-y-1/2" />
                            <Input
                                id="name"
                                value={form.name}
                                onChange={(e) =>
                                    setForm({ ...form, name: e.target.value })
                                }
                                placeholder="Full name"
                                className="pl-10"
                                required
                            />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="email">Email</Label>
                        <div className="relative">
                            <Mail className="absolute top-1/2 left-3.5 size-4 -translate-y-1/2" />
                            <Input
                                id="email"
                                type="email"
                                value={form.email}
                                onChange={(e) =>
                                    setForm({ ...form, email: e.target.value })
                                }
                                placeholder="you@example.com"
                                className="pl-10"
                                required
                            />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="password">Password</Label>
                        <div className="relative">
                            <Lock className="absolute top-1/2 left-3.5 size-4 -translate-y-1/2" />
                            <Input
                                id="password"
                                type="password"
                                value={form.password}
                                onChange={(e) =>
                                    setForm({
                                        ...form,
                                        password: e.target.value,
                                    })
                                }
                                placeholder="Min 8 characters"
                                className="pl-10"
                                required
                            />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="password_confirmation">
                            Confirm password
                        </Label>
                        <Input
                            id="password_confirmation"
                            type="password"
                            value={form.password_confirmation}
                            onChange={(e) =>
                                setForm({
                                    ...form,
                                    password_confirmation: e.target.value,
                                })
                            }
                            required
                        />
                    </div>
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="terms"
                            checked={form.terms}
                            onCheckedChange={(v) =>
                                setForm({ ...form, terms: !!v })
                            }
                        />
                        <Label htmlFor="terms" className="text-sm">
                            I accept the terms and privacy policy
                        </Label>
                    </div>
                    {error && <p className="text-sm text-red-500">{error}</p>}
                    <Button type="submit" disabled={loading || !form.terms}>
                        {loading ? 'Creating account...' : 'Create account'}{' '}
                        <ArrowRight className="ml-2 size-4" />
                    </Button>
                </form>
            )}
        </>
    );
}
