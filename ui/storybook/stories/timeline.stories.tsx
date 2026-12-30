import { createPageResolver } from '@filament-hq/ui/pages'
import {
    type ApprovalTimelineEntryData,
    type HistoryRecoveryPreview,
    Notifications,
    type TimelineProps,
    type TimelineSourcePage,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'
import { within } from 'storybook/test'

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

const [recordHistory] = RecordHistory.args?.sources ?? []
const liveHistory: TimelineSourcePage = {
    ...recordHistory,
    props: {
        ...recordHistory.props,
        realtime: { channel: 'private-project-7', scope: 'viewer' },
    },
}

/** A colleague's committed change arrives while the timeline is open. */
export const LiveRecordHistory: Story = {
    args: { sources: [liveHistory] },
    parameters: {
        server: (({ method }) =>
            method === 'history:authorizeRealtime'
                ? { result: { auth: 'granted' } }
                : {
                      result: {
                          sources: [
                              {
                                  ...liveHistory,
                                  entries: [
                                      {
                                          id: '3',
                                          occurredAt:
                                              '2026-05-08T08:15:00.000000Z',
                                          data: {
                                              source: 'model',
                                              performedBy: {
                                                  kind: 'user',
                                                  name: '31',
                                              },
                                              requestedBy: null,
                                              reason: null,
                                              group: null,
                                              fields: [
                                                  {
                                                      name: 'summary',
                                                      before: 'Accessible main entrance',
                                                      after: 'Accessible main entrance and ramp',
                                                  },
                                              ],
                                          },
                                      },
                                      ...liveHistory.entries,
                                  ],
                              },
                          ],
                      },
                  }) satisfies Server,
    },
    async beforeEach() {
        const resolveAppPage = async () => () => null
        await createPageResolver(resolveAppPage, {
            realtime: () => ({
                connection: { socket_id: '1.2', state: 'connected' },
                connect() {},
                disconnect() {},
                subscribe: () => ({
                    subscribed: true,
                    subscriptionPending: false,
                    bind() {},
                    unbind() {},
                }),
                unsubscribe() {},
            }),
        })('filament/Page')
        return async () => {
            await createPageResolver(resolveAppPage)('filament/Page')
        }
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

const pendingChanges = round('2', '2026-05-07T09:30:00.000000Z', {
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
})

const changes = approvals([
    pendingChanges,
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
                heading: 'Review changes to oak desk lamp',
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
                        button('Approve and apply', { submit: 'approval' }),
                        button('Cancel', { close: true, color: 'gray' }),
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

const proposal = approvals([
    { ...pendingChanges, data: { ...pendingChanges.data, agent: true } },
])

export const ReviewingAnAgentProposal: Story = {
    ...ReviewingChanges,
    args: { sources: [proposal] },
    beforeEach: () => {
        reviewed = structuredClone(proposal)
    },
    play: async ({ canvas, canvasElement, userEvent }) => {
        // The requester's name is its own element, so match the whole byline.
        await canvas.findByText(
            (_, element) =>
                element?.tagName === 'P' &&
                element.textContent ===
                    'Proposed by the assistant on behalf of Anna Lee',
        )
        await userEvent.click(canvas.getByRole('button', { name: 'Reject' }))
        await within(canvasElement.ownerDocument.body).findByText(
            'Update oak desk lamp · Proposed by the assistant on behalf of Anna Lee',
        )
    },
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

const history: TimelineSourcePage = {
    type: 'history',
    key: 'history',
    props: { scope: 'project-7' },
    nextCursor: null,
    entries: [
        {
            id: '2',
            occurredAt: '2026-05-07T14:20:00.000000Z',
            data: {
                source: 'panel',
                performedBy: { kind: 'user', name: '28' },
                fields: [
                    { name: 'status', before: 'In review', after: 'Approved' },
                ],
            },
        },
        {
            id: '1',
            occurredAt: '2026-05-04T09:00:00.000000Z',
            data: {
                source: 'panel',
                performedBy: { kind: 'user', name: '19' },
                canRecover: true,
                fields: [
                    {
                        name: 'summary',
                        before: 'New entrance',
                        after: 'Accessible main entrance',
                    },
                    { name: 'status', before: 'Draft', after: 'In review' },
                    { name: 'budget' },
                ],
            },
        },
    ],
}

const preview: HistoryRecoveryPreview = {
    token: 'revision-2',
    fields: [
        {
            name: 'summary',
            label: 'Summary',
            current: 'Accessible main entrance',
            previous: 'New entrance',
            conflict: false,
        },
        {
            name: 'status',
            label: 'Status',
            current: 'Approved',
            previous: 'Draft',
            conflict: true,
        },
    ],
}

function recoveryStory(mode?: HistoryRecoveryPreview['approval']): Story {
    const initial = structuredClone(history)
    const decision = {
        reviewer: 'Sam Ortiz',
        decidedAt: '2026-05-07T16:00:00.000000Z',
    }
    const request = (fields: HistoryRecoveryPreview['fields']) =>
        round(
            'f32e7098-194b-45f6-ae55-793cd915354c',
            '2026-05-07T15:00:00.000000Z',
            {
                action: 'Update project',
                recoveryOf: '1',
                input: fields.map(({ name, label, previous }) => ({
                    name,
                    label,
                    value: previous,
                })),
            },
        )
    const approval = request(preview.fields)
    if (mode === 'apply') {
        approval.data.input = []
        approval.data.canDecide = true
        approval.data.canApply = true
        approval.data.fields = preview.fields.map(
            ({ name, label, current, previous }) => ({
                name,
                label,
                current,
                original: name === 'status' ? 'In review' : current,
                suggested: previous,
            }),
        )
    } else if (mode === 'run') {
        approval.data = {
            ...approval.data,
            ...decision,
            status: 'approved',
            canRun: true,
        }
    }
    if (mode === 'apply' || mode === 'run') initial.entries.unshift(approval)

    let source: TimelineSourcePage
    const server: Server = ({ method, arguments: input }) => {
        if (method === 'getTimeline') return { result: { sources: [source] } }
        const operation = mode && !input.approvalId ? 'request' : mode
        if (method === 'history:previewRecovery')
            return { result: { ...preview, approval: operation } }

        const selected = (input.restore ?? []) as string[]
        const fields = preview.fields.filter(({ name }) =>
            selected.includes(name),
        )
        if (method === 'history:decide' || input.approvalId) {
            const data = source.entries[0].data
            Object.assign(data, decision, {
                status:
                    input.decision === 'reject'
                        ? 'rejected'
                        : input.decision === 'requestChanges'
                          ? 'changesRequested'
                          : 'approved',
                explanation: input.explanation ?? null,
                canDecide: false,
                canRun: false,
                canApply: false,
            })
            if (method === 'history:decide') return { result: null }
            data.outcome = 'success'
            if (approval.data.fields)
                data.fields = approval.data.fields.map((field) => ({
                    ...field,
                    reviewed: selected.includes(field.name)
                        ? field.suggested
                        : field.current,
                }))
        } else if (operation === 'request') {
            source = structuredClone(history)
            source.entries.unshift(request(fields))
            return { result: { requested: true } }
        }

        source.entries.at(-1)!.data.canRecover = false
        source.entries.unshift({
            id: '3',
            occurredAt: '2026-05-08T10:00:00.000000Z',
            data: {
                source: 'recovery',
                group: '1',
                performedBy: { kind: 'user', name: '19' },
                fields: fields.map(({ name, current, previous }) => ({
                    name,
                    before: current,
                    after: previous,
                })),
            },
        })
        return { result: null }
    }

    return {
        args: { sources: [initial] },
        parameters: { server },
        beforeEach: () => {
            source = structuredClone(initial)
        },
        render: (props) => <Notifications>{meta.render(props)}</Notifications>,
    }
}

export const Reversal: Story = { ...recoveryStory() }
export const RequestingRecovery: Story = { ...recoveryStory('request') }
export const RunningAnApprovedRecovery: Story = { ...recoveryStory('run') }
export const ReviewingRecovery: Story = { ...recoveryStory('apply') }
