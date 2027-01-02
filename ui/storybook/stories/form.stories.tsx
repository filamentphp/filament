import type { FormProps, SchemaComponent } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    checkbox,
    component,
    form,
    SchemaStory,
    section,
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

const editFields = [textInput('name', 'Project name', { required: true })]

/** Save a project and continue editing the saved value. */
export const EditRecord: Story = {
    parameters: {
        server: ((request) => {
            if (request.method !== 'submit' || !request.state.name)
                return server(request)

            return {
                result: null,
                notifications: [{ title: 'Saved', status: 'success' }],
                submitted: {
                    state: request.state,
                    schema: editFields,
                    editBaseline: 'updated',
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
                        state: { name: 'Atlas' },
                        editBaseline: 'original',
                        refreshPage: true,
                        submitActionLabel: 'Save changes',
                    },
                    { key: 'edit', schema: editFields },
                ),
            ]}
        />
    ),
}

const orderFields = [
    section(
        { heading: 'Delivery' },
        [
            textInput('city', 'City', { required: true }),
            slot('footer', [
                button(
                    'Save delivery',
                    {
                        action: {
                            method: 'action',
                            writing: true,
                            savesFormComponent: true,
                        },
                        successNotificationTitle: 'Delivery saved',
                    },
                    { key: 'order.delivery.footer.save' },
                ),
            ]),
        ],
        { key: 'order.delivery' },
    ),
    textInput('note', 'Order note', { required: true }),
]

/** Save the empty order, then save just the city. The order note keeps its error. */
export const SectionSave: Story = {
    parameters: {
        server: (({ method, state }) => {
            const errors: Record<string, string> = {}
            if (!state.city) errors.city = 'Enter a city.'
            if (method === 'action') {
                return {
                    result: null,
                    validatedPaths: ['city'],
                    ...(state.city ? { savedPaths: ['city'] } : { errors }),
                }
            }
            if (method !== 'submit') return { result: null }
            if (!state.note) errors.note = 'Enter an order note.'
            if (Object.keys(errors).length) return { result: null, errors }
            return { result: null, submitted: { state, schema: orderFields } }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    orderFields,
                    { city: '', note: '' },
                    { key: 'order', submitActionLabel: 'Save order' },
                ),
            ]}
        />
    ),
}

const projectFields = [
    textInput('name', 'Project name', { required: true }),
    textInput('team', 'Team'),
    textInput('code', 'Project code'),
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

let createdProjects = 0

/** Create another project for the same team. Each draft starts from the next project code. */
export const CreateAnother: Story = {
    parameters: {
        server: ((request) => {
            if (request.method !== 'submit' || !request.state.name)
                return server(request)

            createdProjects++

            return {
                result: null,
                notifications: [{ title: 'Created', status: 'success' }],
                submitted: {
                    state: {
                        name: '',
                        team: '',
                        code: `PRJ-${createdProjects + 1}`,
                    },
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
                        state: { name: '', team: '', code: 'PRJ-1' },
                        submitActionLabel: 'Create',
                        usesFreshDefaults: true,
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
