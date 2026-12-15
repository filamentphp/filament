import { matchRanges } from '@ui-sdk/core/text-match'
import { useAsyncOptions } from '@ui-sdk/react/async-options'
import {
    Combobox,
    ComboboxChip,
    ComboboxChipRemove,
    ComboboxChips,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxGroup,
    ComboboxGroupLabel,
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
    SelectGroup,
    SelectGroupLabel,
    SelectInput,
    SelectItem,
    SelectItemIndicator,
    SelectItemText,
    SelectList,
    SelectStatus,
    SelectTrigger,
    SelectValue,
} from '@ui-sdk/react/select'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import type { ReactNode } from 'react'

import type {
    AffixProps,
    FieldProps,
    FormValue,
    SelectFieldProps,
    SelectOption,
    SelectOptionGroup,
} from '../core/contract'
import { ownValue } from '../core/object'
import { lcfirstPreservingAcronyms } from '../core/string'
import { useComponentMethod, useField } from './component-methods'
import {
    FieldWrapper,
    type FieldWrapperSettings,
    fieldWrapperSettings,
} from './field-wrapper'
import { Icon } from './icon'
import { useFormContext } from './form'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'

/** An option, or a group of options under a label. */
export type SelectEntry = SelectOption | SelectOptionGroup

export interface SelectProps extends Partial<AffixProps> {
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
    /** The options, some of which may be groups of options under a label. */
    options?: SelectEntry[]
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
    search?: (query: string, signal: AbortSignal) => Promise<SelectEntry[]>
    /** How long typing must pause before `search` runs, in milliseconds, as the select mounts. Defaults to 1000. */
    searchDebounce?: number
    /** The most matching options the list shows while the user can filter it. Defaults to 50. */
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
    /** Shown while a search loads. */
    searchingMessage?: string | null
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
    searchDebounce = 1000,
    optionsLimit = 50,
    searchLabels = true,
    searchValues = false,
    wrapOptionLabels = true,
    maxItems,
    maxItemsMessage,
    placeholder,
    helperText,
    error,
    required,
    disabled,
    selectablePlaceholder = true,
    noOptionsMessage,
    noSearchResultsMessage,
    searchPrompt,
    searchingMessage,
    extraInputAttributes,
    extraAttributes,
    wrapper,
    ...affixes
}: SelectProps) {
    const { prefixActions, suffixActions } = wrapper?.slots ?? {}
    const inputWrapper = { ...affixes, prefixActions, suffixActions }
    const results = useAsyncOptions<SelectEntry>(
        (query, { signal }) =>
            search ? search(query, signal) : Promise.resolve([]),
        {
            debounce:
                Number.isFinite(searchDebounce) && searchDebounce >= 0
                    ? searchDebounce
                    : 1000,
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
    // As in Classic, only a searchable select filters as the user types.
    const filterable = searchable || search !== undefined
    // A multiple select that can't be searched holds its own choices while
    // uncontrolled, so its badges can remove them.
    const [ownChoices, setOwnChoices] = useState<string[]>(
        toList(defaultValue) ?? [],
    )
    const choices = value === undefined ? ownChoices : (toList(value) ?? [])
    // Its list opens under the whole row of badges, not only its button.
    const [badges, setBadges] = useState<HTMLElement | null>(null)
    const options = distinctOptions(initialOptions)
    const matches = search
        ? query.trim()
            ? distinctOptions(results.items)
            : options
        : filterable
          ? matchOptions(options, query, searchLabels, searchValues)
          : options
    const entries =
        filterable && Number.isInteger(optionsLimit) && optionsLimit > 0
            ? limitOptions(matches, optionsLimit)
            : matches
    const flatEntries = flattenOptions(entries)
    // Local options can change in the browser independently of the last server response.
    const labels: Record<string, string> = {
        ...chosenLabels,
        ...optionLabels,
        ...Object.fromEntries(
            flattenOptions(options).map((option) => [
                option.value,
                option.label,
            ]),
        ),
    }
    const selectedLabel = (chosen: string, fallback: string) =>
        search ? (ownValue(optionLabels, chosen) ?? fallback) : fallback
    const root = {
        items: entries.map((entry) =>
            isGroup(entry)
                ? {
                      type: 'group' as const,
                      label: entry.label,
                      items: entry.options,
                  }
                : entry,
        ),
        required,
        itemToLabel: (chosen: string) => ownValue(labels, chosen) ?? chosen,
        onValueChange: (next: string | string[] | null) => {
            const chosen = [next ?? []].flat()

            setDefaultChoiceCount(chosen.length)
            setChosenLabels((current) => ({
                ...current,
                ...Object.fromEntries(
                    flatEntries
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
    const containerClass = (modifier?: string) =>
        [
            'fi-select-input',
            'fi-select-input-ctn',
            modifier,
            wrapOptionLabels
                ? undefined
                : 'fi-select-input-ctn-option-labels-not-wrapped',
        ]
            .filter(Boolean)
            .join(' ')
    // The panel renders outside the container, so it carries the label wrapping too.
    const panelClass = wrapOptionLabels
        ? 'fi-dropdown-panel'
        : 'fi-dropdown-panel fi-select-input-ctn-option-labels-not-wrapped'
    const choose = (next: string[]) => {
        if (value === undefined) {
            setOwnChoices(next)
        }

        root.onValueChange(next)
    }
    const maxItemsText = (count: number) =>
        maxSelected !== undefined && count >= maxSelected
            ? (maxItemsMessage || 'Only :count can be selected.').replaceAll(
                  ':count',
                  () => String(maxSelected),
              )
            : null
    const selectList = (
        <SelectList className="fi-select-input-options-ctn">
            {(state) =>
                renderEntries(
                    state.items as ListEntries,
                    (item) => (
                        <SelectItem
                            key={item.value}
                            value={item.value}
                            label={item.label}
                            disabled={
                                item.disabled ||
                                (multiple &&
                                    maxSelected !== undefined &&
                                    choices.length >= maxSelected &&
                                    !choices.includes(item.value))
                            }
                            className="fi-select-input-option"
                        >
                            <SelectItemText>{item.label}</SelectItemText>
                            <SelectItemIndicator className="fi-select-input-option-indicator">
                                ✓
                            </SelectItemIndicator>
                        </SelectItem>
                    ),
                    (group, children) => (
                        <SelectGroup
                            key={`group:${group}`}
                            className="fi-select-input-option-group"
                        >
                            <SelectGroupLabel className="fi-dropdown-header">
                                {group}
                            </SelectGroupLabel>
                            {children}
                        </SelectGroup>
                    ),
                )
            }
        </SelectList>
    )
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
                              ? searchPrompt || 'Start typing to search'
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
                                ? searchingMessage || 'Searching...'
                                : results.status === 'error'
                                  ? 'The search failed. Try again.'
                                  : state.count > 0
                                    ? countMessage(state.count)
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
            className="fi-fo-select"
        >
            {multiple && filterable ? (
                <Combobox<string, true>
                    {...root}
                    multiple
                    maxSelected={maxSelected}
                    value={toList(value)}
                    defaultValue={toList(defaultValue)}
                >
                    <InputWrapper {...inputWrapper}>
                        <ComboboxChips
                            {...withInputAttributes(extraAttributes, {
                                className: [
                                    'fi-select-input-value-badges-ctn',
                                    containerClass(
                                        'fi-select-input-ctn-multiple',
                                    ),
                                ].join(' '),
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
                                                        aria-label={`Remove ${chosenLabel}`}
                                                    >
                                                        <Icon
                                                            alias="badge.delete-button"
                                                            size="sm"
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
                                        choiceCount > 0
                                            ? undefined
                                            : placeholder,
                                })}
                            />
                        </ComboboxChips>
                    </InputWrapper>
                    <ComboboxContent className={panelClass}>
                        <ComboboxList className="fi-select-input-options-ctn">
                            {(state) =>
                                renderEntries(
                                    state.items as ListEntries,
                                    (item) => (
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
                                    ),
                                    (group, children) => (
                                        <ComboboxGroup
                                            key={`group:${group}`}
                                            className="fi-select-input-option-group"
                                        >
                                            <ComboboxGroupLabel className="fi-dropdown-header">
                                                {group}
                                            </ComboboxGroupLabel>
                                            {children}
                                        </ComboboxGroup>
                                    ),
                                )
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
            ) : multiple ? (
                <SelectRoot<string, true>
                    {...root}
                    multiple
                    value={choices}
                    onValueChange={(next) => {
                        // Its options at the limit are disabled, but a keyboard
                        // shortcut could still choose past it.
                        if (
                            maxSelected === undefined ||
                            (next as string[]).length <= maxSelected
                        ) {
                            choose(next as string[])
                        }
                    }}
                    placeholder={placeholder}
                >
                    <InputWrapper {...inputWrapper}>
                        <div
                            {...withInputAttributes(extraAttributes, {
                                ref: setBadges,
                                className: [
                                    'fi-select-input-value-badges-ctn',
                                    containerClass(
                                        'fi-select-input-ctn-multiple',
                                    ),
                                ].join(' '),
                            })}
                        >
                            {choices.map((chosen) => {
                                const chosenLabel = selectedLabel(
                                    chosen,
                                    ownValue(labels, chosen) ?? chosen,
                                )

                                return (
                                    <span key={chosen} className="fi-badge">
                                        {chosenLabel}
                                        {!disabled && (
                                            <button
                                                type="button"
                                                className="fi-badge-delete-btn"
                                                aria-label={`Remove ${chosenLabel}`}
                                                onClick={() =>
                                                    choose(
                                                        choices.filter(
                                                            (other) =>
                                                                other !==
                                                                chosen,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Icon
                                                    alias="badge.delete-button"
                                                    size="sm"
                                                />
                                            </button>
                                        )}
                                    </span>
                                )
                            })}
                            <SelectTrigger
                                {...withInputAttributes(extraInputAttributes, {
                                    id,
                                    className: [
                                        'fi-input',
                                        'fi-select-input-btn',
                                    ].join(' '),
                                })}
                            >
                                <SelectValue className="fi-select-input-value-ctn">
                                    {(state) =>
                                        state.placeholder ? (
                                            <span className="fi-select-input-placeholder">
                                                {placeholder}
                                            </span>
                                        ) : null
                                    }
                                </SelectValue>
                            </SelectTrigger>
                        </div>
                    </InputWrapper>
                    <SelectContent
                        className={panelClass}
                        anchor={badges}
                        alignItemWithTrigger={false}
                    >
                        {selectList}
                        {messages(SelectEmpty, SelectStatus)}
                        <p
                            className="fi-select-input-max-items-message"
                            role="status"
                        >
                            {maxItemsText(choices.length)}
                        </p>
                    </SelectContent>
                </SelectRoot>
            ) : (
                <SelectRoot<string, false>
                    {...root}
                    value={toSingle(value)}
                    defaultValue={toSingle(defaultValue)}
                    placeholder={placeholder}
                >
                    <InputWrapper {...inputWrapper}>
                        <div
                            {...withInputAttributes(extraAttributes, {
                                className: containerClass(
                                    selectablePlaceholder
                                        ? 'fi-select-input-ctn-clearable'
                                        : undefined,
                                ),
                            })}
                        >
                            <SelectTrigger
                                {...withInputAttributes(extraInputAttributes, {
                                    id,
                                    className: [
                                        inputClassName(
                                            affixes,
                                            !!prefixActions,
                                            !!suffixActions,
                                        ),
                                        'fi-select-input-btn',
                                    ].join(' '),
                                })}
                            >
                                <SelectValue className="fi-select-input-value-ctn">
                                    {(state) =>
                                        state.placeholder ? (
                                            <span className="fi-select-input-placeholder">
                                                {placeholder}
                                            </span>
                                        ) : (
                                            <span className="fi-select-input-value-label">
                                                {selectedLabel(
                                                    state.value as string,
                                                    state.label,
                                                )}
                                            </span>
                                        )
                                    }
                                </SelectValue>
                            </SelectTrigger>
                            {selectablePlaceholder && (
                                <SelectClear
                                    className="fi-select-input-value-remove-btn"
                                    aria-label={`Clear ${lcfirstPreservingAcronyms(label)}`}
                                >
                                    <Icon
                                        alias="forms::components.select.actions.clear"
                                        size="sm"
                                    />
                                </SelectClear>
                            )}
                        </div>
                    </InputWrapper>
                    <SelectContent className={panelClass}>
                        {(searchable || search) && (
                            <SelectInput
                                className="fi-select-input-search-ctn"
                                aria-label={`Search ${lcfirstPreservingAcronyms(label)}`}
                                placeholder="Search…"
                            />
                        )}
                        {selectList}
                        {messages(SelectEmpty, SelectStatus)}
                    </SelectContent>
                </SelectRoot>
            )}
        </FieldWrapper>
    )
}

type ListEntries = (
    SelectOption | { type: 'group'; label: string; items: SelectOption[] }
)[]

function isGroup(entry: SelectEntry): entry is SelectOptionGroup {
    return 'options' in entry
}

function flattenOptions(entries: SelectEntry[]): SelectOption[] {
    return entries.flatMap((entry) =>
        isGroup(entry) ? entry.options : [entry],
    )
}

function renderEntries(
    entries: ListEntries,
    item: (option: SelectOption) => ReactNode,
    group: (label: string, children: ReactNode) => ReactNode,
) {
    return entries.map((entry) =>
        'type' in entry && entry.type === 'group'
            ? group(entry.label, entry.items.map(item))
            : item(entry as SelectOption),
    )
}

// One choice per value, using the first enabled label as the server does.
// A group keeps its place and holds only the choices that first appear in it.
function distinctOptions(entries: SelectEntry[]): SelectEntry[] {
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

// Local matching ignores case and accents in the user's language, as Classic does.
function matchOptions(
    entries: SelectEntry[],
    query: string,
    searchLabels: boolean,
    searchValues: boolean,
): SelectEntry[] {
    const search = query.trim()

    if (!search) {
        return entries
    }

    const matches = (option: SelectOption) =>
        (searchLabels &&
            matchRanges(option.label, search, 'contains').length > 0) ||
        (searchValues &&
            matchRanges(option.value, search, 'contains').length > 0)

    return entries.flatMap((entry): SelectEntry[] => {
        if (!isGroup(entry)) {
            return matches(entry) ? [entry] : []
        }
        const options = entry.options.filter(matches)

        return options.length > 0 ? [{ label: entry.label, options }] : []
    })
}

// At most `limit` options, counting those inside groups.
function limitOptions(entries: SelectEntry[], limit: number): SelectEntry[] {
    let left = limit

    return entries.flatMap((entry): SelectEntry[] => {
        if (left <= 0) {
            return []
        }
        if (!isGroup(entry)) {
            left--

            return [entry]
        }
        const options = entry.options.slice(0, left)
        left -= options.length

        return [{ label: entry.label, options }]
    })
}

function countMessage(count: number) {
    return `${new Intl.NumberFormat('en').format(count)} ${count === 1 ? 'result' : 'results'}`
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
    const flatOptions = flattenOptions(options)
    const optionValues = JSON.stringify(
        flatOptions.map((option) => option.value),
    )
    const renderedOptions = useRef<string | SelectEntry[]>(optionValues)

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
            flatOptions.some((option) => option.value === value),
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
                          call<SelectEntry[]>('search', { search }, signal)
                    : undefined
            }
            error={field.error}
        />
    )
}
