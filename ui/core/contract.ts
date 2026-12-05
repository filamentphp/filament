// The data that the Rust and Go packages send to the frontend as Inertia props.

/** The panel a page belongs to, sent as the `panel` prop. */
export interface Panel {
    id: string
    path: string
    brandName: string
    navigation: NavigationItem[]
}

/** A link in the panel's navigation. */
export interface NavigationItem {
    label: string
    url: string
    isActive: boolean
}

/** The panel page being shown, sent as the `page` prop. */
export interface Page {
    title: string
    schema: SchemaComponent[]
}

/**
 * One component of a schema: its `type`, which selects the React component
 * that renders it, that component's `props`, and any child components.
 */
export interface SchemaComponent {
    type: string
    props: Record<string, unknown>
    schema?: SchemaComponent[]
}

/** The `props` of a `section` component. */
export interface SectionProps {
    heading: string
    description?: string
}

/** The `props` of a `text` component. */
export interface TextProps {
    content: string
}
