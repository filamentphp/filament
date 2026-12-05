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
    /**
     * The URL that runs a component's method from a POST whose JSON body holds
     * `component` (its address, such as `settings.city`), `method`,
     * `arguments` and the `state` of the form around it, and that responds
     * with `{ result }`.
     */
    methodsUrl: string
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
        /** The key that addresses the component's methods, for a component that has them. */
        key?: string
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
    /** Addresses the methods of the components inside the form, as its key, a `.` and theirs. */
    schemaKey: string
    /** Each field's initial value, by name. */
    state: Record<string, FormValue>
    submitLabel: string
}

/** A field's value: text, a select's chosen value or values, or nothing. */
export type FormValue = string | string[] | null

/** The `props` that every field sends, whatever its type. */
export interface FieldProps {
    name: string
    label: string
    helperText: string | null
    required: boolean
    disabled: boolean
    /**
     * Whether changing the field runs its `afterStateUpdated` method, which
     * sends back the form values it changed.
     */
    afterStateUpdated: boolean
}

/** The `props` of a `text-input` component. */
export interface TextInputFieldProps extends FieldProps {
    type: 'email' | 'text'
    placeholder: string | null
    prefix: string | null
    suffix: string | null
    maxLength: number | null
}

/** One option of a select. */
export interface SelectOption {
    value: string
    label: string
    disabled?: boolean
}

/** The `props` of a `select` component. */
export interface SelectFieldProps extends FieldProps {
    placeholder: string | null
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
