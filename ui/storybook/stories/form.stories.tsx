import type { FormProps } from '@filament-hq/ui/react'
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
    slot('header', [text('New project', { size: 'lg', weight: 'semibold' })]),
    textInput('name', 'Project name', { required: true }),
    component(
        'slot',
        { slot: 'footer' },
        {
            schemaLayout: { alignment: 'between' },
            schema: [checkbox('footer.notify', 'Notify the team')],
        },
    ),
    slot('submitAction', [
        button(
            'Create project',
            { icon: 'heroicon-plus', submit: true },
            {
                key: 'project.submitAction.submit',
                grow: false,
            },
        ),
    ]),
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
        successMessage: 'Project created.',
        failureMessage: 'Could not create the project.',
    },
    parameters: { server },
    render: (messages) => (
        <SchemaStory
            schema={[
                component(
                    'form',
                    {
                        state: { name: '', 'footer.notify': true },
                        submitActionLabel: null,
                        ...messages,
                    },
                    { key: 'project', schema },
                ),
            ]}
        />
    ),
} satisfies Meta<Pick<FormProps, 'successMessage' | 'failureMessage'>>

export default meta
type Story = StoryObj<typeof meta>

/** Submit with and without a project name to try both messages. */
export const Playground: Story = {}
