import type {
    Expression,
    FormValue,
    LocalItems,
    Responsive,
    SchemaComponent,
} from '../core/contract'
import { isGridExpression } from '../core/expression'
import { ownValue } from '../core/object'

/** A change to an ordered collection at an absolute field path. */
export type ItemEdit = { name: string } & (
    | { order: string[] }
    /** `keepsItem` replaces the last item with an empty one. */
    | { remove: string; keepsItem?: boolean }
    | { after?: string; copy?: string }
)

type Values = Record<string, FormValue>
type Scope = (path: string) => string

// Rebind only addresses. A literal, including a switch case or a JSON object
// containing a `state` property, is application data.
function scopedExpression(rule: Expression, scope: Scope): Expression {
    if ('state' in rule) return { state: scope(rule.state) }
    if ('value' in rule) return rule
    const bind = (child: Expression) => scopedExpression(child, scope)

    if ('switch' in rule) {
        return {
            switch: bind(rule.switch),
            cases: rule.cases.map(([value, result]) => [value, bind(result)]),
            otherwise: bind(rule.otherwise),
        }
    }

    const [operator, operands] = Object.entries(rule)[0]
    return {
        [operator]: Array.isArray(operands)
            ? operands.map(bind)
            : bind(operands),
    } as Expression
}

function scopedGridSetting<Value>(
    setting: (Responsive<Value> | Expression)[],
    scope: Scope,
) {
    return setting.map((part) =>
        isGridExpression(part) ? scopedExpression(part, scope) : part,
    )
}

function inside(parent: Scope, from: string, to: string): Scope {
    return (path) =>
        path === from || path.startsWith(`${from}.`)
            ? to + path.slice(from.length)
            : parent(path)
}

function keys(values: Values, path: string): string[] {
    const items = ownValue(values, path)
    return Array.isArray(items) ? (items as string[]) : []
}

/** Align the fixed template and rendered schema. Keep surviving rows by key,
 * including in previews whose opaque row keys differ from the field's. */
function updateSchema(
    plan: LocalItems,
    schema: SchemaComponent[],
    previous: Values,
    values: Values,
    name: string,
    owner: string,
) {
    let applied = false
    // Server-rendered branches have no reusable example. Move the original
    // keyed rows, keeping their slots, nested schemas and record selectors.
    const existingOnly = (node: SchemaComponent): SchemaComponent => {
        if (node.hidden || !node.schema) return node
        if (
            node.key === owner &&
            'name' in node.props &&
            node.props.name === name
        ) {
            const rows = new Map<string, SchemaComponent>()
            const slots = node.schema.filter((child) => {
                if (
                    child.hidden ||
                    !('item' in child.props) ||
                    typeof child.props.item !== 'string'
                )
                    return true
                rows.set(child.props.item, child)
                return false
            })
            const order = keys(values, name)
            if (!order.every((item) => rows.has(item))) return node
            applied = true
            return {
                ...node,
                schema: [...slots, ...order.map((item) => rows.get(item)!)],
            }
        }
        const children = node.schema.map(existingOnly)
        return children.some((child, index) => child !== node.schema![index])
            ? { ...node, schema: children }
            : node
    }

    const visit = (
        template: SchemaComponent,
        current: SchemaComponent | undefined,
        statePath: Scope,
        componentKey: Scope,
    ): SchemaComponent => {
        if (current?.hidden) return current
        if (template.hidden) return current ? existingOnly(current) : template

        const node = current ?? { ...template, props: { ...template.props } }
        if (!current) {
            if (template.key) node.key = componentKey(template.key)
            if ('name' in node.props && typeof node.props.name === 'string') {
                node.props.name = statePath(node.props.name)
            }
            if (template.hiddenWhen) {
                node.hiddenWhen = scopedExpression(
                    template.hiddenWhen,
                    statePath,
                )
            }
            if (template.growWhen) {
                node.growWhen = scopedExpression(template.growWhen, statePath)
            }
            if (Array.isArray(template.schemaLayout?.columns)) {
                node.schemaLayout = {
                    ...template.schemaLayout,
                    columns: scopedGridSetting(
                        template.schemaLayout.columns,
                        statePath,
                    ),
                }
            }
            if (Array.isArray(template.columnSpan)) {
                node.columnSpan = scopedGridSetting(
                    template.columnSpan,
                    statePath,
                )
            }
            for (const setting of ['columnStart', 'columnOrder'] as const) {
                if (Array.isArray(template[setting])) {
                    node[setting] = scopedGridSetting(
                        template[setting],
                        statePath,
                    )
                }
            }
            if (template.expressions) {
                node.expressions = Object.fromEntries(
                    Object.entries(template.expressions).map(([prop, rule]) => [
                        prop,
                        scopedExpression(rule, statePath),
                    ]),
                )
            }
        }

        const props = template.props
        const preview = template.itemsFrom !== undefined
        const source = template.itemsFrom ?? ('name' in props && props.name)
        const children = template.schema ?? []
        const rendered = current?.schema ?? []
        const row = children.at(-1)
        if (
            typeof source !== 'string' ||
            !Object.hasOwn(plan.fields, source) ||
            !row ||
            row.hidden ||
            !row.key ||
            (!preview &&
                (!('item' in row.props) || row.props.item !== '__fi__'))
        ) {
            if (!children.length) return node
            return {
                ...node,
                schema: children.map((child, index) =>
                    visit(child, rendered[index], statePath, componentKey),
                ),
            }
        }

        const path = statePath(source)

        // Named slots belong to the collection, not each row.
        if (!preview && path === name && node.key === owner) applied = true
        const slots = children
            .slice(0, -1)
            .map((child, index) =>
                visit(child, rendered[index], statePath, componentKey),
            )
        const existing = new Map(
            keys(previous, path).map((item, index) => [
                item,
                rendered[slots.length + index],
            ]),
        )
        const rowKey = row.key
        const rows = keys(values, path).map((item) => {
            const before = existing.get(item)
            // Even surviving rows can contain previews of another collection.
            const key =
                before?.key ??
                (preview
                    ? `${componentKey(rowKey)}-${item}`
                    : `${node.key}.${item}`)
            const result = visit(
                row,
                before,
                inside(statePath, `${source}.__fi__`, `${path}.${item}`),
                inside(componentKey, rowKey, key),
            )
            if (!preview && !before && 'item' in result.props)
                result.props.item = item
            return result
        })
        return { ...node, schema: [...slots, ...rows] }
    }

    const root = (path: string) => path
    const result =
        plan.schema?.map((template, index) =>
            visit(template, schema[index], root, root),
        ) ?? schema.map(existingOnly)
    return applied ? result : undefined
}

function templatePath(plan: LocalItems, path: string) {
    let prefix = ''
    for (const part of path.split('.')) {
        const segment = Object.hasOwn(plan.fields, prefix) ? '__fi__' : part
        prefix = prefix ? `${prefix}.${segment}` : segment
    }
    return prefix
}

export function isCollection(plan: LocalItems, path: string) {
    return Object.hasOwn(plan.fields, templatePath(plan, path))
}

function itemKey() {
    return Array.from(crypto.getRandomValues(new Uint8Array(8)), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('')
}

/** How many more items the form can hold. */
function remainingItems(plan: LocalItems, values: Values) {
    let remaining = plan.limit
    for (const [path, value] of Object.entries(values)) {
        if (Array.isArray(value) && isCollection(plan, path)) {
            remaining -= value.length
        }
    }
    return remaining
}

/** Fill a new item from the template, with each nested collection's default items. */
function createItem(
    plan: LocalItems,
    values: Values,
    source: string,
    target: string,
    remaining: number,
): number | null | undefined {
    const prefix = `${source}.__fi__.`
    for (const [path, value] of Object.entries(plan.state!)) {
        if (!path.startsWith(prefix)) continue
        const suffix = path.slice(prefix.length)
        // A nested template describes the nested collection's items, not this one's fields.
        if (suffix.split('.').includes('__fi__')) continue
        if (!Object.hasOwn(plan.fields, path)) {
            values[`${target}.${suffix}`] = value
            continue
        }
        const count = plan.fields[path].defaultItems ?? 0
        if (count > remaining || count > plan.fields[path].limit) return null
        if (count > 0 && plan.fields[path].mode !== 'create') return
        remaining -= count
        const items = Array.from({ length: count }, itemKey)
        values[`${target}.${suffix}`] = items
        for (const item of items) {
            const next = createItem(
                plan,
                values,
                path,
                `${target}.${suffix}.${item}`,
                remaining,
            )
            if (next == null) return next
            remaining = next
        }
    }
    return remaining
}

/** Return `undefined` to defer to the server or `null` for a no-op at the limit. */
export function editItems(
    plan: LocalItems,
    owner: string,
    edit: ItemEdit,
    schema: SchemaComponent[],
    previous: Values,
) {
    const { name } = edit
    const source = templatePath(plan, name)
    const field = ownValue(plan.fields, source)
    if (
        !field ||
        !['create', 'copy', 'existing', 'reorder'].includes(field.mode)
    )
        return
    if (field.mode === 'reorder' && !('order' in edit)) return

    if (!Object.hasOwn(previous, name)) return
    const items = keys(previous, name)
    let removedItem: string | undefined
    let values = { ...previous }
    if ('order' in edit) {
        const ordered = new Set(edit.order)
        if (
            ordered.size !== items.length ||
            ordered.size !== edit.order.length ||
            !items.every((item) => ordered.has(item))
        )
            return
        values[name] = edit.order
    } else if ('remove' in edit) {
        if (!items.includes(edit.remove)) return
        removedItem = `${name}.${edit.remove}`
        const prefix = `${removedItem}.`
        values = Object.fromEntries(
            Object.entries(previous).filter(
                ([path]) => !path.startsWith(prefix),
            ),
        )
        values[name] = items.filter((item) => item !== edit.remove)
        if (edit.keepsItem && items.length === 1) {
            if (!plan.schema || !plan.state || field.mode !== 'create') return
            const key = itemKey()
            values[name] = [key]
            const next = createItem(
                plan,
                values,
                source,
                `${name}.${key}`,
                remainingItems(plan, values),
            )
            if (next == null) return
        }
    } else {
        if (
            !plan.schema ||
            field.mode === 'existing' ||
            (!edit.copy && (field.mode !== 'create' || !plan.state))
        )
            return
        if (items.length >= field.limit) return null
        const key = itemKey()
        const after = edit.copy ?? edit.after
        const index =
            after === undefined ? items.length : items.indexOf(after) + 1
        if (after !== undefined && index === 0) return
        values[name] = [...items.slice(0, index), key, ...items.slice(index)]

        if (edit.copy) {
            const prefix = `${name}.${edit.copy}.`
            for (const [path, value] of Object.entries(previous)) {
                if (path.startsWith(prefix))
                    values[`${name}.${key}.${path.slice(prefix.length)}`] =
                        value
            }
        }
        const remaining = remainingItems(plan, values)
        if (remaining < 0) return null
        if (!edit.copy) {
            const next = createItem(
                plan,
                values,
                source,
                `${name}.${key}`,
                remaining,
            )
            if (next == null) return next
        }
    }

    const updated = updateSchema(plan, schema, previous, values, name, owner)
    if (!updated) return
    return { values, schema: updated, removedItem }
}
