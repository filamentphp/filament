import type { ReactNode } from 'react'

import type { FormValue, SchemaComponent, SchemaLayout } from '../core/contract'

/**
 * Renders a schema component of one `type` from its `props`, its rendered
 * child components as `children`, the nodes of those children as `schema`
 * (a form renders them again after a live field changes), and its absolute
 * `key`, which addresses its methods, or `''` when it has none. `layout`
 * configures the immediate child grid when rendering the raw schema yourself.
 * Named child schemas are excluded from body `children` and `schema`, and are
 * resolved when the renderer reads them from `slots` by name.
 */
export type ComponentRenderer<Props = Record<string, unknown>> = ((
    props: Props,
    children: ReactNode,
    schema: SchemaComponent[],
    key: string,
    layout: SchemaLayout | undefined,
    slots: Record<string, ReactNode>,
) => ReactNode) & {
    /**
     * Resolve child renderers before calling this renderer. A grid receives
     * `null` when empty. A list receives `<li>` elements and is omitted when empty.
     * Leave unset to render the child schema only where `children` is mounted.
     */
    resolveChildren?: 'grid' | 'list'

    /** Converts a surviving field's value when its effective props change, before requests read it. */
    convertValue?: (previous: Props, next: Props, value: FormValue) => FormValue
}

/**
 * Each schema component `type` that the server may send, and how to render
 * it. Filament's own register here the same way an app's or a package's do.
 */
export const components = new Map<string, ComponentRenderer<never>>()

/**
 * Registers how to render schema components by their `type`, such as a
 * custom field's: `registerComponents({ rating: (props) => <RatingField {...props} /> })`.
 * A field reads and writes its form's value with `useField(props)`. A later
 * registration of a `type` replaces an earlier one, and an app's replaces
 * Filament's own. `createPageResolver()`'s `components` option registers them
 * when a Filament page loads; an app page that renders a `Schema` itself
 * calls this before it renders.
 */
export function registerComponents(
    registered: Record<string, ComponentRenderer<never>>,
): void {
    for (const [type, render] of Object.entries(registered)) {
        components.set(type, render)
    }
}

/**
 * Registers Filament's own components, for each `type` that an app or a
 * package hasn't registered already, since they load after the app's.
 */
export function registerBuiltIns(
    registered: Record<string, ComponentRenderer<never>>,
): void {
    for (const [type, render] of Object.entries(registered)) {
        if (!components.has(type)) {
            components.set(type, render)
        }
    }
}
