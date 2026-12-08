import React, { createContext, useContext, useMemo, useState } from 'react';
import { useColorScheme } from 'react-native';
import {
    DarkSemanticTheme,
    LightSemanticTheme,
    type SemanticTheme,
} from './tokens';

export type ThemePreference = 'light' | 'dark' | 'system';

interface ThemeContextValue {
    preference: ThemePreference;
    setPreference: (next: ThemePreference) => void;
    toggleTheme: () => void;
    isDark: boolean;
    theme: SemanticTheme;
}

const defaultContextValue: ThemeContextValue = {
    preference: 'light',
    setPreference: () => undefined,
    toggleTheme: () => undefined,
    isDark: false,
    theme: LightSemanticTheme,
};

const ThemeContext = createContext<ThemeContextValue>(defaultContextValue);

export function ThemeProvider({
    children,
    initialPreference = 'light',
}: {
    children: React.ReactNode;
    initialPreference?: ThemePreference;
}) {
    const systemScheme = useColorScheme();
    const [preference, setPreference] =
        useState<ThemePreference>(initialPreference);

    const isDark =
        preference === 'system'
            ? systemScheme === 'dark'
            : preference === 'dark';

    const value = useMemo<ThemeContextValue>(
        () => ({
            preference,
            setPreference,
            toggleTheme: () =>
                setPreference((current) =>
                    current === 'dark' ||
                    (current === 'system' && systemScheme === 'dark')
                        ? 'light'
                        : 'dark',
                ),
            isDark,
            theme: isDark ? DarkSemanticTheme : LightSemanticTheme,
        }),
        [preference, isDark, systemScheme],
    );

    return (
        <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>
    );
}

export function useAppTheme(): ThemeContextValue {
    return useContext(ThemeContext);
}
