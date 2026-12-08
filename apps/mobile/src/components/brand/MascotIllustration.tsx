import React, { useEffect, useRef, useState } from 'react';
import {
    AccessibilityInfo,
    Animated,
    Image,
    ImageSourcePropType,
    ImageStyle,
    StyleProp,
    StyleSheet,
    ViewStyle,
} from 'react-native';
import {
    MobileMascotId,
    resolveMobileMascot,
} from '../../config/mascotAssets';

const MOBILE_MASCOT_SOURCES: Record<MobileMascotId, ImageSourcePropType> = {
    welcome: require('../../../assets/mascot/welcome.png'),
    'search-empty': require('../../../assets/mascot/search-empty.png'),
    'wishlist-empty': require('../../../assets/mascot/wishlist-empty.png'),
    'bookings-empty': require('../../../assets/mascot/bookings-empty.png'),
    'booking-confirmed': require('../../../assets/mascot/booking-confirmed.png'),
    'booking-upcoming': require('../../../assets/mascot/booking-upcoming.png'),
    'stay-checked-in': require('../../../assets/mascot/stay-checked-in.png'),
    'stay-completed': require('../../../assets/mascot/stay-completed.png'),
    'partner-onboarding': require('../../../assets/mascot/partner-onboarding.png'),
    'partner-listing': require('../../../assets/mascot/partner-listing.png'),
    'partner-checkin': require('../../../assets/mascot/partner-checkin.png'),
    'customer-support': require('../../../assets/mascot/customer-support.png'),
    'reviews-empty': require('../../../assets/mascot/reviews-empty.png'),
    'notifications-clear': require('../../../assets/mascot/notifications-clear.png'),
    'security-shield': require('../../../assets/mascot/security-shield.png'),
    'verified-success': require('../../../assets/mascot/verified-success.png'),
    'referral-star': require('../../../assets/mascot/referral-star.png'),
    offline: require('../../../assets/mascot/offline.png'),
    'error-not-found': require('../../../assets/mascot/error-not-found.png'),
    'error-server': require('../../../assets/mascot/error-server.png'),
};

type MascotSize = 'sm' | 'md' | 'lg';

export interface MascotIllustrationProps {
    variant: MobileMascotId | (string & {});
    size?: MascotSize;
    maxWidth?: number;
    maxHeight?: number;
    decorative?: boolean;
    accessibilityLabel?: string;
    style?: StyleProp<ViewStyle>;
    imageStyle?: StyleProp<ImageStyle>;
}

const SIZE_WIDTH_MAP: Record<MascotSize, number> = {
    sm: 112,
    md: 156,
    lg: 204,
};

export function MascotIllustration({
    variant,
    size = 'md',
    maxWidth,
    maxHeight,
    decorative,
    accessibilityLabel,
    style,
    imageStyle,
}: MascotIllustrationProps) {
    const spec = resolveMobileMascot(variant);
    const source = MOBILE_MASCOT_SOURCES[spec.id];
    const [failed, setFailed] = useState(false);
    const fadeAnim = useRef(new Animated.Value(1)).current;

    useEffect(() => {
        let mounted = true;
        AccessibilityInfo.isReduceMotionEnabled()
            .then((reduced) => {
                if (!mounted || reduced) {
                    fadeAnim.setValue(1);
                    return;
                }
                fadeAnim.setValue(0.01);
                Animated.timing(fadeAnim, {
                    toValue: 1,
                    duration: 220,
                    useNativeDriver: true,
                }).start();
            })
            .catch(() => {
                if (mounted) {
                    fadeAnim.setValue(1);
                }
            });

        return () => {
            mounted = false;
        };
    }, [fadeAnim, spec.id]);

    if (failed) {
        return null;
    }

    const aspectRatio = spec.width / spec.height;
    let width = maxWidth ?? SIZE_WIDTH_MAP[size];
    let height = Math.round(width / aspectRatio);

    if (maxHeight && height > maxHeight) {
        height = maxHeight;
        width = Math.round(height * aspectRatio);
    }

    const isDecorative = decorative ?? spec.decorativeByDefault;

    return (
        <Animated.View
            style={[
                styles.wrapper,
                { width, height, opacity: fadeAnim },
                style,
            ]}
            accessible={!isDecorative}
            accessibilityRole={isDecorative ? undefined : 'image'}
            accessibilityLabel={
                isDecorative ? undefined : accessibilityLabel || spec.defaultAlt
            }
            accessibilityElementsHidden={isDecorative}
            importantForAccessibility={
                isDecorative ? 'no-hide-descendants' : 'yes'
            }
        >
            <Image
                source={source}
                style={[{ width, height }, imageStyle]}
                resizeMode="contain"
                onError={() => setFailed(true)}
            />
        </Animated.View>
    );
}

const styles = StyleSheet.create({
    wrapper: {
        alignItems: 'center',
        justifyContent: 'center',
    },
});
