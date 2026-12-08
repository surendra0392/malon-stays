import React, { useState } from 'react';
import {
    StyleSheet,
    Text,
    TextInput,
    TextInputProps,
    TouchableOpacity,
    View,
} from 'react-native';
import { Eye, EyeOff } from 'lucide-react-native';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

interface InputProps extends TextInputProps {
    label?: string;
    error?: string;
}

export function Input({
    label,
    error,
    style,
    accessibilityLabel,
    accessibilityHint,
    secureTextEntry,
    onFocus,
    onBlur,
    ...props
}: InputProps) {
    const { theme } = useAppTheme();
    const [isPasswordVisible, setIsPasswordVisible] = useState(false);
    const [isFocused, setIsFocused] = useState(false);
    const showPasswordToggle = Boolean(secureTextEntry);

    return (
        <View style={styles.container}>
            {label ? (
                <Text style={[styles.label, { color: theme.textPrimary }]}>
                    {label}
                </Text>
            ) : null}
            <View
                style={[
                    styles.inputWrapper,
                    {
                        backgroundColor: theme.inputBg,
                        borderColor: error
                            ? theme.errorFg
                            : isFocused
                              ? theme.focusRing
                              : theme.inputBorder,
                    },
                ]}
            >
                <TextInput
                    accessibilityLabel={
                        accessibilityLabel ?? label ?? props.placeholder
                    }
                    accessibilityHint={accessibilityHint ?? error}
                    placeholderTextColor={theme.textMuted}
                    secureTextEntry={
                        showPasswordToggle ? !isPasswordVisible : false
                    }
                    onFocus={(e) => {
                        setIsFocused(true);
                        onFocus?.(e);
                    }}
                    onBlur={(e) => {
                        setIsFocused(false);
                        onBlur?.(e);
                    }}
                    style={[styles.input, { color: theme.textPrimary }, style]}
                    {...props}
                />
                {showPasswordToggle ? (
                    <TouchableOpacity
                        accessibilityLabel={
                            isPasswordVisible
                                ? 'Hide password'
                                : 'Show password'
                        }
                        accessibilityRole="button"
                        onPress={() => setIsPasswordVisible((prev) => !prev)}
                        style={styles.eyeButton}
                        activeOpacity={0.7}
                    >
                        {isPasswordVisible ? (
                            <EyeOff size={18} color={theme.textSecondary} />
                        ) : (
                            <Eye size={18} color={theme.textSecondary} />
                        )}
                    </TouchableOpacity>
                ) : null}
            </View>
            {error ? (
                <Text
                    accessibilityLiveRegion="polite"
                    accessibilityRole="alert"
                    style={[styles.errorText, { color: theme.errorFg }]}
                >
                    {error}
                </Text>
            ) : null}
        </View>
    );
}

const styles = StyleSheet.create({
    container: {
        marginBottom: Spacing.md,
    },
    label: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: Typography.fontSize.sm,
        marginBottom: Spacing.xs,
    },
    inputWrapper: {
        minHeight: 48,
        borderWidth: 1.5,
        borderRadius: BorderRadius.md,
        flexDirection: 'row',
        alignItems: 'center',
    },
    input: {
        flex: 1,
        minHeight: 46,
        paddingHorizontal: Spacing.base,
        paddingVertical: Spacing.sm,
        fontFamily: Typography.fontFamily.body,
        fontSize: Typography.fontSize.base,
    },
    eyeButton: {
        width: 48,
        height: 48,
        alignItems: 'center',
        justifyContent: 'center',
    },
    errorText: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: Typography.fontSize.xs,
        marginTop: Spacing.xs,
    },
});
