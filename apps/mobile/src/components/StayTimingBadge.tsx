import React from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { Clock } from 'lucide-react-native';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

export interface StayTimingBadgeProps {
    checkIn?: string;
    checkOut?: string;
}

export function StayTimingBadge({
    checkIn,
    checkOut,
}: StayTimingBadgeProps = {}) {
    const { theme } = useAppTheme();
    const formatTime = (value?: string): string | null => {
        if (!value) {
            return null;
        }

        const match = value.match(/^(\d{1,2}):(\d{2})/);
        if (!match) {
            return value;
        }

        const hour = Number(match[1]);
        const minutes = match[2];
        const period = hour >= 12 ? 'PM' : 'AM';
        const displayHour = hour % 12 || 12;

        return `${displayHour}:${minutes} ${period}`;
    };

    const formattedCheckIn = formatTime(checkIn);
    const formattedCheckOut = formatTime(checkOut);
    const label =
        formattedCheckIn && formattedCheckOut
            ? `${formattedCheckIn} Check-In • ${formattedCheckOut} Checkout`
            : 'Stay timing not configured';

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
            <Clock
                size={12}
                color={theme.textSecondary}
                style={styles.icon}
            />
            <Text style={[styles.text, { color: theme.textSecondary }]}>
                {label}
            </Text>
        </View>
    );
}

const styles = StyleSheet.create({
    container: {
        flexDirection: 'row',
        alignItems: 'center',
        borderWidth: 1,
        paddingHorizontal: Spacing.sm,
        paddingVertical: 4,
        borderRadius: BorderRadius.full,
        alignSelf: 'flex-start',
    },
    icon: {
        marginRight: 4,
    },
    text: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 11,
    },
});
