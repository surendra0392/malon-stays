import * as React from 'react';
import { cn } from '@/lib/utils';

type RadioGroupProps = React.ComponentProps<'fieldset'> & {
    legend?: string;
};

function RadioGroup({
    className,
    legend,
    children,
    ...props
}: RadioGroupProps) {
    return (
        <fieldset
            data-slot="radio-group"
            className={cn('grid gap-2.5', className)}
            {...props}
        >
            {legend && (
                <legend className="font-heading mb-1 text-sm font-medium text-foreground">
                    {legend}
                </legend>
            )}
            {children}
        </fieldset>
    );
}

type RadioOptionProps = Omit<React.ComponentProps<'input'>, 'type'> & {
    label: string;
    description?: string;
};

function RadioOption({
    id,
    label,
    description,
    className,
    disabled,
    ...props
}: RadioOptionProps) {
    const generatedId = React.useId();
    const controlId = id ?? generatedId;

    return (
        <label
            htmlFor={controlId}
            className={cn(
                'flex cursor-pointer items-start gap-3 rounded-xl border border-border bg-card p-3.5 transition-colors hover:bg-[var(--hover-surface)]',
                'has-checked:border-malon-charcoal has-checked:bg-[var(--selected)] dark:has-checked:border-malon-sand',
                'has-focus-visible:ring-[3px] has-focus-visible:ring-ring/35',
                disabled &&
                    'cursor-not-allowed bg-[var(--disabled-bg)] text-[var(--disabled-text)] opacity-60 hover:bg-[var(--disabled-bg)]',
                className,
            )}
        >
            <input
                id={controlId}
                type="radio"
                disabled={disabled}
                className="mt-0.5 size-4 shrink-0 accent-malon-charcoal focus-visible:outline-none dark:accent-malon-sand"
                {...props}
            />
            <span className="grid gap-0.5">
                <span className="font-heading text-sm font-semibold text-foreground">
                    {label}
                </span>
                {description && (
                    <span className="font-body text-xs text-muted-foreground">
                        {description}
                    </span>
                )}
            </span>
        </label>
    );
}

export { RadioGroup, RadioOption };
