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
 * Each schema component `type` that the Rust and Go packages send, and the
 * `props` of the React component that renders it.
 */
export interface SchemaComponentProps {
    section: SectionProps
    text: TextProps
    form: FormProps
    'text-input': TextInputFieldProps
    select: SelectFieldProps
}

/**
 * One component of a schema: its `type`, which selects the React component
 * that renders it, that component's `props`, and any child components.
 */
export type SchemaComponent = {
    [Type in keyof SchemaComponentProps]: {
        type: Type
        props: SchemaComponentProps[Type]
        schema?: SchemaComponent[]
    }
}[keyof SchemaComponentProps]

/** The `props` of a `section` component. */
export interface SectionProps {
    heading: string
    description?: string
}

/** The `props` of a `text` component. */
export interface TextProps {
    content: string
}

/** The `props` of a `form` component. Its fields are in its `schema`. */
export interface FormProps {
    /** The URL that validates and submits the form's values as JSON. */
    action: string
    /** The URL that loads a select's options from a POST whose JSON body holds `field`, `search` and `state`. */
    optionsUrl: string
    /** Each field's initial value, by name. */
    state: Record<string, FormValue>
    submitLabel: string
}

/** A field's value: text, a select's chosen value or values, or nothing. */
export type FormValue = string | string[] | null

/** The `props` of a `text-input` component. */
export interface TextInputFieldProps {
    name: string
    label: string
    type: 'email' | 'text'
    placeholder: string | null
    helperText: string | null
    prefix: string | null
    suffix: string | null
    required: boolean
    disabled: boolean
    maxLength: number | null
}

/** One option of a select. */
export interface SelectOption {
    value: string
    label: string
    disabled?: boolean
}

/** The `props` of a `select` component. */
export interface SelectFieldProps {
    name: string
    label: string
    placeholder: string | null
    helperText: string | null
    required: boolean
    disabled: boolean
    multiple: boolean
    /** Whether the user can filter the options by typing. */
    searchable: boolean
    /** Whether typing searches the server instead of filtering `options`. */
    searchesServer: boolean
    /** The fields whose changes reload `options` from the server. */
    dependsOn: string[]
    options: SelectOption[]
    /** Labels of chosen values that aren't in `options`, such as server search results. */
    optionLabels: Record<string, string>
}
