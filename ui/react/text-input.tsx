import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@ui-sdk/react/field'
import { Input, InputGroup } from '@ui-sdk/react/input'

import type { TextInputFieldProps } from '../core/contract'
import { useFieldUpdates } from './component-methods'
import { useFormContext } from './form'

export interface TextInputProps {
    name: string
    label: string
    defaultValue?: string
    /** The value, for a controlled input. */
    value?: string
    onValueChange?: (value: string) => void
    onBlur?: () => void
    type?: 'email' | 'password' | 'tel' | 'text' | 'url'
    placeholder?: string
    helperText?: string
    /** The validation message from the server, such as Inertia's `errors.name`. */
    error?: string
    required?: boolean
    disabled?: boolean
    readOnly?: boolean
    autocomplete?: string
    maxLength?: number
    prefix?: string
    suffix?: string
}

export function TextInput({
    name,
    label,
    defaultValue,
    value,
    onValueChange,
    onBlur,
    type = 'text',
    placeholder,
    helperText,
    error,
    required,
    disabled,
    readOnly,
    autocomplete,
    maxLength,
    prefix,
    suffix,
}: TextInputProps) {
    return (
        <Field
            name={name}
            disabled={disabled}
            invalid={error ? true : undefined}
            className="fi-fo-field"
        >
            <FieldLabel className="fi-fo-field-label">{label}</FieldLabel>
            <InputGroup className="fi-input-wrp">
                {prefix && (
                    <span className="fi-input-wrp-prefix">{prefix}</span>
                )}
                <Input
                    className="fi-input"
                    type={type}
                    defaultValue={defaultValue}
                    value={value}
                    onValueChange={onValueChange}
                    onBlur={onBlur}
                    placeholder={placeholder}
                    required={required}
                    readOnly={readOnly}
                    autoComplete={autocomplete}
                    maxLength={maxLength}
                />
                {suffix && (
                    <span className="fi-input-wrp-suffix">{suffix}</span>
                )}
            </InputGroup>
            {helperText && (
                <FieldDescription className="fi-fo-field-wrp-helper-text">
                    {helperText}
                </FieldDescription>
            )}
            {error && (
                <FieldError match className="fi-fo-field-wrp-error-message">
                    {error}
                </FieldError>
            )}
        </Field>
    )
}

/** A text input in a schema form, bound to the form value `name`. */
export function TextInputField({
    name,
    placeholder,
    helperText,
    prefix,
    suffix,
    maxLength,
    afterStateUpdated,
    live,
    ...props
}: TextInputFieldProps) {
    const form = useFormContext()
    const updated = useFieldUpdates(name, { afterStateUpdated, live })
    const value = form.values[name]

    return (
        <TextInput
            {...props}
            name={name}
            placeholder={placeholder ?? undefined}
            helperText={helperText ?? undefined}
            prefix={prefix ?? undefined}
            suffix={suffix ?? undefined}
            maxLength={maxLength ?? undefined}
            value={typeof value === 'string' ? value : ''}
            onValueChange={(value) => {
                form.setValue(name, value)
                updated.changed()
            }}
            onBlur={updated.blurred}
            error={form.errors[name]}
        />
    )
}
