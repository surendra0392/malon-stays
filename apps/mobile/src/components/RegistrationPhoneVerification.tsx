import { useEffect, useState } from 'react';
import { Text } from 'react-native';
import { OtpApi, type OtpRole } from '../api/otp';
import { PhoneCodeFlow } from './PhoneCodeFlow';

type Props = {
    role: OtpRole;
    phone: string;
    verified: boolean;
    onVerified: (grant: string | undefined) => void;
};

export function RegistrationPhoneVerification({
    role,
    phone,
    verified,
    onVerified,
}: Props) {
    const [expiresAt, setExpiresAt] = useState(0);
    useEffect(() => {
        if (!verified || expiresAt === 0) return;
        const timer = setTimeout(
            () => onVerified(undefined),
            Math.max(0, expiresAt - Date.now()),
        );
        return () => clearTimeout(timer);
    }, [expiresAt, onVerified, verified]);

    if (verified) {
        return (
            <Text accessibilityLiveRegion="polite">Mobile number verified</Text>
        );
    }

    return (
        <PhoneCodeFlow
            key={phone}
            disabled={phone.replace(/\D/g, '').length < 10}
            requestCode={async () => {
                const response = await OtpApi.requestRegistration(role, phone);
                return response.data;
            }}
            verifyCode={async (challengeId, code) => {
                const response = await OtpApi.verifyRegistration(
                    role,
                    phone,
                    challengeId,
                    code,
                );
                if (!response.data.registration_token)
                    throw new Error(
                        'Registration authorization is unavailable.',
                    );
                setExpiresAt(Date.now() + response.data.expires_in * 1000);
                onVerified(response.data.registration_token);
            }}
        />
    );
}
