import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    ActivityIndicator,
    FlatList,
    Image,
    RefreshControl,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useIsFocused } from '@react-navigation/native';
import { Calendar, AlertCircle, Building2 } from 'lucide-react-native';
import { OwnerApi } from '../../../src/api/owner';
import { Reservation } from '../../../src/api/types';
import { MascotIllustration } from '../../../src/components/brand/MascotIllustration';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { ReservationStatusBadge } from '../../../src/components/ReservationStatusBadge';
import { useAuth } from '../../../src/auth/AuthContext';
import { BorderRadius, Shadows, Spacing } from '../../../src/theme/spacing';
import { MalonPalette, type SemanticTheme } from '../../../src/theme/tokens';
import { useAppTheme } from '../../../src/theme/ThemeContext';
import {
    formatPartnerBookingAmounts,
    resolveFulfillmentBadge,
    isReservationExtended,
} from '../../../src/utils/reservationState';

type PartnerStageFilter =
    | 'arrivals'
    | 'departures'
    | 'in_house'
    | 'overdue'
    | 'no_show'
    | 'upcoming'
    | 'past'
    | 'cancelled';

const FILTER_TABS: { label: string; value: PartnerStageFilter }[] = [
    { label: 'Arrivals', value: 'arrivals' },
    { label: 'In-House', value: 'in_house' },
    { label: 'Departures', value: 'departures' },
    { label: 'Overdue', value: 'overdue' },
    { label: 'No-Show', value: 'no_show' },
    { label: 'Upcoming', value: 'upcoming' },
    { label: 'Past', value: 'past' },
    { label: 'Cancelled', value: 'cancelled' },
];

export default function PartnerReservationsScreen() {
    const router = useRouter();
    const { stage: initialStage } = useLocalSearchParams<{ stage?: string }>();
    const isFocused = useIsFocused();
    const { theme, isDark } = useAppTheme();
    const styles = useMemo(() => createStyles(theme, isDark), [theme, isDark]);
    const { token, authState, sessionEpoch } = useAuth();
    const [reservations, setReservations] = useState<Reservation[]>([]);
    const [loading, setLoading] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [currentPage, setCurrentPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [activeTab, setActiveTab] = useState<PartnerStageFilter>(
        FILTER_TABS.some((tab) => tab.value === initialStage)
            ? (initialStage as PartnerStageFilter)
            : 'upcoming',
    );
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const isGuest = !token || authState !== 'owner_authenticated';

    const loadSeqRef = useRef(0);

    const loadReservations = useCallback(
        async (page = 1) => {
            const reqId = ++loadSeqRef.current;
            try {
                if (page === 1) {
                    setLoading(true);
                } else {
                    setLoadingMore(true);
                }
                setErrorMessage(null);
                const res = await OwnerApi.getReservations(activeTab, page);
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                const items = res.data || [];
                setReservations((prev) =>
                    page === 1 ? items : [...prev, ...items],
                );
                setCurrentPage(res.meta?.current_page ?? page);
                setLastPage(res.meta?.last_page ?? 1);
            } catch {
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                if (page === 1) {
                    setErrorMessage(
                        'Unable to load your reservations. Please try again.',
                    );
                    setReservations([]);
                }
            } finally {
                if (reqId === loadSeqRef.current) {
                    setLoading(false);
                    setLoadingMore(false);
                }
            }
        },
        [activeTab],
    );

    useEffect(() => {
        if (
            initialStage &&
            FILTER_TABS.some((tab) => tab.value === initialStage)
        ) {
            setActiveTab(initialStage as PartnerStageFilter);
        }
    }, [initialStage]);

    useEffect(() => {
        if (isGuest) {
            setReservations([]);
            setErrorMessage(null);
            return;
        }
        if (isFocused) {
            void loadReservations(1);
        }
    }, [isGuest, isFocused, sessionEpoch, loadReservations]);

    const onRefresh = async () => {
        if (isGuest) return;
        setRefreshing(true);
        setErrorMessage(null);
        await loadReservations(1);
        setRefreshing(false);
    };

    const handleLoadMore = () => {
        if (!loading && !loadingMore && currentPage < lastPage) {
            void loadReservations(currentPage + 1);
        }
    };

    const renderBookingCard = ({ item }: { item: Reservation }) => {
        const reference = item.reference ?? item.booking_reference;
        const { grossBookingValue, estimatedPayout } =
            formatPartnerBookingAmounts(item);
        const photoUrl = item.property?.cover_image_url;
        const nights = item.total_stay_days ?? item.duration_quantity ?? 1;
        const openBooking = () =>
            router.push(`/(partner)/reservations/${reference}` as any);

        return (
            <View style={styles.card}>
                <TouchableOpacity
                    style={styles.cardRow}
                    activeOpacity={0.88}
                    accessibilityRole="button"
                    onPress={openBooking}
                >
                    {photoUrl ? (
                        <Image
                            source={{ uri: photoUrl }}
                            style={styles.propertyThumb}
                            resizeMode="cover"
                        />
                    ) : (
                        <View
                            style={[
                                styles.propertyThumb,
                                styles.propertyPlaceholder,
                            ]}
                        >
                            <Building2 size={28} color={theme.textMuted} />
                        </View>
                    )}

                    <View style={styles.cardInfo}>
                        <View style={styles.statusRow}>
                            <ReservationStatusBadge
                                status={
                                    item.status === 'confirmed'
                                        ? resolveFulfillmentBadge(item).key
                                        : item.status
                                }
                                label={
                                    item.status === 'confirmed'
                                        ? resolveFulfillmentBadge(item).label
                                        : item.status_label
                                }
                            />
                            {isReservationExtended(item) ? (
                                <View
                                    style={{
                                        marginLeft: 6,
                                        paddingHorizontal: 8,
                                        paddingVertical: 2,
                                        borderRadius: 999,
                                        backgroundColor: theme.successBg,
                                        borderWidth: 1,
                                        borderColor: theme.successBorder,
                                    }}
                                >
                                    <Text
                                        style={{
                                            fontSize: 10,
                                            fontWeight: '700',
                                            color: theme.successFg,
                                        }}
                                    >
                                        Extended +
                                        {item.confirmed_extension_days ?? 0}d
                                    </Text>
                                </View>
                            ) : null}
                        </View>

                        <Text style={styles.propertyName} numberOfLines={1}>
                            {item.property_name ??
                                item.property?.name ??
                                'Property'}
                        </Text>

                        <View style={styles.metaRow}>
                            <Calendar
                                size={12}
                                color={theme.textMuted}
                                style={{ marginRight: 4 }}
                            />
                            <Text style={styles.metaText}>
                                {item.check_in_date} - {item.check_out_date} (
                                {nights} {nights === 1 ? 'Night' : 'Nights'}
                                {isReservationExtended(item) &&
                                item.original_checkout_date
                                    ? `, Orig. ${item.original_checkout_date}`
                                    : ''}
                                )
                            </Text>
                        </View>

                        <Text style={styles.priceText}>
                            Gross booking value: {grossBookingValue}
                        </Text>
                        <Text style={styles.metaText}>
                            Estimated partner payout: {estimatedPayout}
                        </Text>
                    </View>
                </TouchableOpacity>

                <View style={styles.cardActionRow}>
                    <TouchableOpacity
                        style={styles.actionBtnOutline}
                        accessibilityRole="button"
                        onPress={openBooking}
                    >
                        <Text style={styles.actionBtnOutlineText}>
                            View Details
                        </Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={[styles.actionBtnOutline, styles.manageBtn]}
                        accessibilityRole="button"
                        onPress={openBooking}
                    >
                        <Text
                            style={[
                                styles.actionBtnOutlineText,
                                styles.manageBtnText,
                            ]}
                        >
                            Manage Booking
                        </Text>
                    </TouchableOpacity>
                </View>
            </View>
        );
    };

    if (!token || authState !== 'owner_authenticated') {
        return (
            <SafeAreaView style={styles.container}>
                <View style={styles.plumHeader}>
                    <Text style={styles.headerTitle}>Bookings</Text>
                    <Text style={styles.headerSubtitle}>
                        Manage guest reservations and check-ins
                    </Text>
                </View>
                <ExceptionalState
                    type="auth-required"
                    title="Partner Access Required"
                    description="Please sign in to your partner account to view and manage guest bookings."
                    actionLabel="Sign In as Partner"
                    onAction={() => router.push('/(auth)/owner-login')}
                />
            </SafeAreaView>
        );
    }

    return (
        <SafeAreaView style={styles.container}>
            {/* Curved Deep Plum Header */}
            <View style={styles.plumHeader}>
                <Text style={styles.headerTitle}>Bookings</Text>
                <Text style={styles.headerSubtitle}>
                    Manage guest reservations and check-ins
                </Text>
            </View>

            {/* Filter Tabs */}
            <ScrollView
                horizontal
                showsHorizontalScrollIndicator={false}
                style={{ flexGrow: 0 }}
                contentContainerStyle={styles.tabsContainer}
            >
                {FILTER_TABS.map((tab) => {
                    const isActive = activeTab === tab.value;
                    return (
                        <TouchableOpacity
                            key={tab.value}
                            style={[styles.tab, isActive && styles.activeTab]}
                            onPress={() => setActiveTab(tab.value)}
                            activeOpacity={0.8}
                        >
                            <Text
                                style={[
                                    styles.tabText,
                                    isActive && styles.activeTabText,
                                ]}
                            >
                                {tab.label}
                            </Text>
                        </TouchableOpacity>
                    );
                })}
            </ScrollView>

            {loading ? (
                <View style={styles.loadingContainer}>
                    <ActivityIndicator
                        size="large"
                        color={theme.primaryAction}
                    />
                </View>
            ) : errorMessage ? (
                <SafeAreaView style={styles.container}>
                    <View style={styles.errorContainer}>
                        <AlertCircle size={48} color={theme.errorFg} />
                        <Text style={styles.errorTitle}>
                            Unable to Load Bookings
                        </Text>
                        <Text style={styles.errorSubtitle}>{errorMessage}</Text>
                        <TouchableOpacity
                            style={styles.retryBtn}
                            onPress={onRefresh}
                        >
                            <Text style={styles.retryBtnText}>Try Again</Text>
                        </TouchableOpacity>
                    </View>
                </SafeAreaView>
            ) : (
                <FlatList
                    data={reservations}
                    renderItem={renderBookingCard}
                    keyExtractor={(item: any) =>
                        String(item.id || item.reference)
                    }
                    contentContainerStyle={styles.listContainer}
                    onEndReached={handleLoadMore}
                    onEndReachedThreshold={0.4}
                    ListEmptyComponent={
                        <View style={styles.errorContainer}>
                            <MascotIllustration
                                variant="partner-checkin"
                                size="sm"
                                decorative
                                style={{ marginBottom: 8 }}
                            />
                            <Text style={styles.errorTitle}>
                                No {activeTab} bookings
                            </Text>
                            <Text style={styles.errorSubtitle}>
                                When guests book your properties, their
                                reservations will appear here.
                            </Text>
                        </View>
                    }
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            onRefresh={onRefresh}
                        />
                    }
                />
            )}
        </SafeAreaView>
    );
}

const createStyles = (theme: SemanticTheme, isDark: boolean) =>
    StyleSheet.create({
        container: {
            flex: 1,
            backgroundColor: theme.background,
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
        tabsContainer: {
            flexDirection: 'row',
            backgroundColor: theme.surface,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.md,
            marginBottom: Spacing.sm,
            borderRadius: BorderRadius.full,
            borderWidth: 1,
            borderColor: theme.border,
            padding: 4,
            ...Shadows.subtle,
        },
        tab: {
            flex: 1,
            paddingVertical: 9,
            alignItems: 'center',
            borderRadius: BorderRadius.full,
        },
        activeTab: {
            backgroundColor: theme.selectedBg,
            borderWidth: 1,
            borderColor: theme.primaryAction,
        },
        tabText: {
            fontSize: 13,
            fontWeight: '600',
            color: theme.textSecondary,
        },
        activeTabText: {
            color: theme.selectedText,
            fontWeight: '700',
        },
        listContainer: {
            padding: Spacing.base,
        },
        card: {
            backgroundColor: theme.surface,
            borderRadius: BorderRadius.card,
            padding: Spacing.md,
            marginBottom: Spacing.md,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.card,
        },
        cardRow: {
            flexDirection: 'row',
        },
        propertyThumb: {
            width: 86,
            height: 86,
            borderRadius: BorderRadius.md,
            backgroundColor: theme.surfaceSubtle,
        },
        propertyPlaceholder: {
            alignItems: 'center',
            justifyContent: 'center',
        },
        cardInfo: {
            flex: 1,
            marginLeft: Spacing.md,
            justifyContent: 'center',
        },
        statusRow: {
            flexDirection: 'row',
            alignItems: 'center',
            justifyContent: 'space-between',
            marginBottom: 4,
        },
        confirmedBadge: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.successBg,
            paddingHorizontal: 8,
            paddingVertical: 3,
            borderRadius: BorderRadius.full,
        },
        confirmedBadgeText: {
            fontSize: 11,
            fontWeight: '700',
            color: theme.successFg,
        },
        propertyName: {
            fontSize: 16,
            fontWeight: '700',
            color: theme.textPrimary,
            marginBottom: 4,
        },
        metaRow: {
            flexDirection: 'row',
            alignItems: 'center',
            marginBottom: 4,
        },
        metaText: {
            fontSize: 12,
            color: theme.textSecondary,
        },
        priceText: {
            fontSize: 15,
            fontWeight: '800',
            color: theme.textPrimary,
            marginTop: 2,
            fontVariant: ['tabular-nums'],
        },
        cardActionRow: {
            flexDirection: 'row',
            gap: Spacing.sm,
            marginTop: Spacing.md,
            paddingTop: Spacing.sm,
            borderTopWidth: 1,
            borderTopColor: theme.divider,
        },
        actionBtnOutline: {
            flex: 1,
            paddingVertical: 8,
            borderRadius: BorderRadius.md,
            borderWidth: 1,
            borderColor: theme.primaryAction,
            alignItems: 'center',
        },
        actionBtnOutlineText: {
            fontSize: 12,
            fontWeight: '700',
            color: theme.primaryAction,
        },
        manageBtn: {
            borderColor: theme.primaryAction,
        },
        manageBtnText: {
            color: theme.primaryAction,
        },
        loadingContainer: {
            flex: 1,
            justifyContent: 'center',
            alignItems: 'center',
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
