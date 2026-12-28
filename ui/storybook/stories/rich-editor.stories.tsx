import type { FormValue, RichEditorFieldProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    checkbox,
    component,
    form,
    SchemaStory,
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

const fields = [
    textInput('url', 'URL', { inputMode: 'url', autofocus: true }),
    checkbox('shouldOpenInNewTab', 'Open in a new tab'),
]

const server: Server = ({ method, arguments: parameters }) => {
    if (method === 'prepareSurface')
        return {
            result: {
                schema: [
                    form(fields, parameters.mount as MethodRequest['state'], {
                        key: 'link',
                        submitActionLabel: null,
                    }),
                    slot('footer', [
                        button('Cancel', { close: true, color: 'gray' }),
                        button('Apply', { submit: 'link' }),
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
        surfaces: {
            link: {
                key: 'link',
                applyForm: 'link',
                unsavedChangesAlert: false,
                props: {
                    heading: 'Link',
                    description: null,
                    width: 'lg',
                    submitActionLabel: 'Apply',
                    cancelActionLabel: 'Cancel',
                },
            },
        },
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
    },
    render: (props) => editor(props, { document: body }),
} satisfies Meta<RichEditorFieldProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}
export const Disabled: Story = { args: { disabled: true } }
export const Empty: Story = {
    render: (props) => editor(props, null),
}
