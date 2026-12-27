import type { ChartDataProps } from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import {
    button,
    component,
    emptyState,
    SchemaStory,
    slot,
} from './support/schema'
import { delay, type Server } from './support/server'

const types = [
    'line',
    'bar',
    'pie',
    'doughnut',
    'scatter',
    'bubble',
    'radar',
    'polarArea',
] as const

const plot: ChartDataProps = {
    chartType: 'line',
    color: 'primary',
    maxHeight: '18rem',
    options: { tension: 0.32 },
    chartAssistiveContent: null,
    data: {
        labels: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun'],
        datasets: [
            { label: 'Online', data: [16, 29, 23, 42, 39, 56], fill: true },
            {
                label: 'In store',
                data: [12, 14, 18, 16, 24, 28],
                backgroundColor: '#0d9488',
                borderColor: '#0d9488',
                pointBackgroundColor: '#0d9488',
            },
        ],
    },
}

const meta = {
    title: 'Layout/Chart',
    args: plot,
    argTypes: { chartType: { control: 'select', options: types } },
    render: (props) => (
        <SchemaStory
            wide
            schema={[
                component(
                    'chart',
                    {
                        heading: 'Orders',
                        description: 'Monthly orders by sales channel',
                        collapsible: true,
                    },
                    {
                        schema: [component('chart-plot', props)],
                    },
                ),
            ]}
        />
    ),
} satisfies Meta<ChartDataProps>
export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const LazyLoading: Story = {
    parameters: {
        server: (async ({ component: key }) => {
            await delay(2000)
            return { result: component('chart-plot', plot, { key }) }
        }) satisfies Server,
    },
    render: () => (
        <SchemaStory
            wide
            schema={[
                component(
                    'chart',
                    {
                        heading: 'Orders',
                        description: 'Monthly orders by sales channel',
                        collapsible: true,
                    },
                    {
                        key: 'orders::chart',
                        schema: [
                            component('chart-plot', plot, {
                                key: 'orders::chart.plot',
                                lazyLoaded: { target: 'component' },
                            }),
                        ],
                    },
                ),
            ]}
        />
    ),
}

export const FailedLoad: Story = {
    render: LazyLoading.render,
}

export const Types: Story = {
    render: () => (
        <SchemaStory
            wide
            layout={{ columns: { md: 2 } }}
            schema={types.map((chartType) => {
                const points = chartType === 'scatter' || chartType === 'bubble'
                const slices = ['pie', 'doughnut', 'polarArea'].includes(
                    chartType,
                )
                const data = points
                    ? [
                          { x: 2, y: 15, r: 8 },
                          { x: 6, y: 25, r: 14 },
                          { x: 4, y: 17, r: 12 },
                      ]
                    : [15, 25, 17]
                return component(
                    'chart',
                    {
                        heading:
                            chartType === 'polarArea'
                                ? 'Polar area'
                                : chartType[0].toUpperCase() +
                                  chartType.slice(1),
                        description: null,
                        collapsible: false,
                    },
                    {
                        schema: [
                            component('chart-plot', {
                                ...plot,
                                chartType,
                                ...(points && {
                                    options: {
                                        scales: {
                                            x: { grace: '10%' },
                                            y: { grace: '10%' },
                                        },
                                    },
                                }),
                                ...(chartType === 'radar' && {
                                    options: {
                                        scales: {
                                            r: {
                                                beginAtZero: true,
                                                ticks: { stepSize: 10 },
                                            },
                                        },
                                    },
                                }),
                                data: {
                                    labels: ['Jan', 'Feb', 'Mar'],
                                    datasets: [
                                        {
                                            label: 'Orders',
                                            data,
                                            ...(chartType === 'scatter' && {
                                                pointRadius: 5,
                                            }),
                                            ...(slices && {
                                                backgroundColor: [
                                                    '#0d9488',
                                                    '#6366f1',
                                                    '#f59e0b',
                                                ],
                                            }),
                                        },
                                    ],
                                },
                            }),
                        ],
                    },
                )
            })}
        />
    ),
}

export const Empty: Story = {
    render: () => (
        <SchemaStory
            schema={[
                component(
                    'chart',
                    { heading: 'Orders', description: null, collapsible: true },
                    {
                        schema: [
                            slot('emptyState', [
                                emptyState(
                                    'No orders yet',
                                    {
                                        icon: 'heroicon-shopping-bag',
                                        description:
                                            'Import orders to see how sales change over time.',
                                        contained: false,
                                    },
                                    [button('Import orders')],
                                ),
                            ]),
                            component('chart-plot', {
                                emptyStateHeading: 'No data to display',
                            }),
                        ],
                    },
                ),
            ]}
        />
    ),
}
