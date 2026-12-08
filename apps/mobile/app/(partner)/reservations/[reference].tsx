import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    ActivityIndicator,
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
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { OwnerApi } from '../../../src/api/owner';
import { PhysicalRoom, Reservation } from '../../../src/api/types';
import { Colors } from '../../../src/theme/colors';
import { BorderRadius, Spacing } from '../../../src/theme/spacing';
import { Typography } from '../../../src/theme/typography';
import {
    filterAssignableRooms,
    formatIstDateTime,
    formatPartnerBookingAmounts,
    formatExtensionCheckoutNote,
    isReservationExtended,
    resolveFulfillmentBadge,
} from '../../../src/utils/reservationState';
import { getSafeOwnerKycSummary } from '../../../src/utils/customerKyc';
import { ReservationStatusBadge } from '../../../src/components/ReservationStatusBadge';
import { StayTimingBadge } from '../../../src/components/StayTimingBadge';
import { MealBadge } from '../../../src/components/MealBadge';
import { Button } from '../../../src/components/Button';
import { Input } from '../../../src/components/Input';
import { AppHeader } from '../../../src/components/AppHeader';
import { RequireAuth } from '../../../src/components/RequireAuth';
import {
    AlertCircle,
    Check,
    CheckCircle2,
    ClipboardList,
    DoorClosed,
    KeyRound,
    Receipt,
    UserCheck,
    UtensilsCrossed,
    X,
    Zap,
} from 'lucide-react-native';

export default function PartnerReservationDetailScreen() {
    const { reference } = useLocalSearchParams<{ reference: string }>();
    const router = useRouter();

    const [reservation, setReservation] = useState<Reservation | null>(null);
    const [loading, setLoading] = useState(true);
    const [actionLoading, setActionLoading] = useState(false);
    const [checkInNotes, setCheckInNotes] = useState('');
    const [checkOutNotes, setCheckOutNotes] = useState('');
    const [departureReason, setDepartureReason] = useState('');
    const [noShowReason, setNoShowReason] = useState('');
    const [showNoShowModal, setShowNoShowModal] = useState(false);

    // Physical Room Allocation State
    const [showAllocateModal, setShowAllocateModal] = useState(false);
    const [loadingRooms, setLoadingRooms] = useState(false);
    const [allocatingRoom, setAllocatingRoom] = useState(false);
    const [rooms, setRooms] = useState<PhysicalRoom[]>([]);
    const [selectedRoomId, setSelectedRoomId] = useState<number | null>(null);
    const [allocateError, setAllocateError] = useState('');

    const loadSeqRef = useRef(0);
    const actionInFlightRef = useRef(false);

    const loadReservation = useCallback(async () => {
        if (!reference) {
            setLoading(false);
            setReservation(null);
            return;
        }
        const reqId = ++loadSeqRef.current;
        try {
            setLoading(true);
            const res = await OwnerApi.getReservation(reference);
            if (reqId !== loadSeqRef.current) {
                return;
            }
            if (res.data) {
                setReservation(res.data);
                return;
            }
            setReservation(null);
        } catch (e: any) {
            if (reqId !== loadSeqRef.current) {
                return;
            }
            setReservation(null);
            Alert.alert(
                'Error',
                e.message || 'Failed to load booking details.',
            );
        } finally {
            if (reqId === loadSeqRef.current) {
                setLoading(false);
            }
        }
    }, [reference]);

    useEffect(() => {
        setReservation(null);
        setCheckInNotes('');
        setCheckOutNotes('');
        setDepartureReason('');
        setNoShowReason('');
        setShowNoShowModal(false);
        setShowAllocateModal(false);
        setAllocateError('');
        actionInFlightRef.current = false;
        if (reference) {
            void loadReservation();
        } else {
            setLoading(false);
        }
    }, [reference, loadReservation]);

    const executeCheckIn = async () => {
        if (!reservation || actionInFlightRef.current) return;
        actionInFlightRef.current = true;
        try {
            setActionLoading(true);
            const idempotencyKey = `checkin-${reservation.booking_reference}-${Date.now()}`;
            const res = await OwnerApi.checkInReservation(
                reservation.reference || reservation.booking_reference,
                checkInNotes.trim() || undefined,
                idempotencyKey,
            );
            if (res.data) {
                setReservation(res.data);
            } else {
                await loadReservation();
            }
            Alert.alert(
                'Guest Checked In',
                `Check-in recorded for guest ${reservation.customer_name || 'Guest'}. Room is marked occupied.`,
            );
            setCheckInNotes('');
        } catch (e: any) {
            Alert.alert(
                'Check-In Failed',
                e.message || 'Could not record check-in at this time.',
            );
        } finally {
            actionInFlightRef.current = false;
            setActionLoading(false);
        }
    };

    const handleCheckIn = () => {
        if (!reservation || actionInFlightRef.current || actionLoading) return;
        Alert.alert(
            'Confirm Guest Check-In',
            `Record front-desk arrival and key handover for ${reservation.customer_name || 'Guest'}?`,
            [
                { text: 'Cancel', style: 'cancel' },
                {
                    text: 'Confirm Check-In',
                    onPress: () => void executeCheckIn(),
                },
            ],
        );
    };

    const handleApproveEarlyCheckIn = async () => {
        if (!reservation || actionInFlightRef.current || actionLoading) return;
        actionInFlightRef.current = true;
        try {
            setActionLoading(true);
            const res = await OwnerApi.approveEarlyCheckIn(
                reservation.reference || reservation.booking_reference,
            );
            if (res.data) {
                setReservation(res.data);
            } else {
                await loadReservation();
            }
            Alert.alert(
                'Early Check-In Approved',
                'Guest arrival is approved for the requested early window. Perform physical check-in when the guest arrives.',
            );
        } catch (e: any) {
            Alert.alert(
                'Action Failed',
                e.message || 'Unable to approve early check-in.',
            );
        } finally {
            actionInFlightRef.current = false;
            setActionLoading(false);
        }
    };

    const executeCheckOut = async () => {
        if (!reservation || actionInFlightRef.current) return;
        actionInFlightRef.current = true;
        try {
            setActionLoading(true);
            const idempotencyKey = `checkout-${reservation.booking_reference}-${Date.now()}`;
            const res = await OwnerApi.checkOutReservation(
                reservation.reference || reservation.booking_reference,
                checkOutNotes.trim() || undefined,
                departureReason.trim() || undefined,
                idempotencyKey,
            );
            if (res.data) {
                setReservation(res.data);
            } else {
                await loadReservation();
            }
            Alert.alert(
                'Guest Checked Out',
                `Checkout recorded for reservation ${reservation.reference || reservation.booking_reference}. Room is now marked vacant for turnover.`,
            );
            setCheckOutNotes('');
            setDepartureReason('');
        } catch (e: any) {
            Alert.alert(
                'Checkout Failed',
                e.message || 'Could not record checkout at this time.',
            );
        } finally {
            actionInFlightRef.current = false;
            setActionLoading(false);
        }
    };

    const handleCheckOut = () => {
        if (!reservation || actionInFlightRef.current || actionLoading) return;
        Alert.alert(
            'Confirm Guest Checkout',
            `Finalize guest departure and release room for turnover?`,
            [
                { text: 'Cancel', style: 'cancel' },
                {
                    text: 'Confirm Checkout',
                    onPress: () => void executeCheckOut(),
                },
            ],
        );
    };

    const executeReportNoShow = async () => {
        if (
            !reservation ||
            actionInFlightRef.current ||
            noShowReason.trim().length < 10
        ) {
            return;
        }
        actionInFlightRef.current = true;
        try {
            setActionLoading(true);
            const idempotencyKey = `noshow-${reservation.booking_reference}-${Date.now()}`;
            const res = await OwnerApi.reportNoShow(
                reservation.reference || reservation.booking_reference,
                noShowReason.trim(),
                idempotencyKey,
            );
            if (res.data) {
                setReservation(res.data);
            } else {
                await loadReservation();
            }
            setShowNoShowModal(false);
            setNoShowReason('');
            Alert.alert(
                'No-Show Reported',
                'No-show report submitted for MalonStays operations review. Allocated room(s) remain protected pending review.',
            );
        } catch (e: any) {
            Alert.alert(
                'No-Show Failed',
                e.message || 'Could not record no-show at this time.',
            );
        } finally {
            actionInFlightRef.current = false;
            setActionLoading(false);
        }
    };

    const openAllocateModal = async () => {
        if (!reservation) return;
        setShowAllocateModal(true);
        const existingRoomId =
            reservation.physical_room_id ||
            reservation.allocations?.[0]?.property_room_id ||
            null;
        setSelectedRoomId(null);
        setRooms([]);
        setAllocateError('');

        const propId =
            reservation.property?.id ||
            reservation.property_id ||
            (reservation as any).propertyId;

        if (!propId) {
            setAllocateError(
                'Property ID is missing from reservation details.',
            );
            return;
        }

        try {
            setLoadingRooms(true);
            const res = await OwnerApi.getPropertyRooms(propId);
            const assignableRooms = filterAssignableRooms(
                res.data ?? [],
                reservation,
            );
            setRooms(assignableRooms);
            setSelectedRoomId(
                assignableRooms.some((room) => room.id === existingRoomId)
                    ? existingRoomId
                    : null,
            );
        } catch (e: any) {
            setAllocateError(
                e.message || 'Failed to retrieve property room inventory.',
            );
        } finally {
            setLoadingRooms(false);
        }
    };

    const handleAllocateRoom = async () => {
        if (!reservation || !selectedRoomId) {
            Alert.alert(
                'Selection Required',
                'Please tap on an available room to allocate.',
            );
            return;
        }

        try {
            setAllocatingRoom(true);
            setAllocateError('');
            const res = await OwnerApi.allocateRoom(
                reservation.reference || reservation.booking_reference,
                selectedRoomId,
            );

            const selectedRoom = rooms.find((r) => r.id === selectedRoomId);
            if (res.data) {
                setReservation(res.data);
            } else {
                setReservation({
                    ...reservation,
                    physical_room_id: selectedRoomId,
                    allocated_room_number:
                        selectedRoom?.room_number ||
                        reservation.allocated_room_number,
                    allocated_floor:
                        selectedRoom?.floor ?? reservation.allocated_floor,
                    physical_room: selectedRoom || reservation.physical_room,
                });
            }

            setShowAllocateModal(false);
            Alert.alert(
                'Room Allocated Successfully',
                `Room #${selectedRoom?.room_number || selectedRoomId} has been designated for this guest.`,
            );
        } catch (e: any) {
            setAllocateError(
                e.message ||
                    'Unable to allocate room. It may be currently allocated or inactive.',
            );
        } finally {
            setAllocatingRoom(false);
        }
    };

    if (loading) {
        return (
            <RequireAuth role="partner">
                <SafeAreaView style={styles.center}>
                    <ActivityIndicator size="large" color={Colors.deepPlum} />
                    <Text style={styles.loadingText}>
                        Loading booking info...
                    </Text>
                </SafeAreaView>
            </RequireAuth>
        );
    }

    if (!reservation) {
        return (
            <RequireAuth role="partner">
                <SafeAreaView style={styles.center}>
                    <Text style={styles.errorText}>
                        Reservation record not found.
                    </Text>
                    <Button
                        title="Go Back"
                        onPress={() => router.back()}
                        style={{ marginTop: Spacing.md }}
                    />
                </SafeAreaView>
            </RequireAuth>
        );
    }

    const { grossBookingValue, estimatedPayout } =
        formatPartnerBookingAmounts(reservation);

    const isConfirmed = reservation.status === 'confirmed';
    const isCheckedIn = Boolean(
        reservation.is_checked_in || reservation.checked_in_at,
    );
    const isCheckedOut = Boolean(
        reservation.is_checked_out || reservation.checked_out_at,
    );
    const isNoShow = Boolean(
        reservation.is_no_show ||
        reservation.fulfillment?.is_no_show ||
        reservation.fulfillment_status === 'no_show',
    );
    const fulfillmentBadge = resolveFulfillmentBadge(reservation);
    const allocatedTotalQty = (reservation.allocations ?? []).reduce(
        (sum, alloc) => sum + (alloc.allocated_quantity || 0),
        0,
    );
    const assignedRoomNum =
        reservation.primary_room_number ||
        reservation.allocated_room_number ||
        reservation.allocations?.[0]?.room_number ||
        reservation.physical_room?.room_number;
    const assignedFloor =
        reservation.allocated_floor ??
        reservation.allocations?.[0]?.floor_number ??
        reservation.physical_room?.floor_number ??
        reservation.physical_room?.floor;
    const isRoomAllocated = Boolean(
        allocatedTotalQty >= (reservation.quantity || 1) ||
        (reservation.is_allocated &&
            (reservation.allocations?.length ?? 0) > 0) ||
        reservation.physical_room_id,
    );

    return (
        <RequireAuth role="partner">
            <SafeAreaView style={styles.container} edges={['top', 'bottom']}>
                <AppHeader
                    title="Booking Review"
                    subtitle={
                        reservation.reference || reservation.booking_reference
                    }
                    showBack
                    fallbackRoute="/(partner)/reservations"
                />
                <KeyboardAvoidingView
                    style={{ flex: 1 }}
                    behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
                >
                    <ScrollView contentContainerStyle={styles.scrollContent}>
                        <View style={styles.contentPadding}>
                            {/* Header */}
                            <View style={styles.rowBetween}>
                                <Text style={styles.refText}>
                                    {reservation.reference}
                                </Text>
                                <ReservationStatusBadge
                                    status={reservation.status}
                                    label={reservation.status_label}
                                />
                            </View>

                            <Text style={styles.guestTitle}>
                                Guest: {reservation.customer_name || 'Customer'}
                            </Text>
                            <Text style={styles.propertyTitle}>
                                {reservation.property_name}
                            </Text>

                            {(() => {
                                const ownerKyc = getSafeOwnerKycSummary(
                                    reservation.customer_kyc,
                                );
                                return (
                                    <View
                                        style={{
                                            marginTop: 8,
                                            marginBottom: 8,
                                            padding: 10,
                                            borderRadius: 10,
                                            borderWidth: 1,
                                            borderColor: ownerKyc.verified
                                                ? '#A7F3D0'
                                                : '#E2E8F0',
                                            backgroundColor: ownerKyc.verified
                                                ? '#ECFDF5'
                                                : '#F8FAFC',
                                        }}
                                    >
                                        <View
                                            style={{
                                                flexDirection: 'row',
                                                alignItems: 'center',
                                                gap: 6,
                                            }}
                                        >
                                            {ownerKyc.verified ? (
                                                <CheckCircle2
                                                    size={15}
                                                    color={Colors.success}
                                                />
                                            ) : (
                                                <AlertCircle
                                                    size={15}
                                                    color={Colors.warning}
                                                />
                                            )}
                                            <Text
                                                style={{
                                                    fontSize: 12,
                                                    fontWeight: '700',
                                                    color: ownerKyc.verified
                                                        ? '#065F46'
                                                        : '#334155',
                                                }}
                                            >
                                                {ownerKyc.label}
                                            </Text>
                                        </View>
                                        <Text
                                            style={{
                                                fontSize: 11,
                                                color: '#475569',
                                                marginTop: 4,
                                                lineHeight: 16,
                                            }}
                                        >
                                            {ownerKyc.scopeNote}
                                        </Text>
                                    </View>
                                );
                            })()}

                            {/* Stay Timing Policy Notice */}
                            <StayTimingBadge
                                checkIn={
                                    reservation.check_in_time || '09:00:00'
                                }
                                checkOut={
                                    reservation.check_out_time || '08:00:00'
                                }
                            />

                            {/* Guest Stay Information */}
                            <View style={styles.section}>
                                <View style={styles.sectionTitleRow}>
                                    <ClipboardList
                                        size={18}
                                        color={Colors.deepPlum}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Stay Specifications
                                    </Text>
                                </View>
                                <View style={styles.infoCard}>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Room Category:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.room_type_name}
                                        </Text>
                                    </View>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Rooms Requested:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.quantity} Room(s)
                                        </Text>
                                    </View>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Guest Profile:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.guest_gender
                                                ? reservation.guest_gender
                                                      .charAt(0)
                                                      .toUpperCase() +
                                                  reservation.guest_gender.slice(
                                                      1,
                                                  )
                                                : 'Guest'}{' '}
                                            (
                                            {reservation.guest_composition_label ||
                                                (reservation.guest_composition
                                                    ? reservation.guest_composition
                                                          .charAt(0)
                                                          .toUpperCase() +
                                                      reservation.guest_composition.slice(
                                                          1,
                                                      )
                                                    : 'Standard')}
                                            )
                                        </Text>
                                    </View>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Check-in Date:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.check_in_date} (09:00
                                            AM)
                                        </Text>
                                    </View>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Checkout Date:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.check_out_date} (08:00
                                            AM)
                                            {formatExtensionCheckoutNote(
                                                reservation,
                                            )
                                                ? `\n${formatExtensionCheckoutNote(reservation)}`
                                                : ''}
                                        </Text>
                                    </View>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Duration:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {reservation.duration_quantity}{' '}
                                            {reservation.duration_type ===
                                            'daily'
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
                                    {reservation.checked_in_at ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Checked-In Time (IST):
                                            </Text>
                                            <Text
                                                style={[
                                                    styles.infoValue,
                                                    {
                                                        color: '#059669',
                                                        fontWeight: '700',
                                                    },
                                                ]}
                                            >
                                                {formatIstDateTime(
                                                    reservation.checked_in_at,
                                                )}
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.checked_out_at ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Checked-Out Time (IST):
                                            </Text>
                                            <Text
                                                style={[
                                                    styles.infoValue,
                                                    {
                                                        color: Colors.deepPlum,
                                                        fontWeight: '700',
                                                    },
                                                ]}
                                            >
                                                {formatIstDateTime(
                                                    reservation.checked_out_at,
                                                )}
                                            </Text>
                                        </View>
                                    ) : null}
                                    {isRoomAllocated ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Assigned Room:
                                            </Text>
                                            <Text
                                                style={[
                                                    styles.infoValue,
                                                    {
                                                        color: '#059669',
                                                        fontWeight: '700',
                                                    },
                                                ]}
                                            >
                                                Room #{assignedRoomNum} (Floor{' '}
                                                {assignedFloor ?? 'Main'})
                                            </Text>
                                        </View>
                                    ) : null}
                                    {reservation.cancellation_reason ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Cancellation Reason:
                                            </Text>
                                            <Text
                                                style={[
                                                    styles.infoValue,
                                                    { color: Colors.rose },
                                                ]}
                                            >
                                                {
                                                    reservation.cancellation_reason
                                                }
                                            </Text>
                                        </View>
                                    ) : null}
                                </View>
                            </View>

                            {/* Instant Stay Extensions (Read-only continuity; no partner approval needed) */}
                            {isReservationExtended(reservation) ||
                            (reservation.extensions ?? []).length > 0 ? (
                                <View style={styles.section}>
                                    <View style={styles.sectionTitleRow}>
                                        <ClipboardList
                                            size={18}
                                            color={Colors.deepPlum}
                                            style={{ marginRight: 6 }}
                                        />
                                        <Text style={styles.sectionTitle}>
                                            Instant Stay Extensions (
                                            {
                                                (reservation.extensions ?? [])
                                                    .length
                                            }
                                            )
                                        </Text>
                                    </View>
                                    <View style={styles.infoCard}>
                                        <Text
                                            style={[
                                                styles.infoLabel,
                                                { marginBottom: 8 },
                                            ]}
                                        >
                                            Confirmed extensions activate
                                            automatically on customer payment.
                                            Same room continuity applies; no
                                            partner approval is required.
                                        </Text>
                                        {(reservation.extensions ?? []).map(
                                            (ext) => (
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
                                                        · {ext.duration_label} (
                                                        {ext.status_label})
                                                    </Text>
                                                    <Text
                                                        style={styles.infoLabel}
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
                                            ),
                                        )}
                                    </View>
                                </View>
                            ) : null}

                            {/* Food Inclusions Included */}
                            <View style={styles.section}>
                                <View style={styles.sectionTitleRow}>
                                    <UtensilsCrossed
                                        size={18}
                                        color={Colors.deepPlum}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Food Obligations
                                    </Text>
                                </View>
                                <View style={styles.mealBadgesContainer}>
                                    <MealBadge
                                        meal="breakfast"
                                        included={Boolean(
                                            reservation.food_inclusions
                                                ?.breakfast ??
                                            reservation.property
                                                ?.breakfast_included ??
                                            false,
                                        )}
                                        timing={
                                            reservation.food_inclusions
                                                ?.breakfast_timing
                                        }
                                    />
                                    <MealBadge
                                        meal="lunch"
                                        included={Boolean(
                                            reservation.food_inclusions
                                                ?.lunch ??
                                            reservation.property
                                                ?.lunch_included ??
                                            false,
                                        )}
                                        timing={
                                            reservation.food_inclusions
                                                ?.lunch_timing
                                        }
                                    />
                                    <MealBadge
                                        meal="dinner"
                                        included={Boolean(
                                            reservation.food_inclusions
                                                ?.dinner ??
                                            reservation.property
                                                ?.dinner_included ??
                                            false,
                                        )}
                                        timing={
                                            reservation.food_inclusions
                                                ?.dinner_timing
                                        }
                                    />
                                </View>
                            </View>

                            {/* Financial Breakdown */}
                            <View style={styles.section}>
                                <View style={styles.sectionTitleRow}>
                                    <Receipt
                                        size={18}
                                        color={Colors.deepPlum}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Partner Financial Summary
                                    </Text>
                                </View>
                                <View style={styles.infoCard}>
                                    <View style={styles.infoRow}>
                                        <Text style={styles.infoLabel}>
                                            Gross Booking Value:
                                        </Text>
                                        <Text style={styles.infoValue}>
                                            {grossBookingValue}
                                        </Text>
                                    </View>
                                    {reservation.commission_amount_paise ? (
                                        <View style={styles.infoRow}>
                                            <Text style={styles.infoLabel}>
                                                Marketplace Commission:
                                            </Text>
                                            <Text
                                                style={[
                                                    styles.infoValue,
                                                    { color: Colors.deepPlum },
                                                ]}
                                            >
                                                - ₹
                                                {(
                                                    reservation.commission_amount_paise /
                                                    100
                                                ).toLocaleString('en-IN')}
                                            </Text>
                                        </View>
                                    ) : null}
                                    <View
                                        style={[
                                            styles.infoRow,
                                            styles.totalRow,
                                        ]}
                                    >
                                        <Text style={styles.totalLabel}>
                                            Estimated Partner Payout:
                                        </Text>
                                        <Text style={styles.totalValue}>
                                            {estimatedPayout}
                                        </Text>
                                    </View>
                                    {reservation.refunds &&
                                    reservation.refunds.length > 0 ? (
                                        <View style={{ marginTop: Spacing.sm }}>
                                            <Text style={styles.infoLabel}>
                                                Processed Refunds:
                                            </Text>
                                            {reservation.refunds.map(
                                                (refItem) => (
                                                    <View
                                                        key={refItem.id}
                                                        style={styles.infoRow}
                                                    >
                                                        <Text
                                                            style={
                                                                styles.infoLabel
                                                            }
                                                        >
                                                            {(refItem as any)
                                                                .refund_reference ||
                                                                (refItem as any)
                                                                    .reference ||
                                                                `Refund #${refItem.id}`}{' '}
                                                            ({refItem.status})
                                                        </Text>
                                                        <Text
                                                            style={[
                                                                styles.infoValue,
                                                                {
                                                                    color: Colors.rose,
                                                                },
                                                            ]}
                                                        >
                                                            ₹
                                                            {(
                                                                (refItem.amount_minor ||
                                                                    0) / 100
                                                            ).toLocaleString(
                                                                'en-IN',
                                                            )}
                                                        </Text>
                                                    </View>
                                                ),
                                            )}
                                        </View>
                                    ) : null}
                                </View>
                            </View>

                            {/* Operational Status Info */}
                            {reservation.status === 'confirmed' ? (
                                <View style={styles.actionNoteBox}>
                                    <Zap
                                        size={14}
                                        color="#059669"
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.actionNote}>
                                        Confirmed Booking: Payment verified
                                        online. Please prepare room category
                                        &ldquo;
                                        {reservation.room_type_name}&rdquo; for
                                        guest arrival.
                                    </Text>
                                </View>
                            ) : null}

                            {/* Physical Room Allocation Section */}
                            {isConfirmed ? (
                                <View style={styles.section}>
                                    <View style={styles.sectionTitleRow}>
                                        <DoorClosed
                                            size={18}
                                            color={Colors.deepPlum}
                                            style={{ marginRight: 6 }}
                                        />
                                        <Text style={styles.sectionTitle}>
                                            Physical Room Allocation
                                        </Text>
                                    </View>

                                    {isRoomAllocated ? (
                                        <View style={styles.allocationCard}>
                                            <View
                                                style={styles.allocationHeader}
                                            >
                                                <View
                                                    style={
                                                        styles.allocatedBadge
                                                    }
                                                >
                                                    <CheckCircle2
                                                        size={13}
                                                        color="#059669"
                                                        style={{
                                                            marginRight: 4,
                                                        }}
                                                    />
                                                    <Text
                                                        style={
                                                            styles.allocatedBadgeText
                                                        }
                                                    >
                                                        Allocated
                                                    </Text>
                                                </View>
                                                {isConfirmed &&
                                                !isCheckedOut ? (
                                                    <TouchableOpacity
                                                        onPress={
                                                            openAllocateModal
                                                        }
                                                        activeOpacity={0.7}
                                                    >
                                                        <Text
                                                            style={
                                                                styles.reallocateText
                                                            }
                                                        >
                                                            Change Room
                                                        </Text>
                                                    </TouchableOpacity>
                                                ) : null}
                                            </View>

                                            <View
                                                style={styles.allocationDetails}
                                            >
                                                <View
                                                    style={
                                                        styles.allocationItem
                                                    }
                                                >
                                                    <Text
                                                        style={
                                                            styles.allocationLabel
                                                        }
                                                    >
                                                        Assigned Room
                                                    </Text>
                                                    <Text
                                                        style={
                                                            styles.allocationValue
                                                        }
                                                    >
                                                        Room #
                                                        {assignedRoomNum ||
                                                            reservation.physical_room_id}
                                                    </Text>
                                                </View>
                                                <View
                                                    style={
                                                        styles.allocationItem
                                                    }
                                                >
                                                    <Text
                                                        style={
                                                            styles.allocationLabel
                                                        }
                                                    >
                                                        Floor
                                                    </Text>
                                                    <Text
                                                        style={
                                                            styles.allocationValue
                                                        }
                                                    >
                                                        Floor{' '}
                                                        {assignedFloor ??
                                                            'Main / Ground'}
                                                    </Text>
                                                </View>
                                            </View>
                                        </View>
                                    ) : (
                                        <View style={styles.unallocatedCard}>
                                            <View
                                                style={styles.unallocatedHeader}
                                            >
                                                <KeyRound
                                                    size={20}
                                                    color={Colors.deepPlum}
                                                    style={{ marginRight: 8 }}
                                                />
                                                <View style={{ flex: 1 }}>
                                                    <Text
                                                        style={
                                                            styles.unallocatedTitle
                                                        }
                                                    >
                                                        Room Not Yet Allocated
                                                    </Text>
                                                    <Text
                                                        style={
                                                            styles.unallocatedDesc
                                                        }
                                                    >
                                                        Assign a physical room
                                                        number and floor before
                                                        or during guest
                                                        check-in.
                                                    </Text>
                                                </View>
                                            </View>
                                            {isConfirmed && !isCheckedOut ? (
                                                <Button
                                                    testID="partner-assign-room-btn"
                                                    title="Assign Physical Room"
                                                    variant="primary"
                                                    size="sm"
                                                    onPress={openAllocateModal}
                                                    style={{
                                                        marginTop: Spacing.sm,
                                                    }}
                                                />
                                            ) : null}
                                        </View>
                                    )}
                                </View>
                            ) : null}

                            {/* Front-Desk Operations Panel */}
                            <View style={styles.section}>
                                <View style={styles.sectionTitleRow}>
                                    <UserCheck
                                        size={18}
                                        color={Colors.deepPlum}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.sectionTitle}>
                                        Front-Desk Actions
                                    </Text>
                                </View>

                                {isNoShow ? (
                                    <View style={styles.infoCard}>
                                        <Text
                                            style={[
                                                styles.frontDeskHeading,
                                                { color: '#92400E' },
                                            ]}
                                        >
                                            {reservation.no_show_confirmed_at ||
                                            reservation.fulfillment
                                                ?.no_show_confirmed_at
                                                ? 'No-Show Confirmed'
                                                : 'No-Show Reported'}
                                        </Text>
                                        <Text style={styles.frontDeskDesc}>
                                            {reservation.no_show_reason ||
                                                'No-show recorded for this reservation. Support & admin review applies.'}
                                        </Text>
                                    </View>
                                ) : isConfirmed &&
                                  !isCheckedIn &&
                                  !isCheckedOut ? (
                                    <View style={styles.frontDeskCard}>
                                        <Text style={styles.frontDeskHeading}>
                                            Guest Arrival & Key Handover (
                                            {fulfillmentBadge.label})
                                        </Text>
                                        <Text style={styles.frontDeskDesc}>
                                            When the guest arrives, verify
                                            identity and record check-in to mark
                                            the room occupied.
                                        </Text>
                                        {reservation.fulfillment
                                            ?.can_approve_early_check_in ? (
                                            <Button
                                                testID="partner-approve-early-checkin-btn"
                                                title="Approve Early Check-In"
                                                variant="outline"
                                                loading={actionLoading}
                                                onPress={() =>
                                                    void handleApproveEarlyCheckIn()
                                                }
                                                style={{
                                                    marginBottom: Spacing.sm,
                                                }}
                                            />
                                        ) : null}
                                        <Input
                                            testID="partner-checkin-notes-input"
                                            label="Check-In Notes (Optional)"
                                            value={checkInNotes}
                                            onChangeText={setCheckInNotes}
                                            placeholder="e.g. Room 204 allocated, keys handed over"
                                        />
                                        <Button
                                            testID="partner-checkin-btn"
                                            title="Check In Guest"
                                            loading={actionLoading}
                                            disabled={
                                                !isRoomAllocated ||
                                                reservation.fulfillment
                                                    ?.can_check_in === false
                                            }
                                            onPress={handleCheckIn}
                                            style={styles.checkInBtn}
                                        />
                                        {reservation.fulfillment
                                            ?.check_in_block_reason ? (
                                            <Text
                                                style={{
                                                    fontSize: 12,
                                                    color: Colors.dangerText,
                                                    marginTop: 6,
                                                }}
                                            >
                                                {
                                                    reservation.fulfillment
                                                        .check_in_block_reason
                                                }
                                            </Text>
                                        ) : null}
                                        {reservation.fulfillment
                                            ?.can_report_no_show ? (
                                            <Button
                                                testID="partner-report-noshow-btn"
                                                title="Report No-Show"
                                                variant="outline"
                                                size="sm"
                                                onPress={() =>
                                                    setShowNoShowModal(true)
                                                }
                                                style={{
                                                    marginTop: Spacing.sm,
                                                }}
                                            />
                                        ) : null}
                                    </View>
                                ) : isConfirmed &&
                                  isCheckedIn &&
                                  !isCheckedOut ? (
                                    <View style={styles.frontDeskCard}>
                                        <Text style={styles.frontDeskHeading}>
                                            Guest Departure & Room Turnover
                                        </Text>
                                        <Text style={styles.frontDeskDesc}>
                                            When the guest vacates the room,
                                            inspect premises, retrieve keys, and
                                            finalize checkout.
                                        </Text>
                                        {reservation.fulfillment
                                            ?.is_early_departure_now ? (
                                            <Input
                                                testID="partner-departure-reason-input"
                                                label="Early Departure Reason (Recommended)"
                                                value={departureReason}
                                                onChangeText={
                                                    setDepartureReason
                                                }
                                                placeholder="e.g. Guest departed ahead of schedule"
                                            />
                                        ) : null}
                                        <Input
                                            testID="partner-checkout-notes-input"
                                            label="Checkout Notes (Optional)"
                                            value={checkOutNotes}
                                            onChangeText={setCheckOutNotes}
                                            placeholder="e.g. Keys returned, room inspected and cleared"
                                        />
                                        <Button
                                            testID="partner-checkout-btn"
                                            title="Check Out Guest"
                                            loading={actionLoading}
                                            onPress={handleCheckOut}
                                            style={styles.checkOutBtn}
                                        />
                                    </View>
                                ) : isCheckedOut ? (
                                    <View style={styles.completedNoticeCard}>
                                        <CheckCircle2
                                            size={18}
                                            color="#059669"
                                            style={{ marginRight: 8 }}
                                        />
                                        <View style={{ flex: 1 }}>
                                            <Text
                                                style={
                                                    styles.completedNoticeHeading
                                                }
                                            >
                                                Stay Finalized & Checked Out
                                            </Text>
                                            <Text
                                                style={
                                                    styles.completedNoticeText
                                                }
                                            >
                                                Guest departure is recorded.
                                                Room is released for
                                                housekeeping and turnover.
                                            </Text>
                                        </View>
                                    </View>
                                ) : (
                                    <View style={styles.infoCard}>
                                        <Text style={styles.infoLabel}>
                                            Front-desk check-in/out is enabled
                                            once booking is confirmed. Current
                                            status:{' '}
                                            {reservation.status_label ||
                                                reservation.status}
                                            .
                                        </Text>
                                    </View>
                                )}
                            </View>
                        </View>
                    </ScrollView>
                </KeyboardAvoidingView>

                {/* Physical Room Allocation Modal */}
                <Modal
                    visible={showNoShowModal}
                    transparent
                    animationType="slide"
                    onRequestClose={() => setShowNoShowModal(false)}
                >
                    <View style={styles.modalOverlay}>
                        <View style={styles.modalContent}>
                            <View style={styles.modalHeader}>
                                <View style={{ flex: 1 }}>
                                    <Text style={styles.modalTitle}>
                                        Report Guest No-Show
                                    </Text>
                                    <Text style={styles.modalSubtitle}>
                                        Provide a clear reason (min. 10
                                        characters). Allocated rooms remain
                                        protected until MalonStays operations
                                        confirms the report.
                                    </Text>
                                </View>
                                <TouchableOpacity
                                    onPress={() => setShowNoShowModal(false)}
                                >
                                    <X size={20} color={Colors.gray600} />
                                </TouchableOpacity>
                            </View>
                            <Input
                                label="No-Show Reason"
                                value={noShowReason}
                                onChangeText={setNoShowReason}
                                placeholder="Guest did not arrive or answer calls after check-in time."
                                multiline
                            />
                            <Button
                                title="Submit No-Show Report"
                                loading={actionLoading}
                                disabled={noShowReason.trim().length < 10}
                                onPress={() => void executeReportNoShow()}
                                style={{ marginTop: Spacing.sm }}
                            />
                        </View>
                    </View>
                </Modal>

                <Modal
                    visible={showAllocateModal}
                    transparent
                    animationType="slide"
                    onRequestClose={() => setShowAllocateModal(false)}
                >
                    <View style={styles.modalOverlay}>
                        <View style={styles.modalContent}>
                            <View style={styles.modalHeader}>
                                <View style={{ flex: 1 }}>
                                    <Text style={styles.modalTitle}>
                                        Assign Physical Room
                                    </Text>
                                    <Text style={styles.modalSubtitle}>
                                        Category:{' '}
                                        {reservation.room_type_name ??
                                            reservation.room_type?.name}
                                    </Text>
                                    <Text style={styles.modalSubtitle}>
                                        Availability is checked for the stay
                                        dates when you confirm.
                                    </Text>
                                </View>
                                <TouchableOpacity
                                    onPress={() => setShowAllocateModal(false)}
                                    hitSlop={{
                                        top: 10,
                                        bottom: 10,
                                        left: 10,
                                        right: 10,
                                    }}
                                >
                                    <X size={20} color={Colors.gray600} />
                                </TouchableOpacity>
                            </View>

                            {allocateError ? (
                                <View style={styles.errorBox}>
                                    <AlertCircle
                                        size={16}
                                        color={Colors.rose}
                                        style={{ marginRight: 6 }}
                                    />
                                    <Text style={styles.errorText}>
                                        {allocateError}
                                    </Text>
                                </View>
                            ) : null}

                            {loadingRooms ? (
                                <View
                                    style={{
                                        padding: Spacing.xl,
                                        alignItems: 'center',
                                    }}
                                >
                                    <ActivityIndicator
                                        size="small"
                                        color={Colors.deepPlum}
                                    />
                                    <Text
                                        style={[
                                            styles.loadingText,
                                            { marginTop: 8 },
                                        ]}
                                    >
                                        Loading room inventory...
                                    </Text>
                                </View>
                            ) : rooms.length === 0 ? (
                                <View
                                    style={{
                                        padding: Spacing.lg,
                                        alignItems: 'center',
                                    }}
                                >
                                    <Text style={styles.emptyRoomsText}>
                                        No active rooms in this category.
                                    </Text>
                                </View>
                            ) : (
                                <ScrollView
                                    style={{ maxHeight: 320 }}
                                    showsVerticalScrollIndicator={false}
                                >
                                    <View
                                        style={{
                                            gap: Spacing.xs,
                                            paddingVertical: Spacing.xs,
                                        }}
                                    >
                                        {rooms.map((room) => {
                                            const isSelected =
                                                selectedRoomId === room.id;
                                            const isCurrent =
                                                reservation.physical_room_id ===
                                                room.id;

                                            return (
                                                <TouchableOpacity
                                                    key={room.id}
                                                    style={[
                                                        styles.roomChoiceCard,
                                                        isSelected &&
                                                            styles.roomChoiceCardSelected,
                                                    ]}
                                                    onPress={() =>
                                                        setSelectedRoomId(
                                                            room.id,
                                                        )
                                                    }
                                                    activeOpacity={0.7}
                                                >
                                                    <View style={{ flex: 1 }}>
                                                        <View
                                                            style={{
                                                                flexDirection:
                                                                    'row',
                                                                alignItems:
                                                                    'center',
                                                            }}
                                                        >
                                                            <Text
                                                                style={
                                                                    styles.roomChoiceNumber
                                                                }
                                                            >
                                                                Room{' '}
                                                                {
                                                                    room.room_number
                                                                }
                                                            </Text>
                                                            {room.floor !==
                                                                undefined &&
                                                            room.floor !==
                                                                null ? (
                                                                <Text
                                                                    style={
                                                                        styles.roomChoiceFloor
                                                                    }
                                                                >
                                                                    (Floor{' '}
                                                                    {room.floor}
                                                                    )
                                                                </Text>
                                                            ) : null}
                                                            {isCurrent ? (
                                                                <View
                                                                    style={
                                                                        styles.currentRoomTag
                                                                    }
                                                                >
                                                                    <Text
                                                                        style={
                                                                            styles.currentRoomTagText
                                                                        }
                                                                    >
                                                                        Current
                                                                    </Text>
                                                                </View>
                                                            ) : null}
                                                        </View>
                                                        <Text
                                                            style={
                                                                styles.roomChoiceMeta
                                                            }
                                                        >
                                                            {room.room_type_name ||
                                                                reservation.room_type_name ||
                                                                'Standard'}
                                                        </Text>
                                                    </View>

                                                    <View
                                                        style={{
                                                            alignItems:
                                                                'flex-end',
                                                        }}
                                                    >
                                                        {isSelected ? (
                                                            <View
                                                                style={
                                                                    styles.selectedCircle
                                                                }
                                                            >
                                                                <Check
                                                                    size={14}
                                                                    color={
                                                                        Colors.white
                                                                    }
                                                                />
                                                            </View>
                                                        ) : null}
                                                    </View>
                                                </TouchableOpacity>
                                            );
                                        })}
                                    </View>
                                </ScrollView>
                            )}

                            <Button
                                title="Confirm Room Allocation"
                                variant="primary"
                                size="md"
                                loading={allocatingRoom}
                                disabled={!selectedRoomId || loadingRooms}
                                onPress={handleAllocateRoom}
                                style={{ marginTop: Spacing.md }}
                            />
                        </View>
                    </View>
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
        paddingBottom: Spacing.xxl,
    },
    contentPadding: {
        padding: Spacing.lg,
    },
    rowBetween: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
    },
    refText: {
        ...Typography.bodySmall,
        color: Colors.gray400,
        fontWeight: '700',
    },
    guestTitle: {
        ...Typography.titleMedium,
        color: Colors.deepPlum,
        marginTop: Spacing.xs,
    },
    propertyTitle: {
        ...Typography.bodyMedium,
        color: Colors.gray600,
        marginTop: 2,
        marginBottom: Spacing.xs,
    },
    section: {
        marginTop: Spacing.lg,
        paddingTop: Spacing.md,
        borderTopWidth: 1,
        borderTopColor: Colors.gray100,
    },
    sectionTitleRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginBottom: Spacing.sm,
    },
    sectionTitle: {
        ...Typography.titleSmall,
        color: Colors.deepPlum,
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
        color: Colors.forestGreen,
        fontWeight: '800',
    },
    mealBadgesContainer: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: Spacing.sm,
    },
    actionSection: {
        marginTop: Spacing.xl,
        paddingTop: Spacing.md,
        borderTopWidth: 1,
        borderTopColor: Colors.gray200,
    },
    actionNoteBox: {
        flexDirection: 'row',
        alignItems: 'flex-start',
        backgroundColor: '#FFFBEB',
        padding: Spacing.sm,
        borderRadius: 8,
        borderWidth: 1,
        borderColor: '#FEF3C7',
        marginBottom: Spacing.md,
    },
    actionNote: {
        ...Typography.bodySmall,
        color: Colors.gray700,
        flex: 1,
        lineHeight: 18,
    },
    frontDeskCard: {
        backgroundColor: Colors.warmOffWhite,
        borderRadius: 10,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    frontDeskHeading: {
        ...Typography.labelMedium,
        color: Colors.deepPlum,
        fontWeight: '700',
        marginBottom: 4,
    },
    frontDeskDesc: {
        ...Typography.bodySmall,
        color: Colors.gray600,
        lineHeight: 18,
        marginBottom: Spacing.sm,
    },
    checkInBtn: {
        marginTop: Spacing.xs,
        backgroundColor: '#059669',
    },
    checkOutBtn: {
        marginTop: Spacing.xs,
        backgroundColor: Colors.deepPlum,
    },
    completedNoticeCard: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#F0FDF4',
        borderRadius: 8,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: '#BBF7D0',
    },
    completedNoticeHeading: {
        ...Typography.labelMedium,
        color: '#166534',
        fontWeight: '700',
        marginBottom: 2,
    },
    completedNoticeText: {
        ...Typography.bodySmall,
        color: '#15803D',
        lineHeight: 18,
    },
    center: {
        flex: 1,
        justifyContent: 'center',
        alignItems: 'center',
        padding: Spacing.xl,
    },
    loadingText: {
        ...Typography.bodyMedium,
        color: Colors.gray600,
        marginTop: Spacing.md,
    },
    errorText: {
        ...Typography.bodyMedium,
        color: Colors.dangerText,
    },
    allocationCard: {
        backgroundColor: Colors.warmOffWhite,
        borderRadius: 10,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: Colors.gray200,
    },
    allocationHeader: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.sm,
    },
    allocatedBadge: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#ECFDF5',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 3,
        borderRadius: 6,
    },
    allocatedBadgeText: {
        fontSize: 11,
        fontWeight: '700',
        color: '#059669',
    },
    reallocateText: {
        fontSize: 12,
        fontWeight: '700',
        color: Colors.deepPlum,
        textDecorationLine: 'underline',
    },
    allocationDetails: {
        flexDirection: 'row',
        gap: Spacing.lg,
    },
    allocationItem: {
        flex: 1,
    },
    allocationLabel: {
        ...Typography.bodySmall,
        color: Colors.gray500,
        marginBottom: 2,
    },
    allocationValue: {
        ...Typography.bodySmall,
        color: Colors.deepPlum,
        fontWeight: '700',
    },
    unallocatedCard: {
        backgroundColor: '#FFF7ED',
        borderRadius: 10,
        padding: Spacing.md,
        borderWidth: 1,
        borderColor: '#FFEDD5',
    },
    unallocatedHeader: {
        flexDirection: 'row',
        alignItems: 'center',
    },
    unallocatedTitle: {
        ...Typography.labelMedium,
        color: Colors.deepPlum,
        fontWeight: '700',
    },
    unallocatedDesc: {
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
    modalContent: {
        backgroundColor: Colors.white,
        borderTopLeftRadius: BorderRadius.xl,
        borderTopRightRadius: BorderRadius.xl,
        padding: Spacing.lg,
        maxHeight: '85%',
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
    errorBox: {
        flexDirection: 'row',
        alignItems: 'center',
        backgroundColor: '#FFF1F2',
        padding: Spacing.sm,
        borderRadius: 8,
        borderWidth: 1,
        borderColor: '#FFE4E6',
        marginBottom: Spacing.sm,
    },
    emptyRoomsText: {
        ...Typography.bodySmall,
        color: Colors.gray500,
    },
    roomChoiceCard: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        padding: Spacing.md,
        borderRadius: 8,
        backgroundColor: Colors.warmOffWhite,
        borderWidth: 1.5,
        borderColor: Colors.gray200,
    },
    roomChoiceCardSelected: {
        borderColor: Colors.deepPlum,
        backgroundColor: Colors.sand,
    },
    roomChoiceNumber: {
        fontSize: 14,
        fontWeight: '700',
        color: Colors.deepPlum,
    },
    roomChoiceFloor: {
        fontSize: 12,
        color: Colors.gray600,
        marginLeft: 6,
    },
    roomChoiceMeta: {
        fontSize: 12,
        color: Colors.gray500,
        marginTop: 2,
    },
    currentRoomTag: {
        backgroundColor: Colors.sand,
        paddingHorizontal: 6,
        paddingVertical: 2,
        borderRadius: 4,
        marginLeft: 6,
    },
    currentRoomTagText: {
        fontSize: 10,
        fontWeight: '700',
        color: Colors.deepPlum,
    },
    selectedCircle: {
        width: 22,
        height: 22,
        borderRadius: 11,
        backgroundColor: Colors.deepPlum,
        justifyContent: 'center',
        alignItems: 'center',
    },
});
