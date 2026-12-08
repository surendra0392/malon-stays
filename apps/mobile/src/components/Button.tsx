import React from 'react';
import {
    ActivityIndicator,
    StyleSheet,
    Text,
    TouchableOpacity,
    TouchableOpacityProps,
} from 'react-native';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

interface ButtonProps extends TouchableOpacityProps {
    title: string;
    variant?: 'primary' | 'secondary' | 'outline' | 'ghost' | 'danger';
    size?: 'sm' | 'md' | 'lg';
    loading?: boolean;
    fullWidth?: boolean;
}

export function Button({
    title,
    variant = 'primary',
    size = 'md',
    loading = false,
    fullWidth = false,
    disabled,
    style,
    accessibilityLabel,
    accessibilityState,
    accessibilityRole,
    ...props
}: ButtonProps) {
    const { theme } = useAppTheme();

    const getBackgroundColor = () => {
        if (disabled || loading) return theme.disabledBg;
        switch (variant) {
            case 'primary':
                return theme.primaryAction;
            case 'secondary':
                return theme.secondaryAction;
            case 'outline':
            case 'ghost':
                return 'transparent';
            case 'danger':
                return theme.isDark ? '#DC2626' : '#B91C1C';
        }
    };

    const getTextColor = () => {
        if (disabled || loading) return theme.disabledText;
        switch (variant) {
            case 'primary':
                return theme.primaryActionText;
            case 'danger':
                return '#FFFFFF';
            case 'secondary':
                return theme.secondaryActionText;
            case 'outline':
            case 'ghost':
                return theme.textPrimary;
        }
    };

    const getBorderColor = () => {
        if (variant === 'outline') {
            return disabled ? theme.border : theme.textPrimary;
        }
        return 'transparent';
    };

    return (
        <TouchableOpacity
            activeOpacity={0.8}
            accessibilityLabel={accessibilityLabel ?? title}
            accessibilityRole={accessibilityRole ?? 'button'}
            accessibilityState={{
                ...accessibilityState,
                busy: loading,
                disabled: disabled || loading,
            }}
            disabled={disabled || loading}
            style={[
                styles.base,
                styles[size],
                fullWidth && styles.fullWidth,
                {
                    backgroundColor: getBackgroundColor(),
                    borderColor: getBorderColor(),
                    borderWidth: variant === 'outline' ? 1.5 : 0,
                },
                style,
            ]}
            {...props}
        >
            {loading ? (
                <ActivityIndicator color={getTextColor()} size="small" />
            ) : (
                <Text style={[styles.text, { color: getTextColor() }]}>
                    {title}
                </Text>
            )}
        </TouchableOpacity>
    );
}

const styles = StyleSheet.create({
    base: {
        minHeight: 48,
        borderRadius: BorderRadius.md,
        alignItems: 'center',
        justifyContent: 'center',
        flexDirection: 'row',
    },
    fullWidth: {
        width: '100%',
    },
    sm: {
        paddingVertical: Spacing.sm,
        paddingHorizontal: Spacing.md,
    },
    md: {
        paddingVertical: Spacing.md,
        paddingHorizontal: Spacing.lg,
    },
    lg: {
        paddingVertical: Spacing.base,
        paddingHorizontal: Spacing.xl,
    },
    text: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: Typography.fontSize.base,
    },
});
