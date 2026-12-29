import type { IconEntryProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, iconEntryProps, SchemaStory } from './support/schema'

const meta = {
    title: 'Infolists/Icon entry',
    args: iconEntryProps('Paid', true, { boolean: true }),
    argTypes: {
        size: {
            control: 'inline-radio',
            options: ['xs', 'sm', 'md', 'lg', 'xl', '2xl'],
        },
    },
    render: (props) => (
        <SchemaStory schema={[component('icon-entry', props)]} />
    ),
} satisfies Meta<IconEntryProps>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const OrderStatus: Story = {
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'icon-entry',
                    iconEntryProps('Paid', true, { boolean: true }),
                ),
                component(
                    'icon-entry',
                    iconEntryProps('Shipped', false, { boolean: true }),
                ),
                component(
                    'icon-entry',
                    iconEntryProps('Delivered', null, {
                        placeholder: 'Not checked',
                    }),
                ),
                component(
                    'icon-entry',
                    iconEntryProps('Carrier', 'Express', {
                        icon: 'heroicon-truck',
                        color: 'info',
                        size: 'xl',
                        tooltip: 'Express delivery',
                        url: '/orders',
                    }),
                ),
                component(
                    'icon-entry',
                    iconEntryProps('Checks', null, {
                        items: [true, false, true].map((state) => ({
                            state,
                            boolean: true,
                            trueIcon: 'heroicon-check-badge',
                            falseIcon: 'heroicon-clock',
                            falseColor: 'warning',
                            tooltip: state ? 'Passed' : 'Pending',
                            url: null,
                        })),
                    }),
                ),
            ]}
        />
    ),
}
