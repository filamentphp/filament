import type {
    FormValue,
    PreparedProps,
    SchemaComponent,
} from '../core/contract'
import { evaluate, sameValue } from '../core/expression'
import { ownValue } from '../core/object'
import { type ComponentRenderer, components } from './components'

/** Resolves a component's browser expressions against the fields the server shows. */
export function componentProps(
    component: Exclude<SchemaComponent, { hidden: true }>,
    values: Record<string, FormValue>,
): Record<string, unknown>
export function componentProps<Props extends object>(
    component: PreparedProps<Props>,
    values: Record<string, FormValue>,
): Props
export function componentProps(
    component: PreparedProps<object>,
    values: Record<string, FormValue>,
): Record<string, unknown> {
    return {
        ...component.props,
        ...Object.fromEntries(
            Object.entries(component.expressions ?? {}).map(
                ([name, expression]) => [name, evaluate(expression, values)],
            ),
        ),
    }
}

/** Converts changed field representations as one transaction, without scheduling requests. */
export function reconcileValues(
    previousSchema: SchemaComponent[],
    previousValues: Record<string, FormValue>,
    schema: SchemaComponent[],
    values: Record<string, FormValue>,
    preserveRepresentations?: ReadonlySet<string>,
): { values: Record<string, FormValue>; changed: Set<string> } {
    const fields = (
        schema: SchemaComponent[],
        values: Record<string, FormValue>,
    ) => {
        const shown = shownValues(values, fieldNames(schema))
        const fieldCounts = new Map<string, number>()
        const found = new Map<
            string,
            {
                type: string
                props: Record<string, unknown>
                hidden: boolean
                convert: NonNullable<ComponentRenderer['convertValue']>
            }
        >()
        const collect = (
            schema: SchemaComponent[],
            parent: string[],
            parentHidden: boolean,
        ) => {
            const keys = renderKeys(schema)
            schema.forEach((component, index) => {
                if (component.hidden) {
                    return
                }
                const hidden =
                    parentHidden ||
                    (component.hiddenWhen !== undefined &&
                        evaluate(component.hiddenWhen, shown) === true)
                if (
                    'name' in component.props &&
                    typeof component.props.name === 'string'
                ) {
                    const name = component.props.name
                    fieldCounts.set(name, (fieldCounts.get(name) ?? 0) + 1)
                }
                const identity = [...parent, keys[index]!]
                const convert = (
                    components.get(component.type) as
                        ComponentRenderer | undefined
                )?.convertValue
                if (convert) {
                    const props = componentProps(component, shown)
                    if (typeof props.name === 'string') {
                        found.set(JSON.stringify(identity), {
                            type: component.type,
                            props,
                            hidden,
                            convert,
                        })
                    }
                }
                collect(component.schema ?? [], identity, hidden)
            })
        }
        collect(schema, [], false)

        return { found, fieldCounts }
    }
    let previous = fields(previousSchema, previousValues)
    let current = fields(schema, values)
    const changed = new Set<string>()
    const limit = Math.max(100, previous.found.size + current.found.size + 1)

    for (let iteration = 0; iteration < limit; iteration++) {
        const conversions = new Map<string, FormValue>()
        for (const [identity, field] of current.found) {
            const before = previous.found.get(identity)
            const name = field.props.name as string
            if (
                !before ||
                before.type !== field.type ||
                before.props.name !== name ||
                (field.hidden && (current.fieldCounts.get(name) ?? 0) > 1)
            ) {
                continue
            }
            if (preserveRepresentations?.has(name)) continue
            const value = ownValue(values, name) ?? null
            const next = field.convert(before.props, field.props, value)
            // Visible variants must agree before either can replace the shared value.
            const other = conversions.get(name)
            conversions.set(
                name,
                other === undefined || sameValue(other, next) ? next : value,
            )
        }

        let converted = values
        for (const [name, next] of conversions) {
            if (sameValue(ownValue(values, name) ?? null, next)) {
                continue
            }
            if (converted === values) {
                converted = { ...values }
            }
            Object.defineProperty(converted, name, {
                value: next,
                enumerable: true,
                configurable: true,
                writable: true,
            })
            changed.add(name)
        }
        if (converted === values) {
            return { values, changed }
        }
        previous = current
        values = converted
        current = fields(schema, values)
    }

    throw new Error(
        'Filament cannot settle the field representations. Check for cyclic or excessively interdependent dynamic input types.',
    )
}

/** The state paths of the fields whose validation messages render as HTML. */
export function htmlMessageNames(schema: SchemaComponent[]): Set<string> {
    const names = new Set<string>()
    const collect = (components: SchemaComponent[]) => {
        for (const component of components) {
            if (component.hidden) {
                continue
            }

            if (
                'allowHtmlValidationMessages' in component.props &&
                component.props.allowHtmlValidationMessages === true &&
                typeof component.props.name === 'string'
            ) {
                names.add(component.props.name)
            }

            collect(component.schema ?? [])
        }
    }

    collect(schema)

    return names
}

/** The state paths available to expressions, including item identities. */
export function fieldNames(schema: SchemaComponent[]): Set<string> {
    const names = new Set<string>()
    const collect = (components: SchemaComponent[]) => {
        for (const component of components) {
            if (component.hidden) {
                continue
            }

            if (component.lazyLoaded?.target === 'schema') {
                for (const name of component.lazyLoaded.fields ?? [])
                    names.add(name)
            }

            if (
                'name' in component.props &&
                typeof component.props.name === 'string'
            ) {
                names.add(component.props.name)
                if (typeof component.props.itemIdentity === 'string') {
                    for (const item of component.schema ?? []) {
                        if (
                            'item' in item.props &&
                            typeof item.props.item === 'string'
                        ) {
                            names.add(
                                `${component.props.name}.${item.props.item}.${component.props.itemIdentity}`,
                            )
                        }
                    }
                }
            }

            collect(component.schema ?? [])
        }
    }

    collect(schema)

    return names
}

/**
 * The values that expressions read: those of the fields at `names`. The
 * server withholds the values of the others, such as a field hidden by a
 * fixed value, so expressions read them as `null`, as the server does.
 */
export function shownValues(
    values: Record<string, FormValue>,
    names: Set<string>,
): Record<string, FormValue> {
    return Object.fromEntries(
        Object.entries(values).filter(([name]) => names.has(name)),
    )
}

/**
 * The React key of each component of `schema`, so a component keeps its
 * state and focus when others come and go around it: its own key, or, for
 * one without, its `type` and its place among its siblings of that type
 * without a key.
 */
export function renderKeys(schema: SchemaComponent[]): string[] {
    const counts = new Map<string, number>()

    return schema.map((component) => {
        if (component.key !== undefined) {
            return component.key
        }

        const ordinal = counts.get(component.type) ?? 0
        counts.set(component.type, ordinal + 1)

        return `${component.type}#${ordinal}`
    })
}
