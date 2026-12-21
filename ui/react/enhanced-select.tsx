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
import { useEffect, useState } from 'react'
import type { KeyboardEvent, ReactNode } from 'react'

import type { FormValue, SelectOption, TextContent } from '../core/contract'
import { ownValue } from '../core/object'
import { lcfirstPreservingAcronyms } from '../core/string'
import { FieldWrapper } from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { OptionLabel } from './option-label'
import {
    type SelectProps,
    type SelectEntry,
    distinctOptions,
    flattenOptions,
    isGroup,
    plainLabel,
    toList,
    toSingle,
} from './select'

function listOption(option: SelectOption) {
    return { ...option, label: plainLabel(option.label), content: option.label }
}

const emptyLabels = {}

export function EnhancedSelect({
    formValues,
    name,
    label,
    id,
    descriptionId,
    errorId,
    options: initialOptions = [],
    optionLabels = emptyLabels,
    value,
    defaultValue,
    onValueChange,
    multiple = false,
    searchable = false,
    managesOptions,
    search: searchList,
    searchPage,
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
}: SelectProps & { formValues?: Record<string, FormValue> }) {
    const { prefixActions, suffixActions } = wrapper?.slots ?? {}
    const inputWrapper = { ...affixes, prefixActions, suffixActions }
    const search = searchPage ?? searchList
    const results = useAsyncOptions<SelectEntry>(
        async (query, { signal, page }) => {
            if (searchPage) {
                const { options, hasMore } = await searchPage(
                    query,
                    page + 1,
                    signal,
                )

                // Schema methods enforce the current limit, which may depend on unsynced edits.
                if (
                    !formValues &&
                    flattenOptions(options).length > optionsLimit
                ) {
                    throw new Error('A search page cannot exceed optionsLimit.')
                }

                return { items: options, hasMore }
            }

            return searchList ? searchList(query, signal) : []
        },
        {
            debounce:
                Number.isFinite(searchDebounce) && searchDebounce >= 0
                    ? searchDebounce
                    : 1000,
            minLength: 1,
        },
    )
    const [query, setQuery] = useState('')
    const filterable = searchable || search !== undefined
    // Switching between a select and a combobox mounts a fresh search input.
    useEffect(() => {
        setQuery('')
    }, [multiple, filterable])
    const remoteQuery = search && (!searchPage || query.trim()) ? query : ''
    const pageSource = searchPage && (formValues ?? searchPage)
    const selectedLabels = managesOptions && search ? optionLabels : undefined
    const pageSize = searchPage ? optionsLimit : undefined
    useEffect(() => {
        // A changed form can affect both eligibility and page offsets. Clear retained
        // matches before restarting so a failed first page can't revive them.
        results.setQuery('')
        if (remoteQuery) results.setQuery(remoteQuery)
    }, [remoteQuery, selectedLabels, pageSize, pageSource])
    // Remembers the labels of options the user chose, which a new search may not include.
    const [chosenLabels, setChosenLabels] = useState<
        Record<string, TextContent>
    >({})
    const maxSelected =
        maxItems != null && Number.isInteger(maxItems) && maxItems > 0
            ? maxItems
            : undefined
    // Keep uncontrolled choices above both controls so changing `searchable` preserves them.
    const [ownChoices, setOwnChoices] = useState<string[] | undefined>(
        multiple ? (toList(defaultValue) ?? []) : undefined,
    )
    if (Boolean(multiple) !== (ownChoices !== undefined)) {
        setOwnChoices(multiple ? (toList(defaultValue) ?? []) : undefined)
    }
    const choices = (value === undefined ? ownChoices : toList(value)) ?? []
    // Its list opens under the whole row of badges, not only its button.
    const [badges, setBadges] = useState<HTMLElement | null>(null)
    const options = distinctOptions(initialOptions)
    const paging = searchPage && !!query.trim()
    const matches = paging
        ? joinGroups(distinctOptions(results.items))
        : search
          ? query.trim()
              ? distinctOptions(results.items)
              : options
          : filterable
            ? matchOptions(options, query, searchLabels, searchValues)
            : options
    const entries =
        !paging &&
        filterable &&
        Number.isInteger(optionsLimit) &&
        optionsLimit > 0
            ? limitOptions(matches, optionsLimit)
            : matches
    const flatEntries = flattenOptions(entries)
    // Local options can change in the browser independently of the last server response.
    const labels: Record<string, TextContent> = {
        ...chosenLabels,
        ...optionLabels,
        ...Object.fromEntries(
            flattenOptions(options).map((option) => [
                option.value,
                option.label,
            ]),
        ),
    }
    const selectedLabel = (chosen: string) =>
        (search ? ownValue(optionLabels, chosen) : undefined) ??
        ownValue(labels, chosen) ??
        chosen
    const root = {
        // The submitted value lives on the SDK's hidden input, not the trigger.
        form:
            typeof extraInputAttributes?.form === 'string'
                ? extraInputAttributes.form
                : undefined,
        items: entries.map((entry) =>
            isGroup(entry)
                ? {
                      type: 'group' as const,
                      label: entry.label,
                      items: entry.options.map(listOption),
                  }
                : listOption(entry),
        ),
        required,
        itemToLabel: (chosen: string) => plainLabel(selectedLabel(chosen)),
        onValueChange: (next: string | string[] | null) => {
            const chosen = [next ?? []].flat()

            if (multiple && value === undefined) {
                setOwnChoices(chosen)
            }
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
        onQueryChange: (
            next: string,
            details: { composing?: boolean; reason: string; cancel(): void },
        ) => {
            if (
                managesOptions &&
                !next &&
                [
                    'outside-press',
                    'focus-out',
                    'escape-key',
                    'trigger-press',
                    'close-press',
                ].includes(details.reason)
            ) {
                details.cancel()
                return
            }
            // Text an input method is still composing keeps the current matches.
            if (!details.composing) {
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
                            <SelectItemText>
                                {typeof item.content === 'string'
                                    ? undefined
                                    : () => (
                                          <OptionLabel label={item.content} />
                                      )}
                            </SelectItemText>
                            <SelectItemIndicator className="fi-select-input-option-indicator">
                                ✓
                            </SelectItemIndicator>
                        </SelectItem>
                    ),
                    (group, children, firstValue) => (
                        <SelectGroup
                            key={`group:${firstValue}`}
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
    const failed = results.status === 'error'
    const canPage =
        paging &&
        results.status !== 'loading' &&
        results.query === query &&
        (failed || results.hasMore)
    const pageAction = results.hasMore ? results.loadMore : results.reload
    const handlePageKey = (event: KeyboardEvent) => {
        if (
            canPage &&
            event.key === 'PageDown' &&
            !event.nativeEvent.isComposing
        ) {
            event.preventDefault()
            event.stopPropagation()
            pageAction()
        }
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
                              ? searchPrompt || 'Start typing to search'
                              : state.query
                                ? noSearchResultsMessage ||
                                  'No options match your search.'
                                : noOptionsMessage || 'No options available.'
                    }
                </Empty>
                {search && (
                    <div
                        className={paging ? 'fi-select-input-page' : undefined}
                    >
                        <Status className="fi-select-input-message" dir="auto">
                            {({ loading, count }) => {
                                if (loading)
                                    return searchingMessage || 'Searching...'
                                if (failed && !paging)
                                    return 'The search failed. Try again.'
                                if (canPage)
                                    return (
                                        <>
                                            {failed
                                                ? 'The search failed.'
                                                : countMessage(count)}
                                            <span className="fi-sr-only">
                                                {failed
                                                    ? ' Press Page Down to retry.'
                                                    : ' Press Page Down to load more.'}
                                            </span>
                                        </>
                                    )
                                if (!count) return null

                                return paging
                                    ? `${countMessage(count)}. End of results.`
                                    : countMessage(count)
                            }}
                        </Status>
                        {canPage && (
                            <button
                                type="button"
                                className="fi-select-input-page-action"
                                tabIndex={-1}
                                aria-keyshortcuts="PageDown"
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={pageAction}
                            >
                                {failed ? 'Retry' : 'Load more'}
                                <kbd aria-hidden="true">Page Down</kbd>
                            </button>
                        )}
                    </div>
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
            rootProps={{
                'data-fi-empty-multiple':
                    multiple && !disabled && !choices.length ? name : undefined,
            }}
        >
            {multiple && filterable ? (
                <Combobox<string, true>
                    {...root}
                    multiple
                    maxSelected={maxSelected}
                    value={choices}
                    defaultValue={toList(defaultValue) ?? []}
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
                                    (state.value as string[]).map((chosen) => {
                                        const chosenLabel =
                                            selectedLabel(chosen)
                                        return (
                                            <ComboboxChip
                                                key={chosen}
                                                value={chosen}
                                                aria-label={plainLabel(
                                                    chosenLabel,
                                                )}
                                                className="fi-badge"
                                            >
                                                <OptionLabel
                                                    label={chosenLabel}
                                                />
                                                <ComboboxChipRemove
                                                    className="fi-badge-delete-btn"
                                                    aria-label={`Remove ${plainLabel(chosenLabel)}`}
                                                >
                                                    <Icon
                                                        alias="badge.delete-button"
                                                        size="sm"
                                                    />
                                                </ComboboxChipRemove>
                                            </ComboboxChip>
                                        )
                                    })
                                }
                            </ComboboxValue>
                            <ComboboxInput
                                onKeyDownCapture={handlePageKey}
                                {...withInputAttributes(extraInputAttributes, {
                                    id,
                                    className: 'fi-input',
                                    placeholder:
                                        choices.length > 0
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
                                                {typeof item.content ===
                                                'string'
                                                    ? undefined
                                                    : () => (
                                                          <OptionLabel
                                                              label={
                                                                  item.content
                                                              }
                                                          />
                                                      )}
                                            </ComboboxItemText>
                                            <ComboboxItemIndicator className="fi-select-input-option-indicator">
                                                ✓
                                            </ComboboxItemIndicator>
                                        </ComboboxItem>
                                    ),
                                    (group, children, firstValue) => (
                                        <ComboboxGroup
                                            key={`group:${firstValue}`}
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
                        <p
                            className="fi-select-input-max-items-message"
                            role="status"
                        >
                            {maxItemsText(choices.length)}
                        </p>
                    </ComboboxContent>
                </Combobox>
            ) : multiple ? (
                <SelectRoot<string, true>
                    {...root}
                    multiple
                    value={choices}
                    defaultValue={toList(defaultValue) ?? []}
                    onValueChange={(next) => {
                        // Its options at the limit are disabled, but a keyboard
                        // shortcut could still choose past it.
                        const count = (next as string[]).length
                        if (
                            maxSelected === undefined ||
                            count <= maxSelected ||
                            count < choices.length
                        ) {
                            root.onValueChange(next)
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
                                const chosenLabel = selectedLabel(chosen)

                                return (
                                    <span key={chosen} className="fi-badge">
                                        <OptionLabel label={chosenLabel} />
                                        {!disabled && (
                                            <button
                                                type="button"
                                                className="fi-badge-delete-btn"
                                                aria-label={`Remove ${plainLabel(chosenLabel)}`}
                                                onClick={() =>
                                                    root.onValueChange(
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
                    defaultValue={toSingle(defaultValue) ?? null}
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
                                                <OptionLabel
                                                    label={selectedLabel(
                                                        state.value as string,
                                                    )}
                                                />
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
                    <SelectContent
                        className={panelClass}
                        onKeyDownCapture={handlePageKey}
                    >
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

type ListOption = ReturnType<typeof listOption>
type ListEntries = (
    ListOption | { type: 'group'; label: string; items: ListOption[] }
)[]

function renderEntries(
    entries: ListEntries,
    item: (option: ListOption) => ReactNode,
    group: (
        label: string,
        children: ReactNode,
        firstValue: string,
    ) => ReactNode,
) {
    return entries.map((entry) =>
        'type' in entry && entry.type === 'group'
            ? group(entry.label, entry.items.map(item), entry.items[0].value)
            : item(entry as ListOption),
    )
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
            matchRanges(plainLabel(option.label), search, 'contains').length >
                0) ||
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

// A group can continue on the next page. `distinctOptions` gives each group a fresh list.
function joinGroups(entries: SelectEntry[]) {
    const joined: SelectEntry[] = []
    for (const entry of entries) {
        const previous = joined.at(-1)
        if (
            previous &&
            isGroup(previous) &&
            isGroup(entry) &&
            previous.label === entry.label
        ) {
            previous.options.push(...entry.options)
        } else {
            joined.push(entry)
        }
    }

    return joined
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
