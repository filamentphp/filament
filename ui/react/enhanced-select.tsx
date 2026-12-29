import { createVirtualizer, type Virtualizer } from '@ui-sdk/core'
import { matchRanges } from '@ui-sdk/core/text-match'
import { createAsyncOptions } from '@ui-sdk/react/async-options'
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
    type ListAnnouncement,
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
import {
    useEffect,
    useImperativeHandle,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react'
import type { KeyboardEvent, ReactNode, Ref, RefObject } from 'react'

import { choose, replacePlaceholders } from '../core/choice'
import type { SelectOption, TextContent } from '../core/contract'
import { ownValue } from '../core/object'
import { lcfirstPreservingAcronyms } from '../core/string'
import { FieldWrapper } from './field-wrapper'
import { Icon } from './icon'
import { withInputAttributes } from './input-attributes'
import { InputWrapper, inputClassName } from './input-wrapper'
import { OptionLabel } from './option-label'
import {
    type SelectControlProps,
    type SelectEntry,
    distinctOptions,
    flattenOptions,
    isGroup,
    plainLabel,
    toList,
    toSingle,
} from './select'
import { useLocalization } from './translations'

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
    optionsPage,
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
}: SelectControlProps) {
    const { t, lang = 'en' } = useLocalization()
    const { prefixActions, suffixActions } = wrapper?.slots ?? {}
    const inputWrapper = { ...affixes, prefixActions, suffixActions }
    const search = optionsPage ?? searchList
    const [open, setOpen] = useState(false)
    const [query, setQuery] = useState('')
    // Switching between a select and a combobox mounts a fresh search input.
    useEffect(() => {
        setQuery('')
    }, [multiple, searchable])
    const remoteQuery = search && searchable && query.trim() ? query : ''
    // Choosing another record in the open list must not discard its neighbors.
    // Other fields can change which records this source returns.
    const source = useMemo(() => {
        if (!open || !search) return
        if (!optionsPage) return formValues
        if (!formValues) return optionsPage
        return JSON.stringify({ ...formValues, [name]: undefined })
    }, [open, search, optionsPage, formValues, name])
    const selectedLabels = managesOptions && search ? optionLabels : undefined
    const paging = !!optionsPage
    // A new source or query must discard all pages, even if its first request fails.
    const loader = useMemo(
        () =>
            createAsyncOptions<SelectEntry[]>(
                async (text, { signal, page }) => {
                    if (!optionsPage)
                        return searchList
                            ? [await searchList(text, signal)]
                            : []

                    const result = await optionsPage(
                        text || null,
                        page + 1,
                        signal,
                    )
                    if (Array.isArray(result)) {
                        return searchable
                            ? [
                                  limitOptions(
                                      distinctOptions(result),
                                      optionsLimit,
                                  ),
                              ]
                            : [result]
                    }

                    // Schema methods enforce the current limit, which may depend on unsynced edits.
                    if (
                        !formValues &&
                        flattenOptions(result.options).length > optionsLimit
                    ) {
                        throw new Error(
                            'An option page cannot exceed optionsLimit.',
                        )
                    }
                    return { items: [result.options], hasMore: result.hasMore }
                },
                {
                    query: remoteQuery,
                    debounce:
                        Number.isFinite(searchDebounce) && searchDebounce >= 0
                            ? searchDebounce
                            : 1000,
                },
            ),
        [
            remoteQuery,
            source,
            selectedLabels,
            optionsLimit,
            searchDebounce,
            open,
            searchable,
        ],
    )
    const results = useSyncExternalStore(
        (notify) => loader.subscribe(notify),
        () => loader.getState(),
        () => loader.getState(),
    )
    useEffect(() => {
        if (!open) return
        if (remoteQuery) loader.setQuery(remoteQuery)
        else if (paging) loader.reload()
        return () => loader.cancel()
    }, [loader, open, remoteQuery, paging])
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
    // Cancel reads immediately, but keep the visible rows through the exit transition.
    const [closing, setClosing] = useState<{
        pages: typeof results.items
        query: string
    } | null>(null)
    const pages = closing?.pages ?? results.items
    const matches = paging
        ? joinGroups(distinctOptions(pages.flat()))
        : search
          ? query.trim()
              ? distinctOptions(pages[0] ?? [])
              : options
          : searchable
            ? matchOptions(options, query, searchLabels, searchValues)
            : options
    const entries =
        !paging &&
        searchable &&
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
    const virtualizer = useRef<Virtualizer>(null)
    const active = useRef(-1)
    const isOptionDisabled = (option: SelectOption) =>
        option.disabled ||
        (multiple &&
            maxSelected !== undefined &&
            choices.length >= maxSelected &&
            !choices.includes(option.value))
    const toItem = (option: SelectOption) => ({
        ...option,
        label: plainLabel(option.label),
        content: option.label,
        disabled: isOptionDisabled(option),
    })
    const root = {
        announcement: (change: ListAnnouncement) => {
            if (change.type === 'removed')
                return t(
                    'filament-forms::components.select.announcements.removed',
                    { label: change.label },
                )
            if (change.loading)
                return t(
                    'filament-forms::components.select.announcements.loading',
                )
            return change.count
                ? t('filament-forms::components.select.announcements.results', {
                      count: change.count,
                  })
                : t(
                      'filament-forms::components.select.announcements.no_results',
                  )
        },
        onOpenChange: (next: boolean) => {
            if (paging) setClosing(next ? null : { pages, query })
            setOpen(next)
        },
        onOpenChangeComplete: (next: boolean) => {
            if (!next) setClosing(null)
        },
        onHighlight: paging
            ? (
                  _value: unknown,
                  { index, event }: { index: number; event?: Event },
              ) => {
                  active.current = index
                  if (!event || event instanceof KeyboardEvent)
                      virtualizer.current?.scrollToIndex(index)
              }
            : undefined,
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
                      items: entry.options.map(toItem),
                  }
                : toItem(entry),
        ),
        required,
        itemToLabel: (chosen: string) => plainLabel(selectedLabel(chosen)),
        onValueChange: (next: string | string[] | null) => {
            const chosen = [next ?? []].flat()

            // The SDK clears a single select's query after the exit transition.
            // Don't restart page one when committing the choice changes the form.
            if (paging && !multiple) setQuery('')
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
    function maxItemsText(count: number) {
        if (maxSelected === undefined || count < maxSelected) return null

        const key = 'filament-forms::components.select.max_items_message'
        if (!maxItemsMessage || maxItemsMessage === t(key))
            return t(key, { count: maxSelected })

        return replacePlaceholders(choose(maxItemsMessage, maxSelected, lang), {
            count: maxSelected,
        })
    }
    const failed = results.status === 'error'
    const canPage = paging && open && results.status !== 'loading'
    // A sparse source can return a page with no new keys. Let the user continue
    // without fetching indefinitely if the source keeps repeating a page.
    const stalled =
        canPage &&
        !failed &&
        results.hasMore &&
        new Set(
            flattenOptions(pages.slice(0, -1).flat()).map(
                (option) => option.value,
            ),
        ).size === flatEntries.length
    const needsAction = canPage && (failed || stalled)
    const renderOptions = (
        entries: ListEntries,
        item: RenderItem,
        group: RenderGroup,
    ) =>
        paging && entries.length ? (
            <VirtualOptions
                key={closing?.query ?? query}
                entries={entries}
                item={item}
                group={group}
                active={active}
                ref={virtualizer}
                loadMore={
                    canPage && !needsAction && results.hasMore
                        ? () => loader.loadMore()
                        : undefined
                }
            />
        ) : (
            renderEntries(entries, item, group)
        )
    const selectList = (
        <SelectList className="fi-select-input-options-ctn">
            {(state) =>
                renderOptions(
                    state.items as ListEntries,
                    (item, index) => (
                        <SelectItem
                            key={item.value}
                            index={index}
                            value={item.value}
                            label={item.label}
                            disabled={item.disabled}
                            className="fi-select-input-option"
                        >
                            <OptionText item={item} />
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
    const pageAction = () =>
        results.hasMore ? loader.loadMore() : loader.reload()
    const handlePageKey = (event: KeyboardEvent) => {
        if (!paging || event.nativeEvent.isComposing) return
        // The SDK skips disabled choices, so a disabled tail can put the end
        // of the page beyond the keyboard's reach.
        const exhausted =
            event.key === 'ArrowDown' &&
            results.hasMore &&
            !failed &&
            active.current >=
                flatEntries.findLastIndex((option) => !isOptionDisabled(option))
        if (exhausted || (needsAction && event.key === 'PageDown')) {
            event.preventDefault()
            event.stopPropagation()
            if (canPage) pageAction()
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
                        (search && (failed || stalled))
                            ? null
                            : search && searchable && !remoteQuery
                              ? searchPrompt ||
                                t(
                                    'filament-forms::components.select.search_prompt',
                                )
                              : state.query
                                ? noSearchResultsMessage ||
                                  t(
                                      'filament-forms::components.select.no_search_results_message',
                                  )
                                : noOptionsMessage ||
                                  t(
                                      'filament-forms::components.select.no_options_message',
                                  )
                    }
                </Empty>
                {search && (
                    <div
                        className={paging ? 'fi-select-input-page' : undefined}
                    >
                        <Status
                            className={
                                results.status === 'loading' || failed
                                    ? 'fi-select-input-message'
                                    : 'fi-select-input-announcement'
                            }
                            dir="auto"
                        >
                            {({ loading, count }) => {
                                if (loading)
                                    return (
                                        searchingMessage ||
                                        (remoteQuery
                                            ? t(
                                                  'filament-forms::components.select.searching_message',
                                              )
                                            : t(
                                                  'filament-forms::components.select.loading_options',
                                              ))
                                    )
                                if (failed && !paging)
                                    return t(
                                        'filament-forms::components.select.error_message',
                                    )
                                if (needsAction)
                                    return (
                                        <>
                                            {failed
                                                ? remoteQuery
                                                    ? t(
                                                          'filament-forms::components.select.search_failed',
                                                      )
                                                    : t(
                                                          'filament-forms::components.select.load_failed',
                                                      )
                                                : t(
                                                      'filament-forms::components.select.no_new_matches',
                                                  )}
                                            <span className="fi-sr-only">
                                                {' '}
                                                {failed
                                                    ? t(
                                                          'filament-forms::components.select.actions.retry.description',
                                                      )
                                                    : t(
                                                          'filament-forms::components.select.actions.continue.description',
                                                      )}
                                            </span>
                                        </>
                                    )
                                if (!count) return null
                                const totals = {
                                    count,
                                    total: new Intl.NumberFormat('en').format(
                                        count,
                                    ),
                                }
                                if (results.hasMore)
                                    return t(
                                        'filament-forms::components.select.announcements.more_available',
                                        totals,
                                    )

                                return pages.length > 1
                                    ? t(
                                          'filament-forms::components.select.announcements.end_of_results',
                                          totals,
                                      )
                                    : t(
                                          'filament-forms::components.select.announcements.loaded',
                                          totals,
                                      )
                            }}
                        </Status>
                        {needsAction && (
                            <button
                                type="button"
                                className="fi-select-input-page-action"
                                tabIndex={-1}
                                aria-keyshortcuts="PageDown"
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={pageAction}
                            >
                                {failed
                                    ? t(
                                          'filament-forms::components.select.actions.retry.label',
                                      )
                                    : t(
                                          'filament-forms::components.select.actions.continue.label',
                                      )}
                                <kbd aria-hidden="true">
                                    {t(
                                        'filament-forms::components.select.page_down',
                                    )}
                                </kbd>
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
            {multiple && searchable ? (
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
                                                    aria-label={t(
                                                        'filament-forms::components.select.actions.remove_option.label',
                                                        {
                                                            label: plainLabel(
                                                                chosenLabel,
                                                            ),
                                                        },
                                                    )}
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
                                renderOptions(
                                    state.items as ListEntries,
                                    (item, index) => (
                                        <ComboboxItem
                                            key={item.value}
                                            index={index}
                                            value={item.value}
                                            label={item.label}
                                            disabled={item.disabled}
                                            className="fi-select-input-option"
                                        >
                                            <OptionText item={item} multiple />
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
                                                aria-label={t(
                                                    'filament-forms::components.select.actions.remove_option.label',
                                                    {
                                                        label: plainLabel(
                                                            chosenLabel,
                                                        ),
                                                    },
                                                )}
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
                        onKeyDownCapture={handlePageKey}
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
                                    aria-label={t(
                                        'filament-forms::components.select.actions.clear.label',
                                        {
                                            label: lcfirstPreservingAcronyms(
                                                label,
                                            ),
                                        },
                                    )}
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
                        {searchable && (
                            <SelectInput
                                className="fi-select-input-search-ctn"
                                aria-label={t(
                                    'filament-forms::components.select.search_label',
                                    { label: lcfirstPreservingAcronyms(label) },
                                )}
                                placeholder={t(
                                    'filament-forms::components.select.search_placeholder',
                                )}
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

type ListOption = SelectOption & { label: string; content: TextContent }

function OptionText({
    item,
    multiple,
}: {
    item: ListOption
    multiple?: boolean
}) {
    const ItemText = multiple ? ComboboxItemText : SelectItemText
    const label = (
        <ItemText>
            {typeof item.content === 'string'
                ? undefined
                : () => <OptionLabel label={item.content} />}
        </ItemText>
    )

    if (!item.description) return label

    return (
        <span>
            {label}
            <span className="fi-select-input-option-description">
                <OptionLabel label={item.description} />
            </span>
        </span>
    )
}

type ListGroup = { type: 'group'; label: string; items: ListOption[] }
type ListEntries = (ListOption | ListGroup)[]
type RenderItem = (option: ListOption, index?: number) => ReactNode
type RenderGroup = (
    label: string,
    children: ReactNode,
    firstValue: string,
) => ReactNode

function renderEntries(
    entries: ListEntries,
    item: RenderItem,
    group: RenderGroup,
) {
    return entries.map((entry) =>
        'type' in entry && entry.type === 'group'
            ? group(
                  entry.label,
                  entry.items.map((option) => item(option)),
                  entry.items[0].value,
              )
            : item(entry as ListOption),
    )
}

function VirtualOptions({
    entries,
    item,
    group,
    active,
    ref,
    loadMore,
}: {
    entries: ListEntries
    item: RenderItem
    group: RenderGroup
    active: RefObject<number>
    ref: Ref<Virtualizer>
    loadMore?: () => void
}) {
    // Measure a heading with its first option so SDK indexes always count choices.
    const rows = useMemo(
        () =>
            entries.flatMap<{ option: ListOption; section?: ListGroup }>(
                (entry) =>
                    'items' in entry
                        ? entry.items.map((option) => ({
                              option,
                              section: entry,
                          }))
                        : [{ option: entry }],
            ),
        [entries],
    )
    const [list] = useState(() => {
        const state = {
            count: rows.length,
            loadMore: undefined as typeof loadMore,
        }
        const virtual = createVirtualizer({
            count: () => state.count,
            estimate: () => 36,
            keep: () => [active.current],
            endThreshold: 1,
            // SDK `onLoadMore` deduplicates by count across queries and misses short, unscrollable pages.
            onEnd: () => state.loadMore?.(),
        })
        return {
            state,
            virtual,
            subscribe: (listener: () => void) => virtual.subscribe(listener),
        }
    })
    const { state, virtual } = list
    const visible = useSyncExternalStore(list.subscribe, () => virtual.items())
    const container = useRef<HTMLDivElement>(null)
    useLayoutEffect(() => {
        state.loadMore = loadMore
        state.count = rows.length
        virtual.refresh()
        return () => {
            state.loadMore = undefined
        }
    }, [state, virtual, rows.length, loadMore])
    useLayoutEffect(() => {
        const scroller = container.current!.parentElement!
        scroller.scrollTop = 0
        return virtual.connect(scroller)
    }, [virtual])
    useImperativeHandle(ref, () => virtual, [virtual])

    const children: ReactNode[] = []
    let currentGroup: ListGroup | undefined
    let sectionRows: ReactNode[] = []
    for (const { index, start } of visible) {
        const row = rows[index]
        if (!row) continue
        const { option, section } = row
        const element = (
            <div
                key={option.value}
                className="fi-select-input-row"
                style={{ top: start }}
                ref={(element) => virtual.measure(index, element)}
            >
                {section && section.items[0] === option && (
                    <div aria-hidden="true" className="fi-dropdown-header">
                        {section.label}
                    </div>
                )}
                {item(option, index)}
            </div>
        )
        if (!section) {
            children.push(element)
            continue
        }
        if (section !== currentGroup) {
            currentGroup = section
            sectionRows = []
            children.push(
                group(section.label, sectionRows, section.items[0].value),
            )
        }
        sectionRows.push(element)
    }
    return (
        <div
            ref={container}
            className="fi-select-input-window"
            style={{ height: virtual.size() }}
        >
            {children}
        </div>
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
