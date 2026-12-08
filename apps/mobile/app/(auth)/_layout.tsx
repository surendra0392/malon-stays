import React from 'react';
import { Stack } from 'expo-router';
import { useAppTheme } from '../../src/theme/ThemeContext';

export default function AuthLayout() {
    const { theme } = useAppTheme();

    return (
        <Stack
            screenOptions={{
                headerStyle: {
                    backgroundColor: theme.surface,
                },
                headerTintColor: theme.textPrimary,
                headerTitleStyle: {
                    fontWeight: '700',
                    color: theme.textPrimary,
                },
                headerShadowVisible: false,
                contentStyle: {
                    backgroundColor: theme.background,
                },
            }}
        >
            <Stack.Screen
                name="customer-login"
                options={{ title: 'Customer Sign In' }}
            />
            <Stack.Screen
                name="customer-register"
                options={{ title: 'Create Customer Account' }}
            />
            <Stack.Screen
                name="owner-login"
                options={{ title: 'Partner Sign In' }}
            />
            <Stack.Screen
                name="owner-register"
                options={{ title: 'Partner Registration' }}
            />
        </Stack>
    );
}
