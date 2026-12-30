import { test } from 'node:test'
import { expect } from 'playwright/test'

import {
    checkAccessibility,
    refreshResponse,
    schemaPage,
} from './schema-page.mjs'

const stat = (key, props = {}, extra = {}) => ({
    type: 'stat',
    key,
    props: {
        label: 'Orders',
        value: '0',
        prefix: null,
        suffix: ' orders',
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
    },
    ...extra,
})

const trendColors = (page) =>
    page.locator('.fi-wi-stats-overview-stat canvas').evaluate((canvas) => {
        const pixels = canvas
            .getContext('2d')
            .getImageData(0, 0, canvas.width, canvas.height).data
        let green = false
        let red = false
        for (let index = 0; index < pixels.length; index += 4) {
            const [r, g, b, alpha] = pixels.slice(index, index + 4)
            if (alpha < 100) continue
            green ||= g > r * 1.4 && g > b * 1.2
            red ||= r > g * 1.4 && r > b * 1.2
        }
        return { green, red }
    })

test('stats show zero with its unit, a placeholder for no data and trends without the chart', async (context) => {
    const page = await schemaPage(context, [
        stat('orders::stat', {
            description: 'Up overall',
            chart: { values: [3, null, 7], labels: ['Jan', 'Feb', 'Mar'] },
            url: '/orders',
        }),
        stat('refunds::stat', { label: 'Refunds', value: null }),
        stat('revenue::stat', {
            label: 'Revenue',
            value: '1234.50',
            numberLocale: 'de',
            currency: 'EUR',
            suffix: null,
        }),
    ])
    const orders = page.locator('.fi-wi-stats-overview-stat').first()
    await expect(orders.locator('.fi-wi-stats-overview-stat-value')).toHaveText(
        '0 orders',
    )
    await expect(orders.getByText('Up overall')).toBeVisible()
    await expect(
        orders.getByText('Trend: Jan: 3, Feb: No value, Mar: 7'),
    ).toBeAttached()
    await expect(orders.getByRole('link', { name: 'Orders' })).toHaveAttribute(
        'href',
        '/orders',
    )
    await expect(orders.locator('canvas')).toBeVisible()
    await expect(
        page.locator('.fi-wi-stats-overview-stat-placeholder'),
    ).toHaveText('No data')
    await expect(
        page.locator('.fi-wi-stats-overview-stat-value').last(),
    ).toHaveText('1.234,50 €')
    await checkAccessibility(page)
})

test('a refreshed stat repaints its trend when only the color changes', async (context) => {
    let result = stat(
        'orders::stat',
        { chart: { values: [2, 8, 5], labels: null }, chartColor: 'success' },
        { pollingInterval: 250 },
    )
    const page = await schemaPage(context, [result], (request) =>
        refreshResponse(request, () => result),
    )
    await expect
        .poll(() => trendColors(page))
        .toEqual({
            green: true,
            red: false,
        })
    result = { ...result, props: { ...result.props, chartColor: 'danger' } }
    await expect
        .poll(() => trendColors(page))
        .toEqual({
            green: false,
            red: true,
        })
    result = { ...result, props: { ...result.props, chartColor: 'success' } }
    await expect
        .poll(() => trendColors(page))
        .toEqual({
            green: true,
            red: false,
        })
})

test('RTL stats translate the trend values they describe', async (context) => {
    const page = await schemaPage(
        context,
        [stat('orders::stat', { chart: { values: [3, null], labels: null } })],
        undefined,
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-widgets::chart.no_value': 'لا توجد قيمة',
                        'filament-widgets::stats-overview.stat.trend.values':
                            'الاتجاه: :values',
                    },
                }
            }),
    )
    await expect(
        page.getByText(/^الاتجاه: 3\S* و?لا توجد قيمة$/),
    ).toBeAttached()
})
