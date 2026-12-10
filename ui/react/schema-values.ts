import type { FormValue, SchemaComponent } from '../core/contract'
import { evaluate } from '../core/expression'

/**
 * The state paths of the fields that `schema` renders, at any depth, by the
 * `name` in their props. A hidden component sends none, so the fields it
 * holds have no value in the browser. Pass `values` to exclude paths hidden
 * by a browser expression as well.
 */
export function fieldNames(
    schema: SchemaComponent[],
    values?: Record<string, FormValue>,
): Set<string> {
    const names = new Set<string>()
    const collect = (components: SchemaComponent[]) => {
        for (const component of components) {
            if (
                component.hidden ||
                (values &&
                    component.hiddenWhen &&
                    evaluate(component.hiddenWhen, values) === true)
            ) {
                continue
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
