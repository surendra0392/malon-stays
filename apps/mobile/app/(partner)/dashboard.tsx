import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    ActivityIndicator,
    Linking,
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
import { useIsFocused } from '@react-navigation/native';
import { useRouter } from 'expo-router';
import {
    Bell,
    Home,
    Calendar,
    BarChart3,
    ChevronRight,
    ShieldAlert,
    Star,
} from 'lucide-react-native';
import { resolveApiOrigin } from '../../src/api/client';
import { OwnerApi } from '../../src/api/owner';
import { useAuth } from '../../src/auth/AuthContext';
import { BorderRadius, Shadows, Spacing } from '../../src/theme/spacing';
import { MalonPalette, type SemanticTheme } from '../../src/theme/tokens';
import { useAppTheme } from '../../src/theme/ThemeContext';
import { BrandLogo } from '../../src/components/BrandLogo';
import { MascotIllustration } from '../../src/components/brand/MascotIllustration';
import { ExceptionalState } from '../../src/components/ExceptionalState';
import { ReservationStatusBadge } from '../../src/components/ReservationStatusBadge';
import { PartnerDashboardData, Reservation } from '../../src/api/types';

export default function PartnerDashboardScreen() {
    const router = useRouter();
    const insets = useSafeAreaInsets();
    const isFocused = useIsFocused();
    const { theme, isDark } = useAppTheme();
    const styles = useMemo(() => createStyles(theme, isDark), [theme, isDark]);
    const { owner, token, authState, sessionEpoch } = useAuth();
    const [dashboardData, setDashboardData] =
        useState<PartnerDashboardData | null>(null);
    const [selectedRange, setSelectedRange] = useState<
        'today' | 'last_7_days' | 'last_30_days' | 'this_month' | 'last_month'
    >('last_30_days');
    const [selectedPropertyId, setSelectedPropertyId] = useState<number | null>(
        null,
    );
    const [unreadCount, setUnreadCount] = useState(0);
    const [loading, setLoading] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const isGuest = !token || authState !== 'owner_authenticated';

    const hasLoadedRef = useRef(false);
    const loadSeqRef = useRef(0);

    useEffect(() => {
        setDashboardData(null);
        setUnreadCount(0);
        hasLoadedRef.current = false;
    }, [sessionEpoch]);

    const loadDashboard = useCallback(
        async (silent = false) => {
            const reqId = ++loadSeqRef.current;
            try {
                if (!silent) {
                    setLoading(true);
                }
                setErrorMessage(null);
                const [res, unreadRes] = await Promise.all([
                    OwnerApi.getDashboard({
                        range: selectedRange,
                        ...(selectedPropertyId
                            ? { property_id: selectedPropertyId }
                            : {}),
                    }),
                    OwnerApi.getUnreadCount().catch(() => null),
                ]);
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                if (res.data) {
                    setDashboardData(res.data);
                    hasLoadedRef.current = true;
                } else {
                    setDashboardData(null);
                    hasLoadedRef.current = false;
                    setErrorMessage('Dashboard data is unavailable.');
                }
                if (typeof unreadRes?.data?.unread_count === 'number') {
                    setUnreadCount(unreadRes.data.unread_count);
                }
            } catch (loadError: unknown) {
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                setErrorMessage(
                    loadError instanceof Error
                        ? loadError.message
                        : 'Unable to load your dashboard.',
                );
            } finally {
                if (reqId === loadSeqRef.current) {
                    setLoading(false);
                }
            }
        },
        [selectedRange, selectedPropertyId],
    );

    useEffect(() => {
        if (!isGuest && isFocused) {
            void loadDashboard(hasLoadedRef.current);
        }
    }, [isGuest, isFocused, loadDashboard, sessionEpoch]);

    const partnerName = isGuest ? 'Partner' : owner?.name || '—';

    const confirmedStays =
        dashboardData?.confirmed_reservations_count ??
        dashboardData?.statistics.confirmed_stays ??
        0;
    const monthlyEarnings = (dashboardData?.monthly_earnings_paise ?? 0) / 100;
    const operations = dashboardData
        ? [
              {
                  label: 'Arrivals Today',
                  value: dashboardData.statistics.today_arrivals,
                  route: '/(partner)/reservations?stage=arrivals',
              },
              {
                  label: 'Departures Today',
                  value: dashboardData.statistics.today_departures,
                  route: '/(partner)/reservations?stage=departures',
              },
              {
                  label: 'In-House Guests',
                  value: dashboardData.statistics.in_house_guests,
                  route: '/(partner)/reservations?stage=in_house',
              },
              {
                  label: 'Overdue Actions',
                  value:
                      (dashboardData.statistics.overdue_arrivals ?? 0) +
                      (dashboardData.statistics.overdue_departures ?? 0),
                  route: '/(partner)/reservations?stage=overdue',
              },
              {
                  label: 'No-Shows',
                  value: dashboardData.statistics.no_shows ?? 0,
                  route: '/(partner)/reservations?stage=no_show',
              },
              {
                  label: 'Active Stays',
                  value: dashboardData.statistics.active_reservations,
                  route: '/(partner)/reservations?stage=upcoming',
              },
              {
                  label: 'Reviews to Reply',
                  value: dashboardData.statistics.pending_reviews,
                  route: '/(partner)/reviews',
              },
              {
                  label: 'Open Cases',
                  value: dashboardData.statistics.open_complaints,
                  route: '/(partner)/cases',
              },
          ]
        : [];

    if (!token || authState !== 'owner_authenticated') {
        return (
            <SafeAreaView style={styles.container} edges={['bottom']}>
                <View
                    style={[
                        styles.plumHeader,
                        { paddingTop: Math.max(insets.top, Spacing.base) },
                    ]}
                >
                    <BrandLogo
                        size={152}
                        tone="light"
                        style={styles.headerLogo}
                    />
                    <Text style={styles.greetingText}>Partner Portal</Text>
                </View>
                <ExceptionalState
                    type="auth-required"
                    title="Partner Access Required"
                    description="Please sign in to your verified partner portal to manage properties, view occupancy, and track earnings."
                    actionLabel="Sign In as Partner"
                    onAction={() => router.push('/(auth)/owner-login')}
                />
            </SafeAreaView>
        );
    }

    if (loading && !dashboardData) {
        return (
            <SafeAreaView
                style={[styles.container, styles.centered]}
                edges={['bottom']}
            >
                <ActivityIndicator size="large" color={theme.primaryAction} />
            </SafeAreaView>
        );
    }

    if (errorMessage && !dashboardData) {
        return (
            <SafeAreaView style={styles.container} edges={['bottom']}>
                <ExceptionalState
                    type="no-internet"
                    title="Dashboard Unavailable"
                    description={errorMessage}
                    actionLabel="Try Again"
                    onAction={() => void loadDashboard()}
                />
            </SafeAreaView>
        );
    }

    return (
        <SafeAreaView style={styles.container} edges={['bottom']}>
            <ScrollView
                showsVerticalScrollIndicator={false}
                contentContainerStyle={styles.scrollContent}
                refreshControl={
                    <RefreshControl
                        refreshing={refreshing}
                        onRefresh={() => {
                            if (!isGuest) {
                                setRefreshing(true);
                                void loadDashboard(true).then(() =>
                                    setRefreshing(false),
                                );
                            }
                        }}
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
                    <View style={styles.headerTopRow}>
                        <BrandLogo size={152} tone="light" />

                        <TouchableOpacity
                            accessibilityLabel="Open notifications"
                            accessibilityRole="button"
                            style={styles.notificationBell}
                            onPress={() =>
                                router.push('/(partner)/notifications')
                            }
                            activeOpacity={0.8}
                        >
                            <Bell size={20} color={MalonPalette.ivory} />
                            {unreadCount > 0 ? (
                                <View
                                    style={{
                                        position: 'absolute',
                                        top: 2,
                                        right: 2,
                                        minWidth: 16,
                                        height: 16,
                                        borderRadius: 8,
                                        backgroundColor: MalonPalette.sand,
                                        alignItems: 'center',
                                        justifyContent: 'center',
                                        paddingHorizontal: 3,
                                    }}
                                >
                                    <Text
                                        style={{
                                            color: MalonPalette.charcoal,
                                            fontSize: 9,
                                            fontWeight: '800',
                                        }}
                                    >
                                        {unreadCount > 99 ? '99+' : unreadCount}
                                    </Text>
                                </View>
                            ) : null}
                        </TouchableOpacity>
                    </View>
                    <Text style={styles.greetingText}>
                        Hello, {partnerName}
                    </Text>
                    <Text style={styles.greetingSubtext}>
                        Here&apos;s your business overview
                    </Text>
                </View>

                {/* 2 Primary Metric Cards */}
                <View style={styles.metricsRow}>
                    {/* Total Bookings */}
                    <TouchableOpacity
                        style={styles.metricCard}
                        onPress={() => router.push('/(partner)/reservations')}
                        activeOpacity={0.85}
                        accessibilityRole="button"
                    >
                        <View style={styles.metricHeaderRow}>
                            <Calendar size={18} color={theme.textPrimary} />
                            <ChevronRight size={14} color={theme.textMuted} />
                        </View>
                        <Text style={styles.metricLabel}>Confirmed Stays</Text>
                        <Text style={styles.metricValue}>{confirmedStays}</Text>
                    </TouchableOpacity>

                    {/* Total Revenue */}
                    <TouchableOpacity
                        style={styles.metricCard}
                        onPress={() => router.push('/(partner)/settlements')}
                        activeOpacity={0.85}
                        accessibilityRole="button"
                    >
                        <View style={styles.metricHeaderRow}>
                            <Text style={styles.rupeeIcon}>₹</Text>
                            <ChevronRight size={14} color={theme.textMuted} />
                        </View>
                        <Text style={styles.metricLabel}>Monthly Earnings</Text>
                        <Text style={styles.metricValue}>
                            ₹{monthlyEarnings.toLocaleString('en-IN')}
                        </Text>
                    </TouchableOpacity>
                </View>

                {dashboardData?.analytics ? (
                    <View style={styles.trendCard}>
                        <View style={styles.trendHeaderRow}>
                            <View style={{ flex: 1, paddingRight: 8 }}>
                                <Text style={styles.trendTitle}>
                                    Booking &amp; Revenue Trend
                                </Text>
                                <Text
                                    style={{
                                        fontSize: 11,
                                        color: theme.textMuted,
                                        marginTop: 2,
                                    }}
                                >
                                    {dashboardData.analytics.filters.label}{' '}
                                    (IST)
                                </Text>
                            </View>
                            <View style={styles.dropdownBtn}>
                                <Text style={styles.dropdownText}>
                                    ₹
                                    {(
                                        dashboardData.analytics.financial.period
                                            .net_earnings_minor / 100
                                    ).toLocaleString('en-IN')}{' '}
                                    net
                                </Text>
                            </View>
                        </View>

                        <ScrollView
                            horizontal
                            showsHorizontalScrollIndicator={false}
                            contentContainerStyle={{
                                gap: 6,
                                paddingBottom: Spacing.sm,
                            }}
                        >
                            {(
                                [
                                    { key: 'today', label: 'Today' },
                                    { key: 'last_7_days', label: '7 Days' },
                                    { key: 'last_30_days', label: '30 Days' },
                                    { key: 'this_month', label: 'This Month' },
                                    { key: 'last_month', label: 'Last Month' },
                                ] as const
                            ).map((opt) => {
                                const active = selectedRange === opt.key;
                                return (
                                    <TouchableOpacity
                                        key={opt.key}
                                        onPress={() =>
                                            setSelectedRange(opt.key)
                                        }
                                        style={{
                                            paddingHorizontal: 10,
                                            paddingVertical: 5,
                                            borderRadius: BorderRadius.pill,
                                            backgroundColor: active
                                                ? theme.primaryAction
                                                : theme.surfaceSubtle,
                                            borderWidth: 1,
                                            borderColor: active
                                                ? theme.primaryAction
                                                : theme.border,
                                        }}
                                    >
                                        <Text
                                            style={{
                                                fontSize: 11,
                                                fontWeight: '600',
                                                color: active
                                                    ? theme.primaryActionText
                                                    : theme.textSecondary,
                                            }}
                                        >
                                            {opt.label}
                                        </Text>
                                    </TouchableOpacity>
                                );
                            })}
                        </ScrollView>

                        {dashboardData.analytics.properties.length > 1 ? (
                            <ScrollView
                                horizontal
                                showsHorizontalScrollIndicator={false}
                                contentContainerStyle={{
                                    gap: 6,
                                    paddingBottom: Spacing.sm,
                                }}
                            >
                                <TouchableOpacity
                                    onPress={() => setSelectedPropertyId(null)}
                                    style={{
                                        paddingHorizontal: 10,
                                        paddingVertical: 4,
                                        borderRadius: BorderRadius.pill,
                                        backgroundColor:
                                            selectedPropertyId === null
                                                ? theme.primaryAction
                                                : theme.secondarySurface,
                                    }}
                                >
                                    <Text
                                        style={{
                                            fontSize: 11,
                                            fontWeight: '600',
                                            color:
                                                selectedPropertyId === null
                                                    ? theme.primaryActionText
                                                    : theme.textPrimary,
                                        }}
                                    >
                                        All Properties
                                    </Text>
                                </TouchableOpacity>
                                {dashboardData.analytics.properties.map(
                                    (prop) => {
                                        const active =
                                            selectedPropertyId === prop.id;
                                        return (
                                            <TouchableOpacity
                                                key={prop.id}
                                                onPress={() =>
                                                    setSelectedPropertyId(
                                                        prop.id,
                                                    )
                                                }
                                                style={{
                                                    paddingHorizontal: 10,
                                                    paddingVertical: 4,
                                                    borderRadius:
                                                        BorderRadius.pill,
                                                    backgroundColor: active
                                                        ? theme.primaryAction
                                                        : theme.secondarySurface,
                                                }}
                                            >
                                                <Text
                                                    style={{
                                                        fontSize: 11,
                                                        fontWeight: '600',
                                                        color: active
                                                            ? theme.primaryActionText
                                                            : theme.textPrimary,
                                                    }}
                                                >
                                                    {prop.name}
                                                </Text>
                                            </TouchableOpacity>
                                        );
                                    },
                                )}
                            </ScrollView>
                        ) : null}

                        <View
                            style={{
                                flexDirection: 'row',
                                justifyContent: 'space-between',
                                marginBottom: Spacing.sm,
                            }}
                        >
                            <Text
                                style={{
                                    fontSize: 11,
                                    color: theme.textSecondary,
                                }}
                            >
                                Period:{' '}
                                <Text
                                    style={{
                                        fontWeight: '700',
                                        color: theme.textPrimary,
                                    }}
                                >
                                    {
                                        dashboardData.analytics.booking_metrics
                                            .confirmed_bookings
                                    }
                                </Text>{' '}
                                booked ·{' '}
                                <Text
                                    style={{
                                        fontWeight: '700',
                                        color: theme.textPrimary,
                                    }}
                                >
                                    {
                                        dashboardData.analytics.booking_metrics
                                            .completed_stays
                                    }
                                </Text>{' '}
                                completed ·{' '}
                                <Text
                                    style={{
                                        fontWeight: '700',
                                        color: theme.textPrimary,
                                    }}
                                >
                                    {
                                        dashboardData.analytics.booking_metrics
                                            .cancelled_after_confirmation
                                    }
                                </Text>{' '}
                                cancelled
                            </Text>
                        </View>

                        <View style={styles.chartContainer}>
                            <View style={styles.pointsRow}>
                                {(() => {
                                    const series =
                                        dashboardData.analytics.trend.points.slice(
                                            -8,
                                        );
                                    const maxVal = Math.max(
                                        1,
                                        ...series.map(
                                            (p) => p.confirmed_bookings,
                                        ),
                                    );
                                    return series.map((pt) => {
                                        const h = Math.max(
                                            6,
                                            Math.round(
                                                (pt.confirmed_bookings /
                                                    maxVal) *
                                                    96,
                                            ),
                                        );
                                        return (
                                            <View
                                                key={pt.key}
                                                style={styles.chartCol}
                                            >
                                                <View
                                                    style={[
                                                        styles.pointBar,
                                                        {
                                                            height: h,
                                                            width: 8,
                                                            backgroundColor:
                                                                pt.confirmed_bookings >
                                                                0
                                                                    ? theme.accent
                                                                    : theme.secondarySurface,
                                                        },
                                                    ]}
                                                />
                                                <Text
                                                    style={styles.monthLabel}
                                                    numberOfLines={1}
                                                >
                                                    {pt.label}
                                                </Text>
                                            </View>
                                        );
                                    });
                                })()}
                            </View>
                        </View>
                    </View>
                ) : null}

                <View style={styles.operationsSection}>
                    <Text style={styles.sectionHeading}>
                        Today&apos;s Operations
                    </Text>
                    <View style={styles.operationsGrid}>
                        {operations.map((operation) => (
                            <TouchableOpacity
                                key={operation.label}
                                style={styles.operationCard}
                                onPress={() =>
                                    router.push(operation.route as any)
                                }
                                activeOpacity={0.8}
                                accessibilityRole="button"
                            >
                                <Text style={styles.operationValue}>
                                    {operation.value}
                                </Text>
                                <Text style={styles.operationLabel}>
                                    {operation.label}
                                </Text>
                            </TouchableOpacity>
                        ))}
                    </View>
                </View>

                {dashboardData ? (
                    <View style={styles.inventoryCard}>
                        <TouchableOpacity
                            onPress={() => router.push('/(partner)/properties')}
                            activeOpacity={0.85}
                            accessibilityRole="button"
                        >
                            <View
                                style={{
                                    flexDirection: 'row',
                                    justifyContent: 'space-between',
                                    alignItems: 'center',
                                }}
                            >
                                <Text style={styles.sectionHeading}>
                                    Property Inventory
                                </Text>
                                <ChevronRight
                                    size={16}
                                    color={theme.textMuted}
                                />
                            </View>
                            <View style={styles.inventoryRow}>
                                <Text style={styles.inventoryText}>
                                    {
                                        dashboardData.property_summary
                                            .properties_total
                                    }{' '}
                                    properties
                                </Text>
                                <Text style={styles.inventoryText}>
                                    {
                                        dashboardData.property_summary
                                            .verified_properties
                                    }{' '}
                                    verified
                                </Text>
                                <Text style={styles.inventoryText}>
                                    {
                                        dashboardData.property_summary
                                            .room_types_total
                                    }{' '}
                                    categories
                                </Text>
                                <Text style={styles.inventoryText}>
                                    {dashboardData.property_summary.rooms_total}{' '}
                                    rooms
                                </Text>
                            </View>
                        </TouchableOpacity>
                        <TouchableOpacity
                            onPress={() =>
                                router.push('/(partner)/settlements')
                            }
                            accessibilityRole="button"
                            style={{ marginTop: 4 }}
                        >
                            <Text style={styles.payoutText}>
                                Unsettled payout: ₹
                                {(
                                    dashboardData.statistics
                                        .unsettled_payout_paise / 100
                                ).toLocaleString('en-IN')}{' '}
                                →
                            </Text>
                        </TouchableOpacity>
                    </View>
                ) : null}

                {dashboardData &&
                !dashboardData.onboarding.can_publish_properties ? (
                    <TouchableOpacity
                        style={styles.onboardingCard}
                        onPress={() =>
                            void Linking.openURL(
                                new URL('/owner/onboarding', resolveApiOrigin())
                                    .href,
                            ).catch(() =>
                                setErrorMessage(
                                    'Unable to open partner onboarding.',
                                ),
                            )
                        }
                        activeOpacity={0.85}
                        accessibilityRole="button"
                    >
                        <View
                            style={{
                                flexDirection: 'row',
                                justifyContent: 'space-between',
                                alignItems: 'center',
                            }}
                        >
                            <Text style={styles.onboardingTitle}>
                                {dashboardData.onboarding.account_status_label}
                            </Text>
                            <ChevronRight size={16} color={theme.textPrimary} />
                        </View>
                        <Text style={styles.onboardingText}>
                            Complete your business profile and submit
                            verification documents in the partner web portal.
                        </Text>
                    </TouchableOpacity>
                ) : null}

                {/* Quick Actions (3 Rounded Cards) */}
                <View style={styles.quickActionsSection}>
                    <Text style={styles.sectionHeading}>Quick Actions</Text>
                    <View style={styles.quickActionsRow}>
                        {/* 1. Add Property */}
                        <TouchableOpacity
                            style={styles.actionCard}
                            onPress={() =>
                                router.push('/(partner)/properties/create')
                            }
                            activeOpacity={0.8}
                        >
                            <View
                                style={[
                                    styles.actionIconCircle,
                                    { backgroundColor: theme.surfaceSubtle },
                                ]}
                            >
                                <Home size={20} color={theme.textPrimary} />
                            </View>
                            <Text style={styles.actionCardLabel}>
                                Add Property
                            </Text>
                        </TouchableOpacity>

                        {/* 2. Manage Bookings */}
                        <TouchableOpacity
                            style={styles.actionCard}
                            onPress={() =>
                                router.push('/(partner)/reservations')
                            }
                            activeOpacity={0.8}
                        >
                            <View
                                style={[
                                    styles.actionIconCircle,
                                    { backgroundColor: theme.infoBg },
                                ]}
                            >
                                <Calendar size={20} color={theme.infoFg} />
                            </View>
                            <Text style={styles.actionCardLabel}>
                                Manage Bookings
                            </Text>
                        </TouchableOpacity>

                        {/* 3. View Reports */}
                        <TouchableOpacity
                            style={styles.actionCard}
                            onPress={() =>
                                router.push('/(partner)/settlements')
                            }
                            activeOpacity={0.8}
                        >
                            <View
                                style={[
                                    styles.actionIconCircle,
                                    { backgroundColor: theme.secondarySurface },
                                ]}
                            >
                                <BarChart3 size={20} color={theme.textPrimary} />
                            </View>
                            <Text style={styles.actionCardLabel}>
                                View Reports
                            </Text>
                        </TouchableOpacity>
                    </View>
                </View>

                {/* Guest Reviews Banner */}
                <View
                    style={{
                        paddingHorizontal: Spacing.base,
                        marginTop: Spacing.xs,
                    }}
                >
                    <TouchableOpacity
                        style={[
                            styles.actionCard,
                            {
                                flexDirection: 'row',
                                justifyContent: 'space-between',
                                alignItems: 'center',
                            },
                        ]}
                        onPress={() => router.push('/(partner)/reviews')}
                        activeOpacity={0.85}
                    >
                        <View
                            style={{
                                flexDirection: 'row',
                                alignItems: 'center',
                            }}
                        >
                            <View
                                style={[
                                    styles.actionIconCircle,
                                    {
                                        backgroundColor: theme.warningBg,
                                        marginBottom: 0,
                                        marginRight: 12,
                                    },
                                ]}
                            >
                                <Star size={20} color={theme.warningFg} />
                            </View>
                            <View>
                                <Text
                                    style={{
                                        fontSize: 13,
                                        fontWeight: '700',
                                        color: theme.textPrimary,
                                    }}
                                >
                                    Guest Reviews & Ratings
                                </Text>
                                <Text
                                    style={{
                                        fontSize: 11,
                                        color: theme.textMuted,
                                    }}
                                >
                                    Inspect guest reviews & reply
                                </Text>
                            </View>
                        </View>
                        <ChevronRight size={18} color={theme.textSecondary} />
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={[
                            styles.actionCard,
                            {
                                flexDirection: 'row',
                                justifyContent: 'space-between',
                                alignItems: 'center',
                                marginTop: Spacing.sm,
                            },
                        ]}
                        onPress={() => router.push('/(partner)/cases')}
                        activeOpacity={0.85}
                        accessibilityRole="button"
                    >
                        <View
                            style={{
                                flexDirection: 'row',
                                alignItems: 'center',
                            }}
                        >
                            <View
                                style={[
                                    styles.actionIconCircle,
                                    {
                                        backgroundColor: theme.errorBg,
                                        marginBottom: 0,
                                        marginRight: 12,
                                    },
                                ]}
                            >
                                <ShieldAlert
                                    size={20}
                                    color={theme.errorFg}
                                />
                            </View>
                            <View>
                                <Text
                                    style={{
                                        fontSize: 13,
                                        fontWeight: '700',
                                        color: theme.textPrimary,
                                    }}
                                >
                                    Support & Protection Cases
                                </Text>
                                <Text
                                    style={{
                                        fontSize: 11,
                                        color: theme.textMuted,
                                    }}
                                >
                                    Respond to guest grievances within SLA
                                </Text>
                            </View>
                        </View>
                        <ChevronRight size={18} color={theme.textSecondary} />
                    </TouchableOpacity>
                </View>

                {/* Recent Bookings Link */}
                <View style={styles.recentBookingsSection}>
                    <View style={styles.recentHeaderRow}>
                        <Text style={styles.sectionHeading}>
                            Recent Bookings
                        </Text>
                        <TouchableOpacity
                            style={{ minHeight: 44, justifyContent: 'center' }}
                            onPress={() =>
                                router.push('/(partner)/reservations')
                            }
                        >
                            <Text style={styles.seeAllText}>See All &gt;</Text>
                        </TouchableOpacity>
                    </View>

                    {dashboardData?.recent_reservations.map(
                        (res: Reservation) => {
                            const roomLabel =
                                res.primary_room_number ??
                                res.allocated_room_number;
                            return (
                                <TouchableOpacity
                                    key={res.id}
                                    style={styles.recentBookingCard}
                                    onPress={() =>
                                        router.push(
                                            `/(partner)/reservations/${res.reference ?? res.booking_reference}`,
                                        )
                                    }
                                    activeOpacity={0.8}
                                >
                                    <View style={{ flex: 1 }}>
                                        <View style={styles.recentRefRow}>
                                            <Text style={styles.recentRefText}>
                                                #
                                                {res.reference ??
                                                    res.booking_reference}
                                            </Text>
                                            <ReservationStatusBadge
                                                status={res.status}
                                                label={res.status_label}
                                            />
                                        </View>
                                        <Text style={styles.recentGuestName}>
                                            {res.customer_name ?? 'Guest'}
                                            {roomLabel
                                                ? ` • Room ${roomLabel}`
                                                : ''}
                                        </Text>
                                        <Text style={styles.recentDates}>
                                            {res.check_in_date} -{' '}
                                            {res.check_out_date}
                                        </Text>
                                    </View>
                                    <ChevronRight
                                        size={18}
                                        color={theme.textMuted}
                                    />
                                </TouchableOpacity>
                            );
                        },
                    )}
                    {dashboardData?.recent_reservations.length === 0 ? (
                        <View style={{ alignItems: 'center', paddingVertical: 12 }}>
                            <MascotIllustration
                                variant="partner-checkin"
                                size="sm"
                                decorative
                                style={{ marginBottom: 6 }}
                            />
                            <Text style={styles.emptyText}>
                                No recent bookings.
                            </Text>
                        </View>
                    ) : null}
                </View>
            </ScrollView>
        </SafeAreaView>
    );
}

const createStyles = (theme: SemanticTheme, isDark: boolean) =>
    StyleSheet.create({
        container: {
            flex: 1,
            backgroundColor: theme.background,
        },
        centered: {
            alignItems: 'center',
            justifyContent: 'center',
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
        headerTopRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: Spacing.sm,
        },
        headerLogo: {
            alignSelf: 'flex-start',
            marginBottom: Spacing.sm,
        },
        greetingText: {
            fontSize: 22,
            fontWeight: '800',
            color: MalonPalette.ivory,
        },
        greetingSubtext: {
            fontSize: 13,
            color: MalonPalette.sand,
            marginTop: 3,
        },
        notificationBell: {
            width: 44,
            height: 44,
            borderRadius: 22,
            backgroundColor: 'rgba(249, 246, 241, 0.14)',
            alignItems: 'center',
            justifyContent: 'center',
            position: 'relative',
        },
        notificationBadgeDot: {
            position: 'absolute',
            top: 4,
            right: 4,
            backgroundColor: MalonPalette.sand,
            width: 16,
            height: 16,
            borderRadius: 8,
            alignItems: 'center',
            justifyContent: 'center',
        },
        notificationBadgeText: {
            color: MalonPalette.charcoal,
            fontSize: 10,
            fontWeight: '800',
        },
        guestBanner: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.secondarySurface,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.md,
            padding: Spacing.md,
            borderRadius: BorderRadius.card,
            borderWidth: 1,
            borderColor: theme.border,
        },
        guestBannerTitle: {
            fontSize: 13,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        guestBannerDesc: {
            fontSize: 11,
            color: theme.textSecondary,
            marginTop: 2,
        },
        guestSignInBtn: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.primaryAction,
            paddingHorizontal: 12,
            paddingVertical: 7,
            borderRadius: BorderRadius.md,
            marginLeft: 8,
        },
        guestSignInBtnText: {
            color: theme.primaryActionText,
            fontSize: 12,
            fontWeight: '700',
        },
        metricsRow: {
            flexDirection: 'row',
            paddingHorizontal: Spacing.base,
            marginTop: -Spacing.sm,
            gap: Spacing.md,
        },
        metricCard: {
            flex: 1,
            backgroundColor: theme.surface,
            borderRadius: BorderRadius.card,
            padding: Spacing.base,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.card,
        },
        metricHeaderRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: 8,
        },
        rupeeIcon: {
            fontSize: 18,
            fontWeight: '800',
            color: theme.textPrimary,
        },
        growthBadge: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.successBg,
            paddingHorizontal: 6,
            paddingVertical: 2,
            borderRadius: BorderRadius.full,
        },
        growthText: {
            fontSize: 11,
            fontWeight: '700',
            color: theme.successFg,
            marginLeft: 2,
        },
        metricLabel: {
            fontSize: 12,
            color: theme.textSecondary,
            fontWeight: '500',
        },
        metricValue: {
            fontSize: 20,
            fontWeight: '800',
            color: theme.textPrimary,
            marginTop: 2,
            fontVariant: ['tabular-nums'],
        },
        trendCard: {
            backgroundColor: theme.surface,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.base,
            borderRadius: BorderRadius.card,
            padding: Spacing.base,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.subtle,
        },
        trendHeaderRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: Spacing.base,
        },
        trendTitle: {
            fontSize: 16,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        dropdownBtn: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.surfaceSubtle,
            paddingHorizontal: 10,
            paddingVertical: 5,
            borderRadius: BorderRadius.pill,
            borderWidth: 1,
            borderColor: theme.border,
        },
        dropdownText: {
            fontSize: 12,
            color: theme.textSecondary,
            fontWeight: '600',
            marginRight: 4,
            fontVariant: ['tabular-nums'],
        },
        chartContainer: {
            height: 150,
            justifyContent: 'flex-end',
            position: 'relative',
        },
        chartSvgArea: {
            flex: 1,
            justifyContent: 'flex-end',
            position: 'relative',
        },
        guideLine: {
            position: 'absolute',
            left: 0,
            right: 0,
            height: 1,
            backgroundColor: theme.divider,
        },
        pointsRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'flex-end',
            height: '100%',
            paddingBottom: 20,
        },
        chartCol: {
            alignItems: 'center',
            flex: 1,
            height: '100%',
            justifyContent: 'flex-end',
        },
        pointBar: {
            width: 4,
            backgroundColor: isDark
                ? 'rgba(230, 216, 201, 0.22)'
                : 'rgba(46, 42, 38, 0.15)',
            alignItems: 'center',
            borderTopLeftRadius: 2,
            borderTopRightRadius: 2,
        },
        pointDot: {
            width: 10,
            height: 10,
            borderRadius: 5,
            backgroundColor: theme.primaryAction,
            borderWidth: 2,
            borderColor: theme.surface,
            position: 'absolute',
            top: -5,
        },
        monthLabel: {
            fontSize: 11,
            color: theme.textMuted,
            marginTop: 8,
            fontWeight: '600',
        },
        operationsSection: {
            marginTop: Spacing.lg,
            paddingHorizontal: Spacing.base,
        },
        operationsGrid: {
            flexDirection: 'row',
            flexWrap: 'wrap',
            gap: Spacing.sm,
        },
        operationCard: {
            width: '48%',
            backgroundColor: theme.surface,
            borderColor: theme.border,
            borderRadius: BorderRadius.card,
            borderWidth: 1,
            padding: Spacing.md,
        },
        operationValue: {
            color: theme.textPrimary,
            fontSize: 22,
            fontWeight: '800',
            fontVariant: ['tabular-nums'],
        },
        operationLabel: {
            color: theme.textSecondary,
            fontSize: 12,
            marginTop: 2,
        },
        inventoryCard: {
            backgroundColor: theme.surface,
            borderColor: theme.border,
            borderRadius: BorderRadius.card,
            borderWidth: 1,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.lg,
            padding: Spacing.md,
        },
        inventoryRow: {
            flexDirection: 'row',
            flexWrap: 'wrap',
            gap: Spacing.sm,
        },
        inventoryText: {
            color: theme.textSecondary,
            fontSize: 12,
            width: '47%',
        },
        payoutText: {
            color: theme.textPrimary,
            fontSize: 13,
            fontWeight: '700',
            marginTop: Spacing.md,
            fontVariant: ['tabular-nums'],
        },
        onboardingCard: {
            backgroundColor: theme.secondarySurface,
            borderColor: theme.border,
            borderRadius: BorderRadius.card,
            borderWidth: 1,
            marginHorizontal: Spacing.base,
            marginTop: Spacing.lg,
            padding: Spacing.md,
        },
        onboardingTitle: {
            color: theme.textPrimary,
            fontSize: 14,
            fontWeight: '800',
        },
        onboardingText: {
            color: theme.textSecondary,
            fontSize: 12,
            lineHeight: 18,
            marginTop: 4,
        },
        quickActionsSection: {
            marginTop: Spacing.lg,
            paddingHorizontal: Spacing.base,
        },
        sectionHeading: {
            fontSize: 16,
            fontWeight: '700',
            color: theme.textPrimary,
            marginBottom: Spacing.sm,
        },
        quickActionsRow: {
            flexDirection: 'row',
            gap: Spacing.sm,
        },
        actionCard: {
            flex: 1,
            backgroundColor: theme.surface,
            borderRadius: BorderRadius.card,
            padding: Spacing.base,
            alignItems: 'center',
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.subtle,
        },
        actionIconCircle: {
            width: 44,
            height: 44,
            borderRadius: 22,
            alignItems: 'center',
            justifyContent: 'center',
            marginBottom: 8,
        },
        actionCardLabel: {
            fontSize: 12,
            fontWeight: '700',
            color: theme.textPrimary,
            textAlign: 'center',
        },
        recentBookingsSection: {
            marginTop: Spacing.lg,
            paddingHorizontal: Spacing.base,
        },
        emptyText: {
            color: theme.textMuted,
            paddingVertical: Spacing.lg,
            textAlign: 'center',
        },
        recentHeaderRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: Spacing.sm,
        },
        seeAllText: {
            fontSize: 13,
            color: theme.textPrimary,
            fontWeight: '600',
            textDecorationLine: 'underline',
        },
        recentBookingCard: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.surface,
            borderRadius: BorderRadius.card,
            padding: Spacing.md,
            marginBottom: Spacing.sm,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.subtle,
        },
        recentRefRow: {
            flexDirection: 'row',
            alignItems: 'center',
            marginBottom: 4,
        },
        recentRefText: {
            fontSize: 13,
            fontWeight: '700',
            color: theme.textPrimary,
            marginRight: 8,
        },
        confirmedPill: {
            backgroundColor: theme.successBg,
            paddingHorizontal: 7,
            paddingVertical: 2,
            borderRadius: BorderRadius.full,
        },
        confirmedPillText: {
            fontSize: 10,
            fontWeight: '700',
            color: theme.successFg,
        },
        recentGuestName: {
            fontSize: 14,
            fontWeight: '600',
            color: theme.textPrimary,
        },
        recentDates: {
            fontSize: 12,
            color: theme.textMuted,
            marginTop: 2,
        },
    });
