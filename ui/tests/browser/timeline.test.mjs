import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const entry = (id, text, day = '02') => ({
    id,
    occurredAt: `2026-01-${day}T00:00:00.000000Z`,
    data: { text },
})
const source = (key, entries, nextCursor = null) => ({
    key,
    entries,
    nextCursor,
    type: 'text',
    props: {},
})

test('`Timeline` merges by timestamp, source and ID, and pages each source independently', async (context) => {
    const first = source(
        'first',
        [entry('b', 'B'), entry('a', 'A'), entry('c', 'Older', '01')],
        'more',
    )
    const second = source(
        'second',
        [entry('a', 'C'), entry('z', 'Newest', '03')],
        'next',
    )
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'timeline',
                props: { sources: [second, first] },
            },
        ],
        (request) => {
            const { cursors } = request.arguments
            return {
                result: {
                    sources: [
                        cursors.first === 'more' ? source('first', []) : first,
                        cursors.second === 'next'
                            ? source('second', [], 'last')
                            : source('second', [entry('d', 'Last', '01')]),
                    ],
                },
            }
        },
    )
    const items = page.getByRole('listitem')
    await expect(items).toContainText(['Newest', 'A', 'B', 'C'])
    await expect(items).toHaveCount(4)
    await page.keyboard.press('Tab')
    await expect(items.first()).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(items.nth(1)).toBeFocused()
    const older = page.getByRole('button', { name: 'Show older activity' })
    await older.press('Enter')
    await expect(items).toHaveCount(4)
    await expect(page.getByText('Older', { exact: true })).toHaveCount(0)
    await older.click()
    await expect(older).toHaveCount(0)
    await expect(items).toHaveCount(6)
    await expect(items).toContainText([
        'Newest',
        'A',
        'B',
        'C',
        'Older',
        'Last',
    ])
    await checkAccessibility(page)
})

test('an empty timeline source can post, refresh and focus an authorized link without trusting a stale entry', async (context) => {
    const messages = { ...source('team', []), type: 'messages' }
    const requests = []
    const page = await schemaPage(
        context,
        [{ type: 'timeline', key: 'activity', props: { sources: [messages] } }],
        (request) => {
            requests.push(request)
            if (request.method === 'team:post') return { result: null }
            const { focus } = request.arguments
            return {
                result: {
                    sources:
                        focus && focus.id !== 'a&b'
                            ? []
                            : [
                                  {
                                      ...messages,
                                      entries: [entry('a&b', 'New update')],
                                  },
                              ],
                },
            }
        },
    )
    await page.getByRole('button', { name: 'Post update' }).click()
    const link = page.getByRole('link', { name: 'New update' })
    await expect(link).toHaveAttribute(
        'href',
        /#timeline=activity&source=team&entry=a%26b$/,
    )
    expect(requests.map(({ method }) => method)).toEqual([
        'team:post',
        'getTimeline',
    ])
    await link.click()
    await expect(page.getByRole('listitem')).toBeFocused()
    expect(requests.at(-1).arguments.focus).toEqual({
        source: 'team',
        id: 'a&b',
    })
    await page.goBack()
    await expect.poll(() => requests.length).toBe(4)
    expect(requests.at(-1).arguments.focus).toBeUndefined()
    await page.evaluate(() => {
        location.hash = 'timeline=activity&source=team&entry=denied'
    })
    await expect(link).toHaveCount(0)
    await expect(page.getByRole('button')).toHaveCount(0)
})

test('a disabled source still loads earlier activity, retries the same cursor and clears on a login redirect', async (context) => {
    const messages = {
        ...source('team', [entry('2', 'Current')], 'older'),
        type: 'messages',
    }
    const page = await schemaPage(context, [
        {
            type: 'timeline',
            key: 'activity',
            props: { sources: [messages], disabled: true },
        },
    ])
    const cursors = []
    await page.route('http://filament.test/', (route) => {
        cursors.push(route.request().postDataJSON().arguments.cursors.team)
        if (cursors.length === 1) return route.fulfill({ status: 500 })
        return route.fulfill({ status: 302, headers: { Location: '/login' } })
    })
    await expect(
        page.getByRole('button', { name: 'Post update' }),
    ).toBeDisabled()
    await page.getByRole('button', { name: 'Show older activity' }).click()
    await expect(page.getByRole('alert')).toBeVisible()
    await page.getByRole('button', { name: 'Retry' }).click()
    await expect(page.getByRole('list')).toHaveCount(0)
    await expect(page.getByRole('button')).toHaveCount(0)
    expect(cursors).toEqual(['older', 'older'])
})

test('a late entry response cannot move focus after the viewer leaves the link', async (context) => {
    const team = source('team', [entry('2', 'Current')])
    const page = await schemaPage(context, [
        { type: 'timeline', key: 'activity', props: { sources: [team] } },
    ])
    await expect(page.getByRole('listitem')).toContainText('Current')
    const request = Promise.withResolvers()
    await page.route('http://filament.test/', (route) => request.resolve(route))
    await page.evaluate(() => {
        location.hash = 'timeline=activity&source=team&entry=1'
    })
    const route = await request.promise
    await page.evaluate(() => {
        location.hash = 'other'
    })
    await route.fulfill({
        json: { result: { sources: [source('team', [entry('1', 'Old')])] } },
    })
    await expect(page.locator('[aria-busy="true"]')).toHaveCount(0)
    await expect(page.getByRole('listitem')).toContainText('Current')
    await expect(page.getByRole('listitem')).not.toBeFocused()
})

test('paging a changed timeline subject replaces the old record with the new first page', async (context) => {
    const project = (scope, text, nextCursor = null) => ({
        ...source('team', [entry(text, text)], nextCursor),
        props: { scope },
    })
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'activity',
                props: { sources: [project('A', 'First A', 'older')] },
            },
        ],
        ({ arguments: { cursors } }) => ({
            result: {
                sources: [project('B', cursors ? 'Older B' : 'First B')],
            },
        }),
    )
    await page.getByRole('button', { name: 'Show older activity' }).click()
    await expect(page.getByRole('listitem')).toContainText(['First B'])
    await expect(page.getByRole('listitem')).toHaveCount(1)
})

test('history distinguishes the requester, executor and missing, empty or withheld values', async (context) => {
    const history = source('history', [
        {
            ...entry('1'),
            data: {
                source: 'import',
                group: 'batch-7',
                reason: 'Site visit',
                requestedBy: { kind: 'user', name: '19', guard: 'buyers' },
                performedBy: { kind: 'agent', name: 'Catalog' },
                fields: [
                    { name: 'summary', before: '', after: null },
                    { name: 'budget' },
                    { name: 'tasks', after: 0 },
                ],
            },
        },
        {
            ...entry('2'),
            data: {
                source: 'model',
                performedBy: null,
                fields: [{ name: 'active', after: false }],
            },
        },
    ])
    const page = await schemaPage(context, [
        {
            type: 'timeline',
            key: 'timeline',
            props: { sources: [{ ...history, type: 'history' }] },
        },
    ])
    const items = page.getByRole('listitem')
    await expect(items).toContainText([
        /Agent: Catalog.*import.*batch-7.*Requested by User #19 \(buyers\).*Site visit/,
        /Unknown actor.*Model change.*false/,
    ])
    await expect(page.getByRole('definition')).toContainText([
        /Blank.*Not set/,
        'Changed · Values hidden',
        /Unavailable.*0/,
        /Unavailable.*false/,
    ])
    await checkAccessibility(page)
})

test('a linked entry stays visible and described after loading older activity from another source', async (context) => {
    const busy = (days, nextCursor) =>
        source(
            'busy',
            days.map((day) => entry(`b${day}`, `Busy ${day}`, day)),
            nextCursor,
        )
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'activity',
                props: {
                    sources: [source('linked', []), busy(['09', '08'], 'more')],
                },
            },
        ],
        (request) => ({
            result: {
                sources: request.arguments.cursors
                    ? [
                          source(
                              'linked',
                              [entry('y', 'Newer linked', '10')],
                              'older',
                          ),
                          busy(['04', '03'], 'next'),
                      ]
                    : [
                          source('linked', [entry('x', 'Linked entry', '01')]),
                          busy(['09', '08', '07', '06', '05'], 'more'),
                      ],
            },
        }),
    )
    await page.evaluate(() => {
        location.hash = 'timeline=activity&source=linked&entry=x'
    })
    const linked = page
        .getByRole('listitem')
        .filter({ hasText: 'Linked entry' })
    await expect(linked).toBeFocused()
    await expect(linked).toHaveAccessibleDescription(/Linked entry/)
    await page.getByRole('button', { name: 'Show older activity' }).click()
    await expect(page.getByText('Busy 04')).toBeVisible()
    await expect(linked).toBeVisible()
})
