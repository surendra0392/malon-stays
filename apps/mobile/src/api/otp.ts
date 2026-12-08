import { ApiClient } from './client.ts';
import type { ApiResponse, CustomerProfile, OwnerProfile } from './types';

export type OtpRole = 'customer' | 'partner';
export type PhoneAction = 'verify' | 'change';

type OtpFeatures = {
    customer_login: boolean;
    customer_registration: boolean;
    customer_verification: boolean;
    partner_registration: boolean;
    partner_verification: boolean;
};

export type OtpChallenge = {
    challenge_id: string;
    expires_in: number;
    resend_in: number;
};
type VerifiedRegistration = { registration_token: string; expires_in: number };
const principal = (role: OtpRole) =>
    role === 'partner' ? 'owner' : 'customer';

export const OtpApi = {
    features: () => ApiClient.get<ApiResponse<OtpFeatures>>('auth/features'),
    requestLogin: (phone: string) =>
        ApiClient.post<ApiResponse<OtpChallenge>>('auth/customer/request-otp', {
            phone,
            purpose: 'customer_login',
        }),
    verifyLogin: (phone: string, challengeId: string, code: string) =>
        ApiClient.post<ApiResponse<{ token: string; user: CustomerProfile }>>(
            'auth/customer/verify-otp',
            {
                phone,
                challenge_id: challengeId,
                code,
                purpose: 'customer_login',
            },
        ),
    requestRegistration: (role: OtpRole, phone: string) =>
        ApiClient.post<ApiResponse<OtpChallenge>>(
            `auth/${principal(role)}/request-otp`,
            { phone, purpose: `${role}_registration` },
        ),
    verifyRegistration: (
        role: OtpRole,
        phone: string,
        challengeId: string,
        code: string,
    ) =>
        ApiClient.post<ApiResponse<VerifiedRegistration>>(
            `auth/${principal(role)}/verify-otp`,
            {
                phone,
                challenge_id: challengeId,
                code,
                purpose: `${role}_registration`,
            },
        ),
    requestProfile: (
        role: OtpRole,
        action: PhoneAction,
        phone?: string,
        currentPassword?: string,
    ) =>
        ApiClient.post<ApiResponse<OtpChallenge>>(
            `${principal(role)}/profile/phone/request-otp`,
            { action, phone, current_password: currentPassword },
        ),
    verifyProfile: (
        role: OtpRole,
        action: PhoneAction,
        challengeId: string,
        code: string,
        phone?: string,
    ) =>
        ApiClient.post<ApiResponse<CustomerProfile | OwnerProfile>>(
            `${principal(role)}/profile/phone/verify-otp`,
            { action, phone, challenge_id: challengeId, code },
        ),
};

export type OtpFeature = keyof OtpFeatures;
