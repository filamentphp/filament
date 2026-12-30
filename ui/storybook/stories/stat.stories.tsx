import type { StatProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import { component, SchemaStory, section } from './support/schema'
import { delay, type Server } from './support/server'

const stat = (props: Partial<StatProps>): StatProps => ({
    label: 'Revenue',
    value: '$192,140.00',
    prefix: null,
    suffix: null,
    placeholder: 'No data',
    description: null,
    descriptionIcon: null,
    descriptionIconPosition: 'after',
    descriptionColor: null,
    chart: null,
    chartColor: null,
    url: null,
    openUrlInNewTab: false,
    ...props,
})

const overview = [
    stat({
        description: '32k increase',
        descriptionIcon: 'heroicon-m-arrow-trending-up',
        descriptionColor: 'success',
        chartColor: 'success',
        chart: { values: [7, 2, 10, 3, 15, 4, 17], labels: null },
    }),
    stat({
        label: 'Bounce rate',
        value: '21',
        suffix: '%',
        description: '7% increase',
        descriptionIcon: 'heroicon-m-arrow-trending-down',
        descriptionIconPosition: 'before',
        descriptionColor: 'danger',
        chartColor: 'danger',
        chart: { values: [17, 16, 14, 15, 14, 13, 12], labels: null },
    }),
    stat({
        label: 'Refunds',
        value: '0',
        suffix: ' orders',
        description: 'No overall change',
        chart: { values: [0, 1, 0, 0], labels: null },
        url: '#refunds',
    }),
    stat({
        label: 'Average time on page',
        icon: 'heroicon-o-clock',
        value: null,
    }),
]

const meta = {
    title: 'Layout/Stat',
    args: overview[0],
    render: (props) => <SchemaStory schema={[component('stat', props)]} />,
} satisfies Meta<StatProps>
export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const Overview: Story = {
    render: () => (
        <SchemaStory
            wide
            schema={[
                section(
                    {
                        heading: 'Analytics',
                        description: 'An overview of this month.',
                        contained: false,
                    },
                    overview.map((props) => component('stat', props)),
                    {
                        gridContainer: true,
                        schemaLayout: { columns: { '@md': 2 } },
                    },
                ),
            ]}
        />
    ),
}

export const LazyLoading: Story = {
    parameters: {
        server: (async ({ component: key }) => {
            await delay(2000)
            return { result: component('stat', overview[0], { key }) }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            schema={[
                component('stat', overview[0], {
                    key: 'revenue::stat',
                    lazyLoaded: { target: 'component' },
                }),
            ]}
        />
    ),
}
