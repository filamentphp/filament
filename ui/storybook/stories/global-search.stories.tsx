import { GlobalSearch, type GlobalSearchGroup } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { methodsUrl, type Server } from './support/server'

const meta = {
    title: 'Overlays/Global search',
    component: GlobalSearch,
    args: { methodsUrl, keyBindings: ['command+k', 'ctrl+k'], debounce: 250 },
} satisfies Meta<typeof GlobalSearch>

export default meta

const groups: GlobalSearchGroup[] = [
    {
        resource: 'customers',
        label: 'Customers',
        results: [
            {
                title: 'Avery Patel',
                url: '/customers/1',
                details: [{ label: 'Email', value: 'avery@example.com' }],
            },
        ],
    },
    {
        resource: 'orders',
        label: 'Orders',
        results: [
            {
                title: 'Order #1432',
                url: '/orders/1432',
                details: [
                    { label: 'Customer', value: 'Avery Patel' },
                    { label: 'Status', value: 'Paid' },
                ],
            },
            {
                title: 'Order #1367',
                url: '/orders/1367',
                details: [
                    { label: 'Customer', value: 'Avery Patel' },
                    { label: 'Status', value: 'Shipped' },
                ],
            },
        ],
    },
]

export const Results: StoryObj<typeof meta> = {
    parameters: {
        server: (({ arguments: { search } }) => ({
            result: 'avery@example.com'.includes(String(search).toLowerCase())
                ? groups
                : [],
        })) satisfies Server,
    },
    play: async ({ canvas, userEvent }) => {
        await userEvent.type(canvas.getByRole('combobox'), 'avery@example.com')
    },
}
