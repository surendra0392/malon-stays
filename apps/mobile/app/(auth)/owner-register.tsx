import React, { useEffect, useState } from 'react';
import {
    ActivityIndicator,
    KeyboardAvoidingView,
    Platform,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import { AlertCircle, Building2, Home, Users } from 'lucide-react-native';
import { useRouter } from 'expo-router';
import { PublicApi } from '../../src/api/public';
import { City } from '../../src/api/types';
import { useOtpFeature } from '../../src/components/PhoneCodeFlow';
import { RegistrationPhoneVerification } from '../../src/components/RegistrationPhoneVerification';
import { useAuth } from '../../src/auth/AuthContext';
import { BrandLogo } from '../../src/components/BrandLogo';
import { Button } from '../../src/components/Button';
import { Input } from '../../src/components/Input';
import {
    CANONICAL_CATEGORIES,
    CanonicalCategorySlug,
} from '../../src/constants/categories';
import { BorderRadius, Spacing } from '../../src/theme/spacing';
import { useAppTheme } from '../../src/theme/ThemeContext';
import { Typography } from '../../src/theme/typography';

const GENDER_OPTIONS = [
    { value: 'all_genders', label: 'All Genders (Both)' },
    { value: 'male_only', label: 'Men Only' },
    { value: 'female_only', label: 'Women Only' },
];

export default function OwnerRegisterScreen() {
    const router = useRouter();
    const { theme, isDark } = useAppTheme();
    const { registerPartner } = useAuth();

    // 10 Fields State
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [phone, setPhone] = useState('');
    const otpEnabled = useOtpFeature('partner_registration');
    const [registrationGrant, setRegistrationGrant] = useState<string>();
    const [password, setPassword] = useState('');
    const [propertyName, setPropertyName] = useState('');
    const [propertyType, setPropertyType] =
        useState<CanonicalCategorySlug>('hostels-pg');
    const [availableFor, setAvailableFor] = useState('all_genders');
    const [cities, setCities] = useState<City[]>([]);
    const [citiesLoading, setCitiesLoading] = useState(true);
    const [citiesError, setCitiesError] = useState<string | null>(null);
    const [selectedCityId, setSelectedCityId] = useState<number | undefined>();
    const [selectedCityName, setSelectedCityName] = useState('');
    const [locality, setLocality] = useState('');
    const [description, setDescription] = useState('');
    const [termsAccepted, setTermsAccepted] = useState(false);

    const [loading, setLoading] = useState(false);
    const [errorMessage, setErrorMessage] = useState('');

    const loadCities = async () => {
        setCitiesLoading(true);
        setCitiesError(null);
        try {
            const res = await PublicApi.getCities();
            const list = Array.isArray(res.data)
                ? res.data.filter((c) => c.is_active !== false)
                : [];
            setCities(list);
            if (list.length > 0) {
                setSelectedCityId((prev) => prev ?? list[0].id);
                setSelectedCityName((prev) => prev || list[0].name);
            }
        } catch (err: any) {
            setCitiesError(
                err?.message || 'Unable to load available cities right now.',
            );
        } finally {
            setCitiesLoading(false);
        }
    };

    useEffect(() => {
        void loadCities();
    }, []);

    const handleRegister = async () => {
        if (!name.trim() || !email.trim() || !password) {
            setErrorMessage('Please fill in your name, email, and password.');
            return;
        }

        if (otpEnabled && !registrationGrant) {
            setErrorMessage('Verify your mobile number before registering.');
            return;
        }
        if (!phone.trim()) {
            setErrorMessage(
                'Please provide your mandatory mobile phone number.',
            );
            return;
        }

        if (!propertyName.trim()) {
            setErrorMessage(
                'Please provide the name of your accommodation property.',
            );
            return;
        }

        if (!selectedCityId && !selectedCityName.trim()) {
            setErrorMessage('Please select your property city.');
            return;
        }

        if (!locality.trim()) {
            setErrorMessage(
                'Please enter the property locality or neighborhood.',
            );
            return;
        }

        if (password.length < 8) {
            setErrorMessage('Password must be at least 8 characters long.');
            return;
        }

        if (!termsAccepted) {
            setErrorMessage(
                'Please accept the MalonStays Partner Agreement and Terms.',
            );
            return;
        }

        setLoading(true);
        setErrorMessage('');

        try {
            await registerPartner({
                name: name.trim(),
                email: email.trim(),
                phone: phone.trim(),
                registration_token: otpEnabled ? registrationGrant : undefined,
                password,
                property_name: propertyName.trim(),
                property_type: propertyType,
                available_for: availableFor,
                city_id: selectedCityId,
                location: selectedCityName,
                locality: locality.trim(),
                description: description.trim() || undefined,
                terms: termsAccepted,
                terms_accepted: termsAccepted,
            });

            router.replace('/(partner)/dashboard');
        } catch (err: any) {
            setErrorMessage(
                err?.message ||
                    'Partner registration failed. Please review your details.',
            );
        } finally {
            setLoading(false);
        }
    };

    const getCategoryIcon = (slug: CanonicalCategorySlug) => {
        switch (slug) {
            case 'hostels-pg':
                return Building2;
            case 'homestays':
                return Home;
            case 'co-living':
                return Users;
        }
    };

    return (
        <KeyboardAvoidingView
            behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
            style={[styles.keyboardView, { backgroundColor: theme.background }]}
        >
            <ScrollView
                contentContainerStyle={styles.container}
                keyboardShouldPersistTaps="handled"
            >
                <View style={styles.header}>
                    <BrandLogo
                        size={156}
                        tone={isDark ? 'light' : 'dark'}
                        style={styles.brandLogo}
                    />
                    <View
                        style={[
                            styles.badge,
                            { backgroundColor: theme.secondarySurface },
                        ]}
                    >
                        <Text
                            style={[
                                styles.badgeText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            PARTNER ONBOARDING
                        </Text>
                    </View>
                    <Text style={[styles.title, { color: theme.textPrimary }]}>
                        List Your Property
                    </Text>
                    <Text
                        style={[
                            styles.subtitle,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Join MalonStays to reach verified tenants with seamless
                        monthly billing, meal disclosures, and guaranteed
                        payouts.
                    </Text>
                </View>

                {errorMessage ? (
                    <View
                        style={[
                            styles.errorBox,
                            {
                                backgroundColor: theme.errorBg,
                                borderColor: theme.errorBorder,
                            },
                        ]}
                    >
                        <AlertCircle
                            size={16}
                            color={theme.errorFg}
                            style={{ marginRight: 6 }}
                        />
                        <Text
                            style={[styles.errorText, { color: theme.errorFg }]}
                        >
                            {errorMessage}
                        </Text>
                    </View>
                ) : null}

                <View
                    style={[
                        styles.form,
                        {
                            backgroundColor: theme.surface,
                            borderColor: theme.border,
                        },
                    ]}
                >
                    <Text
                        style={[
                            styles.sectionHeading,
                            { color: theme.textPrimary },
                        ]}
                    >
                        1. Partner Account Details
                    </Text>
                    <Input
                        label="Partner / Owner Full Name"
                        placeholder="K. Venkat Rao"
                        value={name}
                        onChangeText={setName}
                    />
                    <Input
                        label="Email Address"
                        placeholder="venkat@stayhostel.com"
                        keyboardType="email-address"
                        autoCapitalize="none"
                        value={email}
                        onChangeText={setEmail}
                    />
                    <Input
                        label="Mobile Phone (Mandatory)"
                        placeholder="+91 98765 43210"
                        keyboardType="phone-pad"
                        value={phone}
                        onChangeText={(value) => {
                            setPhone(value);
                            setRegistrationGrant(undefined);
                        }}
                    />
                    {otpEnabled && (
                        <RegistrationPhoneVerification
                            role="partner"
                            phone={phone}
                            verified={Boolean(registrationGrant)}
                            onVerified={setRegistrationGrant}
                        />
                    )}
                    <Input
                        label="Password (min 8 characters)"
                        placeholder="••••••••"
                        secureTextEntry
                        value={password}
                        onChangeText={setPassword}
                    />

                    <Text
                        style={[
                            styles.sectionHeading,
                            { color: theme.textPrimary, marginTop: Spacing.lg },
                        ]}
                    >
                        2. Property Details
                    </Text>
                    <Input
                        label="Property / Stay Name"
                        placeholder="Sri Lakshmi Luxury Stays"
                        value={propertyName}
                        onChangeText={setPropertyName}
                    />

                    {/* Canonical Category Selector (3 Canonical Categories) */}
                    <Text
                        style={[
                            styles.fieldLabel,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Property Type (Canonical Category)
                    </Text>
                    <View style={styles.categoryRow}>
                        {CANONICAL_CATEGORIES.map((cat) => {
                            const isSelected = propertyType === cat.slug;
                            const IconComp = getCategoryIcon(cat.slug);
                            return (
                                <TouchableOpacity
                                    key={cat.slug}
                                    activeOpacity={0.8}
                                    onPress={() => setPropertyType(cat.slug)}
                                    style={[
                                        styles.categoryOption,
                                        {
                                            backgroundColor: isSelected
                                                ? theme.selectedBg
                                                : theme.surfaceSubtle,
                                            borderColor: isSelected
                                                ? theme.primaryAction
                                                : theme.border,
                                        },
                                    ]}
                                >
                                    <IconComp
                                        size={16}
                                        color={
                                            isSelected
                                                ? theme.selectedText
                                                : theme.textPrimary
                                        }
                                    />
                                    <Text
                                        style={[
                                            styles.categoryOptionText,
                                            {
                                                color: isSelected
                                                    ? theme.selectedText
                                                    : theme.textPrimary,
                                            },
                                        ]}
                                    >
                                        {cat.name}
                                    </Text>
                                </TouchableOpacity>
                            );
                        })}
                    </View>

                    {/* Available For / Gender Policy */}
                    <Text
                        style={[
                            styles.fieldLabel,
                            { color: theme.textSecondary, marginTop: Spacing.md },
                        ]}
                    >
                        Available For (Gender Eligibility)
                    </Text>
                    <View style={styles.radioRow}>
                        {GENDER_OPTIONS.map((g) => {
                            const isSelected = availableFor === g.value;
                            return (
                                <TouchableOpacity
                                    key={g.value}
                                    activeOpacity={0.8}
                                    onPress={() => setAvailableFor(g.value)}
                                    style={[
                                        styles.radioPill,
                                        {
                                            backgroundColor: isSelected
                                                ? theme.selectedBg
                                                : theme.surfaceSubtle,
                                            borderColor: isSelected
                                                ? theme.primaryAction
                                                : theme.border,
                                        },
                                    ]}
                                >
                                    <Text
                                        style={[
                                            styles.radioPillText,
                                            {
                                                color: isSelected
                                                    ? theme.selectedText
                                                    : theme.textSecondary,
                                            },
                                        ]}
                                    >
                                        {g.label}
                                    </Text>
                                </TouchableOpacity>
                            );
                        })}
                    </View>

                    {/* City / Location */}
                    <Text
                        style={[
                            styles.fieldLabel,
                            { color: theme.textSecondary, marginTop: Spacing.md },
                        ]}
                    >
                        Location City
                    </Text>
                    {citiesLoading ? (
                        <View style={styles.cityLoadingRow}>
                            <ActivityIndicator
                                size="small"
                                color={theme.primaryAction}
                            />
                            <Text
                                style={[
                                    styles.cityLoadingText,
                                    { color: theme.textSecondary },
                                ]}
                            >
                                Loading active cities…
                            </Text>
                        </View>
                    ) : citiesError ? (
                        <View
                            style={[
                                styles.cityErrorRow,
                                { backgroundColor: theme.errorBg },
                            ]}
                        >
                            <Text
                                style={[
                                    styles.cityErrorText,
                                    { color: theme.errorFg },
                                ]}
                            >
                                {citiesError}
                            </Text>
                            <TouchableOpacity
                                style={[
                                    styles.cityRetryBtn,
                                    { backgroundColor: theme.primaryAction },
                                ]}
                                accessibilityRole="button"
                                onPress={() => void loadCities()}
                            >
                                <Text
                                    style={[
                                        styles.cityRetryText,
                                        { color: theme.primaryActionText },
                                    ]}
                                >
                                    Retry
                                </Text>
                            </TouchableOpacity>
                        </View>
                    ) : (
                        <View style={styles.radioRow}>
                            {cities.map((city) => {
                                const isSelected = selectedCityId === city.id;
                                return (
                                    <TouchableOpacity
                                        key={city.id}
                                        activeOpacity={0.8}
                                        accessibilityRole="button"
                                        accessibilityState={{
                                            selected: isSelected,
                                        }}
                                        onPress={() => {
                                            setSelectedCityId(city.id);
                                            setSelectedCityName(city.name);
                                        }}
                                        style={[
                                            styles.cityPill,
                                            {
                                                backgroundColor: isSelected
                                                    ? theme.selectedBg
                                                    : theme.surfaceSubtle,
                                                borderColor: isSelected
                                                    ? theme.primaryAction
                                                    : theme.border,
                                            },
                                        ]}
                                    >
                                        <Text
                                            style={[
                                                styles.cityPillText,
                                                {
                                                    color: isSelected
                                                        ? theme.selectedText
                                                        : theme.textSecondary,
                                                },
                                            ]}
                                        >
                                            {city.name}
                                        </Text>
                                    </TouchableOpacity>
                                );
                            })}
                        </View>
                    )}

                    <Input
                        label="Locality / Neighborhood"
                        placeholder="e.g. Brodipet, Arundelpet, Madhapur"
                        value={locality}
                        onChangeText={setLocality}
                    />

                    <Input
                        label="Description (Optional)"
                        placeholder="Brief overview of accommodation, atmosphere, and amenities..."
                        value={description}
                        onChangeText={setDescription}
                        multiline
                        numberOfLines={3}
                    />

                    {/* Terms & Conditions Acceptance */}
                    <View style={styles.termsRow}>
                        <TouchableOpacity
                            style={styles.checkboxHitTarget}
                            activeOpacity={0.8}
                            accessibilityRole="checkbox"
                            accessibilityLabel="Accept Partner Terms & Conditions"
                            accessibilityState={{ checked: termsAccepted }}
                            onPress={() => setTermsAccepted(!termsAccepted)}
                        >
                            <View
                                style={[
                                    styles.checkbox,
                                    {
                                        borderColor: termsAccepted
                                            ? theme.primaryAction
                                            : theme.inputBorder,
                                        backgroundColor: termsAccepted
                                            ? theme.primaryAction
                                            : theme.inputBg,
                                    },
                                ]}
                            >
                                {termsAccepted && (
                                    <Text
                                        style={[
                                            styles.checkmark,
                                            { color: theme.primaryActionText },
                                        ]}
                                    >
                                        ✓
                                    </Text>
                                )}
                            </View>
                        </TouchableOpacity>
                        <Text
                            style={[
                                styles.termsText,
                                { color: theme.textSecondary },
                            ]}
                        >
                            <Text
                                onPress={() => setTermsAccepted(!termsAccepted)}
                            >
                                I accept the{' '}
                            </Text>
                            <Text
                                style={[
                                    styles.termsLink,
                                    { color: theme.textPrimary },
                                ]}
                                onPress={() => router.push('/legal/terms')}
                            >
                                Partner Terms & Conditions
                            </Text>
                            <Text
                                onPress={() => setTermsAccepted(!termsAccepted)}
                            >
                                {' '}
                                and declare my property information is accurate.
                            </Text>
                        </Text>
                    </View>

                    <Button
                        title="Submit Partner Application"
                        variant="primary"
                        size="lg"
                        loading={loading}
                        onPress={handleRegister}
                        style={styles.submitButton}
                    />
                </View>

                <View style={styles.footer}>
                    <Text
                        style={[
                            styles.footerText,
                            { color: theme.textSecondary },
                        ]}
                    >
                        Already registered as a partner?{' '}
                    </Text>
                    <TouchableOpacity
                        style={styles.footerLinkBtn}
                        accessibilityRole="button"
                        onPress={() => router.replace('/(auth)/owner-login')}
                    >
                        <Text
                            style={[
                                styles.linkText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            Partner Sign In
                        </Text>
                    </TouchableOpacity>
                </View>
            </ScrollView>
        </KeyboardAvoidingView>
    );
}

const styles = StyleSheet.create({
    keyboardView: {
        flex: 1,
    },
    container: {
        padding: Spacing.lg,
        paddingBottom: Spacing.xxl * 2,
    },
    header: {
        marginBottom: Spacing.lg,
    },
    brandLogo: {
        alignSelf: 'flex-start',
        marginBottom: Spacing.base,
    },
    badge: {
        paddingHorizontal: Spacing.sm,
        paddingVertical: 3,
        borderRadius: 6,
        alignSelf: 'flex-start',
        marginBottom: Spacing.xs,
    },
    badgeText: {
        fontSize: 10,
        fontWeight: '800',
        letterSpacing: 0.5,
    },
    title: {
        fontSize: Typography.fontSize.xxl,
        fontWeight: '800',
        marginBottom: Spacing.xs,
    },
    subtitle: {
        fontSize: Typography.fontSize.sm,
        lineHeight: 20,
    },
    errorBox: {
        flexDirection: 'row',
        alignItems: 'center',
        padding: Spacing.md,
        borderRadius: BorderRadius.md,
        marginBottom: Spacing.base,
        borderWidth: 1,
    },
    errorText: {
        flex: 1,
        fontSize: Typography.fontSize.sm,
        fontWeight: '600',
    },
    form: {
        padding: Spacing.lg,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
    },
    sectionHeading: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '800',
        letterSpacing: 0.5,
        textTransform: 'uppercase',
        marginBottom: Spacing.sm,
    },
    fieldLabel: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '700',
        marginBottom: 6,
        textTransform: 'uppercase',
    },
    categoryRow: {
        flexDirection: 'row',
        gap: 8,
        marginBottom: Spacing.sm,
    },
    categoryOption: {
        flex: 1,
        minHeight: 44,
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'center',
        paddingVertical: 10,
        paddingHorizontal: 6,
        borderRadius: BorderRadius.sm,
        borderWidth: 1,
        gap: 6,
    },
    categoryOptionText: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '700',
    },
    radioRow: {
        flexDirection: 'row',
        flexWrap: 'wrap',
        gap: 8,
        marginBottom: Spacing.sm,
    },
    radioPill: {
        minHeight: 44,
        justifyContent: 'center',
        paddingHorizontal: Spacing.md,
        paddingVertical: 8,
        borderRadius: BorderRadius.full,
        borderWidth: 1,
    },
    radioPillText: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
    },
    cityLoadingRow: {
        flexDirection: 'row',
        alignItems: 'center',
        gap: 8,
        paddingVertical: 12,
        marginBottom: Spacing.sm,
    },
    cityLoadingText: {
        fontFamily: Typography.fontFamily.body,
        fontSize: 13,
    },
    cityErrorRow: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        padding: Spacing.sm,
        borderRadius: BorderRadius.md,
        marginBottom: Spacing.md,
    },
    cityErrorText: {
        flex: 1,
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 12,
        marginRight: 8,
    },
    cityRetryBtn: {
        minHeight: 36,
        paddingHorizontal: 12,
        justifyContent: 'center',
        borderRadius: BorderRadius.sm,
    },
    cityRetryText: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 12,
    },
    cityPill: {
        minHeight: 44,
        justifyContent: 'center',
        paddingHorizontal: Spacing.md,
        paddingVertical: 8,
        borderRadius: BorderRadius.full,
        borderWidth: 1,
    },
    cityPillText: {
        fontSize: Typography.fontSize.xs,
        fontWeight: '600',
    },
    termsRow: {
        flexDirection: 'row',
        alignItems: 'center',
        marginTop: Spacing.xs,
        marginBottom: Spacing.md,
    },
    checkboxHitTarget: {
        width: 44,
        height: 44,
        alignItems: 'center',
        justifyContent: 'center',
        marginLeft: -10,
    },
    checkbox: {
        width: 22,
        height: 22,
        borderWidth: 2,
        borderRadius: 5,
        alignItems: 'center',
        justifyContent: 'center',
    },
    footerLinkBtn: {
        minHeight: 44,
        justifyContent: 'center',
        paddingHorizontal: 6,
    },
    checkmark: {
        fontSize: 12,
        fontWeight: 'bold',
    },
    termsText: {
        flex: 1,
        fontSize: Typography.fontSize.xs,
        lineHeight: 18,
    },
    termsLink: {
        fontWeight: '700',
        textDecorationLine: 'underline',
    },
    submitButton: {
        marginTop: Spacing.sm,
    },
    footer: {
        alignItems: 'center',
        marginTop: Spacing.lg,
    },
    footerText: {
        fontSize: Typography.fontSize.sm,
    },
    linkText: {
        fontSize: Typography.fontSize.sm,
        fontWeight: '700',
        marginTop: 2,
        textDecorationLine: 'underline',
    },
});
