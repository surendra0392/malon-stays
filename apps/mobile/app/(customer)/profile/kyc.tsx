import React, {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import {
    ActivityIndicator,
    Alert,
    AppState,
    Linking,
    RefreshControl,
    ScrollView,
    StyleSheet,
    Text,
    TextInput,
    TouchableOpacity,
    View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import {
    AlertCircle,
    ArrowRight,
    CheckCircle2,
    Clock,
    ExternalLink,
    RefreshCw,
    ShieldCheck,
    XCircle,
} from 'lucide-react-native';
import { CustomerApi } from '../../../src/api/customer';
import type {
    CustomerKycAttempt,
    CustomerKycCatalogMethod,
    CustomerKycMethodsPayload,
    CustomerKycSummary,
} from '../../../src/api/types';
import { useAuth } from '../../../src/auth/AuthContext';
import { AppHeader } from '../../../src/components/AppHeader';
import { Button } from '../../../src/components/Button';
import { MascotIllustration } from '../../../src/components/brand/MascotIllustration';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { Colors } from '../../../src/theme/colors';
import { BorderRadius, Shadows, Spacing } from '../../../src/theme/spacing';
import {
    getKycStatusPresentation,
    sanitiseReturnToRoute,
} from '../../../src/utils/customerKyc';
import { createUuid } from '../../../src/utils/uuid';

export default function CustomerKycScreen() {
    const router = useRouter();
    const { return_to, callback } = useLocalSearchParams<{
        return_to?: string;
        callback?: string;
    }>();
    const { token, authState } = useAuth();

    const safeReturnRoute = useMemo(
        () => sanitiseReturnToRoute(return_to),
        [return_to],
    );

    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [cancellingRef, setCancellingRef] = useState<string | null>(null);
    const [withdrawing, setWithdrawing] = useState(false);

    const [summary, setSummary] = useState<CustomerKycSummary | null>(null);
    const [attempts, setAttempts] = useState<CustomerKycAttempt[]>([]);
    const [methodsPayload, setMethodsPayload] =
        useState<CustomerKycMethodsPayload | null>(null);

    const [selectedMethod, setSelectedMethod] = useState<string>('');
    const [selectedDocument, setSelectedDocument] = useState<string>('');
    const [consentAccepted, setConsentAccepted] = useState(false);
    const [manualReviewNote, setManualReviewNote] = useState('');
    const [withdrawReason, setWithdrawReason] = useState('');
    const [showWithdrawForm, setShowWithdrawForm] = useState(false);

    const idempotencyKeyRef = useRef<string>(createUuid());

    const isCustomer = Boolean(token) && authState === 'customer_authenticated';

    const loadKycState = useCallback(
        async (silent = false) => {
            if (!isCustomer) {
                setLoading(false);
                return;
            }
            if (!silent) {
                setLoading(true);
            }
            try {
                const [statusRes, methodsRes] = await Promise.all([
                    CustomerApi.getKycStatus(),
                    CustomerApi.getKycMethods(),
                ]);

                if (statusRes.data) {
                    setSummary(statusRes.data.summary);
                    setAttempts(statusRes.data.attempts || []);
                }

                if (methodsRes.data) {
                    setMethodsPayload(methodsRes.data);
                    const catalog = methodsRes.data.methods || [];
                    if (catalog.length > 0) {
                        setSelectedMethod((prev) => {
                            const existing = catalog.find(
                                (item) => item.method === prev,
                            );
                            return existing
                                ? existing.method
                                : catalog[0].method;
                        });
                    }
                }
            } catch (error: any) {
                if (!silent) {
                    Alert.alert(
                        'Unable to Load Verification Status',
                        error?.message ||
                            'Please check your connection and try again.',
                    );
                }
            } finally {
                setLoading(false);
                setRefreshing(false);
            }
        },
        [isCustomer],
    );

    useEffect(() => {
        void loadKycState();
    }, [loadKycState, callback]);

    // Sync active attempt when selected method changes
    const activeCatalogMethod: CustomerKycCatalogMethod | undefined = useMemo(
        () =>
            methodsPayload?.methods.find(
                (item) => item.method === selectedMethod,
            ) ?? methodsPayload?.methods[0],
        [methodsPayload, selectedMethod],
    );

    useEffect(() => {
        if (!activeCatalogMethod) {
            return;
        }
        const docs = activeCatalogMethod.documents || [];
        if (docs.length > 0) {
            setSelectedDocument((prev) =>
                docs.some((doc) => doc.value === prev) ? prev : docs[0].value,
            );
        }
    }, [activeCatalogMethod]);

    const activeAttempt = useMemo(
        () =>
            attempts.find(
                (attempt) =>
                    !attempt.is_expired &&
                    [
                        'initiated',
                        'in_progress',
                        'pending_verification',
                    ].includes(attempt.status),
            ) ?? null,
        [attempts],
    );

    const refreshActiveAttempt = useCallback(async () => {
        if (!activeAttempt || !isCustomer) {
            return;
        }
        try {
            await CustomerApi.getKycSession(activeAttempt.attempt_reference);
            await loadKycState(true);
        } catch {
            // Silent refresh fallback handled by user pull-to-refresh
        }
    }, [activeAttempt, isCustomer, loadKycState]);

    useEffect(() => {
        const sub = AppState.addEventListener('change', (nextState) => {
            if (nextState === 'active' && isCustomer) {
                void refreshActiveAttempt();
                void loadKycState(true);
            }
        });
        return () => sub.remove();
    }, [isCustomer, loadKycState, refreshActiveAttempt]);

    const handleInitiate = async () => {
        if (!activeCatalogMethod || !selectedDocument) {
            Alert.alert(
                'Method Required',
                'Select an available verification method and identity document first.',
            );
            return;
        }

        if (!consentAccepted) {
            Alert.alert(
                'Consent Required',
                'Please review and accept the identity verification consent notice before continuing.',
            );
            return;
        }

        try {
            setSubmitting(true);
            const res = await CustomerApi.createKycSession(
                {
                    verification_method: activeCatalogMethod.method,
                    document_type: selectedDocument,
                    consent_accepted: true,
                    consent_version: methodsPayload?.consent_version,
                    privacy_notice_version:
                        methodsPayload?.privacy_notice_version,
                    manual_review_note:
                        activeCatalogMethod.method ===
                            'alternative_manual_review' &&
                        manualReviewNote.trim()
                            ? manualReviewNote.trim()
                            : undefined,
                },
                idempotencyKeyRef.current,
            );

            idempotencyKeyRef.current = createUuid();
            await loadKycState(true);

            const hostedUrl = res.data?.hosted_url;
            if (hostedUrl) {
                const canOpen = await Linking.canOpenURL(hostedUrl);
                if (canOpen) {
                    await Linking.openURL(hostedUrl);
                    return;
                }
            }

            Alert.alert(
                'Verification Session Updated',
                res.message || 'Your verification request has been recorded.',
            );
        } catch (error: any) {
            idempotencyKeyRef.current = createUuid();
            Alert.alert(
                'Verification Could Not Start',
                error?.message ||
                    'Unable to initialize verification right now. Please try again.',
            );
        } finally {
            setSubmitting(false);
        }
    };

    const handleCancelAttempt = async (reference: string) => {
        try {
            setCancellingRef(reference);
            await CustomerApi.cancelKycSession(reference);
            await loadKycState(true);
        } catch (error: any) {
            Alert.alert(
                'Cancel Failed',
                error?.message || 'Unable to cancel this verification session.',
            );
        } finally {
            setCancellingRef(null);
        }
    };

    const handleWithdrawConsent = async () => {
        if (withdrawReason.trim().length < 5) {
            Alert.alert(
                'Reason Required',
                'Please enter at least 5 characters explaining why you are withdrawing consent.',
            );
            return;
        }

        try {
            setWithdrawing(true);
            await CustomerApi.withdrawKycConsent(withdrawReason.trim());
            setWithdrawReason('');
            setShowWithdrawForm(false);
            await loadKycState(true);
            Alert.alert(
                'Consent Withdrawn',
                'Your identity verification consent has been withdrawn cleanly. Existing bookings remain unaffected.',
            );
        } catch (error: any) {
            Alert.alert(
                'Withdrawal Failed',
                error?.message || 'Unable to withdraw verification consent.',
            );
        } finally {
            setWithdrawing(false);
        }
    };

    if (!isCustomer) {
        const isExpired = authState === 'session_expired';
        return (
            <SafeAreaView style={styles.container} edges={['bottom']}>
                <AppHeader
                    title="Identity Verification"
                    showBack
                    fallbackRoute="/(customer)/profile"
                />
                <ExceptionalState
                    type={isExpired ? 'session-expired' : 'auth-required'}
                    title={isExpired ? 'Session Expired' : 'Sign In Required'}
                    description={
                        isExpired
                            ? 'Your session expired before verification completed. Sign in again to reload your authoritative verification status.'
                            : 'Sign in with your MalonStays customer account to verify your identity for bookings.'
                    }
                    actionLabel={isExpired ? 'Sign In Again' : 'Sign In'}
                    onAction={() => router.push('/(auth)/customer-login')}
                />
            </SafeAreaView>
        );
    }

    const presentation = getKycStatusPresentation(
        summary?.status ?? 'not_started',
        summary,
    );

    const toneColors = {
        verified: { bg: '#ECFDF5', border: '#A7F3D0', text: '#065F46' },
        pending: { bg: '#EFF6FF', border: '#BFDBFE', text: '#1E40AF' },
        warning: { bg: '#FFFBEB', border: '#FDE68A', text: '#92400E' },
        danger: { bg: '#FEF2F2', border: '#FECACA', text: '#991B1B' },
        neutral: { bg: '#F8FAFC', border: '#E2E8F0', text: '#334155' },
    }[presentation.tone];

    return (
        <SafeAreaView style={styles.container} edges={['bottom']}>
            <AppHeader
                title="Identity Verification"
                showBack
                fallbackRoute="/(customer)/profile"
            />
            {loading ? (
                <View style={styles.loadingWrap}>
                    <ActivityIndicator size="large" color={Colors.deepPlum} />
                </View>
            ) : (
                <ScrollView
                    contentContainerStyle={styles.scrollContent}
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            onRefresh={() => {
                                setRefreshing(true);
                                void loadKycState(true);
                            }}
                        />
                    }
                >
                    <View
                        style={[
                            styles.statusCard,
                            {
                                backgroundColor: toneColors.bg,
                                borderColor: toneColors.border,
                            },
                        ]}
                    >
                        <View
                            style={{
                                flexDirection: 'row',
                                alignItems: 'center',
                                justifyContent: 'space-between',
                                gap: Spacing.md,
                            }}
                        >
                            <View style={{ flex: 1 }}>
                                <View style={styles.statusHeader}>
                                    <ShieldCheck
                                        size={22}
                                        color={toneColors.text}
                                    />
                                    <Text
                                        style={[
                                            styles.statusTitle,
                                            { color: toneColors.text },
                                        ]}
                                    >
                                        {presentation.label}
                                    </Text>
                                </View>
                            </View>
                            {presentation.tone !== 'danger' &&
                            presentation.tone !== 'warning' ? (
                                <MascotIllustration
                                    variant={
                                        presentation.tone === 'verified'
                                            ? 'verified-success'
                                            : 'security-shield'
                                    }
                                    maxWidth={72}
                                    decorative
                                />
                            ) : null}
                        </View>
                        <Text
                            style={[
                                styles.statusDesc,
                                { color: toneColors.text },
                            ]}
                        >
                            {presentation.description}
                        </Text>

                        {summary?.masked_identifier ? (
                            <View style={styles.metaRow}>
                                <Text style={styles.metaLabel}>Document</Text>
                                <Text style={styles.metaValue}>
                                    {summary.document_type_label ||
                                        'Verified ID'}{' '}
                                    ({summary.masked_identifier})
                                </Text>
                            </View>
                        ) : null}

                        {summary?.verified_at ? (
                            <View style={styles.metaRow}>
                                <Text style={styles.metaLabel}>Verified</Text>
                                <Text style={styles.metaValue}>
                                    {new Date(
                                        summary.verified_at,
                                    ).toLocaleDateString()}
                                </Text>
                            </View>
                        ) : null}

                        <View style={styles.statusActions}>
                            <TouchableOpacity
                                style={styles.inlineBtn}
                                onPress={() => {
                                    void refreshActiveAttempt();
                                    void loadKycState(true);
                                }}
                            >
                                <RefreshCw size={14} color={Colors.deepPlum} />
                                <Text style={styles.inlineBtnText}>
                                    Refresh Status
                                </Text>
                            </TouchableOpacity>
                            {summary?.can_book && safeReturnRoute ? (
                                <TouchableOpacity
                                    style={styles.returnBtn}
                                    onPress={() =>
                                        router.replace(safeReturnRoute as any)
                                    }
                                >
                                    <Text style={styles.returnBtnText}>
                                        Return to Booking
                                    </Text>
                                    <ArrowRight
                                        size={14}
                                        color={Colors.white}
                                    />
                                </TouchableOpacity>
                            ) : null}
                        </View>
                    </View>

                    {methodsPayload && !methodsPayload.provider_available ? (
                        <View style={styles.noticeCard}>
                            <AlertCircle size={18} color="#92400E" />
                            <Text style={styles.noticeText}>
                                Instant automated verification is not currently
                                enabled in this environment. You can submit an
                                alternative manual review request when needed.
                            </Text>
                        </View>
                    ) : null}

                    {activeAttempt ? (
                        <View style={styles.card}>
                            <View style={styles.cardTitleRow}>
                                <Clock size={18} color={Colors.deepPlum} />
                                <Text style={styles.cardTitle}>
                                    Active Verification Session
                                </Text>
                            </View>
                            <Text style={styles.cardSub}>
                                Reference {activeAttempt.attempt_reference} •{' '}
                                {activeAttempt.verification_method_label} (
                                {activeAttempt.document_type_label})
                            </Text>
                            <View style={styles.rowActions}>
                                {activeAttempt.hosted_url ? (
                                    <TouchableOpacity
                                        style={styles.primaryPillBtn}
                                        onPress={() =>
                                            void Linking.openURL(
                                                activeAttempt.hosted_url!,
                                            )
                                        }
                                    >
                                        <ExternalLink
                                            size={15}
                                            color={Colors.white}
                                        />
                                        <Text style={styles.primaryPillText}>
                                            Continue Session
                                        </Text>
                                    </TouchableOpacity>
                                ) : null}
                                <TouchableOpacity
                                    style={styles.secondaryPillBtn}
                                    disabled={
                                        cancellingRef ===
                                        activeAttempt.attempt_reference
                                    }
                                    onPress={() =>
                                        void handleCancelAttempt(
                                            activeAttempt.attempt_reference,
                                        )
                                    }
                                >
                                    <XCircle size={15} color="#B91C1C" />
                                    <Text style={styles.secondaryPillText}>
                                        {cancellingRef ===
                                        activeAttempt.attempt_reference
                                            ? 'Cancelling...'
                                            : 'Cancel Session'}
                                    </Text>
                                </TouchableOpacity>
                            </View>
                        </View>
                    ) : null}

                    {!summary?.is_verified ||
                    summary.reverification_required ? (
                        <View style={styles.card}>
                            <Text style={styles.cardTitle}>
                                Start Verification
                            </Text>
                            <Text style={styles.cardSub}>
                                Your identity is used strictly for guest safety
                                and property check-in trust. Property owners
                                only see a verified badge, never your document
                                number.
                            </Text>

                            <Text style={styles.fieldLabel}>
                                1. Choose Verification Method
                            </Text>
                            <View style={styles.chipGrid}>
                                {(methodsPayload?.methods || []).map(
                                    (method) => {
                                        const active =
                                            activeCatalogMethod?.method ===
                                            method.method;
                                        return (
                                            <TouchableOpacity
                                                key={method.method}
                                                style={[
                                                    styles.selectCard,
                                                    active &&
                                                        styles.selectCardActive,
                                                ]}
                                                onPress={() =>
                                                    setSelectedMethod(
                                                        method.method,
                                                    )
                                                }
                                            >
                                                <Text
                                                    style={[
                                                        styles.selectCardTitle,
                                                        active &&
                                                            styles.selectCardTitleActive,
                                                    ]}
                                                >
                                                    {method.label}
                                                </Text>
                                                <Text
                                                    style={styles.selectCardSub}
                                                >
                                                    {method.is_issuer_backed
                                                        ? 'Issuer-backed digital verification'
                                                        : 'Trust-team assisted review'}
                                                </Text>
                                            </TouchableOpacity>
                                        );
                                    },
                                )}
                            </View>

                            {activeCatalogMethod ? (
                                <>
                                    <Text style={styles.fieldLabel}>
                                        2. Select Government ID Document
                                    </Text>
                                    <View style={styles.chipWrap}>
                                        {activeCatalogMethod.documents.map(
                                            (doc) => {
                                                const active =
                                                    selectedDocument ===
                                                    doc.value;
                                                return (
                                                    <TouchableOpacity
                                                        key={doc.value}
                                                        style={[
                                                            styles.docChip,
                                                            active &&
                                                                styles.docChipActive,
                                                        ]}
                                                        onPress={() =>
                                                            setSelectedDocument(
                                                                doc.value,
                                                            )
                                                        }
                                                    >
                                                        <Text
                                                            style={[
                                                                styles.docChipText,
                                                                active &&
                                                                    styles.docChipTextActive,
                                                            ]}
                                                        >
                                                            {doc.label}
                                                        </Text>
                                                    </TouchableOpacity>
                                                );
                                            },
                                        )}
                                    </View>
                                </>
                            ) : null}

                            {activeCatalogMethod?.method ===
                            'alternative_manual_review' ? (
                                <View style={styles.inputBlock}>
                                    <Text style={styles.fieldLabel}>
                                        Supporting Note (Optional)
                                    </Text>
                                    <TextInput
                                        style={styles.textArea}
                                        value={manualReviewNote}
                                        onChangeText={setManualReviewNote}
                                        placeholder="Share context if digital verification could not be completed (do not paste raw Aadhaar numbers)"
                                        multiline
                                        numberOfLines={3}
                                    />
                                </View>
                            ) : null}

                            <TouchableOpacity
                                style={styles.consentBox}
                                onPress={() =>
                                    setConsentAccepted((prev) => !prev)
                                }
                                activeOpacity={0.85}
                            >
                                <CheckCircle2
                                    size={20}
                                    color={
                                        consentAccepted
                                            ? Colors.deepPlum
                                            : '#94A3B8'
                                    }
                                />
                                <Text style={styles.consentText}>
                                    I consent to MalonStays verifying my
                                    selected identity document for accommodation
                                    booking eligibility under Consent v
                                    {methodsPayload?.consent_version ||
                                        '2026.1'}{' '}
                                    and Privacy Notice v
                                    {methodsPayload?.privacy_notice_version ||
                                        '2026.1'}
                                    . I understand I may withdraw consent
                                    anytime without affecting past bookings.
                                </Text>
                            </TouchableOpacity>

                            <Button
                                title={
                                    submitting
                                        ? 'Starting Session...'
                                        : 'Verify Identity Now'
                                }
                                onPress={() => void handleInitiate()}
                                loading={submitting}
                                disabled={
                                    submitting ||
                                    !consentAccepted ||
                                    !activeCatalogMethod
                                }
                            />
                        </View>
                    ) : null}

                    {summary &&
                    [
                        'verified',
                        'manual_review',
                        'pending_verification',
                    ].includes(summary.status) ? (
                        <View style={styles.card}>
                            <Text style={styles.cardTitle}>
                                Privacy & Consent Controls
                            </Text>
                            <Text style={styles.cardSub}>
                                Withdrawing consent revokes future booking
                                verification status without cancelling existing
                                reservations or blocking support/refund rights.
                            </Text>
                            {!showWithdrawForm ? (
                                <TouchableOpacity
                                    style={styles.withdrawTrigger}
                                    onPress={() => setShowWithdrawForm(true)}
                                >
                                    <Text style={styles.withdrawTriggerText}>
                                        Withdraw Verification Consent
                                    </Text>
                                </TouchableOpacity>
                            ) : (
                                <View style={styles.inputBlock}>
                                    <TextInput
                                        style={styles.textArea}
                                        value={withdrawReason}
                                        onChangeText={setWithdrawReason}
                                        placeholder="Reason for withdrawing consent (min 5 characters)"
                                        multiline
                                        numberOfLines={2}
                                    />
                                    <View style={styles.rowActions}>
                                        <TouchableOpacity
                                            style={styles.secondaryPillBtn}
                                            disabled={withdrawing}
                                            onPress={() =>
                                                void handleWithdrawConsent()
                                            }
                                        >
                                            <Text
                                                style={styles.secondaryPillText}
                                            >
                                                {withdrawing
                                                    ? 'Withdrawing...'
                                                    : 'Confirm Withdrawal'}
                                            </Text>
                                        </TouchableOpacity>
                                        <TouchableOpacity
                                            style={styles.inlineBtn}
                                            onPress={() =>
                                                setShowWithdrawForm(false)
                                            }
                                        >
                                            <Text style={styles.inlineBtnText}>
                                                Cancel
                                            </Text>
                                        </TouchableOpacity>
                                    </View>
                                </View>
                            )}
                        </View>
                    ) : null}

                    <View style={styles.card}>
                        <Text style={styles.cardTitle}>
                            Need a Correction or Review?
                        </Text>
                        <Text style={styles.cardSub}>
                            If your verification failed, requires name review,
                            or was rejected due to a document mismatch, submit
                            an identity verification appeal to our Trust &
                            Safety support team.
                        </Text>
                        <TouchableOpacity
                            style={styles.inlineBtn}
                            onPress={() =>
                                router.push('/(customer)/support/tickets')
                            }
                        >
                            <Text style={styles.inlineBtnText}>
                                Appeal / Request Correction
                            </Text>
                            <ArrowRight size={15} color={Colors.deepPlum} />
                        </TouchableOpacity>
                    </View>

                    {attempts.length > 0 ? (
                        <View style={styles.card}>
                            <Text style={styles.cardTitle}>
                                Recent Verification Attempts
                            </Text>
                            {attempts.slice(0, 5).map((attempt) => (
                                <View
                                    key={attempt.attempt_reference}
                                    style={styles.attemptRow}
                                >
                                    <View style={{ flex: 1 }}>
                                        <Text style={styles.attemptRef}>
                                            {attempt.document_type_label} via{' '}
                                            {attempt.verification_method_label}
                                        </Text>
                                        <Text style={styles.attemptMeta}>
                                            {attempt.attempt_reference} •{' '}
                                            {new Date(
                                                attempt.initiated_at,
                                            ).toLocaleString()}
                                        </Text>
                                        {attempt.sanitized_error_message ? (
                                            <Text style={styles.attemptErr}>
                                                {
                                                    attempt.sanitized_error_message
                                                }
                                            </Text>
                                        ) : null}
                                    </View>
                                    <Text style={styles.attemptBadge}>
                                        {attempt.status_label}
                                    </Text>
                                </View>
                            ))}
                        </View>
                    ) : null}
                </ScrollView>
            )}
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
        backgroundColor: Colors.background,
    },
    loadingWrap: {
        flex: 1,
        justifyContent: 'center',
        alignItems: 'center',
    },
    scrollContent: {
        padding: Spacing.md,
        gap: Spacing.md,
        paddingBottom: 40,
    },
    statusCard: {
        borderRadius: BorderRadius.lg,
        borderWidth: 1,
        padding: Spacing.md,
        gap: Spacing.xs,
    },
    statusHeader: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: Spacing.sm,
    },
    statusTitle: {
        fontSize: 16,
        fontWeight: '700',
    },
    statusDesc: {
        fontSize: 13,
        lineHeight: 19,
    },
    metaRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        marginTop: 4,
    },
    metaLabel: {
        fontSize: 12,
        color: '#64748B',
    },
    metaValue: {
        fontSize: 12,
        fontWeight: '600',
        color: '#0F172A',
    },
    statusActions: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        marginTop: Spacing.sm,
    },
    inlineBtn: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
        paddingVertical: 6,
    },
    inlineBtnText: {
        fontSize: 13,
        fontWeight: '600',
        color: Colors.deepPlum,
    },
    returnBtn: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
        backgroundColor: Colors.deepPlum,
        paddingHorizontal: 12,
        paddingVertical: 8,
        borderRadius: BorderRadius.md,
    },
    returnBtnText: {
        color: Colors.white,
        fontSize: 13,
        fontWeight: '600',
    },
    noticeCard: {
        flexDirection: 'row',
        gap: Spacing.sm,
        backgroundColor: '#FFFBEB',
        borderWidth: 1,
        borderColor: '#FDE68A',
        borderRadius: BorderRadius.md,
        padding: Spacing.md,
        alignItems: 'flex-start',
    },
    noticeText: {
        flex: 1,
        fontSize: 13,
        color: '#92400E',
        lineHeight: 18,
    },
    card: {
        backgroundColor: Colors.white,
        borderRadius: BorderRadius.lg,
        padding: Spacing.md,
        gap: Spacing.sm,
        ...Shadows.subtle,
    },
    cardTitleRow: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: Spacing.xs,
    },
    cardTitle: {
        fontSize: 15,
        fontWeight: '700',
        color: Colors.textPrimary,
    },
    cardSub: {
        fontSize: 13,
        color: Colors.textSecondary,
        lineHeight: 18,
    },
    fieldLabel: {
        fontSize: 13,
        fontWeight: '600',
        color: Colors.textPrimary,
        marginTop: 4,
    },
    chipGrid: {
        gap: Spacing.xs,
    },
    selectCard: {
        borderWidth: 1,
        borderColor: '#E2E8F0',
        borderRadius: BorderRadius.md,
        padding: Spacing.sm,
    },
    selectCardActive: {
        borderColor: Colors.deepPlum,
        backgroundColor: Colors.sand,
    },
    selectCardTitle: {
        fontSize: 14,
        fontWeight: '600',
        color: Colors.textPrimary,
    },
    selectCardTitleActive: {
        color: Colors.deepPlum,
    },
    selectCardSub: {
        fontSize: 12,
        color: Colors.textSecondary,
        marginTop: 2,
    },
    chipWrap: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: 8,
    },
    docChip: {
        borderWidth: 1,
        borderColor: '#CBD5E1',
        borderRadius: 999,
        paddingHorizontal: 12,
        paddingVertical: 7,
    },
    docChipActive: {
        borderColor: Colors.deepPlum,
        backgroundColor: Colors.deepPlum,
    },
    docChipText: {
        fontSize: 13,
        color: Colors.textPrimary,
        fontWeight: '500',
    },
    docChipTextActive: {
        color: Colors.white,
    },
    inputBlock: {
        gap: Spacing.xs,
    },
    textArea: {
        borderWidth: 1,
        borderColor: '#CBD5E1',
        borderRadius: BorderRadius.md,
        padding: Spacing.sm,
        fontSize: 13,
        color: Colors.textPrimary,
        textAlignVertical: 'top',
        minHeight: 72,
    },
    consentBox: {
        flexDirection: 'row',
        gap: Spacing.sm,
        padding: Spacing.sm,
        borderRadius: BorderRadius.md,
        backgroundColor: '#F8FAFC',
        borderWidth: 1,
        borderColor: '#E2E8F0',
        alignItems: 'flex-start',
        marginVertical: 4,
    },
    consentText: {
        flex: 1,
        fontSize: 12,
        lineHeight: 17,
        color: Colors.textSecondary,
    },
    rowActions: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: Spacing.sm,
        marginTop: 4,
    },
    primaryPillBtn: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
        backgroundColor: Colors.deepPlum,
        paddingHorizontal: 14,
        paddingVertical: 9,
        borderRadius: BorderRadius.md,
    },
    primaryPillText: {
        color: Colors.white,
        fontSize: 13,
        fontWeight: '600',
    },
    secondaryPillBtn: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
        borderWidth: 1,
        borderColor: '#FECACA',
        backgroundColor: '#FEF2F2',
        paddingHorizontal: 14,
        paddingVertical: 9,
        borderRadius: BorderRadius.md,
    },
    secondaryPillText: {
        color: '#B91C1C',
        fontSize: 13,
        fontWeight: '600',
    },
    withdrawTrigger: {
        alignSelf: 'flex-start',
        paddingVertical: 6,
    },
    withdrawTriggerText: {
        color: '#B91C1C',
        fontSize: 13,
        fontWeight: '600',
    },
    attemptRow: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        gap: Spacing.sm,
        borderTopWidth: 1,
        borderTopColor: '#F1F5F9',
        paddingTop: Spacing.sm,
    },
    attemptRef: {
        fontSize: 13,
        fontWeight: '600',
        color: Colors.textPrimary,
    },
    attemptMeta: {
        fontSize: 11,
        color: Colors.textSecondary,
        marginTop: 2,
    },
    attemptErr: {
        fontSize: 11,
        color: '#B91C1C',
        marginTop: 2,
    },
    attemptBadge: {
        fontSize: 12,
        fontWeight: '600',
        color: Colors.deepPlum,
    },
});
