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
import { useContext, useLayoutEffect, useRef, useState } from 'react'

import type {
    FieldProps,
    FormValue,
    SchemaComponent,
    SelectFieldProps,
    TableProps,
    TextColumnProps,
} from '../core/contract'
import { ownValue } from '../core/object'
import { Button } from './button'
import { useComponentMethod } from './component-methods'
import { FormContext, LocalFieldContext } from './form'
import { hasValidationErrors, refused } from './form-updates'
import { Icon } from './icon'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'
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

export function TextColumn({ state }: TextColumnProps) {
    return (
        <span className="fi-ta-text fi-ta-text-item" dir="auto">
            {state === null ? null : String(state)}
        </span>
    )
}

type Filters = Record<string, FormValue>
type Selection = Pick<TableProps, 'page' | 'perPage' | 'sort' | 'direction'> & {
    filters: Filters
}

const emptyFilters: Filters = {}

// A local field also needs to stay out of a surrounding HTML form's submission.
function filterField(node: SchemaComponent): SchemaComponent {
    if (node.hidden) return node
    const { extraInputAttributes } = node.props as Partial<FieldProps>

    return {
        ...node,
        props: {
            ...node.props,
            extraInputAttributes: { ...extraInputAttributes, form: '' },
        },
    }
}

function TableFilters({
    componentKey,
    schema,
    applied,
    loading,
    apply,
}: {
    componentKey: string
    schema: SchemaComponent[]
    applied: Filters
    loading: boolean
    apply: (filters: Filters) => void
}) {
    const [open, setOpen] = useState(false)
    const trigger = useRef<HTMLButtonElement>(null)
    const [values, setValues] = useState(emptyFilters)
    const shown = shownValues(values, fieldNames(schema))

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

    return (
        <div className="fi-ta-header-toolbar">
            {Object.keys(applied).length > 0 && (
                <div className="fi-ta-filter-indicators">
                    {schema.map((field) => {
                        if (field.hidden) return null
                        const { name, label, options } =
                            field.props as FieldProps &
                                Partial<SelectFieldProps>
                        const value = ownValue(applied, name)
                        if (typeof value !== 'string') return null
                        const option =
                            options &&
                            flattenOptions(options).find(
                                (option) => option.value === value,
                            )
                        const text = `${label}: ${option ? plainLabel(option.label) : value}`

                        return (
                            <Button
                                key={name}
                                variant="badge"
                                aria-label={`Remove filter ${text}`}
                                disabled={loading}
                                onClick={() => {
                                    const next = { ...applied }
                                    delete next[name]
                                    setValues((draft) => ({
                                        ...draft,
                                        [name]: null,
                                    }))
                                    trigger.current?.focus()
                                    apply(next)
                                }}
                            >
                                <bdi>{text}</bdi>
                                <Icon
                                    alias="badge.delete-button"
                                    size="sm"
                                    fallback="×"
                                />
                            </Button>
                        )
                    })}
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
                        <FormContext.Provider value={null}>
                            <LocalFieldContext.Provider
                                value={{
                                    componentKey,
                                    submitting: loading,
                                    values,
                                    shownValues: shown,
                                    errors: {},
                                    setValue(name, value) {
                                        setValues((current) => ({
                                            ...current,
                                            [name]: value,
                                        }))
                                        return undefined
                                    },
                                }}
                            >
                                <Schema schema={schema.map(filterField)} />
                            </LocalFieldContext.Provider>
                        </FormContext.Provider>
                        <div className="fi-ta-filters-actions-ctn">
                            <Button
                                color="gray"
                                disabled={loading}
                                focusableWhenDisabled
                                onClick={() => {
                                    setValues(emptyFilters)
                                    applyFilters(emptyFilters)
                                }}
                            >
                                Reset
                            </Button>
                            <Button
                                disabled={loading}
                                focusableWhenDisabled
                                onClick={() => applyFilters(shown)}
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
    const { page, perPage, total, paginationPageOptions, records } = table
    const offset = (page - 1) * perPage
    // Keep Previous available when records disappeared since the last request.
    const pageCount = Math.max(page, Math.ceil(total / perPage))

    return (
        <Pagination
            className="fi-pagination"
            aria-label={`Pagination for ${componentKey}`}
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
            {paginationPageOptions.length > 1 && (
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
                        onValueChange={(value) =>
                            load({ perPage: Number(value) })
                        }
                    />
                </div>
            )}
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
    const form = useContext(FormContext)
    const isVisible = useSchemaVisibility()
    const [loaded, setLoaded] = useState<TableProps | null>(null)
    const [filters, setFilters] = useState(emptyFilters)
    const [status, setStatus] = useState('')
    const [error, setError] = useState('')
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
        setError('')

        if (
            selection &&
            (Object.keys(selection.filters).length ||
                selection.page !== initial.page ||
                selection.perPage !== initial.perPage ||
                selection.sort !== initial.sort ||
                selection.direction !== initial.direction)
        ) {
            void requestRecords(selection, undefined, true)
        } else {
            showInitial()
        }
    }, [componentKey, initial.records, form?.resetVersion])

    const { page, perPage, sort, direction, columns, records } = table
    const selection = { filters, sort, direction, page, perPage }

    function showInitial() {
        wanted.current = null
        setLoaded(null)
        setFilters(emptyFilters)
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
        setError('')

        try {
            const response =
                key === undefined
                    ? await read(
                          'getRecords',
                          next,
                          refreshing.current
                              ? AbortSignal.any([
                                    signal,
                                    AbortSignal.timeout(15000),
                                ])
                              : signal,
                      )
                    : await read('openRecord', { ...next, key }, signal)
            if (signal.aborted) return
            const { result } = response
            rejected = Boolean(
                response.outcome || hasValidationErrors(response) || !result,
            )
            if (rejected) throw new Error()

            if (key === undefined) {
                const page = result as TableProps
                slot = page.emptyState?.[0]
                if (!queued.current)
                    wanted.current = { ...next, page: page.page }
                setStale(undefined)
                setLoaded(page)
                setFilters(next.filters)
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
            if (!reloading || !(rejected || refused(error)))
                setError(
                    key === undefined
                        ? 'Could not load records. Try again.'
                        : 'Could not open this record. Try again.',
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
        void requestRecords({ ...selection, page: 1, ...change })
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
            <div className="fi-ta-ctn">
                {retryRead && <RefreshNotice retry={retryRead} />}
                {table.filters.length > 0 && (
                    <TableFilters
                        key={componentKey}
                        componentKey={componentKey}
                        schema={table.filters}
                        applied={filters}
                        loading={loading}
                        apply={(filters) => load({ filters })}
                    />
                )}
                <div className="fi-ta-table-loading-ctn" role="status">
                    {status && <span className="fi-sr-only">{status}</span>}
                </div>
                {error && (
                    <div className="fi-ta-error" role="alert">
                        {error}
                    </div>
                )}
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
                    (table.total > 0 || page > 1) && (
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
