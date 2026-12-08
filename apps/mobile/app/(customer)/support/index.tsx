import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    ActivityIndicator,
    Alert,
    KeyboardAvoidingView,
    Linking,
    Modal,
    Platform,
    RefreshControl,
    ScrollView,
    StyleSheet,
    Text,
    TextInput,
    TouchableOpacity,
    View,
} from 'react-native';
import {
    SafeAreaView,
    useSafeAreaInsets,
} from 'react-native-safe-area-context';
import { useIsFocused } from '@react-navigation/native';
import { useLocalSearchParams, useRouter } from 'expo-router';
import {
    ShieldCheck,
    Phone,
    Mail,
    Clock,
    ChevronRight,
    HelpCircle,
    X,
    AlertCircle,
    Ticket,
} from 'lucide-react-native';
import { CustomerApi } from '../../../src/api/customer';
import { useAuth } from '../../../src/auth/AuthContext';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { BorderRadius, Shadows, Spacing } from '../../../src/theme/spacing';
import { MalonPalette, type SemanticTheme } from '../../../src/theme/tokens';
import { useAppTheme } from '../../../src/theme/ThemeContext';
import { CustomerCaseSummary } from '../../../src/api/types';

const STATUTORY_SLA_COPY =
    'We acknowledge your grievance within 48 hours and resolve it within 30 days in accordance with statutory consumer protection regulations.';

const SUPPORT_CATEGORIES = [
    { id: 'fulfillment_dispute', label: 'Check-In, Checkout or No-Show Issue' },
    { id: 'food_not_provided', label: 'Promised Meals Not Provided' },
    { id: 'room_mismatch', label: 'Room Mismatch' },
    { id: 'property_unavailable', label: 'Property Unavailable Upon Arrival' },
    { id: 'property_mismatch', label: 'Property Differs from Description' },
    { id: 'owner_cancelled', label: 'Host Cancelled Stay' },
    { id: 'safety_concern', label: 'Safety Concern' },
    { id: 'booking_problem', label: 'Booking Problem' },
    { id: 'payment_problem', label: 'Payment Problem' },
    { id: 'refund_request', label: 'Refund Request' },
    { id: 'customer_other', label: 'Other Stay Issue' },
] as const;

type SupportCategory = (typeof SUPPORT_CATEGORIES)[number]['id'];

export default function CustomerSupportScreen() {
    const router = useRouter();
    const insets = useSafeAreaInsets();
    const isFocused = useIsFocused();
    const { theme, isDark } = useAppTheme();
    const styles = useMemo(() => createStyles(theme, isDark), [theme, isDark]);
    const { booking_reference, category: initialCategory } =
        useLocalSearchParams<{
            booking_reference?: string;
            category?: string;
        }>();
    const {
        token,
        authState,
        isLoading: authLoading,
        sessionEpoch,
    } = useAuth();

    const [cases, setCases] = useState<CustomerCaseSummary[]>([]);
    const [loading, setLoading] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [modalVisible, setModalVisible] = useState(false);
    const [slaModalVisible, setSlaModalVisible] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    // New Request Form State
    const [bookingRef, setBookingRef] = useState(booking_reference || '');
    const [category, setCategory] =
        useState<SupportCategory>('booking_problem');
    const [description, setDescription] = useState('');
    const [submitting, setSubmitting] = useState(false);

    const isGuest =
        !token ||
        authState === 'guest' ||
        authState === 'session_expired' ||
        authState === 'owner_authenticated';

    const hasLoadedRef = useRef(false);
    const loadSeqRef = useRef(0);

    useEffect(() => {
        setCases([]);
        setErrorMessage(null);
        hasLoadedRef.current = false;
    }, [sessionEpoch]);

    useEffect(() => {
        if (
            initialCategory &&
            SUPPORT_CATEGORIES.some((item) => item.id === initialCategory)
        ) {
            setCategory(initialCategory as SupportCategory);
        }
        if (booking_reference) {
            setBookingRef(booking_reference);
            if (!isGuest) {
                setModalVisible(true);
            }
        }
    }, [booking_reference, initialCategory, isGuest]);

    const loadCases = useCallback(
        async (isRefresh = false) => {
            if (isGuest) {
                return;
            }
            const reqId = ++loadSeqRef.current;
            try {
                if (isRefresh) {
                    setRefreshing(true);
                } else {
                    setLoading(true);
                }
                setErrorMessage(null);
                const res = await CustomerApi.getCases();
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                const list = Array.isArray(res.data) ? res.data : [];
                setCases(list);
                hasLoadedRef.current = list.length > 0;
            } catch {
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                setErrorMessage(
                    'Unable to load your support cases. Please try again.',
                );
                setCases([]);
                hasLoadedRef.current = false;
            } finally {
                if (reqId === loadSeqRef.current) {
                    setLoading(false);
                    setRefreshing(false);
                }
            }
        },
        [isGuest],
    );

    useEffect(() => {
        if (!authLoading && !isGuest && isFocused) {
            void loadCases(hasLoadedRef.current);
        }
    }, [authLoading, isGuest, isFocused, loadCases, sessionEpoch]);

    const handleCreateCase = async () => {
        if (!bookingRef.trim()) {
            Alert.alert('Required', 'Please enter your booking reference.');
            return;
        }
        if (description.trim().length < 20) {
            Alert.alert(
                'More Detail Required',
                'Please enter at least 20 characters describing the issue.',
            );
            return;
        }

        try {
            setSubmitting(true);
            await CustomerApi.createCase({
                booking_reference: bookingRef.trim(),
                category,
                description: description.trim(),
            });

            Alert.alert(
                'Request Submitted',
                'Your support case has been submitted. First-action SLA will trigger automatically.',
            );
            setModalVisible(false);
            setDescription('');
            void loadCases();
        } catch (e: any) {
            Alert.alert('Error', e.message || 'Failed to submit request.');
        } finally {
            setSubmitting(false);
        }
    };

    if (!authLoading && isGuest) {
        return (
            <SafeAreaView style={styles.container} edges={['bottom']}>
                <View
                    style={[
                        styles.plumHeader,
                        { paddingTop: Math.max(insets.top, Spacing.base) },
                    ]}
                >
                    <Text style={styles.headerTitle}>Support & Protection</Text>
                    <Text style={styles.headerSubtitle}>
                        Your safety, comfort, and satisfaction guaranteed
                    </Text>
                </View>
                <ExceptionalState
                    type="auth-required"
                    title="Sign In for Stay Protection"
                    description="Sign in to your customer account to file stay protection requests, track statutory grievances, or open support tickets."
                    actionLabel="Sign In as Customer"
                    onAction={() => router.push('/(auth)/customer-login')}
                    secondaryActionLabel="Browse Help & FAQs"
                    onSecondaryAction={() => router.push('/help')}
                />
            </SafeAreaView>
        );
    }

    return (
        <SafeAreaView style={styles.container} edges={['bottom']}>
            {errorMessage ? (
                <View style={styles.errorContainer}>
                    <AlertCircle size={48} color={theme.errorFg} />
                    <Text style={styles.errorTitle}>Unable to Load Cases</Text>
                    <Text style={styles.errorSubtitle}>{errorMessage}</Text>
                    <TouchableOpacity
                        style={styles.retryBtn}
                        onPress={() => void loadCases()}
                        accessibilityRole="button"
                    >
                        <Text style={styles.retryBtnText}>Try Again</Text>
                    </TouchableOpacity>
                </View>
            ) : (
                <ScrollView
                    showsVerticalScrollIndicator={false}
                    contentContainerStyle={styles.scrollContent}
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            onRefresh={() => void loadCases(true)}
                            colors={[theme.primaryAction]}
                            tintColor={theme.primaryAction}
                        />
                    }
                >
                    {/* Curved Charcoal Header */}
                    <View
                        style={[
                            styles.plumHeader,
                            { paddingTop: Math.max(insets.top, Spacing.base) },
                        ]}
                    >
                        <Text style={styles.headerTitle}>
                            Support & Protection
                        </Text>
                        <Text style={styles.headerSubtitle}>
                            Your safety, comfort, and satisfaction guaranteed
                        </Text>
                        <TouchableOpacity
                            accessibilityLabel="Open general helpdesk tickets"
                            accessibilityRole="button"
                            onPress={() =>
                                router.push('/(customer)/support/tickets')
                            }
                            style={styles.helpdeskButton}
                        >
                            <Ticket size={18} color={MalonPalette.charcoal} />
                            <Text style={styles.helpdeskButtonText}>
                                General Helpdesk Tickets
                            </Text>
                        </TouchableOpacity>
                    </View>

                    {/* Hero Illustration Card */}
                    <View style={styles.heroCard}>
                        <View style={styles.shieldWrapper}>
                            <View style={styles.shieldBackgroundCircle}>
                                <ShieldCheck
                                    size={48}
                                    color={theme.successFg}
                                />
                            </View>
                        </View>

                        <Text style={styles.heroTitle}>
                            We&apos;re here to help!
                        </Text>
                        <Text style={styles.heroSubtitle}>
                            Raise a support request or track your existing case.
                        </Text>

                        <View style={styles.heroActionButtons}>
                            <TouchableOpacity
                                testID="support-raise-request-btn"
                                style={styles.primaryPlumButton}
                                onPress={() => setModalVisible(true)}
                                activeOpacity={0.85}
                            >
                                <Text style={styles.primaryPlumButtonText}>
                                    Raise a Request
                                </Text>
                            </TouchableOpacity>

                            <TouchableOpacity
                                style={styles.secondaryOutlineButton}
                                onPress={() => {
                                    if (cases.length > 0) {
                                        router.push(
                                            `/(customer)/support/${cases[0].case_reference}`,
                                        );
                                    } else {
                                        Alert.alert(
                                            'No Cases',
                                            'You do not have any open cases yet.',
                                        );
                                    }
                                }}
                                activeOpacity={0.85}
                            >
                                <Text style={styles.secondaryOutlineButtonText}>
                                    My Cases
                                </Text>
                            </TouchableOpacity>
                        </View>
                    </View>

                    {/* Your Cases Section */}
                    <View style={styles.sectionHeaderRow}>
                        <Text style={styles.sectionHeading}>Your Cases</Text>
                        {cases.length > 0 ? (
                            <TouchableOpacity
                                style={{
                                    minHeight: 44,
                                    justifyContent: 'center',
                                }}
                                onPress={() =>
                                    router.push(
                                        `/(customer)/support/${cases[0].case_reference}`,
                                    )
                                }
                            >
                                <Text style={styles.seeAllText}>
                                    Open Latest &gt;
                                </Text>
                            </TouchableOpacity>
                        ) : null}
                    </View>

                    {loading && cases.length === 0 ? (
                        <ActivityIndicator
                            size="small"
                            color={theme.primaryAction}
                            style={{ marginVertical: Spacing.lg }}
                        />
                    ) : cases.length === 0 ? (
                        <View style={styles.caseCard}>
                            <Text style={styles.caseCategoryText}>
                                No protection cases filed yet
                            </Text>
                            <Text style={styles.caseDateText}>
                                Need help with a stay or promised meals? Tap
                                &ldquo;Raise a Request&rdquo; above to open a
                                protected case.
                            </Text>
                        </View>
                    ) : (
                        cases.map((c) => (
                            <TouchableOpacity
                                key={c.id}
                                style={styles.caseCard}
                                onPress={() =>
                                    router.push(
                                        `/(customer)/support/${c.case_reference}`,
                                    )
                                }
                                activeOpacity={0.88}
                            >
                                <View style={styles.caseCardHeader}>
                                    <Text style={styles.caseRefText}>
                                        {c.case_reference}
                                    </Text>
                                    <View style={styles.inProgressBadge}>
                                        <Text
                                            style={styles.inProgressBadgeText}
                                        >
                                            {c.status.replaceAll('_', ' ')}
                                        </Text>
                                    </View>
                                </View>

                                <Text style={styles.caseCategoryText}>
                                    {SUPPORT_CATEGORIES.find(
                                        (option) => option.id === c.category,
                                    )?.label ?? c.category.replaceAll('_', ' ')}
                                </Text>
                                <Text style={styles.caseDateText}>
                                    {new Date(c.created_at).toLocaleString(
                                        'en-IN',
                                        {
                                            dateStyle: 'medium',
                                            timeStyle: 'short',
                                        },
                                    )}
                                </Text>

                                <View style={styles.caseDivider} />

                                <View style={styles.caseFooter}>
                                    <Text style={styles.viewDetailsText}>
                                        View Details &gt;
                                    </Text>
                                </View>
                            </TouchableOpacity>
                        ))
                    )}

                    {/* Quick Navigation Links */}
                    <View style={styles.menuLinksCard}>
                        <TouchableOpacity
                            style={styles.menuLinkItem}
                            onPress={() => setSlaModalVisible(true)}
                            activeOpacity={0.7}
                            accessibilityRole="button"
                        >
                            <View style={styles.menuLinkLeft}>
                                <Clock size={18} color={theme.textPrimary} />
                                <Text style={styles.menuLinkLabel}>
                                    Customer Protection SLAs
                                </Text>
                            </View>
                            <ChevronRight size={16} color={theme.textMuted} />
                        </TouchableOpacity>

                        <View style={styles.menuLinkDivider} />

                        <TouchableOpacity
                            style={styles.menuLinkItem}
                            onPress={() => router.push('/help')}
                            activeOpacity={0.7}
                            accessibilityRole="button"
                        >
                            <View style={styles.menuLinkLeft}>
                                <HelpCircle
                                    size={18}
                                    color={theme.textPrimary}
                                />
                                <Text style={styles.menuLinkLabel}>
                                    Help & FAQs
                                </Text>
                            </View>
                            <ChevronRight size={16} color={theme.textMuted} />
                        </TouchableOpacity>
                    </View>

                    {/* Contact Helpline Touchpoints */}
                    <View style={styles.helplineCard}>
                        <Text style={styles.helplineTitle}>
                            Official Support Helpline
                        </Text>
                        <Text style={styles.helplineSubtitle}>
                            Operational Hours: 9:00 AM – 9:00 PM IST (Mon–Sat)
                        </Text>

                        <View style={styles.helplineButtonsRow}>
                            <View style={[styles.helplineBtn, styles.callBtn]}>
                                <Phone
                                    size={15}
                                    color="#1E40AF"
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.callBtnText}>
                                    Phone Pending
                                </Text>
                            </View>

                            <TouchableOpacity
                                style={[styles.helplineBtn, styles.emailBtn]}
                                onPress={() =>
                                    Linking.openURL(
                                        'mailto:support@malonstays.com',
                                    )
                                }
                                activeOpacity={0.8}
                            >
                                <Mail
                                    size={15}
                                    color="#9A3412"
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.emailBtnText}>
                                    Email Desk
                                </Text>
                            </TouchableOpacity>
                        </View>
                    </View>
                </ScrollView>
            )}

            {/* Raise Request Modal */}
            <Modal
                visible={modalVisible}
                animationType="slide"
                transparent={true}
                onRequestClose={() => setModalVisible(false)}
            >
                <KeyboardAvoidingView
                    behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
                    style={styles.modalOverlay}
                >
                    <View
                        style={[
                            styles.modalContainer,
                            {
                                paddingBottom: Math.max(
                                    insets.bottom,
                                    Spacing.lg,
                                ),
                            },
                        ]}
                    >
                        <View style={styles.modalHeader}>
                            <Text style={styles.modalTitle}>
                                Raise a Support Request
                            </Text>
                            <TouchableOpacity
                                testID="support-modal-close-btn"
                                style={styles.modalCloseBtn}
                                onPress={() => setModalVisible(false)}
                                accessibilityRole="button"
                                accessibilityLabel="Close request modal"
                            >
                                <X size={20} color={theme.textSecondary} />
                            </TouchableOpacity>
                        </View>

                        <ScrollView
                            style={styles.modalBody}
                            keyboardShouldPersistTaps="handled"
                        >
                            <Text style={styles.inputLabel}>
                                Booking Reference *
                            </Text>
                            <TextInput
                                testID="support-booking-ref-input"
                                style={styles.textInput}
                                placeholder="Enter booking reference"
                                placeholderTextColor={theme.textMuted}
                                value={bookingRef}
                                onChangeText={setBookingRef}
                            />

                            <Text style={styles.inputLabel}>Category *</Text>
                            <View style={styles.categoryRadioGroup}>
                                {SUPPORT_CATEGORIES.map((cat) => (
                                    <TouchableOpacity
                                        key={cat.id}
                                        style={[
                                            styles.categoryRadioBtn,
                                            category === cat.id &&
                                                styles.categoryRadioBtnActive,
                                        ]}
                                        onPress={() => setCategory(cat.id)}
                                    >
                                        <Text
                                            style={[
                                                styles.categoryRadioBtnText,
                                                category === cat.id &&
                                                    styles.categoryRadioBtnTextActive,
                                            ]}
                                        >
                                            {cat.label}
                                        </Text>
                                    </TouchableOpacity>
                                ))}
                            </View>

                            <Text style={styles.inputLabel}>Description *</Text>
                            <TextInput
                                testID="support-description-input"
                                style={[styles.textInput, styles.textArea]}
                                placeholder="Describe the issue in detail..."
                                placeholderTextColor={theme.textMuted}
                                multiline
                                numberOfLines={4}
                                value={description}
                                onChangeText={setDescription}
                            />

                            <TouchableOpacity
                                testID="support-submit-btn"
                                style={styles.submitModalBtn}
                                onPress={handleCreateCase}
                                disabled={submitting}
                            >
                                {submitting ? (
                                    <ActivityIndicator
                                        size="small"
                                        color={theme.primaryActionText}
                                    />
                                ) : (
                                    <Text style={styles.submitModalBtnText}>
                                        Submit Request
                                    </Text>
                                )}
                            </TouchableOpacity>
                        </ScrollView>
                    </View>
                </KeyboardAvoidingView>
            </Modal>

            {/* SLA Policy Modal */}
            <Modal
                visible={slaModalVisible}
                animationType="fade"
                transparent={true}
                onRequestClose={() => setSlaModalVisible(false)}
            >
                <View style={styles.modalOverlay}>
                    <View style={styles.modalContainer}>
                        <View style={styles.modalHeader}>
                            <Text style={styles.modalTitle}>
                                Customer Protection SLAs
                            </Text>
                            <TouchableOpacity
                                onPress={() => setSlaModalVisible(false)}
                            >
                                <X size={20} color={theme.textSecondary} />
                            </TouchableOpacity>
                        </View>

                        <View style={styles.modalBody}>
                            <Text style={styles.slaSectionTitle}>
                                Internal First-Action Targets:
                            </Text>
                            <View style={styles.slaRow}>
                                <Text style={styles.slaPriorityUrgent}>
                                    Urgent:
                                </Text>
                                <Text style={styles.slaDuration}>2 Hours</Text>
                            </View>
                            <View style={styles.slaRow}>
                                <Text style={styles.slaPriorityHigh}>
                                    High:
                                </Text>
                                <Text style={styles.slaDuration}>4 Hours</Text>
                            </View>
                            <View style={styles.slaRow}>
                                <Text style={styles.slaPriorityMedium}>
                                    Medium:
                                </Text>
                                <Text style={styles.slaDuration}>24 Hours</Text>
                            </View>
                            <View style={styles.slaRow}>
                                <Text style={styles.slaPriorityLow}>Low:</Text>
                                <Text style={styles.slaDuration}>48 Hours</Text>
                            </View>

                            <View style={styles.caseDivider} />

                            <Text style={styles.slaSectionTitle}>
                                Statutory Redressal Timelines:
                            </Text>
                            <Text style={styles.slaStatutoryText}>
                                {STATUTORY_SLA_COPY}
                            </Text>
                            <Text style={styles.slaStatutoryText}>
                                • Acknowledgement within 48 hours
                            </Text>
                            <Text style={styles.slaStatutoryText}>
                                • Resolution within 30 days
                            </Text>

                            <TouchableOpacity
                                style={[
                                    styles.submitModalBtn,
                                    { marginTop: Spacing.lg },
                                ]}
                                onPress={() => setSlaModalVisible(false)}
                            >
                                <Text style={styles.submitModalBtnText}>
                                    Got it
                                </Text>
                            </TouchableOpacity>
                        </View>
                    </View>
                </View>
            </Modal>
        </SafeAreaView>
    );
}

const createStyles = (theme: SemanticTheme, isDark: boolean) =>
    StyleSheet.create({
        container: {
            flex: 1,
            backgroundColor: theme.background,
        },
        scrollContent: {
            paddingBottom: Spacing.xxl,
        },
        plumHeader: {
            backgroundColor: isDark ? theme.surface : MalonPalette.charcoal,
            borderBottomWidth: isDark ? 1 : 0,
            borderBottomColor: theme.border,
            paddingHorizontal: Spacing.lg,
            paddingTop: Spacing.base,
            paddingBottom: Spacing.xl,
            borderBottomLeftRadius: BorderRadius.hero,
            borderBottomRightRadius: BorderRadius.hero,
        },
        headerTitle: {
            fontSize: 22,
            fontWeight: '800',
            color: MalonPalette.ivory,
            textAlign: 'center',
        },
        headerSubtitle: {
            fontSize: 13,
            color: MalonPalette.sand,
            textAlign: 'center',
            marginTop: 4,
        },
        helpdeskButton: {
            minHeight: 48,
            alignSelf: 'center',
            flexDirection: 'row',
            alignItems: 'center',
            gap: Spacing.sm,
            backgroundColor: MalonPalette.ivory,
            borderRadius: BorderRadius.md,
            marginTop: Spacing.md,
            paddingHorizontal: Spacing.lg,
        },
        helpdeskButtonText: {
            color: MalonPalette.charcoal,
            fontSize: 13,
            fontWeight: '800',
        },
        heroCard: {
            backgroundColor: theme.surface,
            marginHorizontal: Spacing.base,
            marginTop: -Spacing.md,
            borderRadius: BorderRadius.card,
            padding: Spacing.lg,
            alignItems: 'center',
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.card,
        },
        shieldWrapper: {
            marginBottom: Spacing.md,
        },
        shieldBackgroundCircle: {
            width: 80,
            height: 80,
            borderRadius: 40,
            backgroundColor: theme.successBg,
            alignItems: 'center',
            justifyContent: 'center',
            borderWidth: 2,
            borderColor: theme.successBorder,
        },
        heroTitle: {
            fontSize: 20,
            fontWeight: '800',
            color: theme.textPrimary,
        },
        heroSubtitle: {
            fontSize: 13,
            color: theme.textSecondary,
            textAlign: 'center',
            marginTop: 4,
            marginBottom: Spacing.base,
        },
        heroActionButtons: {
            width: '100%',
            gap: Spacing.sm,
        },
        primaryPlumButton: {
            backgroundColor: theme.primaryAction,
            paddingVertical: 13,
            borderRadius: BorderRadius.md,
            alignItems: 'center',
            width: '100%',
        },
        primaryPlumButtonText: {
            color: theme.primaryActionText,
            fontSize: 14,
            fontWeight: '700',
        },
        secondaryOutlineButton: {
            backgroundColor: theme.surface,
            borderWidth: 1.5,
            borderColor: theme.primaryAction,
            paddingVertical: 12,
            borderRadius: BorderRadius.md,
            alignItems: 'center',
            width: '100%',
        },
        secondaryOutlineButtonText: {
            color: theme.primaryAction,
            fontSize: 14,
            fontWeight: '700',
        },
        sectionHeaderRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginHorizontal: Spacing.base,
            marginTop: Spacing.lg,
            marginBottom: Spacing.sm,
        },
        sectionHeading: {
            fontSize: 16,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        seeAllText: {
            fontSize: 13,
            color: theme.textPrimary,
            fontWeight: '600',
            textDecorationLine: 'underline',
        },
        caseCard: {
            backgroundColor: theme.surface,
            marginHorizontal: Spacing.base,
            marginBottom: Spacing.md,
            borderRadius: BorderRadius.card,
            padding: Spacing.md,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.subtle,
        },
        caseCardHeader: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: 6,
        },
        caseRefText: {
            fontSize: 14,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        inProgressBadge: {
            backgroundColor: theme.warningBg,
            borderWidth: 1,
            borderColor: theme.warningBorder,
            paddingHorizontal: 8,
            paddingVertical: 3,
            borderRadius: BorderRadius.full,
        },
        inProgressBadgeText: {
            fontSize: 11,
            fontWeight: '700',
            color: theme.warningFg,
        },
        caseCategoryText: {
            fontSize: 13,
            color: theme.textPrimary,
            fontWeight: '600',
            marginBottom: 2,
        },
        caseDateText: {
            fontSize: 11,
            color: theme.textMuted,
        },
        caseDivider: {
            height: 1,
            backgroundColor: theme.divider,
            marginVertical: Spacing.sm,
        },
        caseFooter: {
            alignItems: 'flex-end',
        },
        viewDetailsText: {
            fontSize: 12,
            color: theme.textPrimary,
            fontWeight: '700',
        },
        menuLinksCard: {
            backgroundColor: theme.surface,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.sm,
            borderRadius: BorderRadius.card,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.subtle,
        },
        menuLinkItem: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            paddingHorizontal: Spacing.base,
            paddingVertical: 14,
        },
        menuLinkLeft: {
            flexDirection: 'row',
            alignItems: 'center',
        },
        menuLinkLabel: {
            fontSize: 14,
            fontWeight: '600',
            color: theme.textPrimary,
            marginLeft: Spacing.md,
        },
        menuLinkDivider: {
            height: 1,
            backgroundColor: theme.divider,
            marginHorizontal: Spacing.base,
        },
        helplineCard: {
            backgroundColor: theme.secondarySurface,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.lg,
            padding: Spacing.base,
            borderRadius: BorderRadius.card,
            borderWidth: 1,
            borderColor: theme.border,
        },
        helplineTitle: {
            fontSize: 14,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        helplineSubtitle: {
            fontSize: 12,
            color: theme.textSecondary,
            marginTop: 2,
            marginBottom: Spacing.md,
        },
        helplineButtonsRow: {
            flexDirection: 'row',
            gap: Spacing.sm,
        },
        helplineBtn: {
            flex: 1,
            flexDirection: 'row',
            alignItems: 'center',
            justifyContent: 'center',
            paddingVertical: 10,
            borderRadius: BorderRadius.md,
            borderWidth: 1,
        },
        callBtn: {
            backgroundColor: theme.infoBg,
            borderColor: theme.infoBorder,
        },
        callBtnText: {
            fontSize: 12,
            fontWeight: '700',
            color: theme.infoFg,
        },
        emailBtn: {
            backgroundColor: theme.warningBg,
            borderColor: theme.warningBorder,
        },
        emailBtnText: {
            fontSize: 12,
            fontWeight: '700',
            color: theme.warningFg,
        },
        modalOverlay: {
            flex: 1,
            backgroundColor: theme.overlay,
            justifyContent: 'flex-end',
        },
        modalContainer: {
            backgroundColor: theme.surfaceElevated,
            borderTopLeftRadius: BorderRadius.hero,
            borderTopRightRadius: BorderRadius.hero,
            borderTopWidth: 1,
            borderColor: theme.border,
            padding: Spacing.lg,
            maxHeight: '85%',
        },
        modalHeader: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: Spacing.base,
        },
        modalTitle: {
            fontSize: 18,
            fontWeight: '800',
            color: theme.textPrimary,
        },
        modalBody: {
            paddingBottom: Spacing.lg,
        },
        inputLabel: {
            fontSize: 12,
            fontWeight: '700',
            color: theme.textSecondary,
            marginBottom: 4,
            marginTop: Spacing.sm,
        },
        textInput: {
            backgroundColor: theme.inputBg,
            borderWidth: 1,
            borderColor: theme.inputBorder,
            borderRadius: BorderRadius.md,
            paddingHorizontal: Spacing.md,
            paddingVertical: 10,
            fontSize: 13,
            color: theme.textPrimary,
        },
        textArea: {
            height: 80,
            textAlignVertical: 'top',
        },
        modalCloseBtn: {
            width: 44,
            height: 44,
            alignItems: 'center',
            justifyContent: 'center',
        },
        categoryRadioGroup: {
            flexDirection: 'row',
            flexWrap: 'wrap',
            gap: Spacing.xs,
            marginBottom: Spacing.sm,
        },
        categoryRadioBtn: {
            minHeight: 44,
            justifyContent: 'center',
            paddingHorizontal: Spacing.md,
            paddingVertical: 10,
            borderRadius: BorderRadius.full,
            borderWidth: 1,
            borderColor: theme.border,
            alignItems: 'center',
            backgroundColor: theme.surfaceSubtle,
        },
        categoryRadioBtnActive: {
            backgroundColor: theme.selectedBg,
            borderColor: theme.primaryAction,
        },
        categoryRadioBtnText: {
            fontSize: 11,
            fontWeight: '600',
            color: theme.textSecondary,
        },
        categoryRadioBtnTextActive: {
            color: theme.selectedText,
            fontWeight: '700',
        },
        submitModalBtn: {
            backgroundColor: theme.primaryAction,
            paddingVertical: 12,
            borderRadius: BorderRadius.md,
            alignItems: 'center',
            marginTop: Spacing.base,
        },
        submitModalBtnText: {
            color: theme.primaryActionText,
            fontSize: 13,
            fontWeight: '700',
        },
        slaSectionTitle: {
            fontSize: 13,
            fontWeight: '700',
            color: theme.textPrimary,
            marginBottom: 6,
        },
        slaRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            paddingVertical: 4,
        },
        slaPriorityUrgent: {
            color: theme.errorFg,
            fontWeight: '700',
            fontSize: 13,
        },
        slaPriorityHigh: {
            color: theme.warningFg,
            fontWeight: '700',
            fontSize: 13,
        },
        slaPriorityMedium: {
            color: theme.warningFg,
            fontWeight: '600',
            fontSize: 13,
        },
        slaPriorityLow: {
            color: theme.successFg,
            fontWeight: '600',
            fontSize: 13,
        },
        slaDuration: {
            fontWeight: '700',
            color: theme.textPrimary,
            fontSize: 13,
        },
        slaStatutoryText: {
            fontSize: 12,
            color: theme.textSecondary,
            marginVertical: 2,
        },
        errorContainer: {
            flex: 1,
            alignItems: 'center',
            justifyContent: 'center',
            padding: Spacing.xl,
            backgroundColor: theme.background,
        },
        errorTitle: {
            fontSize: 18,
            fontWeight: '800',
            color: theme.textPrimary,
            marginTop: Spacing.md,
            textAlign: 'center',
        },
        errorSubtitle: {
            fontSize: 13,
            color: theme.textSecondary,
            marginTop: 4,
            textAlign: 'center',
            maxWidth: 280,
        },
        retryBtn: {
            backgroundColor: theme.primaryAction,
            paddingHorizontal: Spacing.md,
            paddingVertical: Spacing.xs + 2,
            borderRadius: BorderRadius.md,
            marginTop: Spacing.md,
        },
        retryBtnText: {
            color: theme.primaryActionText,
            fontSize: 12,
            fontWeight: '700',
        },
    });
