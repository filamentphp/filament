import { useAsyncOptions } from '@ui-sdk/react/async-options'
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@ui-sdk/react/field'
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
import { useEffect, useRef, useState } from 'react'

import type { SelectFieldProps, SelectOption } from '../core/contract'
import { useAfterStateUpdated, useComponentMethod } from './component-methods'
import { useFormContext } from './form'

export interface SelectProps {
    name: string
    label: string
    options?: SelectOption[]
    /** Labels of chosen values that aren't in `options`, such as earlier search results. */
    optionLabels?: Record<string, string>
    /** The chosen value, or values with `multiple`. Pass it to control the select. */
    value?: string | string[] | null
    defaultValue?: string | string[] | null
    onValueChange?: (value: string | string[] | null) => void
    multiple?: boolean
    /** Lets the user filter the options by typing. */
    searchable?: boolean
    /** Loads the options that match what the user types, instead of filtering `options`. */
    search?: (query: string, signal: AbortSignal) => Promise<SelectOption[]>
    placeholder?: string
    helperText?: string
    /** The validation message from the server. */
    error?: string
    required?: boolean
    disabled?: boolean
}

export function Select({
    name,
    label,
    options = [],
    optionLabels = {},
    value,
    defaultValue,
    onValueChange,
    multiple = false,
    searchable = false,
    search,
    placeholder,
    helperText,
    error,
    required,
    disabled,
}: SelectProps) {
    const results = useAsyncOptions<SelectOption>(
        (query, { signal }) =>
            search ? search(query, signal) : Promise.resolve([]),
        { debounce: 300 },
    )
    // Remembers the labels of options the user chose, which a new search may not include.
    const [chosenLabels, setChosenLabels] = useState<Record<string, string>>({})
    // Whether an uncontrolled multiple select has chosen values, to hide the placeholder.
    const [hasDefaultChoices, setHasDefaultChoices] = useState(
        [defaultValue ?? []].flat().length > 0,
    )
    const hasChoices =
        value === undefined
            ? hasDefaultChoices
            : [value ?? []].flat().length > 0
    const items = search ? results.items : options
    // The server's labels come last, so they replace remembered ones when it sends new ones.
    const labels: Record<string, string> = {
        ...chosenLabels,
        ...optionLabels,
        ...Object.fromEntries(
            options.map((option) => [option.value, option.label]),
        ),
    }
    const root = {
        items,
        required,
        itemToLabel: (chosen: string) => labels[chosen] ?? chosen,
        onValueChange: (next: string | string[] | null) => {
            const chosen = [next ?? []].flat()

            setHasDefaultChoices(chosen.length > 0)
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
        ...(search && {
            filter: false as const,
            status: results.status,
            onQueryChange: (query: string) => results.setQuery(query),
        }),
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
                        !state.empty || state.loading
                            ? null
                            : search && !state.query
                              ? 'Start typing to search.'
                              : 'No options match your search.'
                    }
                </Empty>
                {search && (
                    <Status className="fi-select-input-message">
                        {(state) =>
                            state.loading
                                ? 'Searching…'
                                : results.status === 'error'
                                  ? 'The search failed. Try again.'
                                  : null
                        }
                    </Status>
                )}
            </>
        )
    }

    return (
        <Field
            name={name}
            disabled={disabled}
            invalid={error ? true : undefined}
            className="fi-fo-field"
        >
            <FieldLabel className="fi-fo-field-label">{label}</FieldLabel>
            {multiple ? (
                // Only a combobox shows chosen options as removable chips.
                <Combobox<string, true>
                    {...root}
                    multiple
                    value={toList(value)}
                    defaultValue={toList(defaultValue)}
                >
                    <ComboboxChips className="fi-input-wrp fi-select-input-value-badges-ctn">
                        <ComboboxValue>
                            {(state) =>
                                (state.value as string[]).map(
                                    (chosen, index) => (
                                        <ComboboxChip
                                            key={chosen}
                                            value={chosen}
                                            className="fi-badge"
                                        >
                                            {state.labels[index]}
                                            <ComboboxChipRemove
                                                className="fi-badge-delete-btn"
                                                aria-label={`Remove ${state.labels[index]}`}
                                            >
                                                <span
                                                    className="fi-badge-delete-btn-icon"
                                                    aria-hidden="true"
                                                />
                                            </ComboboxChipRemove>
                                        </ComboboxChip>
                                    ),
                                )
                            }
                        </ComboboxValue>
                        <ComboboxInput
                            className="fi-input"
                            placeholder={hasChoices ? undefined : placeholder}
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
                    </ComboboxContent>
                </Combobox>
            ) : (
                <SelectRoot<string, false>
                    {...root}
                    value={toSingle(value)}
                    defaultValue={toSingle(defaultValue)}
                    placeholder={placeholder}
                >
                    <SelectTrigger className="fi-select-input-btn">
                        <SelectValue className="fi-select-input-value-ctn" />
                    </SelectTrigger>
                    <SelectContent className="fi-dropdown-panel">
                        {(searchable || search) && (
                            <SelectInput
                                className="fi-select-input-search-ctn"
                                aria-label={`Search ${label.toLowerCase()}`}
                                placeholder="Search…"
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

/** A multiple select's value: `undefined` stays uncontrolled. */
function toList(value: string | string[] | null | undefined) {
    return value === undefined ? undefined : [value ?? []].flat()
}

/** A single select's value: `undefined` stays uncontrolled. */
function toSingle(value: string | string[] | null | undefined) {
    return Array.isArray(value) ? (value[0] ?? null) : value
}

/** A select in a schema form, bound to the form value `name`, that loads its options from the server. */
export function SelectField({
    name,
    placeholder,
    helperText,
    searchesServer,
    dependsOn,
    options: initialOptions,
    afterStateUpdated,
    ...props
}: SelectFieldProps) {
    const form = useFormContext()
    const call = useComponentMethod(name)
    const updated = useAfterStateUpdated(name, afterStateUpdated)
    const [options, setOptions] = useState(initialOptions)
    const [loadFailed, setLoadFailed] = useState(false)
    const loadedForm = useRef(form.loaded)
    const value = form.values[name] ?? (props.multiple ? [] : null)
    // The value when options arrive, which the user may have changed while they loaded.
    const currentValue = useRef(value)
    currentValue.current = value
    const dependencies = JSON.stringify(
        dependsOn.map((field) => form.values[field]),
    )
    const loadedDependencies = useRef(dependencies)

    // When the form loads a saved state, take the options the server sent for it
    // instead of loading them again. They match only when the fields this select
    // depends on still hold their saved values: when the user changed one while the
    // save ran, the options already loaded for the user's value stay.
    useEffect(() => {
        if (form.loaded === loadedForm.current) {
            return
        }

        loadedForm.current = form.loaded

        if (
            dependencies !==
            JSON.stringify(dependsOn.map((field) => form.saved[field]))
        ) {
            return
        }

        loadedDependencies.current = dependencies
        setOptions(initialOptions)
        setLoadFailed(false)
    }, [form.loaded])

    // The server decides the options from the other fields' values, so reload
    // them when one this select depends on changes, and only then.
    useEffect(() => {
        if (dependencies === loadedDependencies.current) {
            return
        }

        loadedDependencies.current = dependencies
        const controller = new AbortController()

        call<SelectOption[]>('options', {}, controller.signal).then(
            (loaded) => {
                setOptions(loaded)
                setLoadFailed(false)

                // Drop chosen values that the new options don't include.
                const kept = [currentValue.current]
                    .flat()
                    .filter(
                        (chosen): chosen is string =>
                            chosen !== null &&
                            loaded.some((option) => option.value === chosen),
                    )

                form.setValue(name, props.multiple ? kept : (kept[0] ?? null))
            },
            () => {
                if (!controller.signal.aborted) {
                    setLoadFailed(true)
                }
            },
        )

        return () => controller.abort()
    }, [dependencies])

    return (
        <Select
            {...props}
            name={name}
            options={options}
            placeholder={placeholder ?? undefined}
            helperText={helperText ?? undefined}
            value={value}
            onValueChange={(next) => {
                form.setValue(name, next)
                updated()
            }}
            search={
                searchesServer
                    ? (search, signal) =>
                          call<SelectOption[]>('search', { search }, signal)
                    : undefined
            }
            error={
                form.errors[name] ??
                (loadFailed
                    ? "The options couldn't load. Reload the page to try again."
                    : undefined)
            }
        />
    )
}
