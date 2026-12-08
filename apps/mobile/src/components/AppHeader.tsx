import React from 'react';
import {
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
    ViewStyle,
} from 'react-native';
import { ChevronLeft } from 'lucide-react-native';
import { useRouter } from 'expo-router';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { useAppTheme } from '../theme/ThemeContext';
import { MalonPalette } from '../theme/tokens';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

interface AppHeaderProps {
    title: string;
    subtitle?: string;
    showBack?: boolean;
    onBack?: () => void;
    fallbackRoute?: string;
    rightAction?: React.ReactNode;
    rightElement?: React.ReactNode;
    style?: ViewStyle;
    variant?: 'plum' | 'white';
}

export function AppHeader({
    title,
    subtitle,
    showBack = false,
    onBack,
    fallbackRoute = '/(customer)/explore',
    rightAction,
    rightElement,
    style,
    variant = 'plum',
}: AppHeaderProps) {
    const { theme } = useAppTheme();
    const resolvedRight = rightAction ?? rightElement;
    const router = useRouter();
    const insets = useSafeAreaInsets();

    const handleBack = () => {
        if (onBack) {
            onBack();
        } else if (router.canGoBack()) {
            router.back();
        } else {
            router.replace(fallbackRoute as never);
        }
    };

    const isDarkHeader = variant === 'plum';

    return (
        <View
            style={[
                styles.container,
                { paddingTop: Math.max(insets.top, Spacing.sm) + Spacing.xs },
                isDarkHeader
                    ? [
                          styles.plumContainer,
                          {
                              backgroundColor: theme.isDark
                                  ? MalonPalette.charcoalDeep
                                  : MalonPalette.charcoal,
                          },
                      ]
                    : {
                          backgroundColor: theme.surface,
                          borderBottomWidth: 1,
                          borderBottomColor: theme.border,
                      },
                style,
            ]}
        >
            <View style={styles.contentRow}>
                {showBack ? (
                    <TouchableOpacity
                        accessibilityLabel="Go back"
                        accessibilityRole="button"
                        onPress={handleBack}
                        style={[
                            styles.backButton,
                            {
                                backgroundColor: isDarkHeader
                                    ? 'rgba(249, 246, 241, 0.14)'
                                    : theme.surfaceSubtle,
                            },
                        ]}
                        activeOpacity={0.7}
                    >
                        <ChevronLeft
                            size={20}
                            color={
                                isDarkHeader
                                    ? MalonPalette.ivory
                                    : theme.textPrimary
                            }
                        />
                    </TouchableOpacity>
                ) : (
                    <View style={styles.spacer} />
                )}

                <View style={styles.titleColumn}>
                    <Text
                        style={[
                            styles.title,
                            {
                                color: isDarkHeader
                                    ? MalonPalette.ivory
                                    : theme.textPrimary,
                            },
                        ]}
                        numberOfLines={1}
                    >
                        {title}
                    </Text>
                    {subtitle ? (
                        <Text
                            style={[
                                styles.subtitle,
                                {
                                    color: isDarkHeader
                                        ? MalonPalette.sand
                                        : theme.textSecondary,
                                },
                            ]}
                            numberOfLines={1}
                        >
                            {subtitle}
                        </Text>
                    ) : null}
                </View>

                {resolvedRight ? (
                    <View style={styles.rightActionContainer}>
                        {resolvedRight}
                    </View>
                ) : (
                    <View style={styles.spacer} />
                )}
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    container: {
        paddingHorizontal: Spacing.base,
        paddingBottom: Spacing.base,
    },
    plumContainer: {
        borderBottomLeftRadius: BorderRadius.xl,
        borderBottomRightRadius: BorderRadius.xl,
    },
    contentRow: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        minHeight: 48,
    },
    backButton: {
        width: 48,
        height: 48,
        borderRadius: BorderRadius.pill,
        alignItems: 'center',
        justifyContent: 'center',
    },
    titleColumn: {
        flex: 1,
        alignItems: 'center',
        paddingHorizontal: Spacing.sm,
    },
    title: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 18,
    },
    subtitle: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 12,
        marginTop: 2,
    },
    rightActionContainer: {
        minWidth: 48,
        minHeight: 48,
        justifyContent: 'center',
        alignItems: 'flex-end',
    },
    spacer: {
        width: 48,
    },
});
