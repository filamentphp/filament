import type { ColorEntryProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { colorEntryProps, component, SchemaStory } from './support/schema'

const meta = {
    title: 'Infolists/Color entry',
    args: colorEntryProps('Brand color', '#6366f1', {
        tooltip: 'Indigo',
        copyable: true,
        copyMessage: 'Brand color copied',
    }),
    render: (props) => (
        <SchemaStory schema={[component('color-entry', props)]} />
    ),
} satisfies Meta<ColorEntryProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Palette: Story = {
    args: {
        label: 'Brand palette',
        state: null,
        items: [
            '#6366f1',
            'hsl(188 86% 43%)',
            'rgb(16, 185, 129)',
            'rgba(245, 158, 11, 0.8)',
        ].map((state) => ({
            state,
            tooltip: state,
            copyable: true,
        })),
    },
}

export const Empty: Story = {
    args: {
        state: null,
        placeholder: 'No brand color',
        emptyTooltip: 'Choose a theme first',
    },
}
