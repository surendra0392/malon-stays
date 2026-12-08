import React, { useEffect } from 'react';
import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { useFonts } from 'expo-font';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { AuthProvider } from '../src/auth/AuthContext';
import { ErrorBoundary } from '../src/components/ErrorBoundary';
import { NotificationNavigationHandler } from '../src/components/NotificationNavigationHandler';
import { ThemeProvider, useAppTheme } from '../src/theme/ThemeContext';
import { MalonPalette } from '../src/theme/tokens';

function RootStackNavigator() {
    const { theme } = useAppTheme();

    return (
        <>
            <NotificationNavigationHandler />
            <StatusBar style={theme.statusBarStyle} />
            <Stack
                screenOptions={{
                    headerStyle: {
                        backgroundColor: theme.surface,
                    },
                    headerTintColor: theme.textPrimary,
                    headerTitleStyle: {
                        fontWeight: '700',
                    },
                    contentStyle: {
                        backgroundColor: theme.background,
                    },
                }}
            >
                <Stack.Screen name="index" options={{ headerShown: false }} />
                <Stack.Screen name="(auth)" options={{ headerShown: false }} />
                <Stack.Screen
                    name="(customer)"
                    options={{ headerShown: false }}
                />
                <Stack.Screen
                    name="(partner)"
                    options={{ headerShown: false }}
                />
                <Stack.Screen name="help" options={{ headerShown: false }} />
                <Stack.Screen
                    name="legal/[slug]"
                    options={{ headerShown: false }}
                />
            </Stack>
        </>
    );
}

export default function RootLayout() {
    const [fontsLoaded, fontError] = useFonts({
        'Manrope-Regular': require('../assets/fonts/Manrope-400.ttf'),
        'Manrope-Medium': require('../assets/fonts/Manrope-500.ttf'),
        'Manrope-SemiBold': require('../assets/fonts/Manrope-600.ttf'),
        'Manrope-Bold': require('../assets/fonts/Manrope-700.ttf'),
        'Manrope-ExtraBold': require('../assets/fonts/Manrope-800.ttf'),
        'Poppins-Regular': require('../assets/fonts/Poppins-400.ttf'),
        'Poppins-Medium': require('../assets/fonts/Poppins-500.ttf'),
        'Poppins-SemiBold': require('../assets/fonts/Poppins-600.ttf'),
        'Poppins-Bold': require('../assets/fonts/Poppins-700.ttf'),
    });

    useEffect(() => {
        if (fontError) {
            console.warn(
                '[RootLayout] Custom font load fallback to system fonts:',
                fontError.message,
            );
        }
    }, [fontError]);

    if (!fontsLoaded && !fontError) {
        return (
            <SafeAreaProvider>
                <View style={styles.loading}>
                    <StatusBar style="dark" />
                    <ActivityIndicator
                        color={MalonPalette.charcoal}
                        size="large"
                    />
                </View>
            </SafeAreaProvider>
        );
    }

    return (
        <ErrorBoundary>
            <ThemeProvider>
                <SafeAreaProvider>
                    <AuthProvider>
                        <RootStackNavigator />
                    </AuthProvider>
                </SafeAreaProvider>
            </ThemeProvider>
        </ErrorBoundary>
    );
}

const styles = StyleSheet.create({
    loading: {
        flex: 1,
        backgroundColor: MalonPalette.ivory,
        alignItems: 'center',
        justifyContent: 'center',
    },
});
