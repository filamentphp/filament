import type { Meta, StoryObj } from '@storybook/react-vite'

import { button, component, SchemaStory } from './support/schema'

const meta = { title: 'Layout/Inbox' } satisfies Meta
export default meta
type Story = StoryObj<typeof meta>

export const Outstanding: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                component(
                    'inbox',
                    {},
                    {
                        schema: [
                            component(
                                'inbox-item',
                                {
                                    title: 'Call Acme',
                                    assignee: {
                                        type: 'group',
                                        id: 'sales',
                                        label: 'Sales',
                                        mine: true,
                                    },
                                },
                                {
                                    key: 'call',
                                    schema: [
                                        button('Open', {
                                            trigger: 'link',
                                            url: '#acme',
                                        }),
                                        button('Complete'),
                                    ],
                                },
                            ),
                            component(
                                'inbox-item',
                                {
                                    title: 'Review project brief',
                                    assignee: {
                                        type: 'person',
                                        id: '3',
                                        label: 'Ada Chen',
                                        mine: true,
                                    },
                                },
                                { key: 'brief' },
                            ),
                            component(
                                'inbox-item',
                                {
                                    title: 'Schedule a site visit',
                                    assignee: null,
                                },
                                { key: 'visit' },
                            ),
                        ],
                    },
                ),
            ]}
        />
    ),
}

export const Empty: Story = {
    render: () => <SchemaStory schema={[component('inbox', {})]} />,
}
