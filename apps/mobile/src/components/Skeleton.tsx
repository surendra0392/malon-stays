import React, { useEffect, useRef } from 'react';
import { Animated, StyleSheet, View, ViewStyle } from 'react-native';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';

interface SkeletonProps {
    width?: number | `${number}%` | 'auto';
    height?: number;
    borderRadius?: number;
    style?: ViewStyle;
}

export function Skeleton({
    width = '100%',
    height = 16,
    borderRadius = BorderRadius.sm,
    style,
}: SkeletonProps) {
    const { theme } = useAppTheme();
    const opacity = useRef(new Animated.Value(0.45)).current;

    useEffect(() => {
        const pulse = Animated.loop(
            Animated.sequence([
                Animated.timing(opacity, {
                    toValue: 0.9,
                    duration: 750,
                    useNativeDriver: true,
                }),
                Animated.timing(opacity, {
                    toValue: 0.45,
                    duration: 750,
                    useNativeDriver: true,
                }),
            ]),
        );
        pulse.start();
        return () => pulse.stop();
    }, [opacity]);

    return (
        <Animated.View
            style={[
                {
                    backgroundColor: theme.isDark
                        ? theme.surfaceElevated
                        : theme.secondarySurface,
                    width,
                    height,
                    borderRadius,
                    opacity,
                },
                style,
            ]}
        />
    );
}

export function SkeletonCard() {
    const { theme } = useAppTheme();

    return (
        <View
            style={[
                styles.card,
                {
                    backgroundColor: theme.surface,
                    borderColor: theme.border,
                },
            ]}
        >
            <Skeleton height={160} borderRadius={BorderRadius.card} />
            <View style={styles.cardBody}>
                <Skeleton width="65%" height={18} />
                <Skeleton width="42%" height={14} style={styles.mtSm} />
                <Skeleton width="35%" height={16} style={styles.mtMd} />
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    card: {
        borderRadius: BorderRadius.card,
        overflow: 'hidden',
        borderWidth: 1,
        marginBottom: Spacing.base,
    },
    cardBody: {
        padding: Spacing.base,
    },
    mtSm: {
        marginTop: Spacing.sm,
    },
    mtMd: {
        marginTop: Spacing.md,
    },
});
