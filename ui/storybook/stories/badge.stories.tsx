import { Badge, Icon } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { capitalize, colors } from './support/layout'

const meta = {
    title: 'Foundations/Badge',
    component: Badge,
    args: { children: 'Published', color: 'success' },
    argTypes: { color: { control: 'select', options: colors } },
    render: (args) => (
        <div className="story-row">
            <Badge {...args} />
        </div>
    ),
} satisfies Meta<typeof Badge>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Colors: Story = {
    render: () => (
        <div className="story-row">
            {colors.map((color) => (
                <Badge key={color} color={color}>
                    {capitalize(color)}
                </Badge>
            ))}
        </div>
    ),
}

/** Any Tailwind palette name works as a color, as well as the semantic ones. */
export const TailwindPalettes: Story = {
    render: () => (
        <div className="story-row">
            {[
                'indigo',
                'violet',
                'pink',
                'orange',
                'teal',
                'sky',
                'lime',
                'stone',
            ].map((color) => (
                <Badge key={color} color={color}>
                    {capitalize(color)}
                </Badge>
            ))}
        </div>
    ),
}

export const WithIcons: Story = {
    render: () => (
        <div className="story-row">
            <Badge color="success">
                <Icon
                    name="heroicon-check-circle"
                    size="sm"
                    className="fi-icon-before"
                />
                Paid
            </Badge>
            <Badge color="warning">
                <Icon
                    name="heroicon-clock"
                    size="sm"
                    className="fi-icon-before"
                />
                Pending
            </Badge>
            <Badge color="danger">
                Overdue
                <Icon
                    name="heroicon-exclamation-triangle"
                    size="sm"
                    className="fi-icon-after"
                />
            </Badge>
        </div>
    ),
}
