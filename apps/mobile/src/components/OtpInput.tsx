import { Platform } from 'react-native';
import { Input } from './Input';

type Props = {
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
};

export function OtpInput({ value, onChange, disabled }: Props) {
    return (
        <Input
            label="Six-digit verification code"
            value={value}
            onChangeText={(text) =>
                onChange(text.replace(/\D/g, '').slice(0, 6))
            }
            keyboardType="number-pad"
            textContentType={Platform.OS === 'ios' ? 'oneTimeCode' : undefined}
            autoComplete={
                Platform.OS === 'android' ? 'sms-otp' : 'one-time-code'
            }
            editable={!disabled}
        />
    );
}
