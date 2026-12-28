import type {
    AgentTableChange,
    FormValue,
    SchemaComponent,
    SelectFieldProps,
    TableProps,
} from '../core/contract'
import { evaluate } from '../core/expression'
import { ownValue } from '../core/object'
import { componentProps, fieldNames, shownValues } from './schema-values'
import { flattenOptions, plainLabel } from './select'
import type { Translate } from './translations'

export function sortChoices({ sorts = [], columns }: TableProps) {
    return [...sorts, ...columns.filter((column) => column.sortable)]
}

export function describeSort(
    t: Translate,
    table: TableProps,
    field: string,
    value: TableProps['direction'],
) {
    const choices = sortChoices(table)
    const next = choices.find(({ name }) => name === field)
    if (!next) return
    const current = choices.find(({ name }) => name === table.sort)
    const order = (label: string, direction: TableProps['direction']) =>
        direction === 'asc'
            ? t('filament-panels::agent.suggestion.sort_ascending', { label })
            : t('filament-panels::agent.suggestion.sort_descending', { label })
    return {
        text: t('filament-panels::agent.suggestion.comparison', {
            before: current
                ? order(':before', table.direction)
                : t('filament-panels::agent.suggestion.default_order'),
            after: order(':after', value),
        }),
        before: current?.label ?? '',
        after: next.label,
    }
}

export function filterControl(
    component: SchemaComponent,
    shown: Record<string, FormValue>,
) {
    if (component.hidden || component.lazyLoaded) return
    if (component.hiddenWhen && evaluate(component.hiddenWhen, shown) === true)
        return
    const props = componentProps(component, shown)
    if (props.disabled || props.readOnly) return

    if (component.type === 'text-input') {
        if (
            props.type === 'password' ||
            props.type === 'integer' ||
            props.type === 'numeric'
        )
            return
        return props
    }

    if (
        component.type === 'select' &&
        !props.multiple &&
        !props.searchesServer &&
        !props.searchesPages
    )
        return props
}

export function describeFilter(
    t: Translate,
    { field, value }: AgentTableChange,
    schema: SchemaComponent[],
    applied: Record<string, FormValue>,
    draft: Record<string, FormValue>,
) {
    const current = ownValue(applied, field) ?? ''
    if (
        typeof current !== 'string' ||
        (ownValue(draft, field) ?? '') !== current
    )
        return

    const component = schema.find(
        (node) =>
            (node.type === 'text-input' || node.type === 'select') &&
            node.props.name === field,
    )
    if (!component) return
    const props = filterControl(
        component,
        shownValues(draft, fieldNames(schema)),
    )
    if (!props || (value === '' && props.required)) return
    const unset = t('filament-forms::review.values.not_set')
    const text = t('filament-panels::agent.suggestion.comparison')
    if (component.type === 'text-input')
        return { text, before: current || unset, after: value || unset }

    const options = flattenOptions(
        (props as Partial<SelectFieldProps>).options ?? [],
    )
    const previous = options.find((option) => option.value === current)
    const next = options.find(
        (option) => option.value === value && !option.disabled,
    )
    if (value ? !next : props.selectablePlaceholder === false) return
    return {
        text,
        before: previous ? plainLabel(previous.label) : current || unset,
        after: next ? plainLabel(next.label) : unset,
    }
}
