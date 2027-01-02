import { announce } from '@ui-sdk/core'
import { Button as ButtonRoot } from '@ui-sdk/react/button'
import { Checkbox } from '@ui-sdk/react/checkbox'
import {
    Collapsible,
    CollapsiblePanel,
    CollapsibleTrigger,
} from '@ui-sdk/react/collapsible'
import { Input } from '@ui-sdk/react/input'
import {
    Popover,
    PopoverContent,
    PopoverTitle,
    PopoverTrigger,
} from '@ui-sdk/react/popover'
import {
    type ReactNode,
    type Ref,
    type RefObject,
    useContext,
    useId,
    useImperativeHandle,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from 'react'

import type {
    ActionProps,
    AgentTableChange,
    BulkActionResult,
    ColorColumnProps,
    FieldProps,
    FormValue,
    HeadingLevel,
    MethodResponse,
    SchemaComponent,
    SelectFieldProps,
    TableFiltersProps,
    TableProps,
    TextColumnItem,
    TextColumnProps,
    TextContent,
    TextEntryItem,
} from '../core/contract'
import { sameValue } from '../core/expression'
import { ownValue } from '../core/object'
import { ButtonScope } from './action'
import { notifyError } from './action-effects'
import { actionAttributes, actionTrigger, withBadge } from './action-trigger'
import { type AgentTable, AgentWorkspaceContext } from './agent-context'
import {
    describeFilter,
    describeSort,
    filterControl,
    sortChoices,
} from './agent-table'
import { Badge } from './badge'
import { Button } from './button'
import {
    callMethod,
    EmbeddedSchemaContext,
    MethodsUrlContext,
} from './call-method'
import { CheckboxMark } from './checkbox'
import { ColumnManager, columnState, type ColumnState } from './column-manager'
import { useComponentMethod } from './component-methods'
import { colorColumnLabel } from './color-column'
import { CellContext, useEditableRow } from './editable-column'
import { EmptyState } from './empty-state'
import {
    ErrorNotificationsContext,
    notifyRequestFailure,
} from './error-notifications'
import { FormContext, type FormTransport, useFieldState } from './form'
import { FormTargetsContext } from './form-targets'
import { hasValidationErrors, refused, RequestQueue } from './form-updates'
import { gridStyle } from './grid'
import { Icon } from './icon'
import { isSafeUrl } from './infolists/entry'
import { withAttributes } from './input-attributes'
import { inputClassName, InputWrapper } from './input-wrapper'
import { LocalFields } from './local-fields'
import { isMethodResponse, MethodError } from './method-error'
import { Modal, modalFieldSelector } from './modal'
import { OptionLabel } from './option-label'
import { getPageState, setPageState } from './page-state'
import { Pagination } from './pagination'
import { denied } from './realtime'
import { sanitizeRichContent, useInlineContent } from './rich-content'
import { countRules, type Rule } from './rule-builder'
import {
    RefuseRefreshContext,
    RefreshNotice,
    Schema,
    useActionLayout,
    useSchemaVisibility,
} from './schema'
import { componentProps, fieldNames, shownValues } from './schema-values'
import { flattenOptions, plainLabel, Select, toSingle } from './select'
import {
    MethodTransportContext,
    SurfaceActivityContext,
    TableScopeContext,
} from './surface-context'
import {
    cellClassName,
    columnRuns,
    RecordLayout,
    useTableColumnLayout,
} from './table-column-layout'
import { TableGrouping, TableRecords } from './table-grouping'
import { TableArea, type TableControls } from './table-layout'
import { useRecordRowProps } from './table-record-row'
import {
    ReorderableRows,
    ReorderRecordsTrigger,
    ReorderingIndicator,
} from './table-reordering'
import { type KeyedSummary, SummaryRow, SummaryTable } from './table-summary'
import { ListTabs } from './tabs'
import { localizeNumber, TextValues } from './text-values'
import { withTooltip } from './tooltip'
import {
    useLocalization,
    useTranslations,
    type Translate,
    withDetails,
} from './translations'

/** Displays a cell's value, or list of values, with the text entry's formatting. */
export function TextColumn({
    items,
    placeholder,
    wrap = false,
    descriptionAbove,
    descriptionBelow,
    ...props
}: TextColumnProps) {
    const cell = useContext(CellContext)
    const values = (items ?? [props]).flatMap((item) => {
        const value = textColumnItem(item)

        return value ? [value] : []
    })
    const content = (
        <TextValues
            {...props}
            hook="ta"
            items={values}
            wrap={wrap}
            phrasing={cell?.target}
            onActivate={cell?.activateRow}
            empty={
                placeholder?.trim() ? (
                    <span className="fi-ta-placeholder">{placeholder}</span>
                ) : null
            }
        />
    )

    if (descriptionAbove === undefined && descriptionBelow === undefined) {
        return content
    }

    return (
        <>
            {descriptionAbove !== undefined && (
                <TextColumnDescription
                    description={descriptionAbove}
                    position="above"
                />
            )}
            {content}
            {descriptionBelow !== undefined && (
                <TextColumnDescription
                    description={descriptionBelow}
                    position="below"
                />
            )}
        </>
    )
}

function TextColumnDescription({
    description,
    position,
}: {
    description: TextContent
    position: 'above' | 'below'
}) {
    const className = `fi-ta-text-description fi-ta-text-description-${position}`
    const html =
        typeof description === 'string'
            ? null
            : sanitizeRichContent(description.html, {
                  links: false,
                  applicationHtml: true,
              }).html

    return html === null ? (
        <span className={className} dir="auto">
            {typeof description === 'string' ? description : description.plain}
        </span>
    ) : (
        <span
            className={className}
            dir="auto"
            dangerouslySetInnerHTML={{ __html: html }}
        />
    )
}

function textColumnItem({
    state,
    prefix,
    suffix,
    numberLocale,
    currency,
    copyableState,
    color,
    icon,
    iconColor,
    tooltip,
}: TextColumnItem): TextEntryItem | null {
    if (state === null || state === '') return null

    return {
        prefix: prefix ?? null,
        text: typeof state === 'object' ? state : String(state),
        numberLocale,
        currency,
        suffix: suffix ?? null,
        copyableState: copyableState ?? null,
        color: color ?? null,
        icon: icon ?? null,
        iconColor: iconColor ?? null,
        url: null,
        tooltip: tooltip ?? null,
    }
}

/** A text cell's plain text, without its decorations, for naming its row. */
function textColumnLabel({ items, html, ...props }: TextColumnProps) {
    // Markup would need sanitizing first, so the next column names the row instead.
    if (html) return ''

    return (items ?? [props])
        .flatMap((item) => {
            const value = textColumnItem(item)
            if (!value) return []
            const text =
                typeof value.text === 'string'
                    ? value.numberLocale
                        ? localizeNumber(
                              value.text,
                              value.numberLocale,
                              value.currency,
                          )
                        : value.text
                    : value.text.plain

            return [[value.prefix, text, value.suffix].join('')]
        })
        .join(', ')
        .trim()
}

type Filters = Record<string, FormValue>
type Selection = Pick<
    TableProps,
    | 'cursor'
    | 'sort'
    | 'direction'
    | 'grouping'
    | 'groupingDirection'
    | 'search'
    | 'columnSearches'
    | 'reordering'
> & {
    page?: number
    perPage?: number
    tab?: string
    selection?: string
    columnState?: ColumnState
    /** Omitted filters ask the server for the table's defaults. */
    filters?: Filters
    /** Restore only this panel's defaults on the next read. */
    resetFilters?: string[]
}

type SelectionChange =
    { select: string[] } | { deselect: string[] } | { selectAll: true }

function groupDirection(table: TableProps) {
    return table.grouping ? (table.groupingDirection ?? 'asc') : undefined
}

function selectionSummary(
    t: Translate,
    selected: TableProps['recordSelection'],
    checked?: number,
) {
    const count = selected?.count ?? 0
    if (selected?.all) {
        if (selected.excluded)
            return t(
                checked === undefined
                    ? 'filament-tables::table.selection_indicator.announcements.selected_count_all_except'
                    : 'filament-tables::table.selection_indicator.selected_count_all_except',
                { count, excluded: selected.excluded },
            )
        return t(
            'filament-tables::table.selection_indicator.selected_count_all',
            {
                count,
            },
        )
    }
    if (!selected || checked === undefined)
        return t('filament-tables::table.selection_indicator.selected_count', {
            count,
        })
    return t(
        count === checked
            ? 'filament-tables::table.selection_indicator.selected_count_on_page'
            : 'filament-tables::table.selection_indicator.selected_count_across_pages',
        { count },
    )
}

function isBulk(
    node: SchemaComponent,
): node is SchemaComponent & { props: ActionProps } {
    return 'bulk' in node.props && node.props.bulk === true
}

const resultPageSize = 10

function bulkResult(value: unknown): BulkActionResult | undefined {
    if (!value || typeof value !== 'object') return
    if ('bulkResults' in value && Array.isArray(value.bulkResults))
        return value as BulkActionResult
}

function bulkFeedback(response: MethodResponse, t: Translate): MethodResponse {
    const result = bulkResult(response.result)
    if (!result || response.outcome) return response
    const statuses = result.bulkResults.map(({ status }) => status)
    if (statuses.length && statuses.every((status) => status === 'completed'))
        return response
    const completed = statuses.filter((status) => status === 'completed').length
    return {
        ...response,
        outcome: statuses.includes('unknown')
            ? 'unknown'
            : completed
              ? 'partialSuccess'
              : 'failure',
        message:
            response.message ??
            result.message ??
            (statuses.includes('unknown')
                ? t('filament-tables::table.bulk_actions.feedback.unknown')
                : t('filament-tables::table.bulk_actions.feedback.incomplete', {
                      completed,
                      count: statuses.length,
                  })),
    }
}

const emptyFilters: Filters = {}

function fields(values: Filters, name?: string): Filters {
    if (name === undefined) return values
    const value = ownValue(values, name)
    return value && typeof value === 'object' && !Array.isArray(value)
        ? value
        : emptyFilters
}

function keepFilterEdits(
    values: Filters,
    previous: Filters,
    next: Filters,
    forms?: TableProps['filterForms'],
    reset?: string[],
) {
    for (const name of Object.keys({ ...previous, ...values })) {
        if (reset?.includes(name)) continue
        if (sameValue(ownValue(values, name), ownValue(previous, name)))
            continue
        if (!Object.hasOwn(values, name)) delete next[name]
        else if (forms && Object.hasOwn(forms, name)) {
            // Only custom forms have independent fields. A rule tree is a single value.
            const data = { ...fields(next, name) }
            keepFilterEdits(fields(values, name), fields(previous, name), data)
            next[name] = data
        } else next[name] = values[name]!
    }
}

function setFilter(
    values: Filters,
    field: string,
    value: FormValue,
    name?: string,
) {
    const next = { ...fields(values, name), [field]: value }
    return name === undefined ? next : { ...values, [name]: next }
}

function removeFilter(values: Filters, name: string, field: string | null) {
    const next = { ...values }
    if (field === null) {
        delete next[name]
    } else {
        const remaining = { ...fields(values, name) }
        delete remaining[field]
        if (Object.keys(remaining).length) next[name] = remaining
        else delete next[name]
    }
    return next
}

function withColumnSearch(
    searches: Selection['columnSearches'],
    name: string,
    value: string,
) {
    const next = { ...searches, [name]: value }
    if (!value) delete next[name]
    return Object.keys(next).length ? next : undefined
}

function SearchField({
    table,
    column,
    loading,
    apply,
    clearers,
}: {
    table: TableProps
    column?: TableProps['columns'][number]
    loading: boolean
    apply: (value: string) => boolean
    clearers: RefObject<Map<string, () => void>>
}) {
    const t = useTranslations()
    const applied =
        (column
            ? ownValue(table.columnSearches ?? {}, column.name)
            : table.search) ?? ''
    const [draft, setDraft] = useState<string>()
    const [phase, setPhase] = useState<'editing' | 'ready' | 'sent'>('editing')
    const [composing, setComposing] = useState(false)
    const affix = { prefixIcon: 'tables::search-field', inlinePrefix: true }

    useLayoutEffect(() => {
        if (
            draft === undefined ||
            table.searchOnBlur ||
            composing ||
            phase !== 'editing'
        )
            return
        const timer = setTimeout(
            () => setPhase('ready'),
            table.searchDebounce ?? 500,
        )
        return () => clearTimeout(timer)
    }, [draft, table.searchOnBlur, table.searchDebounce, composing, phase])

    // A previous read may finish while the user is still typing.
    useLayoutEffect(() => {
        if (phase === 'editing' || loading || composing || draft === undefined)
            return
        if (draft.trim() !== applied) {
            if (phase === 'ready' && apply(draft.trim())) setPhase('sent')
            return
        }
        // A trailing space may be the start of the next word.
        if (draft !== applied) return
        setPhase('editing')
        setDraft(undefined)
    }, [phase, loading, composing, draft, applied, apply])

    return (
        <InputWrapper className="fi-ta-search-field" {...affix}>
            <Input
                type="search"
                ref={(input) => {
                    const name = column?.name ?? ''
                    if (!input) return
                    clearers.current.set(name, () => {
                        input.focus()
                        setDraft('')
                        setPhase('ready')
                    })
                    return () => {
                        clearers.current.delete(name)
                    }
                }}
                size={1}
                form=""
                className={inputClassName(affix)}
                aria-label={
                    column
                        ? t(
                              'filament-tables::table.fields.search.column_label',
                              { column: column.label },
                          )
                        : t('filament-tables::table.fields.search.label')
                }
                placeholder={
                    (!column ? table.searchPlaceholder : undefined) ??
                    t('filament-tables::table.fields.search.placeholder')
                }
                maxLength={1000}
                value={draft ?? applied}
                onValueChange={(value) => {
                    setPhase('editing')
                    setDraft(value)
                }}
                onCompositionStart={() => setComposing(true)}
                onCompositionEnd={() => setComposing(false)}
                onBlur={() => {
                    setDraft((value) => value?.trim())
                    if (table.searchOnBlur && (phase === 'editing' || !loading))
                        setPhase('ready')
                }}
                onKeyDown={(event) => {
                    if (event.key !== 'Enter' || event.nativeEvent.isComposing)
                        return
                    event.preventDefault()
                    if (phase === 'editing' || !loading) setPhase('ready')
                }}
            />
        </InputWrapper>
    )
}

interface FilterDraft {
    values: Filters
    setValues: (update: (values: Filters) => Filters) => void
}

function TableLayout({
    ref,
    componentKey,
    header,
    heading,
    headerActions,
    customHeader,
    customFooter,
    scope,
    pagination,
    children,
    filtersHeading,
    toolbarActions,
    grouping,
    sorting,
    toolbarSorting,
    selectionIndicator,
    reorderTrigger,
    reorderingIndicator,
    searchField,
    searches,
    table,
    columnManager,
    errors,
    applied,
    pendingFilters,
    resetFilters,
    loading,
    fieldsDisabled,
    load,
}: {
    ref: Ref<FilterDraft>
    componentKey: string
    header: ReactNode
    heading: ReactNode
    headerActions: ReactNode
    customHeader?: SchemaComponent
    customFooter?: SchemaComponent
    scope: (children: ReactNode) => ReactNode
    pagination: ReactNode
    children: ReactNode
    filtersHeading: HeadingLevel | 'p'
    toolbarActions: ReactNode
    grouping: ReactNode
    sorting: ReactNode
    toolbarSorting: ReactNode
    selectionIndicator: ReactNode
    reorderTrigger: ReactNode
    reorderingIndicator: ReactNode
    searchField: ReactNode
    searches: {
        name: string
        label?: string
        value: string
        remove?: () => void
    }[]
    table: TableProps
    columnManager: ReactNode
    errors: MethodError['errors']
    applied: Filters
    pendingFilters?: Filters
    resetFilters: string[]
    loading: boolean
    fieldsDisabled: boolean
    load: (change: Partial<Selection>, options?: { debounce?: number }) => void
}) {
    const { t, lang } = useLocalization()
    const {
        filters: schema,
        filterForms: forms = {},
        filterDrafts: drafts,
        filterIndicators: indicators = [],
        deferredFilters: deferred = true,
        hiddenFilterIndicators: hiddenIndicators,
    } = table
    const triggers = useRef(new Map<string, HTMLButtonElement>())
    const [values, setValues] = useState(() => ({ ...drafts, ...applied }))
    const [shown, setShown] = useState({ applied, drafts, resetFilters })
    if (
        shown.applied !== applied ||
        shown.drafts !== drafts ||
        shown.resetFilters !== resetFilters
    ) {
        setShown({ applied, drafts, resetFilters })
        const next = { ...drafts, ...applied }
        const reset =
            shown.resetFilters !== resetFilters ? resetFilters : undefined
        // Incomplete defaults are drafts too. Only a full reset or tab change discards them all.
        if (!reset || reset.length)
            keepFilterEdits(values, shown.applied, next, forms, reset)
        setValues(next)
    }
    useImperativeHandle(ref, () => ({ values, setValues }))
    const draft = useRef(values)
    const liveEdits = useRef(new Set<string>())
    useLayoutEffect(() => {
        draft.current = values
        for (const key of liveEdits.current) {
            if (sameValue(ownValue(values, key), ownValue(applied, key)))
                liveEdits.current.delete(key)
        }
    }, [values, applied])
    useLayoutEffect(() => {
        if (!resetFilters.length) liveEdits.current.clear()
        else for (const key of resetFilters) liveEdits.current.delete(key)
    }, [resetFilters])

    const ordinary = fieldNames(schema)
    const order = [...ordinary, ...Object.keys(forms)]
    const { call } = useComponentMethod(componentKey)
    // A select filter loads its options from the table, which knows the caller's filters.
    const callFilter = (
        filter: string,
        method: string,
        methodArguments: Record<string, unknown>,
        signal: AbortSignal,
    ) =>
        call(
            'searchTableFilterOptions',
            { filter, method, arguments: methodArguments },
            signal,
        )

    function renderFields(components: SchemaComponent[], name?: string) {
        const data = fields(values, name)
        const prefix = name
            ? `arguments.filters.${name}.`
            : 'arguments.filters.'
        return (
            <LocalFields
                key={name}
                schema={components}
                expressionFields={name ? undefined : ordinary}
                componentKey={name ? `${componentKey}.${name}` : componentKey}
                submitting={fieldsDisabled}
                values={data}
                errors={errors}
                errorPrefix={prefix}
                call={name ? undefined : callFilter}
                setValue={(field, value, debounce) => {
                    if (fieldsDisabled) return undefined
                    const next = setFilter(draft.current, field, value, name)
                    draft.current = next
                    setValues(next)
                    if (!deferred) {
                        // Retry edits from a rejected live read, but not untouched incomplete defaults.
                        liveEdits.current.add(name ?? field)
                        applyDraft(
                            order.filter((key) => liveEdits.current.has(key)),
                            next,
                            debounce,
                        )
                    }
                    return undefined
                }}
            />
        )
    }

    function remove(name: string, field: string | null = null) {
        // Only custom filter forms have independently removable fields.
        if (!Object.hasOwn(forms, name)) field = null
        setValues((draft) => removeFilter(draft, name, field))
        triggers.current.get(name)?.focus()
        load({ filters: removeFilter(applied, name, field) })
    }

    function applyDraft(names: string[], values: Filters, debounce?: number) {
        // Keep other panels' submitted values, never their unsaved input.
        const next = shownValues(pendingFilters ?? applied, new Set(order))
        for (const name of names) {
            delete next[name]
            const components = ownValue(forms, name)
            if (!components) {
                const value = ownValue(values, name)
                if (value != null && value !== '') next[name] = value
                continue
            }
            const data = shownValues(
                fields(values, name),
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
        load({ filters: next }, { debounce })
    }

    const badges = [...indicators]
    const counts = new Map(Object.entries(table.filterIndicatorCounts ?? {}))
    for (const { filter } of indicators)
        counts.set(filter, (counts.get(filter) ?? 0) + 1)
    for (const field of schema) {
        if (field.hidden) continue
        const { name, label, options, optionLabels } =
            field.props as FieldProps & Partial<SelectFieldProps>
        const value = ownValue(applied, name)
        if (field.type === 'rule-builder' && value)
            counts.set(name, countRules(value as Rule))
        const chosen = [value]
            .flat()
            .filter((choice) => typeof choice === 'string')
        if (!chosen.length) continue
        const flat = options ? flattenOptions(options) : []
        // A record matches any chosen option, so several read as alternatives.
        const labels = new Intl.ListFormat(lang, {
            type: 'disjunction',
        }).format(
            chosen.map((choice) => {
                const option = flat.find((option) => option.value === choice)
                const label = option?.label ?? optionLabels?.[choice]
                return label === undefined ? choice : plainLabel(label)
            }),
        )
        badges.push({
            filter: name,
            label: `${label}: ${labels}`,
            removable: true,
            removeField: null,
            color: null,
        })
    }
    // List the badges in the order of their filters.
    badges.sort((a, b) => order.indexOf(a.filter) - order.indexOf(b.filter))

    const activeConditions = !hiddenIndicators &&
        (badges.length > 0 || searches.length > 0) && (
            <div className="fi-ta-filter-indicators">
                {searches.map(({ name, label, value, remove }) => (
                    <Button
                        key={name}
                        variant="badge"
                        aria-label={t(
                            'filament-tables::table.fields.search.remove_label',
                            { indicator: name ? `${label}: ${value}` : value },
                        )}
                        disabled={loading || !remove}
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={remove}
                    >
                        <bdi className="fi-ta-search-indicator">
                            {name ? (
                                <>
                                    {label}: <bdi>{value}</bdi>
                                </>
                            ) : (
                                withDetails(
                                    t(
                                        'filament-tables::table.fields.search.indicator',
                                    ),
                                    { search: value },
                                )
                            )}
                        </bdi>
                        <Icon
                            alias="badge.delete-button"
                            size="sm"
                            fallback="×"
                        />
                    </Button>
                ))}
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
                                aria-label={t(
                                    'filament-tables::table.filters.actions.remove.indicator_label',
                                    { indicator: label },
                                )}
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
        )

    const isVisible = useSchemaVisibility()
    const unplaced = new Set(order)
    let hasRemainder = false
    function placeFilters(node: SchemaComponent): SchemaComponent {
        if (!isVisible(node) || node.type === 'table') return node
        if (node.type !== 'table-filters')
            return node.schema
                ? { ...node, schema: node.schema.map(placeFilters) }
                : node

        const { names } = node.props as TableFiltersProps
        if (!names && !hasRemainder) {
            // Resolve the remainder after named placements in both areas have claimed their filters.
            hasRemainder = true
            return node
        }
        const claimed = names?.filter((name) => unplaced.delete(name)) ?? []
        return { ...node, props: { ...node.props, names: claimed } }
    }
    if (customHeader) customHeader = placeFilters(customHeader)
    if (customFooter) customFooter = placeFilters(customFooter)
    const remaining = [...unplaced]
    const firstError = Object.keys(errors ?? {}).find((path) =>
        path.startsWith('arguments.filters.'),
    )
    function filters({
        names = remaining,
        layout,
        columns,
        triggerAction,
    }: TableFiltersProps) {
        const visible = order.filter((name) => names.includes(name))
        if (!visible.length) return null
        return (
            <FilterPanel
                {...panelProps(visible)}
                layout={layout ?? 'inline'}
                columns={columns ?? table.filtersFormColumns}
                triggerAction={triggerAction ?? table.filtersTriggerAction}
            />
        )
    }

    function panelProps(names: string[]) {
        return {
            names,
            filtersHeading,
            triggers,
            count: names.reduce(
                (total, name) =>
                    total +
                    (counts.get(name) ?? Number(Object.hasOwn(applied, name))),
                0,
            ),
            errors:
                firstError &&
                names.some(
                    (name) =>
                        firstError === `arguments.filters.${name}` ||
                        firstError.startsWith(`arguments.filters.${name}.`),
                )
                    ? errors
                    : undefined,
            loading,
            fieldsDisabled,
            apply: deferred ? () => applyDraft(names, values) : undefined,
            reset: () =>
                load(
                    names.length === order.length
                        ? { filters: undefined }
                        : { filters: applied, resetFilters: names },
                ),
            schema: schema.filter((field) =>
                names.includes((field.props as FieldProps).name),
            ),
            forms: Object.entries(forms).filter(([name]) =>
                names.includes(name),
            ),
            renderFields,
        }
    }

    const layout = table.filtersLayout ?? 'dropdown'
    const showDefault =
        remaining.length &&
        !hasRemainder &&
        (layout.startsWith('before_content') ||
            layout.startsWith('after_content') ||
            (layout === 'below_content' ? !customFooter : !customHeader))
    const controls: TableControls = {
        heading,
        headerActions,
        toolbarActions,
        selectionIndicator,
        reorderTrigger,
        reorderingIndicator,
        search: searchField,
        grouping,
        sorting,
        filters,
        filterIndicators: activeConditions,
        columnManager,
        pagination,
    }
    return (
        <FilterPanel
            {...panelProps(remaining)}
            layout={showDefault ? layout : 'hidden'}
            columns={table.filtersFormColumns}
            triggerAction={table.filtersTriggerAction}
        >
            {({ before, above, trigger, below, after }) => {
                const toolbar =
                    reorderTrigger ||
                    toolbarActions ||
                    searchField ||
                    grouping ||
                    toolbarSorting ||
                    trigger ||
                    columnManager
                return (
                    <>
                        {before}
                        <div className="fi-ta-main">
                            {customHeader ? (
                                <>
                                    {trigger && (
                                        <div className="fi-ta-header-ctn">
                                            <div className="fi-ta-header-toolbar">
                                                {trigger}
                                            </div>
                                        </div>
                                    )}
                                    {scope(
                                        <TableArea
                                            slot={customHeader}
                                            layout={controls}
                                        />,
                                    )}
                                </>
                            ) : (
                                <>
                                    {above}
                                    {(header || toolbar) && (
                                        <div className="fi-ta-header-ctn">
                                            {header}
                                            {toolbar && (
                                                <div className="fi-ta-header-toolbar">
                                                    {selectionIndicator}
                                                    {reorderTrigger}
                                                    {toolbarActions}
                                                    {searchField}
                                                    {grouping}
                                                    {toolbarSorting}
                                                    {trigger}
                                                    {columnManager}
                                                </div>
                                            )}
                                        </div>
                                    )}
                                    {!toolbar && selectionIndicator}
                                    {reorderingIndicator}
                                    {activeConditions}
                                </>
                            )}
                            {children}
                            {customFooter
                                ? scope(
                                      <TableArea
                                          slot={customFooter}
                                          layout={controls}
                                      />,
                                  )
                                : pagination}
                            {below}
                        </div>
                        {after}
                    </>
                )
            }}
        </FilterPanel>
    )
}

function FilterPanel({
    filtersHeading: FiltersHeading,
    layout,
    columns,
    count,
    triggerAction,
    triggers,
    names,
    schema,
    forms,
    renderFields,
    apply,
    reset,
    loading,
    fieldsDisabled,
    errors,
    children,
}: {
    layout: NonNullable<TableProps['filtersLayout']> | 'inline'
    filtersHeading: HeadingLevel | 'p'
    columns: TableProps['filtersFormColumns']
    count: number
    triggerAction: TableProps['filtersTriggerAction']
    triggers: RefObject<Map<string, HTMLButtonElement>>
    names: string[]
    schema: SchemaComponent[]
    forms: [string, SchemaComponent[]][]
    renderFields: (components: SchemaComponent[], name?: string) => ReactNode
    apply?: () => void
    reset: () => void
    loading: boolean
    fieldsDisabled: boolean
    errors: MethodError['errors']
    children?: (
        parts: Record<
            'before' | 'above' | 'trigger' | 'below' | 'after',
            ReactNode
        >,
    ) => ReactNode
}) {
    const t = useTranslations()
    const container = useRef<HTMLDivElement>(null)
    const values = useFieldState()?.shownValues ?? {}
    const action = triggerAction && componentProps(triggerAction, values)
    const dialog =
        triggerAction?.modal && componentProps(triggerAction.modal, values)
    const before = layout.startsWith('before_content')
    const after = layout.startsWith('after_content')
    const beside = before || after
    const [narrow, setNarrow] = useState(false)
    useLayoutEffect(() => {
        const table = container.current
        if (!beside || !table) return
        const measure = () =>
            setNarrow(
                table.clientWidth <
                    64 *
                        parseFloat(
                            getComputedStyle(document.documentElement).fontSize,
                        ),
            )
        measure()
        const observer = new ResizeObserver(measure)
        observer.observe(table)
        return () => observer.disconnect()
    }, [beside, layout])
    const popup = layout === 'dropdown' || (beside && narrow)
    const modal = layout === 'modal' || (popup && dialog?.slideOver)
    const dropdown = popup && !modal
    const collapsible = layout.endsWith('_collapsible') && !popup
    if (
        !columns &&
        (layout === 'inline' ||
            layout.startsWith('above_content') ||
            layout === 'below_content')
    )
        columns = { sm: 2, lg: 3, xl: 4, '2xl': 5 }
    const [open, setOpen] = useState(false)
    const [wasPopup, setWasPopup] = useState(popup)
    if (wasPopup !== popup) {
        setWasPopup(popup)
        setOpen(false)
    }
    useLayoutEffect(() => {
        if (errors) setOpen(true)
    }, [errors])
    const grid = (
        <fieldset
            className="fi-sc fi-ta-filters-form"
            disabled={fieldsDisabled}
            data-columns={columns && ''}
            style={gridStyle({ columns })}
        >
            {schema.length > 0 && (
                <div className="fi-ta-filters-fields">
                    {renderFields(schema)}
                </div>
            )}
            {forms.map(([name, components]) => renderFields(components, name))}
        </fieldset>
    )
    const resetButton = (
        <Button
            color="danger"
            variant={modal ? 'solid' : 'outlined'}
            className={modal ? undefined : 'fi-btn-link'}
            disabled={loading}
            focusableWhenDisabled
            onClick={() => {
                if (dropdown) setOpen(false)
                reset()
            }}
        >
            {t('filament-tables::table.filters.actions.reset.label')}
        </Button>
    )
    const applyButton = apply && (
        <Button
            disabled={loading}
            focusableWhenDisabled
            onClick={() => {
                if (dropdown || modal) setOpen(false)
                apply()
            }}
        >
            {t('filament-tables::table.filters.actions.apply.label')}
        </Button>
    )
    const heading = t('filament-tables::table.filters.heading')
    const panel = (
        <div
            className={[
                'fi-ta-filters',
                layout === 'below_content' && 'fi-ta-filters-below-content',
                before && 'fi-ta-filters-before-content',
                after && 'fi-ta-filters-after-content',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            <div className="fi-ta-filters-header">
                {dropdown ? (
                    <PopoverTitle
                        className="fi-ta-filters-heading"
                        render={<FiltersHeading />}
                    >
                        {heading}
                    </PopoverTitle>
                ) : (
                    <FiltersHeading className="fi-ta-filters-heading">
                        {heading}
                    </FiltersHeading>
                )}
                {resetButton}
            </div>
            {grid}
            {applyButton && (
                <div className="fi-ta-filters-actions-ctn">{applyButton}</div>
            )}
        </div>
    )
    const text =
        action?.label ?? t('filament-tables::table.actions.filter.label')
    const color = action?.color ?? 'gray'
    const badge = count || null
    const disabled = loading || !!action?.disabled
    const look = actionTrigger(
        { trigger: 'iconButton', ...action, badge },
        {
            text,
            color,
            defaultIcon: action ? undefined : 'tables::actions.filter',
        },
    )
    const button = (
        <Button
            {...actionAttributes(action?.extraAttributes)}
            ref={(element) => {
                if (!element) return
                for (const name of names) triggers.current.set(name, element)
                return () => {
                    for (const name of names)
                        if (triggers.current.get(name) === element)
                            triggers.current.delete(name)
                }
            }}
            color={color}
            size={look.size}
            className={[look.className, action?.extraAttributes?.class]
                .filter(Boolean)
                .join(' ')}
            variant={look.variant}
            aria-label={withBadge(text, badge)}
            disabled={disabled}
            focusableWhenDisabled
        >
            {look.content}
        </Button>
    )
    const columnCount = Math.max(1, ...Object.values(columns ?? {}))
    const width =
        columnCount >= 4
            ? '6xl'
            : columnCount === 3
              ? '4xl'
              : columnCount === 2
                ? '2xl'
                : undefined
    const above = layout.startsWith('above_content')
    const sidePanel = (
        <div
            className={[
                before
                    ? 'fi-ta-filters-before-content-ctn'
                    : 'fi-ta-filters-after-content-ctn',
                `fi-width-${width ?? 'xs'}`,
            ].join(' ')}
        >
            {panel}
        </div>
    )
    const side =
        beside &&
        !popup &&
        (collapsible ? (
            <CollapsiblePanel keepMounted render={sidePanel} />
        ) : (
            sidePanel
        ))
    const trigger = dropdown ? (
        <Popover open={open} onOpenChange={setOpen}>
            {withTooltip(
                <PopoverTrigger
                    disabled={disabled}
                    focusableWhenDisabled
                    render={button}
                />,
                action?.tooltip,
            )}
            <PopoverContent
                className={
                    width
                        ? `fi-ta-filters-dropdown fi-width-${width}`
                        : 'fi-ta-filters-dropdown'
                }
                keepMounted
                align="end"
                sideOffset={8}
                collisionPadding={12}
                initialFocus={`${modalFieldSelector}, .fi-ta-filters-form button:not(:disabled, [aria-disabled="true"])`}
            >
                {panel}
            </PopoverContent>
        </Popover>
    ) : modal ? (
        <Modal
            open={open}
            onOpenChange={setOpen}
            heading={heading}
            trigger={button}
            triggerTooltip={action?.tooltip}
            disabled={disabled}
            width={width}
            keepMounted
            autofocus
            closeButton
            {...dialog}
        >
            <div className="fi-ta-filters-modal">{grid}</div>
            <div className="fi-modal-footer">
                {applyButton}
                {resetButton}
                <Button color="gray" onClick={() => setOpen(false)}>
                    {dialog?.cancelActionLabel ??
                        t(
                            'filament-actions::view.single.modal.actions.close.label',
                        )}
                </Button>
            </div>
        </Modal>
    ) : collapsible ? (
        <div className="fi-ta-filters-trigger-action-ctn">
            {withTooltip(
                <CollapsibleTrigger render={button} />,
                action?.tooltip,
            )}
        </div>
    ) : null
    if (!children) return trigger ?? panel
    const content = children({
        before: before && side,
        above: above && (
            <div className="fi-ta-filters-above-content-ctn">
                {collapsible ? (
                    <CollapsiblePanel keepMounted render={panel} />
                ) : (
                    panel
                )}
                {trigger}
            </div>
        ),
        trigger: !above && trigger,
        below: layout === 'below_content' && panel,
        after: after && side,
    })
    return layout.endsWith('_collapsible') ? (
        <Collapsible
            ref={container}
            className="fi-ta-ctn"
            open={open}
            onOpenChange={setOpen}
            disabled={disabled}
        >
            {content}
        </Collapsible>
    ) : (
        <div ref={container} className="fi-ta-ctn">
            {content}
        </div>
    )
}

function TableSorting({
    table,
    loading,
    load,
}: {
    table: TableProps
    loading: boolean
    load: (change: Partial<Selection>) => void
}) {
    const { sort, direction } = table
    const t = useTranslations()
    const sortBy = t('filament-tables::table.sorting.fields.column.label')
    const choices = sortChoices(table)
    const selectProps = {
        wrapper: { hiddenLabel: true },
        extraInputAttributes: { form: '' },
        native: false,
        selectablePlaceholder: false,
        disabled: loading,
    }

    return (
        <div className="fi-ta-sorting-settings">
            <Select
                {...selectProps}
                label={sortBy}
                name="sort"
                prefix={sortBy}
                options={[
                    {
                        value: '',
                        label: t(
                            'filament-tables::table.sorting.fields.column.default',
                        ),
                    },
                    ...choices.map(({ name, label }) => ({
                        value: name,
                        label,
                    })),
                ]}
                value={sort ?? ''}
                onValueChange={(value) => {
                    const next = toSingle(value) || null
                    load({
                        sort: next,
                        direction: sort && next ? direction : 'asc',
                    })
                }}
            />
            {sort !== null && (
                <Select
                    {...selectProps}
                    label={t(
                        'filament-tables::table.sorting.fields.direction.label',
                    )}
                    name="direction"
                    options={[
                        {
                            value: 'asc',
                            label: t(
                                'filament-tables::table.sorting.fields.direction.options.asc',
                            ),
                        },
                        {
                            value: 'desc',
                            label: t(
                                'filament-tables::table.sorting.fields.direction.options.desc',
                            ),
                        },
                    ]}
                    value={direction}
                    onValueChange={(value) =>
                        load({ direction: value === 'desc' ? 'desc' : 'asc' })
                    }
                />
            )}
        </div>
    )
}

function afterTableAction(
    response: MethodResponse,
    method: string,
    methodArguments: Record<string, unknown>,
    writing: boolean,
    refresh: (recordsUpdated: boolean) => void,
) {
    if (method === 'actionResult') {
        const receipt = response.result as {
            id: string
            outcome: string
        } | null
        if (
            receipt &&
            typeof methodArguments.requestId === 'string' &&
            receipt.id === methodArguments.requestId &&
            (receipt.outcome === 'success' ||
                receipt.outcome === 'partialSuccess')
        )
            refresh(false)
    } else if (writing && (method === 'action' || method === 'applySurface')) {
        const result =
            method === 'applySurface'
                ? (response.result as MethodResponse | null)
                : response
        if (
            isMethodResponse(result) &&
            !hasValidationErrors(result) &&
            !result.conflict &&
            (!result.outcome || result.outcome === 'partialSuccess')
        ) {
            // A form render reloads the records but not the deferred tab counts.
            refresh(!!response.schema)
        }
    }

    return response
}

function TableActionScope({
    table,
    refresh,
    children,
}: {
    table: Selection & { component: string; key: string; linked?: true }
    refresh: (recordsUpdated: boolean) => void
    children: ReactNode
}) {
    const url = useContext(MethodsUrlContext)
    const transport = useContext(MethodTransportContext)
    const form = useContext(FormContext)
    const activity = useContext(SurfaceActivityContext)
    const row = useMemo(
        () => ({ recordKey: table.key, activity }),
        [table.key, activity],
    )

    if (form) {
        return (
            <FormContext.Provider
                value={{
                    ...form,
                    call: async (
                        key,
                        method,
                        methodArguments,
                        signal,
                        mode,
                        state,
                        send,
                    ) =>
                        afterTableAction(
                            await form.call(
                                key,
                                method,
                                methodArguments,
                                signal,
                                mode,
                                state,
                                send,
                                table,
                            ),
                            method,
                            methodArguments,
                            false,
                            refresh,
                        ),
                    write: async (key, method, methodArguments, options) =>
                        afterTableAction(
                            await form.write(key, method, methodArguments, {
                                ...options,
                                table,
                            }),
                            method,
                            methodArguments,
                            true,
                            refresh,
                        ),
                }}
            >
                <TableScopeContext.Provider value={row}>
                    {children}
                </TableScopeContext.Provider>
            </FormContext.Provider>
        )
    }

    const send: FormTransport = async (request, signal, mode, ...options) => {
        const body = { ...request, table }
        const response = transport
            ? await transport(body, signal, mode, ...options)
            : await callMethod(url, body, signal)

        return afterTableAction(
            response,
            request.method,
            request.arguments,
            mode === 'write',
            refresh,
        )
    }

    return (
        <MethodTransportContext.Provider value={send}>
            <TableScopeContext.Provider value={row}>
                {children}
            </TableScopeContext.Provider>
        </MethodTransportContext.Provider>
    )
}

function TableRow({
    componentKey,
    table,
    layout,
    record,
    hidden,
    striped,
    title,
    selection,
    selectionCell,
    loading,
    before,
    showActions,
    open,
    beginSave,
    replace,
    refresh,
}: {
    componentKey: string
    table: TableProps
    layout: ReturnType<typeof useTableColumnLayout>
    record: TableProps['records'][number]
    hidden: boolean
    striped: boolean
    title?: string
    selection: Selection
    selectionCell: ReactNode
    loading: boolean
    before: boolean
    showActions: boolean
    /** Opens the row's URL, or a cell's when given its column name. */
    open: (column?: string, newTab?: boolean) => void
    beginSave: () => () => void
    replace: (
        row: TableProps['records'][number] | null,
        announce?: string,
        reload?: boolean,
    ) => void
    refresh: (recordsUpdated: boolean) => void
}) {
    const t = useTranslations()
    const { key, cells, recordActions, recordAction } = record
    const { busy, edit, save, searchOptions } = useEditableRow(
        componentKey,
        record,
        table.columns,
        selection,
        beginSave,
        replace,
    )
    const id = useId()
    const trigger = useRef<((element: HTMLElement) => void) | null>(null)
    const [focused, setFocused] = useState(false)
    const isVisible = useSchemaVisibility()
    const values = useFieldState()?.shownValues ?? {}
    function actionLabel(nodes: SchemaComponent[]): string | undefined {
        for (const node of nodes) {
            if (!isVisible(node)) continue
            const props = componentProps(node, values)
            if (props.disabled) continue
            if (node.type === 'action-group') {
                const label = actionLabel(node.schema ?? [])
                if (label) return label
            } else if (node.key === recordAction) {
                return (
                    (typeof props.label === 'string' && props.label.trim()) ||
                    t('filament-actions::trigger.continue.label')
                )
            }
        }
    }
    const labelSuffix =
        title && title !== key
            ? t('filament-tables::table.record_actions.for_title', {
                  title,
                  key,
              })
            : t('filament-tables::table.record_actions.for_record', { key })
    const { reordering } = table
    const hasRecordUrl = table.hasRecordUrl || record.hasRecordUrl
    const label = hasRecordUrl
        ? t('filament-tables::table.actions.open.label')
        : recordAction && actionLabel(recordActions ?? [])
    const clickable = !reordering && !!label
    const actions = !reordering && recordActions && (
        <TableActionScope
            table={{ component: componentKey, key, ...selection }}
            refresh={refresh}
        >
            <ButtonScope
                value={{
                    componentKey: recordAction,
                    alternateTrigger: trigger,
                    shortcutsDisabled: !focused,
                    dropdownPlacement: before ? 'bottom-start' : 'bottom-end',
                    labelSuffix,
                    color: 'primary',
                    busy: loading,
                }}
            >
                <Schema schema={recordActions} unwrapped />
            </ButtonScope>
        </TableActionScope>
    )
    const actionButtons = showActions ? (
        <div
            className={`fi-ta-actions fi-align-${table.recordActionsAlignment ?? 'end'}`}
        >
            {actions}
        </div>
    ) : (
        actions
    )
    const presentation = layout.stacked ? 'presentation' : undefined
    const actionCell = (showActions || actions) && (
        <td className="fi-ta-cell" role={presentation} hidden={!showActions}>
            {actionButtons}
        </td>
    )
    const bounds = record.columnVisibility
    const rowColumns = bounds
        ? table.columns.map((column) =>
              Object.hasOwn(bounds, column.name)
                  ? { name: column.name, ...bounds[column.name] }
                  : column,
          )
        : table.columns
    const first = layout.firstColumn(record.layout ?? rowColumns, (index) =>
        isVisible(cells[index]),
    )
    const linkColumn =
        first ?? layout.indices.get(layout.visibleColumns[0]?.name)
    const fallback =
        first === undefined &&
        (clickable || reordering) &&
        t('filament-tables::table.bulk_actions.record', { key })
    const cellId =
        clickable &&
        first !== undefined &&
        // An editable cell's control labels itself, so the button uses the key alone.
        !['checkbox-column', 'select-column'].includes(cells[first].type)
            ? `${id}-cell`
            : undefined
    const activateRow = clickable
        ? (element: HTMLElement) =>
              hasRecordUrl ? open() : trigger.current?.(element)
        : undefined

    const description = record.description && (
        // The row button reads a clickable row's description, so hide it from browsing there.
        <span
            id={`${id}-description`}
            className="fi-sr-only"
            hidden={clickable || undefined}
        >
            {record.description}
        </span>
    )
    const link = clickable && (
        <ButtonRoot
            className="fi-ta-col"
            aria-labelledby={[`${id}-open`, cellId, `${id}-key`]
                .filter(Boolean)
                .join(' ')}
            aria-describedby={description ? `${id}-description` : undefined}
            disabled={loading}
            focusableWhenDisabled
            onClick={(event) => activateRow?.(event.currentTarget)}
        >
            <span id={`${id}-open`} className="fi-sr-only">
                {label}:
            </span>
            <span id={`${id}-key`} className="fi-sr-only">
                ({key})
            </span>
        </ButtonRoot>
    )

    function renderCell(index: number) {
        const { name, label: heading } = table.columns[index]
        const cell = cells[index]
        if (layout.isList && !isVisible(cell)) return null
        const listed = reordering ? undefined : record.cellTargets?.[name]
        // An action hidden for this record leaves the cell to the row.
        const target =
            listed && 'action' in listed && !isVisible(listed.action)
                ? undefined
                : listed
        const action = target && 'action' in target ? target.action : undefined
        const url = target && 'url' in target ? target : undefined
        const content = (
            <CellContext
                value={{
                    name,
                    save,
                    searchOptions,
                    edit,
                    busy: busy || loading,
                    label: t('filament-tables::table.columns.editable.label', {
                        column: heading || name,
                        record: labelSuffix,
                    }),
                    target: !!(url || action),
                    activateRow: target ? undefined : activateRow,
                }}
            >
                <Schema schema={[cell]} unwrapped />
            </CellContext>
        )
        // One button per cell, raised above the row's, so the two are never nested.
        const control = url ? (
            <ButtonRoot
                className="fi-ta-cell-target"
                disabled={loading}
                focusableWhenDisabled
                onClick={() => open(name, url.openUrlInNewTab)}
            >
                {content}
            </ButtonRoot>
        ) : action ? (
            <TableActionScope
                table={{ component: componentKey, key, ...selection }}
                refresh={refresh}
            >
                <ButtonScope
                    value={{
                        componentKey: action.key,
                        content,
                        className: 'fi-ta-cell-target',
                        shortcutsDisabled: !focused,
                        busy: loading,
                    }}
                >
                    <Schema schema={[action]} unwrapped />
                </ButtonScope>
            </TableActionScope>
        ) : target ? (
            <span className="fi-ta-cell-target">{content}</span>
        ) : (
            content
        )
        const names = index === first && cellId && isVisible(cell)
        const text =
            names && cell.type === 'text-column'
                ? (componentProps(cell, values) as unknown as TextColumnProps)
                : null
        // A text cell with a copy button, list toggle or description, or a
        // color cell, names its row by its values alone, without the names
        // of those extras.
        const rowLabel =
            text &&
            (text.copyable ||
                text.limitList ||
                text.descriptionAbove ||
                text.descriptionBelow)
                ? textColumnLabel(text)
                : names && cell.type === 'color-column'
                  ? colorColumnLabel(
                        componentProps(
                            cell,
                            values,
                        ) as unknown as ColorColumnProps,
                    )
                  : ''
        return (
            <>
                {layout.isList && heading && (
                    <span
                        className={
                            layout.stacked ? 'fi-ta-cell-label' : 'fi-sr-only'
                        }
                    >
                        {heading}
                    </span>
                )}
                <div
                    className="fi-ta-col"
                    id={index === first && !rowLabel ? cellId : undefined}
                >
                    {control}
                    {rowLabel && (
                        <span id={cellId} hidden>
                            {rowLabel}
                        </span>
                    )}
                </div>
            </>
        )
    }

    const withRowProps = useRecordRowProps(
        record,
        striped && !table.hasColumnsLayout,
    )
    const rowProps = {
        hidden,
        'data-selected': record.selected ? '' : undefined,
        onFocus: () => setFocused(true),
        onBlur: () => setFocused(false),
    }
    const className = clickable ? 'fi-ta-record fi-clickable' : 'fi-ta-record'
    if (table.hasColumnsLayout) {
        const afterContent = table.recordActionsPosition === 'after_content'
        const content = (
            <RecordLayout
                record={record}
                reordering={reordering}
                fallback={fallback}
                visible={layout.visible}
                renderCell={(name) => renderCell(layout.indices.get(name)!)}
                controls={!before && !afterContent && actionButtons}
            >
                {table.recordActionsPosition === 'before_cells' &&
                    actionButtons}
                {selectionCell}
                {table.recordActionsPosition === 'before_columns' &&
                    actionButtons}
                {link}
                {description}
            </RecordLayout>
        )
        if (reordering) return content
        return (
            <li {...withRowProps({ ...rowProps, className })}>
                {content}
                {afterContent && actionButtons}
            </li>
        )
    }

    const content = (
        <>
            {table.recordActionsPosition === 'before_cells' && actionCell}
            {selectionCell}
            {table.recordActionsPosition === 'before_columns' && actionCell}
            {layout.stacked || !layout.visibleColumns.length ? (
                <td
                    role={presentation}
                    className="fi-ta-cell fi-ta-record-content"
                >
                    {link}
                    {fallback}
                    {layout.visibleColumns.map(({ name }) => {
                        const index = layout.indices.get(name)!
                        if (
                            !layout.visible(rowColumns[index]) ||
                            !isVisible(cells[index])
                        )
                            return null
                        return <div key={name}>{renderCell(index)}</div>
                    })}
                    {description}
                </td>
            ) : (
                layout.visibleColumns.map((column) => {
                    const index = layout.indices.get(column.name)!
                    return (
                        <td key={column.name} className={cellClassName(column)}>
                            {index === linkColumn && link}
                            {index === linkColumn && fallback}
                            {layout.visible(rowColumns[index]) &&
                                renderCell(index)}
                            {index === linkColumn && description}
                        </td>
                    )
                })
            )}
            {!before && actionCell}
        </>
    )

    if (reordering) return content
    return (
        <tr
            {...withRowProps({
                ...rowProps,
                role: layout.stacked ? 'listitem' : undefined,
                className: layout.stacked
                    ? className
                    : clickable
                      ? 'fi-ta-row fi-clickable'
                      : 'fi-ta-row',
            })}
        >
            {content}
        </tr>
    )
}

const childHeading = {
    h1: 'h2',
    h2: 'h3',
    h3: 'h4',
    h4: 'h5',
    h5: 'h6',
    h6: 'p',
} as const

// A missing or incomplete snapshot must not clear the field on confirmation.
export function isPickerTable(table: TableProps) {
    return (
        Array.isArray(table.records) &&
        Array.isArray(table.columns) &&
        Array.isArray(table.selectedOptions) &&
        table.selectedOptions.length === (table.recordSelection?.count ?? 0) &&
        (table.selectedOptions.length
            ? !!table.recordSelection?.token
            : !table.recordSelection)
    )
}

export interface TablePickerState {
    content: ReactNode
    clearSelection: ReactNode
    options: NonNullable<TableProps['selectedOptions']>
    token?: string
    description: string
    loading: boolean
    deselect: (key: string) => void
}

export function Table({
    componentKey,
    initial,
    live,
    schema,
    retry,
    picker,
    refreshedAt,
}: {
    componentKey: string
    initial: TableProps
    live?: Record<string, unknown>
    schema: SchemaComponent[]
    retry?: () => Promise<void>
    picker?: {
        multiple: boolean
        confirming: boolean
        onClear: () => void
        render: (selection: TablePickerState) => ReactNode
    }
    refreshedAt?: number
}) {
    const t = useTranslations()
    const { read } = useComponentMethod(componentKey)
    const errorNotifications = useContext(ErrorNotificationsContext)
    const form = useContext(FormContext)
    const workspace = useContext(AgentWorkspaceContext)
    const embedded = useContext(EmbeddedSchemaContext)
    const surface = useContext(SurfaceActivityContext)
    const draft = useRef<FilterDraft>(null)
    const isVisible = useSchemaVisibility()
    const values = useFieldState()?.shownValues ?? {}
    const [loaded, setLoaded] = useState<TableProps | null>(null)
    const [filters, setFilters] = useState(
        initial.appliedFilters ?? emptyFilters,
    )
    const [filterErrors, setFilterErrors] = useState<MethodError['errors']>()
    const [filterResets, setFilterResets] = useState<string[]>([])
    const [badgesWritten, setBadgesWritten] = useState<number>()
    const [announcement, setAnnouncement] = useState<
        { bulk: string } | { message: string }
    >()
    const [selectionError, setSelectionError] = useState('')
    const orderRequest = useRef<AbortController | null>(null)
    const [savingOrder, setSavingOrder] = useState<string[]>()
    const [reorderError, setReorderError] = useState('')
    const [outcomes, setOutcomes] = useState<{
        records: BulkActionResult['bulkResults']
        summary: string
        offset: number
    }>()
    const [actionPending, setActionPending] = useState(false)
    const root = useRef<HTMLDivElement>(null)
    const pageCheckbox = useRef<HTMLButtonElement>(null)
    const rangeAnchor = useRef<string | null>(null)
    const methodsUrl = useContext(MethodsUrlContext)
    const inheritedTransport = useContext(MethodTransportContext)
    const clearers = useRef(new Map<string, () => void>())
    const [pending, setPending] = useState<
        Selection | 'openRecord' | 'selecting' | 'applyingFilter'
    >()
    const [stale, setStale] = useState<Selection>()
    const refuseRefresh = useContext(RefuseRefreshContext)
    const [reads] = useState(() => new RequestQueue())
    const request = useRef<AbortController | null>(null)
    const blocksRefresh = useRef(false)
    const refreshing = useRef(false)
    const automaticRead = useRef(false)
    const refreshHolds = useRef(0)
    const [saves, setSaves] = useState(0)
    const deferred = useRef<{
        next: Selection
        mutation?: SelectionChange
    } | null>(null)
    const completionRefresh = useRef(false)
    const resumeRefresh = useRef<(activeTab?: string) => void>(() => {})
    const queued = useRef(false)
    const refreshOnFailure = useRef(false)
    const wanted = useRef<Selection | null>(null)
    const inFlight = useRef<Selection | null>(null)
    const shownKey = useRef(componentKey)
    const loading =
        !!pending || actionPending || !!savingOrder || !!picker?.confirming
    const table = loaded ?? initial
    const { reordering, reorderRecordsTriggerAction } = table
    const useFormSlots = form && !picker
    const emptyState = (
        useFormSlots ? schema : (table.emptyState ?? schema)
    ).filter((node) => node.type !== 'slot' || node.props.slot === 'emptyState')
    const actionSlots = (
        useFormSlots ? schema : (table.layoutSlots ?? schema)
    ).filter(
        (node) =>
            node.type === 'slot' &&
            (node.props.slot === 'headerActions' ||
                node.props.slot === 'toolbarActions' ||
                node.props.slot === 'header' ||
                node.props.slot === 'footer'),
    )
    const selected = table.recordSelection
    const slots = visibleActions(actionSlots)
    function slot(name: string) {
        return slots.find(
            (node) => node.type === 'slot' && node.props.slot === name,
        )
    }
    const customHeader = slot('header')
    const customFooter = slot('footer')
    function contains(nodes: SchemaComponent[], type: string): boolean {
        return nodes.some(
            (node) =>
                isVisible(node) &&
                node.type !== 'table' &&
                (node.type === type || contains(node.schema ?? [], type)),
        )
    }
    function placed(type: string) {
        return (
            !customHeader ||
            contains([customHeader], type) ||
            (!!customFooter && contains([customFooter], type))
        )
    }
    const token = selected?.token
    const current = useRef({ token, componentKey, active: true })
    useLayoutEffect(() => {
        current.current = { token, componentKey, active: true }
        return () => {
            current.current.active = false
        }
    }, [token, componentKey])

    function hasBulk(nodes: SchemaComponent[]): boolean {
        return nodes.some(
            (node) =>
                isVisible(node) &&
                node.type !== 'table' &&
                ((isBulk(node) && !node.props.hiddenTrigger) ||
                    hasBulk(node.schema ?? [])),
        )
    }

    function bulkComponent(
        nodes: SchemaComponent[],
        key: string,
    ): SchemaComponent | undefined {
        for (const node of nodes) {
            if (!isVisible(node) || node.type === 'table') continue
            if (
                isBulk(node) &&
                (node.key === key || node.props.action?.component === key)
            )
                return node
            const child = bulkComponent(node.schema ?? [], key)
            if (child) return child
        }
    }

    function visibleActions(nodes: SchemaComponent[]): SchemaComponent[] {
        return nodes.map((node) => {
            if (!isVisible(node)) return node
            if (isBulk(node) && (!selected || reordering))
                return {
                    type: node.type,
                    key: node.key,
                    hidden: true,
                    props: {},
                }
            if (!node.schema || node.type === 'table') return node
            return { ...node, schema: visibleActions(node.schema) }
        })
    }

    const selectable =
        !reordering &&
        (!!picker ||
            hasBulk(
                actionSlots.filter(
                    (slot) =>
                        slot.type === 'slot' &&
                        (slot.props.slot === 'toolbarActions'
                            ? placed('table-toolbar-actions')
                            : slot.props.slot !== 'headerActions' ||
                              placed('table-header-actions')),
                ),
            ))
    const focused = useRef<HTMLElement | null>(null)
    useLayoutEffect(() => {
        if (
            focused.current &&
            !focused.current.isConnected &&
            document.activeElement === document.body
        ) {
            if (pageCheckbox.current && !pageCheckbox.current.disabled)
                pageCheckbox.current.focus()
            else root.current?.focus()
        }
    }, [table, outcomes])

    useLayoutEffect(() => {
        setSavingOrder(undefined)
        return () => {
            orderRequest.current?.abort()
            orderRequest.current = null
            request.current?.abort()
            request.current = null
            deferred.current = null
            refreshing.current = queued.current = false
            refreshOnFailure.current = false
            automaticRead.current = completionRefresh.current = false
        }
    }, [componentKey, form?.resetVersion])

    // Scoping IDs in a repeater copies the props, but only a new server
    // render replaces the initial records array. A new render or a form reset
    // reloads the selection the user chose instead of resetting it, so the
    // records and the form's empty state slot stay current.
    useLayoutEffect(() => {
        // Let a slow automatic read finish under continuous writes.
        if (
            refreshing.current ||
            (shownKey.current === componentKey &&
                (refreshHolds.current > 0 ||
                    (request.current && blocksRefresh.current)))
        ) {
            queued.current = true
            return
        }
        request.current?.abort()
        request.current = null
        setReorderError('')
        const selection =
            shownKey.current === componentKey
                ? (inFlight.current ?? wanted.current)
                : null
        const applyingFilters =
            inFlight.current !== null && inFlight.current.filters !== filters
        inFlight.current = null
        if (shownKey.current !== componentKey) {
            setActionPending(false)
            setAnnouncement(undefined)
            setOutcomes(undefined)
            setSelectionError('')
        }
        shownKey.current = componentKey
        setStale(undefined)
        // Restarting a user read must not enable the previous page's controls.
        if (pending === 'openRecord') setPending(undefined)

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
            (applyingFilters ||
                selection.selection ||
                selection.reordering !== initial.reordering ||
                selection.columnState ||
                selection.search ||
                selection.columnSearches ||
                initial.search ||
                initial.columnSearches ||
                Object.keys(selection.filters ?? emptyFilters).length ||
                Object.keys(initial.appliedFilters ?? {}).length ||
                selection.page !==
                    ('page' in initial ? initial.page : undefined) ||
                selection.cursor !== initial.cursor ||
                selection.tab !== initial.activeTab ||
                selection.perPage !== initial.perPage ||
                selection.grouping !== initial.grouping ||
                selection.groupingDirection !== groupDirection(initial) ||
                selection.sort !== initial.sort ||
                selection.direction !== initial.direction)
        ) {
            if (applyingFilters) refreshOnFailure.current = true
            void requestRecords(selection, { reloading: !applyingFilters })
            // Restart an edit against fresh data once, then let it finish under repeated polls.
            if (applyingFilters) blocksRefresh.current = true
        } else {
            showInitial()
        }
    }, [componentKey, initial.records, form?.resetVersion])

    const { cursor, perPage, sort, direction, columns, records } = table
    const layout = useTableColumnLayout(root, table)
    const { visibleColumns } = layout
    const page = 'page' in table ? table.page : undefined
    const hasNextPage =
        'total' in table
            ? table.total > table.page * perPage
            : 'page' in table
              ? table.hasMore
              : !!table.nextCursor
    const { grouping, search, columnSearches } = table
    const groupingDirection = groupDirection(table)
    const conditions = JSON.stringify([columnSearches, filters])
    // The page's other components read the records the table lists, so they follow its accepted query.
    const pageTablesUrl =
        picker || embedded || surface || form ? null : methodsUrl
    const listed = JSON.stringify(
        listedQuery(table.activeTab, filters, search, columnSearches),
    )
    useEffect(() => {
        // Components rendered with the page start from its initial query.
        if (pageTablesUrl)
            publishListedQuery(
                pageTablesUrl,
                componentKey,
                listedQuery(
                    initial.activeTab,
                    initial.appliedFilters ?? emptyFilters,
                    initial.search,
                    initial.columnSearches,
                ),
                false,
            )
    }, [pageTablesUrl, componentKey, initial])
    useEffect(() => {
        if (pageTablesUrl)
            publishListedQuery(
                pageTablesUrl,
                componentKey,
                JSON.parse(listed),
                true,
            )
    }, [pageTablesUrl, componentKey, initial, listed])
    useEffect(
        () => () => {
            if (pageTablesUrl)
                publishListedQuery(
                    pageTablesUrl,
                    componentKey,
                    undefined,
                    false,
                )
        },
        [pageTablesUrl, componentKey],
    )
    useLayoutEffect(() => {
        rangeAnchor.current = null
    }, [
        page,
        cursor,
        perPage,
        table.activeTab,
        search,
        conditions,
        grouping,
        groupingDirection,
        reordering,
    ])
    const hasPendingSearch =
        typeof pending === 'object' &&
        (pending.search !== search || pending.columnSearches !== columnSearches)
    const searching =
        hasPendingSearch &&
        pending.tab === table.activeTab &&
        pending.grouping === grouping &&
        pending.groupingDirection === groupingDirection &&
        pending.sort === sort &&
        pending.direction === direction
    // Until the last cell save finishes, users can replace a queued page change.
    const pagingWhileSaving =
        saves > 0 &&
        typeof pending === 'object' &&
        pending.tab === table.activeTab &&
        pending.filters === filters &&
        !pending.resetFilters &&
        !hasPendingSearch &&
        (pending.page !== page || pending.cursor !== cursor)
    const displayed = {
        reordering,
        filters,
        search,
        columnSearches,
        sort,
        direction,
        grouping,
        groupingDirection,
        page,
        cursor,
        perPage,
        tab: table.activeTab,
        columnState: columnState(table.columnManager),
    }
    const selection = {
        ...displayed,
        ...(token && { selection: token }),
    }
    useLayoutEffect(() => {
        resumeRefresh.current = (activeTab) => {
            if (
                refreshHolds.current ||
                !queued.current ||
                request.current ||
                !current.current.active
            )
                return
            queued.current = false
            const completed = completionRefresh.current
            completionRefresh.current = false
            const pending = deferred.current
            deferred.current = null
            void requestRecords(pending?.next ?? wanted.current ?? selection, {
                reloading: !pending && !completed,
                change: pending?.mutation,
                activeTab,
            })
        }
    })

    function holdRefresh(reason: 'bulk' | 'save' = 'bulk') {
        refreshHolds.current++
        if (reason === 'save') setSaves((count) => count + 1)
        setLoaded((loaded) => loaded ?? table)
        if (automaticRead.current && request.current) {
            request.current.abort()
            request.current = null
            inFlight.current = null
            automaticRead.current = refreshing.current = false
            queued.current = true
            setPending(undefined)
        }
        let released = false
        return () => {
            if (released) return
            released = true
            refreshHolds.current--
            if (reason === 'save') setSaves((count) => count - 1)
            queueMicrotask(() => resumeRefresh.current())
        }
    }

    const available = records.filter(
        (record) => record.selectable !== false || record.selected,
    )
    const checked = available.filter((record) => record.selected).length
    const pageChecked = available.length > 0 && checked === available.length
    const cap = table.maxSelectableRecords
    const pageOverCap =
        cap === 1
            ? available.length > 1
            : cap !== undefined &&
              (selected?.count ?? 0) + available.length - checked > cap
    const summary = selectionSummary(t, selected, checked)
    const selectionDescription =
        !picker && !placed('table-selection-indicator')
            ? undefined
            : cap === undefined || picker?.multiple === false
              ? summary
              : t('filament-tables::table.selection_indicator.maximum', {
                    summary,
                    count: cap,
                })

    function refreshAfterAction(recordsUpdated: boolean) {
        if (
            !current.current.active ||
            current.current.componentKey !== componentKey
        )
            return
        if (table.tabs) setBadgesWritten(performance.now())
        if (recordsUpdated) return
        if (request.current) {
            queued.current = true
            wanted.current ??= selection
        } else {
            void requestRecords(wanted.current ?? selection, {
                reloading: true,
            })
        }
    }

    // Header, toolbar and bulk actions belong to the table but to no record.
    const tableScope = useMemo(() => ({ activity: surface }), [surface])
    const latestRefresh = useRef(refreshAfterAction)
    useLayoutEffect(() => {
        latestRefresh.current = refreshAfterAction
    })
    const pageTargets = useContext(FormTargetsContext)
    const pageTables = pageTargets?.tables
    useLayoutEffect(() => {
        if (!pageTables) return
        const refresh = () => latestRefresh.current(false)
        pageTables.add(refresh)
        return () => {
            pageTables.delete(refresh)
        }
    }, [pageTables])

    // A `tableActionRecord` link can name a record on another page. Load its
    // row so its action can open the dialog. A row on this page opens its own.
    const [linked, setLinked] = useState<TableProps['records'][number]>()
    const opening = useRef(displayed)
    useEffect(() => {
        const query = new URLSearchParams(location.search)
        const name = query.get('tableAction')
        const key = query.get('tableActionRecord')
        const claimed = pageTargets?.actions.openedFromUrl
        // Only a table with record actions can open a row's dialog.
        if (!name || key === null || !claimed || !initial.recordActionsPosition)
            return
        let cancelled = false
        const controller = new AbortController()
        // Run after the rows' actions, which claim a link to a displayed record.
        queueMicrotask(() => {
            const claim = `table:${name}:${key}`
            if (
                cancelled ||
                claimed.has(claim) ||
                claimed.has(`tableAction:${name}:${key}`)
            )
                return
            claimed.add(claim)
            if (initial.records.some((record) => record.key === key)) return
            read(
                'getRecord',
                { ...opening.current, key, linked: true },
                controller.signal,
            )
                .then((response) => {
                    const { record } = response.result as {
                        record: TableProps['records'][number] | null
                    }
                    if (record) setLinked(record)
                    else
                        notifyError(
                            t('filament-actions::edit.single.unavailable'),
                        )
                })
                .catch(() => {
                    if (!controller.signal.aborted)
                        notifyError(
                            t('filament-actions::edit.single.unavailable'),
                        )
                })
        })
        return () => {
            cancelled = true
            controller.abort()
        }
    }, [])

    const actionTransport = useMemo<FormTransport>(
        () => async (methodRequest, signal, mode, repeat, unsavedDraft) => {
            if (methodRequest.table || methodRequest.method === 'getRecords')
                return inheritedTransport
                    ? inheritedTransport(
                          methodRequest,
                          signal,
                          mode,
                          repeat,
                          unsavedDraft,
                      )
                    : callMethod(methodsUrl, methodRequest, signal)
            const owner = bulkComponent(actionSlots, methodRequest.component)
            const transportRequest = {
                ...methodRequest,
                table: {
                    component: componentKey,
                    ...(owner ? selection : displayed),
                },
            }
            if (!owner) {
                const response = await (inheritedTransport
                    ? inheritedTransport(
                          transportRequest,
                          signal,
                          mode,
                          repeat,
                          unsavedDraft,
                      )
                    : callMethod(methodsUrl, transportRequest, signal))
                return afterTableAction(
                    response,
                    methodRequest.method,
                    methodRequest.arguments,
                    mode === 'write',
                    refreshAfterAction,
                )
            }
            const isCurrent = () =>
                current.current.active &&
                current.current.componentKey === componentKey &&
                current.current.token === token
            if (!isCurrent())
                throw new Error(
                    t(
                        'filament-tables::table.selection_indicator.errors.changed',
                    ),
                )
            const writing =
                mode === 'write' || methodRequest.method === 'applySurface'
            const surface =
                'surfaces' in owner
                    ? owner.surfaces?.[String(methodRequest.arguments.surface)]
                    : undefined
            const submitted = methodRequest.arguments.request as
                { component?: string; method?: string } | undefined
            const applies =
                methodRequest.method === 'applySurface' &&
                surface?.applyForm != null &&
                surface.key === methodRequest.arguments.key &&
                submitted?.component === surface.applyForm &&
                submitted?.method === 'submit'
            const release = writing ? holdRefresh() : undefined
            if (writing) setActionPending(true)
            try {
                let response = await (inheritedTransport
                    ? inheritedTransport(
                          transportRequest,
                          signal,
                          mode,
                          repeat,
                          unsavedDraft,
                      )
                    : callMethod(methodsUrl, transportRequest, signal))
                if (!isCurrent() || signal?.aborted) return response
                if (methodRequest.method === 'action')
                    response = bulkFeedback(response, t)
                else if (
                    applies &&
                    response.result &&
                    typeof response.result === 'object'
                )
                    response = {
                        ...response,
                        result: bulkFeedback(
                            response.result as MethodResponse,
                            t,
                        ),
                    }
                const result =
                    methodRequest.method === 'action'
                        ? bulkResult(response.result)
                        : applies
                          ? bulkResult(
                                (response.result as MethodResponse | null)
                                    ?.result,
                            )
                          : undefined
                if (result) {
                    const counts = new Map<string, number>()
                    const completed = []
                    const other = []
                    for (const outcome of result.bulkResults) {
                        if (outcome.status === 'completed')
                            completed.push(outcome)
                        else other.push(outcome)
                        counts.set(
                            outcome.status,
                            (counts.get(outcome.status) ?? 0) + 1,
                        )
                    }
                    const summary = Array.from(counts, ([status, count]) =>
                        t(
                            `filament-tables::table.bulk_actions.counts.${status}`,
                            {
                                count,
                            },
                        ),
                    ).join(t('filament-tables::table.bulk_actions.separator'))
                    setOutcomes({
                        records: other.concat(completed),
                        summary,
                        offset: 0,
                    })
                    setAnnouncement({ bulk: summary })
                    request.current?.abort()
                    request.current = null
                    inFlight.current = null
                    queued.current = true
                    completionRefresh.current = true
                    const next = { ...selection }
                    if (result.deselectRecordsAfterCompletion !== false) {
                        delete next.selection
                        wanted.current = null
                        setLoaded({
                            ...table,
                            recordSelection: undefined,
                            records: table.records.map((record) => ({
                                ...record,
                                selected: undefined,
                            })),
                        })
                    }
                    wanted.current = next
                }
                return response
            } catch (error) {
                if (
                    isCurrent() &&
                    !signal?.aborted &&
                    error instanceof MethodError
                ) {
                    const submitting =
                        methodRequest.method === 'action' || applies
                    const conflict =
                        !!token &&
                        submitting &&
                        error.status === 409 &&
                        !error.operationRefused
                    const validation = error.errors?.['arguments.selection']
                    if (conflict || validation) {
                        const message = conflict
                            ? t(
                                  applies
                                      ? 'filament-tables::table.selection_indicator.errors.modal_conflict'
                                      : 'filament-tables::table.selection_indicator.errors.conflict',
                              )
                            : Array.isArray(validation)
                              ? validation.join(' ')
                              : validation!
                        setSelectionError(message)
                        wanted.current = selection
                        queued.current = true
                        if (conflict || (submitting && error.status === 422))
                            throw new MethodError(
                                conflict ? message : error.message,
                                error.status,
                                {
                                    csrfTokenMismatch: error.csrfTokenMismatch,
                                    operationRefused: true,
                                    redirected: error.redirected,
                                    errors: error.errors,
                                    displayMessage: conflict
                                        ? message
                                        : error.displayMessage,
                                },
                            )
                    }
                }
                throw error
            } finally {
                if (
                    current.current.active &&
                    current.current.componentKey === componentKey &&
                    writing
                )
                    setActionPending(false)
                release?.()
            }
        },
        [
            componentKey,
            token,
            filters,
            sort,
            direction,
            page,
            cursor,
            perPage,
            inheritedTransport,
            methodsUrl,
            schema,
            table,
            t,
        ],
    )

    function showInitial() {
        wanted.current = null
        setPending(undefined)
        setLoaded(null)
        setFilters(initial.appliedFilters ?? emptyFilters)
    }

    async function requestRecords(
        next: Selection,
        {
            key,
            column,
            newTab = false,
            reloading = false,
            change,
            activeTab = table.activeTab,
            onApplied,
            debounce,
        }: {
            key?: string
            /** Opens this column's cell URL instead of the row's. */
            column?: string
            newTab?: boolean
            reloading?: boolean
            change?: SelectionChange | { columnManager: ColumnState | null }
            activeTab?: string
            onApplied?: (filters: Filters) => void
            debounce?: number
        } = {},
    ) {
        if (picker?.confirming) return
        const mutation =
            change && !('columnManager' in change) ? change : undefined
        const pendingRead =
            key !== undefined
                ? 'openRecord'
                : change || (token && !next.selection)
                  ? 'selecting'
                  : onApplied
                    ? 'applyingFilter'
                    : next
        if (
            key === undefined &&
            refreshHolds.current &&
            (reloading || saves > 0)
        ) {
            queued.current = true
            // A user choice supersedes an automatic refresh, not the other way round.
            if (!reloading) {
                deferred.current = { next, mutation }
                setPending(pendingRead)
            }
            return
        }
        const interrupted = refreshing.current
        const switching = key === undefined && next.tab !== activeTab
        if (request.current) {
            if (
                reloading ||
                (!interrupted && (key !== undefined || !inFlight.current))
            )
                return
            request.current.abort()
            refreshOnFailure.current ||= queued.current
            queued.current = false
        }
        const controller = new AbortController()
        request.current = controller
        // A tab opened after the URL arrives would no longer count as the user's click.
        const tab =
            key !== undefined && newTab ? window.open('', '_blank') : null
        if (tab) tab.opener = null
        automaticRead.current = reloading
        // A refresh must not interrupt a selection change or a server update to the draft.
        const protectRead =
            key === undefined &&
            !reloading &&
            !!(
                change ||
                token ||
                onApplied ||
                next.resetFilters ||
                next.reordering ||
                reordering
            )
        blocksRefresh.current = !!debounce || protectRead
        refreshing.current = reloading && !form
        const { signal } = controller
        const finishSlotRead =
            key === undefined && useFormSlots ? form.beginSlotRead() : undefined
        let refreshedSlots: SchemaComponent[] | undefined
        let rejected = false
        if (key === undefined) inFlight.current = next
        if (!refreshing.current) setPending(pendingRead)
        if (!reloading) setFilterErrors(undefined)

        async function readPage() {
            signal.throwIfAborted()
            if (key !== undefined)
                return read(
                    'openRecord',
                    { ...next, key, ...(column !== undefined && { column }) },
                    signal,
                )
            const readSignal = refreshing.current
                ? AbortSignal.any([signal, AbortSignal.timeout(15000)])
                : signal

            // A named list can restrict the selections offered by the previous tab.
            while (true) {
                try {
                    return await read(
                        'getRecords',
                        { ...next, ...change },
                        readSignal,
                    )
                } catch (error) {
                    if (
                        readSignal.aborted ||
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
                        } else if (
                            field === 'arguments.search' &&
                            next.search
                        ) {
                            next = { ...next, search: undefined }
                        } else if (
                            field.startsWith('arguments.columnSearches.')
                        ) {
                            const name = field.slice(
                                'arguments.columnSearches.'.length,
                            )
                            if (!Object.hasOwn(next.columnSearches ?? {}, name))
                                continue
                            next = {
                                ...next,
                                columnSearches: withColumnSearch(
                                    next.columnSearches,
                                    name,
                                    '',
                                ),
                            }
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
                    inFlight.current = next
                }
            }
        }

        try {
            // Mark the previous rows stale immediately, but wait for a pause in typing before reading.
            if (debounce) {
                await new Promise<void>((resolve) => {
                    const timer = setTimeout(resolve, debounce)
                    signal.addEventListener(
                        'abort',
                        () => {
                            clearTimeout(timer)
                            resolve()
                        },
                        { once: true },
                    )
                })
                if (signal.aborted) return
                // This read already includes refreshes received while typing.
                blocksRefresh.current = protectRead
                refreshOnFailure.current ||= queued.current
                if (!completionRefresh.current) queued.current = false
            }
            const response = await reads.run(readPage)
            if (signal.aborted) return
            const { result } = response
            rejected = Boolean(
                response.outcome || hasValidationErrors(response) || !result,
            )
            if (rejected) throw new Error()

            if (key === undefined) {
                const page = result as TableProps
                if (picker && !isPickerTable(page)) throw new Error()
                // Reorder reads are flat. Keep the original grouping for when the user finishes.
                if (page.reordering) {
                    page.grouping = next.grouping
                    page.groupingDirection = next.groupingDirection
                }
                if (
                    page.activeTab !== undefined &&
                    page.activeTab !== activeTab
                ) {
                    activeTab = page.activeTab
                    const url = new URL(window.location.href)
                    url.searchParams.set('tab', activeTab)
                    window.history.replaceState(window.history.state, '', url)
                }
                refreshedSlots = [
                    ...(page.emptyState ?? []),
                    ...(page.layoutSlots ?? []),
                ]
                const { resetFilters, ...accepted } = next
                const applied =
                    page.appliedFilters ?? next.filters ?? emptyFilters
                // A queued poll can restore a page that briefly disappeared.
                // Always accept a new selection token or a corrected tab first.
                if (!queued.current || !reloading || switching)
                    wanted.current = {
                        ...accepted,
                        reordering: page.reordering,
                        page: 'page' in page ? page.page : undefined,
                        cursor: page.cursor,
                        perPage: page.perPage,
                        tab: page.activeTab,
                        sort: page.sort,
                        direction: page.direction,
                        filters: applied,
                        search: page.search,
                        columnSearches: page.columnSearches,
                        grouping: page.grouping,
                        groupingDirection: groupDirection(page),
                        columnState: columnState(page.columnManager),
                        selection: page.recordSelection?.token,
                    }
                else
                    wanted.current = {
                        ...accepted,
                        reordering: page.reordering,
                        selection: page.recordSelection?.token,
                    }
                if (token && !page.recordSelection)
                    setAnnouncement((previous) => ({
                        message:
                            previous && 'bulk' in previous
                                ? t(
                                      'filament-tables::table.bulk_actions.finished_and_cleared',
                                      {
                                          summary: previous.bulk,
                                      },
                                  )
                                : t(
                                      'filament-tables::table.selection_indicator.announcements.cleared',
                                  ),
                    }))
                else if (mutation && page.recordSelection) {
                    let change: string
                    if ('selectAll' in mutation)
                        change = t(
                            'filament-tables::table.selection_indicator.announcements.selected_all',
                        )
                    else {
                        const selecting = 'select' in mutation
                        const keys = selecting
                            ? mutation.select
                            : mutation.deselect
                        change =
                            keys.length === 1
                                ? t(
                                      selecting
                                          ? 'filament-tables::table.selection_indicator.announcements.selected_record'
                                          : 'filament-tables::table.selection_indicator.announcements.deselected_record',
                                      { key: keys[0] },
                                  )
                                : t(
                                      selecting
                                          ? 'filament-tables::table.selection_indicator.announcements.selected_page'
                                          : 'filament-tables::table.selection_indicator.announcements.deselected_page',
                                  )
                    }
                    setAnnouncement({
                        message: t(
                            'filament-tables::table.selection_indicator.announcements.changed',
                            {
                                change,
                                summary: selectionSummary(
                                    t,
                                    page.recordSelection,
                                ),
                            },
                        ),
                    })
                }
                if (mutation || page.activeTab !== table.activeTab)
                    setOutcomes(undefined)
                if (!reloading) setSelectionError('')
                setReorderError('')
                setStale(undefined)
                setLoaded(page)
                setFilters(applied)
                if (!next.filters || switching) setFilterResets([])
                else if (resetFilters) setFilterResets(resetFilters)
                onApplied?.(applied)
            } else {
                if (typeof result !== 'string' || !isSafeUrl(result))
                    throw new Error()
                if (tab) tab.location.replace(new URL(result, document.baseURI))
                else window.location.assign(result)
            }
            return true
        } catch (error) {
            tab?.close()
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
                    (error instanceof MethodError &&
                        (error.status >= 500 || error.staleAssets)))
            ) {
                setStale(next)
                return
            }
            if (reloading) {
                if (!picker) showInitial()
            } else {
                // Superseded reads may have absorbed a refresh of the last accepted records.
                queued.current ||= refreshOnFailure.current
                if (interrupted && wanted.current) setStale(wanted.current)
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
            if (
                error instanceof MethodError &&
                error.errors?.['arguments.selection']
            ) {
                const message = error.errors['arguments.selection']
                setSelectionError(
                    Array.isArray(message) ? message.join(' ') : message,
                )
                // A plain read drops an expired token but keeps a valid selection after a cap refusal.
                if (!picker && mutation && next.selection) queued.current = true
                return
            }
            if (picker) {
                setSelectionError(t('filament-tables::table.load_failed'))
                return
            }
            if (!reloading || !(rejected || refused(error)))
                notifyRequestFailure(
                    errorNotifications,
                    error instanceof MethodError ? error.status : undefined,
                    {
                        title:
                            key === undefined
                                ? t('filament-tables::table.load_failed')
                                : t('filament-tables::table.open_failed'),
                    },
                )
        } finally {
            finishSlotRead?.(refreshedSlots)
            if (!signal.aborted) {
                request.current = null
                inFlight.current = null
                refreshOnFailure.current = false
                blocksRefresh.current = false
                automaticRead.current = false
                refreshing.current = false
                setPending(undefined)
                resumeRefresh.current(activeTab)
            }
        }
    }

    function load(
        change: Partial<Selection>,
        options?: { onApplied?: (filters: Filters) => void; debounce?: number },
    ) {
        void requestRecords(
            {
                ...(deferred.current?.next ?? inFlight.current ?? selection),
                cursor: undefined,
                page: page === undefined ? undefined : 1,
                ...change,
            },
            options,
        )
    }

    function recordLabel(record: TableProps['records'][number]) {
        for (const cell of record.cells) {
            if (cell.type !== 'text-column' || !isVisible(cell)) continue
            const label = textColumnLabel(
                componentProps(cell, values) as unknown as TextColumnProps,
            )
            if (label) return label
        }
        return record.key
    }

    async function saveOrder(order: string[], movedKey: string) {
        const { reorderToken } = table
        if (
            !reordering ||
            !reorderToken ||
            loading ||
            stale ||
            refreshHolds.current ||
            (request.current && !automaticRead.current)
        )
            return

        const release = holdRefresh()
        const controller = new AbortController()
        orderRequest.current = controller
        setSavingOrder(order)
        setReorderError('')
        try {
            const response = await read(
                'reorderTable',
                {
                    ...displayed,
                    reorderToken,
                    movedKey,
                    toIndex: order.indexOf(movedKey),
                },
                controller.signal,
                'isolated',
            )
            if (controller.signal.aborted) return
            if (
                response.outcome ||
                hasValidationErrors(response) ||
                response.result !== null
            )
                throw new Error()

            queued.current = false
            const refreshed = await requestRecords(selection)
            if (!controller.signal.aborted && !refreshed) setStale(selection)
        } catch (error) {
            if (controller.signal.aborted) return
            const index = records.findIndex((record) => record.key === movedKey)
            announce(
                t('filament::components/reorder.cancel', {
                    label: recordLabel(records[index]),
                    position: index + 1,
                    total: records.length,
                }),
                { priority: 'assertive' },
            )
            const status =
                error instanceof MethodError ? error.status : undefined
            setReorderError(
                t(
                    status === 409
                        ? 'filament-tables::table.reordering.conflict'
                        : status === 403 || status === 422
                          ? 'filament-tables::table.reordering.unavailable'
                          : 'filament-tables::table.reordering.failure',
                ),
            )
            setStale(selection)
        } finally {
            if (orderRequest.current === controller) {
                orderRequest.current = null
                setSavingOrder(undefined)
            }
            release()
        }
    }

    function applySearch(value: string, name?: string) {
        if (saves > 0 || (request.current && !refreshing.current)) return false
        if (name === undefined) {
            load({ search: value || undefined })
        } else {
            load({
                columnSearches: withColumnSearch(columnSearches, name, value),
            })
        }
        return true
    }

    const searches = []
    if (search)
        searches.push({
            name: '',
            value: search,
            remove:
                saves > 0 && !(table.searchable && placed('table-search'))
                    ? undefined
                    : () => {
                          const clear = clearers.current.get('')
                          if (clear) clear()
                          else applySearch('')
                      },
        })
    for (const [name, value] of Object.entries(columnSearches ?? {})) {
        const column = columns.find((column) => column.name === name)
        searches.push({
            name,
            label:
                column?.label ||
                table.columnManager?.columns.find((item) => item.name === name)
                    ?.label ||
                name,
            value,
            // Only mounted fields can queue a change during a cell save.
            remove: column?.individuallySearchable
                ? () => clearers.current.get(name)?.()
                : saves > 0
                  ? undefined
                  : () => applySearch('', name),
        })
    }

    function applySuggestedFilter({ field, filter, value }: AgentTableChange) {
        const next =
            value === ''
                ? removeFilter(
                      filters,
                      filter ?? field,
                      filter === undefined ? null : field,
                  )
                : setFilter(filters, field, value, filter)
        const readValue = (values: Filters) =>
            ownValue(fields(values, filter), field) ?? null

        load(
            { filters: next },
            {
                onApplied: (applied) => {
                    // Keep unrelated edits and any change made while the records were loading.
                    draft.current?.setValues((values) =>
                        (readValue(values) ?? '') === (readValue(filters) ?? '')
                            ? setFilter(
                                  values,
                                  field,
                                  readValue(applied),
                                  filter,
                              )
                            : values,
                    )
                },
            },
        )
    }

    useLayoutEffect(() => {
        if (!workspace || form || embedded || surface) return

        const available = () =>
            workspace.tables.get(componentKey) === target &&
            root.current?.checkVisibility({
                visibilityProperty: true,
            }) &&
            !target.isLoading()

        const review = (change: AgentTableChange) => {
            if (!available()) return
            const { kind, field, filter, value } = change
            if (kind === 'sort') {
                if (
                    reordering ||
                    filter !== undefined ||
                    (value !== 'asc' && value !== 'desc')
                )
                    return
                const description = describeSort(t, table, field, value)
                if (!description) return
                return {
                    description,
                    apply: () => load({ sort: field, direction: value }),
                }
            }

            if (
                kind !== 'filter' ||
                typeof value !== 'string' ||
                !draft.current
            )
                return
            const schema =
                filter === undefined
                    ? table.filters
                    : ownValue(table.filterForms ?? {}, filter)
            if (!schema) return
            const description = describeFilter(
                t,
                change,
                schema,
                fields(filters, filter),
                fields(draft.current.values, filter),
            )
            if (!description) return
            return { description, apply: () => applySuggestedFilter(change) }
        }

        const target: AgentTable = {
            isLoading: () =>
                refreshHolds.current > 0 ||
                (!!request.current && !refreshing.current),
            read: () => {
                if (!available()) return
                const controls: Record<string, string> = {}
                if (
                    !reordering &&
                    sort &&
                    sortChoices(table).some(({ name }) => name === sort)
                )
                    controls[`sort:${componentKey}:${sort}`] = direction

                for (const [filter, schema] of Object.entries({
                    ...table.filterForms,
                    '': table.filters,
                })) {
                    const applied = fields(filters, filter || undefined)
                    const shown = shownValues(applied, fieldNames(schema))
                    for (const node of schema) {
                        const name = filterControl(node, shown)?.name
                        if (typeof name !== 'string') continue
                        const value = ownValue(applied, name)
                        if (typeof value === 'string' && value !== '')
                            controls[
                                `filter:${componentKey}:${filter ? `${filter}:` : ''}${name}`
                            ] = value
                    }
                }
                return controls
            },
            describe: (change) => review(change)?.description,
            apply: (change) => {
                const proposal = review(change)
                if (!proposal) return false
                proposal.apply()
                return true
            },
        }
        workspace.tables.set(componentKey, target)
        return () => {
            if (workspace.tables.get(componentKey) === target)
                workspace.tables.delete(componentKey)
        }
    })

    // Grouped headings take a second header row, under their group's heading. The other headings span both rows.
    const runs = layout.stacked ? [] : columnRuns(visibleColumns)
    const grouped = runs.some((run) => run.group !== undefined)
    const rowSpan = grouped ? 2 : undefined
    function columnHeading(
        column: (typeof visibleColumns)[number],
        edge: (string | false | undefined)[] = [],
    ) {
        const { name, label, sortable } = column
        const order = !reordering && sort === name ? direction : null
        const nextSort = () =>
            load({
                sort: order === 'desc' ? null : name,
                direction: order === 'asc' ? 'desc' : 'asc',
            })

        return (
            <th
                key={name}
                className={[
                    'fi-ta-header-cell',
                    column.alignment && `fi-align-${column.alignment}`,
                    column.grow && 'fi-growable',
                    column.group !== undefined && 'fi-grouped',
                    column.wrapHeader && 'fi-wrapped',
                    ...edge,
                ]
                    .filter(Boolean)
                    .join(' ')}
                style={column.width ? { width: column.width } : undefined}
                scope="col"
                rowSpan={column.group === undefined ? rowSpan : undefined}
                aria-sort={
                    order === 'asc'
                        ? 'ascending'
                        : order === 'desc'
                          ? 'descending'
                          : undefined
                }
            >
                {/* The tooltip needs a focusable trigger, so a heading without sorting gets one. */}
                {sortable && !reordering
                    ? withTooltip(
                          <ButtonRoot
                              className="fi-ta-header-cell-sort-btn"
                              disabled={loading && !searching}
                              pendingAnnouncement={t('filament::loading.label')}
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
                          </ButtonRoot>,
                          column.headerTooltip,
                      )
                    : column.headerTooltip?.trim()
                      ? withTooltip(
                            <span
                                className="fi-ta-header-cell-tooltip"
                                tabIndex={0}
                            >
                                {label}
                            </span>,
                            column.headerTooltip,
                        )
                      : label}
            </th>
        )
    }

    function choose(keys: string[], checked: boolean) {
        if (loading) return
        if (checked)
            keys = keys.filter((key) =>
                records.some(
                    (record) =>
                        record.key === key && record.selectable !== false,
                ),
            )
        if (!keys.length) return
        void requestRecords(selection, {
            change: checked ? { select: keys } : { deselect: keys },
        })
    }

    const clearSelection = selected && (
        <Button
            className="fi-btn-link"
            variant="outlined"
            color="gray"
            disabled={loading}
            focusableWhenDisabled
            onClick={() => {
                picker?.onClear()
                void requestRecords(displayed)
            }}
        >
            {t(
                'filament-tables::table.selection_indicator.actions.deselect_all.label',
            )}
        </Button>
    )
    const selectPage = selectable && picker?.multiple !== false && (
        <Checkbox
            ref={pageCheckbox}
            className="fi-checkbox-input fi-ta-page-checkbox"
            aria-label={t(
                'filament-tables::table.fields.bulk_select_page.label',
            )}
            aria-description={selectionDescription}
            checked={pageChecked ? true : checked ? 'indeterminate' : false}
            readOnly={loading}
            disabled={!available.length || (!pageChecked && pageOverCap)}
            onCheckedChange={(checked) =>
                choose(
                    available.map((record) => record.key),
                    checked === true,
                )
            }
        >
            <CheckboxMark />
        </Checkbox>
    )

    function selectionCell({
        key,
        selectable: canSelect,
        selected: isSelected,
    }: TableProps['records'][number]) {
        const Cell = table.hasColumnsLayout ? 'div' : 'td'
        return (
            selectable && (
                <Cell
                    role={layout.stacked ? 'presentation' : undefined}
                    className="fi-ta-cell fi-ta-selection-cell"
                >
                    <Checkbox
                        className="fi-checkbox-input fi-ta-record-checkbox"
                        aria-label={t(
                            'filament-tables::table.fields.bulk_select_record.label',
                            { key },
                        )}
                        aria-description={selectionDescription}
                        checked={!!isSelected}
                        readOnly={loading}
                        disabled={
                            !isSelected &&
                            (canSelect === false ||
                                (cap !== undefined &&
                                    cap !== 1 &&
                                    (selected?.count ?? 0) >= cap))
                        }
                        onClick={(event) => {
                            if (loading || picker?.multiple === false) return
                            if (event.shiftKey && rangeAnchor.current) {
                                const from = available.findIndex(
                                    (record) =>
                                        record.key === rangeAnchor.current,
                                )
                                const until = available.findIndex(
                                    (record) => record.key === key,
                                )
                                if (from >= 0 && until >= 0) {
                                    event.preventDefault()
                                    choose(
                                        available
                                            .slice(
                                                Math.min(from, until),
                                                Math.max(from, until) + 1,
                                            )
                                            .map((record) => record.key),
                                        !isSelected,
                                    )
                                }
                            }
                            rangeAnchor.current = key
                        }}
                        onCheckedChange={(checked) =>
                            choose([key], checked === true)
                        }
                    >
                        <CheckboxMark />
                    </Checkbox>
                </Cell>
            )
        )
    }

    function hasTrigger(node: SchemaComponent): boolean {
        if (!isVisible(node)) return false
        if (node.type === 'action-group') return !!node.schema?.some(hasTrigger)
        return !('hiddenTrigger' in node.props && node.props.hiddenTrigger)
    }
    const showActions =
        !reordering &&
        records.some((record) => record.recordActions?.some(hasTrigger))
    const before = table.recordActionsPosition?.startsWith('before_') ?? false
    const actionsHeading = showActions && (
        <th className="fi-ta-header-cell" scope="col" rowSpan={rowSpan}>
            {table.recordActionsColumnLabel ? (
                <OptionLabel label={table.recordActionsColumnLabel} />
            ) : (
                <span className="fi-sr-only">
                    {t('filament-tables::table.record_actions.label')}
                </span>
            )}
        </th>
    )
    // A group is outlined at its sides, except at the table's edge and after another group, whose end border it shares.
    const edges = (index: number) => [
        (index > 0 || reordering || selectable || (showActions && before)) &&
            runs[index - 1]?.group === undefined &&
            'fi-ta-header-group-start',
        (index < runs.length - 1 || (showActions && !before)) &&
            'fi-ta-header-group-end',
    ]

    const headings = runs.map((run, index) =>
        run.group === undefined ? (
            columnHeading(run.columns[0])
        ) : (
            <th
                key={`group-${run.columns[0].name}`}
                className={[
                    'fi-ta-header-cell fi-ta-header-group-cell',
                    ...edges(index),
                    table.columnGroups?.[run.group]?.alignment &&
                        `fi-align-${table.columnGroups[run.group].alignment}`,
                    table.columnGroups?.[run.group]?.wrapHeader && 'fi-wrapped',
                ]
                    .filter(Boolean)
                    .join(' ')}
                scope="colgroup"
                colSpan={run.columns.length}
            >
                {table.columnGroups?.[run.group]?.label}
            </th>
        ),
    )
    const groupedHeadings = runs.flatMap((run, index) => {
        if (run.group === undefined) return []
        const [start, end] = edges(index)
        return run.columns.map((column, position) =>
            columnHeading(column, [
                position === 0 && start,
                position === run.columns.length - 1 && end,
            ]),
        )
    })
    const renderRow = (
        record: TableProps['records'][number],
        hidden = false,
        striped = false,
    ) => (
        <TableRow
            key={record.key}
            componentKey={componentKey}
            table={table}
            layout={layout}
            record={record}
            hidden={hidden}
            striped={striped}
            title={recordLabel(record)}
            loading={loading}
            selection={displayed}
            selectionCell={selectionCell(record)}
            before={before}
            showActions={showActions}
            open={(column, newTab) =>
                void requestRecords(selection, {
                    key: record.key,
                    column,
                    newTab,
                })
            }
            beginSave={() => holdRefresh('save')}
            replace={(row, label, reload) => {
                const moved =
                    row &&
                    (row.group?.id !== record.group?.id ||
                        row.group?.key !== record.group?.key)
                setLoaded((previous) => {
                    const current = previous ?? initial
                    if (moved || !current.records.includes(record))
                        return previous
                    return {
                        ...current,
                        // An edit can invalidate the signed window even when the record stays visible.
                        ...(reordering && { reorderToken: undefined }),
                        records: row
                            ? current.records.map((item) =>
                                  item === record ? row : item,
                              )
                            : current.records.filter((item) => item !== record),
                    }
                })
                if (label)
                    setAnnouncement({
                        message: t(
                            'filament-tables::table.columns.editable.saved_for',
                            { label },
                        ),
                    })
                if (
                    reordering ||
                    reload ||
                    moved ||
                    table.summaries ||
                    table.groupSummaries?.length ||
                    (!row && (table.paginationPageOptions.length || selected))
                )
                    queued.current = true
                if (table.tabs) setBadgesWritten(performance.now())
            }}
            refresh={refreshAfterAction}
        />
    )

    const retryRead =
        retry ??
        (stale &&
            (async () => {
                await requestRecords(stale, { reloading: true })
            }))
    const showGrouping =
        !!table.groups?.length &&
        !table.groupingSettingsHidden &&
        !reordering &&
        page !== undefined
    const hasSorts =
        !!table.sorts?.length ||
        columns.some(
            (column) =>
                column.sortable &&
                (layout.isList || !visibleColumns.includes(column)),
        )
    const footerSorts =
        customFooter && contains([customFooter], 'table-sorting')
    const contentSorts =
        layout.isList &&
        !footerSorts &&
        (customHeader
            ? !contains([customHeader], 'table-sorting')
            : table.hasColumnsLayout || !table.sorts?.length)
    const sorting = hasSorts && !reordering && (
        <TableSorting
            table={table}
            loading={loading && !searching}
            load={load}
        />
    )
    function columnSearch(column: TableProps['columns'][number]) {
        return (
            column.individuallySearchable && (
                <SearchField
                    key={`${componentKey}:${column.name}`}
                    table={table}
                    column={column}
                    loading={loading}
                    clearers={clearers}
                    apply={(value) => applySearch(value, column.name)}
                />
            )
        )
    }

    function scope(children: ReactNode) {
        return (
            <MethodTransportContext.Provider value={actionTransport}>
                <ButtonScope
                    value={{
                        disabled: loading,
                        forComponent: (key) =>
                            bulkComponent(actionSlots, key)
                                ? {
                                      disabled: loading || saves > 0,
                                      lifetime: token,
                                      submissionScope: token,
                                      isCurrent: () =>
                                          current.current.active &&
                                          current.current.token === token,
                                      beginSurface: holdRefresh,
                                  }
                                : {},
                    }}
                >
                    <TableScopeContext.Provider value={tableScope}>
                        {children}
                    </TableScopeContext.Provider>
                </ButtonScope>
            </MethodTransportContext.Provider>
        )
    }

    function actionSchema(
        name: 'headerActions' | 'toolbarActions',
        control: string,
    ) {
        const source = slot(name)
        return !reordering && source && isVisible(source) && placed(control)
            ? (source.schema ?? [])
            : []
    }

    function actions(schema: SchemaComponent[]) {
        if (!schema.some(isVisible)) return null
        return scope(
            <div className="fi-ta-actions fi-align-start fi-wrapped">
                <Schema schema={schema} unwrapped />
            </div>,
        )
    }

    const headerLayout = useActionLayout(
        actionSchema('headerActions', 'table-header-actions'),
    )
    const toolbarLayout = useActionLayout(
        actionSchema('toolbarActions', 'table-toolbar-actions'),
    )
    const headerActions = actions(headerLayout.actions)
    // Expressions follow the draft. Server callbacks follow the latest record read.
    const heading = useInlineContent(
        (live?.heading ? initial : table).heading ?? null,
    )
    const description = useInlineContent(
        (live?.description ? initial : table).description ?? null,
    )
    const { headingLevel } = live?.headingLevel ? initial : table
    const Heading =
        headingLevel && /^h[1-6]$/.test(headingLevel) ? headingLevel : 'h2'
    const hasHeading = !!heading.plain.trim() && placed('table-heading')
    const hasDescription = !!description.plain.trim() && placed('table-heading')
    const nestedHeading = hasHeading ? childHeading[Heading] : Heading
    const tableLabel = hasHeading ? heading.plain : componentKey
    const summaryLayout = {
        columns: visibleColumns,
        before: Number(before && showActions) + Number(selectable),
        after: Number(!before && showActions),
    }
    const hasGroupSummaries = !!(
        table.groupsOnly && table.groupSummaries?.length
    )
    const totals: KeyedSummary[] =
        reordering || !(records.length || hasGroupSummaries)
            ? []
            : (['page', 'all'] as const).flatMap((key) => {
                  const summary = table.summaries?.[key]
                  return summary ? [{ key, summary }] : []
              })
    const rows = (
        <TableRecords
            key={componentKey}
            table={table}
            label={tableLabel}
            groupHeading={layout.isList ? nestedHeading : 'div'}
            stacked={layout.stacked}
            colSpan={
                Math.max(1, visibleColumns.length) +
                Number(selectable) +
                Number(showActions)
            }
            renderRow={renderRow}
            summaryLayout={summaryLayout}
            reorderableRows={
                <ReorderableRows
                    table={table}
                    label={tableLabel}
                    stacked={layout.stacked}
                    savingOrder={savingOrder}
                    busy={loading || saves > 0 || !!stale}
                    save={saveOrder}
                    labelFor={recordLabel}
                    renderRow={renderRow}
                />
            }
        />
    )
    const title = (hasHeading || hasDescription) && (
        <div>
            {hasHeading && (
                <Heading className="fi-ta-header-heading">
                    <bdi>{heading.label}</bdi>
                </Heading>
            )}
            {hasDescription && (
                <p className="fi-ta-header-description">
                    <bdi>{description.label}</bdi>
                </p>
            )}
        </div>
    )
    const header = (title || headerActions) && (
        <div
            className={[
                'fi-ta-header',
                headerActions &&
                    table.headerActionsPosition !== 'bottom' &&
                    'fi-ta-header-adaptive-actions-position',
            ]
                .filter(Boolean)
                .join(' ')}
        >
            {title}
            {headerActions}
        </div>
    )

    const content = (
        <div
            {...withAttributes(initial.extraAttributes, { className: 'fi-ta' })}
            ref={root}
            tabIndex={-1}
            onFocusCapture={(event) => {
                focused.current = event.target
            }}
            onBlurCapture={(event) => {
                if (
                    event.relatedTarget &&
                    !event.currentTarget.contains(event.relatedTarget)
                )
                    focused.current = null
            }}
        >
            {table.tabs && table.activeTab !== undefined && (
                <ListTabs
                    componentKey={componentKey}
                    tabs={table.tabs}
                    activeTab={table.activeTab}
                    changedAt={
                        Math.max(badgesWritten ?? 0, refreshedAt ?? 0) ||
                        undefined
                    }
                    loading={loading && !searching}
                    select={(tab) =>
                        load({
                            tab,
                            selection: undefined,
                            grouping: undefined,
                            groupingDirection: undefined,
                        })
                    }
                />
            )}
            {scope(
                <>
                    {headerLayout.owners}
                    {toolbarLayout.owners}
                </>,
            )}
            <TableLayout
                ref={draft}
                key={componentKey}
                componentKey={componentKey}
                header={header}
                heading={title}
                headerActions={headerActions}
                customHeader={customHeader}
                customFooter={customFooter}
                scope={scope}
                filtersHeading={nestedHeading}
                toolbarActions={actions(toolbarLayout.actions)}
                reorderTrigger={
                    reorderRecordsTriggerAction &&
                    hasTrigger(reorderRecordsTriggerAction) && (
                        <ReorderRecordsTrigger
                            componentKey={componentKey}
                            action={reorderRecordsTriggerAction}
                            busy={loading || saves > 0}
                            toggle={() =>
                                load({
                                    reordering: reordering ? undefined : true,
                                })
                            }
                        />
                    )
                }
                reorderingIndicator={
                    reordering && <ReorderingIndicator saving={!!savingOrder} />
                }
                selectionIndicator={
                    !picker &&
                    selectable && (
                        <div className="fi-ta-selection-indicator">
                            <span dir="auto">{selectionDescription}</span>
                            <div className="fi-ta-selection-indicator-actions-ctn">
                                {!table.selectsCurrentPageOnly &&
                                    !selected?.all &&
                                    records.length > 0 && (
                                        <Button
                                            className="fi-btn-link"
                                            variant="outlined"
                                            color="primary"
                                            disabled={loading}
                                            focusableWhenDisabled
                                            onClick={() =>
                                                requestRecords(selection, {
                                                    change: {
                                                        selectAll: true,
                                                    },
                                                })
                                            }
                                        >
                                            {t(
                                                'filament-tables::table.selection_indicator.actions.select_all.label',
                                            )}
                                        </Button>
                                    )}
                                {clearSelection}
                            </div>
                        </div>
                    )
                }
                grouping={
                    showGrouping && (
                        <TableGrouping
                            table={table}
                            loading={loading && !searching}
                            load={load}
                        />
                    )
                }
                sorting={sorting}
                toolbarSorting={!contentSorts && !footerSorts && sorting}
                searches={searches}
                columnManager={
                    table.columnManager && (
                        <ColumnManager
                            key={`columns:${componentKey}:${table.columnManager.deferred}`}
                            manager={table.columnManager}
                            groups={table.columnGroups}
                            heading={nestedHeading}
                            loading={loading || saves > 0}
                            apply={(columnManager) =>
                                requestRecords(selection, {
                                    change: { columnManager },
                                })
                            }
                        />
                    )
                }
                searchField={
                    table.searchable && (
                        <SearchField
                            table={table}
                            loading={loading}
                            apply={applySearch}
                            clearers={clearers}
                        />
                    )
                }
                table={table}
                errors={filterErrors}
                applied={filters}
                pendingFilters={
                    typeof pending === 'object' ? pending.filters : undefined
                }
                resetFilters={filterResets}
                loading={loading}
                fieldsDisabled={
                    actionPending ||
                    hasPendingSearch ||
                    !!savingOrder ||
                    (!!pending &&
                        (typeof pending !== 'object' ||
                            pending.reordering !== reordering ||
                            !!pending.resetFilters ||
                            pending.filters === undefined ||
                            pending.tab !== table.activeTab ||
                            table.deferredFilters !== false))
                }
                load={load}
                pagination={
                    table.paginationPageOptions.length > 0 &&
                    ('total' in table ||
                        table.paginationPageOptions.length > 1 ||
                        hasNextPage ||
                        ('page' in table
                            ? table.page > 1
                            : !!table.previousCursor)) &&
                    (records.length > 0 ||
                        (page ?? 1) > 1 ||
                        !!cursor ||
                        (picker && hasNextPage)) && (
                        <Pagination
                            {...('page' in table
                                ? {
                                      ...table,
                                      count: records.length,
                                      onPageChange: (page: number) =>
                                          load({ page }),
                                  }
                                : {
                                      ...table,
                                      onCursorChange: (cursor: string) =>
                                          load({ cursor }),
                                  })}
                            label={t(
                                'filament-tables::table.pagination.label',
                                { table: tableLabel },
                            )}
                            pageOptions={table.paginationPageOptions}
                            onPerPageChange={(perPage) => load({ perPage })}
                            loading={loading && !pagingWhileSaving}
                        />
                    )
                }
            >
                {retryRead && <RefreshNotice retry={retryRead} />}
                {linked?.recordActions && (
                    <div hidden>
                        <TableActionScope
                            table={{
                                component: componentKey,
                                key: linked.key,
                                ...displayed,
                                linked: true,
                            }}
                            refresh={refreshAfterAction}
                        >
                            <ButtonScope value={{ shortcutsDisabled: true }}>
                                <Schema
                                    schema={linked.recordActions}
                                    unwrapped
                                />
                            </ButtonScope>
                        </TableActionScope>
                    </div>
                )}
                <div
                    className="fi-sr-only"
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                >
                    {announcement &&
                        ('bulk' in announcement
                            ? t(
                                  'filament-tables::table.bulk_actions.finished',
                                  {
                                      summary: announcement.bulk,
                                  },
                              )
                            : announcement.message)}
                </div>
                <div className="fi-ta-selection-error" role="alert">
                    {reordering ? reorderError : selectionError}
                </div>
                {!reordering && outcomes && (
                    <Collapsible
                        className="fi-ta-bulk-results"
                        defaultOpen={
                            outcomes.records[0]?.status !== 'completed'
                        }
                    >
                        <CollapsibleTrigger>
                            <Icon alias="section.collapse-button" size="sm" />
                            <bdi>
                                {t(
                                    'filament-tables::table.bulk_actions.heading',
                                    {
                                        summary: outcomes.summary,
                                    },
                                )}
                            </bdi>
                        </CollapsibleTrigger>
                        <CollapsiblePanel>
                            <ul className="fi-ta-bulk-result-list">
                                {outcomes.records
                                    .slice(
                                        outcomes.offset,
                                        outcomes.offset + resultPageSize,
                                    )
                                    .map(({ key, status }) => (
                                        <li key={key}>
                                            <span dir="auto">
                                                {withDetails(
                                                    t(
                                                        'filament-tables::table.bulk_actions.record',
                                                    ),
                                                    { key },
                                                )}
                                            </span>
                                            <Badge
                                                color={
                                                    status === 'completed'
                                                        ? 'success'
                                                        : status === 'failed' ||
                                                            status ===
                                                                'rejected'
                                                          ? 'danger'
                                                          : status === 'unknown'
                                                            ? 'warning'
                                                            : 'gray'
                                                }
                                            >
                                                {t(
                                                    `filament-tables::table.bulk_actions.statuses.${status}`,
                                                )}
                                            </Badge>
                                        </li>
                                    ))}
                            </ul>
                            {outcomes.records.length > resultPageSize && (
                                <Pagination
                                    compact
                                    label={t(
                                        'filament-tables::table.bulk_actions.pagination.label',
                                        {
                                            table: tableLabel,
                                        },
                                    )}
                                    page={outcomes.offset / resultPageSize + 1}
                                    total={outcomes.records.length}
                                    perPage={resultPageSize}
                                    onPageChange={(page) =>
                                        setOutcomes({
                                            ...outcomes,
                                            offset: (page - 1) * resultPageSize,
                                        })
                                    }
                                />
                            )}
                        </CollapsiblePanel>
                    </Collapsible>
                )}
                <div className="fi-ta-table-loading-ctn" role="status">
                    {pending && (
                        <span className="fi-sr-only">
                            {pending === 'openRecord'
                                ? t('filament-tables::table.opening')
                                : t('filament-tables::table.loading')}
                        </span>
                    )}
                </div>
                <div className="fi-ta-content-ctn" aria-busy={loading}>
                    {layout.isList && (
                        <div className="fi-ta-content-header">
                            {selectPage && (!contentSorts || !sorting) ? (
                                <label>
                                    {selectPage}
                                    {t(
                                        'filament-tables::table.fields.bulk_select_page.label',
                                    )}
                                </label>
                            ) : (
                                selectPage
                            )}
                            {contentSorts && sorting}
                            {table.hasColumnsLayout &&
                                columns.map(columnSearch)}
                        </div>
                    )}
                    {table.hasColumnsLayout ? (
                        rows
                    ) : (
                        // Keep each row's pending edit and validation state across the mobile breakpoint.
                        <table
                            className={
                                layout.stacked ? 'fi-ta-stacked' : 'fi-ta-table'
                            }
                            role={layout.stacked ? 'presentation' : undefined}
                            aria-label={layout.stacked ? undefined : tableLabel}
                            aria-description={
                                !layout.stacked && hasDescription
                                    ? description.plain
                                    : undefined
                            }
                        >
                            {grouped && (
                                // Column groups let `scope="colgroup"` reach every cell under a group heading.
                                <>
                                    {Array.from(
                                        {
                                            length:
                                                Number(!!reordering) +
                                                Number(!!selectable) +
                                                Number(!!showActions && before),
                                        },
                                        (_, index) => (
                                            <colgroup key={`before-${index}`} />
                                        ),
                                    )}
                                    {runs.map((run) => (
                                        <colgroup
                                            key={run.columns[0].name}
                                            span={
                                                run.columns.length > 1
                                                    ? run.columns.length
                                                    : undefined
                                            }
                                        />
                                    ))}
                                    {showActions && !before && <colgroup />}
                                </>
                            )}
                            <thead>
                                {!layout.stacked && (
                                    <tr>
                                        {reordering && (
                                            <th
                                                className="fi-ta-header-cell fi-ta-selection-cell"
                                                scope="col"
                                                rowSpan={rowSpan}
                                            >
                                                <span className="fi-sr-only">
                                                    {t(
                                                        'filament-tables::table.reorder_indicator',
                                                    )}
                                                </span>
                                            </th>
                                        )}
                                        {table.recordActionsPosition ===
                                            'before_cells' && actionsHeading}
                                        {selectable && (
                                            <th
                                                className="fi-ta-header-cell fi-ta-selection-cell"
                                                scope="col"
                                                rowSpan={rowSpan}
                                            >
                                                {selectPage || (
                                                    <span className="fi-sr-only">
                                                        {selectionDescription}
                                                    </span>
                                                )}
                                            </th>
                                        )}
                                        {table.recordActionsPosition ===
                                            'before_columns' && actionsHeading}
                                        {headings}
                                        {!visibleColumns.length && (
                                            <th
                                                className="fi-ta-header-cell fi-ta-record-heading"
                                                scope="col"
                                            >
                                                {t(
                                                    'filament-tables::table.default_model_label',
                                                )}
                                            </th>
                                        )}
                                        {!before && actionsHeading}
                                    </tr>
                                )}
                                {grouped && (
                                    <tr className="fi-ta-header-grouped-row">
                                        {groupedHeadings}
                                    </tr>
                                )}
                                {columns.some(
                                    (column) => column.individuallySearchable,
                                ) && (
                                    <tr
                                        className="fi-ta-individual-search-row"
                                        hidden={
                                            !visibleColumns.some(
                                                (column) =>
                                                    column.individuallySearchable,
                                            )
                                        }
                                    >
                                        {!layout.stacked &&
                                            before &&
                                            showActions && <td />}
                                        {!layout.stacked &&
                                            (reordering || selectable) && (
                                                <td />
                                            )}
                                        {columns.map((column) => (
                                            <td
                                                key={column.name}
                                                hidden={
                                                    !visibleColumns.includes(
                                                        column,
                                                    ) ||
                                                    (layout.stacked &&
                                                        !column.individuallySearchable)
                                                }
                                                className="fi-ta-individual-search-cell"
                                            >
                                                {columnSearch(column)}
                                            </td>
                                        ))}
                                        {!layout.stacked &&
                                            !before &&
                                            showActions && <td />}
                                    </tr>
                                )}
                            </thead>
                            {rows}
                            {!layout.stacked && totals.length > 0 && (
                                <tfoot>
                                    {totals.map(({ key, summary }) => (
                                        <SummaryRow
                                            key={key}
                                            summary={summary}
                                            layout={summaryLayout}
                                        />
                                    ))}
                                </tfoot>
                            )}
                        </table>
                    )}
                    {layout.isList && (
                        <SummaryTable
                            summaries={totals}
                            columns={visibleColumns}
                        />
                    )}
                </div>
                {picker && !records.length && !emptyState.length && (
                    <div className="fi-ta-empty-state" role="status">
                        <EmptyState
                            heading={t(
                                'filament-forms::components.select.announcements.no_results',
                            )}
                            description={null}
                            contained={false}
                        />
                    </div>
                )}
                {!records.length &&
                    !hasGroupSummaries &&
                    emptyState.some(
                        (slot) =>
                            isVisible(slot) && slot.schema?.some(isVisible),
                    ) && (
                        <div className="fi-ta-empty-state" role="status">
                            <Schema
                                schema={emptyState}
                                layout={{
                                    rootHeadingLevel:
                                        nestedHeading === 'p'
                                            ? 7
                                            : Number(nestedHeading[1]),
                                }}
                                unwrapped
                            />
                        </div>
                    )}
            </TableLayout>
        </div>
    )

    return picker
        ? picker.render({
              content,
              clearSelection,
              options: table.selectedOptions!,
              token,
              description: selectionDescription ?? summary,
              loading,
              deselect: (key) => choose([key], false),
          })
        : content
}

/** The applied query that `getPageTableQuery()` reads, without the page, sort or drafts. */
function listedQuery(
    tab: string | undefined,
    filters: Record<string, FormValue>,
    search: string | undefined,
    columnSearches: Record<string, string> | undefined,
): Record<string, FormValue> {
    return {
        ...(tab !== undefined && { tab }),
        filters,
        ...(search && { search }),
        ...(columnSearches &&
            Object.keys(columnSearches).length && { columnSearches }),
    }
}

function publishListedQuery(
    methodsUrl: string,
    componentKey: string,
    query: Record<string, FormValue> | undefined,
    notify: boolean,
) {
    const { [componentKey]: _previous, ...tables } =
        (getPageState(methodsUrl)?.pageTables as
            Record<string, FormValue> | undefined) ?? {}
    setPageState(
        methodsUrl,
        'pageTables',
        query === undefined
            ? Object.keys(tables).length
                ? tables
                : undefined
            : { ...tables, [componentKey]: query },
        { notify },
    )
}
