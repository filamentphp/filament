import { Button, Icon } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { capitalize, colors, Row, Rows } from './support/layout'

const sizes = ['xs', 'sm', 'md', 'lg', 'xl'] as const
const variants = ['solid', 'outlined', 'badge'] as const

const meta = {
    title: 'Foundations/Button',
    component: Button,
    args: {
        children: 'Save changes',
        color: 'primary',
        variant: 'solid',
        size: 'md',
        disabled: false,
    },
    argTypes: {
        color: { control: 'select', options: colors },
        variant: { control: 'inline-radio', options: variants },
        size: { control: 'inline-radio', options: sizes },
    },
    render: (args) => (
        <div className="story-row">
            <Button {...args} />
        </div>
    ),
} satisfies Meta<typeof Button>

export default meta
type Story = StoryObj<typeof meta>

/** The React primitive that schema buttons and actions render. Change its props in Controls. */
export const Playground: Story = {}

export const Variants: Story = {
    render: (args) => (
        <Rows>
            {variants.map((variant) => (
                <Row key={variant} label={variant}>
                    {colors.map((color) => (
                        <Button
                            key={color}
                            {...args}
                            variant={variant}
                            color={color}
                        >
                            {capitalize(color)}
                        </Button>
                    ))}
                </Row>
            ))}
        </Rows>
    ),
}

export const Sizes: Story = {
    render: (args) => (
        <Rows>
            {variants.map((variant) => (
                <Row key={variant} label={variant}>
                    {sizes.map((size) => (
                        <Button
                            key={size}
                            {...args}
                            variant={variant}
                            size={size}
                        >
                            Size {size}
                        </Button>
                    ))}
                </Row>
            ))}
        </Rows>
    ),
}

export const WithIcons: Story = {
    render: (args) => (
        <div className="story-row">
            <Button {...args}>
                <Icon
                    name="heroicon-plus"
                    size="sm"
                    className="fi-icon-before"
                />
                New project
            </Button>
            <Button {...args} color="gray">
                Export
                <Icon
                    name="heroicon-arrow-down-tray"
                    size="sm"
                    className="fi-icon-after"
                />
            </Button>
            <Button {...args} variant="outlined" color="danger">
                <Icon
                    name="heroicon-trash"
                    size="sm"
                    className="fi-icon-before"
                />
                Delete
            </Button>
            <Button
                {...args}
                color="gray"
                aria-label="Settings"
                className="fi-btn-icon-only"
            >
                <Icon name="heroicon-cog-6-tooth" />
            </Button>
        </div>
    ),
}

export const Disabled: Story = {
    render: (args) => (
        <div className="story-row">
            {variants.map((variant) => (
                <Button key={variant} {...args} variant={variant} disabled>
                    Disabled {variant}
                </Button>
            ))}
        </div>
    ),
}

export const LongLabel: Story = {
    args: {
        children:
            'Publish this revision and notify every workspace member by email',
    },
    render: (args) => (
        <div style={{ maxWidth: '18rem' }}>
            <Button {...args} />
        </div>
    ),
}
