import { Button as ButtonRoot } from '@ui-sdk/react/button'
import {
    Pagination,
    PaginationEllipsis,
    PaginationItem,
    PaginationLink,
    PaginationList,
    PaginationNext,
    PaginationPrevious,
} from '@ui-sdk/react/pagination'
import {
    Popover,
    PopoverContent,
    PopoverTitle,
    PopoverTrigger,
} from '@ui-sdk/react/popover'
import { Fragment, useContext, useLayoutEffect, useRef, useState } from 'react'

import type {
    FieldProps,
    FormValue,
    SchemaComponent,
    SelectFieldProps,
    TableProps,
    TextColumnProps,
} from '../core/contract'
import { ownValue } from '../core/object'
import { Badge } from './badge'
import { Button } from './button'
import { useComponentColor } from './colors'
import { useComponentMethod } from './component-methods'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { FormContext } from './form'
import { hasValidationErrors, refused } from './form-updates'
import { Icon } from './icon'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { LocalFields } from './local-fields'
import { MethodError } from './method-error'
import { denied } from './realtime'
import {
    RefuseRefreshContext,
    RefreshNotice,
    Schema,
    useSchemaVisibility,
} from './schema'
import { fieldNames, shownValues } from './schema-values'
import { flattenOptions, plainLabel, Select } from './select'
import { ListTabs } from './tabs'
import { textColors } from './text'

export function TextColumn({
    state,
    items,
    badge,
    color,
    icon,
}: TextColumnProps) {
    const reference = useComponentColor(badge ? null : color, textColors)

    if (items) {
        return (
            <span
                className={
                    badge ? 'fi-ta-text fi-ta-text-has-badges' : 'fi-ta-text'
                }
            >
                {items
                    .filter(({ state }) => state !== null && state !== '')
                    .map((item, index) => (
                        <Fragment key={index}>
                            {!badge && index > 0 && ', '}
                            <TextColumn {...item} badge={badge} />
                        </Fragment>
                    ))}
            </span>
        )
    }

    if (state === null || state === '') return null

    const content = (
        <>
            {icon && <Icon name={icon} className="fi-icon-before" size="sm" />}
            <span dir="auto">{String(state)}</span>
        </>
    )

    return (
        <span ref={reference} className="fi-ta-text fi-ta-text-item">
            {badge ? (
                <Badge color={color ?? 'primary'}>{content}</Badge>
            ) : (
                content
            )}
        </span>
    )
}

type Filters = Record<string, FormValue>
type Selection = Pick<TableProps, 'cursor' | 'sort' | 'direction'> & {
    page?: number
    perPage?: number
    tab?: string
    /** Omitted filters ask the server for the table's defaults. */
    filters?: Filters
}

const emptyFilters: Filters = {}

function fields(value: FormValue | undefined): Filters {
    return value && typeof value === 'object' && !Array.isArray(value)
        ? value
        : emptyFilters
}

function removeFilter(values: Filters, name: string, field: string | null) {
    const next = { ...values }
    if (field === null) {
        delete next[name]
    } else {
        const remaining = { ...fields(ownValue(values, name)) }
        delete remaining[field]
        if (Object.keys(remaining).length) next[name] = remaining
        else delete next[name]
    }
    return next
}

function TableFilters({
    componentKey,
    schema,
    forms = {},
    drafts,
    indicators = [],
    errors,
    applied,
    resetVersion,
    loading,
    apply,
    reset,
}: {
    componentKey: string
    schema: SchemaComponent[]
    forms: TableProps['filterForms']
    drafts: TableProps['filterDrafts']
    indicators: TableProps['filterIndicators']
    errors: MethodError['errors']
    applied: Filters
    resetVersion: number
    loading: boolean
    apply: (filters: Filters) => void
    reset: () => void
}) {
    const [open, setOpen] = useState(false)
    const trigger = useRef<HTMLButtonElement>(null)
    const [values, setValues] = useState(() => ({ ...drafts, ...applied }))
    const [shownReset, setShownReset] = useState(resetVersion)
    // After a reset, show the defaults the server restored, including invalid ones.
    if (shownReset !== resetVersion) {
        setShownReset(resetVersion)
        setValues({ ...drafts, ...applied })
    }
    const shown = shownValues(values, fieldNames(schema))

    useLayoutEffect(() => {
        if (errors) setOpen(true)
    }, [errors])

    function renderFields(components: SchemaComponent[], name?: string) {
        const data = name ? fields(ownValue(values, name)) : values
        const prefix = name
            ? `arguments.filters.${name}.`
            : 'arguments.filters.'
        return (
            <LocalFields
                key={name}
                schema={components}
                componentKey={name ? `${componentKey}.${name}` : componentKey}
                submitting={loading}
                values={data}
                errors={errors}
                errorPrefix={prefix}
                setValue={(field, value) => {
                    setValues((current) =>
                        name
                            ? {
                                  ...current,
                                  [name]: {
                                      ...fields(ownValue(current, name)),
                                      [field]: value,
                                  },
                              }
                            : { ...current, [field]: value },
                    )
                    return undefined
                }}
            />
        )
    }

    function remove(name: string, field: string | null = null) {
        // Only custom filter forms have independently removable fields.
        if (!Object.hasOwn(forms, name)) field = null
        setValues((draft) => removeFilter(draft, name, field))
        trigger.current?.focus()
        apply(removeFilter(applied, name, field))
    }

    function applyDraft() {
        const next = { ...shown }
        for (const [name, components] of Object.entries(forms)) {
            const data = shownValues(
                fields(ownValue(values, name)),
                fieldNames(components),
            )
            if (
                Object.values(data).some(
                    (value) =>
                        value !== null && value !== '' && value !== false,
                )
            )
                next[name] = data
        }
        applyFilters(next)
    }

    function applyFilters(filters: Filters) {
        setOpen(false)
        apply(
            Object.fromEntries(
                Object.entries(filters).filter(
                    ([, value]) => value !== null && value !== '',
                ),
            ),
        )
    }

    const badges = [...indicators]
    for (const field of schema) {
        if (field.hidden) continue
        const { name, label, options } = field.props as FieldProps &
            Partial<SelectFieldProps>
        const value = ownValue(applied, name)
        if (typeof value !== 'string') continue
        const option =
            options &&
            flattenOptions(options).find((option) => option.value === value)
        badges.push({
            filter: name,
            label: `${label}: ${option ? plainLabel(option.label) : value}`,
            removable: true,
            removeField: null,
            color: null,
        })
    }
    // List the badges in the order of their filters in the popover.
    const order = [...fieldNames(schema), ...Object.keys(forms)]
    badges.sort((a, b) => order.indexOf(a.filter) - order.indexOf(b.filter))

    return (
        <div className="fi-ta-header-toolbar">
            {badges.length > 0 && (
                <div className="fi-ta-filter-indicators">
                    {badges.map(
                        (
                            { filter, label, removable, removeField, color },
                            index,
                        ) =>
                            removable ? (
                                <Button
                                    key={`${filter}:${removeField}:${index}`}
                                    variant="badge"
                                    color={color ?? undefined}
                                    aria-label={`Remove filter ${label}`}
                                    disabled={loading}
                                    onClick={() => remove(filter, removeField)}
                                >
                                    <bdi>{label}</bdi>
                                    <Icon
                                        alias="badge.delete-button"
                                        size="sm"
                                        fallback="×"
                                    />
                                </Button>
                            ) : (
                                <Badge
                                    key={`${filter}:${removeField}:${index}`}
                                    color={color ?? 'primary'}
                                >
                                    <bdi>{label}</bdi>
                                </Badge>
                            ),
                    )}
                </div>
            )}
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger
                    ref={trigger}
                    disabled={loading}
                    focusableWhenDisabled
                    render={<Button color="gray" />}
                >
                    <Icon alias="tables::actions.filter" size="sm" />
                    Filters
                </PopoverTrigger>
                <PopoverContent
                    className="fi-ta-filters-dropdown"
                    keepMounted
                    align="end"
                    sideOffset={8}
                    collisionPadding={12}
                >
                    <div className="fi-ta-filters">
                        <PopoverTitle className="fi-ta-filters-heading">
                            Filters
                        </PopoverTitle>
                        {schema.length > 0 && renderFields(schema)}
                        {Object.entries(forms).map(([name, components]) =>
                            renderFields(components, name),
                        )}
                        <div className="fi-ta-filters-actions-ctn">
                            <Button
                                color="gray"
                                disabled={loading}
                                focusableWhenDisabled
                                onClick={() => {
                                    setOpen(false)
                                    reset()
                                }}
                            >
                                Reset
                            </Button>
                            <Button
                                disabled={loading}
                                focusableWhenDisabled
                                onClick={applyDraft}
                            >
                                Apply filters
                            </Button>
                        </div>
                    </div>
                </PopoverContent>
            </Popover>
        </div>
    )
}

function TablePagination({
    componentKey,
    table,
    loading,
    load,
}: {
    componentKey: string
    table: TableProps
    loading: boolean
    load: (change: Partial<Selection>) => void
}) {
    const { perPage, paginationPageOptions, records } = table
    const label = `Pagination for ${componentKey}`
    const navigation = useRef<HTMLElement>(null)
    const focused = useRef<HTMLElement | null>(null)

    useLayoutEffect(() => {
        // At either end of the list the button that loaded the page disappears.
        if (focused.current && !focused.current.isConnected) {
            focused.current = null
            if (document.activeElement === document.body) {
                navigation.current?.querySelector('button')?.focus()
            }
        }
    }, [table])

    const size = paginationPageOptions.length > 1 && (
        <div className="fi-pagination-records-per-page-select-ctn">
            <Select
                label="Per page"
                name="perPage"
                wrapper={{ hiddenLabel: true }}
                prefix="Per page"
                extraInputAttributes={{ form: '' }}
                selectablePlaceholder={false}
                disabled={loading}
                options={paginationPageOptions.map((size) => ({
                    label: String(size),
                    value: String(size),
                }))}
                value={String(perPage)}
                onValueChange={(value) => load({ perPage: Number(value) })}
            />
        </div>
    )

    if (!('total' in table)) {
        const previous =
            'page' in table
                ? table.page > 1 && { page: table.page - 1 }
                : table.previousCursor && { cursor: table.previousCursor }
        const next =
            'page' in table
                ? table.hasMore && { page: table.page + 1 }
                : table.nextCursor && { cursor: table.nextCursor }

        if (!previous && !next && !size) return null

        return (
            <nav
                ref={navigation}
                className="fi-pagination fi-simple"
                aria-label={label}
                onFocus={(event) => (focused.current = event.target)}
                onBlur={() => (focused.current = null)}
            >
                {previous && (
                    <Button
                        color="gray"
                        className="fi-pagination-previous-btn"
                        disabled={loading}
                        focusableWhenDisabled
                        onClick={() => load(previous)}
                    >
                        <Icon
                            alias="pagination.previous-button"
                            size="sm"
                            fallback="‹"
                        />
                        Previous
                    </Button>
                )}
                {size}
                {next && (
                    <Button
                        color="gray"
                        className="fi-pagination-next-btn"
                        disabled={loading}
                        focusableWhenDisabled
                        onClick={() => load(next)}
                    >
                        Next
                        <Icon
                            alias="pagination.next-button"
                            size="sm"
                            fallback="›"
                        />
                    </Button>
                )}
            </nav>
        )
    }

    const { page, total } = table
    const offset = (page - 1) * perPage
    // Keep Previous available when records disappeared since the last request.
    const pageCount = Math.max(page, Math.ceil(total / perPage))

    return (
        <Pagination
            className="fi-pagination"
            aria-label={label}
            page={page}
            pageCount={pageCount}
            disabled={loading}
            onPageChange={(page) => load({ page })}
        >
            <span className="fi-pagination-overview" role="status">
                {records.length > 0 &&
                    `Showing ${offset + 1} to ${offset + records.length} of `}
                {total} {total === 1 ? 'result' : 'results'}
            </span>
            {size}
            {pageCount > 1 && (
                <PaginationList className="fi-pagination-items">
                    {({ items }) => (
                        <>
                            <PaginationItem className="fi-pagination-item">
                                <PaginationPrevious
                                    className="fi-pagination-item-btn"
                                    aria-label="Previous"
                                >
                                    <Icon
                                        alias="pagination.previous-button"
                                        size="sm"
                                        fallback="‹"
                                    />
                                </PaginationPrevious>
                            </PaginationItem>
                            <PaginationItem className="fi-pagination-page-count">
                                <bdi dir="ltr">
                                    {page} / {pageCount}
                                </bdi>
                            </PaginationItem>
                            {items.map((item) => (
                                <PaginationItem
                                    key={item}
                                    className="fi-pagination-item"
                                >
                                    {typeof item === 'number' ? (
                                        <PaginationLink
                                            className="fi-pagination-item-btn"
                                            page={item}
                                        />
                                    ) : (
                                        <PaginationEllipsis />
                                    )}
                                </PaginationItem>
                            ))}
                            <PaginationItem className="fi-pagination-item">
                                <PaginationNext
                                    className="fi-pagination-item-btn"
                                    aria-label="Next"
                                >
                                    <Icon
                                        alias="pagination.next-button"
                                        size="sm"
                                        fallback="›"
                                    />
                                </PaginationNext>
                            </PaginationItem>
                        </>
                    )}
                </PaginationList>
            )}
        </Pagination>
    )
}

export function Table({
    componentKey,
    initial,
    schema,
    retry,
}: {
    componentKey: string
    initial: TableProps
    schema: SchemaComponent[]
    retry?: () => Promise<void>
}) {
    const { read } = useComponentMethod(componentKey)
    const errorNotifications = useContext(ErrorNotificationsContext)
    const form = useContext(FormContext)
    const isVisible = useSchemaVisibility()
    const [loaded, setLoaded] = useState<TableProps | null>(null)
    const [filters, setFilters] = useState(
        initial.appliedFilters ?? emptyFilters,
    )
    const [filterErrors, setFilterErrors] = useState<MethodError['errors']>()
    const [filterResets, setFilterResets] = useState(0)
    const [status, setStatus] = useState('')
    const [stale, setStale] = useState<Selection>()
    const refuseRefresh = useContext(RefuseRefreshContext)
    const request = useRef<AbortController | null>(null)
    const refreshing = useRef(false)
    const queued = useRef(false)
    const wanted = useRef<Selection | null>(null)
    const shownKey = useRef(componentKey)
    const loading = !!status
    const table = loaded ?? initial
    const emptyState = form ? schema : (table.emptyState ?? schema)

    useLayoutEffect(
        () => () => {
            request.current?.abort()
            request.current = null
            refreshing.current = queued.current = false
        },
        [componentKey, form?.resetVersion],
    )

    // Scoping IDs in a repeater copies the props, but only a new server
    // render replaces the initial records array. A new render or a form reset
    // reloads the selection the user chose instead of resetting it, so the
    // records and the form's empty state slot stay current.
    useLayoutEffect(() => {
        // Let a slow automatic read finish under continuous writes.
        if (refreshing.current) {
            queued.current = true
            return
        }
        request.current?.abort()
        request.current = null
        const selection =
            shownKey.current === componentKey ? wanted.current : null
        shownKey.current = componentKey
        setStale(undefined)
        setStatus('')

        // Inertia can restore the original records under a URL changed by a tab switch.
        if (!selection && initial.tabs) {
            const tab = new URLSearchParams(window.location.search).get('tab')
            if (
                tab &&
                tab !== initial.activeTab &&
                initial.tabs.some((item) => item.key === tab)
            ) {
                void requestRecords({
                    tab,
                    page: 1,
                    sort: null,
                    direction: 'asc',
                })
                return
            }
        }

        if (
            selection &&
            (Object.keys(selection.filters ?? emptyFilters).length ||
                Object.keys(initial.appliedFilters ?? {}).length ||
                selection.page !==
                    ('page' in initial ? initial.page : undefined) ||
                selection.cursor !== initial.cursor ||
                selection.tab !== initial.activeTab ||
                selection.perPage !== initial.perPage ||
                selection.sort !== initial.sort ||
                selection.direction !== initial.direction)
        ) {
            void requestRecords(selection, undefined, true)
        } else {
            showInitial()
        }
    }, [componentKey, initial.records, form?.resetVersion])

    const { cursor, perPage, sort, direction, columns, records } = table
    const page = 'page' in table ? table.page : undefined
    const selection = {
        filters,
        sort,
        direction,
        page,
        cursor,
        perPage,
        tab: table.activeTab,
    }

    function showInitial() {
        wanted.current = null
        setLoaded(null)
        setFilters(initial.appliedFilters ?? emptyFilters)
    }

    async function requestRecords(
        next: Selection,
        key?: string,
        reloading = false,
    ) {
        const interrupted = refreshing.current
        if (request.current) {
            if (!interrupted || reloading) return
            request.current.abort()
            queued.current = false
        }
        const controller = new AbortController()
        request.current = controller
        refreshing.current = reloading && !form
        const { signal } = controller
        const finishSlotRead =
            key === undefined ? form?.beginSlotRead() : undefined
        let slot: SchemaComponent | undefined
        let rejected = false
        const previous = wanted.current
        if (key === undefined) wanted.current = next
        if (!refreshing.current)
            setStatus(
                key === undefined ? 'Loading records…' : 'Opening record…',
            )
        setFilterErrors(undefined)

        const switching =
            key === undefined && next.tab !== table.activeTab && !reloading

        async function readPage() {
            if (key !== undefined)
                return read('openRecord', { ...next, key }, signal)
            const readSignal = refreshing.current
                ? AbortSignal.any([signal, AbortSignal.timeout(15000)])
                : signal

            // A named list can restrict the selections offered by the previous tab.
            while (true) {
                try {
                    return await read('getRecords', next, readSignal)
                } catch (error) {
                    if (
                        !switching ||
                        !(error instanceof MethodError) ||
                        error.status !== 422
                    )
                        throw error
                    const previous = next
                    for (const field of Object.keys(error.errors ?? {})) {
                        if (field === 'arguments.sort' && next.sort !== null) {
                            next = { ...next, sort: null, direction: 'asc' }
                        } else if (
                            field === 'arguments.perPage' &&
                            next.perPage !== undefined
                        ) {
                            next = { ...next, perPage: undefined }
                        } else if (field.startsWith('arguments.filters.')) {
                            const path = field.slice(
                                'arguments.filters.'.length,
                            )
                            const name = Object.keys(next.filters ?? {}).find(
                                (key) =>
                                    key === path || path.startsWith(`${key}.`),
                            )
                            if (!name) continue
                            const filters = { ...next.filters }
                            delete filters[name]
                            next = { ...next, filters }
                        }
                    }
                    if (previous === next) throw error
                }
            }
        }

        try {
            const response = await readPage()
            if (signal.aborted) return
            const { result } = response
            rejected = Boolean(
                response.outcome || hasValidationErrors(response) || !result,
            )
            if (rejected) throw new Error()

            if (key === undefined) {
                const page = result as TableProps
                if (
                    page.activeTab !== undefined &&
                    page.activeTab !== table.activeTab
                ) {
                    const url = new URL(window.location.href)
                    url.searchParams.set('tab', page.activeTab)
                    window.history.replaceState(window.history.state, '', url)
                }
                slot = page.emptyState?.[0]
                const applied =
                    page.appliedFilters ?? next.filters ?? emptyFilters
                if (!queued.current)
                    wanted.current = {
                        ...next,
                        page: 'page' in page ? page.page : undefined,
                        cursor: page.cursor,
                        perPage: page.perPage,
                        filters: applied,
                    }
                setStale(undefined)
                setLoaded(page)
                setFilters(applied)
                if (!next.filters || switching)
                    setFilterResets((count) => count + 1)
            } else {
                if (typeof result !== 'string' || !isSafeUrl(result))
                    throw new Error()
                window.location.assign(result)
            }
        } catch (error) {
            if (signal.aborted) return
            if (
                (reloading || interrupted) &&
                key === undefined &&
                denied(error) &&
                refuseRefresh
            ) {
                queued.current = false
                refuseRefresh(componentKey)
                return
            }
            if (
                reloading &&
                !form &&
                !rejected &&
                (!refused(error) ||
                    (error instanceof MethodError && error.status >= 500))
            ) {
                setStale(next)
                return
            }
            if (reloading) showInitial()
            else {
                wanted.current = previous
                if (interrupted && previous) setStale(previous)
            }
            if (
                !reloading &&
                error instanceof MethodError &&
                Object.keys(error.errors ?? {}).some((name) =>
                    name.startsWith('arguments.filters.'),
                )
            ) {
                setFilterErrors(error.errors)
                return
            }
            if (!reloading || !(rejected || refused(error)))
                notifyRequestFailure(
                    errorNotifications,
                    error instanceof MethodError ? error.status : undefined,
                    {
                        title:
                            key === undefined
                                ? 'Could not load records. Try again.'
                                : 'Could not open this record. Try again.',
                    },
                )
        } finally {
            finishSlotRead?.(slot)
            if (!signal.aborted) {
                request.current = null
                refreshing.current = false
                setStatus('')
                if (queued.current) {
                    queued.current = false
                    if (wanted.current)
                        void requestRecords(wanted.current, undefined, true)
                }
            }
        }
    }

    function load(change: Partial<Selection>) {
        void requestRecords({
            ...selection,
            cursor: undefined,
            page: page === undefined ? undefined : 1,
            ...change,
        })
    }

    const headings = columns.map(({ name, label, sortable }) => {
        const order = sort === name ? direction : null
        const nextSort = () =>
            load({
                sort: order === 'desc' ? null : name,
                direction: order === 'asc' ? 'desc' : 'asc',
            })

        return (
            <th
                key={name}
                className="fi-ta-header-cell"
                scope="col"
                aria-sort={
                    order === 'asc'
                        ? 'ascending'
                        : order === 'desc'
                          ? 'descending'
                          : undefined
                }
            >
                {sortable ? (
                    <ButtonRoot
                        className="fi-ta-header-cell-sort-btn"
                        disabled={loading}
                        focusableWhenDisabled
                        onClick={nextSort}
                    >
                        {label}
                        <Icon
                            alias={
                                order
                                    ? `tables::header-cell.sort-${order}-button`
                                    : 'tables::header-cell.sort-button'
                            }
                            size="sm"
                        />
                    </ButtonRoot>
                ) : (
                    label
                )}
            </th>
        )
    })

    const rows = records.map(({ key, cells }) => (
        <tr
            key={key}
            className={
                table.hasRecordUrl ? 'fi-ta-row fi-clickable' : 'fi-ta-row'
            }
        >
            {columns.map(({ name }, index) => {
                const cell = <Schema schema={[cells[index]]} unwrapped />
                return (
                    <td key={name} className="fi-ta-cell">
                        {table.hasRecordUrl && index === 0 ? (
                            <ButtonRoot
                                className="fi-ta-col"
                                disabled={loading}
                                focusableWhenDisabled
                                onClick={() => requestRecords(selection, key)}
                            >
                                <span className="fi-sr-only">
                                    Open record:{' '}
                                </span>
                                {cell}
                            </ButtonRoot>
                        ) : (
                            <div className="fi-ta-col">{cell}</div>
                        )}
                    </td>
                )
            })}
        </tr>
    ))

    const retryRead =
        retry ?? (stale && (() => requestRecords(stale, undefined, true)))

    return (
        <div
            {...withAttributes(initial.extraAttributes, { className: 'fi-ta' })}
        >
            {table.tabs && table.activeTab !== undefined && (
                <ListTabs
                    componentKey={componentKey}
                    tabs={table.tabs}
                    activeTab={table.activeTab}
                    loading={loading}
                    select={(tab) => load({ tab })}
                />
            )}
            <div className="fi-ta-ctn">
                {retryRead && <RefreshNotice retry={retryRead} />}
                {(table.filters.length > 0 || table.filterForms) && (
                    <TableFilters
                        key={componentKey}
                        componentKey={componentKey}
                        schema={table.filters}
                        forms={table.filterForms}
                        drafts={table.filterDrafts}
                        indicators={table.filterIndicators}
                        errors={filterErrors}
                        applied={filters}
                        resetVersion={filterResets}
                        loading={loading}
                        apply={(filters) => load({ filters })}
                        reset={() => load({ filters: undefined })}
                    />
                )}
                <div className="fi-ta-table-loading-ctn" role="status">
                    {status && <span className="fi-sr-only">{status}</span>}
                </div>
                <div className="fi-ta-content-ctn" aria-busy={loading}>
                    <table className="fi-ta-table" aria-label={componentKey}>
                        <thead>
                            <tr>{headings}</tr>
                        </thead>
                        <tbody className="fi-ta-records">{rows}</tbody>
                    </table>
                </div>
                {!records.length &&
                    emptyState.some(
                        (slot) =>
                            isVisible(slot) && slot.schema?.some(isVisible),
                    ) && (
                        <div className="fi-ta-empty-state" role="status">
                            <Schema schema={emptyState} unwrapped />
                        </div>
                    )}
                {table.paginationPageOptions.length > 0 &&
                    (records.length > 0 || (page ?? 1) > 1 || cursor) && (
                        <TablePagination
                            componentKey={componentKey}
                            table={table}
                            loading={loading}
                            load={load}
                        />
                    )}
            </div>
        </div>
    )
}
