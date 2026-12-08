import React from 'react';
import { StyleSheet, Text, TouchableOpacity, View } from 'react-native';
import * as Clipboard from 'expo-clipboard';
import { BorderRadius, Spacing } from '../theme/spacing';
import { useAppTheme } from '../theme/ThemeContext';
import { Typography } from '../theme/typography';
import { Button } from './Button';

interface ErrorBoundaryProps {
    children: React.ReactNode;
}

interface ErrorBoundaryState {
    hasError: boolean;
    diagnosticCode: string | null;
    timestamp: string | null;
    copied: boolean;
}

function generateDiagnosticCode(): string {
    const timeSegment = Date.now().toString(36).toUpperCase().slice(-5);
    const randSegment = Math.floor(1000 + Math.random() * 9000)
        .toString(36)
        .toUpperCase();
    return `ERR-${timeSegment}-${randSegment}`;
}

export class ErrorBoundary extends React.Component<
    ErrorBoundaryProps,
    ErrorBoundaryState
> {
    private copyTimer: ReturnType<typeof setTimeout> | null = null;

    constructor(props: ErrorBoundaryProps) {
        super(props);
        this.state = {
            hasError: false,
            diagnosticCode: null,
            timestamp: null,
            copied: false,
        };
    }

    static getDerivedStateFromError(): Partial<ErrorBoundaryState> {
        return {
            hasError: true,
            diagnosticCode: generateDiagnosticCode(),
            timestamp: new Date().toISOString(),
            copied: false,
        };
    }

    componentDidCatch(error: Error, errorInfo: React.ErrorInfo): void {
        // Redacted internal logging — do not log private user state to console
        console.error('[ErrorBoundary] Render exception caught:', {
            diagnosticCode: this.state.diagnosticCode,
            name: error?.name,
            componentStack: errorInfo?.componentStack?.slice(0, 500),
        });
    }

    componentWillUnmount(): void {
        if (this.copyTimer) {
            clearTimeout(this.copyTimer);
            this.copyTimer = null;
        }
    }

    private handleReset = (): void => {
        this.setState({
            hasError: false,
            diagnosticCode: null,
            timestamp: null,
            copied: false,
        });
    };

    private handleCopyCode = async (): Promise<void> => {
        if (!this.state.diagnosticCode) return;
        const textToCopy = `MalonStays Diagnostic Reference: ${this.state.diagnosticCode}\nTimestamp: ${this.state.timestamp}`;
        await Clipboard.setStringAsync(textToCopy);
        this.setState({ copied: true });
        if (this.copyTimer) {
            clearTimeout(this.copyTimer);
        }
        this.copyTimer = setTimeout(() => {
            this.copyTimer = null;
            this.setState({ copied: false });
        }, 3000);
    };

    render(): React.ReactNode {
        if (!this.state.hasError) {
            return this.props.children;
        }

        return (
            <ErrorBoundaryFallback
                diagnosticCode={this.state.diagnosticCode}
                timestamp={this.state.timestamp}
                copied={this.state.copied}
                onCopyCode={() => void this.handleCopyCode()}
                onReset={this.handleReset}
            />
        );
    }
}

function ErrorBoundaryFallback({
    diagnosticCode,
    timestamp,
    copied,
    onCopyCode,
    onReset,
}: {
    diagnosticCode: string | null;
    timestamp: string | null;
    copied: boolean;
    onCopyCode: () => void;
    onReset: () => void;
}) {
    const { theme } = useAppTheme();

    return (
        <View
            style={[styles.container, { backgroundColor: theme.background }]}
        >
            <View
                style={[
                    styles.card,
                    {
                        backgroundColor: theme.surface,
                        borderColor: theme.border,
                        shadowColor: '#000000',
                    },
                ]}
            >
                <View style={styles.badgeWrapper}>
                    <Text
                        style={[styles.eyebrow, { color: theme.textSecondary }]}
                    >
                        MALONSTAYS APP RECOVERY
                    </Text>
                </View>

                <Text style={[styles.title, { color: theme.textPrimary }]}>
                    Something went wrong
                </Text>

                <Text style={[styles.message, { color: theme.textSecondary }]}>
                    The application encountered an unexpected problem loading
                    this screen. You can try reloading the view or returning to
                    the main screen. If this continues, please share the
                    diagnostic code below with MalonStays Support.
                </Text>

                {/* Privacy-Safe Diagnostic Box (No raw exception leakage) */}
                <View
                    style={[
                        styles.diagnosticCard,
                        {
                            backgroundColor: theme.surfaceSubtle,
                            borderColor: theme.border,
                        },
                    ]}
                >
                    <View style={styles.diagnosticRow}>
                        <Text
                            style={[
                                styles.diagnosticLabel,
                                { color: theme.textMuted },
                            ]}
                        >
                            Reference Code:
                        </Text>
                        <Text
                            style={[
                                styles.diagnosticValue,
                                { color: theme.textPrimary },
                            ]}
                        >
                            {diagnosticCode ?? 'ERR-UNKNOWN'}
                        </Text>
                    </View>
                    <View style={styles.diagnosticRow}>
                        <Text
                            style={[
                                styles.diagnosticLabel,
                                { color: theme.textMuted },
                            ]}
                        >
                            Recorded:
                        </Text>
                        <Text
                            style={[
                                styles.diagnosticMeta,
                                { color: theme.textSecondary },
                            ]}
                        >
                            {timestamp
                                ? new Date(timestamp).toLocaleTimeString()
                                : 'Just now'}
                        </Text>
                    </View>

                    <TouchableOpacity
                        style={styles.copyBtn}
                        onPress={onCopyCode}
                        activeOpacity={0.7}
                        accessibilityRole="button"
                        accessibilityLabel="Copy diagnostic code to clipboard"
                    >
                        <Text
                            style={[
                                styles.copyBtnText,
                                { color: theme.textPrimary },
                            ]}
                        >
                            {copied
                                ? '✓ Reference Code Copied'
                                : 'Copy Reference for Support'}
                        </Text>
                    </TouchableOpacity>
                </View>

                <View style={styles.actionButtons}>
                    <Button
                        title="Reload Screen"
                        onPress={onReset}
                        style={{ marginBottom: Spacing.sm }}
                    />
                </View>
            </View>
        </View>
    );
}

const styles = StyleSheet.create({
    container: {
        flex: 1,
        alignItems: 'center',
        justifyContent: 'center',
        padding: Spacing.lg,
    },
    card: {
        width: '100%',
        maxWidth: 420,
        borderRadius: BorderRadius.xl,
        padding: Spacing.xl,
        borderWidth: 1,
        shadowOffset: { width: 0, height: 4 },
        shadowOpacity: 0.08,
        shadowRadius: 12,
        elevation: 3,
    },
    badgeWrapper: {
        marginBottom: Spacing.sm,
    },
    eyebrow: {
        fontFamily: Typography.fontFamily.headingExtraBold,
        fontSize: 11,
        letterSpacing: 1.5,
    },
    title: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 22,
        marginBottom: Spacing.sm,
    },
    message: {
        fontFamily: Typography.fontFamily.body,
        fontSize: 14,
        lineHeight: 20,
        marginBottom: Spacing.lg,
    },
    diagnosticCard: {
        borderRadius: BorderRadius.md,
        padding: Spacing.md,
        borderWidth: 1,
        marginBottom: Spacing.xl,
    },
    diagnosticRow: {
        flexDirection: 'row',
        justifyContent: 'space-between',
        alignItems: 'center',
        marginBottom: Spacing.xs,
    },
    diagnosticLabel: {
        fontFamily: Typography.fontFamily.bodyMedium,
        fontSize: 12,
    },
    diagnosticValue: {
        fontFamily: Typography.fontFamily.heading,
        fontSize: 13,
        letterSpacing: 0.5,
    },
    diagnosticMeta: {
        fontFamily: Typography.fontFamily.body,
        fontSize: 12,
    },
    copyBtn: {
        marginTop: Spacing.sm,
        paddingVertical: Spacing.xs,
        alignItems: 'center',
    },
    copyBtnText: {
        fontFamily: Typography.fontFamily.bodyBold,
        fontSize: 12,
        textDecorationLine: 'underline',
    },
    actionButtons: {
        width: '100%',
    },
});
