import {
    type ActionGroupProps,
    type ActionProps,
    type AffixProps,
    type CustomSchemaComponent,
    type EntryProps,
    type FieldProps,
    type FormValue,
    type LocalItems,
    type ModalProps,
    type Notification,
    Schema,
    type SchemaComponent,
    type SchemaComponentProps,
    type SchemaLayout,
    type TextContent,
} from '@filament-hq/ui/react'

// Pages provide their methods URL through this context, which isn't public API.
// Importing the copied file keeps it the same module instance that `Schema` reads.
import { MethodsUrlContext } from '../../node_modules/@filament-hq/ui/react/call-method'
import { methodsUrl } from './server'

type Props<Type extends keyof SchemaComponentProps> = SchemaComponentProps[Type]
type TextEntryItem = NonNullable<Props<'text-entry'>['items']>[number]

/** A schema component's optional parts, besides its props. */
type Extra = Partial<Omit<CustomSchemaComponent, 'type' | 'props' | 'hidden'>>

/** Renders a schema as a Filament page would, with the story's server answering its methods. */
export function SchemaStory({
    schema,
    layout,
    wide = false,
}: {
    schema: SchemaComponent[]
    layout?: SchemaLayout
    wide?: boolean
}) {
    return (
        <MethodsUrlContext.Provider value={methodsUrl}>
            <div className={wide ? 'story-stack story-wide' : 'story-stack'}>
                <Schema schema={schema} layout={layout} />
            </div>
        </MethodsUrlContext.Provider>
    )
}

/** A component of a built-in `type`, with its props and optional children. */
export function component<Type extends keyof SchemaComponentProps>(
    type: Type,
    props: Props<Type>,
    extra: Extra = {},
): SchemaComponent {
    return { type, props, ...extra } as SchemaComponent
}

/** A named slot, such as `suffixActions`, `hintActions`, `afterHeader` or `footer`. */
export function slot(name: string, schema: SchemaComponent[]): SchemaComponent {
    return component('slot', { slot: name }, { schema })
}

/** Each repeater's template row and the values a new row starts with. */
const repeaterTemplates = new WeakMap<
    SchemaComponent,
    {
        name: string
        template: SchemaComponent
        state: Record<string, FormValue>
    }
>()

/**
 * The form's `localItems`, so its repeaters add, clone, move and delete rows
 * in the browser. Its schema mirrors the form's, with a template in place of
 * each repeater and hidden nodes for everything else.
 */
function localItemsFor(schema: SchemaComponent[]): LocalItems | undefined {
    const fields: LocalItems['fields'] = {}
    const state: Record<string, FormValue> = {}
    const mirror = (node: SchemaComponent): SchemaComponent => {
        const repeater = repeaterTemplates.get(node)
        if (repeater) {
            fields[repeater.name] = { limit: 20, mode: 'create' }
            Object.assign(state, repeater.state)
            return repeater.template
        }
        if (node.hidden || !node.schema?.length) {
            return { type: node.type, hidden: true, props: {} }
        }
        return { ...node, schema: node.schema.map(mirror) }
    }
    const mirrored = schema.map(mirror)

    return Object.keys(fields).length
        ? { limit: 100, fields, state, schema: mirrored }
        : undefined
}

/** A form around fields, with a Save button unless `submitActionLabel` is null. */
export function form(
    schema: SchemaComponent[],
    state: Record<string, FormValue> = {},
    {
        key = 'form',
        submitActionLabel = 'Save',
        schemaLayout,
        successNotification = { title: 'Saved' },
    }: {
        key?: string
        submitActionLabel?: string | null
        schemaLayout?: SchemaLayout
        /** `null` leaves the notifications to the story's server. */
        successNotification?: Notification | null
    } = {},
): SchemaComponent {
    const localItems = localItemsFor(schema)

    return component(
        'form',
        {
            state,
            submitActionLabel,
            ...(successNotification && { successNotification }),
            ...(localItems && { localItems }),
        },
        { key, schema, schemaLayout },
    )
}

const fieldDefaults = {
    helperText: null,
    required: false,
    disabled: false,
    live: null,
} satisfies Partial<FieldProps>

export const affixDefaults: AffixProps = {
    prefix: null,
    suffix: null,
    prefixIcon: null,
    suffixIcon: null,
    prefixIconColor: 'gray',
    suffixIconColor: 'gray',
    inlinePrefix: false,
    inlineSuffix: false,
}

export function textInputProps(
    name: string,
    label: string,
    props: Partial<Props<'text-input'>> = {},
): Props<'text-input'> {
    return {
        ...fieldDefaults,
        ...affixDefaults,
        name,
        label,
        type: 'text',
        placeholder: null,
        mask: null,
        maxLength: null,
        minLength: null,
        inputMode: null,
        autocomplete: null,
        autocapitalize: null,
        readOnly: false,
        datalist: [],
        revealable: false,
        minValue: null,
        maxValue: null,
        step: null,
        ...props,
    }
}

export const textInput = (
    name: string,
    label: string,
    props: Partial<Props<'text-input'>> = {},
    extra: Extra = {},
) => component('text-input', textInputProps(name, label, props), extra)

export function tagsInputProps(
    name: string,
    label: string,
    props: Partial<Props<'tags-input'>> = {},
): Props<'tags-input'> {
    return {
        ...fieldDefaults,
        ...affixDefaults,
        name,
        label,
        // The backends' English default, which a disabled or read-only tags input doesn't get.
        placeholder: props.disabled || props.readOnly ? null : 'New tag',
        readOnly: false,
        suggestions: [],
        splitKeys: [],
        tagPrefix: null,
        tagSuffix: null,
        color: 'primary',
        reorderable: false,
        loadingPlaceholder: null,
        ...props,
    }
}

export const tagsInput = (
    name: string,
    label: string,
    props: Partial<Props<'tags-input'>> = {},
    extra: Extra = {},
) => component('tags-input', tagsInputProps(name, label, props), extra)

export function selectProps(
    name: string,
    label: string,
    props: Partial<Props<'select'>> = {},
): Props<'select'> {
    return {
        ...fieldDefaults,
        ...affixDefaults,
        name,
        label,
        // The backends' English default, which a disabled select doesn't get.
        placeholder: props.disabled ? null : 'Select an option',
        native: false,
        loadingPlaceholder: null,
        multiple: false,
        searchable: false,
        searchesServer: false,
        options: [],
        optionLabels: {},
        searchDebounce: 1000,
        optionsLimit: 50,
        searchLabels: true,
        searchValues: false,
        wrapOptionLabels: true,
        minItems: null,
        maxItems: null,
        maxItemsMessage: 'Only :count can be selected.',
        selectablePlaceholder: true,
        noOptionsMessage: 'No options available.',
        noSearchResultsMessage: 'No options match your search.',
        searchPrompt: 'Start typing to search',
        searchingMessage: 'Searching...',
        ...props,
    }
}

export const select = (
    name: string,
    label: string,
    props: Partial<Props<'select'>> = {},
    extra: Extra = {},
) => component('select', selectProps(name, label, props), extra)

export function checkboxProps(
    name: string,
    label: string,
    props: Partial<Props<'checkbox'>> = {},
): Props<'checkbox'> {
    return { ...fieldDefaults, name, label, inline: true, ...props }
}

export const checkbox = (
    name: string,
    label: string,
    props: Partial<Props<'checkbox'>> = {},
    extra: Extra = {},
) => component('checkbox', checkboxProps(name, label, props), extra)

export function toggleProps(
    name: string,
    label: string,
    props: Partial<Props<'toggle'>> = {},
): Props<'toggle'> {
    return {
        ...fieldDefaults,
        name,
        label,
        inline: true,
        onIcon: null,
        offIcon: null,
        onColor: 'primary',
        offColor: null,
        ...props,
    }
}

export const toggle = (
    name: string,
    label: string,
    props: Partial<Props<'toggle'>> = {},
    extra: Extra = {},
) => component('toggle', toggleProps(name, label, props), extra)

export function radioProps(
    name: string,
    label: string,
    props: Partial<Props<'radio'>> = {},
): Props<'radio'> {
    return {
        ...fieldDefaults,
        name,
        label,
        options: [],
        descriptions: {},
        inline: false,
        cards: false,
        ...props,
    }
}

export const radio = (
    name: string,
    label: string,
    props: Partial<Props<'radio'>> = {},
    extra: Extra = {},
) => component('radio', radioProps(name, label, props), extra)

export function checkboxListProps(
    name: string,
    label: string,
    props: Partial<Props<'checkbox-list'>> = {},
): Props<'checkbox-list'> {
    return {
        ...fieldDefaults,
        name,
        label,
        options: [],
        descriptions: {},
        searchable: false,
        searchPrompt: 'Start typing to search',
        noSearchResultsMessage: 'No options match your search.',
        bulkToggleable: false,
        minItems: null,
        maxItems: null,
        ...props,
    }
}

export const checkboxList = (
    name: string,
    label: string,
    props: Partial<Props<'checkbox-list'>> = {},
    extra: Extra = {},
) => component('checkbox-list', checkboxListProps(name, label, props), extra)

export function colorPickerProps(
    name: string,
    label: string,
    props: Partial<Props<'color-picker'>> = {},
): Props<'color-picker'> {
    return {
        ...fieldDefaults,
        ...affixDefaults,
        name,
        label,
        format: 'hex',
        placeholder: null,
        readOnly: false,
        presetColors: [],
        eyeDropper: false,
        copyable: false,
        copyMessage: 'Copied',
        loadingPlaceholder: null,
        ...props,
    }
}

export const colorPicker = (
    name: string,
    label: string,
    props: Partial<Props<'color-picker'>> = {},
    extra: Extra = {},
) => component('color-picker', colorPickerProps(name, label, props), extra)

export function toggleButtonsProps(
    name: string,
    label: string,
    props: Partial<Props<'toggle-buttons'>> = {},
): Props<'toggle-buttons'> {
    return {
        ...fieldDefaults,
        name,
        label,
        options: [],
        colors: {},
        icons: {},
        tooltips: {},
        multiple: false,
        inline: false,
        grouped: false,
        fullWidth: false,
        hiddenButtonLabels: false,
        size: 'md',
        ...props,
    }
}

export const toggleButtons = (
    name: string,
    label: string,
    props: Partial<Props<'toggle-buttons'>> = {},
    extra: Extra = {},
) => component('toggle-buttons', toggleButtonsProps(name, label, props), extra)

export function fileUploadProps(
    name: string,
    label: string,
    props: Partial<Props<'file-upload'>> = {},
): Props<'file-upload'> {
    return {
        ...fieldDefaults,
        name,
        label,
        direct: false,
        acceptedFileTypes: [],
        mimeTypeMap: {},
        minSize: null,
        maxSize: 12288,
        chunkSize: null,
        fetchFileInformation: false,
        multiple: false,
        minFiles: 0,
        maxFiles: props.multiple ? 30 : 1,
        maxParallelUploads: 2,
        withFileNames: false,
        reorderable: false,
        deletable: true,
        pasteable: true,
        previewable: true,
        openable: false,
        downloadable: false,
        panelLayout: null,
        avatar: false,
        // The backends' English defaults.
        placeholder: props.multiple ? 'Choose files' : 'Choose file',
        uploadingMessage: 'Uploading file...',
        uploadFailedMessage: 'Upload failed.',
        image: null,
        ...props,
    }
}

export function sectionProps(
    props: Partial<Props<'section'>> = {},
): Props<'section'> {
    return { heading: null, description: null, ...props }
}

export const section = (
    props: Partial<Props<'section'>>,
    schema: SchemaComponent[],
    extra: Extra = {},
) => component('section', sectionProps(props), { schema, ...extra })

/** A schema button. Without `action` or `url`, it does nothing when clicked. */
export const button = (
    label: string,
    props: Partial<ActionProps> = {},
    extra: Extra = {},
) => component('button', { label, ...props }, extra)

/**
 * A button whose action runs on the story's server, showing its pending state
 * meanwhile. Like a backend's, it calls the `action` method of the component
 * keyed `actions.<name>`.
 */
export const methodButton = (
    label: string,
    name: string,
    props: Partial<ActionProps> = {},
    extra: Extra = {},
) =>
    button(
        label,
        { action: { method: 'action', writing: false }, ...props },
        { key: `actions.${name}`, ...extra },
    )

/** A button that asks for confirmation in a modal, then runs its action. */
export function confirmedButton(
    label: string,
    name: string,
    modal: Partial<ModalProps> & Pick<ModalProps, 'heading'>,
    props: Partial<ActionProps> = {},
): SchemaComponent {
    return button(
        label,
        {
            actionName: name,
            action: { method: 'action', writing: true },
            surface: 'modal',
            ...props,
        },
        {
            key: `actions.${name}`,
            surfaces: {
                modal: {
                    key: 'modal',
                    applyForm: null,
                    unsavedChangesAlert: false,
                    action: true,
                    defaultFooter: true,
                    closeAfterSubmit: true,
                    props: {
                        // The backends' English default for a modal that runs an action.
                        description: 'Are you sure you would like to do this?',
                        submitActionLabel: 'Confirm',
                        cancelActionLabel: 'Cancel',
                        ...modal,
                    },
                    content: {
                        schema: [
                            slot('footer', [
                                button(modal.submitActionLabel ?? 'Confirm', {
                                    modalLabel: 'submit',
                                    submit: true,
                                    color: props.color ?? 'primary',
                                }),
                                button('Cancel', {
                                    modalLabel: 'cancel',
                                    close: true,
                                    color: 'gray',
                                }),
                            ]),
                        ],
                    },
                },
            },
        },
    )
}

export const actionGroup = (
    label: string,
    actions: SchemaComponent[],
    props: Partial<ActionGroupProps> = {},
) => component('action-group', { label, ...props }, { schema: actions })

export const text = (
    content: TextContent,
    props: Partial<Props<'text'>> = {},
) =>
    component('text', {
        content,
        color: 'gray',
        size: null,
        weight: null,
        badge: false,
        ...props,
    })

export function imageProps(
    url: string,
    alt: string,
    props: Partial<Props<'image'>> = {},
): Props<'image'> {
    return {
        url,
        alt,
        imageWidth: null,
        imageHeight: '8rem',
        alignment: 'start',
        tooltip: null,
        circular: false,
        ...props,
    }
}

export const image = (
    url: string,
    alt: string,
    props: Partial<Props<'image'>> = {},
    extra: Extra = {},
) => component('image', imageProps(url, alt, props), extra)

export function repeaterProps(
    name: string,
    label: string,
    props: Partial<Props<'repeater'>> = {},
): Props<'repeater'> {
    return {
        ...fieldDefaults,
        name,
        label,
        addActionLabel: '',
        addable: true,
        cloneable: false,
        reorderable: true,
        reorderableWithDragAndDrop: true,
        reorderableWithButtons: false,
        addBetween: false,
        addBetweenActionLabel: 'Insert between',
        addActionAlignment: 'center',
        minItems: null,
        maxItems: null,
        collapsible: false,
        collapsed: false,
        itemNumbers: false,
        itemHeaders: true,
        truncateItemLabel: true,
        labelBetweenItems: null,
        compact: false,
        simple: false,
        ...props,
    }
}

/**
 * A repeater in a form keyed `form`, with a row for each item key. `fields`
 * gives a row's fields from its state path prefix, such as `tasks.a1`, and
 * `defaults` the values of a new row's fields, by field name.
 */
export function repeater(
    name: string,
    label: string,
    items: string[],
    fields: (path: string) => SchemaComponent[],
    {
        props = {},
        defaults = {},
        itemLabel,
    }: {
        props?: Partial<Props<'repeater'>>
        defaults?: Record<string, FormValue>
        itemLabel?: (item: string) => string
    } = {},
): SchemaComponent {
    // The template row has no label, as a backend sends `null` for a blank one.
    const row = (item: string) =>
        component(
            'repeater-item',
            {
                item,
                ...(itemLabel &&
                    item !== '__fi__' && { label: itemLabel(item) }),
            },
            { key: `form.${name}.${item}`, schema: fields(`${name}.${item}`) },
        )
    const build = (keys: string[]) =>
        component('repeater', repeaterProps(name, label, props), {
            key: `form.${name}`,
            schema: keys.map(row),
        })
    const node = build(items)
    repeaterTemplates.set(node, {
        name,
        template: build(['__fi__']),
        state: Object.fromEntries(
            Object.entries(defaults).map(([field, value]) => [
                `${name}.__fi__.${field}`,
                value,
            ]),
        ),
    })

    return node
}

/** A key-value field in a form keyed `form`, with a row for each item key. */
export function keyValue(
    name: string,
    label: string,
    rows: string[],
    {
        props = {},
        inputs = {},
        deletable = true,
    }: {
        props?: Partial<Props<'key-value'>>
        inputs?: Partial<
            Pick<
                Props<'key-value-input'>,
                'disabled' | 'placeholder' | 'readOnly'
            >
        >
        deletable?: boolean
    } = {},
): SchemaComponent {
    const fieldProps: Props<'key-value'> = {
        ...fieldDefaults,
        name,
        label,
        keyLabel: 'Key',
        valueLabel: 'Value',
        addActionLabel: 'Add row',
        deleteActionLabel: 'Delete row',
        reorderActionLabel: 'Reorder row',
        addable: true,
        reorderable: false,
        ...props,
    }
    const build = (keys: string[]) =>
        component('key-value', fieldProps, {
            key: `form.${name}`,
            schema: keys.map((item) =>
                component(
                    'repeater-item',
                    { item, ...(!deletable && { deletable }) },
                    {
                        key: `form.${name}.${item}`,
                        schema: [
                            textInput(
                                `${name}.${item}.key`,
                                fieldProps.keyLabel,
                                inputs,
                            ),
                            component('key-value-input', {
                                ...fieldDefaults,
                                name: `${name}.${item}.value`,
                                label: fieldProps.valueLabel,
                                placeholder: null,
                                readOnly: false,
                                ...inputs,
                            }),
                        ],
                    },
                ),
            ),
        })
    const node = build(rows)
    repeaterTemplates.set(node, {
        name,
        template: build(['__fi__']),
        state: { [`${name}.__fi__.key`]: '', [`${name}.__fi__.value`]: null },
    })

    return node
}

export function fieldset(
    label: string,
    schema: SchemaComponent[],
    props: Partial<Props<'fieldset'>> = {},
) {
    return component('fieldset', { label, ...props }, { schema })
}

export function emptyState(
    heading: string,
    props: Partial<Props<'empty-state'>> = {},
    footer: SchemaComponent[] = [],
) {
    return component(
        'empty-state',
        { heading, description: null, ...props },
        { schema: footer.length ? [slot('footer', footer)] : [] },
    )
}

/** A standalone schema icon. Like the backends, it always sends a color and omits unset settings. */
export const schemaIcon = (
    icon: string,
    props: Partial<Props<'icon'>> = {},
    extra: Extra = {},
) => component('icon', { icon, color: 'primary', ...props }, extra)

const entryDefaults = {
    hiddenLabel: false,
    inlineLabel: false,
    alignment: 'start',
    tooltip: null,
    url: null,
    openUrlInNewTab: false,
} satisfies Partial<EntryProps>

export function textEntryProps(
    label: string,
    state: Props<'text-entry'>['state'],
    props: Partial<Props<'text-entry'>> = {},
): Props<'text-entry'> {
    return {
        ...entryDefaults,
        label,
        state,
        placeholder: null,
        ...props,
    }
}

export const textEntry = (
    label: string,
    state: Props<'text-entry'>['state'],
    props: Partial<Props<'text-entry'>> = {},
    extra: Extra = {},
) => component('text-entry', textEntryProps(label, state, props), extra)

export function iconEntryProps(
    label: string,
    state: Props<'icon-entry'>['state'],
    props: Partial<Props<'icon-entry'>> = {},
): Props<'icon-entry'> {
    return { ...entryDefaults, label, state, placeholder: null, ...props }
}

export function colorEntryProps(
    label: string,
    state: Props<'color-entry'>['state'],
    props: Partial<Props<'color-entry'>> = {},
): Props<'color-entry'> {
    return { ...entryDefaults, label, state, placeholder: null, ...props }
}

export function imageEntryProps(
    label: string,
    items: Props<'image-entry'>['items'],
    props: Partial<Props<'image-entry'>> = {},
): Props<'image-entry'> {
    return {
        ...entryDefaults,
        label,
        state: null,
        placeholder: null,
        items,
        imageWidth: null,
        imageHeight: null,
        circular: false,
        square: false,
        stacked: false,
        wrap: true,
        ...props,
    }
}

export function keyValueEntryProps(
    label: string,
    rows: Props<'key-value-entry'>['rows'],
    props: Partial<Props<'key-value-entry'>> = {},
): Props<'key-value-entry'> {
    return {
        ...entryDefaults,
        label,
        state: null,
        placeholder: 'No entries',
        keyLabel: 'Key',
        valueLabel: 'Value',
        rows,
        ...props,
    }
}

export const keyValueEntry = (
    label: string,
    rows: Props<'key-value-entry'>['rows'],
    props: Partial<Props<'key-value-entry'>> = {},
    extra: Extra = {},
) => component('key-value-entry', keyValueEntryProps(label, rows, props), extra)

/** A formatted value of a `text-entry`'s `items`, with no decorations unless given. */
export function entryItem(
    text: TextEntryItem['text'],
    props: Partial<TextEntryItem> = {},
): TextEntryItem {
    return {
        prefix: null,
        text,
        suffix: null,
        copyableState: null,
        color: null,
        icon: null,
        iconColor: null,
        url: null,
        tooltip: null,
        ...props,
    }
}

/** Lays components out in a row, as actions are. */
export const inline: SchemaLayout = { alignment: 'start', gap: 'compact' }

/** A labelled row of components, for comparing variations. */
export const row = (label: string, schema: SchemaComponent[]) =>
    component(
        'fieldset',
        { label, contained: false },
        { schema, schemaLayout: inline },
    )

/** Options for selects and radios, from value and label pairs. */
export const options = (entries: Record<string, string>) =>
    Object.entries(entries).map(([value, label]) => ({ value, label }))
