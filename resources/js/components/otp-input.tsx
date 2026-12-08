import { useRef, useCallback } from 'react';
import { Input } from '@/components/ui/input';

type Props = {
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    error?: string;
};

export default function OtpInput({ value, onChange, disabled, error }: Props) {
    const inputs = useRef<(HTMLInputElement | null)[]>([]);

    const handleChange = useCallback(
        (index: number, char: string) => {
            if (!/^\d?$/.test(char)) return;
            const arr = value.split('');
            arr[index] = char;
            const next = arr.join('').slice(0, 6);
            onChange(next);
            if (char && index < 5) {
                inputs.current[index + 1]?.focus();
            }
        },
        [value, onChange],
    );

    const handleKeyDown = useCallback(
        (index: number, e: React.KeyboardEvent<HTMLInputElement>) => {
            if (e.key === 'Backspace' && !value[index] && index > 0) {
                inputs.current[index - 1]?.focus();
            }
        },
        [value],
    );

    const handlePaste = useCallback(
        (e: React.ClipboardEvent) => {
            e.preventDefault();
            const pasted = e.clipboardData
                .getData('text')
                .replace(/\D/g, '')
                .slice(0, 6);
            onChange(pasted);
            const focusIndex = Math.min(pasted.length, 5);
            inputs.current[focusIndex]?.focus();
        },
        [onChange],
    );

    return (
        <div className="flex justify-center gap-2" onPaste={handlePaste}>
            {Array.from({ length: 6 }).map((_, i) => (
                <Input
                    key={i}
                    ref={(el) => {
                        inputs.current[i] = el;
                    }}
                    type="text"
                    inputMode="numeric"
                    autoComplete={i === 0 ? 'one-time-code' : 'off'}
                    maxLength={1}
                    value={value[i] || ''}
                    onChange={(e) => handleChange(i, e.target.value)}
                    onKeyDown={(e) => handleKeyDown(i, e)}
                    disabled={disabled}
                    className={`h-12 w-10 text-center text-lg font-semibold ${error ? 'border-red-500' : ''}`}
                    aria-label={`OTP digit ${i + 1}`}
                />
            ))}
        </div>
    );
}
