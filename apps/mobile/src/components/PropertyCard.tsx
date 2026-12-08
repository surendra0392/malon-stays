import React, { useState } from 'react';
import { Image, StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import {
    CheckCircle2,
    Star,
    MapPin,
    Heart,
    Building2,
} from 'lucide-react-native';
import { PropertyCard as PropertyCardType } from '../api/types';
import { resolveApiOrigin } from '../api/client';
import {
    formatPropertyDistance,
    resolveStartingPrice,
} from '../utils/discovery';
import { useAppTheme } from '../theme/ThemeContext';
import { MalonPalette } from '../theme/tokens';
import { Colors } from '../theme/colors';
import { BorderRadius, Shadows, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';
import { CategoryBadge } from './CategoryBadge';

interface Props {
    property: PropertyCardType;
    onPress: () => void;
    isWishlisted?: boolean;
    onToggleWishlist?: (propertyId: number) => void;
}

const PROPERTY_IMAGE_HEIGHT = 190;
const WISHLIST_BUTTON_SIZE = 48;

export const PropertyCard = React.memo(function PropertyCard({
    property,
    onPress,
    isWishlisted = false,
    onToggleWishlist,
}: Props) {
    const { theme } = useAppTheme();
    const [localWishlisted, setLocalWishlisted] = useState(isWishlisted);
    const effectiveWishlisted = onToggleWishlist
        ? isWishlisted
        : localWishlisted;

    const startingPrice = resolveStartingPrice(property);
    const distanceText = formatPropertyDistance(property);

    const baseUrl = resolveApiOrigin();

    const rawImage = property.cover_image_url || '';

    const imageUri = rawImage.startsWith('http')
        ? rawImage
        : rawImage
          ? `${baseUrl}${rawImage.startsWith('/') ? '' : '/'}${rawImage}`
          : null;

    const hasReviews =
        property.rating_average > 0 && property.reviews_count > 0;

    return (
        <View
            style={[
                styles.container,
                {
                    backgroundColor: theme.surface,
                    borderColor: theme.border,
                },
            ]}
        >
            <TouchableOpacity
                activeOpacity={0.9}
                onPress={onPress}
                testID={`property-card-${property.id}`}
                accessibilityLabel={`View property ${property.name}`}
                accessibilityRole="button"
            >
                <View
                    style={[
                        styles.imageContainer,
                        { backgroundColor: theme.surfaceSubtle },
                    ]}
                >
                    {imageUri ? (
                        <Image
                            source={{ uri: imageUri }}
                            style={styles.image}
                            resizeMode="cover"
                        />
                    ) : (
                        <View style={styles.imagePlaceholder}>
                            <Building2 size={44} color={theme.textMuted} />
                        </View>
                    )}
                    {property.is_verified ? (
                        <View
                            style={[
                                styles.verifiedBadge,
                                { backgroundColor: theme.successBg },
                            ]}
                        >
                            <CheckCircle2
                                size={12}
                                color={theme.successFg}
                                style={styles.badgeIcon}
                            />
                            <Text
                                style={[
                                    styles.verifiedText,
                                    { color: theme.successFg },
                                ]}
                            >
                                Verified
                            </Text>
                        </View>
                    ) : null}
                    {hasReviews ? (
                        <View style={styles.ratingBadge}>
                            <Star
                                size={11}
                                color={MalonPalette.sand}
                                fill={MalonPalette.sand}
                                style={styles.badgeIcon}
                            />
                            <Text style={styles.ratingText}>
                                {property.rating_average.toFixed(1)}
                            </Text>
                        </View>
                    ) : null}
                </View>

                <View style={styles.details}>
                    <View style={styles.categoryLocalityRow}>
                        <CategoryBadge category={property.category} size="sm" />
                        <View style={styles.localityRow}>
                            <MapPin
                                size={12}
                                color={theme.textSecondary}
                                style={{ marginRight: 3 }}
                            />
                            <Text
                                style={[
                                    styles.locality,
                                    { color: theme.textSecondary },
                                ]}
                                numberOfLines={1}
                            >
                                {property.locality ||
                                    property.city?.name ||
                                    'Location not provided'}
                                {distanceText ? ` • ${distanceText}` : ''}
                            </Text>
                        </View>
                    </View>

                    <View style={styles.titleRatingRow}>
                        <Text
                            numberOfLines={1}
                            style={[styles.name, { color: theme.textPrimary }]}
                        >
                            {property.name}
                        </Text>
                        {hasReviews ? (
                            <Text
                                style={[
                                    styles.reviewsCountText,
                                    { color: theme.textMuted },
                                ]}
                            >
                                ({property.reviews_count} reviews)
                            </Text>
                        ) : null}
                    </View>

                    <View style={styles.amenityChipsRow}>
                        {property.food_provided ? (
                            <View
                                style={[
                                    styles.amenityChip,
                                    {
                                        backgroundColor: theme.surfaceSubtle,
                                        borderColor: theme.border,
                                    },
                                ]}
                            >
                                <Text
                                    style={[
                                        styles.amenityChipText,
                                        { color: theme.textSecondary },
                                    ]}
                                >
                                    Food available
                                </Text>
                            </View>
                        ) : null}
                    </View>

                    <View
                        style={[styles.footer, { borderTopColor: theme.divider }]}
                    >
                        <View>
                            {startingPrice ? (
                                <Text
                                    style={[
                                        styles.price,
                                        { color: theme.textPrimary },
                                    ]}
                                >
                                    {startingPrice.formatted}
                                    <Text
                                        style={[
                                            styles.priceUnit,
                                            { color: theme.textSecondary },
                                        ]}
                                    >
                                        {' '}
                                        / {startingPrice.unit}
                                    </Text>
                                </Text>
                            ) : (
                                <Text
                                    style={[
                                        styles.priceUnavailable,
                                        { color: theme.textMuted },
                                    ]}
                                >
                                    Price unavailable
                                </Text>
                            )}
                        </View>

                        {property.booking_eligible !== false ? (
                            <View
                                style={[
                                    styles.bookNowButton,
                                    { backgroundColor: theme.primaryAction },
                                ]}
                            >
                                <Text
                                    style={[
                                        styles.bookNowButtonText,
                                        {
                                            color: theme.primaryActionText,
                                        },
                                    ]}
                                >
                                    Book Now
                                </Text>
                            </View>
                        ) : null}
                    </View>
                </View>
            </TouchableOpacity>
            <TouchableOpacity
                accessibilityLabel={
                    effectiveWishlisted
                        ? `Remove ${property.name} from wishlist`
                        : `Add ${property.name} to wishlist`
                }
                accessibilityRole="button"
                style={styles.wishlistButton}
                activeOpacity={0.8}
                onPress={() => {
                    setLocalWishlisted(!localWishlisted);
                    onToggleWishlist?.(property.id);
                }}
            >
                <Heart
                    size={16}
                    color={effectiveWishlisted ? Colors.rose : Colors.white}
                    fill={
                        effectiveWishlisted
                            ? Colors.rose
                            : 'rgba(0, 0, 0, 0.35)'
                    }
                />
            </TouchableOpacity>
        </View>
    );
});

const styles = StyleSheet.create({
    container: {
        borderRadius: BorderRadius.card,
        overflow: 'hidden',
        borderWidth: 1,
        marginBottom: Spacing.base,
        ...Shadows.card,
    },
    imageContainer: {
        height: PROPERTY_IMAGE_HEIGHT,
        position: 'relative',
    },
    image: {
        width: '100%',
        height: '100%',
    },
    imagePlaceholder: {
        width: '100%',
        height: '100%',
        alignItems: 'center',
        justifyContent: 'center',
    },
    verifiedBadge: {
        position: 'absolute',
        top: Spacing.md,
        left: Spacing.md,
        paddingHorizontal: Spacing.sm,
        paddingVertical: 4,
        borderRadius: BorderRadius.full,
        flexDirection: 'row',
        alignItems: 'center',
    },
    badgeIcon: {
        marginRight: 4,
    },
    verifiedText: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 11,
    },
    ratingBadge: {
        position: 'absolute',
        top: Spacing.md,
        right: Spacing.md,
        backgroundColor: MalonPalette.charcoal,
        paddingHorizontal: Spacing.sm,
        paddingVertical: 4,
        borderRadius: BorderRadius.full,
        flexDirection: 'row',
        alignItems: 'center',
        ...Shadows.subtle,
    },
    ratingText: {
        color: MalonPalette.ivory,
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 11,
        fontVariant: [...Typography.fontVariant.tabular],
    },
    wishlistButton: {
        position: 'absolute',
        top: PROPERTY_IMAGE_HEIGHT - WISHLIST_BUTTON_SIZE - Spacing.sm,
        right: Spacing.sm,
        backgroundColor: 'rgba(46, 42, 38, 0.72)',
        width: WISHLIST_BUTTON_SIZE,
        height: WISHLIST_BUTTON_SIZE,
        borderRadius: BorderRadius.full,
        alignItems: 'center',
        justifyContent: 'center',
    },
    details: {
        padding: Spacing.base,
    },
    categoryLocalityRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.xs,
    },
    localityRow: {
        flexDirection: 'row',
        alignItems: 'center',
    },
    locality: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 12,
    },
    titleRatingRow: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        marginBottom: 6,
    },
    name: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 17,
        flex: 1,
        marginRight: 6,
    },
    reviewsCountText: {
        fontFamily: Typography.fontFamily.body,
        fontSize: 12,
    },
    amenityChipsRow: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: 6,
        marginBottom: Spacing.md,
    },
    amenityChip: {
        paddingHorizontal: 8,
        paddingVertical: 4,
        borderRadius: BorderRadius.sm,
        borderWidth: 1,
    },
    amenityChipText: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 11,
    },
    footer: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        borderTopWidth: 1,
        paddingTop: Spacing.md,
    },
    price: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 17,
        fontVariant: [...Typography.fontVariant.tabular],
    },
    priceUnit: {
        fontFamily: Typography.fontFamily.body,
        fontSize: 12,
    },
    priceUnavailable: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 13,
    },
    bookNowButton: {
        paddingHorizontal: Spacing.lg,
        paddingVertical: Spacing.sm,
        borderRadius: BorderRadius.md,
        ...Shadows.subtle,
    },
    bookNowButtonText: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 13,
    },
});
