import {
    type ComponentRenderer,
    type FieldProps,
    FieldWrapper,
    InputWrapper,
    useField,
    withInputAttributes,
} from '@filament-hq/ui/react';
import { Input } from '@ui-sdk/react/input';
import type { ReactNode } from 'react';

export interface AmountInputProps extends FieldProps {
    currency: string;
}

export const amountInput: ComponentRenderer<AmountInputProps> = (props, { slots }) => (
    <AmountInput {...props} slots={slots} />
);

/** An amount of money as decimal text, such as `12.50`, with its currency before it. */
function AmountInput({ currency, ...props }: AmountInputProps & { slots: Record<string, ReactNode> }) {
    const field = useField(props);

    return (
        <FieldWrapper {...props} field={field}>
            <InputWrapper prefix={currency} className="acme-amount-input">
                <Input
                    {...withInputAttributes(props.extraInputAttributes, {
                        id: field.id,
                        className: 'fi-input',
                        inputMode: 'decimal',
                        required: props.required,
                        disabled: props.disabled,
                        value: typeof field.value === 'string' ? field.value : '',
                        onValueChange: field.setValue,
                        onBlur: field.blurred,
                    })}
                />
            </InputWrapper>
        </FieldWrapper>
    );
}
