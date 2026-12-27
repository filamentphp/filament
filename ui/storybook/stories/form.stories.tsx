import type { FormProps, SchemaComponent } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    checkbox,
    component,
    SchemaStory,
    slot,
    text,
    textInput,
} from './support/schema'
import type { Server } from './support/server'

const schema = [
    {
        ...slot('header', [
            text('New project', { size: 'lg', weight: 'semibold' }),
        ]),
        key: 'project.header',
    },
    textInput(
        'name',
        'Project name',
        { required: true },
        { key: 'project.name' },
    ),
    component(
        'slot',
        { slot: 'footer' },
        {
            key: 'project.footer',
            schemaLayout: { alignment: 'between' },
            schema: [
                checkbox(
                    'footer.notify',
                    'Notify the team',
                    {},
                    { key: 'project.footer.notify' },
                ),
            ],
        },
    ),
    {
        ...slot('submitAction', [
            button(
                'Create project',
                { icon: 'heroicon-plus', submit: true },
                {
                    key: 'project.submitAction.submit',
                    grow: false,
                },
            ),
        ]),
        key: 'project.submitAction',
    },
]

const server: Server = ({ method, state }) => {
    if (method !== 'submit') return { result: null }
    if (!state.name) {
        return { result: null, errors: { name: 'Enter a project name.' } }
    }

    return { result: null, submitted: { state, schema } }
}

const meta = {
    title: 'Layout/Form',
    args: {
        successNotification: { title: 'Project created' },
        failureNotification: { title: 'Could not create the project' },
    },
    parameters: { server },
    render: (notifications) => (
        <SchemaStory
            schema={[
                component(
                    'form',
                    {
                        state: { name: '', 'footer.notify': true },
                        submitActionLabel: null,
                        ...notifications,
                    },
                    { key: 'project', schema },
                ),
            ]}
        />
    ),
} satisfies Meta<Pick<FormProps, 'successNotification' | 'failureNotification'>>

export default meta
type Story = StoryObj<typeof meta>

/** Submit with and without a project name to try both notifications. */
export const Playground: Story = {}

/** Omitted notifications keep field errors without a popup. */
export const WithoutNotifications: Story = {
    args: { successNotification: undefined, failureNotification: undefined },
}

const projectFields = [
    textInput('name', 'Project name', { required: true }),
    textInput('team', 'Team'),
    {
        ...slot('footer', [
            button('Create & create another', {
                color: 'gray',
                submit: true,
                arguments: { another: true },
                resetFormAfterSubmit: [],
            }),
        ]),
        schemaLayout: { alignment: 'start' as const },
    },
]

/** Create another project for the same team. */
export const CreateAnother: Story = {
    parameters: {
        server: ((request) => {
            if (request.method !== 'submit' || !request.state.name)
                return server(request)

            return {
                result: null,
                notifications: [{ title: 'Created', status: 'success' }],
                submitted: {
                    state: { name: '', team: '' },
                    schema: projectFields,
                },
                actionSuccess: {
                    preserve: request.arguments.another
                        ? { team: request.state.team }
                        : undefined,
                },
            }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'form',
                    {
                        state: { name: '', team: '' },
                        submitActionLabel: 'Create',
                        requiresRequestId: true,
                    },
                    { key: 'project', schema: projectFields },
                ),
            ]}
        />
    ),
}

const headerActionForms = ['Profile', 'Workspace'].map((title) => {
    const key = title.toLowerCase()

    return {
        type: 'form',
        key,
        props: {
            state: { name: '' },
            submitActionLabel: null,
            successNotification: { title: `${title} saved` },
            failureNotification: { title: `Could not save ${key}` },
        },
        schema: [
            component(
                'slot',
                { slot: 'header' },
                {
                    key: `${key}.header`,
                    schemaLayout: { alignment: 'between' },
                    schema: [
                        text(title, { size: 'lg', weight: 'semibold' }),
                        button(
                            `Save ${key}`,
                            { submit: key },
                            { key: `${key}.header.save` },
                        ),
                    ],
                },
            ),
            textInput(
                'name',
                `${title} name`,
                { required: true },
                { key: `${key}.name` },
            ),
        ],
    } satisfies SchemaComponent
})

/** Each header action and Enter submission target only their named form. */
export const HeaderActions: Story = {
    parameters: {
        server: (({ component, method, state }) => {
            const form = headerActionForms.find(
                (form) => form.key === component,
            )
            if (method !== 'submit' || !form) return { result: null }
            if (!state.name) {
                return { result: null, errors: { name: 'Enter a name.' } }
            }

            return {
                result: null,
                submitted: { state, schema: form.schema },
            }
        }) satisfies Server,
    },
    render: () => <SchemaStory schema={headerActionForms} />,
}
