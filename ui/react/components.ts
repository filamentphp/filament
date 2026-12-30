import type { ReactNode } from 'react'

import type {
    FormValue,
    ModalSurfaceDefinition,
    SchemaComponent,
    SchemaLayout,
} from '../core/contract'

export const visibleWhenEmbedded = Symbol('visibleWhenEmbedded')
export const retryRefresh = Symbol('retryRefresh')
export const liveProps = Symbol('liveProps')
/** When the latest automatic refresh's change happened, from `performance.now()`. */
export const refreshedAt = Symbol('refreshedAt')
export const ownsPlacement = Symbol('ownsPlacement')

export interface ComponentRendererContext {
    [retryRefresh]?: () => Promise<void>
    [liveProps]?: Record<string, unknown>
    [refreshedAt]?: number
    children: ReactNode
    schema: SchemaComponent[]
    key: string
    layout?: SchemaLayout
    /** Unwrapped renderers provide their own container for child queries. */
    gridContainer?: boolean
    slots: Record<string, ReactNode>
    surfaces?: Record<string, ModalSurfaceDefinition>
}

/**
 * Renders a schema component of one `type` from its `props`, its rendered
 * child components as `children`, the nodes of those children as `schema`
 * (a form renders them again after a live field changes), and its absolute
 * `key`, which addresses its methods, or `''` when it has none. `layout`
 * configures the immediate child grid when rendering the raw schema yourself.
 * Named child schemas are excluded from body `children` and `schema`, and are
 * rendered separately in `slots` by name.
 */
export type ComponentRenderer<Props = Record<string, unknown>> = ((
    props: Props,
    context: ComponentRendererContext,
) => ReactNode) & {
    /** Mounts its surfaces inside its own state provider instead of the surrounding one. */
    ownsSurfaces?: boolean
    /** The form state that controls the grid item lives inside the renderer. */
    [ownsPlacement]?: boolean
    /** Keep slots in the raw schema when the renderer reconciles its own children. */
    ownsSlots?: boolean
    /** Hide this component when its body has no visible schema components. */
    hideWhenEmpty?: boolean
    /** Pass triggerless registrations through this layout to its surrounding scope. */
    layoutOnly?: boolean
    /** Register a component without placing a control in its owner's layout. */
    isRegistration?: (props: Props) => boolean
    /** Whether a control is usable in a read-only embedded schema. */
    [visibleWhenEmbedded]?: (props: Props) => boolean
    /** The renderer places the retry notice alongside its own refresh controls. */
    [retryRefresh]?: boolean
    /** Preserve empty slots as `null` when their presence suppresses a fallback. */
    preserveEmptySlots?: boolean
    /** Give repeated content its own HTML IDs and local references. */
    scopesIds?: boolean

    /** Converts a surviving field's value when its effective props change, before requests read it. */
    convertValue?: (previous: Props, next: Props, value: FormValue) => FormValue
    /** Whether this value can follow a duplicated repeater item to a new key. */
    canCloneValue?: (value: FormValue) => boolean
}

/**
 * Each schema component `type` that the server may send, and how to render
 * it. Filament's own register here the same way an app's or a package's do.
 */
export const components = new Map<string, ComponentRenderer<never>>()
const panelComponents = new Map<string, typeof components>()

export function getComponent(type: string, panel?: string) {
    const overrides =
        panel === undefined ? undefined : panelComponents.get(panel)
    return (overrides?.get(type) ?? components.get(type)) as
        ComponentRenderer<unknown> | undefined
}

/**
 * Registers how to render schema components by their `type`, such as a
 * custom field's: `registerComponents({ rating: (props, { slots }) => <RatingField {...props} slots={slots} /> })`.
 * A field reads and writes its form's value with `useField(props)`. A later
 * registration of a `type` replaces an earlier one in the same scope. Pass
 * a panel ID to override the application's renderer only in that panel.
 * `createPageResolver()`'s `components` and `panelComponents` options register them
 * when a Filament page loads; an app page that renders a `Schema` itself
 * calls this before it renders.
 */
export function registerComponents(
    registered: Record<string, ComponentRenderer<never>>,
    panel?: string,
): void {
    let registry = components
    if (panel !== undefined) {
        registry = panelComponents.get(panel) ?? new Map()
        panelComponents.set(panel, registry)
    }
    for (const [type, render] of Object.entries(registered)) {
        registry.set(type, render)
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
