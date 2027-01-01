import {
    type FormValue,
    type RichEditorFieldProps,
    registerRichEditorExtensions,
    registerRichEditorTools,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { Mark } from '@tiptap/core'

import office from './support/office.svg?no-inline'
import {
    button,
    checkbox,
    colorPicker,
    component,
    form,
    SchemaStory,
    select,
    slot,
    textInput,
} from './support/schema'
import type { MethodRequest, Server } from './support/server'

const body = JSON.stringify({
    type: 'doc',
    content: [
        {
            type: 'heading',
            attrs: { level: 2 },
            content: [{ type: 'text', text: 'Studio hours' }],
        },
        {
            type: 'paragraph',
            content: [
                { type: 'text', text: 'Starting in May, the studio opens at ' },
                { type: 'text', text: '8 am', marks: [{ type: 'bold' }] },
                { type: 'text', text: ' on weekdays.' },
            ],
        },
    ],
})

const linkFields = [
    textInput('url', 'URL', { inputMode: 'url', autofocus: true }),
    checkbox('shouldOpenInNewTab', 'Open in a new tab'),
]

const palette = {
    ocean: { label: 'Ocean', color: '#0369a1', darkColor: '#7dd3fc' },
    berry: { label: 'Berry', color: '#9d174d', darkColor: '#f9a8d4' },
}

/** The dialog the hosts send: palette names with swatches, and a custom color while none is chosen. */
const colorFields = [
    select('color', 'Color', {
        options: Object.entries(palette).map(([value, swatch]) => ({
            value,
            label: {
                html: `<span class="fi-fo-rich-editor-text-color-select-option"><span class="color" data-color="${value}" style="--color: ${swatch.color}; --dark-color: ${swatch.darkColor}"></span><span>${swatch.label}</span></span>`,
                plain: swatch.label,
            },
        })),
    }),
    colorPicker(
        'customColor',
        'Custom color',
        { placeholder: '#0ea5e9' },
        { hiddenWhen: { filled: { state: 'color' } } },
    ),
]

const dialogs = {
    link: { heading: 'Link', fields: linkFields },
    textColor: { heading: 'Text color', fields: colorFields },
    photo: { heading: 'Insert the studio photo?', fields: [] },
    announcement: {
        heading: 'Announcement',
        fields: [
            textInput('heading', 'Heading', { autofocus: true }),
            textInput('message', 'Message'),
        ],
    },
    attachFiles: {
        heading: 'Edit image',
        fields: [
            textInput('alt', 'Alternative text', { autofocus: true }),
            textInput('width', 'Width (pixels)', {
                type: 'integer',
                minValue: 1,
                maxValue: 10000,
                step: 1,
            }),
        ],
    },
}

const teams = [
    { id: '01', label: 'Design' },
    { id: '2', label: 'Development' },
    { id: '3', label: 'Operations' },
]

const server: Server = ({ method, arguments: parameters }) => {
    if (method === 'getMentionSearchResultsForJs') {
        const search = String(parameters.search).toLowerCase()
        return {
            result: teams.filter(({ label }) =>
                label.toLowerCase().includes(search),
            ),
        }
    }
    if (method === 'getMentionLabelsForJs') {
        const mentions = parameters.mentions as {
            triggerCharacter: string
            id: string
        }[]
        const ids = new Set(
            mentions
                .filter(({ triggerCharacter }) => triggerCharacter === '#')
                .map(({ id }) => id),
        )
        return {
            result: {
                '#': Object.fromEntries(
                    teams
                        .filter(({ id }) => ids.has(id))
                        .map(({ id, label }) => [id, label]),
                ),
            },
        }
    }
    if (method === 'getCustomBlockPreviewsForJs') {
        const blocks = parameters.customBlocks as {
            key: number
            id: string
            config: Record<string, unknown>
        }[]
        return {
            result: blocks.map(({ key, id, config }) => {
                if (id === 'announcement') {
                    const heading = document.createElement('h3')
                    const message = document.createElement('p')
                    heading.textContent =
                        typeof config.heading === 'string'
                            ? config.heading
                            : 'Announcement'
                    message.textContent =
                        typeof config.message === 'string' ? config.message : ''
                    return {
                        key,
                        label: 'Announcement',
                        preview: heading.outerHTML + message.outerHTML,
                        shouldApplyProseStylingToPreview: true,
                    }
                }
                if (id === 'photo')
                    return {
                        key,
                        label: 'Studio photo',
                        preview: `<img src="${office}" alt="Studio buildings at sunset" width="320">`,
                        shouldApplyProseStylingToPreview: true,
                    }
                return {
                    key,
                    label: 'Opening hours',
                    preview: null,
                    shouldApplyProseStylingToPreview: false,
                }
            }),
        }
    }
    const key = parameters.surface as keyof typeof dialogs
    if (!dialogs[key]) return { result: null }
    const { fields } = dialogs[key]
    const mount = parameters.mount as MethodRequest['state']
    const isBlock = key === 'announcement' || key === 'photo'
    if (method === 'prepareSurface')
        return {
            result: {
                ...(isBlock && {
                    submitActionLabel:
                        mount.mode === 'edit' ? 'Save' : 'Insert',
                }),
                schema: [
                    form(
                        fields,
                        isBlock
                            ? (mount.config as MethodRequest['state'])
                            : key === 'textColor' &&
                                typeof mount.color === 'string' &&
                                !(mount.color in palette)
                              ? { color: null, customColor: mount.color }
                              : mount,
                        {
                            key,
                            submitActionLabel: null,
                        },
                    ),
                    slot('footer', [
                        button('Cancel', { close: true, color: 'gray' }),
                        button('Apply', { submit: key, modalLabel: 'submit' }),
                    ]),
                ],
            },
        }
    if (method === 'applySurface') {
        const { state } = parameters.request as MethodRequest
        return {
            result: {
                result:
                    key === 'textColor'
                        ? { color: state.color || state.customColor || null }
                        : state,
                submitted: { state, schema: fields },
                completion: { close: true },
            },
        }
    }
    return { result: null }
}

function editor(props: RichEditorFieldProps, value: FormValue) {
    const field = component('rich-editor', props, {
        key: `form.${props.name}`,
        surfaces: Object.fromEntries(
            Object.entries(dialogs).map(([key, { heading }]) => [
                key,
                {
                    key,
                    applyForm: key,
                    unsavedChangesAlert: false,
                    props: {
                        heading,
                        description: null,
                        width: 'lg',
                        submitActionLabel: 'Apply',
                        cancelActionLabel: 'Cancel',
                    },
                },
            ]),
        ),
    })
    return <SchemaStory schema={[form([field], { [props.name]: value })]} />
}

const meta = {
    title: 'Fields/Rich editor',
    parameters: { server },
    args: {
        name: 'body',
        label: 'Body',
        placeholder: 'Write your post…',
        loadingPlaceholder: 'Loading…',
        helperText: 'Visible to subscribers.',
        required: true,
        disabled: false,
        live: null,
        linkProtocols: ['http', 'https', 'mailto', 'tel'],
        toolbarButtons: [
            [
                'bold',
                'italic',
                'underline',
                'strike',
                'subscript',
                'superscript',
                'link',
            ],
            ['h2', 'h3'],
            ['alignStart', 'alignCenter', 'alignEnd'],
            ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
            ['table'],
            ['undo', 'redo'],
        ],
        floatingToolbars: [
            {
                node: 'table',
                buttons: [
                    'tableAddColumnBefore',
                    'tableAddColumnAfter',
                    'tableDeleteColumn',
                    'tableAddRowBefore',
                    'tableAddRowAfter',
                    'tableDeleteRow',
                    'tableMergeCells',
                    'tableSplitCell',
                    'tableToggleHeaderRow',
                    'tableToggleHeaderCell',
                    'tableDelete',
                ],
            },
        ],
        minHeight: '10rem',
        maxHeight: null,
        stickyToolbar: false,
        textColors: {},
    },
    render: (props) => editor(props, { document: body }),
} satisfies Meta<RichEditorFieldProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const MergeTagsAndMentions: Story = {
    args: {
        label: 'Welcome message',
        helperText:
            'Type {{ for merge tags, @ for colleagues or # to search for teams.',
        toolbarButtons: [
            ['bold', 'italic', 'link'],
            ['bulletList', 'orderedList'],
            ['mergeTags'],
            ['undo', 'redo'],
        ],
        activePanel: 'mergeTags',
        stickyPanels: true,
        mergeTags: [
            { id: 'name', label: 'First name' },
            { id: 'studio', label: 'Studio' },
            { id: 'date', label: 'Start date' },
            { id: 'email', label: 'Email' },
        ],
        noMergeTagSearchResultsMessage: 'No matching tags.',
        mentions: [
            {
                triggerCharacter: '@',
                isSearchable: false,
                items: [
                    { id: '0', label: 'Ana Martínez' },
                    { id: '01', label: 'Amir Khan' },
                    { id: '2', label: 'سارة حسن' },
                ],
                extraAttributes: { 'data-provider': 'colleagues' },
                noOptionsMessage: 'No colleagues available.',
                noSearchResultsMessage: 'No matching colleagues.',
                searchPrompt: 'Search for a colleague.',
                searchingMessage: 'Searching for colleagues…',
            },
            {
                triggerCharacter: '#',
                isSearchable: true,
                items: [],
                noOptionsMessage: 'No teams available.',
                noSearchResultsMessage: 'No matching teams.',
                searchPrompt: 'Search for a team.',
                searchingMessage: 'Searching for teams…',
            },
        ],
    },
    render: (props) =>
        editor(props, {
            document: JSON.stringify({
                type: 'doc',
                content: [
                    {
                        type: 'paragraph',
                        content: [
                            { type: 'text', text: 'Welcome, ' },
                            { type: 'mergeTag', attrs: { id: 'name' } },
                            { type: 'text', text: '!' },
                        ],
                    },
                    {
                        type: 'paragraph',
                        content: [
                            { type: 'text', text: 'Your mentor is ' },
                            { type: 'mention', attrs: { char: '@', id: '0' } },
                            { type: 'text', text: ' from ' },
                            { type: 'mention', attrs: { char: '#', id: '01' } },
                            { type: 'text', text: '.' },
                        ],
                    },
                ],
            }),
        }),
}

export const CustomBlocks: Story = {
    args: {
        toolbarButtons: [
            ['bold', 'italic', 'link'],
            ['h2', 'h3'],
            ['customBlocks'],
            ['undo', 'redo'],
        ],
        customBlocks: [
            {
                label: '',
                blocks: [
                    {
                        id: 'hours',
                        label: 'Opening hours',
                        icon: 'heroicon-o-clock',
                    },
                ],
            },
            {
                label: 'Editorial',
                blocks: [
                    {
                        id: 'announcement',
                        label: 'Announcement',
                        icon: 'heroicon-o-megaphone',
                        action: 'announcement',
                    },
                    {
                        id: 'photo',
                        label: 'Studio photo',
                        icon: 'heroicon-o-photo',
                        action: 'photo',
                        confirmationOnly: true,
                    },
                ],
            },
        ],
        searchableCustomBlocks: true,
        customBlocksGrid: true,
        activePanel: 'customBlocks',
        stickyPanels: true,
        stickyToolbar: true,
    },
    render: (props) =>
        editor(props, {
            document: JSON.stringify({
                type: 'doc',
                content: [
                    ...JSON.parse(body).content,
                    {
                        type: 'customBlock',
                        attrs: {
                            id: 'announcement',
                            config: {
                                heading: 'Open studio',
                                message:
                                    'Join us on Saturday for coffee and a tour.',
                            },
                        },
                    },
                    { type: 'customBlock', attrs: { id: 'hours', config: {} } },
                    { type: 'paragraph' },
                ],
            }),
        }),
}
export const MinimalBlockControls: Story = {
    ...CustomBlocks,
    args: {
        ...CustomBlocks.args,
        minimalCustomBlockControls: true,
        customBlocksGrid: false,
    },
}
export const Attachments: Story = {
    args: {
        toolbarButtons: [
            ['bold', 'italic', 'link'],
            ['attachFiles'],
            ['undo', 'redo'],
        ],
        fileAttachments: {
            enabled: false,
            resizableImages: true,
            previews: { studio: office },
            acceptedFileTypes: ['image/jpeg', 'image/png'],
            minSize: null,
            maxSize: 2048,
            direct: false,
            chunkSize: null,
            uploadingFileMessage: 'Uploading file...',
        },
        helperText: 'Select the image to edit its alternative text or width',
    },
    render: (props) =>
        editor(props, {
            document: JSON.stringify({
                type: 'doc',
                content: [
                    ...JSON.parse(body).content,
                    {
                        type: 'paragraph',
                        content: [
                            {
                                type: 'image',
                                attrs: {
                                    id: 'studio',
                                    alt: 'Studio buildings at sunset',
                                    width: 320,
                                },
                            },
                        ],
                    },
                ],
            }),
        }),
}
export const Formatting: Story = {
    args: {
        toolbarButtons: [
            [
                {
                    label: 'Paragraph style',
                    buttons: ['paragraph', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
                    textualButtons: true,
                },
            ],
            [
                'bold',
                'italic',
                'highlight',
                'textColor',
                'small',
                'lead',
                'link',
            ],
            [
                {
                    label: 'Alignment',
                    buttons: [
                        'alignStart',
                        'alignCenter',
                        'alignEnd',
                        'alignJustify',
                    ],
                },
            ],
            ['details', 'horizontalRule', 'table', 'clearFormatting'],
        ],
        floatingToolbars: [
            ...meta.args.floatingToolbars,
            { node: 'paragraph', buttons: ['bold', 'italic', 'link'] },
        ],
        textColors: palette,
        stickyToolbar: true,
        minHeight: '12rem',
        maxHeight: '24rem',
    },
}

registerRichEditorExtensions({
    keyboard: Mark.create({
        name: 'keyboard',
        parseHTML: () => [{ tag: 'kbd' }],
        renderHTML: () => ['kbd', 0],
    }),
})
registerRichEditorTools({
    keyboard: {
        run: (editor) => editor.chain().focus().toggleMark('keyboard').run(),
    },
})

export const CustomTool: Story = {
    args: {
        toolbarButtons: [['bold', 'italic', 'keyboard']],
        extensions: ['keyboard'],
        tools: [{ name: 'keyboard', label: 'Keyboard shortcut', toggle: true }],
    },
    render: (props) =>
        editor(props, {
            document: JSON.stringify({
                type: 'doc',
                content: [
                    {
                        type: 'paragraph',
                        content: [
                            { type: 'text', text: 'Press ' },
                            {
                                type: 'text',
                                text: 'Escape',
                                marks: [{ type: 'keyboard' }],
                            },
                            { type: 'text', text: ' to return to the editor.' },
                        ],
                    },
                ],
            }),
        }),
}

export const Disabled: Story = { args: { disabled: true } }
export const Empty: Story = {
    render: (props) => editor(props, null),
}
