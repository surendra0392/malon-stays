import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    ActivityIndicator,
    Alert,
    AppState,
    KeyboardAvoidingView,
    Modal,
    Platform,
    RefreshControl,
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
import { useLocalSearchParams, useRouter } from 'expo-router';
import {
    Calendar,
    CalendarPlus,
    CheckCircle,
    Clock,
    Receipt,
    RefreshCw,
    ShieldCheck,
    Star,
    UtensilsCrossed,
    X,
    Zap,
    RotateCcw,
} from 'lucide-react-native';
import { CustomerApi } from '../../../src/api/customer';
import {
    Reservation,
    StayExtensionOptionsResponse,
    StayExtensionPackageOption,
} from '../../../src/api/types';
import { Colors } from '../../../src/theme/colors';
import { BorderRadius, Spacing } from '../../../src/theme/spacing';
import { Typography } from '../../../src/theme/typography';
import { AppHeader } from '../../../src/components/AppHeader';
import { RequireAuth } from '../../../src/components/RequireAuth';
import { ReservationStatusBadge } from '../../../src/components/ReservationStatusBadge';
import { StayTimingBadge } from '../../../src/components/StayTimingBadge';
import { MealBadge } from '../../../src/components/MealBadge';
import { Badge } from '../../../src/components/Badge';
import { Button } from '../../../src/components/Button';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { Input } from '../../../src/components/Input';
import { MascotIllustration } from '../../../src/components/brand/MascotIllustration';
import { resolveMobileBookingLifecycleMascot } from '../../../src/config/mascotAssets';
import {
    CashfreeService,
    classifyCashfreeError,
} from '../../../src/payments/CashfreeService';
import {
    canCancelReservation,
    canExtendReservation,
    canPayReservation,
    canSubmitReview,
    formatExtensionCheckoutNote,
    formatIstDateTime,
    getActivePendingExtension,
    getReconciliationExtensions,
    isReservationExtended,
    resolveFulfillmentBadge,
    resolvePaymentVerifyAlert,
    resolveRefundNotice,
    shouldShowRefundSection,
} from '../../../src/utils/reservationState';
import { shouldPromptCustomerKyc } from '../../../src/utils/customerKyc';
import { SecureTokenStorage } from '../../../src/auth/SecureTokenStorage';

export default function ReservationDetailScreen() {
    const { reference } = useLocalSearchParams<{ reference: string }>();
    const router = useRouter();
    const insets = useSafeAreaInsets();

    const [reservation, setReservation] = useState<Reservation | null>(null);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [paying, setPaying] = useState(false);
    const [checkingStatus, setCheckingStatus] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [timeLeft, setTimeLeft] = useState<number | null>(null);

    const paymentInFlightRef = useRef(false);
    const cancelInFlightRef = useRef(false);
    const hasTriggeredExpiryRef = useRef<string | null>(null);
    const recoveredContinuationRef = useRef<string | null>(null);

    // Instant Stay Extension State
    const [showExtensionModal, setShowExtensionModal] = useState(false);
    const [loadingExtOptions, setLoadingExtOptions] = useState(false);
    const [extOptions, setExtOptions] =
        useState<StayExtensionOptionsResponse | null>(null);
    const [selectedExtPackage, setSelectedExtPackage] = useState<
        'daily' | 'weekly' | 'monthly'
    >('daily');
    const [extendingStay, setExtendingStay] = useState(false);
    const [cancellingExtension, setCancellingExtension] = useState(false);
    const [activeExtPayRef, setActiveExtPayRef] = useState<string | null>(null);
    const extensionPayInFlightRef = useRef(false);
    const extensionCancelInFlightRef = useRef(false);
    const extensionSubmissionTokenRef = useRef<string>(
        `mob_ext_${Date.now()}_${Math.random().toString(36).slice(2)}`,
    );

    // Customer Review State
    const [showReviewModal, setShowReviewModal] = useState(false);
    const [submittingReview, setSubmittingReview] = useState(false);
    const [overallRating, setOverallRating] = useState(5);
    const [cleanlinessRating, setCleanlinessRating] = useState(5);
    const [foodRating, setFoodRating] = useState(5);
    const [communicationRating, setCommunicationRating] = useState(5);
    const [valueRating, setValueRating] = useState(5);
    const [reviewTitle, setReviewTitle] = useState('');
    const [reviewContent, setReviewContent] = useState('');
    const [reviewError, setReviewError] = useState('');

    const loadSeqRef = useRef(0);

    const loadReservation = useCallback(
        async (options?: { silent?: boolean }) => {
            if (!reference) {
                setLoading(false);
                setLoadError('Reservation reference is missing.');
                return;
            }
            const reqId = ++loadSeqRef.current;
            try {
                if (!options?.silent) {
                    setLoading(true);
                }
                setLoadError(null);
                const res = await CustomerApi.getReservation(reference);
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                if (res.data) {
                    setReservation(res.data);
                    return;
                }
                setReservation(null);
                setLoadError('Reservation could not be found.');
            } catch (e: any) {
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                const msg = e?.message || 'Failed to load reservation details.';
                setLoadError(msg);
                if (options?.silent) {
                    Alert.alert('Error', msg);
                }
            } finally {
                if (reqId === loadSeqRef.current) {
                    setLoading(false);
                }
            }
        },
        [reference],
    );

    useEffect(() => {
        setReservation(null);
        setLoadError(null);
        setTimeLeft(null);
        setShowReviewModal(false);
        setReviewError('');
        setReviewTitle('');
        setReviewContent('');
        hasTriggeredExpiryRef.current = null;
        if (reference) {
            void loadReservation().then(async () => {
                const pending =
                    await SecureTokenStorage.getActivePaymentContinuation();
                if (
                    pending &&
                    pending.bookingReference === reference &&
                    recoveredContinuationRef.current !==
                        `${pending.bookingReference}:${pending.extensionReference || 'main'}`
                ) {
                    recoveredContinuationRef.current = `${pending.bookingReference}:${pending.extensionReference || 'main'}`;
                    if (pending.extensionReference) {
                        const extRes =
                            await CustomerApi.getExtensionPaymentStatus(
                                pending.bookingReference,
                                pending.extensionReference,
                            ).catch(() => null);
                        if (
                            extRes?.data?.is_confirmed ||
                            extRes?.data?.requires_reconciliation ||
                            ['expired', 'failed', 'cancelled'].includes(
                                String(extRes?.data?.status || ''),
                            )
                        ) {
                            await SecureTokenStorage.clearActivePaymentContinuation();
                            await loadReservation({ silent: true });
                        }
                    } else {
                        const statusRes = await CustomerApi.getPaymentStatus(
                            pending.bookingReference,
                        ).catch(() => null);
                        const payStatus = String(
                            statusRes?.data?.status ||
                                statusRes?.data?.payment_status ||
                                '',
                        );
                        if (
                            statusRes?.data?.is_confirmed ||
                            statusRes?.data?.requires_reconciliation ||
                            [
                                'confirmed',
                                'expired',
                                'failed',
                                'cancelled',
                            ].includes(payStatus)
                        ) {
                            await SecureTokenStorage.clearActivePaymentContinuation();
                            await loadReservation({ silent: true });
                        }
                    }
                }
            });
        } else {
            setLoading(false);
            setLoadError('Reservation reference is missing.');
        }
    }, [reference, loadReservation]);

    const isWindowPayable = reservation
        ? canPayReservation(reservation)
        : false;
    const paymentDeadlineStr =
        reservation?.payment_deadline_at ||
        reservation?.payment_window_expires_at ||
        null;

    // Payment Countdown Timer (15-minute window)
    useEffect(() => {
        if (!isWindowPayable || !paymentDeadlineStr) {
            setTimeLeft(null);
            return;
        }

        const calculateSeconds = () => {
            const expires = new Date(paymentDeadlineStr).getTime();
            const now = Date.now();
            return Math.max(0, Math.ceil((expires - now) / 1000));
        };

        const initialSeconds = calculateSeconds();
        setTimeLeft(initialSeconds);

        if (initialSeconds <= 0) {
            if (reference && hasTriggeredExpiryRef.current !== reference) {
                hasTriggeredExpiryRef.current = reference;
                void loadReservation({ silent: true });
            }
            return;
        }

        const interval = setInterval(() => {
            const remaining = calculateSeconds();
            setTimeLeft(remaining);
            if (remaining <= 0) {
                clearInterval(interval);
                if (reference && hasTriggeredExpiryRef.current !== reference) {
                    hasTriggeredExpiryRef.current = reference;
                    void loadReservation({ silent: true });
                }
            }
        }, 1000);

        return () => clearInterval(interval);
    }, [reference, isWindowPayable, paymentDeadlineStr, loadReservation]);

    const onRefresh = async () => {
        setRefreshing(true);
        await loadReservation({ silent: true });
        setRefreshing(false);
    };

    const activeReservationRef =
        reservation?.reference ?? reservation?.booking_reference ?? reference;

    const handleCheckPaymentStatus = useCallback(
        async (options?: { silent?: boolean }) => {
            if (!activeReservationRef) {
                return;
            }
            try {
                if (!options?.silent) {
                    setCheckingStatus(true);
                }
                await CashfreeService.reconcile(activeReservationRef);
                await loadReservation({ silent: true });
                if (!options?.silent) {
                    Alert.alert(
                        'Payment Status Refreshed',
                        'Latest payment state synced from the server.',
                    );
                }
            } catch (e: any) {
                if (!options?.silent) {
                    Alert.alert(
                        'Status Check Failed',
                        e?.message ||
                            'Unable to verify payment status right now.',
                    );
                }
            } finally {
                if (!options?.silent) {
                    setCheckingStatus(false);
                }
            }
        },
        [activeReservationRef, loadReservation],
    );

    const resumeExtRef =
        activeExtPayRef ??
        reservation?.extensions?.find((e) => e.status === 'awaiting_payment')
            ?.extension_reference ??
        null;

    const shouldReconcileOnResume = Boolean(
        reservation && (paying || isWindowPayable || resumeExtRef !== null),
    );

    const reconcileExtensionOnResume = useCallback(async () => {
        if (!activeReservationRef || !resumeExtRef) {
            return;
        }
        try {
            const statusRes = await CustomerApi.getExtensionPaymentStatus(
                String(activeReservationRef),
                resumeExtRef,
            );
            const extStatus = String(statusRes.data?.status || '');
            if (
                statusRes.data?.is_confirmed ||
                statusRes.data?.requires_reconciliation ||
                ['expired', 'failed', 'cancelled'].includes(extStatus)
            ) {
                setActiveExtPayRef(null);
                await SecureTokenStorage.clearActivePaymentContinuation();
                await loadReservation({ silent: true });
            }
        } catch {
            // Preserve UI state until manual refresh
        }
    }, [activeReservationRef, resumeExtRef, loadReservation]);

    // Reconcile payment state when returning to foreground during/around payment
    useEffect(() => {
        const sub = AppState.addEventListener('change', (nextState) => {
            if (nextState === 'active' && shouldReconcileOnResume) {
                if (resumeExtRef) {
                    void reconcileExtensionOnResume();
                } else {
                    void handleCheckPaymentStatus({ silent: true });
                }
            }
        });
        return () => sub.remove();
    }, [
        shouldReconcileOnResume,
        resumeExtRef,
        handleCheckPaymentStatus,
        reconcileExtensionOnResume,
    ]);

    const loadExtensionOptions = useCallback(async () => {
        if (!activeReservationRef) {
            return;
        }
        try {
            setLoadingExtOptions(true);
            const res = await CustomerApi.getExtensionOptions(
                String(activeReservationRef),
            );
            if (res.data) {
                setExtOptions(res.data);
                const firstAvail = res.data.packages.find((p) => p.available);
                if (firstAvail) {
                    setSelectedExtPackage(firstAvail.duration_type);
                }
            }
        } catch (e: any) {
            Alert.alert(
                'Unable to Load Options',
                e.message || 'Could not load extension options right now.',
            );
        } finally {
            setLoadingExtOptions(false);
        }
    }, [activeReservationRef]);

    const handleOpenExtensionModal = () => {
        setShowExtensionModal(true);
        void loadExtensionOptions();
    };

    const runExtensionPaymentCheckout = async (extRef: string) => {
        if (!reservation) {
            return;
        }
        const bookingRef =
            reservation.reference ?? reservation.booking_reference;

        setActiveExtPayRef(extRef);

        const orderRes = await CustomerApi.initiateExtensionPayment(
            bookingRef,
            extRef,
        );
        const payload = orderRes.data;
        if (!payload) {
            throw new Error('Could not initialize extension payment order.');
        }

        await SecureTokenStorage.setActivePaymentContinuation({
            bookingReference: bookingRef,
            extensionReference: extRef,
            orderId: payload.order_id,
            startedAt: Date.now(),
        });

        const checkoutRes = await CashfreeService.openCheckout(payload, {
            name: reservation.contact_name,
            email: reservation.contact_email,
            phone: reservation.contact_phone,
        });

        const verifyRes = await CustomerApi.verifyExtensionPayment(
            bookingRef,
            extRef,
            {
                order_id: checkoutRes.order_id,
            },
        );

        await SecureTokenStorage.clearActivePaymentContinuation();
        setActiveExtPayRef(null);
        extensionSubmissionTokenRef.current = `mob_ext_${Date.now()}_${Math.random().toString(36).slice(2)}`;

        if (verifyRes.data?.reservation) {
            setReservation(verifyRes.data.reservation);
        } else {
            await loadReservation({ silent: true });
        }

        setShowExtensionModal(false);
        Alert.alert(
            verifyRes.data?.extension?.requires_reconciliation
                ? 'Extension Under Review'
                : 'Stay Extended',
            verifyRes.message ||
                'Your stay extension has been processed successfully.',
        );
    };

    const payForExtensionReference = async (extRef: string) => {
        if (!reservation || extensionPayInFlightRef.current) {
            return;
        }

        try {
            extensionPayInFlightRef.current = true;
            setExtendingStay(true);
            await runExtensionPaymentCheckout(extRef);
        } catch (e: any) {
            const classified = classifyCashfreeError(e, Platform.OS);
            await loadReservation({ silent: true });
            if (!classified.cancelled) {
                Alert.alert('Extension Payment Incomplete', classified.message);
            }
        } finally {
            extensionPayInFlightRef.current = false;
            setExtendingStay(false);
        }
    };

    const handleCreateAndPayExtension = async (
        pkg: StayExtensionPackageOption,
    ) => {
        if (
            !reservation ||
            !pkg.available ||
            pkg.total_amount_paise === null ||
            extensionPayInFlightRef.current
        ) {
            return;
        }
        const bookingRef =
            reservation.reference ?? reservation.booking_reference;

        try {
            extensionPayInFlightRef.current = true;
            setExtendingStay(true);
            const createRes = await CustomerApi.createStayExtension(
                bookingRef,
                {
                    duration_type: pkg.duration_type,
                    submission_token: extensionSubmissionTokenRef.current,
                    expected_total_amount_minor: pkg.total_amount_paise,
                    quote_hash: pkg.quote_hash,
                },
            );

            if (!createRes.data?.extension_reference) {
                throw new Error('Could not create extension hold.');
            }

            try {
                await runExtensionPaymentCheckout(
                    createRes.data.extension_reference,
                );
            } catch (payErr: any) {
                const classified = classifyCashfreeError(payErr, Platform.OS);
                await loadReservation({ silent: true });
                if (!classified.cancelled) {
                    Alert.alert(
                        'Extension Payment Incomplete',
                        classified.message,
                    );
                }
            }
        } catch (e: any) {
            Alert.alert(
                'Extension Unavailable',
                e.message ||
                    'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.',
            );
            void loadExtensionOptions();
        } finally {
            extensionPayInFlightRef.current = false;
            setExtendingStay(false);
        }
    };

    const handleCancelPendingExtension = async (extRef: string) => {
        if (
            !reservation ||
            cancellingExtension ||
            extensionCancelInFlightRef.current
        ) {
            return;
        }
        const bookingRef =
            reservation.reference ?? reservation.booking_reference;

        try {
            extensionCancelInFlightRef.current = true;
            setCancellingExtension(true);
            const cancelRes = await CustomerApi.cancelStayExtension(
                bookingRef,
                extRef,
            );
            extensionSubmissionTokenRef.current = `mob_ext_${Date.now()}_${Math.random().toString(36).slice(2)}`;
            if (cancelRes.data?.reservation) {
                setReservation(cancelRes.data.reservation);
            } else {
                await loadReservation({ silent: true });
            }
            void loadExtensionOptions();
            Alert.alert(
                'Extension Hold Cancelled',
                'Your original booking remains unchanged.',
            );
        } catch (e: any) {
            Alert.alert(
                'Cancellation Failed',
                e.message || 'Unable to cancel pending stay extension.',
            );
        } finally {
            extensionCancelInFlightRef.current = false;
            setCancellingExtension(false);
        }
    };

    const handlePayWithCashfree = async () => {
        if (
            !reservation ||
            !canPayReservation(reservation) ||
            paymentInFlightRef.current
        ) {
            return;
        }
        try {
            paymentInFlightRef.current = true;
            setPaying(true);
            const bookingRef =
                reservation.reference ?? reservation.booking_reference;
            // Step 1: Initiate payment on backend to create authoritative Cashfree order & session
            const initRes = await CustomerApi.initiatePayment(bookingRef);
            const payload = initRes.data;
            if (!payload || !payload.payment_session_id) {
                throw new Error(
                    'Unable to initialize Cashfree payment session. Please try again.',
                );
            }

            // Step 2: Persist continuation reference & open native Cashfree Checkout
            await SecureTokenStorage.setActivePaymentContinuation({
                bookingReference: bookingRef,
                orderId: payload.order_id,
                startedAt: Date.now(),
            });

            const checkoutResponse = await CashfreeService.openCheckout(
                payload,
                {
                    name: reservation.contact_name,
                    email: reservation.contact_email,
                    phone: reservation.contact_phone,
                },
            );

            // Step 3: Authoritatively verify payment on backend via Cashfree Get Order / Get Payments APIs
            const verifyRes = await CustomerApi.verifyPayment(bookingRef, {
                order_id: checkoutResponse.order_id,
            });

            await SecureTokenStorage.clearActivePaymentContinuation();

            if (verifyRes.data) {
                setReservation(verifyRes.data);
                const alertCopy = resolvePaymentVerifyAlert(
                    verifyRes.data,
                    verifyRes.message,
                );
                Alert.alert(alertCopy.title, alertCopy.message);
            }
        } catch (e: any) {
            if (shouldPromptCustomerKyc(e)) {
                const returnTo = `/(customer)/bookings/${encodeURIComponent(
                    String(activeReservationRef || ''),
                )}`;
                Alert.alert(
                    'Identity Verification Required',
                    e.message ||
                        'Complete customer identity verification before initiating payment for this reservation.',
                    [
                        { text: 'Cancel', style: 'cancel' },
                        {
                            text: 'Verify Identity',
                            onPress: () =>
                                router.push({
                                    pathname: '/(customer)/profile/kyc',
                                    params: { return_to: returnTo },
                                }),
                        },
                    ],
                );
                return;
            }
            const classified = classifyCashfreeError(e, Platform.OS);
            if (classified.cancelled) {
                await SecureTokenStorage.clearActivePaymentContinuation();
                return;
            }
            Alert.alert('Payment Incomplete', classified.message);
        } finally {
            paymentInFlightRef.current = false;
            setPaying(false);
        }
    };

    const handleCancelBooking = () => {
        if (cancelInFlightRef.current || cancelling) {
            return;
        }
        Alert.alert(
            'Cancel Reservation',
            'Are you sure you want to cancel this reservation? Cancellation policies will apply.',
            [
                { text: 'Keep Reservation', style: 'cancel' },
                {
                    text: 'Cancel Reservation',
                    style: 'destructive',
                    onPress: async () => {
                        if (cancelInFlightRef.current) {
                            return;
                        }
                        cancelInFlightRef.current = true;
                        try {
                            setCancelling(true);
                            const res = await CustomerApi.cancelReservation(
                                reservation!.reference ??
                                    reservation!.booking_reference,
                                'Customer requested cancellation via mobile app',
                            );
                            if (res.data) {
                                setReservation(res.data);
                                Alert.alert(
                                    'Reservation Cancelled',
                                    'Your reservation has been cancelled.',
                                );
                            }
                        } catch (e: any) {
                            Alert.alert(
                                'Cancellation Error',
                                e.message || 'Unable to cancel reservation.',
                            );
                        } finally {
                            cancelInFlightRef.current = false;
                            setCancelling(false);
                        }
                    },
                },
            ],
        );
    };

    const handleSubmitReview = async () => {
        if (!reservation) return;
        if (!overallRating || overallRating < 1) {
            setReviewError('Please select an overall rating.');
            return;
        }
        if (
            reviewContent.trim().length > 0 &&
            reviewContent.trim().length < 10
        ) {
            setReviewError(
                'Written review feedback must be at least 10 characters.',
            );
            return;
        }

        try {
            setSubmittingReview(true);
            setReviewError('');
            await CustomerApi.submitReview(
                reservation.reference || reservation.booking_reference,
                {
                    overall_rating: overallRating,
                    cleanliness_rating: cleanlinessRating,
                    food_quality_rating: foodRating,
                    communication_rating: communicationRating,
                    value_rating: valueRating,
                    title: reviewTitle.trim() || undefined,
                    content: reviewContent.trim() || undefined,
                },
            );

            setShowReviewModal(false);
            await loadReservation();
            Alert.alert(
                'Review Submitted',
                'Thank you for rating your stay! Your verified review helps future travelers.',
            );
        } catch (e: any) {
            setReviewError(
                e.message || 'Failed to submit review. Please try again.',
            );
        } finally {
            setSubmittingReview(false);
        }
    };

    const renderStarSelector = (
        currentValue: number,
        onChange: (val: number) => void,
        size: number = 24,
    ) => {
        return (
            <View style={styles.starRow}>
                {[1, 2, 3, 4, 5].map((star) => (
                    <TouchableOpacity
                        key={star}
                        onPress={() => onChange(star)}
                        accessibilityRole="button"
                        accessibilityLabel={`Rate ${star} out of 5 stars`}
                        style={{
                            minWidth: 44,
                            minHeight: 44,
                            alignItems: 'center',
                            justifyContent: 'center',
                        }}
                        activeOpacity={0.7}
                    >
                        <Star
                            size={size}
                            color={
                                star <= currentValue
                                    ? '#F59E0B'
                                    : Colors.gray300
                            }
                            fill={
                                star <= currentValue ? '#F59E0B' : 'transparent'
                            }
                        />
                    </TouchableOpacity>
                ))}
            </View>
        );
    };

    if (loading) {
        return (
            <RequireAuth role="customer">
                <SafeAreaView style={styles.container} edges={['bottom']}>
                    <AppHeader
                        title="Reservation Details"
                        showBack
                        fallbackRoute="/(customer)/bookings"
                    />
                    <View style={styles.center}>
                        <ActivityIndicator
                            size="large"
                            color={Colors.deepPlum}
                        />
                        <Text style={styles.loadingText}>
                            Loading reservation...
                        </Text>
                    </View>
                </SafeAreaView>
            </RequireAuth>
        );
    }

    if (!reservation) {
        return (
            <RequireAuth role="customer">
                <SafeAreaView style={styles.container} edges={['bottom']}>
                    <AppHeader
                        title="Reservation Details"
                        showBack
                        fallbackRoute="/(customer)/bookings"
                    />
                    <ExceptionalState
                        type="no-results"
                        title="Reservation Unavailable"
                        description={
                            loadError ||
                            'Unable to locate this reservation record. It may have expired or belongs to another account.'
                        }
                        primaryActionLabel="Retry"
                        onPrimaryAction={() => void loadReservation()}
                        secondaryActionLabel="All Bookings"
                        onSecondaryAction={() =>
                            router.push('/(customer)/bookings')
                        }
                    />
                </SafeAreaView>
            </RequireAuth>
        );
    }

    const isPayable = canPayReservation(reservation);
    const hasReviewRecord = Boolean(
        reservation.is_reviewed || reservation.review,
    );
    const isReviewEligible = canSubmitReview(reservation);
    const showReviewSection =
        hasReviewRecord ||
        isReviewEligible ||
        Boolean(reservation.review_eligibility?.reason);
    const formatDateTime = (isoString?: string | null) => {
        if (!isoString) {
            return null;
        }
        const parsed = new Date(isoString);
        return Number.isNaN(parsed.getTime())
            ? isoString
            : parsed.toLocaleString();
    };
    const formatTimer = (secs: number) => {
        const mins = Math.floor(secs / 60);
        const remainder = secs % 60;
        return `${mins.toString().padStart(2, '0')}:${remainder.toString().padStart(2, '0')}`;
    };

    return (
        <RequireAuth role="customer">
            <SafeAreaView style={styles.container} edges={['bottom']}>
                <AppHeader
                    title="Reservation Details"
                    showBack
                    fallbackRoute="/(customer)/bookings"
                />
                <ScrollView
                    contentContainerStyle={[
                        styles.scrollContent,
                        isPayable && { paddingBottom: 140 + insets.bottom },
                    ]}
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            onRefresh={onRefresh}
                            colors={[Colors.deepPlum]}
                            tintColor={Colors.deepPlum}
                        />
                    }
                >
                    {/* Urgent Payment Banner */}
                    {isPayable ? (
                        <View style={styles.urgentHeader}>
                            <Zap
                                size={20}
                                color={Colors.coral}
                                style={{ marginRight: 10 }}
                            />
                            <View style={{ flex: 1 }}>
                                <Text style={styles.urgentTitle}>
                                    Action Required: Pay to Confirm
                                </Text>
                                <Text style={styles.urgentSubtitle}>
                                    Your room inventory is reserved on hold.
                                    Complete payment before the window expires:
                                </Text>
                                {timeLeft !== null ? (
                                    <View style={styles.inlineTimerRow}>
                                        <Clock
                                            size={13}
                                            color={Colors.coral}
                                            style={{ marginRight: 4 }}
                                        />
                                        <Text style={styles.timerCountdown}>
                                            {formatTimer(timeLeft)}
                                        </Text>
                                    </View>
                                ) : null}
                            </View>
                        </View>
                    ) : null}

                    <View style={styles.contentPadding}>
                        {/* Top Info */}
                        <View style={styles.rowBetween}>
                            <Text
                                style={styles.referenceText}
                                testID="booking-reference"
                            >
                                {activeReservationRef}
                            </Text>
                            <ReservationStatusBadge
                                status={
                                    reservation.status === 'confirmed'
                                        ? resolveFulfillmentBadge(reservation)
                                              .key
                                        : reservation.status
                                }
                                label={
                                    reservation.status === 'confirmed'
                                        ? resolveFulfillmentBadge(reservation)
                                              .label
                                        : reservation.status_label
                                }
                            />
                        </View>

                        {reservation.status === 'confirmed' &&
                        (reservation.is_no_show ||
                            reservation.fulfillment?.is_no_show) ? (
                            <View
                                style={{
                                    marginTop: Spacing.sm,
                                    marginBottom: Spacing.sm,
                                    padding: Spacing.md,
                                    borderRadius: BorderRadius.md,
                                    borderWidth: 1,
                                    borderColor: Colors.coral,
                                    backgroundColor: '#FFFBEB',
                                }}
                            >
                                <Text
                                    style={{
                                        fontWeight: '700',
                                        color: '#92400E',
                                        marginBottom: 4,
                                    }}
                                >
                                    {reservation.no_show_confirmed_at ||
                                    reservation.fulfillment
                                        ?.no_show_confirmed_at
                                        ? 'Stay Marked as No-Show (Confirmed)'
                                        : 'No-Show Reported by Host'}
                                </Text>
                                <Text
                                    style={{
                                        fontSize: 13,
                                        color: '#78350F',
                                        marginBottom: 8,
                                    }}
                                >
                                    {reservation.no_show_reason ||
                                        'The host recorded that you did not arrive for this reservation.'}
                                </Text>
                                <Button
                                    title="Dispute No-Show Record"
                                    size="sm"
                                    variant="outline"
                                    onPress={() =>
                                        router.push({
                                            pathname: '/(customer)/support',
                                            params: {
                                                booking_reference:
                                                    activeReservationRef,
                                                category: 'fulfillment_dispute',
                                            },
                                        })
                                    }
                                />
                            </View>
                        ) : null}

                        {(() => {
                            const confirmedMs = reservation.confirmed_at
                                ? new Date(reservation.confirmed_at).getTime()
                                : NaN;
                            const isRecentConfirmation =
                                !Number.isNaN(confirmedMs) &&
                                Date.now() - confirmedMs <= 30 * 60 * 1000;
                            const lifecycleMascot =
                                resolveMobileBookingLifecycleMascot({
                                    status: reservation.status,
                                    fulfillmentStatus:
                                        reservation.fulfillment_status ??
                                        reservation.fulfillment
                                            ?.fulfillment_status,
                                    isCheckedIn: Boolean(
                                        reservation.checked_in_at ||
                                            reservation.is_checked_in,
                                    ),
                                    checkedInAt: reservation.checked_in_at,
                                    isCheckedOut: Boolean(
                                        reservation.checked_out_at ||
                                            reservation.is_checked_out,
                                    ),
                                    checkedOutAt: reservation.checked_out_at,
                                    isNoShow: Boolean(
                                        reservation.is_no_show ||
                                            reservation.fulfillment?.is_no_show,
                                    ),
                                    requiresRefundReview: Boolean(
                                        reservation.requires_refund_review,
                                    ),
                                    justConfirmed: isRecentConfirmation,
                                });

                            if (!lifecycleMascot) {
                                return null;
                            }

                            const bannerTitle =
                                lifecycleMascot === 'stay-completed'
                                    ? 'Stay Completed'
                                    : lifecycleMascot === 'stay-checked-in'
                                      ? 'Checked In'
                                      : lifecycleMascot === 'booking-upcoming'
                                        ? 'Verified Upcoming Stay'
                                        : 'Stay Booking Confirmed';
                            const bannerDesc =
                                lifecycleMascot === 'stay-completed'
                                    ? 'Thank you for completing your stay with MalonStays.'
                                    : lifecycleMascot === 'stay-checked-in'
                                      ? 'You are checked in — enjoy your stay on MalonStays.'
                                      : lifecycleMascot === 'booking-upcoming'
                                        ? 'Your verified reservation is packed and ready for arrival.'
                                        : 'Your payment and room allocation are verified on MalonStays.';

                            return (
                                <View
                                    style={{
                                        marginTop: Spacing.sm,
                                        marginBottom: Spacing.md,
                                        padding: Spacing.md,
                                        borderRadius: BorderRadius.md,
                                        borderWidth: 1,
                                        borderColor: '#A7F3D0',
                                        backgroundColor: '#ECFDF5',
                                        flexDirection: 'row',
                                        alignItems: 'center',
                                        gap: Spacing.md,
                                    }}
                                >
                                    <View style={{ flex: 1 }}>
                                        <Text
                                            style={{
                                                fontSize: 15,
                                                fontWeight: '700',
                                                color: '#065F46',
                                            }}
                                        >
                                            {bannerTitle}
                                        </Text>
                                        <Text
                                            style={{
                                                fontSize: 12,
                                                lineHeight: 18,
                                                color: '#047857',
                                                marginTop: 2,
                                            }}
                                        >
                                            {bannerDesc}
                                        </Text>
                                    </View>
                                    <MascotIllustration
                                        variant={lifecycleMascot}
                                        maxWidth={96}
                                        decorative={false}
                                    />
                                </View>
                            );
                        })()}

                        <Text style={styles.propertyTitle}>
                            {reservation.property_name}
                        </Text>
                        <Text style={styles.roomCategoryText}>
                            Room Category: {reservation.room_type_name}
                        </Text>

                        {/* Stay Timing Policy */}
                        <StayTimingBadge
                            checkIn={reservation.check_in_time || '09:00:00'}
                            checkOut={reservation.check_out_time || '08:00:00'}
                        />

                        {/* Stay Schedule Details */}
                        <View style={styles.section}>
                            <View style={styles.sectionHeaderRow}>
                                <Calendar
                                    size={18}
                                    color={Colors.deepPlum}
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.sectionTitle}>
                                    Stay Schedule
                                </Text>
                            </View>
                            <View style={styles.infoCard}>
                                <View style={styles.infoRow}>
                                    <Text style={styles.infoLabel}>
                                        Check-in Date:
                                    </Text>
                                    <Text style={styles.infoValue}>
                                        {reservation.check_in_date} at 09:00 AM
                                    </Text>
                                </View>
                                <View style={styles.infoRow}>
                                    <Text style={styles.infoLabel}>
                                        Checkout Date:
                                    </Text>
                                    <Text style={styles.infoValue}>
                                        {reservation.check_out_date} at 08:00 AM
                                        {formatExtensionCheckoutNote(
                                            reservation,
                                        )
                                            ? `\n${formatExtensionCheckoutNote(reservation)}`
                                            : ''}
                                    </Text>
                                </View>
                                {reservation.checked_in_at ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Verified Check-In (IST):
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {formatIstDateTime(
                                                reservation.checked_in_at,
                                            )}
                                        </Text>
                                    </View>
                                ) : null}
                                {reservation.early_check_in_requested ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Early Check-In:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.early_check_in_approved ||
                                            reservation.fulfillment
                                                ?.early_check_in_approved
                                                ? 'Approved by host'
                                                : 'Requested (pending host approval)'}
                                        </Text>
                                    </View>
                                ) : null}
                                {reservation.checked_out_at ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Verified Check-Out (IST):
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {formatIstDateTime(
                                                reservation.checked_out_at,
                                            )}
                                        </Text>
                                    </View>
                                ) : null}
                                {reservation.early_departure ||
                                reservation.fulfillment?.early_departure ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Departure Classification:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            Early Checkout
                                            {reservation.departure_reason
                                                ? ` · ${reservation.departure_reason}`
                                                : ''}
                                        </Text>
                                    </View>
                                ) : null}
                                <View style={styles.infoRow}>
                                    <Text style={styles.infoLabel}>
                                        Duration:
                                    </Text>
                                    <Text style={styles.infoValue}>
                                        {reservation.duration_quantity}{' '}
                                        {reservation.duration_type === 'daily'
                                            ? reservation.duration_quantity ===
                                              1
                                                ? 'Day'
                                                : 'Days'
                                            : reservation.duration_type ===
                                                'weekly'
                                              ? reservation.duration_quantity ===
                                                1
                                                  ? 'Week'
                                                  : 'Weeks'
                                              : reservation.duration_type ===
                                                  'monthly'
                                                ? reservation.duration_quantity ===
                                                  1
                                                    ? 'Month'
                                                    : 'Months'
                                                : reservation.duration_type}
                                    </Text>
                                </View>
                                <View style={styles.infoRow}>
                                    <Text style={styles.infoLabel}>
                                        {reservation.quantity_basis ===
                                        'guest_places'
                                            ? 'Guest Places:'
                                            : 'Rooms Booked:'}
                                    </Text>
                                    <Text style={styles.infoValue}>
                                        {reservation.quantity}{' '}
                                        {reservation.quantity_basis ===
                                        'guest_places'
                                            ? 'Guest(s)'
                                            : 'Room(s)'}
                                    </Text>
                                </View>
                                <View style={styles.infoRow}>
                                    <Text style={styles.infoLabel}>
                                        Guest Gender:
                                    </Text>
                                    <Text style={styles.infoValue}>
                                        {reservation.guest_gender
                                            ? reservation.guest_gender
                                                  .charAt(0)
                                                  .toUpperCase() +
                                              reservation.guest_gender.slice(1)
                                            : 'Any'}
                                    </Text>
                                </View>
                                {reservation.guest_composition_label ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Guest Composition:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {
                                                reservation.guest_composition_label
                                            }
                                        </Text>
                                    </View>
                                ) : null}
                            </View>
                        </View>

                        {/* Food Inclusions */}
                        <View style={styles.section}>
                            <View style={styles.sectionHeaderRow}>
                                <UtensilsCrossed
                                    size={18}
                                    color={Colors.deepPlum}
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.sectionTitle}>
                                    Meal Inclusions
                                </Text>
                            </View>
                            <View style={styles.mealBadgesContainer}>
                                <MealBadge
                                    meal="breakfast"
                                    included={
                                        reservation.food_inclusions
                                            ?.breakfast ?? false
                                    }
                                    timing={
                                        reservation.food_inclusions
                                            ?.breakfast_timing
                                    }
                                />
                                <MealBadge
                                    meal="lunch"
                                    included={
                                        reservation.food_inclusions?.lunch ??
                                        false
                                    }
                                    timing={
                                        reservation.food_inclusions
                                            ?.lunch_timing
                                    }
                                />
                                <MealBadge
                                    meal="dinner"
                                    included={
                                        reservation.food_inclusions?.dinner ??
                                        false
                                    }
                                    timing={
                                        reservation.food_inclusions
                                            ?.dinner_timing
                                    }
                                />
                            </View>
                        </View>

                        {/* Price Breakdown */}
                        <View style={styles.section}>
                            <View style={styles.sectionHeaderRow}>
                                <Receipt
                                    size={18}
                                    color={Colors.deepPlum}
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.sectionTitle}>
                                    Price Breakdown
                                </Text>
                            </View>
                            <View style={styles.infoCard}>
                                <View style={styles.infoRow}>
                                    <Text style={styles.infoLabel}>
                                        Accommodation Charge:
                                    </Text>
                                    <Text style={styles.infoValue}>
                                        ₹
                                        {(
                                            (reservation.original_amount_paise ??
                                                reservation.total_amount_paise) /
                                            100
                                        ).toLocaleString('en-IN')}
                                    </Text>
                                </View>
                                {(reservation.tax_amount_paise ?? 0) > 0 ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            GST / Taxes:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            ₹
                                            {(
                                                (reservation.tax_amount_paise ??
                                                    0) / 100
                                            ).toLocaleString('en-IN')}
                                        </Text>
                                    </View>
                                ) : null}
                                {(reservation.deposit_amount_paise ?? 0) > 0 ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Refundable Security Deposit:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            ₹
                                            {(
                                                (reservation.deposit_amount_paise ??
                                                    0) / 100
                                            ).toLocaleString('en-IN')}
                                        </Text>
                                    </View>
                                ) : null}
                                {(reservation.coupon_discount_paise ?? 0) >
                                0 ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.discountLabel}>
                                            Coupon Discount
                                            {reservation.coupon_code
                                                ? ` (${reservation.coupon_code})`
                                                : ''}
                                            :
                                        </Text>
                                        <Text style={styles.discountValue}>
                                            -₹
                                            {(
                                                (reservation.coupon_discount_paise ??
                                                    0) / 100
                                            ).toLocaleString('en-IN')}
                                        </Text>
                                    </View>
                                ) : null}
                                {(reservation.points_discount_paise ?? 0) >
                                0 ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.discountLabel}>
                                            Points Redeemed
                                            {reservation.points_redeemed
                                                ? ` (${reservation.points_redeemed} pts)`
                                                : ''}
                                            :
                                        </Text>
                                        <Text style={styles.discountValue}>
                                            -₹
                                            {(
                                                (reservation.points_discount_paise ??
                                                    0) / 100
                                            ).toLocaleString('en-IN')}
                                        </Text>
                                    </View>
                                ) : null}
                                {(reservation.confirmed_extensions_count ?? 0) >
                                0 ? (
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Stay Extensions (
                                            {
                                                reservation.confirmed_extensions_count
                                            }
                                            ):
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            ₹
                                            {(
                                                (reservation.extended_total_amount_paise ??
                                                    0) / 100
                                            ).toLocaleString('en-IN')}
                                        </Text>
                                    </View>
                                ) : null}
                                <View style={[styles.infoRow, styles.totalRow]}>
                                    <Text style={styles.totalLabel}>
                                        {isReservationExtended(reservation)
                                            ? 'Combined Total Paid:'
                                            : 'Total Payable:'}
                                    </Text>
                                    <Text style={styles.totalValue}>
                                        ₹
                                        {(
                                            (reservation.combined_total_amount_paise ??
                                                reservation.total_amount_paise) /
                                            100
                                        ).toLocaleString('en-IN')}
                                    </Text>
                                </View>
                            </View>
                        </View>

                        {/* Authoritative Payment Status */}
                        {reservation.payment_status_label ||
                        reservation.payment_summary ||
                        reservation.requires_refund_review ? (
                            <View style={styles.section}>
                                <View style={styles.sectionHeaderRow}>
                                    <Receipt
                                        size={18}
                                        color={Colors.deepPlum}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Payment Status
                                    </Text>
                                </View>
                                <View style={styles.infoCard}>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Status:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.payment_status_label ||
                                                reservation.payment_summary
                                                    ?.status_label ||
                                                reservation.payment_status ||
                                                'Pending'}
                                        </Text>
                                    </View>
                                    {reservation.payment_summary
                                        ?.gateway_payment_id ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Payment Ref:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                {
                                                    reservation.payment_summary
                                                        .gateway_payment_id
                                                }
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.payment_summary
                                        ?.captured_at ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Captured At:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                {formatDateTime(
                                                    reservation.payment_summary
                                                        .captured_at,
                                                )}
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.payment_summary
                                        ?.refunded_amount_minor ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Refunded Amount:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                ₹
                                                {(
                                                    reservation.payment_summary
                                                        .refunded_amount_minor /
                                                    100
                                                ).toLocaleString('en-IN')}
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.payment_summary
                                        ?.failure_reason ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Gateway Note:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                {
                                                    reservation.payment_summary
                                                        .failure_reason
                                                }
                                            </Text>
                                        </View>
                                    ) : null}
                                </View>
                            </View>
                        ) : null}

                        {/* Cancellation & Refund Tracking */}
                        {shouldShowRefundSection(reservation) ? (
                            <View style={styles.section}>
                                <View style={styles.sectionHeaderRow}>
                                    <RotateCcw
                                        size={18}
                                        color={Colors.coral}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Cancellation & Refund Tracking
                                    </Text>
                                </View>
                                <View style={styles.refundCard}>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Booking Status:
                                        </Text>
                                        <ReservationStatusBadge
                                            status={reservation.status}
                                            label={reservation.status_label}
                                        />
                                    </View>
                                    {reservation.cancelled_at ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Cancelled On:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                {new Date(
                                                    reservation.cancelled_at,
                                                ).toLocaleDateString()}
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.expired_at ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Expired On:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                {new Date(
                                                    reservation.expired_at,
                                                ).toLocaleString()}
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.cancellation_reason ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Reason:
                                            </Text>
                                            <Text style={styles.infoValue}>
                                                {
                                                    reservation.cancellation_reason
                                                }
                                            </Text>
                                        </View>
                                    ) : null}

                                    <View style={styles.refundDivider} />

                                    {(reservation.refunds?.length ?? 0) > 0 ? (
                                        reservation.refunds?.map(
                                            (refItem: any) => (
                                                <View
                                                    key={refItem.id}
                                                    style={styles.refundItemBox}
                                                >
                                                    <View
                                                        style={
                                                            styles.rowBetween
                                                        }
                                                    >
                                                        <Text
                                                            style={
                                                                styles.refundAmountText
                                                            }
                                                        >
                                                            ₹
                                                            {(
                                                                refItem.amount_minor /
                                                                100
                                                            ).toLocaleString(
                                                                'en-IN',
                                                            )}
                                                        </Text>
                                                        <Badge
                                                            label={(
                                                                refItem.status_label ||
                                                                refItem.status
                                                            ).toUpperCase()}
                                                            variant={
                                                                refItem.status ===
                                                                'processed'
                                                                    ? 'accent'
                                                                    : 'neutral'
                                                            }
                                                        />
                                                    </View>
                                                    {refItem.utr ? (
                                                        <Text
                                                            style={
                                                                styles.refundUtrText
                                                            }
                                                        >
                                                            Bank UTR / Ref:{' '}
                                                            {refItem.utr}
                                                        </Text>
                                                    ) : null}
                                                    <Text
                                                        style={
                                                            styles.refundDateText
                                                        }
                                                    >
                                                        Updated:{' '}
                                                        {refItem.gateway_processed_at
                                                            ? new Date(
                                                                  refItem.gateway_processed_at,
                                                              ).toLocaleString()
                                                            : new Date(
                                                                  refItem.created_at,
                                                              ).toLocaleString()}
                                                    </Text>
                                                </View>
                                            ),
                                        )
                                    ) : (
                                        <View style={styles.refundNoticeBox}>
                                            <Text
                                                style={styles.refundNoticeText}
                                            >
                                                {resolveRefundNotice(
                                                    reservation,
                                                )}
                                            </Text>
                                        </View>
                                    )}
                                    {(reservation.refunds?.length ?? 0) > 0 &&
                                    reservation.requires_refund_review ? (
                                        <View
                                            style={[
                                                styles.refundNoticeBox,
                                                { marginTop: Spacing.xs },
                                            ]}
                                        >
                                            <Text
                                                style={styles.refundNoticeText}
                                            >
                                                {resolveRefundNotice(
                                                    reservation,
                                                )}
                                            </Text>
                                        </View>
                                    ) : null}
                                </View>
                            </View>
                        ) : null}

                        {/* Instant Stay Extension & History Section */}
                        {canExtendReservation(reservation) ||
                        (reservation.extensions?.length ?? 0) > 0 ? (
                            <View style={styles.section}>
                                <View style={styles.sectionHeaderRow}>
                                    <CalendarPlus
                                        size={18}
                                        color={Colors.coral}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Extend Stay Instantly
                                    </Text>
                                </View>

                                {getReconciliationExtensions(reservation).map(
                                    (recExt) => (
                                        <View
                                            key={recExt.extension_reference}
                                            style={[
                                                styles.infoCard,
                                                {
                                                    borderColor: '#F59E0B',
                                                    backgroundColor: '#FFFBEB',
                                                    marginBottom: Spacing.sm,
                                                },
                                            ]}
                                        >
                                            <Text
                                                style={{
                                                    fontWeight: '700',
                                                    color: '#92400E',
                                                    marginBottom: 4,
                                                }}
                                            >
                                                Extension Under Review (
                                                {recExt.extension_reference})
                                            </Text>
                                            <Text style={styles.bodySmall}>
                                                {recExt.reconciliation_reason ||
                                                    'Your extension payment is under MalonStays operations reconciliation. Your original stay remains protected.'}
                                            </Text>
                                        </View>
                                    ),
                                )}

                                {getActivePendingExtension(reservation) ? (
                                    (() => {
                                        const pending =
                                            getActivePendingExtension(
                                                reservation,
                                            )!;
                                        return (
                                            <View
                                                style={[
                                                    styles.infoCard,
                                                    {
                                                        borderColor:
                                                            Colors.coral,
                                                        marginBottom:
                                                            Spacing.sm,
                                                    },
                                                ]}
                                            >
                                                <Text style={styles.infoValue}>
                                                    Pending Extension:{' '}
                                                    {
                                                        pending.extension_reference
                                                    }{' '}
                                                    ({pending.duration_label})
                                                </Text>
                                                <Text style={styles.bodySmall}>
                                                    Checkout:{' '}
                                                    {pending.new_checkout_date}{' '}
                                                    at 08:00 IST · ₹
                                                    {(
                                                        pending.total_amount_paise /
                                                        100
                                                    ).toLocaleString('en-IN')}
                                                </Text>
                                                <View
                                                    style={{
                                                        flexDirection: 'row',
                                                        gap: Spacing.sm,
                                                        marginTop: Spacing.sm,
                                                    }}
                                                >
                                                    <Button
                                                        testID="mobile-complete-extension-pay-btn"
                                                        title="Pay Extension"
                                                        size="sm"
                                                        loading={extendingStay}
                                                        onPress={() =>
                                                            void payForExtensionReference(
                                                                pending.extension_reference,
                                                            )
                                                        }
                                                        style={{ flex: 1 }}
                                                    />
                                                    <Button
                                                        testID="mobile-cancel-extension-btn"
                                                        title="Cancel Hold"
                                                        variant="outline"
                                                        size="sm"
                                                        loading={
                                                            cancellingExtension
                                                        }
                                                        onPress={() =>
                                                            void handleCancelPendingExtension(
                                                                pending.extension_reference,
                                                            )
                                                        }
                                                        style={{ flex: 1 }}
                                                    />
                                                </View>
                                            </View>
                                        );
                                    })()
                                ) : canExtendReservation(reservation) ? (
                                    <View style={styles.infoCard}>
                                        <Text style={styles.bodySmall}>
                                            Need extra days, weeks, or a month?
                                            Extend with instant confirmation
                                            upon payment and keep your same
                                            accommodation — no partner approval
                                            required.
                                        </Text>
                                        <Button
                                            testID="mobile-extend-stay-btn"
                                            title="Extend Stay"
                                            size="sm"
                                            style={{ marginTop: Spacing.sm }}
                                            onPress={handleOpenExtensionModal}
                                        />
                                    </View>
                                ) : null}

                                {(reservation.extensions ?? []).some(
                                    (e) => e.is_confirmed,
                                ) ? (
                                    <View
                                        style={[
                                            styles.infoCard,
                                            { marginTop: Spacing.sm },
                                        ]}
                                    >
                                        <Text
                                            style={{
                                                fontWeight: '700',
                                                color: Colors.deepPlum,
                                                marginBottom: 6,
                                            }}
                                        >
                                            Confirmed Extensions
                                        </Text>
                                        {(reservation.extensions ?? [])
                                            .filter((e) => e.is_confirmed)
                                            .map((ext) => (
                                                <View
                                                    key={
                                                        ext.extension_reference
                                                    }
                                                    style={{
                                                        paddingVertical: 6,
                                                        borderTopWidth: 1,
                                                        borderTopColor:
                                                            Colors.gray200,
                                                    }}
                                                >
                                                    <Text
                                                        style={styles.infoValue}
                                                    >
                                                        {
                                                            ext.extension_reference
                                                        }{' '}
                                                        · {ext.duration_label}
                                                    </Text>
                                                    <Text
                                                        style={styles.bodySmall}
                                                    >
                                                        {
                                                            ext.previous_checkout_date
                                                        }{' '}
                                                        →{' '}
                                                        {ext.new_checkout_date}{' '}
                                                        (08:00 IST) · ₹
                                                        {(
                                                            ext.total_amount_paise /
                                                            100
                                                        ).toLocaleString(
                                                            'en-IN',
                                                        )}
                                                    </Text>
                                                </View>
                                            ))}
                                    </View>
                                ) : null}
                            </View>
                        ) : null}

                        {/* Customer Protection Grievance Option */}
                        <View style={styles.section}>
                            <View style={styles.sectionHeaderRow}>
                                <ShieldCheck
                                    size={18}
                                    color={Colors.deepPlum}
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.sectionTitle}>
                                    Customer Protection & Support
                                </Text>
                            </View>
                            <Text style={styles.bodySmall}>
                                Protected by MalonStays Customer Protection
                                Guarantee. If food inclusions or room conditions
                                differ from what was promised, report
                                immediately.
                            </Text>
                            <Button
                                title="Report an Issue / Request Relocation"
                                variant="outline"
                                size="sm"
                                style={{ marginTop: Spacing.sm }}
                                onPress={() =>
                                    router.push({
                                        pathname: '/(customer)/support',
                                        params: {
                                            booking_reference:
                                                reservation.reference ??
                                                reservation.booking_reference,
                                        },
                                    })
                                }
                            />
                        </View>

                        {/* Customer Review Section */}
                        {showReviewSection ? (
                            <View style={styles.section}>
                                <View style={styles.sectionHeaderRow}>
                                    <Star
                                        size={18}
                                        color={Colors.coral}
                                        fill={Colors.coral}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Guest Review & Ratings
                                    </Text>
                                </View>

                                {hasReviewRecord ? (
                                    <View style={styles.reviewedCard}>
                                        <View style={styles.reviewedHeader}>
                                            <View style={styles.verifiedBadge}>
                                                <CheckCircle
                                                    size={13}
                                                    color="#059669"
                                                    style={{ marginRight: 4 }}
                                                />
                                                <Text
                                                    style={
                                                        styles.verifiedBadgeText
                                                    }
                                                >
                                                    {reservation.review
                                                        ?.status_label ||
                                                        'Verified Review'}
                                                </Text>
                                            </View>
                                            <View style={styles.ratingBadge}>
                                                <Star
                                                    size={13}
                                                    color="#F59E0B"
                                                    fill="#F59E0B"
                                                    style={{ marginRight: 3 }}
                                                />
                                                <Text
                                                    style={
                                                        styles.ratingBadgeText
                                                    }
                                                >
                                                    {(
                                                        reservation.review
                                                            ?.overall_rating ||
                                                        reservation.review
                                                            ?.rating ||
                                                        5
                                                    ).toFixed(1)}{' '}
                                                    / 5
                                                </Text>
                                            </View>
                                        </View>
                                        {reservation.review?.title ? (
                                            <Text style={styles.reviewedTitle}>
                                                {reservation.review.title}
                                            </Text>
                                        ) : null}
                                        {reservation.review?.content ? (
                                            <Text
                                                style={styles.reviewedContent}
                                            >
                                                &ldquo;
                                                {reservation.review.content}
                                                &rdquo;
                                            </Text>
                                        ) : null}
                                        <Text style={styles.reviewedDate}>
                                            Submitted{' '}
                                            {reservation.review?.submitted_at
                                                ? formatDateTime(
                                                      reservation.review
                                                          .submitted_at,
                                                  )
                                                : reservation.review
                                                      ?.created_at ||
                                                  'for this stay'}
                                        </Text>
                                    </View>
                                ) : isReviewEligible ? (
                                    <View style={styles.reviewPromptCard}>
                                        <Text style={styles.reviewPromptTitle}>
                                            How was your stay?
                                        </Text>
                                        <Text style={styles.reviewPromptDesc}>
                                            Rate room cleanliness, food quality,
                                            host communication, and value for
                                            money to help the community.
                                        </Text>
                                        <Button
                                            title="Rate & Review Your Stay"
                                            variant="primary"
                                            size="sm"
                                            onPress={() => {
                                                setReviewError('');
                                                setShowReviewModal(true);
                                            }}
                                            style={{ marginTop: Spacing.sm }}
                                        />
                                    </View>
                                ) : (
                                    <View style={styles.refundNoticeBox}>
                                        <Text style={styles.refundNoticeText}>
                                            {reservation.review_eligibility
                                                ?.reason ||
                                                'Verified Booking reviews open after scheduled checkout for confirmed paid stays.'}
                                        </Text>
                                    </View>
                                )}
                            </View>
                        ) : null}

                        {/* Cancellation Option */}
                        {canCancelReservation(reservation) ? (
                            <View style={styles.section}>
                                <Button
                                    testID="booking-cancel-btn"
                                    title="Cancel Reservation"
                                    variant="outline"
                                    size="sm"
                                    loading={cancelling}
                                    onPress={handleCancelBooking}
                                />
                            </View>
                        ) : null}
                    </View>
                </ScrollView>

                {/* Floating Bottom Action for Payable State */}
                {isPayable ? (
                    <View
                        style={[
                            styles.bottomBar,
                            {
                                paddingBottom: Math.max(
                                    insets.bottom,
                                    Spacing.md,
                                ),
                            },
                        ]}
                    >
                        <View style={styles.bottomPriceBox}>
                            <Text style={styles.bottomLabel} numberOfLines={1}>
                                Amount Due
                            </Text>
                            <Text
                                style={styles.bottomPrice}
                                numberOfLines={1}
                                adjustsFontSizeToFit
                            >
                                ₹
                                {(
                                    reservation.total_amount_paise / 100
                                ).toLocaleString('en-IN')}
                            </Text>
                        </View>
                        <View style={styles.bottomActionsRow}>
                            <TouchableOpacity
                                style={styles.checkStatusBtn}
                                onPress={() =>
                                    void handleCheckPaymentStatus({
                                        silent: false,
                                    })
                                }
                                disabled={checkingStatus || paying}
                                accessibilityRole="button"
                                accessibilityLabel="Check payment status"
                            >
                                {checkingStatus ? (
                                    <ActivityIndicator
                                        size="small"
                                        color={Colors.deepPlum}
                                    />
                                ) : (
                                    <>
                                        <RefreshCw
                                            size={14}
                                            color={Colors.deepPlum}
                                        />
                                        <Text style={styles.checkStatusBtnText}>
                                            Status
                                        </Text>
                                    </>
                                )}
                            </TouchableOpacity>
                            <Button
                                testID="booking-pay-btn"
                                title="Pay with Cashfree"
                                size="sm"
                                loading={paying}
                                onPress={handlePayWithCashfree}
                                style={{ paddingHorizontal: Spacing.md }}
                            />
                        </View>
                    </View>
                ) : null}

                {/* Stay Extension Modal */}
                <Modal
                    visible={showExtensionModal}
                    transparent
                    animationType="slide"
                    onRequestClose={() => setShowExtensionModal(false)}
                >
                    <View style={styles.modalOverlay}>
                        <View
                            style={[
                                styles.reviewModalContent,
                                {
                                    paddingBottom: Math.max(
                                        insets.bottom,
                                        Spacing.lg,
                                    ),
                                },
                            ]}
                        >
                            <View style={styles.modalHeader}>
                                <View style={{ flex: 1 }}>
                                    <Text style={styles.modalTitle}>
                                        Extend Stay Instantly
                                    </Text>
                                    <Text style={styles.bodySmall}>
                                        Checkout:{' '}
                                        {extOptions?.current_effective_checkout_date ??
                                            reservation.check_out_date}{' '}
                                        (08:00 IST)
                                    </Text>
                                </View>
                                <TouchableOpacity
                                    onPress={() => setShowExtensionModal(false)}
                                    accessibilityRole="button"
                                    accessibilityLabel="Close extension modal"
                                >
                                    <X size={20} color={Colors.gray600} />
                                </TouchableOpacity>
                            </View>

                            {loadingExtOptions ? (
                                <ActivityIndicator
                                    size="large"
                                    color={Colors.coral}
                                    style={{ marginVertical: Spacing.lg }}
                                />
                            ) : extOptions?.eligible === false &&
                              extOptions.reason ? (
                                <View style={styles.infoCard}>
                                    <Text style={styles.bodySmall}>
                                        {extOptions.reason}
                                    </Text>
                                </View>
                            ) : (
                                <View style={{ gap: Spacing.sm }}>
                                    {(extOptions?.packages ?? []).map((pkg) => {
                                        const selected =
                                            selectedExtPackage ===
                                            pkg.duration_type;
                                        return (
                                            <TouchableOpacity
                                                key={pkg.duration_type}
                                                disabled={!pkg.available}
                                                onPress={() =>
                                                    setSelectedExtPackage(
                                                        pkg.duration_type,
                                                    )
                                                }
                                                style={{
                                                    padding: Spacing.md,
                                                    borderRadius:
                                                        BorderRadius.md,
                                                    borderWidth: 1.5,
                                                    borderColor: !pkg.available
                                                        ? Colors.gray200
                                                        : selected
                                                          ? Colors.coral
                                                          : Colors.gray200,
                                                    backgroundColor: selected
                                                        ? Colors.sand
                                                        : Colors.white,
                                                    opacity: pkg.available
                                                        ? 1
                                                        : 0.6,
                                                }}
                                            >
                                                <View style={styles.rowBetween}>
                                                    <Text
                                                        style={{
                                                            fontWeight: '700',
                                                            color: Colors.deepPlum,
                                                        }}
                                                    >
                                                        {pkg.duration_label}
                                                    </Text>
                                                    <Text
                                                        style={{
                                                            fontWeight: '700',
                                                            color: Colors.deepPlum,
                                                        }}
                                                    >
                                                        {pkg.total_amount_paise !==
                                                        null
                                                            ? `₹${(pkg.total_amount_paise / 100).toLocaleString('en-IN')}`
                                                            : 'Unavailable'}
                                                    </Text>
                                                </View>
                                                <Text style={styles.bodySmall}>
                                                    {pkg.available &&
                                                    pkg.new_checkout_date
                                                        ? `New Checkout: ${pkg.new_checkout_date} (08:00 IST)`
                                                        : pkg.unavailable_reason ||
                                                          'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.'}
                                                </Text>
                                            </TouchableOpacity>
                                        );
                                    })}

                                    {(() => {
                                        const activePkg =
                                            extOptions?.packages.find(
                                                (p) =>
                                                    p.duration_type ===
                                                    selectedExtPackage,
                                            ) ?? extOptions?.packages[0];
                                        if (!activePkg) {
                                            return null;
                                        }
                                        return (
                                            <Button
                                                testID="mobile-confirm-extend-pay-btn"
                                                title={
                                                    activePkg.available &&
                                                    activePkg.total_amount_paise !==
                                                        null
                                                        ? `Pay ₹${(activePkg.total_amount_paise / 100).toLocaleString('en-IN')} & Extend`
                                                        : 'Selected Period Unavailable'
                                                }
                                                disabled={
                                                    !activePkg.available ||
                                                    extendingStay
                                                }
                                                loading={extendingStay}
                                                onPress={() =>
                                                    void handleCreateAndPayExtension(
                                                        activePkg,
                                                    )
                                                }
                                                style={{
                                                    marginTop: Spacing.xs,
                                                }}
                                            />
                                        );
                                    })()}
                                </View>
                            )}
                        </View>
                    </View>
                </Modal>

                {/* Review Submission Modal */}
                <Modal
                    visible={showReviewModal}
                    transparent
                    animationType="slide"
                    onRequestClose={() => setShowReviewModal(false)}
                >
                    <KeyboardAvoidingView
                        behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
                        style={styles.modalOverlay}
                    >
                        <View
                            style={[
                                styles.reviewModalContent,
                                {
                                    paddingBottom: Math.max(
                                        insets.bottom,
                                        Spacing.lg,
                                    ),
                                },
                            ]}
                        >
                            <View style={styles.modalHeader}>
                                <View style={{ flex: 1 }}>
                                    <Text style={styles.modalTitle}>
                                        Rate Your Stay
                                    </Text>
                                    <Text
                                        style={styles.modalSubtitle}
                                        numberOfLines={1}
                                    >
                                        {reservation.property_name}
                                    </Text>
                                </View>
                                <TouchableOpacity
                                    onPress={() => setShowReviewModal(false)}
                                    style={styles.modalCloseBtn}
                                    accessibilityRole="button"
                                    accessibilityLabel="Close review modal"
                                >
                                    <X size={20} color={Colors.gray600} />
                                </TouchableOpacity>
                            </View>

                            <ScrollView
                                showsVerticalScrollIndicator={false}
                                contentContainerStyle={{
                                    paddingBottom: Spacing.md,
                                }}
                            >
                                {reviewError ? (
                                    <View style={styles.reviewErrorBox}>
                                        <Text style={styles.reviewErrorText}>
                                            {reviewError}
                                        </Text>
                                    </View>
                                ) : null}

                                {/* Overall Rating */}
                                <View style={styles.ratingCategoryBlock}>
                                    <Text style={styles.ratingCategoryTitle}>
                                        Overall Experience *
                                    </Text>
                                    {renderStarSelector(
                                        overallRating,
                                        setOverallRating,
                                        28,
                                    )}
                                </View>

                                {/* Subcategories */}
                                <View style={styles.subRatingsGrid}>
                                    <View style={styles.subRatingRow}>
                                        <Text style={styles.subRatingLabel}>
                                            Cleanliness
                                        </Text>
                                        {renderStarSelector(
                                            cleanlinessRating,
                                            setCleanlinessRating,
                                            20,
                                        )}
                                    </View>
                                    <View style={styles.subRatingRow}>
                                        <Text style={styles.subRatingLabel}>
                                            Food & Dining
                                        </Text>
                                        {renderStarSelector(
                                            foodRating,
                                            setFoodRating,
                                            20,
                                        )}
                                    </View>
                                    <View style={styles.subRatingRow}>
                                        <Text style={styles.subRatingLabel}>
                                            Host Communication
                                        </Text>
                                        {renderStarSelector(
                                            communicationRating,
                                            setCommunicationRating,
                                            20,
                                        )}
                                    </View>
                                    <View style={styles.subRatingRow}>
                                        <Text style={styles.subRatingLabel}>
                                            Value for Money
                                        </Text>
                                        {renderStarSelector(
                                            valueRating,
                                            setValueRating,
                                            20,
                                        )}
                                    </View>
                                </View>

                                {/* Title */}
                                <Input
                                    label="Review Headline (Optional)"
                                    placeholder="e.g. Delicious meals & clean room"
                                    value={reviewTitle}
                                    onChangeText={setReviewTitle}
                                />

                                {/* Content */}
                                <Input
                                    label="Written Feedback (Min 10 characters)"
                                    placeholder="Describe your stay, food quality, and amenities..."
                                    multiline
                                    numberOfLines={3}
                                    style={{
                                        minHeight: 70,
                                        textAlignVertical: 'top',
                                    }}
                                    value={reviewContent}
                                    onChangeText={setReviewContent}
                                />

                                <Button
                                    title="Submit Verified Review"
                                    variant="primary"
                                    size="md"
                                    loading={submittingReview}
                                    onPress={handleSubmitReview}
                                    style={{ marginTop: Spacing.sm }}
                                />
                            </ScrollView>
                        </View>
                    </KeyboardAvoidingView>
                </Modal>
            </SafeAreaView>
        </RequireAuth>
    );
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
        backgroundColor: Colors.white,
    },
    scrollContent: {
        paddingBottom: 120,
    },
    urgentHeader: {
        backgroundColor: '#FFF1F2',
        padding: Spacing.md,
        flexDirection: 'row',
        alignItems: 'center',
        borderBottomWidth: 1,
        borderBottomColor: '#FFE4E6',
    },
    urgentIcon: {
        fontSize: 28,
        marginRight: Spacing.sm,
    },
    urgentTitle: {
        ...Typography.labelMedium,
        color: Colors.coralDark,
        fontWeight: '700',
    },
    urgentSubtitle: {
        ...Typography.bodySmall,
        color: Colors.gray700,
        marginTop: 2,
    },
    timerCountdown: {
        ...Typography.titleSmall,
        color: Colors.coralDark,
        fontWeight: '800',
    },
    inlineTimerRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginTop: 4,
    },
    contentPadding: {
        padding: Spacing.lg,
    },
    rowBetween: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    referenceText: {
        ...Typography.bodySmall,
        color: Colors.gray400,
        fontWeight: '700',
    },
    propertyTitle: {
        ...Typography.titleMedium,
        color: Colors.deepPlum,
        marginTop: Spacing.sm,
    },
    roomCategoryText: {
        ...Typography.bodyMedium,
        color: Colors.gray600,
        marginTop: 2,
    },
    section: {
        marginTop: Spacing.lg,
        paddingTop: Spacing.md,
        borderTopWidth: 1,
        borderTopColor: Colors.gray100,
    },
    sectionHeaderRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginBottom: Spacing.sm,
    },
    sectionTitle: {
        ...Typography.titleSmall,
        color: Colors.deepPlum,
    },
    bodySmall: {
        ...Typography.bodySmall,
        color: Colors.gray600,
        lineHeight: 18,
    },
    infoCard: {
        backgroundColor: Colors.warmOffWhite,
        borderRadius: 10,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: Colors.gray200,
        gap: 8,
    },
    infoRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
    },
    infoLabel: {
        ...Typography.bodySmall,
        color: Colors.gray500,
    },
    infoValue: {
        ...Typography.bodySmall,
        color: Colors.deepPlum,
        fontWeight: '600',
    },
    totalRow: {
        borderTopWidth: 1,
        borderTopColor: Colors.gray200,
        paddingTop: 8,
        marginTop: 4,
    },
    totalLabel: {
        ...Typography.labelMedium,
        color: Colors.deepPlum,
        fontWeight: '700',
    },
    totalValue: {
        ...Typography.titleSmall,
        color: Colors.coralDark,
        fontWeight: '800',
    },
    discountLabel: {
        ...Typography.bodySmall,
        color: '#065F46',
        fontWeight: '600',
    },
    discountValue: {
        ...Typography.bodySmall,
        color: '#065F46',
        fontWeight: '700',
    },
    mealBadgesContainer: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: Spacing.sm,
    },
    bottomBar: {
        position: 'absolute',
        bottom: 0,
        left: 0,
        right: 0,
        backgroundColor: Colors.white,
        borderTopWidth: 1,
        borderTopColor: Colors.gray200,
        paddingHorizontal: Spacing.md,
        paddingTop: Spacing.md,
        paddingBottom: Spacing.md,
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        shadowColor: '#000',
        shadowOffset: { width: 0, height: -2 },
        shadowOpacity: 0.1,
        shadowRadius: 4,
        elevation: 8,
    },
    bottomPriceBox: {
        flexShrink: 0,
        minWidth: 88,
        marginRight: Spacing.sm,
    },
    bottomActionsRow: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: Spacing.xs + 2,
        flexShrink: 1,
    },
    checkStatusBtn: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 4,
        minHeight: 40,
        paddingHorizontal: Spacing.sm + 2,
        borderRadius: BorderRadius.md,
        borderWidth: 1,
        borderColor: Colors.deepPlum,
        backgroundColor: Colors.white,
    },
    checkStatusBtnText: {
        ...Typography.labelSmall,
        color: Colors.deepPlum,
        fontWeight: '700',
    },
    bottomLabel: {
        ...Typography.bodySmall,
        color: Colors.gray500,
    },
    bottomPrice: {
        ...Typography.titleSmall,
        color: Colors.coralDark,
        fontWeight: '800',
    },
    modalCloseBtn: {
        minWidth: 44,
        minHeight: 44,
        alignItems: 'center',
        justifyContent: 'center',
    },
    center: {
        flex: 1,
        justifyContent: 'center',
        alignItems: 'center',
        padding: Spacing.xl,
        backgroundColor: Colors.white,
    },
    loadingText: {
        ...Typography.bodyMedium,
        color: Colors.gray600,
        marginTop: Spacing.md,
    },
    errorText: {
        ...Typography.bodyMedium,
        color: Colors.coralDark,
        textAlign: 'center',
    },
    starRow: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
    },
    reviewedCard: {
        backgroundColor: Colors.warmOffWhite,
        borderRadius: 10,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    reviewedHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.xs,
    },
    verifiedBadge: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#ECFDF5',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 3,
        borderRadius: 6,
    },
    verifiedBadgeText: {
        fontSize: 11,
        fontWeight: '700',
        color: '#059669',
    },
    ratingBadge: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#FEF3C7',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 3,
        borderRadius: 6,
    },
    ratingBadgeText: {
        fontSize: 12,
        fontWeight: '800',
        color: '#D97706',
    },
    reviewedTitle: {
        ...Typography.labelMedium,
        color: Colors.deepPlum,
        fontWeight: '700',
        marginTop: 4,
    },
    reviewedContent: {
        ...Typography.bodySmall,
        color: Colors.gray700,
        fontStyle: 'italic',
        marginTop: 4,
        lineHeight: 18,
    },
    reviewedDate: {
        fontSize: 11,
        color: Colors.gray400,
        marginTop: 6,
    },
    reviewPromptCard: {
        backgroundColor: '#FFF7ED',
        borderRadius: 10,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: '#FFEDD5',
    },
    reviewPromptTitle: {
        ...Typography.labelMedium,
        color: Colors.deepPlum,
        fontWeight: '700',
    },
    reviewPromptDesc: {
        ...Typography.bodySmall,
        color: Colors.gray600,
        marginTop: 2,
        lineHeight: 18,
    },
    modalOverlay: {
        flex: 1,
        backgroundColor: 'rgba(0, 0, 0, 0.5)',
        justifyContent: 'flex-end',
    },
    reviewModalContent: {
        backgroundColor: Colors.white,
        borderTopLeftRadius: BorderRadius.xl,
        borderTopRightRadius: BorderRadius.xl,
        padding: Spacing.lg,
        maxHeight: '90%',
    },
    modalHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'flex-start',
        marginBottom: Spacing.md,
        paddingBottom: Spacing.sm,
        borderBottomWidth: 1,
        borderBottomColor: Colors.gray100,
    },
    modalTitle: {
        ...Typography.titleMedium,
        color: Colors.deepPlum,
        fontWeight: '800',
    },
    modalSubtitle: {
        ...Typography.bodySmall,
        color: Colors.gray500,
        marginTop: 2,
    },
    reviewErrorBox: {
        backgroundColor: '#FFF1F2',
        padding: Spacing.sm,
        borderRadius: 8,
        borderWidth: 1,
        borderColor: '#FFE4E6',
        marginBottom: Spacing.sm,
    },
    reviewErrorText: {
        fontSize: 12,
        color: '#E11D48',
        fontWeight: '600',
    },
    ratingCategoryBlock: {
        alignItems: 'center',
        paddingVertical: Spacing.sm,
        marginBottom: Spacing.sm,
        backgroundColor: Colors.warmOffWhite,
        borderRadius: 8,
    },
    ratingCategoryTitle: {
        fontSize: 13,
        fontWeight: '700',
        color: Colors.deepPlum,
        marginBottom: 6,
    },
    subRatingsGrid: {
        backgroundColor: Colors.white,
        borderRadius: 8,
        borderWidth: 1,
        borderColor: Colors.gray200,
        padding: Spacing.md,
        marginBottom: Spacing.md,
        gap: Spacing.sm,
    },
    subRatingRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    subRatingLabel: {
        fontSize: 12,
        fontWeight: '600',
        color: Colors.gray700,
    },
    refundCard: {
        backgroundColor: Colors.warmOffWhite,
        borderRadius: BorderRadius.md,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    refundDivider: {
        height: 1,
        backgroundColor: Colors.gray200,
        marginVertical: Spacing.sm,
    },
    refundItemBox: {
        backgroundColor: Colors.white,
        borderRadius: BorderRadius.sm,
        padding: Spacing.sm,
        marginBottom: Spacing.xs,
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    refundAmountText: {
        ...Typography.labelMedium,
        fontWeight: '700',
        color: Colors.deepPlum,
    },
    refundUtrText: {
        ...Typography.bodySmall,
        fontSize: 11,
        color: Colors.gray600,
        marginTop: 3,
    },
    refundDateText: {
        ...Typography.bodySmall,
        fontSize: 10,
        color: Colors.gray400,
        marginTop: 2,
    },
    refundNoticeBox: {
        padding: Spacing.sm,
        backgroundColor: Colors.white,
        borderRadius: BorderRadius.sm,
        borderLeftWidth: 3,
        borderLeftColor: Colors.coral,
    },
    refundNoticeText: {
        ...Typography.bodySmall,
        fontSize: 11,
        color: Colors.gray700,
        lineHeight: 16,
    },
});
