import React, { useEffect, useState } from 'react';
import {
    Alert,
    KeyboardAvoidingView,
    Modal,
    Platform,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import { AlertCircle, ShieldCheck, X } from 'lucide-react-native';
import { useRouter } from 'expo-router';
import { useAuth } from '../../src/auth/AuthContext';
import { classifyCustomerLoginError } from '../../src/auth/payloads';
import { PublicApi } from '../../src/api/public';
import { BrandLogo } from '../../src/components/BrandLogo';
import { MascotIllustration } from '../../src/components/brand/MascotIllustration';
import { Button } from '../../src/components/Button';
import { Input } from '../../src/components/Input';
import { BorderRadius, Spacing } from '../../src/theme/spacing';
import { useAppTheme } from '../../src/theme/ThemeContext';
import { Typography } from '../../src/theme/typography';

export default function OwnerLoginScreen() {
    const router = useRouter();
    const { theme, isDark } = useAppTheme();
    const {
        loginPartner,
        authNotice,
        clearAuthNotice,
        consumePendingRedirect,
    } = useAuth();

    const [loginIdentifier, setLoginIdentifier] = useState('');
    const [password, setPassword] = useState('');
    const [retryCountdownSeconds, setRetryCountdownSeconds] = useState(0);
    const [loading, setLoading] = useState(false);
    const [errorMessage, setErrorMessage] = useState('');

    // Forgot Password State
    const [showForgotModal, setShowForgotModal] = useState(false);
    const [resetEmail, setResetEmail] = useState('');
    const [resetLoading, setResetLoading] = useState(false);

    useEffect(() => {
        if (retryCountdownSeconds <= 0) {
            return;
        }
        const timer = setInterval(() => {
            setRetryCountdownSeconds((prev) => (prev > 1 ? prev - 1 : 0));
        }, 1000);
        return () => clearInterval(timer);
    }, [retryCountdownSeconds]);

    const handlePartnerLogin = async () => {
        if (retryCountdownSeconds > 0) {
            return;
        }

        if (!loginIdentifier.trim() || !password) {
            setErrorMessage(
                'Please enter your partner email or mobile phone and password.',
            );
            return;
        }

        setLoading(true);
        setErrorMessage('');
        clearAuthNotice();
        try {
            await loginPartner(loginIdentifier.trim(), password);
            const pendingTarget = consumePendingRedirect();
            const safeTarget =
                pendingTarget &&
                (pendingTarget.startsWith('/(partner)') ||
                    pendingTarget.startsWith('/help') ||
                    pendingTarget.startsWith('/legal'))
                    ? pendingTarget
                    : '/(partner)/dashboard';
            router.replace(safeTarget as never);
        } catch (err: any) {
            const classification = classifyCustomerLoginError(err);
            if (
                classification.kind === 'rate_limited' &&
                classification.retryAfterSeconds &&
                classification.retryAfterSeconds > 0
            ) {
                setRetryCountdownSeconds(classification.retryAfterSeconds);
            }
            setErrorMessage(
                classification.message ||
                    'Partner sign in failed. Please verify your credentials.',
            );
        } finally {
            setLoading(false);
        }
    };

    const handleForgotPassword = async () => {
        if (!resetEmail.trim() || !resetEmail.includes('@')) {
            Alert.alert(
                'Required',
                'Please enter a valid registered partner email address.',
            );
            return;
        }

        try {
            setResetLoading(true);
            await PublicApi.forgotPassword(resetEmail.trim(), 'owner');
            Alert.alert(
                'Reset Link Dispatched',
                'If a partner account is registered with this email, password recovery instructions have been sent.',
            );
            setShowForgotModal(false);
            setResetEmail('');
        } catch (err: any) {
            Alert.alert(
                'Request Failed',
                err.message ||
                    'Could not dispatch reset email. Please verify your email and try again.',
            );
        } finally {
            setResetLoading(false);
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
                    <View
                        style={{
                            flexDirection: 'row',
                            alignItems: 'center',
                            justifyContent: 'space-between',
                            gap: Spacing.sm,
                        }}
                    >
                        <BrandLogo
                            size={180}
                            tone={isDark ? 'light' : 'dark'}
                        />
                        <MascotIllustration
                            variant="welcome"
                            maxWidth={68}
                            decorative
                        />
                    </View>

                    {/* Role Segmented Switch */}
                    <View
                        style={[
                            styles.segmentedContainer,
                            {
                                backgroundColor: theme.surfaceSubtle,
                                borderColor: theme.border,
                            },
                        ]}
                    >
                        <TouchableOpacity
                            style={styles.segmentTab}
                            accessibilityRole="button"
                            accessibilityLabel="Switch to Customer Sign In"
                            onPress={() => {
                                clearAuthNotice();
                                router.replace('/(auth)/customer-login');
                            }}
                            activeOpacity={0.8}
                        >
                            <Text
                                style={[
                                    styles.segmentText,
                                    { color: theme.textSecondary },
                                ]}
                            >
                                Customer
                            </Text>
                        </TouchableOpacity>
                        <View
                            style={[
                                styles.segmentTab,
                                styles.segmentTabActive,
                                { backgroundColor: theme.surface },
                            ]}
                        >
                            <Text
                                style={[
                                    styles.segmentText,
                                    styles.segmentTextActive,
                                    { color: theme.textPrimary },
                                ]}
                            >
                                Partner Portal
                            </Text>
                        </View>
                    </View>

                    <View
                        style={[
                            styles.partnerBadge,
                            { backgroundColor: theme.secondarySurface },
                        ]}
                    >
                        <Text
                            style={[
                                styles.partnerBadgeText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            ACCOMMODATION PARTNER
                        </Text>
                    </View>
                    <Text style={[styles.title, { color: theme.textPrimary }]}>
                        Welcome Back, Partner
                    </Text>
                    <Text
                        style={[
                            styles.subtitle,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Sign in to manage your properties, bookings, guests and
                        payouts.
                    </Text>
                </View>

                {authNotice && !errorMessage ? (
                    <View
                        style={[
                            styles.noticeBox,
                            {
                                backgroundColor: theme.surfaceSubtle,
                                borderColor: theme.border,
                            },
                        ]}
                    >
                        <ShieldCheck
                            size={16}
                            color={theme.textPrimary}
                            style={{ marginRight: 6 }}
                        />
                        <Text
                            style={[
                                styles.noticeText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            {authNotice}
                        </Text>
                    </View>
                ) : null}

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
                            {retryCountdownSeconds > 0
                                ? `${errorMessage} (Retry available in ${retryCountdownSeconds}s)`
                                : errorMessage}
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
                        testID="partner-login-identifier-input"
                        label="Partner Email or Mobile Phone"
                        placeholder="partner@hostel.com or 9876543210"
                        keyboardType="default"
                        autoCapitalize="none"
                        value={loginIdentifier}
                        onChangeText={setLoginIdentifier}
                    />

                    <Input
                        testID="partner-login-password-input"
                        label="Password"
                        placeholder="••••••••"
                        secureTextEntry
                        value={password}
                        onChangeText={setPassword}
                    />

                    <View style={styles.forgotPasswordRow}>
                        <TouchableOpacity
                            style={styles.textHitTarget}
                            accessibilityRole="button"
                            onPress={() => setShowForgotModal(true)}
                            activeOpacity={0.7}
                        >
                            <Text
                                style={[
                                    styles.forgotPasswordText,
                                    { color: theme.textPrimary },
                                ]}
                            >
                                Forgot Password?
                            </Text>
                        </TouchableOpacity>
                    </View>

                    <Button
                        testID="partner-login-submit-button"
                        title={
                            retryCountdownSeconds > 0
                                ? `Try again in ${retryCountdownSeconds}s`
                                : 'Sign In as Partner'
                        }
                        variant="primary"
                        size="lg"
                        loading={loading}
                        disabled={loading || retryCountdownSeconds > 0}
                        onPress={handlePartnerLogin}
                        style={{ marginTop: Spacing.xs }}
                    />
                </View>

                <View style={styles.footer}>
                    <Text
                        style={[
                            styles.footerText,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Want to list your property on MalonStays?{' '}
                    </Text>
                    <TouchableOpacity
                        testID="partner-register-link"
                        style={styles.textHitTarget}
                        accessibilityRole="button"
                        onPress={() =>
                            router.push('/(auth)/owner-register' as any)
                        }
                    >
                        <Text
                            style={[
                                styles.linkText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            Register as Partner
                        </Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.textHitTarget}
                        accessibilityRole="button"
                        onPress={() => router.replace('/(customer)/explore')}
                    >
                        <Text
                            style={[
                                styles.guestExploreText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            Explore Verified Stays →
                        </Text>
                    </TouchableOpacity>
                </View>

                {/* Forgot Password Modal */}
                <Modal
                    visible={showForgotModal}
                    transparent
                    animationType="fade"
                    onRequestClose={() => setShowForgotModal(false)}
                >
                    <View
                        style={[
                            styles.modalOverlay,
                            { backgroundColor: theme.overlay },
                        ]}
                    >
                        <View
                            style={[
                                styles.modalContent,
                                {
                                    backgroundColor: theme.surfaceElevated,
                                    borderWidth: 1,
                                    borderColor: theme.border,
                                },
                            ]}
                        >
                            <View style={styles.modalHeader}>
                                <Text
                                    style={[
                                        styles.modalTitle,
                                        { color: theme.textPrimary },
                                    ]}
                                >
                                    Partner Password Reset
                                </Text>
                                <TouchableOpacity
                                    style={styles.modalCloseBtn}
                                    accessibilityRole="button"
                                    accessibilityLabel="Close password reset dialog"
                                    onPress={() => setShowForgotModal(false)}
                                >
                                    <X size={20} color={theme.textSecondary} />
                                </TouchableOpacity>
                            </View>
                            <Text
                                style={[
                                    styles.modalSubtitle,
                                    { color: theme.textSecondary },
                                ]}
                            >
                                Enter your registered accommodation partner
                                email. We will send you instructions to securely
                                reset your dashboard password.
                            </Text>

                            <Input
                                label="Registered Partner Email"
                                placeholder="partner@domain.com"
                                keyboardType="email-address"
                                autoCapitalize="none"
                                value={resetEmail}
                                onChangeText={setResetEmail}
                            />

                            <Button
                                title="Send Reset Instructions"
                                variant="primary"
                                size="md"
                                loading={resetLoading}
                                onPress={handleForgotPassword}
                                style={{ marginTop: Spacing.sm }}
                            />
                        </View>
                    </View>
                </Modal>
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
        marginBottom: Spacing.lg,
    },
    segmentedContainer: {
        flexDirection: 'row',
        borderRadius: BorderRadius.base,
        padding: 4,
        marginTop: Spacing.md,
        marginBottom: Spacing.md,
        borderWidth: 1,
    },
    segmentTab: {
        flex: 1,
        minHeight: 44,
        alignItems: 'center',
        justifyContent: 'center',
        borderRadius: 10,
    },
    segmentTabActive: {},
    segmentText: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 14,
    },
    segmentTextActive: {
        fontFamily: Typography.fontFamily.heading,
    },
    noticeBox: {
        flexDirection: 'row',
        alignItems: 'center',
        padding: Spacing.md,
        borderRadius: BorderRadius.md,
        marginBottom: Spacing.base,
        borderWidth: 1,
    },
    noticeText: {
        flex: 1,
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: Typography.fontSize.sm,
    },
    textHitTarget: {
        minHeight: 44,
        justifyContent: 'center',
        paddingHorizontal: 6,
    },
    modalCloseBtn: {
        width: 44,
        height: 44,
        alignItems: 'center',
        justifyContent: 'center',
    },
    guestExploreText: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 13,
        textDecorationLine: 'underline',
    },
    partnerBadge: {
        paddingHorizontal: Spacing.sm,
        paddingVertical: 3,
        borderRadius: 6,
        alignSelf: 'flex-start',
        marginBottom: Spacing.xs,
    },
    partnerBadgeText: {
        fontSize: 10,
        fontWeight: '800',
        letterSpacing: 0.5,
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
        gap: Spacing.xs,
    },
    forgotPasswordRow: {
        alignItems: 'flex-end',
        marginVertical: Spacing.xs,
    },
    forgotPasswordText: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 13,
        textDecorationLine: 'underline',
    },
    footer: {
        alignItems: 'center',
        marginTop: Spacing.xl,
    },
    footerText: {
        fontSize: Typography.fontSize.sm,
    },
    linkText: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        marginTop: 2,
        textDecorationLine: 'underline',
    },
    modalOverlay: {
        flex: 1,
        justifyContent: 'center',
        alignItems: 'center',
        padding: Spacing.lg,
    },
    modalContent: {
        width: '100%',
        maxWidth: 400,
        borderRadius: BorderRadius.card,
        padding: Spacing.xl,
        shadowColor: '#000',
        shadowOffset: { width: 0, height: 4 },
        shadowOpacity: 0.25,
        shadowRadius: 10,
        elevation: 5,
    },
    modalHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.xs,
    },
    modalTitle: {
        fontSize: Typography.fontSize.lg,
        fontWeight: '800',
    },
    modalSubtitle: {
        fontSize: Typography.fontSize.xs,
        lineHeight: 18,
        marginBottom: Spacing.md,
    },
});
