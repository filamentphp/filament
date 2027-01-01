import { FieldControl } from '@ui-sdk/react/field'
import {
    lazy,
    Suspense,
    useContext,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'
import type { ReactNode } from 'react'

import type {
    AffixProps,
    FieldProps,
    FormValue,
    SelectFieldProps,
    SelectOption,
    SelectOptionGroup,
    TextContent,
} from '../core/contract'
import { ownValue } from '../core/object'
import { useComponentTransport, useField } from './component-methods'
import {
    FieldWrapper,
    type FieldWrapperSettings,
    fieldWrapperSettings,
} from './field-wrapper'
import { FormContext, LocalFieldContext } from './form'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { LoadingIndicator } from './loading-indicator'

/** An option, or a group of options under a label. */
export type SelectEntry = SelectOption | SelectOptionGroup

export interface SelectOptionPage {
    options: SelectEntry[]
    hasMore: boolean
}

export interface SelectProps extends Partial<AffixProps> {
    /** The field's hint, slots and other wrapper settings. */
    wrapper?: FieldWrapperSettings
    /** Use a native single select unless the control needs search or multiple selection. */
    native?: boolean
    /** Text to show instead of the chosen option or placeholder as the enhanced control loads. */
    loadingPlaceholder?: string | null
    /** Keep search text while creating and editing options. */
    managesOptions?: boolean
    name: string
    label: string
    /** HTML attributes for the input element, under its own attributes except `class`, which joins them. */
    extraInputAttributes?: FieldProps['extraInputAttributes']
    /** HTML attributes for the select's outer element, joined like `extraInputAttributes`. */
    extraAttributes?: FieldProps['extraAttributes']
    /** The ID of the control that opens the options. */
    id?: string
    /** The ID of the helper text, which describes the control. */
    descriptionId?: string
    /** The ID of the error, which describes the control while it shows. */
    errorId?: string
    /** Supply a list, or load choices on open and on search. Browsing passes null and pages start at 1. */
    options?:
        | SelectEntry[]
        | ((
              search: string | null,
              page: number,
              signal: AbortSignal,
          ) => Promise<SelectEntry[] | SelectOptionPage>)
    /** Resolved labels of chosen values, including those outside the current search results. */
    optionLabels?: Record<string, TextContent>
    /** The chosen value, or values with `multiple`. Pass it to control the select. */
    value?: string | string[] | null
    defaultValue?: string | string[] | null
    onValueChange?: (value: string | string[] | null) => void
    multiple?: boolean
    /** Lets the user filter the options by typing. */
    searchable?: boolean
    /** How long typing must pause before a search runs, in milliseconds, as the select mounts. Defaults to 1000. */
    searchDebounce?: number
    /** Maximum matches to show, per page when paginating. Defaults to 50. */
    optionsLimit?: number
    /** Whether filtering `options` matches their labels. Defaults to `true`. */
    searchLabels?: boolean
    /** Whether filtering `options` matches their values. Defaults to `false`. */
    searchValues?: boolean
    /** Whether long option labels wrap instead of being truncated. Defaults to `true`. */
    wrapOptionLabels?: boolean
    /** With `multiple`, how many options can be chosen. Once reached, the others can't be. */
    maxItems?: number | null
    /** Shown once `maxItems` options are chosen, with `:count` for `maxItems`. */
    maxItemsMessage?: string | null
    placeholder?: string
    helperText?: string
    /** The validation message from the server. */
    error?: string | string[]
    required?: boolean
    disabled?: boolean
    /** Shows a button that returns a single select to nothing chosen. Defaults to `true`. */
    selectablePlaceholder?: boolean
    /** Shown when the select has no options. */
    noOptionsMessage?: string | null
    /** Shown when no option matches the search. */
    noSearchResultsMessage?: string | null
    /** Shown before the user types when there are no initial options. */
    searchPrompt?: string | null
    /** Shown while browsing or searching for remote options. */
    searchingMessage?: string | null
}

const EnhancedSelect = lazy(async () => ({
    default: (await import('./enhanced-select')).EnhancedSelect,
}))

export function Select({ options, ...props }: SelectProps) {
    return typeof options === 'function' ? (
        <SelectControl {...props} optionsPage={options} />
    ) : (
        <SelectControl {...props} options={options} />
    )
}

export interface SelectControlProps extends Omit<SelectProps, 'options'> {
    options?: SelectEntry[]
    search?: (query: string, signal: AbortSignal) => Promise<SelectEntry[]>
    optionsPage?: Exclude<SelectProps['options'], SelectEntry[]>
    formValues?: Record<string, FormValue>
}

export function SelectControl({ formValues, ...props }: SelectControlProps) {
    const {
        native = true,
        searchable,
        search,
        multiple,
        value,
        defaultValue,
        onValueChange,
    } = props
    const [selection, setSelection] = useState(toSingle(defaultValue))
    const single = value === undefined ? selection : toSingle(value)
    const change = (next: string | string[] | null) => {
        if (value === undefined && !multiple) {
            setSelection(toSingle(next))
        }
        onValueChange?.(next)
    }

    if (
        native &&
        !searchable &&
        !search &&
        !props.optionsPage &&
        !multiple &&
        flattenOptions(props.options ?? []).every(
            (item) => typeof item.label === 'string' && !item.description,
        ) &&
        Object.values(props.optionLabels ?? {}).every(
            (label) => typeof label === 'string',
        )
    ) {
        return (
            <NativeSelect
                {...props}
                selection={single ?? null}
                onValueChange={change}
            />
        )
    }

    return (
        <Suspense
            fallback={
                <LoadingSelect
                    {...props}
                    value={multiple ? toList(value) : (single ?? null)}
                />
            }
        >
            <EnhancedSelect
                {...props}
                formValues={formValues}
                value={multiple ? value : (single ?? null)}
                onValueChange={change}
            />
        </Suspense>
    )
}

/** The field as it looks closed, with a spinner for a chevron, while the enhanced control loads. */
function LoadingSelect(props: SelectControlProps) {
    const {
        name,
        label,
        id,
        descriptionId,
        errorId,
        error,
        required,
        disabled,
        helperText,
        wrapper,
        multiple,
        placeholder,
        loadingPlaceholder,
        optionLabels,
        value,
        defaultValue,
    } = props
    const { prefixActions, suffixActions } = wrapper?.slots ?? {}
    const options = flattenOptions(props.options ?? [])
    const chosen = (toList(value === undefined ? defaultValue : value) ?? [])
        .map((choice) => ({
            value: choice,
            label: plainLabel(
                optionLabels?.[choice] ??
                    options.find((option) => option.value === choice)?.label ??
                    choice,
            ),
        }))
        .filter((choice) => choice.label)

    return (
        <FieldWrapper
            {...wrapper}
            name={name}
            label={label}
            helperText={helperText}
            required={required}
            disabled={disabled}
            field={{ id, descriptionId, errorId, error }}
            className="fi-fo-select"
        >
            <InputWrapper
                {...props}
                prefixActions={prefixActions}
                suffixActions={suffixActions}
            >
                {multiple && !loadingPlaceholder ? (
                    // The loaded control's badges, remove buttons and input, so the field keeps its height when it arrives.
                    <div
                        className={[
                            'fi-select-input fi-select-input-ctn fi-select-input-ctn-multiple fi-select-input-value-badges-ctn fi-select-input-loading',
                            props.wrapOptionLabels === false &&
                                'fi-select-input-ctn-option-labels-not-wrapped',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        aria-busy="true"
                    >
                        {chosen.map((choice) => (
                            <span key={choice.value} className="fi-badge">
                                {choice.label}
                                {!disabled && (
                                    <span
                                        className="fi-badge-delete-btn"
                                        aria-hidden="true"
                                    />
                                )}
                            </span>
                        ))}
                        <span className="fi-input">
                            {chosen.length === 0 && (
                                <span className="fi-select-input-placeholder">
                                    {placeholder}
                                </span>
                            )}
                        </span>
                        <LoadingIndicator />
                    </div>
                ) : (
                    <div className="fi-select-input fi-select-input-ctn">
                        <div
                            className={[
                                inputClassName(
                                    props,
                                    !!prefixActions,
                                    !!suffixActions,
                                ),
                                'fi-select-input-btn fi-select-input-loading',
                            ].join(' ')}
                            aria-busy="true"
                        >
                            <span className="fi-select-input-value-ctn">
                                {loadingPlaceholder ? (
                                    <span
                                        role="status"
                                        className="fi-select-input-placeholder"
                                    >
                                        {loadingPlaceholder}
                                    </span>
                                ) : chosen.length === 0 ? (
                                    <span className="fi-select-input-placeholder">
                                        {placeholder}
                                    </span>
                                ) : (
                                    <span className="fi-select-input-value-label">
                                        {chosen[0].label}
                                    </span>
                                )}
                            </span>
                            <LoadingIndicator
                                aria-hidden={!!loadingPlaceholder}
                            />
                        </div>
                    </div>
                )}
            </InputWrapper>
        </FieldWrapper>
    )
}

function NativeSelect(
    props: SelectControlProps & { selection: string | null },
) {
    const {
        name,
        label,
        id,
        descriptionId,
        errorId,
        error,
        required,
        disabled,
        helperText,
        wrapper,
        extraAttributes,
        extraInputAttributes,
        placeholder,
        selectablePlaceholder = true,
        onValueChange,
    } = props
    const { prefixActions, suffixActions } = wrapper?.slots ?? {}
    const options = distinctOptions(props.options ?? [])
    const value = props.selection
    const missing =
        value &&
        !flattenOptions(options).some((option) => option.value === value)
    const select = useRef<HTMLSelectElement>(null)
    const resetFrame = useRef(0)
    const latest = useRef(props)
    useLayoutEffect(() => {
        latest.current = props
    })
    useLayoutEffect(() => {
        const control = select.current
        const form = control?.form
        if (!form || !control) {
            return
        }

        const reset = (event: Event) => {
            cancelAnimationFrame(resetFrame.current)
            resetFrame.current = requestAnimationFrame(() => {
                if (event.defaultPrevented || select.current !== control) {
                    return
                }
                // A controlled select's parent decides what reset means.
                if (latest.current.value !== undefined) {
                    control.value = latest.current.selection ?? ''
                    return
                }
                const initial = toSingle(latest.current.defaultValue) || null
                control.value = initial ?? ''
                latest.current.onValueChange?.(initial)
            })
        }
        form.addEventListener('reset', reset)
        return () => {
            cancelAnimationFrame(resetFrame.current)
            form.removeEventListener('reset', reset)
        }
    }, [])

    const renderOption = (option: SelectOption) => (
        <option
            key={option.value}
            value={option.value}
            disabled={option.disabled}
        >
            {plainLabel(option.label)}
        </option>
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
            className="fi-fo-select fi-fo-select-native"
        >
            <InputWrapper
                {...props}
                prefixActions={prefixActions}
                suffixActions={suffixActions}
            >
                <div
                    {...withInputAttributes(extraAttributes, {
                        className: 'fi-select-input-ctn',
                    })}
                >
                    <FieldControl
                        render={<select ref={select} />}
                        {...withInputAttributes(extraInputAttributes, {
                            id,
                            name,
                            required,
                            disabled,
                            className: [
                                inputClassName(
                                    props,
                                    !!prefixActions,
                                    !!suffixActions,
                                ),
                                'fi-select-input',
                                'fi-select-input-btn',
                            ].join(' '),
                            value: value ?? '',
                        })}
                        onChange={(event) => {
                            cancelAnimationFrame(resetFrame.current)
                            onValueChange?.(event.currentTarget.value || null)
                        }}
                    >
                        <option
                            value=""
                            disabled={!selectablePlaceholder}
                            hidden={!selectablePlaceholder}
                        >
                            {placeholder}
                        </option>
                        {missing && (
                            <option disabled value={value}>
                                {plainLabel(
                                    ownValue(props.optionLabels ?? {}, value) ??
                                        value,
                                )}
                            </option>
                        )}
                        {options.map((entry) =>
                            isGroup(entry) ? (
                                <optgroup
                                    key={`group:${entry.label}`}
                                    label={entry.label}
                                >
                                    {entry.options.map(renderOption)}
                                </optgroup>
                            ) : (
                                renderOption(entry)
                            ),
                        )}
                    </FieldControl>
                </div>
            </InputWrapper>
        </FieldWrapper>
    )
}

export function plainLabel(label: TextContent) {
    return typeof label === 'string' ? label : label.plain
}

export function isGroup(entry: SelectEntry): entry is SelectOptionGroup {
    return 'options' in entry
}

export function flattenOptions(entries: SelectEntry[]): SelectOption[] {
    return entries.flatMap((entry) =>
        isGroup(entry) ? entry.options : [entry],
    )
}

// One choice per value, using the first enabled label as the server does.
// A group keeps its place and holds only the choices that first appear in it.
export function distinctOptions(entries: SelectOption[]): SelectOption[]
export function distinctOptions(entries: SelectEntry[]): SelectEntry[]
export function distinctOptions(entries: SelectEntry[]): SelectEntry[] {
    const choices = new Map<string, SelectOption>()

    for (const option of flattenOptions(entries)) {
        const previous = choices.get(option.value)
        if (!previous || (previous.disabled && !option.disabled)) {
            choices.set(option.value, option)
        }
    }

    const placed = new Set<string>()
    const keep = (option: SelectOption) => {
        if (placed.has(option.value) || choices.get(option.value) !== option) {
            return []
        }
        placed.add(option.value)

        return [option]
    }

    return entries.flatMap((entry): SelectEntry[] => {
        if (!isGroup(entry)) {
            return keep(entry)
        }
        const options = entry.options.flatMap(keep)

        return options.length > 0 ? [{ label: entry.label, options }] : []
    })
}

/** A multiple select's value: `undefined` stays uncontrolled. */
export function toList(value: string | string[] | null | undefined) {
    if (value === undefined || Array.isArray(value)) {
        return value
    }

    return value ? [value] : []
}

/** A single select's value: `undefined` stays uncontrolled. */
export function toSingle(value: string | string[] | null | undefined) {
    return Array.isArray(value) ? (value[0] ?? null) : value
}

/** A newly visible select may inherit another field's representation. */
export function convertSelectValue(
    _previous: Pick<SelectFieldProps, 'multiple' | 'disabled'>,
    next: Pick<SelectFieldProps, 'multiple' | 'disabled'>,
    value: FormValue,
): FormValue {
    // A disabled relationship may withhold its links. An empty list would clear them.
    if (next.disabled && value === null) return null

    if (next.multiple && (typeof value === 'string' || value === null)) {
        return toList(value)!
    }
    if (!next.multiple && Array.isArray(value)) {
        return value[0] ?? null
    }

    return value
}

/**
 * A select in a schema form, bound to the form value at the state path
 * `name`, and addressed by its absolute key `componentKey`. Its options come
 * from the server with each render, so they follow a live field.
 */
export function SelectField({
    componentKey,
    name,
    placeholder,
    helperText,
    searchesServer,
    searchesPages,
    options,
    live,
    slots,
    ...props
}: SelectFieldProps & {
    componentKey: string
    slots?: Record<string, ReactNode>
}) {
    const field = useField({
        name,
        live,
        extraInputAttributes: props.extraInputAttributes,
    })
    const form = useContext(FormContext)
    const local = useContext(LocalFieldContext)
    // Keep the same selection for every page of a query. If the source omits
    // chosen records, sending newer values would shift offsets mid-list.
    const { call: formCall } = useComponentTransport(
        componentKey,
        false,
        searchesPages ? form?.values : undefined,
    )
    const localCall = form ? undefined : local?.call
    const call = form
        ? formCall
        : localCall &&
          (<T,>(
              method: string,
              methodArguments: Record<string, unknown>,
              signal: AbortSignal,
          ) => localCall(name, method, methodArguments, signal) as Promise<T>)
    const held = field.value
    // A select holds text, or a list of it when it's multiple.
    const value = Array.isArray(held)
        ? held.filter((item) => typeof item === 'string')
        : typeof held === 'string'
          ? held
          : props.multiple
            ? []
            : null
    const flatOptions = flattenOptions(options)

    // The browser can change these settings without a live field, but only
    // the server can supply a newly available Create or Edit action.
    const { multiple, maxItems, managesOptions } = props
    const eligible =
        managesOptions &&
        !multiple &&
        flatOptions.some((option) => option.value === value && !option.disabled)
    const availability = { multiple, maxItems, eligible, value }
    const previous = useRef<typeof availability | null>(null)
    useLayoutEffect(() => {
        const before = previous.current
        previous.current = availability
        if (
            managesOptions &&
            form &&
            !form.applyingChange(name) &&
            (!before ||
                multiple !== before.multiple ||
                (multiple && maxItems !== before.maxItems) ||
                (value === before.value && eligible !== before.eligible))
        ) {
            form.flushChanges()
        }
    }, [multiple, maxItems, eligible, value, managesOptions])

    useReconcileOptions({
        name,
        options,
        flatOptions,
        value,
        commit: field.commit,
        disabled: props.disabled || searchesServer,
    })

    return (
        <SelectControl
            {...props}
            formValues={form?.values}
            wrapper={fieldWrapperSettings(props, slots)}
            name={name}
            id={field.id}
            descriptionId={field.descriptionId}
            errorId={field.errorId}
            options={options}
            placeholder={placeholder || undefined}
            helperText={helperText ?? undefined}
            value={value}
            onValueChange={field.commit}
            disabled={props.disabled || (searchesServer && !call)}
            search={
                searchesServer && !searchesPages && call
                    ? (search, signal) =>
                          call<SelectEntry[]>('search', { search }, signal)
                    : undefined
            }
            optionsPage={
                searchesPages && call
                    ? (search, page, signal) =>
                          call<SelectOptionPage>(
                              'optionsPage',
                              { search, page },
                              signal,
                          )
                    : undefined
            }
            error={field.error}
        />
    )
}

// Treat choices removed by a different list of options as an edit. The initial
// list may be incomplete, and disabled fields and remote searches keep their value.
export function useReconcileOptions({
    name,
    options,
    flatOptions,
    value,
    commit,
    disabled,
}: {
    name: string
    options: SelectEntry[]
    flatOptions: SelectOption[]
    value: string | string[] | null
    commit: (value: FormValue) => void
    disabled: boolean
}) {
    const form = useContext(FormContext)
    const optionValues = JSON.stringify(
        flatOptions.map((option) => option.value),
    )
    const renderedOptions = useRef<string | SelectEntry[]>(optionValues)
    useLayoutEffect(() => {
        // An older response can't invalidate a choice the user made after send.
        // Skip only this list, so even identical values in the next response get checked.
        if (form?.applyingChange(name)?.edited)
            renderedOptions.current = options
        if (
            options === renderedOptions.current ||
            optionValues === renderedOptions.current ||
            disabled
        )
            return

        renderedOptions.current = optionValues
        const chosen = value === null ? [] : [value].flat()
        const kept = chosen.filter((value) =>
            flatOptions.some((option) => option.value === value),
        )
        if (kept.length !== chosen.length)
            commit(Array.isArray(value) ? kept : null)
    }, [options, optionValues, disabled])
}
