import React, { useEffect, useState } from 'react';
import {
    KeyboardAvoidingView,
    Platform,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import { AlertCircle } from 'lucide-react-native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useOtpFeature } from '../../src/components/PhoneCodeFlow';
import { RegistrationPhoneVerification } from '../../src/components/RegistrationPhoneVerification';
import { useAuth } from '../../src/auth/AuthContext';
import { BrandLogo } from '../../src/components/BrandLogo';
import { Button } from '../../src/components/Button';
import { Input } from '../../src/components/Input';
import { BorderRadius, Spacing } from '../../src/theme/spacing';
import { useAppTheme } from '../../src/theme/ThemeContext';
import { Typography } from '../../src/theme/typography';

export default function CustomerRegisterScreen() {
    const router = useRouter();
    const { theme, isDark } = useAppTheme();
    const params = useLocalSearchParams<{ referral_code?: string }>();
    const { registerCustomer, consumePendingRedirect } = useAuth();

    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [phone, setPhone] = useState('');
    const otpEnabled = useOtpFeature('customer_registration');
    const [registrationGrant, setRegistrationGrant] = useState<string>();
    const [password, setPassword] = useState('');
    const [referralCode, setReferralCode] = useState(
        typeof params.referral_code === 'string' ? params.referral_code : '',
    );
    const [termsAccepted, setTermsAccepted] = useState(false);
    const [loading, setLoading] = useState(false);
    const [errorMessage, setErrorMessage] = useState('');

    useEffect(() => {
        if (typeof params.referral_code === 'string' && params.referral_code) {
            setReferralCode(params.referral_code);
        }
    }, [params.referral_code]);

    const handleRegister = async () => {
        if (!name.trim() || !email.trim() || !password) {
            setErrorMessage('Please fill in your name, email, and password.');
            return;
        }

        if (otpEnabled && !registrationGrant) {
            setErrorMessage('Verify your mobile number before registering.');
            return;
        }
        if (!phone.trim()) {
            setErrorMessage('Please provide your mobile phone number.');
            return;
        }

        if (password.length < 8) {
            setErrorMessage('Password must be at least 8 characters long.');
            return;
        }

        if (!termsAccepted) {
            setErrorMessage(
                'Please accept the Terms & Conditions and Privacy Policy.',
            );
            return;
        }

        setLoading(true);
        setErrorMessage('');
        try {
            await registerCustomer({
                name: name.trim(),
                email: email.trim(),
                phone: phone.trim(),
                registration_token: otpEnabled ? registrationGrant : undefined,
                password,
                terms_accepted: termsAccepted,
                marketing_consent: false,
                ...(referralCode.trim()
                    ? { referral_code: referralCode.trim().toUpperCase() }
                    : {}),
            });
            const pendingTarget = consumePendingRedirect();
            router.replace((pendingTarget || '/(customer)/explore') as never);
        } catch (err: any) {
            setErrorMessage(
                err?.message || 'Registration failed. Please check the form.',
            );
        } finally {
            setLoading(false);
        }
    };

    return (
        <KeyboardAvoidingView
            behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
            style={[styles.keyboardView, { backgroundColor: theme.background }]}
        >
            <ScrollView
                contentContainerStyle={styles.container}
                keyboardShouldPersistTaps="handled"
            >
                <View style={styles.header}>
                    <BrandLogo
                        size={156}
                        tone={isDark ? 'light' : 'dark'}
                        style={styles.brandLogo}
                    />
                    <Text style={[styles.title, { color: theme.textPrimary }]}>
                        Join MalonStays
                    </Text>
                    <Text
                        style={[
                            styles.subtitle,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Create your customer account to book verified stays with
                        clear food and meal details.
                    </Text>
                </View>

                {errorMessage ? (
                    <View
                        style={[
                            styles.errorBox,
                            {
                                backgroundColor: theme.errorBg,
                                borderColor: theme.errorBorder,
                            },
                        ]}
                    >
                        <AlertCircle
                            size={16}
                            color={theme.errorFg}
                            style={{ marginRight: 6 }}
                        />
                        <Text
                            style={[styles.errorText, { color: theme.errorFg }]}
                        >
                            {errorMessage}
                        </Text>
                    </View>
                ) : null}

                <View
                    style={[
                        styles.form,
                        {
                            backgroundColor: theme.surface,
                            borderColor: theme.border,
                        },
                    ]}
                >
                    <Input
                        testID="register-name-input"
                        label="Full Name"
                        placeholder="Aditya Varma"
                        value={name}
                        onChangeText={setName}
                    />

                    <Input
                        testID="register-email-input"
                        label="Email Address"
                        placeholder="aditya@example.com"
                        keyboardType="email-address"
                        autoCapitalize="none"
                        value={email}
                        onChangeText={setEmail}
                    />

                    <Input
                        testID="register-phone-input"
                        label="Mobile Phone (Required)"
                        placeholder="+91 98765 43210"
                        keyboardType="phone-pad"
                        value={phone}
                        onChangeText={(value) => {
                            setPhone(value);
                            setRegistrationGrant(undefined);
                        }}
                    />
                    {otpEnabled && (
                        <RegistrationPhoneVerification
                            role="customer"
                            phone={phone}
                            verified={Boolean(registrationGrant)}
                            onVerified={setRegistrationGrant}
                        />
                    )}

                    <Input
                        testID="register-password-input"
                        label="Password (min 8 characters)"
                        placeholder="••••••••"
                        secureTextEntry
                        value={password}
                        onChangeText={setPassword}
                    />

                    <Input
                        testID="register-referral-input"
                        label="Referral Code (Optional)"
                        placeholder="e.g. MALONFRIEND"
                        autoCapitalize="characters"
                        autoCorrect={false}
                        value={referralCode}
                        onChangeText={setReferralCode}
                    />

                    {/* Terms & Conditions Acceptance */}
                    <View style={styles.termsRow}>
                        <TouchableOpacity
                            testID="register-terms-checkbox"
                            style={styles.checkboxHitTarget}
                            activeOpacity={0.8}
                            accessibilityRole="checkbox"
                            accessibilityLabel="Accept Terms & Conditions and Privacy Policy"
                            accessibilityState={{ checked: termsAccepted }}
                            onPress={() => setTermsAccepted(!termsAccepted)}
                        >
                            <View
                                style={[
                                    styles.checkbox,
                                    {
                                        borderColor: termsAccepted
                                            ? theme.primaryAction
                                            : theme.inputBorder,
                                        backgroundColor: termsAccepted
                                            ? theme.primaryAction
                                            : theme.inputBg,
                                    },
                                ]}
                            >
                                {termsAccepted && (
                                    <Text
                                        style={[
                                            styles.checkmark,
                                            { color: theme.primaryActionText },
                                        ]}
                                    >
                                        ✓
                                    </Text>
                                )}
                            </View>
                        </TouchableOpacity>
                        <Text
                            style={[
                                styles.termsText,
                                { color: theme.textSecondary },
                            ]}
                        >
                            <Text
                                onPress={() => setTermsAccepted(!termsAccepted)}
                            >
                                I accept the{' '}
                            </Text>
                            <Text
                                style={[
                                    styles.termsLink,
                                    { color: theme.textPrimary },
                                ]}
                                onPress={() => router.push('/legal/terms')}
                            >
                                Terms & Conditions
                            </Text>
                            <Text
                                onPress={() => setTermsAccepted(!termsAccepted)}
                            >
                                {' '}
                                and{' '}
                            </Text>
                            <Text
                                style={[
                                    styles.termsLink,
                                    { color: theme.textPrimary },
                                ]}
                                onPress={() => router.push('/legal/privacy')}
                            >
                                Privacy Policy
                            </Text>
                            .
                        </Text>
                    </View>

                    <Button
                        testID="register-submit-button"
                        title="Create Customer Account"
                        variant="primary"
                        size="lg"
                        loading={loading}
                        onPress={handleRegister}
                        style={styles.submitButton}
                    />
                </View>

                <View style={styles.footer}>
                    <Text
                        style={[
                            styles.footerText,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Already have an account?{' '}
                    </Text>
                    <TouchableOpacity
                        style={styles.footerLinkBtn}
                        accessibilityRole="button"
                        onPress={() => router.replace('/(auth)/customer-login')}
                    >
                        <Text
                            style={[
                                styles.linkText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            Sign In
                        </Text>
                    </TouchableOpacity>
                </View>
            </ScrollView>
        </KeyboardAvoidingView>
    );
}

const styles = StyleSheet.create({
    keyboardView: {
        flex: 1,
    },
    container: {
        padding: Spacing.xl,
        flexGrow: 1,
        justifyContent: 'center',
    },
    header: {
        marginBottom: Spacing.xl,
    },
    brandLogo: {
        alignSelf: 'flex-start',
        marginBottom: Spacing.base,
    },
    title: {
        fontSize: Typography.fontSize.xxl,
        fontWeight: '800',
        marginBottom: Spacing.xs,
    },
    subtitle: {
        fontSize: Typography.fontSize.sm,
        lineHeight: 20,
    },
    errorBox: {
        flexDirection: 'row',
        alignItems: 'center',
        padding: Spacing.md,
        borderRadius: BorderRadius.md,
        marginBottom: Spacing.base,
        borderWidth: 1,
    },
    errorText: {
        flex: 1,
        fontSize: Typography.fontSize.sm,
        fontWeight: '600',
    },
    form: {
        padding: Spacing.xl,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
    },
    submitButton: {
        marginTop: Spacing.md,
    },
    termsRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginVertical: Spacing.xs,
    },
    checkboxHitTarget: {
        width: 44,
        height: 44,
        alignItems: 'center',
        justifyContent: 'center',
        marginLeft: -10,
    },
    checkbox: {
        width: 22,
        height: 22,
        borderRadius: 5,
        borderWidth: 2,
        alignItems: 'center',
        justifyContent: 'center',
    },
    checkmark: {
        fontSize: 12,
        fontWeight: '800',
        lineHeight: 14,
    },
    termsText: {
        flex: 1,
        fontFamily: Typography.fontFamily.body,
        fontSize: Typography.fontSize.xs,
        lineHeight: 18,
    },
    termsLink: {
        fontFamily: Typography.fontFamily.bodyBold,
        textDecorationLine: 'underline',
    },
    footer: {
        flexDirection: 'row',
        justifyContent: 'center',
        alignItems: 'center',
        marginTop: Spacing.lg,
    },
    footerLinkBtn: {
        minHeight: 44,
        justifyContent: 'center',
        paddingHorizontal: 4,
    },
    footerText: {
        fontFamily: Typography.fontFamily.body,
        fontSize: Typography.fontSize.sm,
    },
    linkText: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: Typography.fontSize.sm,
        textDecorationLine: 'underline',
    },
});
