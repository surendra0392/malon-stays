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
import { useRouter, useLocalSearchParams } from 'expo-router';
import { OwnerApi } from '../../../src/api/owner';
import { Badge } from '../../../src/components/Badge';
import { Button } from '../../../src/components/Button';
import { AppHeader } from '../../../src/components/AppHeader';
import { RequireAuth } from '../../../src/components/RequireAuth';
import { Colors } from '../../../src/theme/colors';
import { BorderRadius, Spacing } from '../../../src/theme/spacing';
import { Typography } from '../../../src/theme/typography';
import { SettlementDetail } from '../../../src/api/types';
import {
    AlertCircle,
    Calendar,
    CheckCircle2,
    Clock,
    Info,
    Receipt,
} from 'lucide-react-native';

export default function SettlementDetailScreen() {
    const router = useRouter();
    const { reference } = useLocalSearchParams<{ reference: string }>();

    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [statement, setStatement] = useState<SettlementDetail | null>(null);

    const loadSeqRef = useRef(0);

    const fetchStatement = useCallback(async () => {
        if (!reference) {
            setLoading(false);
            setRefreshing(false);
            setStatement(null);
            return;
        }
        const reqId = ++loadSeqRef.current;
        try {
            const res = await OwnerApi.getSettlement(reference);
            if (reqId !== loadSeqRef.current) {
                return;
            }
            if (res.data) {
                setStatement(res.data);
            } else {
                setStatement(null);
            }
        } catch {
            if (reqId !== loadSeqRef.current) {
                return;
            }
            setStatement(null);
        } finally {
            if (reqId === loadSeqRef.current) {
                setLoading(false);
                setRefreshing(false);
            }
        }
    }, [reference]);

    useEffect(() => {
        setLoading(true);
        setStatement(null);
        void fetchStatement();
    }, [fetchStatement]);

    const onRefresh = () => {
        setRefreshing(true);
        void fetchStatement();
    };

    const getStatusVariant = (
        status: string,
    ): 'success' | 'warning' | 'info' | 'error' | 'neutral' => {
        switch (status?.toLowerCase()) {
            case 'settled':
            case 'completed':
            case 'processed':
                return 'success';
            case 'pending':
            case 'processing':
                return 'warning';
            case 'failed':
                return 'error';
            default:
                return 'info';
        }
    };

    return (
        <RequireAuth role="partner">
            <SafeAreaView style={styles.container} edges={['top', 'bottom']}>
                <AppHeader
                    title="Settlement Statement"
                    subtitle={reference}
                    showBack
                    fallbackRoute="/(partner)/settlements"
                    rightElement={
                        statement?.status ? (
                            <Badge
                                variant={getStatusVariant(statement.status)}
                                size="sm"
                            >
                                {statement.status === 'settled'
                                    ? 'Settled'
                                    : statement.status_label ||
                                      statement.status.toUpperCase()}
                            </Badge>
                        ) : undefined
                    }
                />

                {loading ? (
                    <View style={styles.centered}>
                        <ActivityIndicator
                            size="large"
                            color={Colors.primary}
                        />
                        <Text style={styles.loadingText}>
                            Loading statement breakdown...
                        </Text>
                    </View>
                ) : !statement ? (
                    <View style={styles.centered}>
                        <Info size={40} color={Colors.textTertiary} />
                        <Text style={styles.emptyTitle}>
                            Statement Not Found
                        </Text>
                        <Text style={styles.emptySubtitle}>
                            Could not retrieve settlement statement details for{' '}
                            {reference}.
                        </Text>
                        <Button
                            title="Retry"
                            onPress={() => void fetchStatement()}
                            style={{ marginTop: Spacing.md }}
                        />
                        <Button
                            title="Back to Settlements"
                            variant="outline"
                            onPress={() =>
                                router.push('/(partner)/settlements')
                            }
                            style={{ marginTop: Spacing.sm }}
                        />
                    </View>
                ) : (
                    <ScrollView
                        contentContainerStyle={styles.scrollContent}
                        refreshControl={
                            <RefreshControl
                                refreshing={refreshing}
                                onRefresh={onRefresh}
                            />
                        }
                    >
                        {/* Period Banner */}
                        <View style={styles.periodBanner}>
                            <Calendar size={18} color={Colors.primary} />
                            <Text style={styles.periodText}>
                                Period: {statement.period_start} to{' '}
                                {statement.period_end}
                            </Text>
                        </View>

                        {/* Net Payout Highlight Card */}
                        <View style={styles.netCard}>
                            <Text style={styles.netLabel}>
                                Net Settlement Payout
                            </Text>
                            <Text style={styles.netAmount}>
                                ₹
                                {(
                                    (statement.net_settlement_amount_minor ||
                                        statement.net_payable_minor ||
                                        0) / 100
                                ).toLocaleString('en-IN', {
                                    minimumFractionDigits: 2,
                                })}
                            </Text>
                            {statement.provider_transfer_id ? (
                                <View style={styles.utrRow}>
                                    <CheckCircle2
                                        size={14}
                                        color={Colors.success}
                                    />
                                    <Text style={styles.utrText}>
                                        Transfer ID / UTR:{' '}
                                        {statement.provider_transfer_id}
                                        {statement.provider_status
                                            ? ` (${statement.provider_status})`
                                            : ''}
                                    </Text>
                                </View>
                            ) : (
                                <View style={styles.utrRow}>
                                    <Clock size={14} color={Colors.warning} />
                                    <Text
                                        style={[
                                            styles.utrText,
                                            { color: Colors.warning },
                                        ]}
                                    >
                                        {statement.provider_status
                                            ? `Provider Status: ${statement.provider_status}`
                                            : 'Transfer processing via Cashfree Easy Split'}
                                    </Text>
                                </View>
                            )}
                            {statement.bank_account_masked ? (
                                <View
                                    style={[
                                        styles.utrRow,
                                        { marginTop: Spacing.xs },
                                    ]}
                                >
                                    <Text style={styles.utrText}>
                                        Payout Bank:{' '}
                                        {statement.bank_account_masked}
                                        {statement.bank_ifsc
                                            ? ` · IFSC ${statement.bank_ifsc}`
                                            : ''}
                                        {statement.bank_name
                                            ? ` (${statement.bank_name})`
                                            : ''}
                                    </Text>
                                </View>
                            ) : null}
                            {statement.failure_reason ? (
                                <View
                                    style={[
                                        styles.utrRow,
                                        { marginTop: Spacing.xs },
                                    ]}
                                >
                                    <AlertCircle
                                        size={14}
                                        color={Colors.error}
                                    />
                                    <Text
                                        style={[
                                            styles.utrText,
                                            { color: Colors.error },
                                        ]}
                                    >
                                        Reason: {statement.failure_reason}
                                    </Text>
                                </View>
                            ) : null}
                        </View>

                        {/* Financial Computation Breakdown */}
                        <View style={styles.breakdownCard}>
                            <Text style={styles.sectionTitle}>
                                Payout Computation
                            </Text>

                            <View style={styles.calcRow}>
                                <Text style={styles.calcLabel}>
                                    Gross Booking Value
                                </Text>
                                <Text style={styles.calcValue}>
                                    ₹
                                    {(
                                        (statement.gross_booking_value_minor ||
                                            statement.gross_amount_minor ||
                                            0) / 100
                                    ).toLocaleString('en-IN', {
                                        minimumFractionDigits: 2,
                                    })}
                                </Text>
                            </View>

                            <View style={styles.calcRow}>
                                <Text style={styles.calcLabel}>
                                    MalonStays Platform Commission
                                </Text>
                                <Text
                                    style={[
                                        styles.calcValue,
                                        { color: Colors.error },
                                    ]}
                                >
                                    - ₹
                                    {(
                                        (statement.commission_amount_minor ||
                                            0) / 100
                                    ).toLocaleString('en-IN', {
                                        minimumFractionDigits: 2,
                                    })}
                                </Text>
                            </View>

                            <View style={styles.calcRow}>
                                <Text style={styles.calcLabel}>
                                    GST on Commission
                                    {statement.commission_tax_amount_minor === 0
                                        ? ' (Inclusive)'
                                        : ''}
                                </Text>
                                <Text
                                    style={[
                                        styles.calcValue,
                                        (statement.commission_tax_amount_minor ||
                                            0) > 0 && { color: Colors.error },
                                    ]}
                                >
                                    {(statement.commission_tax_amount_minor ||
                                        0) > 0
                                        ? `- ₹${((statement.commission_tax_amount_minor || 0) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`
                                        : '₹0.00 (Included)'}
                                </Text>
                            </View>

                            <View style={styles.calcRow}>
                                <Text style={styles.calcLabel}>
                                    TDS Withholding (Sec 393)
                                </Text>
                                <Text
                                    style={[
                                        styles.calcValue,
                                        (statement.statutory_deductions_minor ||
                                            statement.tds_amount_minor ||
                                            0) > 0 && { color: Colors.error },
                                    ]}
                                >
                                    {(statement.statutory_deductions_minor ||
                                        statement.tds_amount_minor ||
                                        0) > 0
                                        ? `- ₹${((statement.statutory_deductions_minor || statement.tds_amount_minor || 0) / 100).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`
                                        : '₹0.00 (Exempt)'}
                                </Text>
                            </View>

                            {(statement.refund_adjustments_minor || 0) +
                                (statement.relocation_adjustments_minor || 0) +
                                (statement.other_adjustments_minor || 0) >
                                0 && (
                                <View style={styles.calcRow}>
                                    <Text style={styles.calcLabel}>
                                        Refund / Relocation Adjustments
                                    </Text>
                                    <Text
                                        style={[
                                            styles.calcValue,
                                            { color: Colors.error },
                                        ]}
                                    >
                                        - ₹
                                        {(
                                            ((statement.refund_adjustments_minor ||
                                                0) +
                                                (statement.relocation_adjustments_minor ||
                                                    0) +
                                                (statement.other_adjustments_minor ||
                                                    0)) /
                                            100
                                        ).toLocaleString('en-IN', {
                                            minimumFractionDigits: 2,
                                        })}
                                    </Text>
                                </View>
                            )}

                            <View style={[styles.calcRow, styles.totalRow]}>
                                <Text style={styles.totalLabel}>
                                    Total Net Transferred
                                </Text>
                                <Text style={styles.totalValue}>
                                    ₹
                                    {(
                                        (statement.net_settlement_amount_minor ||
                                            statement.net_payable_minor ||
                                            0) / 100
                                    ).toLocaleString('en-IN', {
                                        minimumFractionDigits: 2,
                                    })}
                                </Text>
                            </View>
                        </View>

                        {/* Associated Reservations List */}
                        <View style={styles.itemsCard}>
                            <View style={styles.itemsHeader}>
                                <Receipt size={18} color={Colors.primary} />
                                <Text style={styles.sectionTitle}>
                                    Included Reservations (
                                    {statement.items?.length || 0})
                                </Text>
                            </View>

                            {!statement.items ||
                            statement.items.length === 0 ? (
                                <Text style={styles.noItemsText}>
                                    No itemized reservations recorded for this
                                    settlement period.
                                </Text>
                            ) : (
                                statement.items.map((item) => (
                                    <TouchableOpacity
                                        key={item.id}
                                        style={styles.itemRow}
                                        activeOpacity={
                                            item.booking_reference ? 0.75 : 1
                                        }
                                        onPress={() => {
                                            if (item.booking_reference) {
                                                router.push(
                                                    `/(partner)/reservations/${item.booking_reference}` as any,
                                                );
                                            }
                                        }}
                                    >
                                        <View style={styles.itemTop}>
                                            <Text style={styles.itemRef}>
                                                {item.booking_reference ||
                                                    `Booking #${item.reservation_id}`}
                                            </Text>
                                            <Text style={styles.itemNet}>
                                                ₹
                                                {(
                                                    (item.net_settlement_amount_minor ??
                                                        item.net_payable_minor ??
                                                        0) / 100
                                                ).toLocaleString('en-IN', {
                                                    minimumFractionDigits: 2,
                                                })}
                                            </Text>
                                        </View>

                                        {item.property_name && (
                                            <Text style={styles.itemProperty}>
                                                {item.property_name}
                                            </Text>
                                        )}

                                        {item.stay_dates && (
                                            <Text style={styles.itemStay}>
                                                Stay: {item.stay_dates}
                                            </Text>
                                        )}

                                        <View style={styles.itemSubCalc}>
                                            <Text style={styles.itemSubText}>
                                                Gross: ₹
                                                {(
                                                    (item.gross_booking_value_minor ??
                                                        item.gross_amount_minor ??
                                                        0) / 100
                                                ).toLocaleString('en-IN')}
                                            </Text>
                                            <Text style={styles.itemSubText}>
                                                Comm: ₹
                                                {(
                                                    (item.commission_amount_minor ||
                                                        0) / 100
                                                ).toLocaleString('en-IN')}
                                            </Text>
                                            <Text style={styles.itemSubText}>
                                                TDS: ₹
                                                {(
                                                    (item.statutory_deductions_minor ??
                                                        item.tax_deduction_minor ??
                                                        0) / 100
                                                ).toLocaleString('en-IN')}
                                            </Text>
                                        </View>
                                    </TouchableOpacity>
                                ))
                            )}
                        </View>
                    </ScrollView>
                )}
            </SafeAreaView>
        </RequireAuth>
    );
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
        backgroundColor: Colors.background,
    },
    header: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingHorizontal: Spacing.md,
        paddingVertical: Spacing.sm,
        borderBottomWidth: 1,
        borderBottomColor: Colors.border,
        backgroundColor: Colors.surface,
    },
    backButton: {
        padding: Spacing.xs,
        marginRight: Spacing.xs,
    },
    headerTitleContainer: {
        flex: 1,
    },
    headerTitle: {
        fontSize: Typography.fontSize.md,
        fontWeight: '700',
        color: Colors.textPrimary,
    },
    headerSubtitle: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textSecondary,
    },
    scrollContent: {
        padding: Spacing.md,
    },
    centered: {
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
        fontSize: Typography.fontSize.lg,
        fontWeight: '700',
        color: Colors.textPrimary,
        marginTop: Spacing.sm,
    },
    emptySubtitle: {
        fontSize: Typography.fontSize.sm,
        color: Colors.textSecondary,
        marginTop: Spacing.xs,
    },
    periodBanner: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: Spacing.xs,
        backgroundColor: Colors.surface,
        borderRadius: BorderRadius.md,
        padding: Spacing.sm,
        marginBottom: Spacing.md,
        borderWidth: 1,
        borderColor: Colors.border,
    },
    periodText: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textPrimary,
        fontWeight: '600',
    },
    netCard: {
        backgroundColor: Colors.primary,
        borderRadius: BorderRadius.lg,
        padding: Spacing.lg,
        marginBottom: Spacing.md,
    },
    netLabel: {
        fontSize: Typography.fontSize.xs,
        color: Colors.surface + 'CC',
        fontWeight: '600',
        textTransform: 'uppercase',
    },
    netAmount: {
        fontSize: Typography.fontSize.xxl,
        fontWeight: '800',
        color: Colors.surface,
        marginTop: 4,
    },
    utrRow: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 6,
        marginTop: Spacing.sm,
        backgroundColor: 'rgba(255,255,255,0.15)',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 6,
        borderRadius: BorderRadius.sm,
    },
    utrText: {
        fontSize: Typography.fontSize.xs,
        color: Colors.surface,
        fontWeight: '500',
    },
    breakdownCard: {
        backgroundColor: Colors.surface,
        borderRadius: BorderRadius.lg,
        borderWidth: 1,
        borderColor: Colors.border,
        padding: Spacing.md,
        marginBottom: Spacing.md,
    },
    sectionTitle: {
        fontSize: Typography.fontSize.md,
        fontWeight: '700',
        color: Colors.textPrimary,
        marginBottom: Spacing.sm,
    },
    calcRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        paddingVertical: 6,
    },
    calcLabel: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textSecondary,
    },
    calcValue: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
        color: Colors.textPrimary,
    },
    totalRow: {
        marginTop: Spacing.xs,
        paddingTop: Spacing.sm,
        borderTopWidth: 1,
        borderTopColor: Colors.border,
    },
    totalLabel: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        color: Colors.textPrimary,
    },
    totalValue: {
        fontSize: Typography.fontSize.md,
        fontWeight: '800',
        color: Colors.primary,
    },
    itemsCard: {
        backgroundColor: Colors.surface,
        borderRadius: BorderRadius.lg,
        borderWidth: 1,
        borderColor: Colors.border,
        padding: Spacing.md,
        marginBottom: Spacing.xl,
    },
    itemsHeader: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: Spacing.xs,
        marginBottom: Spacing.sm,
    },
    noItemsText: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textSecondary,
        paddingVertical: Spacing.sm,
    },
    itemRow: {
        paddingVertical: Spacing.sm,
        borderBottomWidth: 1,
        borderBottomColor: Colors.border + '60',
    },
    itemTop: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    itemRef: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        color: Colors.textPrimary,
    },
    itemNet: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        color: Colors.success,
    },
    itemProperty: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textSecondary,
        marginTop: 2,
    },
    itemStay: {
        fontSize: Typography.fontSize.xs,
        color: Colors.textTertiary,
        marginTop: 2,
    },
    itemSubCalc: {
        flexDirection: 'row',
        gap: Spacing.md,
        marginTop: 4,
    },
    itemSubText: {
        fontSize: 11,
        color: Colors.textTertiary,
    },
});
