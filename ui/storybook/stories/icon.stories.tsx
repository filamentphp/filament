import { Icon } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { Row, Rows } from './support/layout'

const examples = [
    'home',
    'users',
    'cog-6-tooth',
    'document-text',
    'folder',
    'chart-bar',
    'bell',
    'magnifying-glass',
    'pencil-square',
    'trash',
    'arrow-down-tray',
    'check-circle',
    'exclamation-triangle',
    'information-circle',
]

const meta = {
    title: 'Foundations/Icon',
    component: Icon,
    args: { name: 'heroicon-sparkles', size: 'md' },
    argTypes: {
        size: { control: 'inline-radio', options: ['sm', 'md', 'lg'] },
    },
    render: (args) => (
        <div className="story-row">
            <Icon {...args} />
        </div>
    ),
} satisfies Meta<typeof Icon>

export default meta
type Story = StoryObj<typeof meta>

/** Heroicons by name, such as `heroicon-sparkles`, or with a variant: `heroicon-o-`, `-s-`, `-m-` or `-c-`. */
export const Playground: Story = {}

/** Without a variant, `sm` draws micro, `md` mini and `lg` solid icons. */
export const Sizes: Story = {
    render: () => (
        <Rows>
            {(['sm', 'md', 'lg'] as const).map((size) => (
                <Row key={size} label={size}>
                    {examples.map((name) => (
                        <Icon
                            key={name}
                            name={`heroicon-${name}`}
                            size={size}
                        />
                    ))}
                </Row>
            ))}
        </Rows>
    ),
}

export const Variants: Story = {
    render: () => (
        <Rows>
            {[
                ['o', 'Outline'],
                ['s', 'Solid'],
                ['m', 'Mini'],
                ['c', 'Micro'],
            ].map(([variant, label]) => (
                <Row key={variant} label={label}>
                    {examples.map((name) => (
                        <Icon
                            key={name}
                            name={`heroicon-${variant}-${name}`}
                            size="lg"
                        />
                    ))}
                </Row>
            ))}
        </Rows>
    ),
}
