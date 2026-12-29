import type { TimelineSourcePage } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, SchemaStory } from './support/schema'
import { delay, type Server } from './support/server'

function discussion(): TimelineSourcePage {
    return {
        type: 'discussion',
        key: 'team',
        props: {
            scope: 'launch',
            resolved: false,
            readOnly: false,
            replyable: true,
            resolvable: true,
            following: false,
            mentionable: true,
        },
        entries: [
            {
                id: '1',
                occurredAt: '2026-05-06T11:30:00.000000Z',
                data: {
                    author: 'Robin Lee',
                    body: 'Can we confirm the launch date?',
                    mentions: [],
                    read: false,
                    replyTo: null,
                },
            },
        ],
        nextCursor: null,
    }
}

let source = discussion()
const server: Server = async ({ method, arguments: input }) => {
    switch (method) {
        case 'getTimeline':
            return { result: { sources: [source] } }
        case 'team:searchMentions':
            return { result: [{ name: 'Robin Lee', key: 'robin' }] }
        case 'team:follow':
            source.props.following = input.following === true
            break
        case 'team:resolve':
            source.props.resolved = input.resolved === true
            break
        case 'team:markRead':
            for (const entry of source.entries) {
                if (Array.isArray(input.ids) && input.ids.includes(entry.id))
                    entry.data.read = true
            }
            break
        case 'team:askAgent':
        case 'team:post':
            source.entries.push({
                id: String(source.entries.length + 1),
                occurredAt: new Date().toISOString(),
                data: {
                    author: 'Maya Patel',
                    body: String(input.body),
                    replyTo:
                        typeof input.replyTo === 'string'
                            ? input.replyTo
                            : null,
                    mentions:
                        Array.isArray(input.mentions) && input.mentions.length
                            ? ['Robin Lee']
                            : [],
                    read: true,
                },
            })
            if (method === 'team:askAgent') {
                const thread = source
                const replyTo = String(thread.entries.length)
                await delay(1800)
                thread.entries.push({
                    id: String(thread.entries.length + 1),
                    occurredAt: new Date().toISOString(),
                    data: {
                        agent: true,
                        author: null,
                        body: 'I’d ask the launch team to confirm the date before announcing it.',
                        replyTo,
                        mentions: [],
                        read: false,
                    },
                })
                return { result: true }
            }
    }
    return { result: null }
}

const meta = {
    title: 'Layout/Discussion',
    parameters: { server },
    beforeEach: () => {
        source = discussion()
    },
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'timeline',
                    { sources: [source] },
                    { key: 'timeline' },
                ),
            ]}
        />
    ),
} satisfies Meta

export default meta
export const Interactive: StoryObj<typeof meta> = {}
export const WithAssistant: StoryObj<typeof meta> = {
    beforeEach: () => {
        source.props.agent = 'planning'
    },
}
