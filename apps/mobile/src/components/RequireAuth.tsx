import React, { useEffect } from 'react';
import { ActivityIndicator, StyleSheet, Text, View } from 'react-native';
import { Redirect, usePathname, useRouter } from 'expo-router';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useAuth } from '../auth/AuthContext';
import { Button } from './Button';
import { BorderRadius } from '../theme/spacing';
import { useAppTheme } from '../theme/ThemeContext';
import { Typography } from '../theme/typography';

interface RequireAuthProps {
    role: 'customer' | 'partner';
    children: React.ReactNode;
}

export function RequireAuth({ role, children }: RequireAuthProps) {
    const { authState, isLoading, principalType, setPendingRedirect } =
        useAuth();
    const pathname = usePathname();
    const router = useRouter();
    const { theme } = useAppTheme();

    const expectedPrincipal = role === 'customer' ? 'customer' : 'owner';
    const isAuthenticatedForRole =
        principalType === expectedPrincipal &&
        (authState === 'customer_authenticated' ||
            authState === 'owner_authenticated');

    const isRestoring =
        isLoading || authState === 'idle' || authState === 'logging_out';

    useEffect(() => {
        if (
            !isRestoring &&
            !isAuthenticatedForRole &&
            pathname &&
            !pathname.startsWith('/(auth)')
        ) {
            setPendingRedirect(pathname);
        }
    }, [isAuthenticatedForRole, isRestoring, pathname, setPendingRedirect]);

    if (isRestoring) {
        return (
            <SafeAreaView
                style={[styles.center, { backgroundColor: theme.background }]}
            >
                <ActivityIndicator size="large" color={theme.primaryAction} />
                <Text
                    style={[styles.loadingText, { color: theme.textSecondary }]}
                >
                    Verifying your session…
                </Text>
            </SafeAreaView>
        );
    }

    if (isAuthenticatedForRole) {
        return <>{children}</>;
    }

    const isOppositeRoleSignedIn =
        (expectedPrincipal === 'customer' && principalType === 'owner') ||
        (expectedPrincipal === 'owner' && principalType === 'customer');

    const loginRoute =
        role === 'customer' ? '/(auth)/customer-login' : '/(auth)/owner-login';

    if (!isOppositeRoleSignedIn) {
        return <Redirect href={loginRoute} />;
    }

    const currentRoleLabel =
        principalType === 'owner' ? 'Partner Host' : 'Customer';
    const requiredRoleLabel = role === 'customer' ? 'Customer' : 'Partner Host';
    const homeRoute =
        principalType === 'owner'
            ? '/(partner)/dashboard'
            : '/(customer)/explore';

    return (
        <SafeAreaView
            style={[styles.center, { backgroundColor: theme.background }]}
        >
            <View
                style={[
                    styles.card,
                    {
                        backgroundColor: theme.surface,
                        borderColor: theme.border,
                    },
                ]}
            >
                <Text style={[styles.title, { color: theme.textPrimary }]}>
                    {requiredRoleLabel} Sign-In Required
                </Text>
                <Text style={[styles.body, { color: theme.textSecondary }]}>
                    You are currently signed in as a {currentRoleLabel}. Switch
                    accounts to access this area, or return to your active
                    workspace.
                </Text>
                <Button
                    title={`Sign in as ${requiredRoleLabel}`}
                    onPress={() => router.replace(loginRoute)}
                    style={{ width: '100%' }}
                />
                <View style={styles.spacer} />
                <Button
                    title={`Return to ${currentRoleLabel} Home`}
                    variant="outline"
                    onPress={() => router.replace(homeRoute)}
                    style={{ width: '100%' }}
                />
            </View>
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    center: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: 24,
    },
    loadingText: {
        marginTop: 12,
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 14,
    },
    card: {
        width: '100%',
        maxWidth: 420,
        borderRadius: BorderRadius.card,
        padding: 24,
        borderWidth: 1,
    },
    title: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 20,
        marginBottom: 8,
    },
    body: {
        fontFamily: Typography.fontFamily.body,
        fontSize: 14,
        lineHeight: 20,
        marginBottom: 20,
    },
    spacer: {
        height: 12,
    },
});
