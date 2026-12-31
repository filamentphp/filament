import { parseNumber } from '@ui-sdk/core/number'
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
    type HTMLAttributes,
    type InputEventHandler,
    type KeyboardEventHandler,
    type ReactNode,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    AffixProps,
    FieldProps,
    FormValue,
    TextInputFieldProps,
    TextInputMask,
} from '../core/contract'
import { applyMask, formatWithoutLoss } from '../core/mask'
import { lcfirstPreservingAcronyms } from '../core/string'
import { useClipboard, useFeedbackTooltip } from './clipboard'
import { useField } from './component-methods'
import {
    FieldWrapper,
    type FieldWrapperSettings,
    fieldWrapperSettings,
} from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { limitTextLength, textLengthError } from './text-length'
import { withTooltip } from './tooltip'
import { useTranslations } from './translations'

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
    /** The validation message from the server, such as Inertia's `errors.name`, or a list of them. */
    error?: string | string[]
    required?: boolean
    disabled?: boolean
    readOnly?: boolean
    autocomplete?: string
    autocapitalize?: string
    /** The `inputmode` attribute, such as `decimal`. */
    inputMode?: string
    maxLength?: number
    minLength?: number
    /** Formats the text as the user types, as `TextInputFieldProps` describes. The value holds the formatted text. */
    mask?: TextInputMask | null
    /** Whether a password input has a button that reveals and hides what the user types. */
    revealable?: boolean
    /** Copies the displayed value, without affixes. Passwords must first be revealed. */
    copyable?: boolean
    /** The text shown and announced after copying, `Copied` by default. */
    copyMessage?: string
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
}: Pick<TextInputProps, 'label' | 'disabled' | 'copyable' | 'copyMessage'>) {
    const t = useTranslations()
    const inputRef = useRef<HTMLInputElement>(null)
    const { copy, feedback, pending } = useClipboard({
        disabled: disabled || !copyable,
        copyMessage:
            copyMessage ||
            t('filament-forms::components.text_input.actions.copy.message'),
    })
    const [open, setOpen] = useFeedbackTooltip(feedback)

    return {
        inputRef,
        copyButton: copyable && (
            <span className="fi-input-wrp-copy-ctn">
                {/* The result shows in a tooltip, which stays open on press. */}
                {withTooltip(
                    <button
                        type="button"
                        className="fi-input-wrp-copy-btn"
                        aria-label={t('filament::components/copyable.label', {
                            label: lcfirstPreservingAcronyms(label),
                        })}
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
                        <Icon
                            alias="forms::components.text-input.actions.copy"
                            size="sm"
                        />
                    </button>,
                    feedback,
                    {
                        type: 'description',
                        closeOnPress: false,
                        open: !!feedback && open,
                        onOpenChange: setOpen,
                    },
                )}
                <span
                    role="status"
                    aria-atomic="true"
                    dir="auto"
                    className="fi-clipboard-feedback"
                >
                    {feedback}
                </span>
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
    autocapitalize,
    inputMode,
    maxLength,
    minLength,
    mask,
    revealable,
    datalist,
    copyable,
    copyMessage,
    extraInputAttributes,
    extraAttributes,
    wrapper,
    ...affixes
}: TextInputProps) {
    const t = useTranslations()
    const datalistId = useId()
    // An expression may work out `null`, and repeated values would share a React key.
    const suggestions = Array.isArray(datalist) ? [...new Set(datalist)] : []
    const hasDatalist = type !== 'password' && suggestions.length > 0
    // Keep the value above the two input implementations so switching between them
    // doesn't reset an input whose value isn't controlled by its caller.
    const [uncontrolledValue, setUncontrolledValue] = useState(
        defaultValue ?? '',
    )
    const [composition, setComposition] = useState<string | null>(null)
    const committedValue = value ?? uncontrolledValue
    // A value from the server shows formatted when nothing is lost, but stays as it is until the user edits it.
    const inputValue = composition ?? formatWithoutLoss(mask, committedValue)
    const lastInputType = useRef<string | undefined>(undefined)
    const inputDefaultValue =
        value === undefined ? (defaultValue ?? '') : defaultValue
    const isRevealable = type === 'password' && revealable === true
    const [revealed, setRevealed] = useState(false)
    const { inputRef, copyButton } = useInputClipboard({
        label,
        disabled,
        copyable:
            copyable && (type !== 'password' || (isRevealable && revealed)),
        copyMessage,
    })

    const commit = (text: string) => {
        const input = inputRef.current
        if (mask && input) {
            // Format in place, so the caret follows the characters the user typed.
            const caret = input.selectionStart
            const masked = applyMask(
                mask,
                text,
                caret ?? text.length,
                !!lastInputType.current?.match(/^delete.*Forward$/),
            )
            if (input.value !== masked.value) input.value = masked.value
            if (caret !== null && input.matches(':focus')) {
                input.setSelectionRange(masked.caret, masked.caret)
            }
            text = masked.value
        }
        const nextValue = limitTextLength(
            input,
            committedValue,
            text,
            maxLength,
        )
        if (nextValue === committedValue) return

        if (value === undefined) {
            setUncontrolledValue(nextValue)
        }

        onValueChange?.(nextValue)
    }
    const changeValue = composition === null ? commit : setComposition

    useLayoutEffect(() => {
        inputRef.current?.setCustomValidity(
            textLengthError(t, inputValue, minLength, maxLength),
        )
    }, [t, inputRef, inputValue, isRevealable, maxLength, minLength])

    // A disabled input disables its toggle, and a type that changes away from a password may
    // change back, so either hides the password rather than leave it shown.
    if (revealed && (disabled || !isRevealable)) {
        setRevealed(false)
    }

    const revealToggle = isRevealable && (
        <PasswordInputToggle
            className="fi-input-wrp-reveal-btn"
            aria-label={t(
                'filament-forms::components.text_input.actions.show_password.label',
            )}
        >
            <Icon
                alias={
                    revealed
                        ? 'forms::components.text-input.actions.hide-password'
                        : 'forms::components.text-input.actions.show-password'
                }
                size="sm"
            />
        </PasswordInputToggle>
    )
    const { prefixActions, suffixActions: fieldSuffixActions } =
        wrapper?.slots ?? {}
    const suffixActions = (fieldSuffixActions ||
        revealToggle ||
        copyButton) && (
        <>
            {fieldSuffixActions}
            {revealToggle}
            {copyButton}
        </>
    )
    const className = [
        inputClassName(affixes, !!prefixActions, !!suffixActions),
        isRevealable && 'fi-revealable',
        mask && 'fi-masked',
    ]
        .filter(Boolean)
        .join(' ')
    const renderInput = (props: object) => (
        <input
            {...withInputAttributes(extraInputAttributes, props)}
            defaultValue={undefined}
            onInputCapture={
                mask
                    ? (event) => {
                          lastInputType.current = (
                              event.nativeEvent as InputEvent
                          ).inputType
                      }
                    : undefined
            }
            onCompositionStart={
                maxLength || mask
                    ? () => setComposition(inputValue)
                    : undefined
            }
            onCompositionEnd={(event) => {
                if (composition === null) return
                setComposition(null)
                commit(event.currentTarget.value)
            }}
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
                    className="fi-fo-text-input"
                    prefixActions={prefixActions}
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
                        inputMode={
                            inputMode as HTMLAttributes<HTMLInputElement>['inputMode']
                        }
                        autoCapitalize={autocapitalize}
                        render={renderInput}
                    />
                </InputWrapper>
            ) : (
                <InputWrapper
                    {...affixes}
                    className="fi-fo-text-input"
                    prefixActions={prefixActions}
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
                        autoCapitalize={autocapitalize}
                        inputMode={
                            inputMode as HTMLAttributes<HTMLInputElement>['inputMode']
                        }
                        list={hasDatalist ? datalistId : undefined}
                        render={renderInput}
                    />
                </InputWrapper>
            )}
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
 * A numeric input with a step, or an integer input, in a schema form, bound
 * to the form value `name`, which holds a number or `null`. Typing keeps
 * partial text such as `-` or `1.` until it commits, and committing clamps it
 * to the bounds and snaps it to the step, which the server validates too.
 */
function NumberInputField({
    field,
    onInputCapture,
    name,
    label,
    placeholder,
    helperText,
    minValue,
    maxValue,
    step,
    required,
    disabled,
    readOnly,
    inputMode,
    autocomplete,
    autocapitalize,
    copyable,
    copyMessage,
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
    onInputCapture: InputEventHandler<HTMLInputElement>
    wrapper: FieldWrapperSettings
}) {
    const t = useTranslations()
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
    const { inputRef, copyButton } = useInputClipboard({
        label,
        disabled,
        copyable,
        copyMessage,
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
                step={step ?? 1}
                smallStep={step ?? 1}
                required={required}
                disabled={disabled}
                readOnly={readOnly}
            >
                <InputWrapper
                    {...affixes}
                    className="fi-fo-text-input"
                    prefixActions={wrapper.slots?.prefixActions}
                    suffixActions={
                        <>
                            {wrapper.slots?.suffixActions}
                            <NumberInputDecrement
                                className="fi-input-wrp-step-btn"
                                aria-label={t(
                                    'filament-forms::components.text_input.actions.decrease.label',
                                    { label: lcfirstPreservingAcronyms(label) },
                                )}
                            >
                                <Icon
                                    alias="forms::components.text-input.actions.decrement"
                                    size="sm"
                                />
                            </NumberInputDecrement>
                            <NumberInputIncrement
                                className="fi-input-wrp-step-btn"
                                aria-label={t(
                                    'filament-forms::components.text_input.actions.increase.label',
                                    { label: lcfirstPreservingAcronyms(label) },
                                )}
                            >
                                <Icon
                                    alias="forms::components.text-input.actions.increment"
                                    size="sm"
                                />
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
                            className: inputClassName(
                                affixes,
                                !!wrapper.slots?.prefixActions,
                                true,
                            ),
                            placeholder: placeholder || undefined,
                            onBlur: field.blurred,
                        })}
                        // The SDK sets its own `inputmode` and `autocomplete`, which the developer's replace.
                        render={(props: object) => (
                            <input
                                {...props}
                                onInputCapture={onInputCapture}
                                {...(inputMode && {
                                    inputMode:
                                        inputMode as HTMLAttributes<HTMLInputElement>['inputMode'],
                                })}
                                {...(autocomplete && {
                                    autoComplete: autocomplete,
                                })}
                                {...(autocapitalize && {
                                    autoCapitalize: autocapitalize,
                                })}
                            />
                        )}
                    />
                </InputWrapper>
            </NumberInput>
        </FieldWrapper>
    )
}

const isNumberType = (type: unknown) => type === 'numeric' || type === 'integer'

/** A numeric input that cleans up or masks its text holds the text, which the server converts. */
const holdsText = (
    props: Pick<TextInputFieldProps, 'hasStateCleanup' | 'mask'>,
) =>
    !!props.hasStateCleanup || !!props.mask

const decimalPattern = /^-?([0-9]+)(?:\.([0-9]+))?$/

// The SDK rounds step calculations to 15 digits, even for safe 16-digit integers.
function canStep(value: number | null, step: number | null | undefined) {
    const places = numberText(step ?? 1).split('.')[1]?.length ?? 0
    return value === null || Math.abs(value) < 10 ** (15 - places)
}

function losesPrecision(text: string, integer = false) {
    // Count significant digits even when the stepper displays grouping or a decimal comma.
    const digits = text.replace(/\D/g, '').replace(/^0+|0+$/g, '')
    if (!integer && digits.length > 15) {
        return true
    }

    const match = decimalPattern.exec(text)
    if (!match) {
        return false
    }

    const number = Number(text)
    const whole = match[1]!.replace(/^0+/, '') || '0'
    const fraction = match[2]?.replace(/0+$/, '')
    const decimal = fraction ? `${whole}.${fraction}` : whole

    return (
        !Number.isFinite(number) ||
        (integer && Math.abs(number) > Number.MAX_SAFE_INTEGER) ||
        numberText(Math.abs(number)) !== decimal
    )
}

function numberValue(value: string, integer: boolean): FormValue {
    const text = value.trim()
    if (text === '') {
        return null
    }
    return decimalPattern.test(text) && !losesPrecision(text, integer)
        ? Number(text)
        : value
}

/** Keeps decimal notation when JavaScript's shortest number spelling uses an exponent. */
export function numberText(value: number): string {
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
    // Submit the text as a changed mask shows it.
    if (
        typeof value === 'string' &&
        JSON.stringify(previous.mask) !== JSON.stringify(next.mask)
    ) {
        value = formatWithoutLoss(next.mask, value)
    }
    if (isNumberType(previous.type) === isNumberType(next.type)) {
        return value
    }
    if (
        isNumberType(next.type) &&
        !holdsText(next) &&
        typeof value === 'string'
    ) {
        return numberValue(value, next.type === 'integer')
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

const positive = (value: unknown) =>
    typeof value === 'number' && value > 0 ? value : null

/** A text input in a schema form, bound to the form value `name`. */
export function TextInputField({
    slots,
    ...rawProps
}: TextInputFieldProps & { slots?: Record<string, ReactNode> }) {
    const field = useField(rawProps)
    const wrapper = fieldWrapperSettings(rawProps, slots)
    const caret = useRef<number | null>(null)
    useLayoutEffect(() => {
        if (caret.current === null) return

        const input = document.getElementById(field.id)
        if (input instanceof HTMLInputElement) {
            input.focus()
            input.setSelectionRange(caret.current, caret.current)
        }
        caret.current = null
    }, [field.id, field.value])
    // A browser expression may work out a value the server treats as no limit or no step.
    const props = {
        ...rawProps,
        step: positive(rawProps.step),
        maxLength: positive(rawProps.maxLength),
        minLength: positive(rawProps.minLength),
    }

    // Without a step, a numeric input takes any decimal, which the SDK's number input would snap.
    if (
        isNumberType(props.type) &&
        !holdsText(props) &&
        (props.step !== null || props.type === 'integer') &&
        (field.value === null ||
            (typeof field.value === 'number' &&
                canStep(field.value, props.step)))
    ) {
        return (
            <NumberInputField
                {...props}
                field={field}
                wrapper={wrapper}
                onInputCapture={(event) => {
                    // The SDK may round the edit before `onValueChange` or skip it when the rounded value hasn't changed.
                    const input = event.currentTarget
                    const text = input.value.trim()
                    const locale =
                        document.documentElement.lang || navigator.language
                    if (
                        !losesPrecision(text) &&
                        canStep(parseNumber(text, locale), props.step)
                    )
                        return

                    event.stopPropagation()
                    caret.current = input.selectionStart
                    field.setValue(input.value)
                }}
            />
        )
    }

    return <PlainTextInputField {...props} field={field} wrapper={wrapper} />
}

function PlainTextInputField({
    field,
    name,
    placeholder,
    helperText,
    maxLength,
    minLength,
    hasStateCleanup,
    inputMode,
    autocapitalize,
    autocomplete,
    readOnly,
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
        if (
            !holdsText({ hasStateCleanup, mask: props.mask }) &&
            isNumberType(type) &&
            typeof field.value === 'string'
        ) {
            const value = numberValue(field.value, type === 'integer')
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
            maxLength={
                hasStateCleanup || isNumberType(type)
                    ? undefined
                    : (maxLength ?? undefined)
            }
            minLength={
                hasStateCleanup || isNumberType(type)
                    ? undefined
                    : (minLength ?? undefined)
            }
            inputMode={
                inputMode ??
                (type === 'numeric'
                    ? 'decimal'
                    : type === 'integer'
                      ? 'numeric'
                      : undefined)
            }
            autocomplete={autocomplete ?? undefined}
            autocapitalize={autocapitalize ?? undefined}
            readOnly={readOnly}
            value={
                typeof field.value === 'string'
                    ? field.value
                    : typeof field.value === 'number' && isNumberType(type)
                      ? numberText(field.value)
                      : ''
            }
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
