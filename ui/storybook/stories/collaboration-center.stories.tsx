import type { CollaborationCenterProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, SchemaStory } from './support/schema'
import type { Server } from './support/server'

const entrance = {
    title: 'Projects · Station entrance',
    url: '#timeline=activity&source=team&entry=12',
    preview:
        '@Maya, can you check the width of the new doors before we send the plans?',
    occurredAt: '2026-05-07T14:20:00Z',
    read: false,
}
const lighting = {
    title: 'Projects · Platform lighting',
    url: '#timeline=activity&source=team&entry=11',
    preview: 'The supplier confirmed delivery for next Thursday.',
    occurredAt: '2026-05-07T11:30:00Z',
    read: true,
}
const brief = {
    title: 'Projects · Station entrance',
    url: '#timeline=activity&source=team&entry=10',
    preview: 'The revised brief is ready for review.',
    occurredAt: '2026-05-06T10:15:00Z',
    read: false,
}

const discussions = {
    joined: [entrance, lighting],
    following: [
        entrance,
        {
            title: 'Projects · Ticket office',
            url: '#timeline=activity&source=office',
            preview: null,
            occurredAt: null,
            read: true,
        },
    ],
    unread: [entrance, brief],
    mentions: [entrance],
}
const counts = { joined: 2, following: 2, unread: 2, mentions: 1 }
const empty = {
    counts: { joined: 0, following: 0, unread: 0, mentions: 0 },
    items: [],
}

const server: Server = ({ arguments: { tab } }) => ({
    result: { counts, items: discussions[tab as keyof typeof discussions] },
})

const meta = {
    title: 'Layout/Collaboration Center',
    args: { counts, items: discussions.joined },
    parameters: { server },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                component('collaboration-center', props, {
                    key: 'collaborationCenter',
                }),
            ]}
        />
    ),
} satisfies Meta<CollaborationCenterProps>

export default meta
type Story = StoryObj<typeof meta>

export const Populated: Story = {}
export const Empty: Story = {
    args: empty,
    parameters: { server: () => ({ result: empty }) },
}
