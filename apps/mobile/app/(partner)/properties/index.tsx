import React, {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import {
    ActivityIndicator,
    FlatList,
    Image,
    Modal,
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
import { OwnerApi } from '../../../src/api/owner';
import { MascotIllustration } from '../../../src/components/brand/MascotIllustration';
import { PhysicalRoom, PropertyDetail } from '../../../src/api/types';
import { Badge } from '../../../src/components/Badge';
import { CategoryBadge } from '../../../src/components/CategoryBadge';
import {
    CanonicalCategorySlug,
    getCategoryDisplayName,
    normalizeCategorySlug,
} from '../../../src/constants/categories';
import { BorderRadius, Spacing } from '../../../src/theme/spacing';
import { type SemanticTheme } from '../../../src/theme/tokens';
import { useAppTheme } from '../../../src/theme/ThemeContext';
import { Typography } from '../../../src/theme/typography';
import { StayTimingBadge } from '../../../src/components/StayTimingBadge';
import { AppHeader } from '../../../src/components/AppHeader';
import { ExceptionalState } from '../../../src/components/ExceptionalState';
import { useAuth } from '../../../src/auth/AuthContext';

import {
    BedDouble,
    Building2,
    Calendar,
    Camera,
    DoorClosed,
    Edit2,
    Home,
    IndianRupee,
    MapPin,
    Plus,
    Sparkles,
    Users,
    X,
} from 'lucide-react-native';

export default function PartnerPropertiesScreen() {
    const router = useRouter();
    const isFocused = useIsFocused();
    const { theme } = useAppTheme();
    const styles = useMemo(() => createStyles(theme), [theme]);
    const {
        token,
        authState,
        isLoading: authLoading,
        sessionEpoch,
    } = useAuth();
    const [properties, setProperties] = useState<PropertyDetail[]>([]);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [activeCategoryFilter, setActiveCategoryFilter] = useState<
        'all' | CanonicalCategorySlug
    >('all');
    const [isUnauthenticated, setIsUnauthenticated] = useState(false);

    // Physical Rooms Modal State
    const [selectedPropertyForRooms, setSelectedPropertyForRooms] =
        useState<PropertyDetail | null>(null);
    const [physicalRooms, setPhysicalRooms] = useState<PhysicalRoom[]>([]);
    const [loadingRooms, setLoadingRooms] = useState(false);
    const [roomsError, setRoomsError] = useState('');

    const handleOpenRooms = async (property: PropertyDetail) => {
        setSelectedPropertyForRooms(property);
        setRoomsError('');
        setLoadingRooms(true);
        try {
            const res = await OwnerApi.getPropertyRooms(property.id);
            if (res.data) {
                setPhysicalRooms(res.data);
            }
        } catch (e: any) {
            setRoomsError(
                e.message || 'Failed to retrieve physical room list.',
            );
        } finally {
            setLoadingRooms(false);
        }
    };

    const handleCloseRooms = () => {
        setSelectedPropertyForRooms(null);
        setPhysicalRooms([]);
        setRoomsError('');
    };

    const loadSeqRef = useRef(0);

    const loadProperties = useCallback(async () => {
        if (!token || authState !== 'owner_authenticated') {
            setIsUnauthenticated(true);
            setProperties([]);
            setLoading(false);
            return;
        }
        const reqId = ++loadSeqRef.current;
        try {
            setLoading(true);
            setIsUnauthenticated(false);
            setLoadError(null);
            const res = await OwnerApi.getProperties();
            if (reqId !== loadSeqRef.current) {
                return;
            }
            if (res.data && res.data.length > 0) {
                setProperties(res.data);
            } else {
                setProperties([]);
            }
        } catch (err: unknown) {
            if (reqId !== loadSeqRef.current) {
                return;
            }
            setLoadError(
                err instanceof Error
                    ? err.message
                    : 'Unable to load your property listings.',
            );
        } finally {
            if (reqId === loadSeqRef.current) {
                setLoading(false);
            }
        }
    }, [token, authState]);

    useEffect(() => {
        if (authLoading) return;
        if (!token || authState !== 'owner_authenticated') {
            setIsUnauthenticated(true);
            setProperties([]);
            setLoadError(null);
            setLoading(false);
            return;
        }
        if (!isFocused) return;
        setIsUnauthenticated(false);
        void loadProperties();
    }, [
        token,
        authState,
        authLoading,
        isFocused,
        sessionEpoch,
        loadProperties,
    ]);

    const onRefresh = async () => {
        if (!token || authState !== 'owner_authenticated') {
            setIsUnauthenticated(true);
            setProperties([]);
            return;
        }
        setRefreshing(true);
        await loadProperties();
        setRefreshing(false);
    };

    // Compute property counts per canonical category
    const categoryCounts = useMemo(() => {
        const counts: Record<string, number> = {
            all: properties.length,
            'hostels-pg': 0,
            homestays: 0,
            'co-living': 0,
        };
        properties.forEach((p) => {
            const rawCat =
                typeof p.category === 'string'
                    ? p.category
                    : p.category?.slug || p.category?.name;
            const canonical = normalizeCategorySlug(rawCat);
            if (canonical && counts[canonical] !== undefined) {
                counts[canonical] += 1;
            }
        });
        return counts;
    }, [properties]);

    // Filter properties by selected canonical category
    const filteredProperties = useMemo(() => {
        if (activeCategoryFilter === 'all') {
            return properties;
        }
        return properties.filter((p) => {
            const rawCat =
                typeof p.category === 'string'
                    ? p.category
                    : p.category?.slug || p.category?.name;
            const canonical = normalizeCategorySlug(rawCat);
            return canonical === activeCategoryFilter;
        });
    }, [properties, activeCategoryFilter]);

    const categoryTabs = [
        {
            key: 'all' as const,
            label: 'All',
            count: categoryCounts.all,
            Icon: Sparkles,
        },
        {
            key: 'hostels-pg' as const,
            label: 'Hostels/PG',
            count: categoryCounts['hostels-pg'],
            Icon: Building2,
        },
        {
            key: 'homestays' as const,
            label: 'Homestays',
            count: categoryCounts.homestays,
            Icon: Home,
        },
        {
            key: 'co-living' as const,
            label: 'Co-Living',
            count: categoryCounts['co-living'],
            Icon: Users,
        },
    ];

    const renderPropertyCard = ({ item }: { item: PropertyDetail }) => (
        <View style={styles.card}>
            {item.cover_image_url ? (
                <Image
                    source={{ uri: item.cover_image_url }}
                    style={styles.image}
                />
            ) : (
                <View style={[styles.image, styles.placeholderImage]}>
                    <Building2 size={36} color={theme.textMuted} />
                </View>
            )}

            <View style={styles.cardContent}>
                <View style={styles.rowBetween}>
                    <CategoryBadge category={item.category} size="md" />
                    <Badge
                        label={item.status || 'Active'}
                        variant={
                            item.status === 'approved' ? 'accent' : 'secondary'
                        }
                    />
                </View>

                <Text style={styles.name}>{item.name}</Text>
                <View style={styles.addressRow}>
                    <MapPin
                        size={12}
                        color={theme.textMuted}
                        style={{ marginRight: 4 }}
                    />
                    <Text style={styles.address}>
                        {item.address_line1 || item.address_line},{' '}
                        {typeof item.city === 'string'
                            ? item.city
                            : item.city?.name || ''}
                    </Text>
                </View>

                <StayTimingBadge
                    checkIn={item.check_in_time}
                    checkOut={item.check_out_time}
                />

                {/* Meal Inclusions Summary */}
                <View style={styles.mealsSummary}>
                    <Text style={styles.mealsTitle}>Meals Provided:</Text>
                    <Text style={styles.mealsValue}>
                        {item.food_provided
                            ? [
                                  item.breakfast_included && 'Breakfast',
                                  item.lunch_included && 'Lunch',
                                  item.dinner_included && 'Dinner',
                              ]
                                  .filter(Boolean)
                                  .join(' • ') || 'Custom Meals'
                            : 'Room only / No meals'}
                    </Text>
                </View>

                {/* Room Types Breakdown */}
                <View style={styles.roomTypesBox}>
                    <Text style={styles.roomTypesTitle}>
                        Configured Categories:
                    </Text>
                    {item.room_types && item.room_types.length > 0 ? (
                        item.room_types.map((rt) => (
                            <View key={rt.id} style={styles.roomTypeRow}>
                                <Text style={styles.roomTypeName}>
                                    • {rt.name} ({rt.sharing_label})
                                </Text>
                                <Text style={styles.roomTypePrice}>
                                    ₹
                                    {(
                                        rt.price_daily_paise / 100
                                    ).toLocaleString('en-IN')}
                                    /day • {rt.pricing_basis_label} •{' '}
                                    {rt.total_rooms} physical room(s)
                                </Text>
                            </View>
                        ))
                    ) : (
                        <Text style={styles.emptyRoomsText}>
                            No room categories added yet.
                        </Text>
                    )}
                </View>

                {/* Physical Rooms Viewer Trigger */}
                <TouchableOpacity
                    testID="partner-inspect-rooms-btn"
                    style={styles.viewRoomsBtn}
                    onPress={() => handleOpenRooms(item)}
                    activeOpacity={0.75}
                >
                    <DoorClosed
                        size={15}
                        color={theme.textPrimary}
                        style={{ marginRight: 6 }}
                    />
                    <Text style={styles.viewRoomsBtnText}>
                        Inspect Physical Rooms
                    </Text>
                </TouchableOpacity>

                {/* Partner Management Actions Bar */}
                <View style={styles.cardActionsGrid}>
                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/edit` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <Edit2 size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Edit</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/room-types` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <BedDouble size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Categories</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/rooms` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <DoorClosed size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Rooms</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/pricing` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <IndianRupee size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Pricing</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/availability` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <Calendar size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Blocks</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/media` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <Camera size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Photos</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                        style={styles.actionChip}
                        onPress={() =>
                            router.push(
                                `/(partner)/properties/${item.id}/amenities` as any,
                            )
                        }
                        activeOpacity={0.8}
                    >
                        <Sparkles size={13} color={theme.textPrimary} />
                        <Text style={styles.actionChipText}>Amenities</Text>
                    </TouchableOpacity>
                </View>
            </View>
        </View>
    );

    if (
        !authLoading &&
        (isUnauthenticated || !token || authState !== 'owner_authenticated')
    ) {
        return (
            <SafeAreaView style={styles.container}>
                <AppHeader
                    title="Properties"
                    subtitle="Manage verified accommodations"
                    variant="plum"
                />
                <ExceptionalState
                    type="auth-required"
                    title="Partner Access Required"
                    description="Please sign in to your partner account to view, edit, and configure your property listings."
                    actionLabel="Sign In as Partner"
                    onAction={() => router.push('/(auth)/owner-login')}
                />
            </SafeAreaView>
        );
    }

    return (
        <SafeAreaView style={styles.container}>
            {/* Curved Plum Header with Add Property action */}
            <AppHeader
                title="My Properties"
                subtitle={`${properties.length} active stays`}
                variant="plum"
                rightAction={
                    <TouchableOpacity
                        testID="partner-add-property-btn"
                        style={styles.addPropertyBtn}
                        onPress={() =>
                            router.push('/(partner)/properties/create')
                        }
                        activeOpacity={0.8}
                    >
                        <Plus size={18} color={theme.primaryActionText} />
                    </TouchableOpacity>
                }
            />

            {/* Category Filter Tabs */}
            <View style={styles.filterSection}>
                <ScrollView
                    horizontal
                    showsHorizontalScrollIndicator={false}
                    contentContainerStyle={styles.filterTabsContainer}
                >
                    {categoryTabs.map((tab) => {
                        const isSelected = activeCategoryFilter === tab.key;
                        const IconComponent = tab.Icon;
                        return (
                            <TouchableOpacity
                                key={tab.key}
                                activeOpacity={0.8}
                                onPress={() => setActiveCategoryFilter(tab.key)}
                                style={[
                                    styles.filterTab,
                                    isSelected && styles.filterTabActive,
                                ]}
                            >
                                <IconComponent
                                    size={13}
                                    color={
                                        isSelected
                                            ? theme.primaryActionText
                                            : theme.textSecondary
                                    }
                                    style={{ marginRight: 5 }}
                                />
                                <Text
                                    style={[
                                        styles.filterTabText,
                                        isSelected &&
                                            styles.filterTabTextActive,
                                    ]}
                                >
                                    {tab.label}
                                </Text>
                                <View
                                    style={[
                                        styles.countBadge,
                                        isSelected && styles.countBadgeActive,
                                    ]}
                                >
                                    <Text
                                        style={[
                                            styles.countBadgeText,
                                            isSelected &&
                                                styles.countBadgeTextActive,
                                        ]}
                                    >
                                        {tab.count}
                                    </Text>
                                </View>
                            </TouchableOpacity>
                        );
                    })}
                </ScrollView>
            </View>

            {loading && !refreshing ? (
                <View style={styles.center}>
                    <ActivityIndicator
                        size="large"
                        color={theme.primaryAction}
                    />
                    <Text style={styles.loadingText}>
                        Loading your properties...
                    </Text>
                </View>
            ) : loadError && properties.length === 0 ? (
                <ExceptionalState
                    type="no-internet"
                    title="Unable to Load Properties"
                    description={loadError}
                    actionLabel="Retry"
                    onAction={loadProperties}
                />
            ) : (
                <FlatList
                    data={filteredProperties}
                    keyExtractor={(item: any) => item.id.toString()}
                    renderItem={renderPropertyCard}
                    contentContainerStyle={styles.listContent}
                    refreshControl={
                        <RefreshControl
                            refreshing={refreshing}
                            onRefresh={onRefresh}
                            colors={[theme.primaryAction]}
                            tintColor={theme.primaryAction}
                        />
                    }
                    ListEmptyComponent={
                        <View style={styles.emptyContainer}>
                            <MascotIllustration
                                variant="partner-listing"
                                size="md"
                                decorative
                                style={{ marginBottom: Spacing.sm }}
                            />
                            <Text style={styles.emptyTitle}>
                                {activeCategoryFilter !== 'all'
                                    ? `No ${getCategoryDisplayName(activeCategoryFilter)} listed`
                                    : 'No properties listed'}
                            </Text>
                            <Text style={styles.emptySubtitle}>
                                {activeCategoryFilter !== 'all'
                                    ? `You have not registered any ${getCategoryDisplayName(activeCategoryFilter)} properties. Switch categories or add a new property.`
                                    : 'Create your first property draft to configure rooms, pricing, and submit for MalonStays verification.'}
                            </Text>
                            <TouchableOpacity
                                style={[
                                    styles.viewRoomsBtn,
                                    {
                                        marginTop: Spacing.md,
                                        paddingHorizontal: Spacing.lg,
                                    },
                                ]}
                                onPress={() =>
                                    router.push('/(partner)/properties/create')
                                }
                                accessibilityRole="button"
                            >
                                <Plus
                                    size={15}
                                    color={theme.textPrimary}
                                    style={{ marginRight: 6 }}
                                />
                                <Text style={styles.viewRoomsBtnText}>
                                    Add New Property
                                </Text>
                            </TouchableOpacity>
                        </View>
                    }
                />
            )}

            {/* Physical Rooms Viewer Modal */}
            <Modal
                visible={Boolean(selectedPropertyForRooms)}
                transparent
                animationType="slide"
                onRequestClose={handleCloseRooms}
            >
                <View style={styles.modalOverlay}>
                    <View style={styles.modalContent}>
                        <View style={styles.modalHeader}>
                            <View style={{ flex: 1 }}>
                                <Text style={styles.modalTitle}>
                                    Physical Room Inventory
                                </Text>
                                <Text
                                    style={styles.modalSubtitle}
                                    numberOfLines={1}
                                >
                                    {selectedPropertyForRooms?.name}
                                </Text>
                            </View>
                            <TouchableOpacity
                                onPress={handleCloseRooms}
                                hitSlop={{
                                    top: 10,
                                    bottom: 10,
                                    left: 10,
                                    right: 10,
                                }}
                            >
                                <X size={20} color={theme.textSecondary} />
                            </TouchableOpacity>
                        </View>

                        {roomsError ? (
                            <View style={styles.modalErrorBox}>
                                <Text style={styles.modalErrorText}>
                                    {roomsError}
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
                                    color={theme.primaryAction}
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
                        ) : physicalRooms.length === 0 ? (
                            <View
                                style={{
                                    padding: Spacing.xl,
                                    alignItems: 'center',
                                }}
                            >
                                <Text style={styles.emptyRoomsText}>
                                    No physical rooms configured yet for this
                                    property.
                                </Text>
                            </View>
                        ) : (
                            <ScrollView
                                showsVerticalScrollIndicator={false}
                                style={{ maxHeight: 400 }}
                            >
                                <View
                                    style={{
                                        gap: Spacing.xs,
                                        paddingBottom: Spacing.md,
                                    }}
                                >
                                    {physicalRooms.map((room) => (
                                        <View
                                            key={room.id}
                                            style={styles.roomItemCard}
                                        >
                                            <View style={{ flex: 1 }}>
                                                <View
                                                    style={{
                                                        flexDirection: 'row',
                                                        alignItems: 'center',
                                                    }}
                                                >
                                                    <Text
                                                        style={
                                                            styles.roomItemNumber
                                                        }
                                                    >
                                                        Room {room.room_number}
                                                    </Text>
                                                    {room.floor !== null &&
                                                    room.floor !== undefined ? (
                                                        <Text
                                                            style={
                                                                styles.roomItemFloor
                                                            }
                                                        >
                                                            (Floor {room.floor})
                                                        </Text>
                                                    ) : null}
                                                </View>
                                                <Text
                                                    style={styles.roomItemMeta}
                                                >
                                                    {room.room_type_name ||
                                                        'Standard Category'}
                                                </Text>
                                                {room.current_allocation
                                                    ?.guest_name ? (
                                                    <Text
                                                        style={
                                                            styles.roomAllocationMeta
                                                        }
                                                    >
                                                        Guest:{' '}
                                                        {
                                                            room
                                                                .current_allocation
                                                                .guest_name
                                                        }{' '}
                                                        • Dep:{' '}
                                                        {
                                                            room
                                                                .current_allocation
                                                                .check_out_date
                                                        }
                                                    </Text>
                                                ) : null}
                                            </View>
                                            <View
                                                style={{
                                                    alignItems: 'flex-end',
                                                }}
                                            >
                                                {room.is_occupied ? (
                                                    <View
                                                        style={
                                                            styles.occupiedBadge
                                                        }
                                                    >
                                                        <Text
                                                            style={
                                                                styles.occupiedBadgeText
                                                            }
                                                        >
                                                            Occupied
                                                        </Text>
                                                    </View>
                                                ) : (
                                                    <View
                                                        style={
                                                            styles.availableBadge
                                                        }
                                                    >
                                                        <Text
                                                            style={
                                                                styles.availableBadgeText
                                                            }
                                                        >
                                                            Available
                                                        </Text>
                                                    </View>
                                                )}
                                            </View>
                                        </View>
                                    ))}
                                </View>
                            </ScrollView>
                        )}
                    </View>
                </View>
            </Modal>
        </SafeAreaView>
    );
}

const createStyles = (theme: SemanticTheme) =>
    StyleSheet.create({
        container: {
            flex: 1,
            backgroundColor: theme.background,
        },
        topBar: {
            flexDirection: 'row',
            alignItems: 'center',
            justifyContent: 'space-between',
            paddingHorizontal: Spacing.base,
            paddingTop: Spacing.sm,
            paddingBottom: Spacing.xs,
            backgroundColor: theme.surface,
        },
        topBarTitle: {
            fontSize: Typography.fontSize.base,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        topBarSubtitle: {
            fontSize: Typography.fontSize.xs,
            color: theme.textMuted,
            marginTop: 1,
        },
        addPropertyBtn: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.primaryAction,
            paddingHorizontal: Spacing.md,
            paddingVertical: 6,
            borderRadius: BorderRadius.md,
        },
        addPropertyBtnText: {
            fontSize: Typography.fontSize.xs,
            fontWeight: '700',
            color: theme.primaryActionText,
            marginLeft: 4,
        },
        cardActionsGrid: {
            flexDirection: 'row',
            flexWrap: 'wrap',
            gap: Spacing.xs,
            marginTop: Spacing.md,
            paddingTop: Spacing.sm,
            borderTopWidth: 1,
            borderTopColor: theme.divider,
        },
        actionChip: {
            flexDirection: 'row',
            alignItems: 'center',
            minHeight: 44,
            paddingHorizontal: Spacing.sm,
            paddingVertical: 5,
            borderRadius: BorderRadius.sm,
            borderWidth: 1,
            borderColor: theme.border,
            backgroundColor: theme.surfaceSubtle,
        },
        actionChipText: {
            fontSize: Typography.fontSize.xs,
            fontWeight: '600',
            color: theme.textPrimary,
            marginLeft: 4,
        },
        filterSection: {
            backgroundColor: theme.surface,
            borderBottomWidth: 1,
            borderBottomColor: theme.border,
            paddingVertical: Spacing.sm,
        },
        filterTabsContainer: {
            paddingHorizontal: Spacing.md,
            gap: Spacing.xs,
        },
        filterTab: {
            flexDirection: 'row',
            alignItems: 'center',
            backgroundColor: theme.surfaceSubtle,
            paddingHorizontal: Spacing.md,
            paddingVertical: 7,
            borderRadius: BorderRadius.full,
            borderWidth: 1,
            borderColor: theme.border,
        },
        filterTabActive: {
            backgroundColor: theme.primaryAction,
            borderColor: theme.primaryAction,
        },
        filterTabText: {
            fontSize: Typography.fontSize.xs,
            fontWeight: '700',
            color: theme.textSecondary,
        },
        filterTabTextActive: {
            color: theme.primaryActionText,
        },
        countBadge: {
            backgroundColor: theme.secondarySurface,
            paddingHorizontal: 6,
            paddingVertical: 1,
            borderRadius: BorderRadius.full,
            marginLeft: 6,
        },
        countBadgeActive: {
            backgroundColor: theme.isDark
                ? 'rgba(46, 42, 38, 0.25)'
                : 'rgba(249, 246, 241, 0.22)',
        },
        countBadgeText: {
            fontSize: 10,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        countBadgeTextActive: {
            color: theme.primaryActionText,
        },
        listContent: {
            padding: Spacing.md,
            paddingBottom: Spacing.xxl,
        },
        card: {
            backgroundColor: theme.surface,
            borderRadius: BorderRadius.card,
            marginBottom: Spacing.md,
            borderWidth: 1,
            borderColor: theme.border,
            overflow: 'hidden',
        },
        image: {
            width: '100%',
            height: 160,
            backgroundColor: theme.surfaceSubtle,
        },
        placeholderImage: {
            alignItems: 'center',
            justifyContent: 'center',
        },
        cardContent: {
            padding: Spacing.md,
        },
        rowBetween: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
        },
        name: {
            ...Typography.titleSmall,
            color: theme.textPrimary,
            marginTop: Spacing.xs,
        },
        addressRow: {
            flexDirection: 'row',
            alignItems: 'center',
            marginTop: 2,
            marginBottom: 4,
        },
        address: {
            ...Typography.bodySmall,
            color: theme.textSecondary,
        },
        mealsSummary: {
            backgroundColor: theme.surfaceSubtle,
            padding: Spacing.sm,
            borderRadius: BorderRadius.sm,
            marginVertical: Spacing.xs,
        },
        mealsTitle: {
            ...Typography.labelSmall,
            color: theme.textPrimary,
            fontSize: 11,
        },
        mealsValue: {
            ...Typography.bodySmall,
            color: theme.textSecondary,
            fontWeight: '600',
            marginTop: 2,
        },
        roomTypesBox: {
            borderTopWidth: 1,
            borderTopColor: theme.divider,
            paddingTop: Spacing.sm,
            marginTop: Spacing.xs,
        },
        roomTypesTitle: {
            ...Typography.labelSmall,
            color: theme.textPrimary,
            marginBottom: 4,
        },
        roomTypeRow: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            marginBottom: 2,
        },
        roomTypeName: {
            ...Typography.bodySmall,
            color: theme.textSecondary,
        },
        roomTypePrice: {
            ...Typography.bodySmall,
            color: theme.textSecondary,
            fontWeight: '600',
            fontVariant: ['tabular-nums'],
        },
        emptyRoomsText: {
            ...Typography.bodySmall,
            color: theme.textMuted,
            fontStyle: 'italic',
        },
        center: {
            flex: 1,
            justifyContent: 'center',
            alignItems: 'center',
            padding: Spacing.xl,
        },
        loadingText: {
            ...Typography.bodyMedium,
            color: theme.textSecondary,
            marginTop: Spacing.md,
        },
        emptyContainer: {
            alignItems: 'center',
            paddingVertical: Spacing.xxl,
            paddingHorizontal: Spacing.xl,
        },
        emptyTitle: {
            ...Typography.titleMedium,
            color: theme.textPrimary,
        },
        emptySubtitle: {
            ...Typography.bodyMedium,
            color: theme.textMuted,
            textAlign: 'center',
            marginTop: Spacing.xs,
        },
        viewRoomsBtn: {
            flexDirection: 'row',
            alignItems: 'center',
            justifyContent: 'center',
            backgroundColor: theme.surfaceSubtle,
            borderWidth: 1,
            borderColor: theme.border,
            borderRadius: BorderRadius.md,
            paddingVertical: Spacing.sm,
            marginTop: Spacing.md,
        },
        viewRoomsBtnText: {
            fontSize: Typography.fontSize.xs,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        modalOverlay: {
            flex: 1,
            backgroundColor: theme.overlay,
            justifyContent: 'flex-end',
        },
        modalContent: {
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
            alignItems: 'flex-start',
            marginBottom: Spacing.md,
            paddingBottom: Spacing.xs,
            borderBottomWidth: 1,
            borderBottomColor: theme.divider,
        },
        modalTitle: {
            ...Typography.titleMedium,
            color: theme.textPrimary,
            fontWeight: '800',
        },
        modalSubtitle: {
            ...Typography.bodySmall,
            color: theme.textMuted,
            marginTop: 2,
        },
        modalErrorBox: {
            backgroundColor: theme.errorBg,
            padding: Spacing.sm,
            borderRadius: BorderRadius.sm,
            borderWidth: 1,
            borderColor: theme.errorBorder,
            marginBottom: Spacing.sm,
        },
        modalErrorText: {
            fontSize: 12,
            color: theme.errorFg,
            fontWeight: '600',
        },
        roomItemCard: {
            flexDirection: 'row',
            justifyContent: 'space-between',
            alignItems: 'center',
            padding: Spacing.md,
            borderRadius: BorderRadius.sm,
            backgroundColor: theme.surfaceSubtle,
            borderWidth: 1,
            borderColor: theme.border,
        },
        roomItemNumber: {
            fontSize: 14,
            fontWeight: '700',
            color: theme.textPrimary,
        },
        roomItemFloor: {
            fontSize: 12,
            color: theme.textSecondary,
            marginLeft: 6,
        },
        roomItemMeta: {
            fontSize: 12,
            color: theme.textMuted,
            marginTop: 2,
        },
        roomAllocationMeta: {
            fontSize: 11,
            color: theme.successFg,
            fontWeight: '600',
            marginTop: 3,
        },
        occupiedBadge: {
            backgroundColor: theme.errorBg,
            paddingHorizontal: 8,
            paddingVertical: 3,
            borderRadius: 6,
        },
        occupiedBadgeText: {
            fontSize: 11,
            fontWeight: '700',
            color: theme.errorFg,
        },
        availableBadge: {
            backgroundColor: theme.successBg,
            paddingHorizontal: 8,
            paddingVertical: 3,
            borderRadius: 6,
        },
        availableBadgeText: {
            fontSize: 11,
            fontWeight: '700',
            color: theme.successFg,
        },
    });
