import React, { useEffect, useState } from 'react';
import {
    ActivityIndicator,
    Alert,
    KeyboardAvoidingView,
    Linking,
    Platform,
    ScrollView,
    StyleSheet,
    Text,
    TouchableOpacity,
    View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useRouter } from 'expo-router';
import {
    ChevronDown,
    ChevronUp,
    Mail,
    Phone,
} from 'lucide-react-native';
import { useAuth } from '../src/auth/AuthContext';
import { CustomerApi } from '../src/api/customer';
import { PublicApi } from '../src/api/public';
import { AppHeader } from '../src/components/AppHeader';
import { MascotIllustration } from '../src/components/brand/MascotIllustration';
import { Button } from '../src/components/Button';
import { Input } from '../src/components/Input';
import { BorderRadius, Spacing } from '../src/theme/spacing';
import { MalonPalette } from '../src/theme/tokens';
import { useAppTheme } from '../src/theme/ThemeContext';

interface FaqItem {
    id: number;
    question: string;
    answer: string;
    category?: string;
}

const SUBJECTS = [
    { value: 'booking', label: 'Booking' },
    { value: 'partner', label: 'Partner' },
    { value: 'general', label: 'General' },
] as const;

export default function HelpCentreScreen() {
    const router = useRouter();
    const { user, authState } = useAuth();
    const { theme, isDark } = useAppTheme();
    const [faqs, setFaqs] = useState<FaqItem[]>([]);
    const [loadingFaqs, setLoadingFaqs] = useState(true);
    const [faqsError, setFaqsError] = useState<string | null>(null);
    const [openId, setOpenId] = useState<number | null>(null);
    const [name, setName] = useState(user?.name ?? '');
    const [email, setEmail] = useState(user?.email ?? '');
    const [mobile, setMobile] = useState(user?.phone ?? '');
    const [subject, setSubject] =
        useState<(typeof SUBJECTS)[number]['value']>('booking');
    const [message, setMessage] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');

    const loadFaqs = () => {
        setLoadingFaqs(true);
        setFaqsError(null);
        PublicApi.getFaqs()
            .then((res) => {
                setFaqs(Array.isArray(res.data) ? res.data : []);
            })
            .catch((err: any) => {
                setFaqsError(err?.message || 'Unable to load FAQs right now.');
            })
            .finally(() => setLoadingFaqs(false));
    };

    useEffect(() => {
        loadFaqs();
    }, []);

    const isCustomerAuthed = authState === 'customer_authenticated';

    const handleSubmit = async () => {
        if (
            !name.trim() ||
            !email.trim() ||
            !mobile.trim() ||
            !message.trim()
        ) {
            setError('Please complete all fields so we can help you.');
            return;
        }

        setSubmitting(true);
        setError('');
        try {
            if (isCustomerAuthed) {
                const subjectLabel =
                    SUBJECTS.find((s) => s.value === subject)?.label ||
                    'General';
                const ticketRes = await CustomerApi.createSupportTicket({
                    subject: `[${subjectLabel}] Inquiry from ${name.trim()}`,
                    category: subject === 'booking' ? 'booking' : 'general',
                    priority: 'standard',
                    message: `${message.trim()}\n\nContact Phone: ${mobile.trim()}`,
                });
                const ref = ticketRes.data?.ticket_reference;
                setMessage('');
                Alert.alert(
                    'Support Ticket Created',
                    ref
                        ? `Your tracked support ticket (${ref}) has been submitted to MalonStays Support.`
                        : 'Your tracked support ticket has been submitted.',
                    [
                        ...(ref
                            ? [
                                  {
                                      text: 'View Ticket',
                                      onPress: () =>
                                          router.push(
                                              `/(customer)/support/ticket/${ref}`,
                                          ),
                                  },
                              ]
                            : []),
                        { text: 'OK' },
                    ],
                );
                return;
            }

            const emailSubject = encodeURIComponent(
                `MalonStays ${subject.toUpperCase()} Support Inquiry - ${name.trim()}`,
            );
            const emailBody = encodeURIComponent(
                `Name: ${name.trim()}\nEmail: ${email.trim()}\nPhone: ${mobile.trim()}\n\nMessage:\n${message.trim()}`,
            );
            const mailtoUrl = `mailto:support@malonstays.com?subject=${emailSubject}&body=${emailBody}`;
            const canOpen = await Linking.canOpenURL(mailtoUrl);
            if (!canOpen) {
                setError(
                    'Email app unavailable on this device. Please email support@malonstays.com directly or sign in to create a tracked ticket.',
                );
                return;
            }
            await Linking.openURL(mailtoUrl);
            setMessage('');
        } catch (err: any) {
            setError(
                err?.message ||
                    'Could not submit your inquiry. Please try again.',
            );
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <SafeAreaView
            style={[styles.container, { backgroundColor: theme.background }]}
            edges={['bottom']}
        >
            <AppHeader title="Help Centre" showBack />
            <KeyboardAvoidingView
                style={{ flex: 1 }}
                behavior={Platform.OS === 'ios' ? 'padding' : 'height'}
            >
                <ScrollView
                    contentContainerStyle={styles.content}
                    keyboardShouldPersistTaps="handled"
                >
                    <View
                        style={[
                            styles.hero,
                            {
                                backgroundColor: isDark
                                    ? theme.surface
                                    : MalonPalette.charcoal,
                                borderWidth: isDark ? 1 : 0,
                                borderColor: theme.border,
                            },
                        ]}
                    >
                        <MascotIllustration
                            variant="customer-support"
                            size="sm"
                            decorative
                            style={{ marginBottom: Spacing.xs }}
                        />
                        <Text style={styles.heroTitle}>How can we help?</Text>
                        <Text style={styles.heroSubtitle}>
                            Browse common questions or reach our support desk
                            directly.
                        </Text>
                    </View>

                    <View style={styles.contactRow}>
                        <View
                            style={[
                                styles.contactCard,
                                {
                                    backgroundColor: theme.surface,
                                    borderColor: theme.border,
                                },
                            ]}
                            accessibilityLabel="Phone Support Pending Owner Confirmation"
                        >
                            <Phone size={18} color={theme.textPrimary} />
                            <Text
                                style={[
                                    styles.contactLabel,
                                    { color: theme.textMuted },
                                ]}
                            >
                                Call us
                            </Text>
                            <Text
                                style={[
                                    styles.contactValue,
                                    { color: theme.textPrimary },
                                ]}
                            >
                                Pending confirmation
                            </Text>
                        </View>
                        <TouchableOpacity
                            style={[
                                styles.contactCard,
                                {
                                    backgroundColor: theme.surface,
                                    borderColor: theme.border,
                                },
                            ]}
                            onPress={() =>
                                void Linking.openURL(
                                    'mailto:support@malonstays.com',
                                )
                            }
                            activeOpacity={0.85}
                            accessibilityRole="button"
                            accessibilityLabel="Email MalonStays Support"
                        >
                            <Mail size={18} color={theme.textPrimary} />
                            <Text
                                style={[
                                    styles.contactLabel,
                                    { color: theme.textMuted },
                                ]}
                            >
                                Email
                            </Text>
                            <Text
                                style={[
                                    styles.contactValue,
                                    { color: theme.textPrimary },
                                ]}
                            >
                                support@malonstays.com
                            </Text>
                        </TouchableOpacity>
                    </View>

                    <Text
                        style={[
                            styles.sectionTitle,
                            { color: theme.textPrimary },
                        ]}
                    >
                        Frequently Asked Questions
                    </Text>
                    {loadingFaqs ? (
                        <ActivityIndicator
                            color={theme.primaryAction}
                            style={styles.loader}
                        />
                    ) : faqsError ? (
                        <View
                            style={[
                                styles.faqCard,
                                {
                                    backgroundColor: theme.surface,
                                    borderColor: theme.border,
                                },
                            ]}
                        >
                            <View style={{ padding: Spacing.base }}>
                                <Text
                                    style={[
                                        styles.errorText,
                                        { color: theme.errorFg },
                                    ]}
                                >
                                    {faqsError}
                                </Text>
                                <Button
                                    title="Retry FAQs"
                                    variant="outline"
                                    size="sm"
                                    onPress={loadFaqs}
                                />
                            </View>
                        </View>
                    ) : faqs.length === 0 ? (
                        <Text
                            style={[
                                styles.mutedText,
                                { color: theme.textSecondary },
                            ]}
                        >
                            FAQs are unavailable right now. Send us a message
                            below.
                        </Text>
                    ) : (
                        faqs.map((faq) => {
                            const isOpen = openId === faq.id;
                            return (
                                <View
                                    key={faq.id}
                                    style={[
                                        styles.faqCard,
                                        {
                                            backgroundColor: theme.surface,
                                            borderColor: theme.border,
                                        },
                                    ]}
                                >
                                    <TouchableOpacity
                                        style={styles.faqHeader}
                                        onPress={() =>
                                            setOpenId(isOpen ? null : faq.id)
                                        }
                                        activeOpacity={0.7}
                                        accessibilityRole="button"
                                    >
                                        <Text
                                            style={[
                                                styles.faqQuestion,
                                                { color: theme.textPrimary },
                                            ]}
                                        >
                                            {faq.question}
                                        </Text>
                                        {isOpen ? (
                                            <ChevronUp
                                                size={18}
                                                color={theme.textMuted}
                                            />
                                        ) : (
                                            <ChevronDown
                                                size={18}
                                                color={theme.textMuted}
                                            />
                                        )}
                                    </TouchableOpacity>
                                    {isOpen ? (
                                        <Text
                                            style={[
                                                styles.faqAnswer,
                                                { color: theme.textSecondary },
                                            ]}
                                        >
                                            {faq.answer}
                                        </Text>
                                    ) : null}
                                </View>
                            );
                        })
                    )}

                    <Text
                        style={[
                            styles.sectionTitle,
                            { color: theme.textPrimary, marginTop: Spacing.lg },
                        ]}
                    >
                        {isCustomerAuthed
                            ? 'Open a Support Ticket'
                            : 'Email MalonStays Support'}
                    </Text>
                    <View
                        style={[
                            styles.formCard,
                            {
                                backgroundColor: theme.surface,
                                borderColor: theme.border,
                            },
                        ]}
                    >
                        <Input
                            label="Full Name"
                            value={name}
                            onChangeText={setName}
                            placeholder="Your name"
                        />
                        <Input
                            label="Email Address"
                            value={email}
                            onChangeText={setEmail}
                            placeholder="you@example.com"
                            keyboardType="email-address"
                            autoCapitalize="none"
                        />
                        <Input
                            label="Mobile Number"
                            value={mobile}
                            onChangeText={setMobile}
                            placeholder="+91 98765 43210"
                            keyboardType="phone-pad"
                        />

                        <Text
                            style={[
                                styles.fieldLabel,
                                { color: theme.textPrimary },
                            ]}
                        >
                            What is this about?
                        </Text>
                        <View style={styles.subjectRow}>
                            {SUBJECTS.map((option) => {
                                const active = subject === option.value;
                                return (
                                    <TouchableOpacity
                                        key={option.value}
                                        style={[
                                            styles.subjectChip,
                                            {
                                                backgroundColor: active
                                                    ? theme.selectedBg
                                                    : theme.surfaceSubtle,
                                                borderColor: active
                                                    ? theme.primaryAction
                                                    : theme.border,
                                            },
                                        ]}
                                        onPress={() => setSubject(option.value)}
                                        accessibilityRole="button"
                                    >
                                        <Text
                                            style={[
                                                styles.subjectText,
                                                {
                                                    color: active
                                                        ? theme.selectedText
                                                        : theme.textSecondary,
                                                },
                                            ]}
                                        >
                                            {option.label}
                                        </Text>
                                    </TouchableOpacity>
                                );
                            })}
                        </View>

                        <Input
                            label="Message"
                            value={message}
                            onChangeText={setMessage}
                            placeholder="Tell us what happened and how we can help."
                            multiline
                            numberOfLines={5}
                            style={styles.messageInput}
                        />

                        {error ? (
                            <Text
                                style={[
                                    styles.errorText,
                                    { color: theme.errorFg },
                                ]}
                            >
                                {error}
                            </Text>
                        ) : null}

                        <Button
                            title={
                                isCustomerAuthed
                                    ? 'Submit Support Ticket'
                                    : 'Compose Support Email'
                            }
                            onPress={handleSubmit}
                            loading={submitting}
                            size="lg"
                        />
                        {!isCustomerAuthed ? (
                            <Button
                                title="Sign In for In-App Ticket Tracking"
                                variant="outline"
                                onPress={() =>
                                    router.push('/(auth)/customer-login')
                                }
                                style={{ marginTop: Spacing.sm }}
                            />
                        ) : null}
                    </View>

                    <Text
                        style={[styles.hoursText, { color: theme.textMuted }]}
                    >
                        Support hours: 9:00 AM – 9:00 PM IST, Monday to
                        Saturday.
                    </Text>
                </ScrollView>
            </KeyboardAvoidingView>
        </SafeAreaView>
    );
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
    },
    content: {
        padding: Spacing.base,
        paddingBottom: Spacing.xxl,
    },
    hero: {
        borderRadius: BorderRadius.hero,
        padding: Spacing.lg,
        marginBottom: Spacing.base,
    },
    heroTitle: {
        fontSize: 22,
        fontWeight: '800',
        color: MalonPalette.ivory,
        marginTop: Spacing.sm,
    },
    heroSubtitle: {
        fontSize: 13,
        lineHeight: 19,
        color: MalonPalette.sand,
        marginTop: 4,
    },
    contactRow: {
        flexDirection: 'row',
        gap: Spacing.sm,
        marginBottom: Spacing.lg,
    },
    contactCard: {
        flex: 1,
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        padding: Spacing.base,
        gap: 4,
    },
    contactLabel: {
        fontSize: 11,
        fontWeight: '700',
        textTransform: 'uppercase',
        letterSpacing: 0.5,
        marginTop: 4,
    },
    contactValue: {
        fontSize: 12,
        fontWeight: '700',
    },
    sectionTitle: {
        fontSize: 17,
        fontWeight: '800',
        marginBottom: Spacing.sm,
    },
    loader: {
        marginVertical: Spacing.base,
    },
    mutedText: {
        fontSize: 13,
        marginBottom: Spacing.base,
    },
    faqCard: {
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        marginBottom: Spacing.sm,
        overflow: 'hidden',
    },
    faqHeader: {
        flexDirection: 'row',
        alignItems: 'center',
        justifyContent: 'space-between',
        gap: Spacing.sm,
        minHeight: 48,
        padding: Spacing.base,
    },
    faqQuestion: {
        flex: 1,
        fontSize: 13,
        fontWeight: '700',
    },
    faqAnswer: {
        fontSize: 13,
        lineHeight: 19,
        paddingHorizontal: Spacing.base,
        paddingBottom: Spacing.base,
    },
    formCard: {
        borderRadius: BorderRadius.card,
        borderWidth: 1,
        padding: Spacing.base,
    },
    fieldLabel: {
        fontSize: 13,
        fontWeight: '600',
        marginBottom: Spacing.xs,
    },
    subjectRow: {
        flexDirection: 'row',
        gap: Spacing.sm,
        marginBottom: Spacing.md,
    },
    subjectChip: {
        flex: 1,
        minHeight: 44,
        alignItems: 'center',
        justifyContent: 'center',
        paddingVertical: 10,
        borderRadius: BorderRadius.md,
        borderWidth: 1,
    },
    subjectText: {
        fontSize: 12,
        fontWeight: '700',
    },
    messageInput: {
        minHeight: 110,
        textAlignVertical: 'top',
    },
    errorText: {
        fontSize: 13,
        marginBottom: Spacing.sm,
    },
    hoursText: {
        fontSize: 11,
        textAlign: 'center',
        marginTop: Spacing.base,
    },
});
