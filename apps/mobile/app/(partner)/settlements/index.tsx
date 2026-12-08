import React, { useCallback, useEffect, useMemo, useState } from 'react';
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
import { useRouter } from 'expo-router';
import { useIsFocused } from '@react-navigation/native';
import {
    Wallet,
    ChevronLeft,
    CheckCircle2,
    Clock,
    AlertCircle,
    ChevronRight,
} from 'lucide-react-native';
import { OwnerApi } from '../../../src/api/owner';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { useAuth } from '../../../src/auth/AuthContext';
import { BorderRadius, Shadows, Spacing } from '../../../src/theme/spacing';
import { MalonPalette, type SemanticTheme } from '../../../src/theme/tokens';
import { useAppTheme } from '../../../src/theme/ThemeContext';
import {
    OwnerFinancialSummary,
    SettlementDetail,
} from '../../../src/api/types';

function formatSettlementDate(raw?: string | null): string {
    if (!raw) {
        return 'Pending Schedule';
    }
    const parsed = new Date(raw);
    if (Number.isNaN(parsed.getTime())) {
        return raw;
    }
    return parsed.toLocaleDateString('en-IN', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
}

const TABS = [
    { id: 'all', label: 'All' },
    { id: 'settled', label: 'Settled' },
    { id: 'transfer_pending', label: 'Disbursing' },
    { id: 'approved', label: 'Approved' },
    { id: 'on_hold', label: 'On Hold' },
    { id: 'failed', label: 'Failed' },
];

export default function PartnerSettlementsScreen() {
    const router = useRouter();
    const isFocused = useIsFocused();
    const { theme, isDark } = useAppTheme();
    const styles = useMemo(() => createStyles(theme, isDark), [theme, isDark]);
    const { token, authState, sessionEpoch } = useAuth();
    const [settlements, setSettlements] = useState<SettlementDetail[]>([]);
    const [summary, setSummary] = useState<OwnerFinancialSummary | null>(null);
    const [activeTab, setActiveTab] = useState('all');
    const [currentPage, setCurrentPage] = useState(1);
    const [lastPage, setLastPage] = useState(1);
    const [loading, setLoading] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    const isGuest = !token || authState !== 'owner_authenticated';

    const loadFinances = useCallback(
        async (page = 1) => {
            if (page > 1 && loadingMore) {
                return;
            }
            try {
                if (page === 1) {
                    setLoading(true);
                } else {
                    setLoadingMore(true);
                }
                setErrorMessage(null);
                const [res, sumRes] = await Promise.all([
                    OwnerApi.getSettlements(page, {
                        status: activeTab !== 'all' ? activeTab : undefined,
                    }),
                    page === 1
                        ? OwnerApi.getFinancialSummary().catch(() => null)
                        : Promise.resolve(null),
                ]);
                const incoming = res.data ?? [];
                setSettlements((prev) =>
                    page === 1 ? incoming : [...prev, ...incoming],
                );
                setCurrentPage(res.meta?.current_page ?? page);
                setLastPage(res.meta?.last_page ?? 1);
                if (sumRes?.data) {
                    setSummary(sumRes.data);
                }
            } catch {
                if (page === 1) {
                    setErrorMessage(
                        'Unable to load your settlements. Please try again.',
                    );
                    setSettlements([]);
                }
            } finally {
                setLoading(false);
                setLoadingMore(false);
            }
        },
        [activeTab, loadingMore],
    );

    useEffect(() => {
        if (isGuest) {
            setSettlements([]);
            setSummary(null);
            setErrorMessage(null);
            return;
        }
        if (isFocused) {
            void loadFinances(1);
        }
    }, [isGuest, isFocused, sessionEpoch, loadFinances]);

    const filteredSettlements = settlements;

    if (!token || authState !== 'owner_authenticated') {
        return (
            <SafeAreaView style={styles.container}>
                <View style={styles.plumHeader}>
                    <View style={styles.headerTopRow}>
                        <TouchableOpacity
                            onPress={() => router.back()}
                            activeOpacity={0.8}
                        >
                            <ChevronLeft
                                size={24}
                                color={MalonPalette.ivory}
                            />
                        </TouchableOpacity>
                        <Text style={styles.headerTitle}>Settlements</Text>
                        <View style={{ width: 24 }} />
                    </View>
                </View>
                <ExceptionalState
                    type="auth-required"
                    title="Partner Access Required"
                    description="Please sign in to your partner account to view earnings, financial breakdowns, and withdrawal history."
                    actionLabel="Sign In as Partner"
                    onAction={() => router.push('/(auth)/owner-login')}
                />
            </SafeAreaView>
        );
    }

    return (
        <SafeAreaView style={styles.container}>
            {errorMessage ? (
                <View style={{ flex: 1 }}>
                    <View style={styles.plumHeader}>
                        <View style={styles.headerTopRow}>
                            <TouchableOpacity
                                onPress={() => router.back()}
                                activeOpacity={0.8}
                            >
                                <ChevronLeft
                                    size={24}
                                    color={MalonPalette.ivory}
                                />
                            </TouchableOpacity>
                            <Text style={styles.headerTitle}>Settlements</Text>
                            <View style={{ width: 24 }} />
                        </View>
                    </View>
                    <View style={styles.errorContainer}>
                        <AlertCircle size={48} color={theme.errorFg} />
                        <Text style={styles.errorTitle}>
                            Unable to Load Settlements
                        </Text>
                        <Text style={styles.errorSubtitle}>{errorMessage}</Text>
                        <TouchableOpacity
                            style={styles.retryBtn}
                            onPress={() => void loadFinances(1)}
                        >
                            <Text style={styles.retryBtnText}>Try Again</Text>
                        </TouchableOpacity>
                    </View>
                </View>
            ) : loading ? (
                <View style={styles.loadingContainer}>
                    <ActivityIndicator
                        size="large"
                        color={theme.primaryAction}
                    />
                </View>
            ) : (
                <ScrollView
                    showsVerticalScrollIndicator={false}
                    contentContainerStyle={styles.scrollContent}
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            colors={[theme.primaryAction]}
                            tintColor={theme.primaryAction}
                            onRefresh={() => {
                                if (!isGuest) {
                                    setRefreshing(true);
                                    setErrorMessage(null);
                                    void loadFinances(1).then(() =>
                                        setRefreshing(false),
                                    );
                                }
                            }}
                        />
                    }
                >
                    {/* Curved Charcoal Header */}
                    <View style={styles.plumHeader}>
                        <View style={styles.headerTopRow}>
                            <TouchableOpacity
                                onPress={() => router.back()}
                                activeOpacity={0.8}
                            >
                                <ChevronLeft
                                    size={24}
                                    color={MalonPalette.ivory}
                                />
                            </TouchableOpacity>
                            <Text style={styles.headerTitle}>
                                Settlement Overview
                            </Text>
                            <View style={{ width: 24 }} />
                        </View>
                        {summary && (
                            <View
                                style={{
                                    flexDirection: 'row',
                                    marginTop: Spacing.base,
                                    gap: Spacing.sm,
                                }}
                            >
                                <View
                                    style={{
                                        flex: 1,
                                        backgroundColor:
                                            'rgba(249,246,241,0.12)',
                                        borderRadius: BorderRadius.lg,
                                        padding: Spacing.sm,
                                    }}
                                >
                                    <Text
                                        style={{
                                            fontSize: 11,
                                            color: MalonPalette.sand,
                                        }}
                                    >
                                        Total Settled
                                    </Text>
                                    <Text
                                        style={{
                                            fontSize: 16,
                                            fontWeight: '800',
                                            color: MalonPalette.ivory,
                                            marginTop: 2,
                                            fontVariant: ['tabular-nums'],
                                        }}
                                    >
                                        ₹
                                        {(
                                            (summary.total_settled_paise ??
                                                summary.lifetime_settled_paise ??
                                                summary.settlements
                                                    ?.total_settled_amount_minor ??
                                                0) / 100
                                        ).toLocaleString('en-IN')}
                                    </Text>
                                </View>
                                <View
                                    style={{
                                        flex: 1,
                                        backgroundColor:
                                            'rgba(249,246,241,0.12)',
                                        borderRadius: BorderRadius.lg,
                                        padding: Spacing.sm,
                                    }}
                                >
                                    <Text
                                        style={{
                                            fontSize: 11,
                                            color: MalonPalette.sand,
                                        }}
                                    >
                                        Pending Payouts
                                    </Text>
                                    <Text
                                        style={{
                                            fontSize: 16,
                                            fontWeight: '800',
                                            color: MalonPalette.ivory,
                                            marginTop: 2,
                                            fontVariant: ['tabular-nums'],
                                        }}
                                    >
                                        ₹
                                        {(
                                            (summary.pending_payout_paise ??
                                                summary.pending_settlement_paise ??
                                                summary.settlements
                                                    ?.pending_settlement_amount_minor ??
                                                0) / 100
                                        ).toLocaleString('en-IN')}
                                    </Text>
                                </View>
                            </View>
                        )}
                    </View>

                    {/* Settlement History Section */}
                    <View style={styles.historySection}>
                        <View style={styles.historyHeaderRow}>
                            <Text style={styles.historyHeading}>
                                Settlement History
                            </Text>
                            <ScrollView
                                horizontal
                                showsHorizontalScrollIndicator={false}
                                contentContainerStyle={styles.historyTabsRow}
                            >
                                {TABS.map((tab) => {
                                    const isSelected = activeTab === tab.id;
                                    return (
                                        <TouchableOpacity
                                            key={tab.id}
                                            style={[
                                                styles.historyTab,
                                                isSelected &&
                                                    styles.historyTabActive,
                                            ]}
                                            onPress={() => setActiveTab(tab.id)}
                                        >
                                            <Text
                                                style={[
                                                    styles.historyTabText,
                                                    isSelected &&
                                                        styles.historyTabTextActive,
                                                ]}
                                            >
                                                {tab.label}
                                            </Text>
                                        </TouchableOpacity>
                                    );
                                })}
                            </ScrollView>
                        </View>

                        {filteredSettlements.length === 0 ? (
                            <View style={styles.emptyContainer}>
                                <Wallet size={42} color={theme.textMuted} />
                                <Text style={styles.emptyTitle}>
                                    No Matching Settlements
                                </Text>
                                <Text style={styles.emptySubtitle}>
                                    Statements will appear here once stays
                                    complete checkout review.
                                </Text>
                            </View>
                        ) : null}

                        {filteredSettlements.map((item) => {
                            const netMinor =
                                item.net_settlement_amount_minor ??
                                item.net_payable_minor ??
                                0;
                            const st = (item.status || '').toLowerCase();
                            const isSettled =
                                st === 'settled' ||
                                st === 'completed' ||
                                st === 'processed';
                            return (
                                <TouchableOpacity
                                    key={item.id}
                                    style={styles.historyCard}
                                    activeOpacity={0.85}
                                    onPress={() =>
                                        router.push(
                                            `/(partner)/settlements/${item.settlement_reference}` as any,
                                        )
                                    }
                                    accessibilityRole="button"
                                    accessibilityLabel={`View settlement statement ${item.settlement_reference}`}
                                >
                                    <View style={styles.historyLeft}>
                                        <View
                                            style={[
                                                styles.historyCheckCircle,
                                                !isSettled && {
                                                    backgroundColor:
                                                        theme.warningBg,
                                                },
                                            ]}
                                        >
                                            {isSettled ? (
                                                <CheckCircle2
                                                    size={16}
                                                    color={theme.successFg}
                                                />
                                            ) : (
                                                <Clock
                                                    size={16}
                                                    color={theme.warningFg}
                                                />
                                            )}
                                        </View>
                                        <View style={{ marginLeft: 10 }}>
                                            <Text style={styles.historyDate}>
                                                {formatSettlementDate(
                                                    item.settled_at ||
                                                        item.period_end,
                                                )}
                                            </Text>
                                            <Text style={styles.historyRef}>
                                                Ref: {item.settlement_reference}
                                            </Text>
                                        </View>
                                    </View>

                                    <View
                                        style={[
                                            styles.historyRight,
                                            {
                                                flexDirection: 'row',
                                                alignItems: 'center',
                                                gap: 8,
                                            },
                                        ]}
                                    >
                                        <View
                                            style={{ alignItems: 'flex-end' }}
                                        >
                                            <Text style={styles.historyAmount}>
                                                ₹
                                                {(
                                                    netMinor / 100
                                                ).toLocaleString('en-IN')}
                                            </Text>
                                            <View
                                                style={[
                                                    styles.settledBadge,
                                                    !isSettled && {
                                                        backgroundColor:
                                                            theme.warningBg,
                                                    },
                                                ]}
                                            >
                                                <Text
                                                    style={[
                                                        styles.settledBadgeText,
                                                        !isSettled && {
                                                            color: theme.warningFg,
                                                        },
                                                    ]}
                                                >
                                                    {item.status_label ||
                                                        item.status}
                                                </Text>
                                            </View>
                                        </View>
                                        <ChevronRight
                                            size={16}
                                            color={theme.textMuted}
                                        />
                                    </View>
                                </TouchableOpacity>
                            );
                        })}

                        {currentPage < lastPage ? (
                            <TouchableOpacity
                                style={[
                                    styles.retryBtn,
                                    {
                                        alignSelf: 'center',
                                        marginTop: Spacing.md,
                                        minHeight: 44,
                                        justifyContent: 'center',
                                    },
                                ]}
                                disabled={loadingMore}
                                accessibilityRole="button"
                                accessibilityLabel="Load older settlement statements"
                                onPress={() =>
                                    void loadFinances(currentPage + 1)
                                }
                            >
                                <Text style={styles.retryBtnText}>
                                    {loadingMore
                                        ? 'Loading...'
                                        : 'Load Older Statements'}
                                </Text>
                            </TouchableOpacity>
                        ) : null}
                    </View>
                </ScrollView>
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
        scrollContent: {
            paddingBottom: Spacing.xxl,
        },
        loadingContainer: {
            flex: 1,
            alignItems: 'center',
            justifyContent: 'center',
        },
        plumHeader: {
            backgroundColor: isDark ? theme.surface : MalonPalette.charcoal,
            borderBottomWidth: isDark ? 1 : 0,
            borderBottomColor: theme.border,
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
        },
        headerTitle: {
            fontSize: 18,
            fontWeight: '800',
            color: MalonPalette.ivory,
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
        emptyContainer: {
            flex: 1,
            alignItems: 'center',
            justifyContent: 'center',
            padding: Spacing.xl,
            backgroundColor: theme.background,
        },
        emptyTitle: {
            fontSize: 18,
            fontWeight: '800',
            color: theme.textPrimary,
            marginTop: Spacing.md,
            textAlign: 'center',
        },
        emptySubtitle: {
            fontSize: 13,
            color: theme.textSecondary,
            marginTop: 4,
            textAlign: 'center',
            maxWidth: 280,
        },
        historySection: {
            marginHorizontal: Spacing.base,
            marginTop: Spacing.lg,
        },
        historyHeaderRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            marginBottom: Spacing.md,
        },
        historyHeading: {
            fontSize: 16,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        historyTabsRow: {
            flexDirection: 'row',
            gap: 6,
        },
        historyTab: {
            paddingHorizontal: 8,
            paddingVertical: 4,
            borderRadius: BorderRadius.pill,
            backgroundColor: theme.surfaceSubtle,
            borderWidth: 1,
            borderColor: theme.border,
        },
        historyTabActive: {
            backgroundColor: theme.primaryAction,
            borderColor: theme.primaryAction,
        },
        historyTabText: {
            fontSize: 11,
            color: theme.textSecondary,
            fontWeight: '600',
        },
        historyTabTextActive: {
            color: theme.primaryActionText,
            fontWeight: '700',
        },
        historyCard: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            backgroundColor: theme.surface,
            padding: Spacing.md,
            borderRadius: BorderRadius.card,
            marginBottom: Spacing.sm,
            borderWidth: 1,
            borderColor: theme.border,
            ...Shadows.subtle,
        },
        historyLeft: {
            flexDirection: 'row',
            alignItems: 'center',
        },
        historyCheckCircle: {
            width: 32,
            height: 32,
            borderRadius: 16,
            backgroundColor: theme.successBg,
            alignItems: 'center',
            justifyContent: 'center',
        },
        historyDate: {
            fontSize: 13,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        historyRef: {
            fontSize: 11,
            color: theme.textMuted,
        },
        historyRight: {
            alignItems: 'flex-end',
        },
        historyAmount: {
            fontSize: 14,
            fontWeight: '800',
            color: theme.textPrimary,
            fontVariant: ['tabular-nums'],
        },
        settledBadge: {
            backgroundColor: theme.successBg,
            paddingHorizontal: 6,
            paddingVertical: 2,
            borderRadius: BorderRadius.full,
            marginTop: 2,
        },
        settledBadgeText: {
            fontSize: 10,
            fontWeight: '700',
            color: theme.successFg,
        },
    });
