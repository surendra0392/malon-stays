import { useEffect, useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import type { OtpChallenge, OtpFeature } from '../api/otp';
import { OtpApi } from '../api/otp';
import { Colors } from '../theme/colors';
import { Spacing } from '../theme/spacing';
import { Button } from './Button';
import { OtpInput } from './OtpInput';

type Props = {
    requestCode: () => Promise<OtpChallenge>;
    verifyCode: (challengeId: string, code: string) => Promise<void>;
    disabled?: boolean;
    allowResend?: boolean;
    onCodeSent?: () => void;
};

export function useOtpFeature(feature: OtpFeature): boolean {
    const [enabled, setEnabled] = useState(false);
    useEffect(() => {
        let active = true;
        void OtpApi.features()
            .then((response) => {
                if (active) setEnabled(response.data?.[feature] === true);
            })
            .catch(() => {
                if (active) setEnabled(false);
            });
        return () => {
            active = false;
        };
    }, [feature]);

    return enabled;
}

export function PhoneCodeFlow({
    requestCode,
    verifyCode,
    disabled,
    allowResend = true,
    onCodeSent,
}: Props) {
    const [challenge, setChallenge] = useState<OtpChallenge | null>(null);
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [resendAt, setResendAt] = useState(0);
    const [expiresAt, setExpiresAt] = useState(0);
    const [clock, setClock] = useState(0);

    useEffect(() => {
        if (!challenge) return;
        const timer = setInterval(() => setClock(Date.now()), 1000);
        return () => clearInterval(timer);
    }, [challenge]);

    const expired = challenge !== null && clock >= expiresAt;
    const wait = Math.max(0, Math.ceil((resendAt - clock) / 1000));

    async function send() {
        setBusy(true);
        setError('');
        try {
            const next = await requestCode();
            const time = Date.now();
            setClock(time);
            setExpiresAt(time + next.expires_in * 1000);
            setResendAt(time + next.resend_in * 1000);
            setChallenge(next);
            setCode('');
            onCodeSent?.();
        } catch (failure) {
            setError(
                failure instanceof Error
                    ? failure.message
                    : 'Unable to send a code.',
            );
        } finally {
            setBusy(false);
        }
    }

    async function verify() {
        if (!challenge || Date.now() >= expiresAt) return;
        setBusy(true);
        setError('');
        try {
            await verifyCode(challenge.challenge_id, code);
            setChallenge(null);
        } catch (failure) {
            setError(
                failure instanceof Error
                    ? failure.message
                    : 'Unable to verify the code.',
            );
        } finally {
            setCode('');
            setBusy(false);
        }
    }

    return (
        <View style={styles.flow}>
            {challenge && !expired ? (
                <>
                    <OtpInput value={code} onChange={setCode} disabled={busy} />
                    <Button
                        title="Confirm code"
                        loading={busy}
                        disabled={code.length !== 6}
                        onPress={() => void verify()}
                    />
                </>
            ) : null}
            {expired ? (
                <Text accessibilityLiveRegion="polite">
                    This verification code expired.
                </Text>
            ) : null}
            {!challenge || allowResend ? (
                <Button
                    title={
                        challenge
                            ? wait > 0
                                ? `Resend in ${wait}s`
                                : 'Resend code'
                            : 'Send verification code'
                    }
                    variant="outline"
                    disabled={disabled || busy || wait > 0}
                    onPress={() => void send()}
                />
            ) : null}
            {error ? (
                <Text
                    accessibilityRole="alert"
                    accessibilityLiveRegion="polite"
                    style={styles.error}
                >
                    {error}
                </Text>
            ) : null}
        </View>
    );
}

const styles = StyleSheet.create({
    flow: { gap: Spacing.sm },
    error: { color: Colors.danger },
});
