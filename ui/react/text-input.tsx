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
import {
    type KeyboardEventHandler,
    type ReactNode,
    useId,
    useRef,
    useState,
} from 'react'

import type {
    AffixProps,
    FieldProps,
    FormValue,
    TextInputFieldProps,
} from '../core/contract'
import { useClipboard } from './clipboard'
import { useField } from './component-methods'
import {
    FieldWrapper,
    type FieldWrapperSettings,
    fieldWrapperSettings,
} from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'

/** The input types the server validates; an expression may work out another, which shows as text, as the server treats it. */
const knownTypes: string[] = ['email', 'password', 'tel', 'text', 'url']

export interface TextInputProps extends Partial<AffixProps> {
    /** The field's hint, slots and other wrapper settings. */
    wrapper?: FieldWrapperSettings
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
    minLength?: number
    maxLength?: number
    /** Whether a password input has a button that reveals and hides what the user types. */
    revealable?: boolean
    /** Copies the displayed value, without affixes. Passwords must first be revealed. */
    copyable?: boolean
    /** Local success feedback, or `null` for `Copied!`. */
    copyMessage?: string | null
    /** Success feedback duration in milliseconds. Defaults to 2000. */
    copyMessageDuration?: number
    /** Values the browser suggests as the user types, which don't limit the value. */
    datalist?: string[]
    /** HTML attributes for the input element, under its own attributes except `class`, which joins them. */
    extraInputAttributes?: FieldProps['extraInputAttributes']
    /** HTML attributes for the input wrapper, joined like `extraInputAttributes`. */
    extraAttributes?: FieldProps['extraAttributes']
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
    minLength,
    maxLength,
    revealable,
    datalist,
    copyable,
    copyMessage,
    copyMessageDuration,
    extraInputAttributes,
    extraAttributes,
    wrapper,
    ...affixes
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

    const revealToggle = isRevealable && (
        <PasswordInputToggle
            className="fi-input-wrp-reveal-btn"
            aria-label="Show password"
        >
            <Icon
                alias={
                    revealed
                        ? 'forms::components.text-input.actions.hide-password'
                        : 'forms::components.text-input.actions.show-password'
                }
            />
        </PasswordInputToggle>
    )
    const suffixActions = (revealToggle || copyButton) && (
        <>
            {revealToggle}
            {copyButton}
        </>
    )
    const className = inputClassName(affixes, false, !!suffixActions)
    const renderInput = (props: object) => (
        <input
            {...withInputAttributes(extraInputAttributes, props)}
            defaultValue={undefined}
        />
    )

    return (
        <FieldWrapper
            {...wrapper}
            name={name}
            label={label}
            helperText={helperText}
            required={required}
            disabled={disabled}
            field={{ id, descriptionId, errorId, error }}
        >
            {isRevealable ? (
                <InputWrapper
                    {...affixes}
                    suffixActions={suffixActions}
                    render={(props) => (
                        <PasswordInput
                            {...withInputAttributes(extraAttributes, props)}
                            visible={revealed}
                            onVisibleChange={setRevealed}
                            defaultValue={inputDefaultValue}
                            value={inputValue}
                            onValueChange={changeValue}
                            required={required}
                            readOnly={readOnly}
                            autoComplete={autocomplete}
                        />
                    )}
                >
                    <PasswordInputControl
                        ref={inputRef}
                        id={id}
                        className={className}
                        onBlur={onBlur}
                        onKeyDown={onKeyDown}
                        placeholder={placeholder}
                        minLength={minLength}
                        maxLength={maxLength}
                        render={renderInput}
                    />
                </InputWrapper>
            ) : (
                <InputWrapper
                    {...affixes}
                    suffixActions={suffixActions}
                    render={(props) => (
                        <InputGroup
                            {...withInputAttributes(extraAttributes, props)}
                        />
                    )}
                >
                    <Input
                        ref={inputRef}
                        id={id}
                        className={className}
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
                        minLength={minLength}
                        maxLength={maxLength}
                        list={hasDatalist ? datalistId : undefined}
                        render={renderInput}
                    />
                </InputWrapper>
            )}
            {copyFeedback}
            {hasDatalist && (
                <datalist id={datalistId}>
                    {suggestions.map((suggestion) => (
                        <option key={suggestion} value={suggestion} />
                    ))}
                </datalist>
            )}
        </FieldWrapper>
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
    minValue,
    maxValue,
    step,
    required,
    disabled,
    copyable,
    copyMessage,
    copyMessageDuration,
    extraInputAttributes,
    extraAttributes,
    prefix,
    suffix,
    prefixIcon,
    suffixIcon,
    prefixIconColor,
    suffixIconColor,
    inlinePrefix,
    inlineSuffix,
    wrapper,
}: TextInputFieldProps & {
    field: ReturnType<typeof useField>
    wrapper: FieldWrapperSettings
}) {
    const affixes = {
        prefix,
        suffix,
        prefixIcon,
        suffixIcon,
        prefixIconColor,
        suffixIconColor,
        inlinePrefix,
        inlineSuffix,
    }
    const { inputRef, copyButton, copyFeedback } = useInputClipboard({
        label,
        disabled,
        copyable,
        copyMessage,
        copyMessageDuration,
    })

    return (
        <FieldWrapper
            {...wrapper}
            name={name}
            label={label}
            helperText={helperText}
            required={required}
            disabled={disabled}
            field={field}
        >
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
                <InputWrapper
                    {...affixes}
                    suffixActions={
                        <>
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
                        </>
                    }
                    render={(props) => (
                        <NumberInputGroup
                            {...withInputAttributes(extraAttributes, props)}
                        />
                    )}
                >
                    <NumberInputControl
                        {...withInputAttributes(extraInputAttributes, {
                            ref: inputRef,
                            id: field.id,
                            className: inputClassName(affixes, false, true),
                            placeholder: placeholder || undefined,
                            onBlur: field.blurred,
                        })}
                    />
                </InputWrapper>
            </NumberInput>
            {copyFeedback}
        </FieldWrapper>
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
export function TextInputField({
    slots,
    ...props
}: TextInputFieldProps & { slots?: Record<string, ReactNode> }) {
    const field = useField(props)
    const wrapper = fieldWrapperSettings(props, slots)

    if (isNumberType(props.type) && typeof field.value !== 'string') {
        return <NumberInputField {...props} field={field} wrapper={wrapper} />
    }

    return <PlainTextInputField {...props} field={field} wrapper={wrapper} />
}

function PlainTextInputField({
    field,
    name,
    placeholder,
    helperText,
    minLength,
    maxLength,
    minValue: _minValue,
    maxValue: _maxValue,
    step: _step,
    type,
    live: _live,
    ...props
}: TextInputFieldProps & {
    field: ReturnType<typeof useField>
    wrapper: FieldWrapperSettings
}) {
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
            minLength={minLength || undefined}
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
