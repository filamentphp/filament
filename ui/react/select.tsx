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
import { fetchOptions, useFormContext } from './form'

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
    const items = search ? results.items : options
    const labels: Record<string, string> = {
        ...optionLabels,
        ...Object.fromEntries(
            options.map((option) => [option.value, option.label]),
        ),
        ...chosenLabels,
    }
    const root = {
        items,
        required,
        itemToLabel: (chosen: string) => labels[chosen] ?? chosen,
        onValueChange: (next: string | string[] | null) => {
            const chosen = [next ?? []].flat()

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
                <Empty className="fi-select-message">
                    {(state) =>
                        !state.empty || state.loading
                            ? null
                            : search && !state.query
                              ? 'Start typing to search.'
                              : 'No options match your search.'
                    }
                </Empty>
                {search && (
                    <Status className="fi-select-message">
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
                    value={value as string[] | undefined}
                    defaultValue={defaultValue as string[] | undefined}
                >
                    <ComboboxChips className="fi-select-trigger fi-select-chips">
                        <ComboboxValue>
                            {(state) =>
                                (state.value as string[]).map(
                                    (chosen, index) => (
                                        <ComboboxChip
                                            key={chosen}
                                            value={chosen}
                                            className="fi-select-chip"
                                        >
                                            {state.labels[index]}
                                            <ComboboxChipRemove
                                                className="fi-select-chip-remove"
                                                aria-label={`Remove ${state.labels[index]}`}
                                            >
                                                ×
                                            </ComboboxChipRemove>
                                        </ComboboxChip>
                                    ),
                                )
                            }
                        </ComboboxValue>
                        <ComboboxInput
                            className="fi-select-chips-input"
                            placeholder={
                                [value ?? []].flat().length > 0
                                    ? undefined
                                    : placeholder
                            }
                        />
                    </ComboboxChips>
                    <ComboboxContent className="fi-select-content">
                        <ComboboxList className="fi-select-list">
                            {(state) =>
                                (state.items as SelectOption[]).map((item) => (
                                    <ComboboxItem
                                        key={item.value}
                                        value={item.value}
                                        label={item.label}
                                        disabled={item.disabled}
                                        className="fi-select-option"
                                    >
                                        <ComboboxItemText>
                                            {item.label}
                                        </ComboboxItemText>
                                        <ComboboxItemIndicator className="fi-select-option-indicator">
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
                    value={value as string | null | undefined}
                    defaultValue={defaultValue as string | null | undefined}
                    placeholder={placeholder}
                >
                    <SelectTrigger className="fi-select-trigger">
                        <SelectValue className="fi-select-value" />
                    </SelectTrigger>
                    <SelectContent className="fi-select-content">
                        {(searchable || search) && (
                            <SelectInput
                                className="fi-select-search"
                                aria-label={`Search ${label.toLowerCase()}`}
                                placeholder="Search…"
                            />
                        )}
                        <SelectList className="fi-select-list">
                            {(state) =>
                                (state.items as SelectOption[]).map((item) => (
                                    <SelectItem
                                        key={item.value}
                                        value={item.value}
                                        label={item.label}
                                        disabled={item.disabled}
                                        className="fi-select-option"
                                    >
                                        <SelectItemText>
                                            {item.label}
                                        </SelectItemText>
                                        <SelectItemIndicator className="fi-select-option-indicator">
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

/** A select in a schema form, bound to the form value `name`, that loads its options from the server. */
export function SelectField({
    name,
    placeholder,
    helperText,
    searchesServer,
    dependsOn,
    options: initialOptions,
    ...props
}: SelectFieldProps) {
    const form = useFormContext()
    const [options, setOptions] = useState(initialOptions)
    const [loadFailed, setLoadFailed] = useState(false)
    const value = form.values[name] ?? (props.multiple ? [] : null)
    // The value when options arrive, which the user may have changed while they loaded.
    const currentValue = useRef(value)
    currentValue.current = value
    const dependencies = JSON.stringify(
        dependsOn.map((field) => form.values[field]),
    )
    const loadedDependencies = useRef(dependencies)

    // The server decides the options from the other fields' values, so reload
    // them when one this select depends on changes, and only then.
    useEffect(() => {
        if (dependencies === loadedDependencies.current) {
            return
        }

        loadedDependencies.current = dependencies
        const controller = new AbortController()

        fetchOptions(
            form.optionsUrl,
            { field: name, state: form.values },
            controller.signal,
        ).then(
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
            onValueChange={(next) => form.setValue(name, next)}
            search={
                searchesServer
                    ? (search, signal) =>
                          fetchOptions(
                              form.optionsUrl,
                              { field: name, search, state: form.values },
                              signal,
                          )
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
