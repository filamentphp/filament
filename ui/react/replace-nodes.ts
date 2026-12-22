import type { SchemaComponent } from '../core/contract'

/**
 * `schema` with each component whose key is in `nodes` replaced by its new
 * render, at any depth. The components around them stay the same objects.
 */
export function replaceNodes(
    schema: SchemaComponent[],
    nodes: Record<string, SchemaComponent>,
    expected?: SchemaComponent,
): SchemaComponent[] {
    let result = schema
    for (const [index, component] of schema.entries()) {
        let next = component
        if (
            (!expected || component === expected) &&
            component.key !== undefined &&
            Object.hasOwn(nodes, component.key)
        ) {
            next = nodes[component.key]
        } else if (!component.hidden && component.schema) {
            const children = replaceNodes(component.schema, nodes, expected)
            if (children !== component.schema)
                next = { ...component, schema: children }
        }

        if (next === component) continue
        if (result === schema) result = schema.slice()
        result[index] = next
    }
    return result
}
