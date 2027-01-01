import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton, surfaceContent } from './fixtures/repeater.mjs'
import {
    checkAccessibility,
    refreshResponse,
    schemaPage,
} from './schema-page.mjs'

const chart = (heading, plot, ...slots) => ({
    type: 'chart',
    props: { heading, description: 'By month', collapsible: true },
    schema: [...slots, plot],
})
const plot = (chartType, values, props = {}) => ({
    type: 'chart-plot',
    key: `${chartType}.plot`,
    props: {
        chartType,
        color: 'primary',
        maxHeight: '220px',
        options: null,
        chartAssistiveContent: null,
        data: {
            labels: ['Jan', 'Feb'],
            datasets: [{ label: 'Sales', data: values }],
        },
        ...props,
    },
})

test('all eight chart types draw and expose values without relying on the canvas', async (context) => {
    const types = [
        'line',
        'bar',
        'pie',
        'doughnut',
        'scatter',
        'bubble',
        'radar',
        'polarArea',
    ]
    const page = await schemaPage(
        context,
        types.map((type) =>
            chart(
                type,
                plot(
                    type,
                    type === 'scatter' || type === 'bubble'
                        ? [
                              { x: 1, y: 0, r: 6 },
                              { x: 3, y: 8, r: 4 },
                          ]
                        : [0, 17],
                ),
            ),
        ),
    )
    await expect(page.getByRole('img', { name: /By month/ })).toHaveCount(8)
    await expect(page.getByText('Sales: Jan: 0; Feb: 17')).toHaveCount(6)
    await expect(
        page.getByText('Sales: Jan: x: 1, y: 0, r: 6; Feb: x: 3, y: 8, r: 4'),
    ).toHaveCount(2)
    expect(
        await page.locator('canvas').evaluateAll((canvases) =>
            canvases.every(
                (canvas) =>
                    canvas.height <= 220 &&
                    canvas
                        .getContext('2d')
                        .getImageData(0, 0, canvas.width, canvas.height)
                        .data.some((channel) => channel > 0),
            ),
        ),
    ).toBe(true)
    await checkAccessibility(page)
})

test('chart alternatives keep accessible table headers without adding controls', async (context) => {
    const page = await schemaPage(context, [
        chart(
            'Orders',
            plot('bar', [3, 4], {
                chartAssistiveContent: {
                    plain: 'Sales by month',
                    html: '<table><caption>Sales by month</caption><thead><tr><th scope="colgroup" colspan="2">Winter</th></tr></thead><tbody><tr><td>3</td><td><a href="/orders">4</a></td></tr></tbody></table>',
                },
            }),
        ),
    ])
    const table = page.getByRole('table', { name: 'Sales by month' })
    await expect(table.locator('th')).toHaveAttribute('scope', 'colgroup')
    await expect(table.locator('th')).toHaveAttribute('colspan', '2')
    await expect(table.locator('a')).toHaveCount(0)
})

test('RTL charts share translated series names between the legend and accessible values', async (context) => {
    const paid = { label: 'Paid', data: [3] }
    const unnamed = { data: [0, null] }
    const orders = (datasets) => plot('line', [], { data: { datasets } })
    let result = { ...orders([paid, unnamed]), pollingInterval: 250 }
    const page = await schemaPage(
        context,
        [chart('Orders', result)],
        (request) => refreshResponse(request, () => result),
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-widgets::chart.series': 'مجموعة :number',
                        'filament-widgets::chart.no_value': 'لا توجد قيمة',
                    },
                }
                window.chartPlugin = {
                    id: 'readLegend',
                    afterDraw(chart) {
                        window.legend = chart.legend
                    },
                }
            }),
    )
    await expect(page.getByRole('img')).toBeVisible()
    await expect(page.getByText('مجموعة 2: 0; لا توجد قيمة')).toHaveCount(1)
    const items = await page.evaluate(() =>
        window.legend.legendItems.map((item, index) => ({
            label: item.text,
            left: window.legend.legendHitBoxes[index].left,
        })),
    )
    expect(items.map((item) => item.label)).toEqual(['Paid', 'مجموعة 2'])
    expect(items[0].left).toBeGreaterThan(items[1].left)
    await page.evaluate(() => window.legend.chart.hide(1))
    result = orders([unnamed, paid])
    await expect(page.getByText('مجموعة 1: 0; لا توجد قيمة')).toHaveCount(1)
    await expect
        .poll(() =>
            page.evaluate(() =>
                window.legend.legendItems.map((item) => [
                    item.text,
                    item.hidden,
                ]),
            ),
        )
        .toEqual([
            ['مجموعة 1', true],
            ['Paid', false],
        ])
})

test('line charts highlight the nearest reading without hiding isolated values', async (context) => {
    const page = await schemaPage(
        context,
        [
            chart('Sales', plot('line', [0, 17])),
            chart('Returns', {
                ...plot('line', [4, null]),
                key: 'returns.plot',
            }),
            chart('Traffic', {
                ...plot('line', [10, 0, 100], {
                    options: { scales: { y: { type: 'logarithmic' } } },
                }),
                key: 'traffic.plot',
            }),
            chart('Visits', {
                ...plot('line', [4, 9], { options: { spanGaps: 0 } }),
                key: 'visits.plot',
            }),
        ],
        undefined,
        (page) =>
            page.addInitScript(() => {
                window.chartPlugin = {
                    id: 'readings',
                    afterInit(chart) {
                        chart.canvas.plot = chart
                    },
                }
            }),
    )
    await expect(page.getByRole('img')).toHaveCount(4)
    const sales = page.getByRole('img', { name: /Sales/ }).locator('canvas')
    const firstRadius = (canvas) =>
        canvas.plot.getDatasetMeta(0).data[0].options.radius
    expect(await sales.evaluate(firstRadius)).toBe(0)
    for (const name of ['Returns', 'Traffic', 'Visits']) {
        const canvas = page.getByRole('img', { name }).locator('canvas')
        expect(await canvas.evaluate(firstRadius), name).toBeGreaterThan(0)
    }
    await sales.hover({ position: { x: 80, y: 45 } })
    await expect.poll(() => sales.evaluate(firstRadius)).toBeGreaterThan(0)
})

test('a lazy chart keeps the legend selection through polling and releases the plot when empty', async (context) => {
    const initial = plot('line', [2, 5])
    let result = { ...initial, pollingInterval: 200 }
    const page = await schemaPage(
        context,
        [
            chart(
                'Orders',
                {
                    type: 'chart-plot',
                    key: initial.key,
                    props: {},
                    lazyLoaded: { target: 'component' },
                },
                {
                    type: 'slot',
                    props: { slot: 'emptyState' },
                    schema: [
                        { type: 'plain', props: { content: 'Import orders' } },
                    ],
                },
            ),
        ],
        () => ({ result }),
        (page) =>
            page.addInitScript(() => {
                window.chartPlugin = {
                    id: 'sales',
                    afterDraw(chart) {
                        window.orders = chart
                    },
                    afterDestroy() {
                        window.released = true
                    },
                }
            }),
    )
    const image = page.getByRole('img', { name: 'Orders. By month' })
    await expect(image).toBeVisible()
    await expect(page.getByText('Import orders')).toHaveCount(0)
    const { x, y } = await page.evaluate(() => {
        window.original = window.orders
        const box = window.orders.legend.legendHitBoxes[0]
        return { x: box.left + 5, y: box.top + 5 }
    })
    await image.locator('canvas').click({ position: { x, y } })
    result = {
        ...plot('line', [3, 9], {
            chartAssistiveContent: 'Sales tripled to 9',
            options: { pointRadius: 3 },
        }),
        pollingInterval: 200,
    }
    await expect(page.getByText('Sales tripled to 9')).toHaveCount(1)
    await page.waitForFunction(
        () => window.orders.data.datasets[0].data[1] === 9,
    )
    expect(
        await page.evaluate(() => [
            window.orders === window.original,
            window.orders.isDatasetVisible(0),
            window.orders.getDatasetMeta(0).data[0].options.radius,
        ]),
    ).toEqual([true, false, 3])
    result = {
        type: 'chart-plot',
        key: initial.key,
        props: { emptyStateHeading: 'No data to display' },
    }
    await expect(page.getByText('Import orders')).toBeVisible()
    await expect(image).toHaveCount(0)
    expect(await page.evaluate(() => window.released)).toBe(true)
})

test('a refreshed plot parses the new metric immediately and keeps hidden slices with their labels', async (context) => {
    const sales = (metric) =>
        plot('line', [{ x: 'Jan', gross: 19, net: 11 }], {
            options: {
                parsing: { yAxisKey: metric },
                elements: { point: { radius: 0 } },
            },
        })
    const orders = (labels) =>
        plot('pie', [], {
            data: { labels, datasets: [{ data: labels.map(() => 2) }] },
        })
    const page = await schemaPage(
        context,
        [
            chart('Sales', { ...sales('gross'), pollingInterval: 500 }),
            {
                type: 'chart',
                props: {
                    heading: '   ',
                    description: null,
                    collapsible: false,
                },
                schema: [
                    { ...orders(['Paid', 'Pending']), pollingInterval: 500 },
                ],
            },
        ],
        (request) =>
            refreshResponse(request, (component) =>
                component === 'line.plot'
                    ? sales('net')
                    : orders(['Pending', 'Paid']),
            ),
        (page) =>
            page.addInitScript(() => {
                window.chartPlugin = {
                    id: 'reports',
                    afterInit(chart) {
                        if (chart.config.type === 'pie')
                            chart.toggleDataVisibility(0)
                    },
                    afterDraw(chart) {
                        if (chart.config.type === 'pie') {
                            window.labels = chart.legend.legendItems.map(
                                ({ text, hidden }) => [text, hidden],
                            )
                        } else {
                            const { controller, data } = chart.getDatasetMeta(0)
                            window.sales = [
                                controller.getParsed(0).y,
                                data[0].options.radius,
                            ]
                        }
                    },
                }
            }),
    )
    await expect(page.getByText('Series 1: Pending: 2; Paid: 2')).toHaveCount(1)
    await expect(page.getByRole('img')).toHaveCount(1)
    await expect.poll(() => page.evaluate(() => window.sales)).toEqual([11, 0])
    await expect
        .poll(() => page.evaluate(() => window.labels))
        .toEqual([
            ['Pending', false],
            ['Paid', true],
        ])
})

test('a chart that fills while an empty-state action is open keeps its draft', async (context) => {
    const empty = {
        type: 'chart-plot',
        key: 'line.plot',
        props: { emptyStateHeading: 'No orders' },
        pollingInterval: 250,
    }
    let result = empty
    const page = await schemaPage(
        context,
        [
            chart('Orders', empty, {
                type: 'slot',
                props: { slot: 'emptyState' },
                schema: [
                    {
                        type: 'empty-state',
                        props: { heading: 'No orders', description: null },
                        schema: [
                            {
                                type: 'slot',
                                props: { slot: 'footer' },
                                schema: [
                                    modalButton(
                                        'orders.emptyState.footer.import',
                                        { label: 'Import orders' },
                                    ),
                                ],
                            },
                        ],
                    },
                ],
            }),
        ],
        ({ method }) => ({
            result:
                method === 'prepareSurface'
                    ? surfaceContent({ source: '' }, [
                          {
                              type: 'text-input',
                              key: 'editor.source',
                              props: {
                                  name: 'source',
                                  label: 'Source',
                                  type: 'text',
                              },
                          },
                      ])
                    : result,
        }),
    )
    await page.getByRole('button', { name: 'Import orders' }).click()
    const source = page.getByRole('dialog').getByLabel('Source')
    await source.fill('Warehouse')
    result = plot('line', [4, 6])
    await expect(page.locator('canvas')).toHaveCount(1)
    await expect(source).toHaveValue('Warehouse')
})

test('retrying a failed chart refresh keeps the last plot and the applied period', async (context) => {
    const key = 'filters.orders.plot'
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'filters',
                props: {
                    state: { period: 'year' },
                    submitActionLabel: 'Apply',
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'filters.period',
                        props: {
                            name: 'period',
                            label: 'Period',
                            type: 'text',
                        },
                    },
                    chart('Orders', {
                        ...plot('line', [2, 4]),
                        key,
                        pollingInterval: 1000,
                    }),
                ],
            },
        ],
        () => ({ result: { ...plot('line', [5, 13]), key } }),
    )
    let retry = false
    await page.route('http://filament.test/', (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        requests.push(route.request().postDataJSON().state.period)
        return retry
            ? route.fallback()
            : route.fulfill({ status: 503, body: 'Unavailable' })
    })
    await expect(
        page.getByText('This content may be out of date.'),
    ).toBeVisible()
    await expect(page.getByText('Sales: Jan: 2; Feb: 4')).toHaveCount(1)
    await expect(page.getByText('No data to display')).toHaveCount(0)
    retry = true
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(page.getByText('Sales: Jan: 5; Feb: 13')).toHaveCount(1)
    await expect(page.getByLabel('Period')).toHaveValue('year')
    expect(requests.length).toBeGreaterThanOrEqual(2)
    expect(new Set(requests)).toEqual(new Set(['year']))
})

test('chart filters apply only the newest choice and keep the plot when Cancel discards a draft', async (context) => {
    const chartKey = 'orders::chart'
    const plotKey = `${chartKey}.plot`
    const filteredPlot = ({
        filter = 'week',
        filters = { limit: 3 },
    } = {}) => ({
        ...plot('bar', [Number(filters.limit)], {
            data: {
                labels: ['Jan'],
                datasets: [
                    {
                        label: `${filter}:${filters.limit}`,
                        data: [Number(filters.limit)],
                    },
                ],
            },
        }),
        key: plotKey,
        pageState: [`chartFilters.${chartKey}`],
    })
    const requests = []
    let finishApply
    const page = await schemaPage(context, [
        {
            type: 'chart',
            key: chartKey,
            props: {
                heading: 'Orders',
                description: null,
                collapsible: false,
                filter: {
                    options: [
                        { value: 'week', label: 'Last week' },
                        { value: 'month', label: 'Last month' },
                        { value: 'year', label: 'Last year' },
                    ],
                    value: 'week',
                },
                filtersForm: {
                    schema: [
                        {
                            type: 'text-input',
                            key: 'filters.limit',
                            props: {
                                name: 'limit',
                                label: 'Limit',
                                type: 'integer',
                            },
                        },
                    ],
                    applied: { limit: 3 },
                    deferred: true,
                    triggerAction: {
                        props: {
                            label: 'Filter',
                            icon: 'widgets::chart-widget.filter',
                            color: 'gray',
                            trigger: 'iconButton',
                        },
                    },
                },
            },
            schema: [filteredPlot()],
        },
    ])
    await page.route('http://filament.test/', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback()
        const request = route.request().postDataJSON()
        requests.push(request)
        if (request.method === 'filament:refresh')
            return route.fulfill({
                json: { result: filteredPlot(request.chartFilters[chartKey]) },
            })
        const { filter, filters } = request.arguments
        if (filter === 'month')
            await new Promise((resolve) => setTimeout(resolve, 1000))
        if (filter === 'year')
            return route.fulfill({
                status: 500,
                json: { message: 'Unavailable' },
            })
        if (filters && Number(filters.limit) < 1)
            return route.fulfill({
                status: 422,
                json: {
                    message: 'The limit field must be at least 1.',
                    errors: {
                        'filters.limit': [
                            'The limit field must be at least 1.',
                        ],
                    },
                },
            })
        if (filters && Number(filters.limit) === 7)
            await new Promise((resolve) => {
                finishApply = resolve
            })
        return route
            .fulfill({ json: { result: { filters: filters ?? { limit: 3 } } } })
            .catch(() => undefined)
    })
    const choice = page.getByRole('combobox', { name: 'Filter chart data' })
    const choose = (label) => choice.selectOption({ label })

    await choose('Last month')
    await choose('Last week')
    await page.waitForTimeout(1500)
    await expect(choice).toHaveValue('week')
    await expect(page.getByText('week:3: Jan: 3')).toHaveCount(1)
    expect(
        requests.filter((request) => request.method === 'filament:refresh'),
    ).toEqual([])

    await choose('Last month')
    await choose('Last year')
    await expect(choice).toHaveValue('week')
    await expect(page.getByText('week:3: Jan: 3')).toHaveCount(1)

    const trigger = page.getByRole('button', { name: 'Filter' })
    const limit = page.getByRole('textbox', { name: 'Limit' })
    await trigger.click()
    await limit.fill('5')
    await page.keyboard.press('Escape')
    await trigger.click()
    await expect(limit).toHaveValue('3')
    expect(requests.map((request) => request.method)).not.toContain(
        'filament:refresh',
    )

    await limit.fill('0')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(
        page.getByText('The limit field must be at least 1.'),
    ).toBeVisible()
    await expect(page.getByText('week:3: Jan: 3')).toHaveCount(1)

    await limit.fill('7')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByRole('button', { name: 'Apply' })).toBeDisabled()
    await page.keyboard.press('Escape')
    await expect(limit).toBeVisible()
    await page.getByText('Orders', { exact: true }).click()
    await expect(limit).toBeVisible()
    finishApply()
    await expect(page.getByText('week:7: Jan: 7')).toHaveCount(1)
    await expect(limit).toBeHidden()
    expect(requests.at(-1)).toMatchObject({
        component: plotKey,
        method: 'filament:refresh',
        chartFilters: { [chartKey]: { filter: 'week', filters: { limit: 7 } } },
    })
    await checkAccessibility(page)
})
