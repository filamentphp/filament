import type { TimelineSourcePage } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, SchemaStory } from './support/schema'
import type { Server } from './support/server'

function proposals(): TimelineSourcePage {
    return {
        type: 'proposals',
        key: 'proposals',
        props: { scope: 'oak-desk-lamp' },
        entries: [
            {
                id: '3',
                occurredAt: '2026-05-06T11:30:00.000000Z',
                data: {
                    proposer: 'Maya Patel',
                    status: 'open',
                    fields: [
                        {
                            name: 'price',
                            label: 'Price',
                            original: 79,
                            suggested: '69',
                            current: 85,
                        },
                        {
                            name: 'stock',
                            label: 'In stock',
                            original: 24,
                            suggested: '30',
                            current: 24,
                        },
                    ],
                    hiddenFields: 0,
                    canApply: true,
                    canDismiss: true,
                },
            },
            {
                id: '2',
                occurredAt: '2026-05-05T09:00:00.000000Z',
                data: {
                    proposer: 'Robin Lee',
                    status: 'dismissed',
                    fields: [
                        {
                            name: 'stock',
                            label: 'In stock',
                            original: 24,
                            suggested: '12',
                            current: 24,
                        },
                    ],
                    hiddenFields: 1,
                    decidedBy: 'Alex Kim',
                    canApply: false,
                    canDismiss: false,
                },
            },
            {
                id: '1',
                occurredAt: '2026-05-04T15:45:00.000000Z',
                data: {
                    proposer: null,
                    status: 'applied',
                    fields: [
                        {
                            name: 'price',
                            label: 'Price',
                            original: 89,
                            suggested: '79',
                            current: 85,
                        },
                    ],
                    hiddenFields: 0,
                    decidedBy: 'Alex Kim',
                    canApply: false,
                    canDismiss: false,
                },
            },
        ],
        nextCursor: null,
    }
}

let source = proposals()
const server: Server = ({ method, arguments: input }) => {
    switch (method) {
        case 'getTimeline':
            return { result: { sources: [source] } }
        case 'proposals:dismiss': {
            const entry = source.entries.find(({ id }) => id === input.proposal)
            if (entry)
                entry.data = {
                    ...entry.data,
                    status: 'dismissed',
                    decidedBy: 'Alex Kim',
                    canApply: false,
                    canDismiss: false,
                }
        }
    }
    return { result: null }
}

const meta = {
    title: 'Layout/Proposals',
    parameters: { server },
    beforeEach: () => {
        source = proposals()
    },
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'timeline',
                    { sources: [proposals()] },
                    { key: 'timeline' },
                ),
            ]}
        />
    ),
} satisfies Meta

export default meta
export const Statuses: StoryObj<typeof meta> = {}
