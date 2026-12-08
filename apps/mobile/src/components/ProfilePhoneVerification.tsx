import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { OtpApi, type OtpRole, type PhoneAction } from '../api/otp';
import { Colors } from '../theme/colors';
import { Spacing } from '../theme/spacing';
import { Button } from './Button';
import { Input } from './Input';
import { PhoneCodeFlow } from './PhoneCodeFlow';

type Props = {
    role: OtpRole;
    phone: string;
    verified: boolean;
    onVerified: () => Promise<void>;
};

export function ProfilePhoneVerification({
    role,
    phone,
    verified,
    onVerified,
}: Props) {
    const [action, setAction] = useState<PhoneAction | null>(null);
    const [newPhone, setNewPhone] = useState('');
    const [password, setPassword] = useState('');
    const [sent, setSent] = useState(false);
    const [updated, setUpdated] = useState(false);
    const changing = action === 'change';

    function reset() {
        setAction(null);
        setNewPhone('');
        setPassword('');
        setSent(false);
    }

    return (
        <View style={styles.panel}>
            <Text style={styles.label}>Mobile number</Text>
            <Text>
                {phone || 'No mobile number'} ·{' '}
                {verified ? 'Verified' : 'Unverified'}
            </Text>
            {updated ? (
                <Text accessibilityLiveRegion="polite">
                    Mobile verification saved.
                </Text>
            ) : null}
            {action === null ? (
                <>
                    {!!phone && !verified && (
                        <Button
                            title="Verify current number"
                            variant="outline"
                            onPress={() => {
                                setUpdated(false);
                                setAction('verify');
                            }}
                        />
                    )}
                    <Button
                        title="Change mobile number"
                        variant="outline"
                        onPress={() => {
                            setUpdated(false);
                            setAction('change');
                        }}
                    />
                </>
            ) : (
                <>
                    {changing && !sent && (
                        <>
                            <Input
                                label="New mobile number"
                                keyboardType="phone-pad"
                                value={newPhone}
                                onChangeText={setNewPhone}
                            />
                            <Input
                                label="Current password"
                                secureTextEntry
                                value={password}
                                onChangeText={setPassword}
                            />
                        </>
                    )}
                    {sent && (
                        <Text>
                            Enter the code sent to {changing ? newPhone : phone}
                            .
                        </Text>
                    )}
                    <PhoneCodeFlow
                        key={action}
                        disabled={changing && (!newPhone.trim() || !password)}
                        allowResend={!changing}
                        onCodeSent={() => {
                            setSent(true);
                            setPassword('');
                        }}
                        requestCode={async () => {
                            const result = await OtpApi.requestProfile(
                                role,
                                action,
                                changing ? newPhone : undefined,
                                changing ? password : undefined,
                            );
                            return result.data;
                        }}
                        verifyCode={async (challengeId, code) => {
                            await OtpApi.verifyProfile(
                                role,
                                action,
                                challengeId,
                                code,
                                changing ? newPhone : undefined,
                            );
                            reset();
                            setUpdated(true);
                            await onVerified().catch(() => {});
                        }}
                    />
                    <Button title="Cancel" variant="ghost" onPress={reset} />
                </>
            )}
        </View>
    );
}

const styles = StyleSheet.create({
    panel: { gap: Spacing.sm, padding: Spacing.md },
    label: { fontWeight: '600', color: Colors.deepPlum },
});
