import { Checkbox, CheckboxIndicator } from '@ui-sdk/react/checkbox'
import type { ReactNode } from 'react'

import type { CheckboxFieldProps } from '../core/contract'
import { validationMessages } from '../core/object'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { withInputAttributes } from './input-attributes'

export function CheckboxMark() {
    return (
        <CheckboxIndicator className="fi-checkbox-input-indicator">
            {({ indeterminate }) => (
                <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                    {indeterminate ? (
                        <rect x="3" y="7" width="10" height="2" rx="1" />
                    ) : (
                        <path d="M12.207 4.793a1 1 0 0 1 0 1.414l-5 5a1 1 0 0 1-1.414 0l-2-2a1 1 0 0 1 1.414-1.414L6.5 9.086l4.293-4.293a1 1 0 0 1 1.414 0z" />
                    )}
                </svg>
            )}
        </CheckboxIndicator>
    )
}

/** A checkbox in a schema form, bound to the form value `name`, which is `true` or `false`. */
export function CheckboxField(
    props: CheckboxFieldProps & { slots?: Record<string, ReactNode> },
) {
    const { name, disabled, live, inline } = props
    const attributes = withInputAttributes(
        props.extraAttributes,
        withInputAttributes(props.extraInputAttributes, {
            className: 'fi-checkbox-input',
        }),
    )
    const field = useField({ name, live, extraInputAttributes: attributes })
    const choose = live?.onBlur ? field.setValue : field.commit
    const invalid = validationMessages(field.error).length > 0
    const isInline = inline && !props.inlineLabel && !props.hiddenLabel

    // Native `required` demands a checked box, but `required()` accepts `false`.
    return (
        <FieldWrapper
            {...props}
            announceRequired
            className={['fi-fo-checkbox', isInline && 'fi-fo-checkbox-inline']
                .filter(Boolean)
                .join(' ')}
            field={field}
        >
            <Checkbox
                {...attributes}
                id={field.id}
                name={name}
                className={[
                    attributes.className,
                    invalid ? 'fi-invalid' : 'fi-valid',
                ].join(' ')}
                checked={field.value === true}
                disabled={disabled}
                onCheckedChange={(checked) => choose(checked === true)}
                onBlur={field.blurred}
            >
                <CheckboxMark />
            </Checkbox>
        </FieldWrapper>
    )
}
