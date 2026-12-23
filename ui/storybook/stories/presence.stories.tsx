import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, form, SchemaStory, textInput } from './support/schema'
import type { Server } from './support/server'

const server: Server = () => ({
    result: [
        { name: 'Ada Wilson', fields: [{ form: 'form', path: 'name' }] },
        { name: 'Ben Smith', fields: [] },
    ],
})

const meta = {
    title: 'Layout/Presence',
    parameters: { server },
    render: () => (
        <SchemaStory
            schema={[
                form(
                    [
                        component(
                            'presence',
                            {
                                subscription: {
                                    channel: 'private-project',
                                    scope: 'viewer',
                                },
                            },
                            { key: 'form.presence' },
                        ),
                        textInput('name', 'Project name'),
                        textInput('summary', 'Summary'),
                    ],
                    { name: 'Kitchen renovation', summary: '' },
                    { submitActionLabel: null },
                ),
            ]}
        />
    ),
} satisfies Meta

export default meta
export const Project: StoryObj<typeof meta> = {}
