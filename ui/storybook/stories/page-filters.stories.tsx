import {
    type FormValue,
    type PageFiltersProps,
    type StatProps,
    TranslationProvider,
} from '@filament-hq/ui/react'
import type { Meta, StoryObj } from '@storybook/react-vite'

import arabic from '../../../laravel-rust/filament/src/lang/ar.json'
import { MethodsUrlContext } from '../node_modules/@filament-hq/ui/react/call-method'
import { PageContent } from '../node_modules/@filament-hq/ui/react/pages/page'
import { component, options, select, textInput } from './support/schema'
import {
    delay,
    methodsUrl,
    type MethodRequest,
    type Server,
} from './support/server'

type Filters = { region?: FormValue; minimum?: FormValue }

const defaults: Filters = { region: 'all', minimum: null }

const totals: Record<string, number> = { all: 1280, north: 740, south: 540 }

const stat = (label: string, value: string): StatProps => ({
    label,
    value,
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
})

function stats(filters: Filters) {
    const orders =
        totals[typeof filters.region === 'string' ? filters.region : 'all'] ?? 0
    const minimum = Number(filters.minimum ?? 0)
    return [
        component('stat', stat('Orders', orders.toLocaleString('en')), {
            key: 'orders::stat',
            pageState: ['pageFilters'],
        }),
        component(
            'stat',
            stat(
                'Large orders',
                Math.round(orders / (2 + minimum / 50)).toLocaleString('en'),
            ),
            { key: 'large-orders::stat', pageState: ['pageFilters'] },
        ),
    ]
}

const server: Server = async (request) => {
    const { method, component: key, arguments: args } = request
    const pageFilters =
        (request as MethodRequest & { pageFilters?: Filters }).pageFilters ??
        defaults
    await delay()
    if (key === 'filament:pageFilters') {
        if (method === 'reset') return { result: { filters: defaults } }
        return { result: { filters: args.filters as Filters } }
    }
    const render = (component: string) =>
        stats(pageFilters).find((node) => node.key === component) ?? null
    const components = args?.components as string[] | undefined
    return {
        result: components
            ? components.map((component) => ({
                  component,
                  status: 200,
                  result: render(component),
              }))
            : render(key),
    }
}

const filters = (props: Partial<PageFiltersProps> = {}): PageFiltersProps => ({
    schema: [
        select('region', 'Region', {
            options: options({
                all: 'All regions',
                north: 'North',
                south: 'South',
            }),
            selectablePlaceholder: false,
        }),
        textInput('minimum', 'Minimum order', {
            type: 'integer',
            suffix: ' USD',
        }),
    ],
    applied: defaults,
    columns: { md: 2, xl: 3, '2xl': 4 },
    ...props,
})

function Dashboard({
    pageFilters,
    direction,
}: {
    pageFilters: PageFiltersProps
    direction: 'ltr' | 'rtl'
}) {
    return (
        <TranslationProvider
            locale={direction === 'rtl' ? 'ar' : 'en'}
            direction={direction}
            translations={direction === 'rtl' ? arabic : {}}
        >
            <MethodsUrlContext.Provider value={methodsUrl}>
                <div className="fi-page story-wide">
                    <PageContent
                        page={{
                            methodsUrl,
                            title: 'Dashboard',
                            heading: 'Dashboard',
                            filters: pageFilters,
                            schema: stats(defaults),
                            schemaLayout: { columns: { md: 2 } },
                        }}
                    />
                </div>
            </MethodsUrlContext.Provider>
        </TranslationProvider>
    )
}

const meta = {
    title: 'Layout/Page filters',
    parameters: { server },
    render: (_, { globals }) => (
        <Dashboard pageFilters={filters()} direction={globals.direction} />
    ),
} satisfies Meta

export default meta
type Story = StoryObj<typeof meta>

export const AboveContent: Story = {}

export const Deferred: Story = {
    render: (_, { globals }) => (
        <Dashboard
            pageFilters={filters({ deferred: true })}
            direction={globals.direction}
        />
    ),
}

export const InADialog: Story = {
    render: (_, { globals }) => (
        <Dashboard
            direction={globals.direction}
            pageFilters={filters({
                layout: 'modal',
                columns: { lg: 1 },
                triggerAction: {
                    props: {
                        label: 'Filter',
                        icon: 'panels::pages.dashboard.actions.filter',
                        color: 'gray',
                        trigger: 'button',
                    },
                    modal: {
                        props: {
                            heading: 'Filter',
                            description: null,
                            submitActionLabel: 'Apply',
                            cancelActionLabel: 'Cancel',
                            slideOver: true,
                            width: 'md',
                        },
                    },
                },
            })}
        />
    ),
}

export const InADropdown: Story = {
    render: (_, { globals }) => (
        <Dashboard
            direction={globals.direction}
            pageFilters={filters({
                layout: 'dropdown',
                columns: { lg: 1 },
                triggerAction: {
                    props: {
                        label: 'Filter',
                        icon: 'panels::pages.dashboard.actions.filter',
                        color: 'gray',
                        trigger: 'button',
                    },
                },
            })}
        />
    ),
}
