import { Radio, RadioGroup, RadioIndicator } from '@ui-sdk/react/radio'
import type { ReactNode } from 'react'

import type { RadioFieldProps } from '../core/contract'
import { ownValue, validationMessages } from '../core/object'
import { useField } from './component-methods'
import { FieldWrapper } from './field-wrapper'
import { gridStyle } from './grid'
import { withInputAttributes } from './input-attributes'
import { OptionLabel } from './option-label'
import { distinctOptions, useReconcileOptions } from './select'

/** A single choice in a schema form, shown as a list, inline or as cards. */
export function RadioField(
    props: RadioFieldProps & { slots?: Record<string, ReactNode> },
) {
    const { name, descriptions, inline, cards, disabled, required, live } =
        props
    const field = useField(props)
    const options = distinctOptions(props.options)
    const hasDescriptions = Object.keys(descriptions).length > 0
    const value = typeof field.value === 'string' ? field.value : null
    useReconcileOptions({
        name,
        options: props.options,
        flatOptions: options,
        value,
        commit: field.commit,
        disabled,
    })

    const invalid = validationMessages(field.error).length > 0
    const describedBy = [
        props.helperText && field.descriptionId,
        invalid && field.errorId,
    ]
        .filter(Boolean)
        .join(' ')
    const columns = !inline && props.columns
    const tabStop =
        options.find((option) => !option.disabled && option.value === value) ??
        options.find((option) => !option.disabled)
    const inputAttributes = withInputAttributes(props.extraInputAttributes, {
        className: ['fi-radio-input', invalid ? 'fi-invalid' : 'fi-valid'].join(
            ' ',
        ),
        'aria-describedby': describedBy || undefined,
    })

    return (
        <FieldWrapper {...props} field={field}>
            <RadioGroup
                {...withInputAttributes(props.extraAttributes, {
                    className: [
                        'fi-fo-radio',
                        cards && 'fi-fo-radio-cards',
                        inline && 'fi-inline',
                        columns && 'fi-sc',
                        columns &&
                            props.gridDirection !== 'row' &&
                            'fi-grid-direction-col',
                    ]
                        .filter(Boolean)
                        .join(' '),
                    ...(columns && {
                        'data-columns': '',
                        style: {
                            ...gridStyle({ columns }),
                            '--option-count': options.length,
                        },
                    }),
                })}
                name={name}
                aria-description={props.hint ?? undefined}
                value={value}
                disabled={disabled}
                required={required && !disabled}
                onValueChange={live?.onBlur ? field.setValue : field.commit}
                onBlur={(event) => {
                    if (!event.currentTarget.contains(event.relatedTarget))
                        field.blurred()
                }}
            >
                {options.map((option) => {
                    const description = hasDescriptions
                        ? ownValue(descriptions, option.value)
                        : option.description
                    return (
                        <label key={option.value} className="fi-fo-radio-label">
                            <Radio
                                {...inputAttributes}
                                id={tabStop === option ? field.id : undefined}
                                aria-invalid={
                                    (invalid && tabStop === option) || undefined
                                }
                                value={option.value}
                                disabled={option.disabled}
                            >
                                <RadioIndicator />
                            </Radio>
                            <span className="fi-fo-radio-label-text">
                                <span>
                                    <OptionLabel label={option.label} />
                                </span>
                                {description && (
                                    <bdi className="fi-fo-radio-label-description">
                                        <OptionLabel label={description} />
                                    </bdi>
                                )}
                            </span>
                        </label>
                    )
                })}
            </RadioGroup>
        </FieldWrapper>
    )
}
