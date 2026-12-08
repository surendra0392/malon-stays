import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    ActivityIndicator,
    RefreshControl,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useIsFocused } from '@react-navigation/native';
import { useRouter } from 'expo-router';
import {
    Coins,
    Ticket,
    Share2,
    ChevronRight,
    ArrowUpRight,
    ArrowDownLeft,
    Clock,
    Sparkles,
    ShieldCheck,
    Info,
} from 'lucide-react-native';
import { RewardsApi, RewardsOverviewResponse } from '../../../src/api/rewards';
import { useAuth } from '../../../src/auth/AuthContext';
import { AppHeader } from '../../../src/components/AppHeader';
import { MascotIllustration } from '../../../src/components/brand/MascotIllustration';
import { RequireAuth } from '../../../src/components/RequireAuth';
import { Colors } from '../../../src/theme/colors';
import { BorderRadius, Spacing } from '../../../src/theme/spacing';
import { Typography } from '../../../src/theme/typography';

export default function RewardsDashboardScreen() {
    const router = useRouter();
    const isFocused = useIsFocused();
    const { token, authState, sessionEpoch } = useAuth();
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [overview, setOverview] = useState<RewardsOverviewResponse | null>(
        null,
    );
    const hasLoadedRef = useRef(false);
    const loadSeqRef = useRef(0);

    useEffect(() => {
        setOverview(null);
        setErrorMessage(null);
        hasLoadedRef.current = false;
    }, [sessionEpoch]);

    const loadRewards = useCallback(
        async (isRefresh = false) => {
            if (!token || authState !== 'customer_authenticated') {
                setLoading(false);
                setRefreshing(false);
                return;
            }
            const reqId = ++loadSeqRef.current;
            if (isRefresh) {
                setRefreshing(true);
            } else {
                setLoading(true);
            }
            setErrorMessage(null);

            try {
                const res = await RewardsApi.getOverview();
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                if (res.data) {
                    setOverview(res.data);
                    hasLoadedRef.current = true;
                } else {
                    setOverview(null);
                    hasLoadedRef.current = false;
                }
            } catch {
                if (reqId !== loadSeqRef.current) {
                    return;
                }
                setErrorMessage(
                    'Unable to load your rewards profile. Please try again.',
                );
                setOverview(null);
                hasLoadedRef.current = false;
            } finally {
                if (reqId === loadSeqRef.current) {
                    setLoading(false);
                    setRefreshing(false);
                }
            }
        },
        [token, authState],
    );

    useEffect(() => {
        if (isFocused) {
            void loadRewards(hasLoadedRef.current);
        }
    }, [isFocused, loadRewards, sessionEpoch]);

    if (loading && !refreshing && !overview) {
        return (
            <RequireAuth role="customer">
                <SafeAreaView style={styles.safeArea} edges={['bottom']}>
                    <AppHeader
                        title="Rewards & Points"
                        showBack
                        fallbackRoute="/(customer)/profile"
                    />
                    <View style={styles.center}>
                        <ActivityIndicator
                            size="large"
                            color={Colors.deepPlum}
                        />
                        <Text style={styles.loadingText}>
                            Loading rewards profile...
                        </Text>
                    </View>
                </SafeAreaView>
            </RequireAuth>
        );
    }

    if (errorMessage && !overview) {
        return (
            <RequireAuth role="customer">
                <SafeAreaView style={styles.safeArea} edges={['bottom']}>
                    <AppHeader
                        title="Rewards & Points"
                        showBack
                        fallbackRoute="/(customer)/profile"
                    />
                    <View style={styles.center}>
                        <Info size={40} color={Colors.textTertiary} />
                        <Text style={styles.emptyTitle}>
                            Rewards Unavailable
                        </Text>
                        <Text style={styles.emptySubtitle}>{errorMessage}</Text>
                        <TouchableOpacity
                            style={styles.retryBtn}
                            onPress={() => loadRewards(false)}
                            accessibilityRole="button"
                        >
                            <Text style={styles.retryBtnText}>Try Again</Text>
                        </TouchableOpacity>
                    </View>
                </SafeAreaView>
            </RequireAuth>
        );
    }

    const wallet = overview?.wallet;

    return (
        <RequireAuth role="customer">
            <SafeAreaView style={styles.safeArea} edges={['bottom']}>
                <AppHeader
                    title="Rewards & Points"
                    showBack
                    fallbackRoute="/(customer)/profile"
                />
                <ScrollView
                    style={styles.container}
                    contentContainerStyle={styles.contentContainer}
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            onRefresh={() => loadRewards(true)}
                            colors={[Colors.deepPlum]}
                            tintColor={Colors.deepPlum}
                        />
                    }
                >
                    {/* Hero Rewards Card */}
                    <View style={styles.heroCard}>
                        <View style={styles.heroHeader}>
                            <View style={styles.heroBadge}>
                                <Sparkles
                                    size={12}
                                    color="#F59E0B"
                                    style={{ marginRight: 4 }}
                                />
                                <Text style={styles.heroBadgeText}>
                                    MALONSTAYS LOYALTY CLUB
                                </Text>
                            </View>
                            {wallet?.point_to_inr_rate ? (
                                <Text style={styles.rateBadgeText}>
                                    1 pt = ₹{wallet.point_to_inr_rate}
                                </Text>
                            ) : null}
                        </View>

                        <Text style={styles.pointsLabel}>
                            Available Balance
                        </Text>
                        <View style={styles.pointsRow}>
                            <Coins
                                size={36}
                                color="#F59E0B"
                                style={{ marginRight: 8 }}
                            />
                            <Text style={styles.pointsNumber}>
                                {wallet
                                    ? wallet.available_points.toLocaleString(
                                          'en-IN',
                                      )
                                    : '0'}
                            </Text>
                            <Text style={styles.pointsSuffix}>pts</Text>
                        </View>

                        <Text style={styles.inrEstimateText}>
                            Approx. value: ₹
                            {wallet?.estimated_inr_value
                                ? wallet.estimated_inr_value.toFixed(2)
                                : '0.00'}{' '}
                            off next stay
                        </Text>

                        <View style={styles.walletMetaRow}>
                            <View style={styles.walletMetaItem}>
                                <Text style={styles.metaLabel}>
                                    Pending Points
                                </Text>
                                <Text style={styles.metaValue}>
                                    {wallet?.pending_points || 0} pts
                                </Text>
                            </View>
                            <View style={styles.metaDivider} />
                            <View style={styles.walletMetaItem}>
                                <Text style={styles.metaLabel}>
                                    Total Earned
                                </Text>
                                <Text style={styles.metaValue}>
                                    {wallet?.total_earned_points || 0} pts
                                </Text>
                            </View>
                        </View>
                    </View>

                    {/* Expiring Points Warning Banner */}
                    {overview?.expiring_soon_points &&
                        overview.expiring_soon_points.length > 0 && (
                            <View style={styles.expiryBanner}>
                                <Clock
                                    size={16}
                                    color="#B45309"
                                    style={{ marginRight: 8, marginTop: 2 }}
                                />
                                <View style={{ flex: 1 }}>
                                    <Text style={styles.expiryTitle}>
                                        Expiring Points Alert
                                    </Text>
                                    <Text style={styles.expiryDesc}>
                                        {
                                            overview.expiring_soon_points[0]
                                                .points
                                        }{' '}
                                        points expire on{' '}
                                        {
                                            overview.expiring_soon_points[0]
                                                .expires_at
                                        }
                                        . Use them at checkout!
                                    </Text>
                                </View>
                            </View>
                        )}

                    {/* Quick Navigation Cards */}
                    <Text style={styles.sectionHeading}>Rewards & Offers</Text>

                    <TouchableOpacity
                        style={styles.actionCard}
                        activeOpacity={0.8}
                        onPress={() =>
                            router.push('/(customer)/rewards/points' as any)
                        }
                    >
                        <View
                            style={[
                                styles.actionIconContainer,
                                { backgroundColor: '#FEF3C7' },
                            ]}
                        >
                            <Coins size={22} color="#D97706" />
                        </View>
                        <View style={styles.actionTextContainer}>
                            <Text style={styles.actionTitle}>
                                Points Wallet & Ledger
                            </Text>
                            <Text style={styles.actionSubtitle}>
                                Track available, pending, and redeemed points
                                with full audit history
                            </Text>
                        </View>
                        <ChevronRight size={18} color={Colors.gray400} />
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionCard}
                        activeOpacity={0.8}
                        onPress={() =>
                            router.push('/(customer)/rewards/referrals' as any)
                        }
                    >
                        <View
                            style={[
                                styles.actionIconContainer,
                                { backgroundColor: Colors.sand },
                            ]}
                        >
                            <Share2 size={22} color={Colors.deepPlum} />
                        </View>
                        <View style={styles.actionTextContainer}>
                            <View style={styles.titleWithBadge}>
                                <Text style={styles.actionTitle}>
                                    Refer & Earn
                                </Text>
                                {overview?.referral_profile
                                    ?.referrer_reward_points ? (
                                    <View style={styles.hotBadge}>
                                        <Text style={styles.hotBadgeText}>
                                            +
                                            {
                                                overview.referral_profile
                                                    .referrer_reward_points
                                            }{' '}
                                            PTS
                                        </Text>
                                    </View>
                                ) : null}
                            </View>
                            <Text style={styles.actionSubtitle}>
                                Invite friends to MalonStays. Both of you earn
                                points on their first completed stay!
                            </Text>
                        </View>
                        <ChevronRight size={18} color={Colors.gray400} />
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionCard}
                        activeOpacity={0.8}
                        onPress={() =>
                            router.push('/(customer)/rewards/coupons' as any)
                        }
                    >
                        <View
                            style={[
                                styles.actionIconContainer,
                                { backgroundColor: Colors.surfaceSubtle },
                            ]}
                        >
                            <Ticket size={22} color={Colors.deepPlum} />
                        </View>
                        <View style={styles.actionTextContainer}>
                            <View style={styles.titleWithBadge}>
                                <Text style={styles.actionTitle}>
                                    Available Coupons
                                </Text>
                                {overview?.active_coupons_count ? (
                                    <View
                                        style={[
                                            styles.hotBadge,
                                            { backgroundColor: Colors.sand },
                                        ]}
                                    >
                                        <Text
                                            style={[
                                                styles.hotBadgeText,
                                                { color: Colors.deepPlum },
                                            ]}
                                        >
                                            {overview.active_coupons_count}{' '}
                                            ACTIVE
                                        </Text>
                                    </View>
                                ) : null}
                            </View>
                            <Text style={styles.actionSubtitle}>
                                Explore discount codes, percentage cuts, and
                                property festival vouchers
                            </Text>
                        </View>
                        <ChevronRight size={18} color={Colors.gray400} />
                    </TouchableOpacity>

                    {/* Recent Points Activity */}
                    <View style={styles.recentSectionHeader}>
                        <Text style={styles.sectionHeading}>
                            Recent Points Activity
                        </Text>
                        <TouchableOpacity
                            onPress={() =>
                                router.push('/(customer)/rewards/points' as any)
                            }
                        >
                            <Text style={styles.viewAllText}>View All</Text>
                        </TouchableOpacity>
                    </View>

                    {loading ? (
                        <ActivityIndicator
                            size="small"
                            color={Colors.deepPlum}
                            style={{ marginVertical: 20 }}
                        />
                    ) : overview?.recent_transactions &&
                      overview.recent_transactions.length > 0 ? (
                        overview.recent_transactions.map((tx) => {
                            const isCredit = tx.direction === 'credit';
                            return (
                                <View
                                    key={tx.id}
                                    style={styles.transactionCard}
                                >
                                    <View
                                        style={[
                                            styles.txIconBox,
                                            {
                                                backgroundColor: isCredit
                                                    ? '#ECFDF5'
                                                    : '#FEF2F2',
                                            },
                                        ]}
                                    >
                                        {isCredit ? (
                                            <ArrowDownLeft
                                                size={16}
                                                color="#059669"
                                            />
                                        ) : (
                                            <ArrowUpRight
                                                size={16}
                                                color="#DC2626"
                                            />
                                        )}
                                    </View>
                                    <View
                                        style={{
                                            flex: 1,
                                            marginHorizontal: Spacing.sm,
                                        }}
                                    >
                                        <Text style={styles.txTitle}>
                                            {tx.description}
                                        </Text>
                                        <Text style={styles.txDate}>
                                            {(() => {
                                                const parsed = new Date(
                                                    tx.created_at,
                                                );
                                                if (
                                                    Number.isNaN(
                                                        parsed.getTime(),
                                                    )
                                                ) {
                                                    return tx.created_at;
                                                }
                                                return parsed.toLocaleDateString(
                                                    'en-IN',
                                                    {
                                                        day: '2-digit',
                                                        month: 'short',
                                                        year: 'numeric',
                                                    },
                                                );
                                            })()}
                                        </Text>
                                    </View>
                                    <View style={{ alignItems: 'flex-end' }}>
                                        <Text
                                            style={[
                                                styles.txPoints,
                                                {
                                                    color: isCredit
                                                        ? '#059669'
                                                        : '#DC2626',
                                                },
                                            ]}
                                        >
                                            {isCredit
                                                ? `+${Math.abs(tx.points)}`
                                                : `-${Math.abs(tx.points)}`}{' '}
                                            pts
                                        </Text>
                                        <Text style={styles.txStatus}>
                                            {tx.transaction_type_label}
                                        </Text>
                                    </View>
                                </View>
                            );
                        })
                    ) : (
                        <View style={styles.emptyCard}>
                            <MascotIllustration
                                variant="referral-star"
                                size="sm"
                                decorative
                                style={{ marginBottom: 6 }}
                            />
                            <Text style={styles.emptyText}>
                                No loyalty transactions recorded yet.
                            </Text>
                        </View>
                    )}

                    {/* How Loyalty Works Info Card */}
                    <View style={styles.infoBox}>
                        <View style={styles.infoTitleRow}>
                            <ShieldCheck
                                size={16}
                                color={Colors.deepPlum}
                                style={{ marginRight: 6 }}
                            />
                            <Text style={styles.infoTitle}>
                                MalonStays Fairness & Loyalty Guarantee
                            </Text>
                        </View>
                        <Text style={styles.infoDesc}>
                            Points are credited following verified stay
                            check-outs. When redeemed, platform promotions do
                            not reduce property partner payouts, preserving
                            quality standards across all verified stays.
                        </Text>
                    </View>
                </ScrollView>
            </SafeAreaView>
        </RequireAuth>
    );
}

const styles = StyleSheet.create({
    safeArea: {
        flex: 1,
        backgroundColor: Colors.cream,
    },
    container: {
        flex: 1,
    },
    contentContainer: {
        padding: Spacing.base,
        paddingBottom: Spacing.xxl * 2,
    },
    heroCard: {
        backgroundColor: Colors.deepPlum,
        borderRadius: BorderRadius.xl,
        padding: Spacing.lg,
        marginBottom: Spacing.base,
        elevation: 3,
        shadowColor: '#000',
        shadowOffset: { width: 0, height: 4 },
        shadowOpacity: 0.1,
        shadowRadius: 10,
    },
    heroHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.sm,
    },
    heroBadge: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: 'rgba(255, 255, 255, 0.12)',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 4,
        borderRadius: BorderRadius.full,
    },
    heroBadgeText: {
        color: '#F59E0B',
        fontSize: 10,
        fontWeight: '800',
        letterSpacing: 0.5,
    },
    rateBadgeText: {
        color: Colors.gray300,
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
    },
    pointsLabel: {
        color: Colors.gray300,
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
        marginTop: 4,
    },
    pointsRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginTop: 2,
    },
    pointsNumber: {
        color: Colors.white,
        fontSize: 34,
        fontWeight: '800',
        letterSpacing: -0.5,
    },
    pointsSuffix: {
        color: '#F59E0B',
        fontSize: Typography.fontSize.lg,
        fontWeight: '700',
        marginLeft: 4,
        marginTop: 6,
    },
    inrEstimateText: {
        color: Colors.softPeach,
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
        marginTop: 4,
    },
    walletMetaRow: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: 'rgba(255, 255, 255, 0.08)',
        borderRadius: BorderRadius.base,
        marginTop: Spacing.md,
        paddingVertical: Spacing.sm,
        paddingHorizontal: Spacing.md,
    },
    walletMetaItem: {
        flex: 1,
        alignItems: 'center',
    },
    metaDivider: {
        width: 1,
        height: 24,
        backgroundColor: 'rgba(255, 255, 255, 0.15)',
    },
    metaLabel: {
        color: Colors.gray300,
        fontSize: 11,
    },
    metaValue: {
        color: Colors.white,
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        marginTop: 2,
    },
    expiryBanner: {
        flexDirection: 'row',
        backgroundColor: '#FEF3C7',
        borderWidth: 1,
        borderColor: '#FDE68A',
        borderRadius: BorderRadius.lg,
        padding: Spacing.md,
        marginBottom: Spacing.base,
    },
    expiryTitle: {
        color: '#92400E',
        fontSize: Typography.fontSize.xs,
        fontWeight: '700',
        marginBottom: 2,
    },
    expiryDesc: {
        color: '#B45309',
        fontSize: 11,
        lineHeight: 16,
    },
    sectionHeading: {
        fontSize: Typography.fontSize.base,
        fontWeight: '800',
        color: Colors.deepPlum,
        marginBottom: Spacing.sm,
        letterSpacing: 0.3,
    },
    recentSectionHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginTop: Spacing.md,
        marginBottom: Spacing.sm,
    },
    viewAllText: {
        color: Colors.deepPlum,
        fontSize: Typography.fontSize.xs,
        fontWeight: '700',
        textDecorationLine: 'underline',
    },
    actionCard: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: Colors.white,
        borderRadius: BorderRadius.lg,
        padding: Spacing.md,
        marginBottom: Spacing.sm,
        borderWidth: 1,
        borderColor: Colors.gray200,
        shadowColor: '#000',
        shadowOffset: { width: 0, height: 1 },
        shadowOpacity: 0.03,
        shadowRadius: 4,
    },
    actionIconContainer: {
        width: 44,
        height: 44,
        borderRadius: 12,
        alignItems: 'center',
        justifyContent: 'center',
        marginRight: Spacing.md,
    },
    actionTextContainer: {
        flex: 1,
    },
    titleWithBadge: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
    },
    actionTitle: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        color: Colors.gray900,
    },
    actionSubtitle: {
        fontSize: 11,
        color: Colors.gray600,
        marginTop: 2,
        lineHeight: 15,
    },
    hotBadge: {
        backgroundColor: Colors.sand,
        paddingHorizontal: 6,
        paddingVertical: 2,
        borderRadius: 4,
    },
    hotBadgeText: {
        color: Colors.deepPlum,
        fontSize: 9,
        fontWeight: '800',
    },
    transactionCard: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: Colors.white,
        borderRadius: BorderRadius.base,
        padding: Spacing.md,
        marginBottom: Spacing.xs,
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    txIconBox: {
        width: 32,
        height: 32,
        borderRadius: BorderRadius.full,
        alignItems: 'center',
        justifyContent: 'center',
    },
    txTitle: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
        color: Colors.gray800,
    },
    txDate: {
        fontSize: 10,
        color: Colors.gray400,
        marginTop: 2,
    },
    txPoints: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '800',
    },
    txStatus: {
        fontSize: 9,
        color: Colors.gray500,
        marginTop: 2,
    },
    emptyCard: {
        backgroundColor: Colors.white,
        borderRadius: BorderRadius.base,
        padding: Spacing.lg,
        alignItems: 'center',
        justifyContent: 'center',
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    emptyText: {
        fontSize: Typography.fontSize.xs,
        color: Colors.gray500,
    },
    infoBox: {
        backgroundColor: 'rgba(46, 42, 38, 0.05)',
        borderWidth: 1,
        borderColor: 'rgba(46, 42, 38, 0.12)',
        borderRadius: BorderRadius.lg,
        padding: Spacing.md,
        marginTop: Spacing.base,
    },
    infoTitleRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginBottom: 4,
    },
    infoTitle: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '700',
        color: Colors.deepPlum,
    },
    infoDesc: {
        fontSize: 11,
        color: Colors.gray600,
        lineHeight: 16,
    },
    center: {
        flex: 1,
        justifyContent: 'center',
        alignItems: 'center',
        padding: Spacing.xl,
    },
    loadingText: {
        marginTop: Spacing.sm,
        fontSize: Typography.fontSize.sm,
        color: Colors.textSecondary,
    },
    emptyTitle: {
        fontSize: Typography.fontSize.md,
        fontWeight: '700',
        color: Colors.textPrimary,
        marginTop: Spacing.sm,
    },
    emptySubtitle: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textSecondary,
        textAlign: 'center',
        marginTop: 4,
        marginBottom: Spacing.md,
    },
    retryBtn: {
        backgroundColor: Colors.deepPlum,
        paddingHorizontal: Spacing.md,
        paddingVertical: Spacing.xs + 2,
        borderRadius: BorderRadius.md,
    },
    retryBtnText: {
        color: Colors.ivory,
        fontSize: Typography.fontSize.xs,
        fontWeight: '700',
    },
});
