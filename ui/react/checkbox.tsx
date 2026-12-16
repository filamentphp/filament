import { Checkbox, CheckboxIndicator } from '@ui-sdk/react/checkbox'
import type { ReactNode } from 'react'

import type { CheckboxFieldProps } from '../core/contract'
import { useField } from './component-methods'
import { FieldWrapper, fieldWrapperSettings } from './field-wrapper'
import { withInputAttributes } from './input-attributes'

/** A checkbox in a schema form, bound to the form value `name`, which is `true` or `false`. */
export function CheckboxField({
    slots,
    ...props
}: CheckboxFieldProps & { slots?: Record<string, ReactNode> }) {
    const field = useField(props)
    const { name, label, helperText, required, disabled, inline } = props
    const invalid = !!field.error

    // The browser's `required` would demand a checked box, but `false` is a value that `required()` accepts.
    const box = (
        <Checkbox
            {...withInputAttributes(props.extraInputAttributes, {})}
            id={field.id}
            className={[
                'fi-checkbox-input',
                invalid ? 'fi-invalid' : 'fi-valid',
            ].join(' ')}
            checked={field.value === true}
            disabled={disabled}
            onCheckedChange={(checked) => field.commit(checked === true)}
        >
            <CheckboxIndicator className="fi-checkbox-input-indicator">
                <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                    <path d="M12.207 4.793a1 1 0 0 1 0 1.414l-5 5a1 1 0 0 1-1.414 0l-2-2a1 1 0 0 1 1.414-1.414L6.5 9.086l4.293-4.293a1 1 0 0 1 1.414 0z" />
                </svg>
            </CheckboxIndicator>
        </Checkbox>
    )
    const isInline = inline && !props.inlineLabel && !props.hiddenLabel

    return (
        <FieldWrapper
            {...fieldWrapperSettings(props, slots)}
            name={name}
            label={label}
            helperText={helperText}
            required={required}
            disabled={disabled}
            announceRequired={required}
            className={[
                'fi-fo-checkbox',
                isInline && 'fi-fo-checkbox-inline',
            ]
                .filter(Boolean)
                .join(' ')}
            field={field}
            labelPrefix={isInline ? box : undefined}
        >
            {isInline ? null : box}
        </FieldWrapper>
    )
}
