import React from 'react';
import { StyleSheet, Text, View, ViewStyle } from 'react-native';
import { Building2, Home, Users, Sparkles } from 'lucide-react-native';
import { getCanonicalCategory } from '../constants/categories';
import { useAppTheme } from '../theme/ThemeContext';
import { BorderRadius, Spacing } from '../theme/spacing';
import { Typography } from '../theme/typography';

interface CategoryBadgeProps {
    category:
        | {
              id?: number;
              name?: string;
              slug?: string;
              code?: string;
          }
        | string
        | null
        | undefined;
    showIcon?: boolean;
    size?: 'sm' | 'md';
    style?: ViewStyle;
}

export function CategoryBadge({
    category,
    showIcon = true,
    size = 'md',
    style,
}: CategoryBadgeProps) {
    const { theme } = useAppTheme();
    const rawIdentifier =
        typeof category === 'string'
            ? category
            : category?.slug || category?.name || null;

    const canonical = getCanonicalCategory(rawIdentifier);
    const displayName = canonical
        ? canonical.name
        : typeof category === 'object' && category?.name
          ? category.name
          : 'Stay';

    // Unified MalonStays brand visual tokens for categories
    const getVisuals = () => {
        const base = {
            bg: theme.isDark ? theme.surfaceElevated : theme.surfaceSubtle,
            border: theme.border,
            text: theme.textPrimary,
            iconColor: theme.textPrimary,
        };
        switch (canonical?.slug) {
            case 'hostels-pg':
                return { ...base, Icon: Building2 };
            case 'homestays':
                return { ...base, Icon: Home };
            case 'co-living':
                return { ...base, Icon: Users };
            default:
                return { ...base, Icon: Sparkles };
        }
    };

    const visuals = getVisuals();
    const IconComponent = visuals.Icon;
    const isSmall = size === 'sm';
    const iconSize = isSmall ? 10 : 12;

    return (
        <View
            style={[
                styles.badge,
                isSmall && styles.badgeSm,
                {
                    backgroundColor: visuals.bg,
                    borderColor: visuals.border,
                },
                style,
            ]}
        >
            {showIcon && (
                <IconComponent
                    size={iconSize}
                    color={visuals.iconColor}
                    style={styles.icon}
                />
            )}
            <Text
                style={[
                    styles.text,
                    isSmall && styles.textSm,
                    { color: visuals.text },
                ]}
                numberOfLines={1}
            >
                {displayName}
            </Text>
        </View>
    );
}

const styles = StyleSheet.create({
    badge: {
        flexDirection: 'row',
        alignItems: 'center',
        paddingHorizontal: Spacing.sm,
        paddingVertical: 3,
        borderRadius: BorderRadius.full,
        borderWidth: 1,
        alignSelf: 'flex-start',
    },
    badgeSm: {
        paddingHorizontal: 6,
        paddingVertical: 2,
    },
    icon: {
        marginRight: 4,
    },
    text: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: Typography.fontSize.xs,
        letterSpacing: 0.2,
    },
    textSm: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 10,
    },
});
