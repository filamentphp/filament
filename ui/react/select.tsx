import { matchRanges } from '@ui-sdk/core/text-match'
import { useAsyncOptions } from '@ui-sdk/react/async-options'
import {
    Combobox,
    ComboboxChip,
    ComboboxChipRemove,
    ComboboxChips,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxItemIndicator,
    ComboboxItemText,
    ComboboxList,
    ComboboxStatus,
    ComboboxValue,
} from '@ui-sdk/react/combobox'
import {
    Select as SelectRoot,
    SelectClear,
    SelectContent,
    SelectEmpty,
    SelectInput,
    SelectItem,
    SelectItemIndicator,
    SelectItemText,
    SelectList,
    SelectStatus,
    SelectTrigger,
    SelectValue,
} from '@ui-sdk/react/select'
import {
    type ReactNode,
    useEffect,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import type {
    FieldProps,
    FormValue,
    SelectFieldProps,
    SelectOption,
    SelectPluralMessage,
} from '../core/contract'
import { ownValue } from '../core/object'
import { useComponentMethod, useField } from './component-methods'
import {
    FieldWrapper,
    type FieldWrapperSettings,
    fieldWrapperSettings,
} from './field-wrapper'
import { useFormContext } from './form'
import { withInputAttributes } from './input-attributes'

export interface SelectProps {
    /** The field's hint, slots and other wrapper settings. */
    wrapper?: FieldWrapperSettings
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
    options?: SelectOption[]
    /** Resolved labels of chosen values, including those outside the current search results. */
    optionLabels?: Record<string, string>
    /** The chosen value, or values with `multiple`. Pass it to control the select. */
    value?: string | string[] | null
    defaultValue?: string | string[] | null
    onValueChange?: (value: string | string[] | null) => void
    multiple?: boolean
    /** Lets the user filter the options by typing. */
    searchable?: boolean
    /**
     * Loads the options that match what the user types, instead of filtering
     * `options`, which then show until the user types.
     */
    search?: (query: string, signal: AbortSignal) => Promise<SelectOption[]>
    /** How long typing must pause before `search` runs, in milliseconds, as the select mounts. Defaults to 300. */
    searchDebounce?: number
    /** The most matching options the list shows while the user can filter it. */
    optionsLimit?: number | null
    /** Whether filtering `options` matches letter case instead of using the default language-aware search. */
    caseSensitiveSearch?: boolean
    /** With `multiple`, how many options can be chosen. Once reached, the others can't be. */
    maxItems?: number | null
    /** Shown once `maxItems` options are chosen, with `:count` for `maxItems`. */
    maxItemsMessage?: string | null
    placeholder?: string
    helperText?: string
    /** The validation message from the server. */
    error?: string
    required?: boolean
    disabled?: boolean
    /** Shows a button that returns a single select to nothing chosen. Defaults to `true`. */
    clearable?: boolean
    /** Shown when the select has no options. */
    noOptionsMessage?: string | null
    /** Shown when no option matches the search. */
    noSearchResultsMessage?: string | null
    /** Shown before the user types when there are no initial options. */
    searchPrompt?: string | null
    /** Shown while a search loads. */
    searchingMessage?: string | null
    /** Shown when a search fails. */
    searchFailedMessage?: string | null
    /** The number of a search's results, by plural category, with `:count`. */
    searchResultsMessage?: SelectPluralMessage | null
    /** The search field's placeholder. */
    searchPlaceholder?: string | null
    /** The search field's accessible label, with `:label` for the field's label. */
    searchInputLabel?: string | null
    /** The accessible label of a chosen option's remove button, with `:label` for the option's label. */
    removeOptionActionLabel?: string | null
    /** The accessible label of the clear button, with `:label` for the field's label. */
    clearActionLabel?: string | null
}

export function Select({
    name,
    label,
    id,
    descriptionId,
    errorId,
    options: initialOptions = [],
    optionLabels = {},
    value,
    defaultValue,
    onValueChange,
    multiple = false,
    searchable = false,
    search,
    searchDebounce = 300,
    optionsLimit,
    caseSensitiveSearch = false,
    maxItems,
    maxItemsMessage,
    placeholder,
    helperText,
    error,
    required,
    disabled,
    clearable = true,
    noOptionsMessage,
    noSearchResultsMessage,
    searchPrompt,
    searchingMessage,
    searchFailedMessage,
    searchResultsMessage,
    searchPlaceholder,
    searchInputLabel,
    removeOptionActionLabel,
    clearActionLabel,
    extraInputAttributes,
    extraAttributes,
    wrapper,
}: SelectProps) {
    const results = useAsyncOptions<SelectOption>(
        (query, { signal }) =>
            search ? search(query, signal) : Promise.resolve([]),
        {
            debounce:
                Number.isFinite(searchDebounce) && searchDebounce >= 0
                    ? searchDebounce
                    : 300,
            minLength: 1,
        },
    )
    const [query, setQuery] = useState('')
    // Switching between a select and a combobox mounts a fresh search input.
    useEffect(() => {
        setQuery('')
    }, [multiple])
    const remoteQuery = search ? query : ''
    useEffect(() => {
        results.setQuery(remoteQuery)
    }, [remoteQuery])
    // Remembers the labels of options the user chose, which a new search may not include.
    const [chosenLabels, setChosenLabels] = useState<Record<string, string>>({})
    // How many values an uncontrolled multiple select holds, to hide the placeholder.
    const [defaultChoiceCount, setDefaultChoiceCount] = useState(
        toList(defaultValue)?.length ?? 0,
    )
    const choiceCount =
        value === undefined ? defaultChoiceCount : (toList(value)?.length ?? 0)
    const maxSelected =
        maxItems != null && Number.isInteger(maxItems) && maxItems > 0
            ? maxItems
            : undefined
    // A multiple select always filters as the user types in it.
    const filterable = searchable || multiple || search !== undefined
    const options = distinctOptions(initialOptions)
    const matches = search
        ? query.trim()
            ? distinctOptions(results.items)
            : options
        : filterable
          ? matchOptions(options, query, caseSensitiveSearch)
          : options
    const items =
        filterable &&
        optionsLimit != null &&
        Number.isInteger(optionsLimit) &&
        optionsLimit > 0
            ? matches.slice(0, optionsLimit)
            : matches
    // Local options can change in the browser independently of the last server response.
    const labels: Record<string, string> = {
        ...chosenLabels,
        ...optionLabels,
        ...Object.fromEntries(
            options.map((option) => [option.value, option.label]),
        ),
    }
    const selectedLabel = (chosen: string, fallback: string) =>
        search ? (ownValue(optionLabels, chosen) ?? fallback) : fallback
    const root = {
        items,
        required,
        itemToLabel: (chosen: string) => ownValue(labels, chosen) ?? chosen,
        onValueChange: (next: string | string[] | null) => {
            const chosen = [next ?? []].flat()

            setDefaultChoiceCount(chosen.length)
            setChosenLabels((current) => ({
                ...current,
                ...Object.fromEntries(
                    items
                        .filter((item) => chosen.includes(item.value))
                        .map((item) => [item.value, item.label]),
                ),
            }))
            onValueChange?.(next)
        },
        // The select matches and limits the options itself, and a server
        // search matches its own.
        filter: false as const,
        status: search ? results.status : undefined,
        onQueryChange: (next: string, details?: { composing?: boolean }) => {
            // Text an input method is still composing keeps the current matches.
            if (!details?.composing) {
                setQuery(next)
            }
        },
    }
    const messages = (
        empty: typeof SelectEmpty | typeof ComboboxEmpty,
        status: typeof SelectStatus | typeof ComboboxStatus,
    ) => {
        const Empty = empty
        const Status = status

        return (
            <>
                <Empty className="fi-select-input-message">
                    {(state) =>
                        !state.empty ||
                        state.loading ||
                        (search && results.status === 'error')
                            ? null
                            : search && !state.query
                              ? searchPrompt || 'Start typing to search.'
                              : state.query
                                ? noSearchResultsMessage ||
                                  'No options match your search.'
                                : noOptionsMessage || 'No options available.'
                    }
                </Empty>
                {search && (
                    <Status className="fi-select-input-message">
                        {(state) =>
                            state.loading
                                ? searchingMessage || 'Searching…'
                                : results.status === 'error'
                                  ? searchFailedMessage ||
                                    'The search failed. Try again.'
                                  : state.count > 0
                                    ? countMessage(
                                          searchResultsMessage,
                                          state.count,
                                      )
                                    : null
                        }
                    </Status>
                )}
            </>
        )
    }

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
            {multiple ? (
                // Only a combobox shows chosen options as removable chips.
                <Combobox<string, true>
                    {...root}
                    multiple
                    maxSelected={maxSelected}
                    value={toList(value)}
                    defaultValue={toList(defaultValue)}
                >
                    <ComboboxChips
                        {...withInputAttributes(extraAttributes, {
                            className:
                                'fi-input-wrp fi-select-input-value-badges-ctn',
                        })}
                    >
                        <ComboboxValue>
                            {(state) =>
                                (state.value as string[]).map(
                                    (chosen, index) => {
                                        const chosenLabel = selectedLabel(
                                            chosen,
                                            state.labels[index],
                                        )
                                        return (
                                            <ComboboxChip
                                                key={chosen}
                                                value={chosen}
                                                aria-label={chosenLabel}
                                                className="fi-badge"
                                            >
                                                {chosenLabel}
                                                <ComboboxChipRemove
                                                    className="fi-badge-delete-btn"
                                                    aria-label={
                                                        removeOptionActionLabel
                                                            ? fill(
                                                                  removeOptionActionLabel,
                                                                  chosenLabel,
                                                              )
                                                            : `Remove ${chosenLabel}`
                                                    }
                                                >
                                                    <span
                                                        className="fi-badge-delete-btn-icon"
                                                        aria-hidden="true"
                                                    />
                                                </ComboboxChipRemove>
                                            </ComboboxChip>
                                        )
                                    },
                                )
                            }
                        </ComboboxValue>
                        <ComboboxInput
                            {...withInputAttributes(extraInputAttributes, {
                                id,
                                className: 'fi-input',
                                placeholder:
                                    choiceCount > 0 ? undefined : placeholder,
                            })}
                        />
                    </ComboboxChips>
                    <ComboboxContent className="fi-dropdown-panel">
                        <ComboboxList className="fi-select-input-options-ctn">
                            {(state) =>
                                (state.items as SelectOption[]).map((item) => (
                                    <ComboboxItem
                                        key={item.value}
                                        value={item.value}
                                        label={item.label}
                                        disabled={item.disabled}
                                        className="fi-select-input-option"
                                    >
                                        <ComboboxItemText>
                                            {item.label}
                                        </ComboboxItemText>
                                        <ComboboxItemIndicator className="fi-select-input-option-indicator">
                                            ✓
                                        </ComboboxItemIndicator>
                                    </ComboboxItem>
                                ))
                            }
                        </ComboboxList>
                        {messages(ComboboxEmpty, ComboboxStatus)}
                        <ComboboxValue>
                            {(state) => (
                                <p
                                    className="fi-select-input-max-items-message"
                                    role="status"
                                >
                                    {maxSelected !== undefined &&
                                    (state.value as string[]).length >=
                                        maxSelected
                                        ? (
                                              maxItemsMessage ||
                                              'Only :count can be selected.'
                                          ).replaceAll(':count', () =>
                                              String(maxSelected),
                                          )
                                        : null}
                                </p>
                            )}
                        </ComboboxValue>
                    </ComboboxContent>
                </Combobox>
            ) : (
                <SelectRoot<string, false>
                    {...root}
                    value={toSingle(value)}
                    defaultValue={toSingle(defaultValue)}
                    placeholder={placeholder}
                >
                    <div
                        {...withInputAttributes(extraAttributes, {
                            className: 'fi-select-input-ctn',
                        })}
                    >
                        <SelectTrigger
                            {...withInputAttributes(extraInputAttributes, {
                                id,
                                className: 'fi-select-input-btn',
                            })}
                        >
                            <SelectValue className="fi-select-input-value-ctn">
                                {(state) =>
                                    state.placeholder
                                        ? placeholder
                                        : selectedLabel(
                                              state.value as string,
                                              state.label,
                                          )
                                }
                            </SelectValue>
                        </SelectTrigger>
                        {clearable && (
                            <SelectClear
                                className="fi-select-input-clear-btn"
                                aria-label={
                                    clearActionLabel
                                        ? fill(clearActionLabel, label)
                                        : `Clear ${label.toLowerCase()}`
                                }
                            >
                                <span
                                    className="fi-select-input-clear-btn-icon"
                                    aria-hidden="true"
                                />
                            </SelectClear>
                        )}
                    </div>
                    <SelectContent className="fi-dropdown-panel">
                        {(searchable || search) && (
                            <SelectInput
                                className="fi-select-input-search-ctn"
                                aria-label={
                                    searchInputLabel
                                        ? fill(searchInputLabel, label)
                                        : `Search ${label.toLowerCase()}`
                                }
                                placeholder={searchPlaceholder || 'Search…'}
                            />
                        )}
                        <SelectList className="fi-select-input-options-ctn">
                            {(state) =>
                                (state.items as SelectOption[]).map((item) => (
                                    <SelectItem
                                        key={item.value}
                                        value={item.value}
                                        label={item.label}
                                        disabled={item.disabled}
                                        className="fi-select-input-option"
                                    >
                                        <SelectItemText>
                                            {item.label}
                                        </SelectItemText>
                                        <SelectItemIndicator className="fi-select-input-option-indicator">
                                            ✓
                                        </SelectItemIndicator>
                                    </SelectItem>
                                ))
                            }
                        </SelectList>
                        {messages(SelectEmpty, SelectStatus)}
                    </SelectContent>
                </SelectRoot>
            )}
        </FieldWrapper>
    )
}

// One choice per value, using the first enabled label as the server does.
function distinctOptions(options: SelectOption[]) {
    const choices = new Map<string, SelectOption>()

    for (const option of options) {
        const previous = choices.get(option.value)
        if (!previous || (previous.disabled && !option.disabled)) {
            choices.set(option.value, option)
        }
    }

    return [...choices.values()]
}

function matchOptions(
    options: SelectOption[],
    query: string,
    caseSensitive: boolean,
) {
    const search = query.trim()

    if (!search) {
        return options
    }

    if (!caseSensitive) {
        return options.filter(
            (option) =>
                matchRanges(option.label, search, 'contains').length > 0,
        )
    }

    const stripAccents = (text: string) =>
        text.normalize('NFD').replace(/\p{M}/gu, '')
    const needle = stripAccents(search)

    return options.filter((option) =>
        stripAccents(option.label).includes(needle),
    )
}

function fill(message: string, label: string) {
    return message.replaceAll(':label', () => label)
}

function countMessage(
    message: SelectPluralMessage | null | undefined,
    count: number,
) {
    // English fallback text keeps English plural rules on translated pages too.
    const english = `${new Intl.NumberFormat('en').format(count)} ${count === 1 ? 'result' : 'results'}`

    if (!message || Object.keys(message).length === 0) {
        return english
    }

    let category: Intl.LDMLPluralRule = 'other'
    let formattedCount = String(count)
    try {
        const locale = (
            message.locale ||
            document.documentElement.lang ||
            'en'
        ).replaceAll('_', '-')

        // Unsupported locales must not silently use the browser's own language.
        if (Intl.PluralRules.supportedLocalesOf(locale).length > 0) {
            category = new Intl.PluralRules(locale).select(count)
            formattedCount = new Intl.NumberFormat(locale).format(count)
        }
    } catch {
        // Invalid locale tags use `other` and unformatted digits.
    }

    const form = message[category] ?? message.other

    return form === undefined
        ? english
        : form.replaceAll(':count', () => formattedCount)
}

/** A multiple select's value: `undefined` stays uncontrolled. */
function toList(value: string | string[] | null | undefined) {
    if (value === undefined || Array.isArray(value)) {
        return value
    }

    return value ? [value] : []
}

/** A single select's value: `undefined` stays uncontrolled. */
function toSingle(value: string | string[] | null | undefined) {
    return Array.isArray(value) ? (value[0] ?? null) : value
}

/** A newly visible select may inherit another field's representation. */
export function convertSelectValue(
    _previous: SelectFieldProps,
    next: SelectFieldProps,
    value: FormValue,
): FormValue {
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
    options,
    live,
    slots,
    ...props
}: SelectFieldProps & {
    componentKey: string
    slots?: Record<string, ReactNode>
}) {
    const field = useField({ name, live })
    const { applyingChange } = useFormContext()
    const { call } = useComponentMethod(componentKey)
    const held = field.value
    // A select holds text, or a list of it when it's multiple.
    const value = Array.isArray(held)
        ? held.filter((item) => typeof item === 'string')
        : typeof held === 'string'
          ? held
          : props.multiple
            ? []
            : null
    const optionValues = JSON.stringify(options.map((option) => option.value))
    const renderedOptions = useRef<string | SelectOption[]>(optionValues)

    // When the form renders again with other options, drop chosen values that
    // they don't include, as the user's own change, so the server hears of it.
    // Initial remote options aren't exhaustive, and a disabled field keeps its value.
    useLayoutEffect(() => {
        // An older response can't invalidate a choice the user made after send.
        // Skip only this list, so even identical values in the next response get checked.
        if (applyingChange(name)?.edited) {
            renderedOptions.current = options
        }

        if (
            options === renderedOptions.current ||
            optionValues === renderedOptions.current ||
            searchesServer ||
            props.disabled
        ) {
            return
        }

        renderedOptions.current = optionValues
        const chosen = [value]
            .flat()
            .filter((value): value is string => value !== null)
        const kept = chosen.filter((value) =>
            options.some((option) => option.value === value),
        )

        if (kept.length === chosen.length) {
            return
        }

        field.commit(props.multiple ? kept : (kept[0] ?? null))
    }, [options, optionValues, searchesServer, props.disabled])

    return (
        <Select
            {...props}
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
            search={
                searchesServer
                    ? (search, signal) =>
                          call<SelectOption[]>('search', { search }, signal)
                    : undefined
            }
            error={field.error}
        />
    )
}
