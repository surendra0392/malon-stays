import React from 'react';
import { StyleSheet, Text, View, ViewStyle } from 'react-native';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

export type BadgeVariant =
    | 'default'
    | 'emerald'
    | 'amber'
    | 'rose'
    | 'outline'
    | 'secondary'
    | 'accent'
    | 'primary'
    | 'success'
    | 'warning'
    | 'info'
    | 'error'
    | 'danger'
    | 'neutral';

interface BadgeProps {
    label?: string;
    children?: React.ReactNode;
    variant?: BadgeVariant;
    size?: 'sm' | 'md' | 'lg';
    style?: ViewStyle;
}

export function Badge({
    label,
    children,
    variant = 'default',
    size = 'md',
    style,
}: BadgeProps) {
    const { theme } = useAppTheme();

    const getBackgroundColor = () => {
        switch (variant) {
            case 'emerald':
            case 'success':
                return theme.successBg;
            case 'amber':
            case 'warning':
                return theme.warningBg;
            case 'rose':
            case 'error':
            case 'danger':
                return theme.errorBg;
            case 'info':
                return theme.infoBg;
            case 'secondary':
            case 'accent':
                return theme.secondarySurface;
            case 'primary':
                return theme.primaryAction;
            case 'outline':
                return 'transparent';
            case 'neutral':
            default:
                return theme.surfaceSubtle;
        }
    };

    const getTextColor = () => {
        switch (variant) {
            case 'emerald':
            case 'success':
                return theme.successFg;
            case 'amber':
            case 'warning':
                return theme.warningFg;
            case 'rose':
            case 'error':
            case 'danger':
                return theme.errorFg;
            case 'info':
                return theme.infoFg;
            case 'secondary':
            case 'accent':
                return theme.secondaryActionText;
            case 'primary':
                return theme.primaryActionText;
            case 'outline':
                return theme.textPrimary;
            case 'neutral':
            default:
                return theme.textPrimary;
        }
    };

    const content = label ?? children;

    return (
        <View
            style={[
                styles.badge,
                size === 'sm' && styles.badgeSm,
                size === 'lg' && styles.badgeLg,
                {
                    backgroundColor: getBackgroundColor(),
                    borderColor:
                        variant === 'outline' ? theme.border : 'transparent',
                },
                style,
            ]}
        >
            {typeof content === 'string' ? (
                <Text
                    style={[
                        styles.text,
                        size === 'sm' && styles.textSm,
                        size === 'lg' && styles.textLg,
                        { color: getTextColor() },
                    ]}
                >
                    {content}
                </Text>
            ) : (
                content
            )}
        </View>
    );
}

const styles = StyleSheet.create({
    badge: {
        paddingHorizontal: Spacing.sm,
        paddingVertical: 4,
        borderRadius: BorderRadius.full,
        borderWidth: 1,
        alignSelf: 'flex-start',
    },
    badgeSm: {
        paddingHorizontal: 6,
        paddingVertical: 2,
    },
    badgeLg: {
        paddingHorizontal: Spacing.md,
        paddingVertical: 6,
    },
    text: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: Typography.fontSize.xs,
    },
    textSm: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 10,
    },
    textLg: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: Typography.fontSize.sm,
    },
});
