import React from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { UtensilsCrossed, Ban } from 'lucide-react-native';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

export interface MealBadgeProps {
    label?: string;
    foodProvided?: boolean;
    breakfast?: boolean;
    lunch?: boolean;
    dinner?: boolean;
    meal?: string;
    included?: boolean;
    timing?: string;
}

export function MealBadge({
    label,
    foodProvided,
    breakfast,
    lunch,
    dinner,
    meal,
    included,
    timing,
}: MealBadgeProps) {
    const { theme } = useAppTheme();
    let displayLabel = label;
    let isIncluded = included !== false;

    if (!displayLabel) {
        if (meal) {
            const mealName = meal.charAt(0).toUpperCase() + meal.slice(1);
            displayLabel =
                included !== false
                    ? `${mealName}${timing ? ` (${timing})` : ''}`
                    : `No ${mealName}`;
        } else {
            const meals: string[] = [];
            if (breakfast) meals.push('Breakfast');
            if (lunch) meals.push('Lunch');
            if (dinner) meals.push('Dinner');

            if (meals.length > 0) {
                displayLabel = meals.join(' • ');
                isIncluded = true;
            } else if (foodProvided) {
                displayLabel = 'Food Available (No Meals Included)';
                isIncluded = false;
            } else {
                displayLabel = 'Room Only / No Food';
                isIncluded = false;
            }
        }
    }

    return (
        <View
            style={[
                styles.container,
                {
                    backgroundColor: isIncluded
                        ? theme.successBg
                        : theme.surfaceSubtle,
                },
            ]}
        >
            {isIncluded ? (
                <UtensilsCrossed
                    size={12}
                    color={theme.successFg}
                    style={styles.icon}
                />
            ) : (
                <Ban
                    size={12}
                    color={theme.textSecondary}
                    style={styles.icon}
                />
            )}
            <Text
                style={[
                    styles.text,
                    { color: isIncluded ? theme.successFg : theme.textSecondary },
                ]}
            >
                {displayLabel}
            </Text>
        </View>
    );
}

const styles = StyleSheet.create({
    container: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 4,
        borderRadius: BorderRadius.full,
        alignSelf: 'flex-start',
    },
    icon: {
        marginRight: 4,
    },
    text: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: Typography.fontSize.xs,
    },
});
