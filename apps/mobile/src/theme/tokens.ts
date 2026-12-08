/**
 * Centralised MalonStays Design System Tokens (Mobile — React Native / Expo)
 *
 * Synchronized with resources/css/app.css (MalonStays v2.0 Palette & Scales).
 * Layers:
 *   1. Primitive Brand Palette (MalonPalette)
 *   2. Derived Accessible Neutrals
 *   3. Semantic Light & Dark Theme Contracts (LightSemanticTheme / DarkSemanticTheme)
 *   4. Typography, Spacing, BorderRadius & Elevation
 *   5. Backward-Compatible Palette / Colors Exports
 */

export const MalonPalette = {
    // 6 Canonical MalonStays Brand Colours
    ivory: '#F9F6F1',
    sand: '#E6D8C9',
    taupe: '#C5B6A6',
    stone: '#9A8B7D',
    charcoal: '#2E2A26',
    sage: '#7A8166',

    // Derived Accessible Supporting Neutrals (WCAG 2.2 AA)
    charcoalMuted: '#5C534A',
    ivorySubtle: '#F3EEE6',
    sageHover: '#656B53',
    charcoalDeep: '#24201D',
    charcoalElevated: '#38332E',
    charcoalSurface: '#423C36',
    borderDark: '#544C44',
    borderLight: '#DFD3C7',
} as const;

export interface SemanticTheme {
    isDark: boolean;
    statusBarStyle: 'dark' | 'light';
    background: string;
    surface: string;
    surfaceElevated: string;
    surfaceSubtle: string;
    secondarySurface: string;
    textPrimary: string;
    textSecondary: string;
    textMuted: string;
    textInverse: string;
    primaryAction: string;
    primaryActionText: string;
    secondaryAction: string;
    secondaryActionText: string;
    accent: string;
    accentText: string;
    border: string;
    divider: string;
    selectedBg: string;
    selectedText: string;
    disabledBg: string;
    disabledText: string;
    focusRing: string;
    inputBg: string;
    inputBorder: string;
    overlay: string;
    tabBarBg: string;
    tabBarBorder: string;
    tabBarActive: string;
    tabBarInactive: string;
    successBg: string;
    successFg: string;
    successBorder: string;
    warningBg: string;
    warningFg: string;
    warningBorder: string;
    errorBg: string;
    errorFg: string;
    errorBorder: string;
    infoBg: string;
    infoFg: string;
    infoBorder: string;
    foodEmerald: string;
}

export const LightSemanticTheme: SemanticTheme = {
    isDark: false,
    statusBarStyle: 'dark',
    background: MalonPalette.ivory,
    surface: '#FFFFFF',
    surfaceElevated: '#FFFFFF',
    surfaceSubtle: MalonPalette.ivorySubtle,
    secondarySurface: MalonPalette.sand,
    textPrimary: MalonPalette.charcoal,
    textSecondary: MalonPalette.charcoalMuted,
    textMuted: MalonPalette.charcoalMuted,
    textInverse: MalonPalette.ivory,
    primaryAction: MalonPalette.charcoal,
    primaryActionText: MalonPalette.ivory,
    secondaryAction: MalonPalette.sand,
    secondaryActionText: MalonPalette.charcoal,
    accent: MalonPalette.sage,
    accentText: MalonPalette.ivory,
    border: MalonPalette.borderLight,
    divider: MalonPalette.sand,
    selectedBg: MalonPalette.sand,
    selectedText: MalonPalette.charcoal,
    disabledBg: '#EFE8DF',
    disabledText: MalonPalette.charcoalMuted,
    focusRing: MalonPalette.charcoal,
    inputBg: '#FFFFFF',
    inputBorder: MalonPalette.taupe,
    overlay: 'rgba(46, 42, 38, 0.72)',
    tabBarBg: '#FFFFFF',
    tabBarBorder: MalonPalette.borderLight,
    tabBarActive: MalonPalette.charcoal,
    tabBarInactive: MalonPalette.charcoalMuted,
    successBg: '#ECFDF5',
    successFg: '#065F46',
    successBorder: '#A7F3D0',
    warningBg: '#FFFBEB',
    warningFg: '#92400E',
    warningBorder: '#FDE68A',
    errorBg: '#FFF1F2',
    errorFg: '#9F1239',
    errorBorder: '#FECDD3',
    infoBg: '#EFF6FF',
    infoFg: '#1E40AF',
    infoBorder: '#BFDBFE',
    foodEmerald: '#10B981',
};

export const DarkSemanticTheme: SemanticTheme = {
    isDark: true,
    statusBarStyle: 'light',
    background: MalonPalette.charcoal,
    surface: MalonPalette.charcoalElevated,
    surfaceElevated: MalonPalette.charcoalSurface,
    surfaceSubtle: '#332E2A',
    secondarySurface: MalonPalette.charcoalSurface,
    textPrimary: MalonPalette.ivory,
    textSecondary: MalonPalette.taupe,
    textMuted: MalonPalette.taupe,
    textInverse: MalonPalette.charcoal,
    primaryAction: MalonPalette.sand,
    primaryActionText: MalonPalette.charcoal,
    secondaryAction: MalonPalette.charcoalSurface,
    secondaryActionText: MalonPalette.ivory,
    accent: MalonPalette.sage,
    accentText: MalonPalette.ivory,
    border: MalonPalette.borderDark,
    divider: '#4A433C',
    selectedBg: 'rgba(122, 129, 102, 0.28)',
    selectedText: MalonPalette.ivory,
    disabledBg: '#332E2A',
    disabledText: MalonPalette.taupe,
    focusRing: MalonPalette.sand,
    inputBg: MalonPalette.charcoalElevated,
    inputBorder: MalonPalette.borderDark,
    overlay: 'rgba(24, 21, 18, 0.78)',
    tabBarBg: MalonPalette.charcoalDeep,
    tabBarBorder: MalonPalette.borderDark,
    tabBarActive: MalonPalette.sand,
    tabBarInactive: MalonPalette.taupe,
    successBg: 'rgba(16, 185, 129, 0.16)',
    successFg: '#6EE7B7',
    successBorder: 'rgba(16, 185, 129, 0.35)',
    warningBg: 'rgba(245, 158, 11, 0.16)',
    warningFg: '#FCD34D',
    warningBorder: 'rgba(245, 158, 11, 0.35)',
    errorBg: 'rgba(244, 63, 94, 0.16)',
    errorFg: '#FDA4AF',
    errorBorder: 'rgba(244, 63, 94, 0.35)',
    infoBg: 'rgba(59, 130, 246, 0.16)',
    infoFg: '#93C5FD',
    infoBorder: 'rgba(59, 130, 246, 0.35)',
    foodEmerald: '#10B981',
};

export const LightTheme = {
    background: MalonPalette.ivory,
    secondaryBackground: MalonPalette.sand,
    text: MalonPalette.charcoal,
    secondaryText: MalonPalette.charcoalMuted,
    primaryButtonBg: MalonPalette.charcoal,
    primaryButtonText: MalonPalette.ivory,
    selectedCategoryBg: MalonPalette.sand,
    selectedCategoryText: MalonPalette.charcoal,
    accent: MalonPalette.sage,
    decorative: MalonPalette.taupe,
    border: MalonPalette.stone,
} as const;

export const DarkTheme = {
    background: MalonPalette.charcoal,
    surface: MalonPalette.charcoalElevated,
    surfaceElevated: MalonPalette.charcoalSurface,
    text: MalonPalette.ivory,
    secondaryText: MalonPalette.taupe,
    primaryButtonBg: MalonPalette.sand,
    primaryButtonText: MalonPalette.charcoal,
    highlight: MalonPalette.sage,
    border: MalonPalette.stone,
    borderSubtle: MalonPalette.borderDark,
} as const;

export const Palette = {
    deepPlum: MalonPalette.charcoal,
    deepPlumDark: MalonPalette.charcoalDeep,
    deepPlumLight: MalonPalette.charcoalElevated,
    coral: MalonPalette.sage,
    coralDark: MalonPalette.charcoal,
    coralLight: MalonPalette.sage,
    softPeach: MalonPalette.taupe,
    peachSoft: MalonPalette.sand,
    peachCream: MalonPalette.ivory,
    cream: MalonPalette.ivory,
    surfaceSubtle: MalonPalette.ivorySubtle,
    neutralSurface: MalonPalette.sand,
    borderStrong: MalonPalette.taupe,
    mutedLavender: MalonPalette.stone,
    mutedLavenderText: MalonPalette.charcoalMuted,
    inkPrimary: MalonPalette.charcoal,
    inkSecondary: MalonPalette.charcoalMuted,
    white: '#FFFFFF',
    black: '#111827',
    foodEmerald: '#10B981',
    emeraldLight: '#D1FAE5',
    emeraldText: '#065F46',
    amber: '#F59E0B',
    amberLight: '#FEF3C7',
    amberText: '#92400E',
    rose: '#E11D48',
    roseLight: '#FFE4E6',
    roseText: '#9F1239',
    info: '#0284C7',
    infoLight: '#E0F2FE',
    infoText: '#0369A1',
} as const;

export const Colors = {
    // Official MalonStays Brand Palette v2.0 (Single Source of Truth)
    ivory: MalonPalette.ivory,
    sand: MalonPalette.sand,
    taupe: MalonPalette.taupe,
    stone: MalonPalette.stone,
    charcoal: MalonPalette.charcoal,
    sage: MalonPalette.sage,

    deepPlum: Palette.deepPlum,
    plumDark: Palette.deepPlumDark,
    plumDeep: Palette.deepPlum,
    plumPrimary: Palette.deepPlum,
    plumLight: Palette.deepPlumLight,

    coral: Palette.coral,
    coralDark: Palette.coralDark,
    coralPrimary: Palette.coralDark,
    coralLight: Palette.coralLight,

    softPeach: Palette.softPeach,
    peachHighlight: Palette.coralLight,
    peachSoft: Palette.peachSoft,
    peachCream: Palette.peachCream,

    cream: Palette.cream,
    warmCream: Palette.cream,
    warmOffWhite: Palette.cream,
    canvas: Palette.cream,

    mutedLavender: Palette.mutedLavender,
    neutralSurface: Palette.neutralSurface,
    surfaceSubtle: Palette.surfaceSubtle,
    borderSubtle: Palette.neutralSurface,
    borderStrong: Palette.borderStrong,

    // Strictly reserved for positive food-included indicators
    emerald: Palette.foodEmerald,
    emeraldLight: Palette.emeraldLight,
    forestGreen: Palette.foodEmerald,

    // Semantic statuses (WCAG AA compliant foreground/background pairings)
    goldenMustard: '#B45309',
    amber: Palette.amber,
    amberLight: Palette.amberLight,
    rose: Palette.rose,
    roseLight: Palette.roseLight,

    // Surfaces & Neutrals
    white: Palette.white,
    black: Palette.black,
    gray50: '#F9FAFB',
    gray100: '#F3F4F6',
    gray200: '#E5E7EB',
    gray300: '#D1D5DB',
    gray400: '#6B7280',
    gray500: '#6B7280',
    gray600: '#4B5563',
    gray700: '#374151',
    gray800: '#1F2937',
    gray900: '#111827',

    // Theme Semantic Aliases
    primary: Palette.deepPlum,
    primaryForeground: MalonPalette.ivory,
    secondary: MalonPalette.sand,
    secondaryForeground: MalonPalette.charcoal,
    background: Palette.cream,
    card: Palette.white,
    cardBorder: Palette.neutralSurface,
    text: Palette.inkPrimary,
    textMuted: Palette.mutedLavenderText,
    inkPrimary: Palette.inkPrimary,
    inkSecondary: Palette.inkSecondary,
    inkMuted: Palette.mutedLavenderText,
    inkInverse: MalonPalette.ivory,

    success: '#15803D',
    successLight: Palette.emeraldLight,
    successText: Palette.emeraldText,
    warning: '#B45309',
    warningLight: Palette.amberLight,
    warningText: Palette.amberText,
    danger: '#B91C1C',
    dangerLight: Palette.roseLight,
    dangerText: Palette.roseText,
    info: Palette.info,
    infoLight: Palette.infoLight,
    infoText: Palette.infoText,

    surface: Palette.white,
    border: Palette.neutralSurface,
    textPrimary: Palette.inkPrimary,
    textSecondary: Palette.inkSecondary,
    textTertiary: Palette.mutedLavenderText,
    error: '#B91C1C',
} as const;

export const Spacing = {
    xxs: 2,
    xs: 4,
    sm: 8,
    md: 12,
    base: 16,
    lg: 20,
    xl: 24,
    xxl: 32,
    xxxl: 40,
    hero: 48,
    section: 64,
} as const;

export const BorderRadius = {
    xs: 4,
    sm: 8,
    md: 12,
    base: 14,
    card: 16,
    lg: 18,
    xl: 20,
    hero: 24,
    pill: 9999,
    full: 9999,
} as const;

export const Shadows = {
    none: {
        shadowColor: 'transparent',
        shadowOffset: { width: 0, height: 0 },
        shadowOpacity: 0,
        shadowRadius: 0,
        elevation: 0,
    },
    subtle: {
        shadowColor: MalonPalette.charcoal,
        shadowOffset: { width: 0, height: 2 },
        shadowOpacity: 0.05,
        shadowRadius: 6,
        elevation: 1,
    },
    card: {
        shadowColor: MalonPalette.charcoal,
        shadowOffset: { width: 0, height: 4 },
        shadowOpacity: 0.07,
        shadowRadius: 12,
        elevation: 2,
    },
    elevated: {
        shadowColor: MalonPalette.charcoal,
        shadowOffset: { width: 0, height: 6 },
        shadowOpacity: 0.11,
        shadowRadius: 16,
        elevation: 4,
    },
    floating: {
        shadowColor: MalonPalette.charcoal,
        shadowOffset: { width: 0, height: 8 },
        shadowOpacity: 0.16,
        shadowRadius: 20,
        elevation: 6,
    },
} as const;

export const Typography = {
    // Official Owner-Approved Typography: Manrope (Primary) + Poppins (Secondary)
    fontFamily: {
        heading: 'Manrope-Bold',
        headingExtraBold: 'Manrope-ExtraBold',
        subheading: 'Manrope-SemiBold',
        body: 'Manrope-Regular',
        bodyBold: 'Manrope-SemiBold',
        bodyMedium: 'Manrope-Medium',
        secondary: 'Poppins-SemiBold',
        secondaryRegular: 'Poppins-Regular',
        secondaryMedium: 'Poppins-Medium',
        secondaryBold: 'Poppins-Bold',
    },
    fontVariant: {
        tabular: ['tabular-nums'] as const,
    },
    fontSize: {
        xs: 12,
        sm: 14,
        md: 16,
        base: 16,
        lg: 18,
        xl: 20,
        xxl: 24,
        title: 28,
        hero: 32,
    },
    lineHeight: {
        xs: 16,
        sm: 20,
        base: 24,
        lg: 26,
        xl: 28,
        xxl: 32,
        title: 36,
        hero: 40,
    },
    bodySmall: {
        fontSize: 14,
        lineHeight: 20,
        fontFamily: 'Manrope-Regular',
    },
    bodyMedium: {
        fontSize: 16,
        lineHeight: 24,
        fontFamily: 'Manrope-Medium',
    },
    titleSmall: {
        fontSize: 18,
        lineHeight: 24,
        fontFamily: 'Manrope-SemiBold',
    },
    titleMedium: {
        fontSize: 20,
        lineHeight: 26,
        fontFamily: 'Manrope-Bold',
    },
    titleLarge: {
        fontSize: 24,
        lineHeight: 32,
        fontFamily: 'Manrope-Bold',
    },
    labelSmall: {
        fontSize: 12,
        lineHeight: 16,
        fontFamily: 'Manrope-SemiBold',
    },
    labelMedium: {
        fontSize: 14,
        lineHeight: 18,
        fontFamily: 'Manrope-SemiBold',
    },
    labelLarge: {
        fontSize: 16,
        lineHeight: 22,
        fontFamily: 'Manrope-SemiBold',
    },
    displayTitle: {
        fontSize: 28,
        lineHeight: 36,
        fontFamily: 'Poppins-Bold',
    },
} as const;

export const Tokens = {
    MalonPalette,
    LightTheme,
    DarkTheme,
    LightSemanticTheme,
    DarkSemanticTheme,
    Palette,
    Colors,
    Spacing,
    BorderRadius,
    Shadows,
    Typography,
} as const;
