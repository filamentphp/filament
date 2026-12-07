import type { SchemaComponent } from '../core/contract'

/**
 * `schema` with each component whose key is in `nodes` replaced by its new
 * render, at any depth. The components around them stay the same objects.
 */
export function replaceNodes(
    schema: SchemaComponent[],
    nodes: Record<string, SchemaComponent>,
): SchemaComponent[] {
    return schema.map((component) => {
        if (
            component.key !== undefined &&
            Object.hasOwn(nodes, component.key)
        ) {
            return nodes[component.key]
        }

        // A hidden component holds nothing to replace.
        if (component.hidden) {
            return component
        }

        return component.schema
            ? { ...component, schema: replaceNodes(component.schema, nodes) }
            : component
    })
}
