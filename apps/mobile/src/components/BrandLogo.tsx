import React, { useState } from 'react';
import {
    Image,
    StyleSheet,
    Text,
    View,
    type ImageSourcePropType,
    type StyleProp,
    type ViewStyle,
} from 'react-native';
import { MalonPalette } from '../theme/tokens';
import { Typography } from '../theme/typography';

const LOGO_PRIMARY: ImageSourcePropType = require('../../assets/brand/logo-primary.png');
const LOGO_LIGHT: ImageSourcePropType = require('../../assets/brand/logo-light.png');
const LOGO_DARK: ImageSourcePropType = require('../../assets/brand/logo-dark.png');
const SYMBOL_LIGHT: ImageSourcePropType = require('../../assets/brand/symbol-light.png');
const SYMBOL_DARK: ImageSourcePropType = require('../../assets/brand/symbol-dark.png');

type BrandLogoProps = {
    size?: number;
    tone?: 'light' | 'dark';
    variant?: 'primary' | 'horizontal' | 'icon';
    style?: StyleProp<ViewStyle>;
};

export function BrandLogo({
    size = 190,
    tone = 'dark',
    variant = 'horizontal',
    style,
}: BrandLogoProps) {
    const [imageFailed, setImageFailed] = useState(false);

    // 'light' tone renders light-ink artwork for dark backdrops; 'dark' renders charcoal artwork for light backdrops.
    const isLightArtworkForDarkSurface = tone === 'light';

    if (variant === 'icon') {
        const iconSize = Math.max(24, Math.round(size));
        const symbolSource = isLightArtworkForDarkSurface
            ? SYMBOL_DARK
            : SYMBOL_LIGHT;

        return (
            <View
                style={[styles.container, style]}
                accessible
                accessibilityRole="image"
                accessibilityLabel="MalonStays. Space for Every Story."
                testID={`malon-brand-logo-${tone}`}
            >
                {!imageFailed ? (
                    <Image
                        source={symbolSource}
                        style={{ width: iconSize, height: iconSize }}
                        resizeMode="contain"
                        onError={() => setImageFailed(true)}
                    />
                ) : (
                    <Text
                        style={[
                            styles.fallbackText,
                            {
                                color: isLightArtworkForDarkSurface
                                    ? MalonPalette.ivory
                                    : MalonPalette.charcoal,
                                fontSize: Math.max(
                                    14,
                                    Math.round(iconSize * 0.4),
                                ),
                            },
                        ]}
                    >
                        ms
                    </Text>
                )}
            </View>
        );
    }

    const usePrimaryWithTagline =
        variant === 'primary' && !isLightArtworkForDarkSurface;
    const logoSource = isLightArtworkForDarkSurface
        ? LOGO_DARK
        : usePrimaryWithTagline
          ? LOGO_PRIMARY
          : LOGO_LIGHT;

    // Exact source proportions: primary = 1400x241 (~5.81:1), horizontal = 1200x188 (~6.38:1)
    const width = Math.max(96, Math.round(size));
    const height = usePrimaryWithTagline
        ? Math.max(18, Math.round((width * 241) / 1400))
        : Math.max(16, Math.round((width * 188) / 1200));

    return (
        <View
            style={[styles.container, style]}
            accessible
            accessibilityRole="header"
            accessibilityLabel="MalonStays. Space for Every Story."
            testID={`malon-brand-logo-${tone}`}
        >
            {!imageFailed ? (
                <Image
                    source={logoSource}
                    style={{ width, height }}
                    resizeMode="contain"
                    onError={() => setImageFailed(true)}
                />
            ) : (
                <Text
                    style={[
                        styles.fallbackText,
                        {
                            color: isLightArtworkForDarkSurface
                                ? MalonPalette.ivory
                                : MalonPalette.charcoal,
                            fontSize: Math.max(16, Math.round(size * 0.145)),
                        },
                    ]}
                >
                    malon stays
                </Text>
            )}
        </View>
    );
}

const styles = StyleSheet.create({
    container: {
        alignItems: 'center',
        justifyContent: 'center',
        alignSelf: 'center',
    },
    fallbackText: {
        fontFamily: Typography.fontFamily.heading,
        fontWeight: '700',
        letterSpacing: -0.4,
        textTransform: 'lowercase',
    },
});
