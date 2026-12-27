import type { TextProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colors, textControls } from './support/layout'
import { component, SchemaStory, text } from './support/schema'

const sizes = ['xs', 'sm', 'md', 'lg', 'xl'] as const
const weights = ['light', 'normal', 'medium', 'semibold', 'bold'] as const

const meta = {
    title: 'Foundations/Text',
    args: {
        content: 'Invoices are sent on the first day of each month.',
        color: 'gray',
        size: null,
        weight: null,
        badge: false,
        fontFamily: null,
        icon: null,
        iconPosition: null,
        tooltip: null,
        copyable: false,
        copyMessage: null,
    },
    argTypes: {
        ...textControls('icon', 'tooltip', 'copyMessage'),
        color: { control: 'select', options: colors },
        size: { control: 'inline-radio', options: [null, ...sizes] },
        weight: { control: 'select', options: [null, ...weights] },
        fontFamily: {
            control: 'inline-radio',
            options: [null, 'sans', 'serif', 'mono'],
        },
        iconPosition: {
            control: 'inline-radio',
            options: [null, 'before', 'after'],
        },
    },
    render: (props) => <SchemaStory schema={[component('text', props)]} />,
} satisfies Meta<TextProps>

export default meta
type Story = StoryObj<typeof meta>

/** The schema `text` component. Change its props in Controls. */
export const Playground: Story = {}

export const Sizes: Story = {
    render: () => (
        <SchemaStory
            schema={sizes.map((size) =>
                text(`Size ${size}: the quick brown fox`, {
                    size,
                    color: 'gray',
                }),
            )}
        />
    ),
}

export const Weights: Story = {
    render: () => (
        <SchemaStory
            schema={weights.map((weight) =>
                text(`Weight ${weight}: the quick brown fox`, { weight }),
            )}
        />
    ),
}

export const Colors: Story = {
    render: () => (
        <SchemaStory
            schema={colors.map((color) =>
                text(`The ${color} text color`, { color }),
            )}
        />
    ),
}

/** `badge` draws the text as a badge, which can have an icon. */
export const Badges: Story = {
    render: () => (
        <SchemaStory
            layout={{ alignment: 'start', gap: 'compact' }}
            schema={[
                text('Draft', { badge: true }),
                text('Published', {
                    badge: true,
                    color: 'success',
                    icon: 'heroicon-check',
                }),
                text('Scheduled', {
                    badge: true,
                    color: 'info',
                    icon: 'heroicon-clock',
                }),
                text('Needs review', { badge: true, color: 'warning' }),
                text('Archived', {
                    badge: true,
                    color: 'danger',
                    icon: 'heroicon-archive-box',
                    iconPosition: 'after',
                }),
            ]}
        />
    ),
}

export const CopyableAndMonospace: Story = {
    render: () => (
        <SchemaStory
            schema={[
                text('ws_live_9b31f0c2', {
                    fontFamily: 'mono',
                    copyable: true,
                    copyMessage: 'Workspace ID copied',
                    tooltip: 'Copy the workspace ID',
                }),
                text({
                    html: 'Read the <a href="#">billing guide</a> first.',
                    plain: 'Read the billing guide first.',
                }),
            ]}
        />
    ),
}
