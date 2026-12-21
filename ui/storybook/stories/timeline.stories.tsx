import type { TimelineProps, TimelineSourcePage } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, SchemaStory } from './support/schema'
import type { Server } from './support/server'

const updates: TimelineSourcePage = {
    key: 'updates',
    type: 'text',
    props: {},
    entries: [
        {
            id: '3',
            occurredAt: '2026-05-07T14:20:00.000000Z',
            data: { text: 'Aisha sent the revised brief to the client.' },
        },
        {
            id: '2',
            occurredAt: '2026-05-05T09:00:00.000000Z',
            data: { text: 'Ben uploaded the first draft.' },
        },
    ],
    nextCursor: 'older',
}

const notes: TimelineSourcePage = {
    key: 'notes',
    type: 'text',
    props: {},
    entries: [
        {
            id: '2',
            occurredAt: '2026-05-06T11:30:00.000000Z',
            data: { text: 'Maya requested a floor plan for the new entrance.' },
        },
    ],
    nextCursor: null,
}

const older: TimelineSourcePage = {
    ...updates,
    entries: [
        {
            id: '1',
            occurredAt: '2026-05-04T13:15:00.000000Z',
            data: { text: 'Ben opened the project.' },
        },
    ],
    nextCursor: null,
}

const server: Server = ({ arguments: input }) => ({
    result: {
        sources: [input.cursors || input.focus ? older : updates, notes],
    },
})

const meta = {
    title: 'Layout/Timeline',
    args: { sources: [updates, notes] },
    parameters: { server },
    render: (props) => (
        <SchemaStory
            schema={[component('timeline', props, { key: 'timeline' })]}
        />
    ),
} satisfies Meta<TimelineProps>

export default meta
type Story = StoryObj<typeof meta>

export const Activity: Story = {}
export const Empty: Story = { args: { sources: [{ ...notes, entries: [] }] } }
