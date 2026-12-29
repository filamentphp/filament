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

const colorFields = [
    select('color', 'Color', {
        options: [
            { value: 'ocean', label: 'Ocean' },
            { value: 'berry', label: 'Berry' },
        ],
    }),
]

const dialogs = {
    link: { heading: 'Link', fields: linkFields },
    textColor: { heading: 'Text color', fields: colorFields },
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

const server: Server = ({ method, arguments: parameters }) => {
    const key = parameters.surface as keyof typeof dialogs
    if (!dialogs[key]) return { result: null }
    const { fields } = dialogs[key]
    if (method === 'prepareSurface')
        return {
            result: {
                schema: [
                    form(fields, parameters.mount as MethodRequest['state'], {
                        key,
                        submitActionLabel: null,
                    }),
                    slot('footer', [
                        button('Cancel', { close: true, color: 'gray' }),
                        button('Apply', { submit: key }),
                    ]),
                ],
            },
        }
    if (method === 'applySurface') {
        const { state } = parameters.request as MethodRequest
        return {
            result: {
                result: state,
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
        textColors: {
            ocean: { color: '#0369a1', darkColor: '#7dd3fc' },
            berry: { color: '#9d174d', darkColor: '#f9a8d4' },
        },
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
