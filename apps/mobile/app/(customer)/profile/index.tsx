import React, { useCallback, useEffect, useState } from 'react';
import {
    ActivityIndicator,
    Alert,
    Linking,
    Modal,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import {
    SafeAreaView,
    useSafeAreaInsets,
} from 'react-native-safe-area-context';
import { useRouter } from 'expo-router';
import { useIsFocused } from '@react-navigation/native';
import {
    User,
    Calendar,
    Gift,
    Heart,
    Star,
    Headset,
    Bell,
    HelpCircle,
    Info,
    ShieldCheck,
    ChevronRight,
    Edit3,
    LogOut,
    FileText,
    Lock,
    Repeat,
    Trash2,
    X,
    Sun,
    Moon,
    Smartphone,
} from 'lucide-react-native';
import { useAuth } from '../../../src/auth/AuthContext';
import { CustomerApi } from '../../../src/api/customer';
import { CustomerProfile } from '../../../src/api/types';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { Button } from '../../../src/components/Button';
import { Input } from '../../../src/components/Input';
import { Colors } from '../../../src/theme/colors';
import { BorderRadius, Shadows, Spacing } from '../../../src/theme/spacing';
import { MalonPalette } from '../../../src/theme/tokens';
import {
    useAppTheme,
    type ThemePreference,
} from '../../../src/theme/ThemeContext';

export default function CustomerProfileScreen() {
    const router = useRouter();
    const insets = useSafeAreaInsets();
    const { theme, isDark, preference, setPreference } = useAppTheme();
    const { user, token, authState, logout, sessionEpoch } = useAuth();
    const isFocused = useIsFocused();
    const [profile, setProfile] = useState<CustomerProfile | null>(null);
    const [wishlistCount, setWishlistCount] = useState(0);
    const [unreadCount, setUnreadCount] = useState(0);
    const [loading, setLoading] = useState(false);
    const [resendingVerification, setResendingVerification] = useState(false);
    const [deleteModalVisible, setDeleteModalVisible] = useState(false);
    const [deletingAccount, setDeletingAccount] = useState(false);
    const [deletePassword, setDeletePassword] = useState('');
    const [deleteError, setDeleteError] = useState('');

    const isGuest =
        !token ||
        authState === 'guest' ||
        authState === 'session_expired' ||
        authState === 'owner_authenticated';

    useEffect(() => {
        setProfile(null);
        setWishlistCount(0);
        setUnreadCount(0);
    }, [sessionEpoch]);

    const loadProfile = useCallback(async () => {
        if (isGuest) {
            return;
        }

        setLoading(true);
        try {
            const [profileRes, wishlistRes, unreadRes] = await Promise.all([
                CustomerApi.getProfile(),
                CustomerApi.getWishlist().catch(() => null),
                CustomerApi.getUnreadCount().catch(() => null),
            ]);

            if (profileRes.data) {
                setProfile(profileRes.data);
            }
            if (Array.isArray(wishlistRes?.data)) {
                setWishlistCount(
                    wishlistRes.meta?.total ?? wishlistRes.data.length,
                );
            }
            if (typeof unreadRes?.data?.unread_count === 'number') {
                setUnreadCount(unreadRes.data.unread_count);
            }
        } catch {
            // Keep the last known profile; the screen remains usable offline.
        } finally {
            setLoading(false);
        }
    }, [isGuest]);

    useEffect(() => {
        if (isFocused) {
            void loadProfile();
        }
    }, [isFocused, loadProfile]);

    useEffect(() => {
        if (isGuest) {
            setProfile(null);
            setWishlistCount(0);
        }
    }, [isGuest]);

    const handleSignOut = async () => {
        Alert.alert(
            'Sign Out',
            'Are you sure you want to log out of your account?',
            [
                { text: 'Cancel', style: 'cancel' },
                {
                    text: 'Log Out',
                    style: 'destructive',
                    onPress: async () => {
                        await logout();
                        router.replace('/(auth)/customer-login');
                    },
                },
            ],
        );
    };

    const handleResendVerification = async () => {
        try {
            setResendingVerification(true);
            const res = await CustomerApi.resendEmailVerification();
            Alert.alert(
                res.data?.email_verified
                    ? 'Email Already Verified'
                    : 'Verification Email Sent',
                res.message ||
                    'Please check your inbox for the email verification link.',
            );
            if (res.data?.email_verified) {
                await loadProfile();
            }
        } catch (err: any) {
            Alert.alert(
                'Verification Failed',
                err?.message ||
                    'Could not send the verification email right now. Please try again later.',
            );
        } finally {
            setResendingVerification(false);
        }
    };

    const handleSwitchToPartner = () => {
        Alert.alert(
            'Switch to Partner',
            'You will be signed out of your customer account and can sign in to the partner portal.',
            [
                { text: 'Cancel', style: 'cancel' },
                {
                    text: 'Continue',
                    onPress: async () => {
                        await logout();
                        router.replace('/(auth)/owner-login');
                    },
                },
            ],
        );
    };

    if (isGuest) {
        return (
            <SafeAreaView style={styles.container} edges={['bottom']}>
                <View
                    style={[
                        styles.plumHeader,
                        { paddingTop: Math.max(insets.top, Spacing.sm) },
                    ]}
                >
                    <Text style={styles.headerTitle}>Profile</Text>
                </View>
                <ExceptionalState
                    type="auth-required"
                    title="Sign In to Your Account"
                    description="Please sign in to manage your bookings, reward points, saved stays, and account settings."
                    actionLabel="Sign In as Customer"
                    onAction={() => router.push('/(auth)/customer-login')}
                />
            </SafeAreaView>
        );
    }

    const displayName = profile?.name || user?.name || 'MalonStays Guest';
    const displayEmail = profile?.email || user?.email || 'Email not available';
    const displayPhone = profile?.phone || user?.phone || '';
    const isEmailVerified = profile?.email_verified ?? user?.email_verified;
    const initial = displayName.trim().charAt(0).toUpperCase() || 'T';

    return (
        <SafeAreaView
            style={[styles.container, { backgroundColor: theme.background }]}
            edges={['bottom']}
        >
            <ScrollView
                showsVerticalScrollIndicator={false}
                contentContainerStyle={styles.scrollContent}
            >
                <View
                    style={[
                        styles.plumHeader,
                        {
                            paddingTop: Math.max(insets.top, Spacing.sm),
                            backgroundColor: isDark
                                ? theme.surface
                                : MalonPalette.charcoal,
                            borderBottomWidth: isDark ? 1 : 0,
                            borderBottomColor: theme.border,
                        },
                    ]}
                >
                    <View style={styles.headerTopRow}>
                        <View style={{ width: 44 }} />
                        <Text style={styles.headerTitle}>My Profile</Text>
                        <TouchableOpacity
                            style={styles.headerBellBtn}
                            onPress={() =>
                                router.push('/(customer)/notifications')
                            }
                            activeOpacity={0.8}
                            accessibilityRole="button"
                            accessibilityLabel="Open notifications"
                        >
                            <Bell size={22} color={MalonPalette.ivory} />
                            {unreadCount > 0 ? (
                                <View style={styles.bellBadge}>
                                    <Text style={styles.bellBadgeText}>
                                        {unreadCount > 99 ? '99+' : unreadCount}
                                    </Text>
                                </View>
                            ) : null}
                        </TouchableOpacity>
                    </View>

                    <View style={styles.userCard}>
                        <View style={styles.avatarWrapper}>
                            <View style={styles.avatarImg}>
                                <Text style={styles.avatarInitial}>
                                    {initial}
                                </Text>
                            </View>
                            <TouchableOpacity
                                style={styles.editAvatarBadge}
                                hitSlop={{
                                    top: 10,
                                    bottom: 10,
                                    left: 10,
                                    right: 10,
                                }}
                                onPress={() =>
                                    router.push('/(customer)/profile/edit')
                                }
                                accessibilityRole="button"
                                accessibilityLabel="Edit profile"
                            >
                                <Edit3 size={11} color={MalonPalette.ivory} />
                            </TouchableOpacity>
                        </View>

                        <Text style={styles.userName}>{displayName}</Text>
                        <Text style={styles.userEmail}>{displayEmail}</Text>
                        {displayPhone ? (
                            <Text style={styles.userPhone}>{displayPhone}</Text>
                        ) : null}
                        {isEmailVerified === true ? (
                            <View style={styles.verifiedPill}>
                                <Text style={styles.verifiedPillText}>
                                    Email Verified
                                </Text>
                            </View>
                        ) : null}
                        {profile?.kyc_status ? (
                            <View
                                style={[
                                    styles.verifiedPill,
                                    {
                                        marginTop: 6,
                                        backgroundColor: profile.kyc_verified
                                            ? theme.successBg
                                            : theme.warningBg,
                                        borderColor: profile.kyc_verified
                                            ? theme.successBorder
                                            : theme.warningBorder,
                                    },
                                ]}
                            >
                                <Text
                                    style={[
                                        styles.verifiedPillText,
                                        {
                                            color: profile.kyc_verified
                                                ? theme.successFg
                                                : theme.warningFg,
                                        },
                                    ]}
                                >
                                    ID:{' '}
                                    {profile.kyc_status_label ||
                                        profile.kyc_status}
                                </Text>
                            </View>
                        ) : null}

                        {loading ? (
                            <ActivityIndicator
                                size="small"
                                color={MalonPalette.sand}
                                style={{ marginTop: Spacing.sm }}
                            />
                        ) : null}
                    </View>
                </View>

                {isEmailVerified === false ? (
                    <View
                        style={[
                            styles.verificationBanner,
                            {
                                backgroundColor: theme.warningBg,
                                borderColor: theme.warningBorder,
                            },
                        ]}
                    >
                        <View style={{ flex: 1 }}>
                            <Text
                                style={[
                                    styles.verificationBannerTitle,
                                    { color: theme.warningFg },
                                ]}
                            >
                                Verify your email address
                            </Text>
                            <Text
                                style={[
                                    styles.verificationBannerDesc,
                                    { color: theme.textSecondary },
                                ]}
                            >
                                Confirm your email so you receive booking
                                receipts and security alerts.
                            </Text>
                        </View>
                        <TouchableOpacity
                            style={[
                                styles.verificationActionBtn,
                                { backgroundColor: theme.primaryAction },
                            ]}
                            onPress={handleResendVerification}
                            disabled={resendingVerification}
                            activeOpacity={0.85}
                        >
                            <Text
                                style={[
                                    styles.verificationActionText,
                                    { color: theme.primaryActionText },
                                ]}
                            >
                                {resendingVerification
                                    ? 'Sending...'
                                    : 'Resend Verification Email'}
                            </Text>
                        </TouchableOpacity>
                    </View>
                ) : null}

                {/* Appearance Mode Selector */}
                <View
                    style={[
                        styles.appearanceCard,
                        {
                            backgroundColor: theme.surface,
                            borderColor: theme.border,
                        },
                    ]}
                >
                    <Text
                        style={[
                            styles.appearanceLabel,
                            { color: theme.textSecondary },
                        ]}
                    >
                        APPEARANCE
                    </Text>
                    <View
                        style={[
                            styles.appearanceRow,
                            { backgroundColor: theme.surfaceSubtle },
                        ]}
                    >
                        {(
                            [
                                { value: 'light', label: 'Light', Icon: Sun },
                                { value: 'dark', label: 'Dark', Icon: Moon },
                                {
                                    value: 'system',
                                    label: 'System',
                                    Icon: Smartphone,
                                },
                            ] as const
                        ).map(({ value, label, Icon }) => {
                            const active = preference === value;
                            return (
                                <TouchableOpacity
                                    key={value}
                                    testID={`theme-pref-${value}`}
                                    style={[
                                        styles.appearanceBtn,
                                        active && {
                                            backgroundColor:
                                                theme.surfaceElevated,
                                            borderColor: theme.border,
                                            borderWidth: 1,
                                        },
                                    ]}
                                    onPress={() =>
                                        setPreference(value as ThemePreference)
                                    }
                                    accessibilityRole="button"
                                    accessibilityState={{ selected: active }}
                                    activeOpacity={0.8}
                                >
                                    <Icon
                                        size={14}
                                        color={
                                            active
                                                ? theme.textPrimary
                                                : theme.textMuted
                                        }
                                    />
                                    <Text
                                        style={[
                                            styles.appearanceBtnText,
                                            {
                                                color: active
                                                    ? theme.textPrimary
                                                    : theme.textMuted,
                                                fontWeight: active
                                                    ? '700'
                                                    : '500',
                                            },
                                        ]}
                                    >
                                        {label}
                                    </Text>
                                </TouchableOpacity>
                            );
                        })}
                    </View>
                </View>

                <View
                    style={[
                        styles.menuCard,
                        {
                            backgroundColor: theme.surface,
                            borderColor: theme.border,
                        },
                    ]}
                >
                    <MenuRow
                        icon={<User size={18} color={theme.textPrimary} />}
                        label="Edit Profile"
                        onPress={() => router.push('/(customer)/profile/edit')}
                    />
                    <Divider />
                    <MenuRow
                        icon={
                            <ShieldCheck size={18} color={theme.textPrimary} />
                        }
                        label={
                            profile?.kyc_status_label
                                ? `Identity Verification (${profile.kyc_status_label})`
                                : 'Identity Verification'
                        }
                        onPress={() => router.push('/(customer)/profile/kyc')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Lock size={18} color={theme.textPrimary} />}
                        label="Change Password"
                        onPress={() =>
                            router.push('/(customer)/profile/security')
                        }
                    />
                    <Divider />
                    <MenuRow
                        icon={<Calendar size={18} color={theme.textPrimary} />}
                        label="My Bookings"
                        onPress={() => router.push('/(customer)/bookings')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Gift size={18} color={theme.textPrimary} />}
                        label="Rewards & Referrals"
                        onPress={() => router.push('/(customer)/rewards')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Heart size={18} color={theme.textPrimary} />}
                        label="My Wishlist"
                        badge={wishlistCount}
                        onPress={() => router.push('/(customer)/wishlist')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Star size={18} color={Colors.amber} />}
                        label="My Reviews"
                        onPress={() => router.push('/(customer)/reviews')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Headset size={18} color={theme.textPrimary} />}
                        label="Support & Protection"
                        onPress={() => router.push('/(customer)/support')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Bell size={18} color={theme.textPrimary} />}
                        label="Notification Settings"
                        badge={unreadCount}
                        onPress={() => router.push('/(customer)/notifications')}
                    />
                    <Divider />
                    <MenuRow
                        icon={
                            <HelpCircle size={18} color={theme.textPrimary} />
                        }
                        label="Help Centre"
                        onPress={() => router.push('/help')}
                    />
                </View>

                <View
                    style={[
                        styles.menuCard,
                        {
                            backgroundColor: theme.surface,
                            borderColor: theme.border,
                        },
                    ]}
                >
                    <MenuRow
                        icon={<FileText size={18} color={theme.textPrimary} />}
                        label="Terms & Conditions"
                        onPress={() => router.push('/legal/terms')}
                    />
                    <Divider />
                    <MenuRow
                        icon={
                            <ShieldCheck size={18} color={theme.textPrimary} />
                        }
                        label="Privacy Policy"
                        onPress={() => router.push('/legal/privacy')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Info size={18} color={theme.textPrimary} />}
                        label="About MalonStays"
                        onPress={() => router.push('/legal/about')}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Repeat size={18} color={theme.textPrimary} />}
                        label="Switch to Partner"
                        onPress={handleSwitchToPartner}
                    />
                    <Divider />
                    <MenuRow
                        icon={<Trash2 size={18} color={theme.errorFg} />}
                        label="Request Account Deletion"
                        onPress={() => {
                            setDeleteError('');
                            setDeletePassword('');
                            setDeleteModalVisible(true);
                        }}
                    />
                </View>

                <TouchableOpacity
                    style={[
                        styles.authActionButton,
                        {
                            backgroundColor: theme.surface,
                            borderColor: theme.border,
                        },
                    ]}
                    onPress={handleSignOut}
                    activeOpacity={0.85}
                    accessibilityRole="button"
                >
                    <LogOut
                        size={18}
                        color={theme.errorFg}
                        style={{ marginRight: 8 }}
                    />
                    <Text
                        style={[
                            styles.authActionText,
                            { color: theme.errorFg },
                        ]}
                    >
                        Sign Out
                    </Text>
                </TouchableOpacity>

                <Text
                    style={[styles.copyrightText, { color: theme.textMuted }]}
                >
                    © 2026 MalonStays. All rights reserved.
                </Text>
            </ScrollView>

            {/* Truthful Account Deletion Request Modal */}
            <Modal
                visible={deleteModalVisible}
                transparent
                animationType="fade"
                onRequestClose={() => setDeleteModalVisible(false)}
            >
                <View
                    style={[
                        styles.modalOverlay,
                        { backgroundColor: theme.overlay },
                    ]}
                >
                    <View
                        style={[
                            styles.modalCard,
                            {
                                backgroundColor: theme.surfaceElevated,
                                borderColor: theme.border,
                                borderWidth: 1,
                                paddingBottom: Math.max(
                                    insets.bottom,
                                    Spacing.lg,
                                ),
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
                                Account Deletion Request
                            </Text>
                            <TouchableOpacity
                                style={styles.modalCloseBtn}
                                onPress={() => setDeleteModalVisible(false)}
                                accessibilityRole="button"
                                accessibilityLabel="Close account deletion dialog"
                            >
                                <X size={20} color={theme.textSecondary} />
                            </TouchableOpacity>
                        </View>
                        <Text
                            style={[
                                styles.modalBody,
                                { color: theme.textPrimary },
                            ]}
                        >
                            For statutory tax, GST invoice, and payment ledger
                            compliance, MalonStays reviews customer account
                            deletion requests through our privacy support desk
                            once active reservations and refunds are settled.
                        </Text>
                        <Text
                            style={[
                                styles.modalSubBody,
                                { color: theme.textSecondary },
                            ]}
                        >
                            Personal profile data will be erased or anonymized
                            in accordance with the MalonStays Privacy Policy,
                            while regulated financial ledgers are retained where
                            legally required. If you have no reservation
                            history, you can delete your account immediately
                            below.
                        </Text>
                        {deleteError ? (
                            <Text
                                style={[
                                    styles.modalSubBody,
                                    {
                                        color: Colors.dangerText,
                                        marginTop: Spacing.sm,
                                    },
                                ]}
                            >
                                {deleteError}
                            </Text>
                        ) : null}
                        <Input
                            label="Confirm Current Password"
                            value={deletePassword}
                            onChangeText={setDeletePassword}
                            secureTextEntry
                            placeholder="Enter your account password"
                        />
                        <Button
                            title={
                                deletingAccount
                                    ? 'Deleting Account...'
                                    : 'Delete My Account Now'
                            }
                            loading={deletingAccount}
                            disabled={deletingAccount}
                            onPress={() => {
                                if (!deletePassword.trim()) {
                                    setDeleteError(
                                        'Please enter your current password to confirm account deletion.',
                                    );
                                    return;
                                }
                                Alert.alert(
                                    'Permanently Delete Account?',
                                    'This will permanently close your MalonStays customer account and sign out all active devices.',
                                    [
                                        { text: 'Cancel', style: 'cancel' },
                                        {
                                            text: 'Delete Account',
                                            style: 'destructive',
                                            onPress: async () => {
                                                try {
                                                    setDeletingAccount(true);
                                                    setDeleteError('');
                                                    await CustomerApi.deleteAccount(
                                                        deletePassword.trim(),
                                                    );
                                                    setDeleteModalVisible(
                                                        false,
                                                    );
                                                    setDeletePassword('');
                                                    await logout();
                                                    router.replace(
                                                        '/(auth)/customer-login',
                                                    );
                                                } catch (err: any) {
                                                    setDeleteError(
                                                        err?.message ||
                                                            'Unable to delete account automatically. Please use Help Desk or email support@malonstays.com.',
                                                    );
                                                } finally {
                                                    setDeletingAccount(false);
                                                }
                                            },
                                        },
                                    ],
                                );
                            }}
                            style={{ marginTop: Spacing.md }}
                        />
                        <Button
                            title="Submit Request in Help Desk"
                            variant="outline"
                            onPress={() => {
                                setDeleteModalVisible(false);
                                router.push('/(customer)/support/tickets');
                            }}
                            style={{ marginTop: Spacing.sm }}
                        />
                        <Button
                            title="Email support@malonstays.com"
                            variant="outline"
                            onPress={() => {
                                setDeleteModalVisible(false);
                                void Linking.openURL(
                                    `mailto:support@malonstays.com?subject=${encodeURIComponent(
                                        `Account Deletion Request (${displayEmail})`,
                                    )}`,
                                );
                            }}
                            style={{ marginTop: Spacing.sm }}
                        />
                    </View>
                </View>
            </Modal>
        </SafeAreaView>
    );
}

function MenuRow({
    icon,
    label,
    badge,
    onPress,
}: {
    icon: React.ReactNode;
    label: string;
    badge?: number;
    onPress: () => void;
}) {
    const { theme } = useAppTheme();

    return (
        <TouchableOpacity
            style={styles.menuItem}
            onPress={onPress}
            activeOpacity={0.7}
        >
            <View style={styles.menuItemLeft}>
                {icon}
                <Text
                    style={[styles.menuItemLabel, { color: theme.textPrimary }]}
                >
                    {label}
                </Text>
            </View>
            <View style={styles.menuItemRight}>
                {badge !== undefined && badge > 0 ? (
                    <View
                        style={[
                            styles.badgeCountPill,
                            { backgroundColor: theme.primaryAction },
                        ]}
                    >
                        <Text
                            style={[
                                styles.badgeCountText,
                                { color: theme.primaryActionText },
                            ]}
                        >
                            {badge}
                        </Text>
                    </View>
                ) : null}
                <ChevronRight size={16} color={theme.textMuted} />
            </View>
        </TouchableOpacity>
    );
}

function Divider() {
    const { theme } = useAppTheme();
    return (
        <View
            style={[styles.menuDivider, { backgroundColor: theme.divider }]}
        />
    );
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
    },
    scrollContent: {
        paddingBottom: Spacing.xxl,
    },
    plumHeader: {
        paddingHorizontal: Spacing.base,
        paddingTop: Spacing.sm,
        paddingBottom: Spacing.xl,
        borderBottomLeftRadius: BorderRadius.hero,
        borderBottomRightRadius: BorderRadius.hero,
    },
    headerTopRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.md,
    },
    headerBellBtn: {
        width: 44,
        height: 44,
        alignItems: 'center',
        justifyContent: 'center',
        position: 'relative',
    },
    bellBadge: {
        position: 'absolute',
        top: 4,
        right: 4,
        minWidth: 18,
        height: 18,
        borderRadius: 9,
        backgroundColor: MalonPalette.sand,
        alignItems: 'center',
        justifyContent: 'center',
        paddingHorizontal: 4,
    },
    bellBadgeText: {
        color: MalonPalette.charcoal,
        fontSize: 10,
        fontWeight: '800',
    },
    headerTitle: {
        fontSize: 20,
        fontWeight: '800',
        color: MalonPalette.ivory,
    },
    userCard: {
        alignItems: 'center',
        paddingVertical: Spacing.sm,
    },
    avatarWrapper: {
        position: 'relative',
        marginBottom: Spacing.sm,
    },
    avatarImg: {
        width: 82,
        height: 82,
        borderRadius: 41,
        borderWidth: 3,
        borderColor: MalonPalette.taupe,
        backgroundColor: MalonPalette.sand,
        alignItems: 'center',
        justifyContent: 'center',
    },
    avatarInitial: {
        fontSize: 34,
        fontWeight: '800',
        color: MalonPalette.charcoal,
    },
    editAvatarBadge: {
        position: 'absolute',
        bottom: 0,
        right: 0,
        backgroundColor: MalonPalette.charcoal,
        width: 24,
        height: 24,
        borderRadius: 12,
        alignItems: 'center',
        justifyContent: 'center',
        borderWidth: 2,
        borderColor: MalonPalette.ivory,
    },
    userName: {
        fontSize: 19,
        fontWeight: '800',
        color: MalonPalette.ivory,
    },
    userEmail: {
        fontSize: 13,
        color: MalonPalette.sand,
        marginTop: 2,
    },
    userPhone: {
        fontSize: 12,
        color: MalonPalette.taupe,
        marginTop: 2,
    },
    verifiedPill: {
        marginTop: Spacing.xs,
        backgroundColor: 'rgba(16, 185, 129, 0.2)',
        borderColor: 'rgba(16, 185, 129, 0.5)',
        borderWidth: 1,
        borderRadius: BorderRadius.full,
        paddingHorizontal: 10,
        paddingVertical: 3,
    },
    verifiedPillText: {
        color: '#D1FAE5',
        fontSize: 11,
        fontWeight: '700',
    },
    appearanceCard: {
        marginHorizontal: Spacing.base,
        marginTop: Spacing.base,
        padding: Spacing.md,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        ...Shadows.card,
    },
    appearanceLabel: {
        fontSize: 11,
        fontWeight: '700',
        letterSpacing: 0.6,
        marginBottom: Spacing.xs,
    },
    appearanceRow: {
        flexDirection: 'row',
        borderRadius: BorderRadius.md,
        padding: 4,
        gap: 4,
    },
    appearanceBtn: {
        flex: 1,
        minHeight: 40,
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'center',
        gap: 6,
        borderRadius: BorderRadius.sm,
    },
    appearanceBtnText: {
        fontSize: 12,
    },
    verificationBanner: {
        marginHorizontal: Spacing.base,
        marginTop: Spacing.base,
        padding: Spacing.md,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        gap: Spacing.sm,
    },
    verificationBannerTitle: {
        fontSize: 13,
        fontWeight: '800',
    },
    verificationBannerDesc: {
        fontSize: 12,
        marginTop: 2,
        lineHeight: 17,
    },
    verificationActionBtn: {
        alignSelf: 'flex-start',
        borderRadius: BorderRadius.md,
        paddingHorizontal: 14,
        paddingVertical: 8,
    },
    verificationActionText: {
        fontSize: 12,
        fontWeight: '700',
    },
    menuCard: {
        marginHorizontal: Spacing.base,
        marginTop: Spacing.base,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        ...Shadows.card,
    },
    menuItem: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        paddingHorizontal: Spacing.lg,
        paddingVertical: 15,
    },
    menuItemLeft: {
        flexDirection: 'row',
        alignItems: 'center',
    },
    menuItemRight: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 8,
    },
    menuItemLabel: {
        fontSize: 14,
        fontWeight: '600',
        marginLeft: Spacing.md,
    },
    badgeCountPill: {
        paddingHorizontal: 8,
        paddingVertical: 2,
        borderRadius: BorderRadius.full,
    },
    badgeCountText: {
        fontSize: 11,
        fontWeight: '800',
    },
    modalOverlay: {
        flex: 1,
        justifyContent: 'center',
        padding: Spacing.lg,
    },
    modalCard: {
        borderRadius: BorderRadius.card,
        padding: Spacing.lg,
    },
    modalHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.sm,
    },
    modalTitle: {
        fontSize: 17,
        fontWeight: '800',
    },
    modalCloseBtn: {
        width: 44,
        height: 44,
        alignItems: 'center',
        justifyContent: 'center',
    },
    modalBody: {
        fontSize: 13,
        lineHeight: 19,
    },
    modalSubBody: {
        fontSize: 12,
        lineHeight: 18,
        marginTop: Spacing.sm,
    },
    menuDivider: {
        height: 1,
        marginHorizontal: Spacing.base,
    },
    authActionButton: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'center',
        marginHorizontal: Spacing.base,
        marginTop: Spacing.base,
        paddingVertical: 14,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        ...Shadows.subtle,
    },
    authActionText: {
        fontSize: 14,
        fontWeight: '700',
    },
    copyrightText: {
        textAlign: 'center',
        fontSize: 11,
        marginTop: Spacing.xl,
    },
});
