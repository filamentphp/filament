import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@ui-sdk/react/field'
import { Input, InputGroup } from '@ui-sdk/react/input'
import {
    PasswordInput,
    PasswordInputControl,
    PasswordInputToggle,
} from '@ui-sdk/react/password-input'
import {
    NumberInput,
    NumberInputControl,
    NumberInputDecrement,
    NumberInputGroup,
    NumberInputIncrement,
} from '@ui-sdk/react/number-input'
import { useId, useRef, useState, type KeyboardEventHandler } from 'react'

import type {
    FieldProps,
    FormValue,
    TextInputFieldProps,
} from '../core/contract'
import { useClipboard } from './clipboard'
import { useField } from './component-methods'
import { withInputAttributes } from './input-attributes'

/** The input types the server validates; an expression may work out another, which shows as text, as the server treats it. */
const knownTypes: string[] = ['email', 'password', 'tel', 'text', 'url']

export interface TextInputProps {
    name: string
    label: string
    /** The input's ID. */
    id?: string
    /** The ID of the helper text, which describes the input. */
    descriptionId?: string
    /** The ID of the error, which describes the input while it shows. */
    errorId?: string
    defaultValue?: string
    /** The value, for a controlled input. */
    value?: string
    onValueChange?: (value: string) => void
    onBlur?: () => void
    onKeyDown?: KeyboardEventHandler<HTMLInputElement>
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
    /** Whether a password input has a button that reveals and hides what the user types. */
    revealable?: boolean
    /** Copies the displayed value, without affixes. Passwords must first be revealed. */
    copyable?: boolean
    /** Local success feedback. Defaults to `Copied!`. */
    copyMessage?: string
    /** Success feedback duration in milliseconds. Defaults to 2000. */
    copyMessageDuration?: number
    /** Values the browser suggests as the user types, which don't limit the value. */
    datalist?: string[]
    /** HTML attributes for the input element, under its own attributes except `class`, which joins them. */
    extraInputAttributes?: FieldProps['extraInputAttributes']
}

function useInputClipboard({
    label,
    disabled,
    copyable,
    copyMessage,
    copyMessageDuration,
}: Pick<
    TextInputProps,
    'label' | 'disabled' | 'copyable' | 'copyMessage' | 'copyMessageDuration'
>) {
    const inputRef = useRef<HTMLInputElement>(null)
    const { copy, feedback, pending } = useClipboard({
        disabled: disabled || !copyable,
        copyMessage,
        copyMessageDuration,
    })

    return {
        inputRef,
        copyButton: copyable && (
            <button
                type="button"
                className="fi-input-wrp-copy-btn"
                aria-label={`Copy ${label}`}
                disabled={disabled}
                aria-disabled={pending || undefined}
                onPointerDown={(event) => {
                    // Blurring before the click can round a number or send a live update.
                    if (
                        event.button === 0 &&
                        inputRef.current?.matches(':focus')
                    ) {
                        event.preventDefault()
                    }
                }}
                onClick={() => copy(inputRef.current?.value ?? '')}
            >
                Copy
            </button>
        ),
        copyFeedback: copyable && (
            <span
                role="status"
                aria-atomic="true"
                dir="auto"
                className="fi-clipboard-feedback"
            >
                {feedback}
            </span>
        ),
    }
}

export function TextInput({
    name,
    label,
    id,
    descriptionId,
    errorId,
    defaultValue,
    value,
    onValueChange,
    onBlur,
    onKeyDown,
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
    revealable,
    datalist,
    copyable,
    copyMessage,
    copyMessageDuration,
    extraInputAttributes,
}: TextInputProps) {
    const datalistId = useId()
    // An expression may work out `null`, and repeated values would share a React key.
    const suggestions = Array.isArray(datalist) ? [...new Set(datalist)] : []
    const hasDatalist = type !== 'password' && suggestions.length > 0
    // Keep the value above the two input implementations so switching between them
    // doesn't reset an input whose value isn't controlled by its caller.
    const [uncontrolledValue, setUncontrolledValue] = useState(
        defaultValue ?? '',
    )
    const inputValue = value ?? uncontrolledValue
    const inputDefaultValue =
        value === undefined ? (defaultValue ?? '') : defaultValue
    const changeValue = (nextValue: string) => {
        if (value === undefined) {
            setUncontrolledValue(nextValue)
        }

        onValueChange?.(nextValue)
    }
    const isRevealable = type === 'password' && revealable === true
    const [revealed, setRevealed] = useState(false)
    const { inputRef, copyButton, copyFeedback } = useInputClipboard({
        label,
        disabled,
        copyable:
            copyable && (type !== 'password' || (isRevealable && revealed)),
        copyMessage,
        copyMessageDuration,
    })

    // A disabled input disables its toggle, and a type that changes away from a password may
    // change back, so either hides the password rather than leave it shown.
    if (revealed && (disabled || !isRevealable)) {
        setRevealed(false)
    }

    const prefixText = prefix && (
        <span className="fi-input-wrp-prefix">
            <span>{prefix}</span>
        </span>
    )
    const suffixText = suffix && (
        <span className="fi-input-wrp-suffix">
            <span>{suffix}</span>
        </span>
    )

    return (
        <Field
            name={name}
            disabled={disabled}
            invalid={error ? true : undefined}
            className="fi-fo-field"
        >
            <FieldLabel className="fi-fo-field-label">{label}</FieldLabel>
            {isRevealable ? (
                <PasswordInput
                    className="fi-input-wrp"
                    visible={revealed}
                    onVisibleChange={setRevealed}
                    defaultValue={inputDefaultValue}
                    value={inputValue}
                    onValueChange={changeValue}
                    required={required}
                    readOnly={readOnly}
                    autoComplete={autocomplete}
                >
                    {prefixText}
                    <PasswordInputControl
                        ref={inputRef}
                        id={id}
                        className="fi-input"
                        onBlur={onBlur}
                        onKeyDown={onKeyDown}
                        placeholder={placeholder}
                        maxLength={maxLength}
                        render={(props) => (
                            <input
                                {...withInputAttributes(
                                    extraInputAttributes,
                                    props,
                                )}
                                defaultValue={undefined}
                            />
                        )}
                    />
                    <PasswordInputToggle
                        className="fi-input-wrp-reveal-btn"
                        aria-label="Show password"
                    >
                        <span
                            className="fi-input-wrp-reveal-btn-icon"
                            aria-hidden="true"
                        />
                    </PasswordInputToggle>
                    {suffixText}
                    {copyButton}
                </PasswordInput>
            ) : (
                <InputGroup className="fi-input-wrp">
                    {prefixText}
                    <Input
                        ref={inputRef}
                        id={id}
                        className="fi-input"
                        type={knownTypes.includes(type) ? type : 'text'}
                        defaultValue={inputDefaultValue}
                        value={inputValue}
                        onValueChange={changeValue}
                        onBlur={onBlur}
                        onKeyDown={onKeyDown}
                        placeholder={placeholder}
                        required={required}
                        readOnly={readOnly}
                        autoComplete={autocomplete}
                        maxLength={maxLength}
                        list={hasDatalist ? datalistId : undefined}
                        render={(props) => (
                            <input
                                {...withInputAttributes(
                                    extraInputAttributes,
                                    props,
                                )}
                                defaultValue={undefined}
                            />
                        )}
                    />
                    {suffixText}
                    {copyButton}
                </InputGroup>
            )}
            {copyFeedback}
            {hasDatalist && (
                <datalist id={datalistId}>
                    {suggestions.map((suggestion) => (
                        <option key={suggestion} value={suggestion} />
                    ))}
                </datalist>
            )}
            {helperText && (
                <FieldDescription
                    id={descriptionId}
                    className="fi-fo-field-wrp-helper-text"
                >
                    {helperText}
                </FieldDescription>
            )}
            {error && (
                <FieldError
                    id={errorId}
                    match
                    className="fi-fo-field-wrp-error-message"
                >
                    {error}
                </FieldError>
            )}
        </Field>
    )
}

/**
 * A numeric or integer input in a schema form, bound to the form value
 * `name`, which holds a number or `null`. Typing keeps partial text such as
 * `-` or `1.` until it commits, and committing clamps it to the bounds and
 * snaps it to the step, which the server validates too.
 */
function NumberInputField({
    field,
    name,
    label,
    placeholder,
    helperText,
    prefix,
    suffix,
    minValue,
    maxValue,
    step,
    required,
    disabled,
    copyable,
    copyMessage,
    copyMessageDuration,
    extraInputAttributes,
}: TextInputFieldProps & { field: ReturnType<typeof useField> }) {
    const { inputRef, copyButton, copyFeedback } = useInputClipboard({
        label,
        disabled,
        copyable,
        copyMessage,
        copyMessageDuration,
    })

    return (
        <Field
            name={name}
            disabled={disabled}
            invalid={field.error ? true : undefined}
            className="fi-fo-field"
        >
            <FieldLabel className="fi-fo-field-label">{label}</FieldLabel>
            <NumberInput
                value={typeof field.value === 'number' ? field.value : null}
                onValueChange={field.setValue}
                onValueCommit={field.commit}
                min={minValue ?? undefined}
                max={maxValue ?? undefined}
                step={step}
                smallStep={step}
                required={required}
                disabled={disabled}
            >
                <NumberInputGroup className="fi-input-wrp">
                    {prefix && (
                        <span className="fi-input-wrp-prefix">
                            <span>{prefix}</span>
                        </span>
                    )}
                    <NumberInputControl
                        {...withInputAttributes(extraInputAttributes, {
                            ref: inputRef,
                            id: field.id,
                            className: 'fi-input',
                            placeholder: placeholder || undefined,
                            onBlur: field.blurred,
                        })}
                    />
                    {suffix && (
                        <span className="fi-input-wrp-suffix">
                            <span>{suffix}</span>
                        </span>
                    )}
                    <NumberInputDecrement
                        className="fi-input-wrp-step-btn"
                        aria-label={`Decrease ${label.toLowerCase()}`}
                    >
                        <span aria-hidden="true">−</span>
                    </NumberInputDecrement>
                    <NumberInputIncrement
                        className="fi-input-wrp-step-btn"
                        aria-label={`Increase ${label.toLowerCase()}`}
                    >
                        <span aria-hidden="true">+</span>
                    </NumberInputIncrement>
                    {copyButton}
                </NumberInputGroup>
            </NumberInput>
            {copyFeedback}
            {helperText && (
                <FieldDescription
                    id={field.descriptionId}
                    className="fi-fo-field-wrp-helper-text"
                >
                    {helperText}
                </FieldDescription>
            )}
            {field.error && (
                <FieldError
                    id={field.errorId}
                    match
                    className="fi-fo-field-wrp-error-message"
                >
                    {field.error}
                </FieldError>
            )}
        </Field>
    )
}

const isNumberType = (type: unknown) => type === 'numeric' || type === 'integer'

function numberValue(value: string): FormValue {
    const text = value.trim()
    if (text === '') {
        return null
    }
    const number = /^-?[0-9]+(\.[0-9]+)?$/.test(text) ? Number(text) : NaN

    return Number.isFinite(number) ? number : value
}

/** Keeps decimal notation when JavaScript's shortest number spelling uses an exponent. */
function numberText(value: number): string {
    const [coefficient, exponent] = String(value).split('e')
    if (exponent === undefined) {
        return coefficient!
    }
    const negative = coefficient!.startsWith('-')
    const unsigned = negative ? coefficient!.slice(1) : coefficient!
    const point =
        (unsigned.indexOf('.') === -1
            ? unsigned.length
            : unsigned.indexOf('.')) + Number(exponent)
    const digits = unsigned.replace('.', '')
    const text =
        point <= 0
            ? `0.${'0'.repeat(-point)}${digits}`
            : point >= digits.length
              ? digits + '0'.repeat(point - digits.length)
              : `${digits.slice(0, point)}.${digits.slice(point)}`

    return negative ? `-${text}` : text
}

export function convertTextInputValue(
    previous: TextInputFieldProps,
    next: TextInputFieldProps,
    value: FormValue,
): FormValue {
    if (isNumberType(previous.type) === isNumberType(next.type)) {
        return value
    }
    if (isNumberType(next.type) && typeof value === 'string') {
        return numberValue(value)
    }
    if (
        !isNumberType(next.type) &&
        typeof value === 'number' &&
        Number.isFinite(value)
    ) {
        return numberText(value)
    }

    return value
}

/** A text input in a schema form, bound to the form value `name`. */
export function TextInputField(props: TextInputFieldProps) {
    const field = useField(props)

    if (isNumberType(props.type) && typeof field.value !== 'string') {
        return <NumberInputField {...props} field={field} />
    }

    return <PlainTextInputField {...props} field={field} />
}

function PlainTextInputField({
    field,
    name,
    placeholder,
    helperText,
    prefix,
    suffix,
    maxLength,
    minValue: _minValue,
    maxValue: _maxValue,
    step: _step,
    type,
    live: _live,
    ...props
}: TextInputFieldProps & { field: ReturnType<typeof useField> }) {
    const commitNumber = () => {
        if (isNumberType(type) && typeof field.value === 'string') {
            const value = numberValue(field.value)
            if (value !== field.value) {
                field.commit(value)
            }
        }
    }

    return (
        <TextInput
            {...props}
            name={name}
            type={type === 'numeric' || type === 'integer' ? 'text' : type}
            id={field.id}
            descriptionId={field.descriptionId}
            errorId={field.errorId}
            placeholder={placeholder || undefined}
            helperText={helperText ?? undefined}
            prefix={prefix ?? undefined}
            suffix={suffix ?? undefined}
            maxLength={maxLength || undefined}
            value={typeof field.value === 'string' ? field.value : ''}
            onValueChange={field.setValue}
            onBlur={() => {
                commitNumber()
                field.blurred()
            }}
            onKeyDown={(event) => {
                if (event.key === 'Enter') {
                    commitNumber()
                }
            }}
            error={field.error}
        />
    )
}
