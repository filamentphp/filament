import {
    type ApprovalTimelineEntryData,
    Notifications,
    type TimelineProps,
    type TimelineSourcePage,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    component,
    SchemaStory,
    slot,
    textInput,
} from './support/schema'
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

export const RecordHistory: Story = {
    args: {
        sources: [
            {
                type: 'history',
                key: 'history',
                props: { scope: 'project-7' },
                nextCursor: null,
                entries: [
                    {
                        id: '2',
                        occurredAt: '2026-05-07T14:20:00.000000Z',
                        data: {
                            source: 'import',
                            group: 'batch-427',
                            reason: 'Updated the brief after the site visit.',
                            requestedBy: { kind: 'user', name: '28' },
                            performedBy: {
                                kind: 'process',
                                name: 'project-import',
                            },
                            fields: [
                                {
                                    name: 'summary',
                                    before: 'New entrance',
                                    after: 'Accessible main entrance',
                                },
                                { name: 'budget' },
                            ],
                        },
                    },
                    {
                        id: '1',
                        occurredAt: '2026-05-04T09:00:00.000000Z',
                        data: {
                            source: 'model',
                            performedBy: null,
                            requestedBy: null,
                            reason: null,
                            group: null,
                            fields: [
                                {
                                    name: 'summary',
                                    before: '',
                                    after: 'New entrance',
                                },
                                { name: 'review_date', after: null },
                            ],
                        },
                    },
                ],
            },
        ],
    },
}

const round = (
    id: string,
    occurredAt: string,
    data: Partial<ApprovalTimelineEntryData>,
) => ({
    id,
    occurredAt,
    data: {
        action: 'Refund',
        requester: 'Anna Lee',
        status: 'pending',
        superseded: false,
        input: [
            { name: 'amount', label: 'Amount', value: '50' },
            { name: 'reason', label: 'Reason', value: 'Delivery arrived late' },
        ],
        reviewer: null,
        decidedAt: null,
        explanation: null,
        outcome: null,
        canDecide: false,
        canRun: false,
        ...data,
    } satisfies ApprovalTimelineEntryData,
})

const approvals = (
    entries: ReturnType<typeof round>[],
): TimelineSourcePage => ({
    key: 'approvals',
    type: 'approvals',
    props: {},
    entries,
    nextCursor: null,
})

const decided = {
    reviewer: 'Sam Ortiz',
    decidedAt: '2026-05-07T10:00:00.000000Z',
}

export const ReviewingAnApproval: Story = {
    args: {
        sources: [
            approvals([
                round('2', '2026-05-07T09:30:00.000000Z', { canDecide: true }),
            ]),
        ],
    },
}

const changes = approvals([
    round('2', '2026-05-07T09:30:00.000000Z', {
        action: 'Update oak desk lamp',
        input: [],
        fields: [
            {
                name: 'price',
                label: 'Price',
                original: 79,
                current: 85,
                suggested: '69',
            },
            {
                name: 'stock',
                label: 'In stock',
                original: 24,
                current: 24,
                suggested: '30',
            },
        ],
        hiddenFields: 0,
        canDecide: true,
        canApply: true,
    }),
    round('1', '2026-05-06T09:30:00.000000Z', {
        action: 'Update oak desk lamp',
        status: 'changesRequested',
        superseded: true,
        reviewer: 'Sam Ortiz',
        decidedAt: '2026-05-06T10:00:00.000000Z',
        input: [],
        fields: [
            {
                name: 'stock',
                label: 'In stock',
                original: 24,
                current: 24,
                suggested: '12',
            },
        ],
        hiddenFields: 1,
        canApply: false,
        explanation: 'Include the new shipment in the stock count.',
    }),
])

let reviewed: TimelineSourcePage
const reviewServer: Server = ({ method, arguments: input }) => {
    if (method === 'getTimeline') return { result: { sources: [reviewed] } }
    if (method === 'approvals:decide') {
        const entry = reviewed.entries[0]
        entry.data = {
            ...entry.data,
            ...decided,
            explanation: String(input.explanation),
            status:
                input.decision === 'reject' ? 'rejected' : 'changesRequested',
            canDecide: false,
            canApply: false,
        }
    }
    if (method === 'prepareSurface')
        return {
            result: {
                schema: [
                    component(
                        'form',
                        {
                            state: { price: '69', stock: '30' },
                            submitActionLabel: null,
                        },
                        {
                            key: 'approval',
                            schema: [
                                textInput(
                                    'price',
                                    'Price',
                                    {},
                                    { key: 'approval.price' },
                                ),
                                textInput(
                                    'stock',
                                    'In stock',
                                    {},
                                    { key: 'approval.stock' },
                                ),
                            ],
                        },
                    ),
                    slot('footer', [
                        button('Cancel', { close: true, color: 'gray' }),
                        button('Approve and apply', { submit: 'approval' }),
                    ]),
                ],
            },
        }
    if (method === 'applySurface')
        return {
            result: {
                result: null,
                submitted: {
                    state: (input.request as { state: unknown }).state,
                    schema: [],
                },
                completion: { close: true },
            },
            notifications: [{ title: 'Changes applied', status: 'success' }],
        }
    return { result: null }
}

export const ReviewingChanges: Story = {
    args: { sources: [changes] },
    parameters: { server: reviewServer },
    decorators: [
        (Story) => (
            <Notifications>
                <Story />
            </Notifications>
        ),
    ],
    beforeEach: () => {
        reviewed = structuredClone(changes)
    },
    render: (props) => (
        <SchemaStory
            schema={[
                component('timeline', props, {
                    key: 'timeline',
                    surfaces: {
                        applyApproval: {
                            key: 'applyApproval',
                            applyForm: 'approval',
                            unsavedChangesAlert: false,
                            props: {
                                heading: 'Review changes',
                                description: null,
                                submitActionLabel: 'Approve and apply',
                                cancelActionLabel: 'Cancel',
                            },
                        },
                    },
                }),
            ]}
        />
    ),
}

export const AppliedChanges: Story = {
    args: {
        sources: [
            approvals([
                round('2', '2026-05-07T09:30:00.000000Z', {
                    action: 'Update oak desk lamp',
                    input: [],
                    status: 'approved',
                    ...decided,
                    fields: [
                        {
                            name: 'price',
                            label: 'Price',
                            original: 105,
                            current: 96,
                            suggested: '98',
                            reviewed: '96',
                        },
                        {
                            name: 'sale',
                            label: 'Sale ends',
                            original: '2026-05-20',
                            current: null,
                            suggested: '2026-06-01',
                            reviewed: null,
                        },
                    ],
                    hiddenFields: 0,
                    canApply: false,
                }),
                round('1', '2026-05-06T09:30:00.000000Z', {
                    action: 'Update oak desk lamp',
                    input: [],
                    superseded: true,
                    fields: [
                        {
                            name: 'price',
                            label: 'Price',
                            original: 105,
                            current: 96,
                            suggested: '99',
                        },
                    ],
                    hiddenFields: 0,
                    canApply: false,
                }),
            ]),
        ],
    },
}

export const RunningAnApprovedRequest: Story = {
    args: {
        sources: [
            approvals([
                round('2', '2026-05-07T09:30:00.000000Z', {
                    status: 'approved',
                    ...decided,
                    explanation: 'Within the refund policy.',
                    canRun: true,
                }),
                round('1', '2026-05-06T09:30:00.000000Z', {
                    status: 'changesRequested',
                    superseded: true,
                    ...decided,
                    explanation: 'Check the delivery date first.',
                    input: [{ name: 'amount', label: 'Amount', value: '500' }],
                }),
            ]),
        ],
    },
}
