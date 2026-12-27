import { test } from 'node:test'
import { expect } from 'playwright/test'

import review from '../../../conformance/reviewer-applied.json' with { type: 'json' }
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

const approval = (data) => ({
    key: 'approvals',
    type: 'approvals',
    props: {},
    nextCursor: null,
    entries: [
        {
            id: 'round',
            occurredAt: '2026-01-02T00:00:00.000000Z',
            data: {
                action: 'Refund',
                requester: 'Anna',
                status: 'pending',
                superseded: false,
                input: [{ name: 'amount', label: 'Amount', value: '50' }],
                reviewer: null,
                decidedAt: null,
                explanation: null,
                outcome: null,
                canDecide: false,
                canRun: false,
                ...data,
            },
        },
    ],
})

test('successive requests refresh the timeline even while the first popup is visible', async (context) => {
    let current = approval({})
    const page = await schemaPage(
        context,
        [
            {
                type: 'button',
                key: 'refund',
                props: {
                    label: 'Request refund',
                    action: { method: 'action', writing: true },
                },
            },
            {
                type: 'timeline',
                key: 'activity',
                props: { sources: [{ ...approval({}), entries: [] }] },
            },
        ],
        ({ method }) =>
            method === 'getTimeline'
                ? { result: { sources: [current] } }
                : {
                      result: null,
                      notifications: [
                          {
                              id: review.notifications.requestId,
                              title: review.notifications.request,
                              status: 'success',
                          },
                      ],
                  },
    )
    await expect(page.getByRole('article')).toHaveCount(0)
    await expect(page.getByText('No activity yet')).toBeVisible()
    await page.getByRole('button', { name: 'Request refund' }).click()
    await expect(
        page.getByRole('region', { name: 'Notifications' }),
    ).toContainText('Approval requested')
    await expect(page.getByRole('article', { name: 'Refund' })).toContainText(
        'Awaiting review',
    )
    await expect(page.getByRole('definition')).toHaveText('50')
    current = approval({
        input: [{ name: 'amount', label: 'Amount', value: '75' }],
    })
    await page.getByRole('button', { name: 'Request refund' }).click()
    await expect(page.getByRole('definition')).toHaveText('75')
})

test('reviewers decide an approval with an explanation and requesters confirm before running it', async (context) => {
    const requests = []
    let current = approval({ canDecide: true })
    const page = await schemaPage(
        context,
        [{ type: 'timeline', key: 'activity', props: { sources: [current] } }],
        (request) => {
            requests.push(request)
            if (request.method === 'approvals:decide')
                current = approval({
                    status: 'approved',
                    reviewer: 'Sam',
                    decidedAt: '2026-01-02T01:00:00.000000Z',
                    explanation: request.arguments.explanation,
                    canRun: true,
                    confirmation: {
                        heading: 'Refund this order?',
                        description: 'This returns the money.',
                        submitActionLabel: 'Issue refund',
                        cancelActionLabel: 'Go back',
                        color: 'danger',
                    },
                })
            if (request.method === 'approvals:run') return { result: '/orders' }
            return request.method === 'getTimeline'
                ? { result: { sources: [current] } }
                : { result: null }
        },
    )
    const entry = page.getByRole('article', { name: 'Refund' })
    await expect(entry).toContainText('Awaiting review')
    await expect(entry.getByRole('definition')).toHaveText('50')
    await checkAccessibility(page)
    await entry.getByRole('button', { name: 'Reject' }).click()
    const reject = page.getByRole('alertdialog', {
        name: 'Reject this request?',
    })
    await reject.getByRole('textbox').fill('Do not submit this.')
    await reject.getByRole('button', { name: 'Cancel' }).click()
    expect(requests.some(({ method }) => method === 'approvals:decide')).toBe(
        false,
    )
    await entry.getByRole('button', { name: 'Approve' }).click()
    const approve = page.getByRole('alertdialog', {
        name: 'Approve this request?',
    })
    await expect(approve.getByRole('textbox')).toHaveValue('')
    await approve.getByRole('textbox').fill('x'.repeat(2001))
    await expect(approve.getByRole('status')).toHaveText(
        '2,000 character limit reached.',
    )
    await approve
        .getByRole('textbox', { name: 'Explanation (optional)' })
        .fill('Within the refund policy.')
    await checkAccessibility(page)
    await approve.getByRole('button', { name: 'Approve' }).click()
    await expect(entry).toContainText('Approved by Sam')
    await expect(entry.getByRole('blockquote')).toHaveText(
        'Within the refund policy.',
    )
    expect(
        requests.find(({ method }) => method === 'approvals:decide'),
    ).toMatchObject({
        arguments: {
            id: 'round',
            decision: 'approve',
            explanation: 'Within the refund policy.',
        },
    })
    await expect(entry.getByRole('button', { name: 'Reject' })).toHaveCount(0)

    await entry.getByRole('button', { name: 'Refund' }).click()
    const dialog = page.getByRole('alertdialog', { name: 'Refund this order?' })
    await expect(dialog).toContainText('This returns the money.')
    await dialog.getByRole('button', { name: 'Go back' }).click()
    expect(requests.some(({ method }) => method === 'approvals:run')).toBe(
        false,
    )
    await entry.getByRole('button', { name: 'Refund' }).click()
    await page.route('http://filament.test/orders', (route) =>
        route.fulfill({ body: 'Orders' }),
    )
    await Promise.all([
        page.waitForURL('http://filament.test/orders', { timeout: 5000 }),
        dialog.getByRole('button', { name: 'Issue refund' }).click(),
    ])
    expect(requests.at(-1)).toMatchObject({
        method: 'approvals:run',
        arguments: { id: 'round' },
    })
})

test('a failed run keeps its approval even after the reviewer leaves', async (context) => {
    const current = approval({
        status: 'approved',
        reviewer: null,
        decidedAt: '2026-01-02T01:00:00.000000Z',
        outcome: 'failure',
    })
    const page = await schemaPage(context, [
        { type: 'timeline', key: 'activity', props: { sources: [current] } },
    ])
    const entry = page.getByRole('article', { name: 'Refund' })
    await expect(entry).toContainText('Request approval again to retry.')
    await expect(entry).toContainText('Approved by a former user')
    await expect(entry.getByRole('button', { name: 'Refund' })).toHaveCount(0)
})

test('reviewers edit changes in the approval form and submit their explanation with the review', async (context) => {
    const requests = []
    const current = approval({
        input: [],
        fields: [
            {
                name: 'price',
                label: 'Price',
                original: 79,
                current: 85,
                suggested: '69',
            },
            {
                name: 'stock',
                label: 'In stock',
                original: '24',
                current: 24,
                suggested: '30',
            },
        ],
        hiddenFields: 0,
        canApply: true,
        canDecide: true,
    })
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'activity',
                props: { sources: [current] },
                surfaces: {
                    applyApproval: {
                        key: 'applyApproval',
                        applyForm: 'approval',
                        unsavedChangesAlert: false,
                        props: {
                            heading: 'Review changes',
                            description: null,
                            submitActionLabel: 'Approve and apply',
                            cancelActionLabel: 'Cancel',
                        },
                    },
                },
            },
        ],
        (request) => {
            requests.push(request)
            if (request.method === 'prepareSurface')
                return {
                    result: {
                        schema: [
                            {
                                type: 'form',
                                key: 'approval',
                                props: {
                                    state: { price: '69' },
                                    submitActionLabel: null,
                                },
                                schema: [
                                    {
                                        type: 'text-input',
                                        key: 'approval.price',
                                        props: {
                                            name: 'price',
                                            label: 'Price',
                                            type: 'text',
                                            live: null,
                                        },
                                    },
                                ],
                            },
                            {
                                type: 'slot',
                                key: 'footer',
                                props: { slot: 'footer' },
                                schema: [
                                    {
                                        type: 'button',
                                        key: 'footer.apply',
                                        props: {
                                            label: 'Approve and apply',
                                            submit: 'approval',
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                }
            return {
                result: {
                    result: null,
                    submitted: {
                        state: request.arguments.request.state,
                        schema: [],
                    },
                    completion: { close: true },
                },
                notifications: [
                    { title: 'Changes applied', status: 'success' },
                ],
            }
        },
    )
    const entry = page.getByRole('article')
    await expect(entry.getByRole('definition')).toHaveText([
        '85→to69',
        'ChangedIt was 79 when requested.',
        '24→to30',
    ])
    await expect(entry.getByRole('button')).toHaveText([
        'Review and apply',
        'Request changes',
        'Reject',
    ])
    await checkAccessibility(page)
    const explanation = 'Adjusted for delivery.'
    await entry.getByRole('button', { name: 'Review and apply' }).press('Enter')
    const dialog = page.getByRole('dialog', { name: 'Review changes' })
    const price = dialog.getByRole('textbox', { name: 'Price' })
    await expect(price).toHaveValue('69')
    const mount = { id: 'round' }
    expect(requests[0]).toMatchObject({
        method: 'prepareSurface',
        component: 'activity',
        arguments: { surface: 'applyApproval', mount },
    })
    await price.fill('72')
    await expect(dialog).toContainText('Price: 79 →to 69')
    await dialog
        .getByRole('textbox', { name: 'Explanation (optional)' })
        .fill('x'.repeat(2001))
    await expect(
        dialog.getByText('2,000 character limit reached.'),
    ).toBeVisible()
    await dialog
        .getByRole('textbox', { name: 'Explanation (optional)' })
        .fill(explanation)
    await Promise.all([
        page.waitForEvent('framenavigated', { timeout: 5000 }),
        dialog.getByRole('button', { name: 'Approve and apply' }).click(),
    ])
    expect(requests.at(-1)).toMatchObject({
        method: 'applySurface',
        arguments: {
            surface: 'applyApproval',
            mount: { ...mount, explanation },
            request: {
                component: 'approval',
                method: 'submit',
                state: { price: '72' },
            },
        },
    })
})

test('hidden changes allow feedback without offering approval or running the action', async (context) => {
    let current = approval({
        input: [],
        fields: [],
        hiddenFields: 1,
        canDecide: true,
        canApply: false,
    })
    const page = await schemaPage(
        context,
        [{ type: 'timeline', key: 'activity', props: { sources: [current] } }],
        (request) => {
            if (request.method === 'approvals:decide') {
                current = approval({
                    input: [],
                    fields: [],
                    hiddenFields: 1,
                    canApply: false,
                    status: 'changesRequested',
                    explanation: request.arguments.explanation,
                })
                return { result: null }
            }
            return { result: { sources: [current] } }
        },
    )
    const entry = page.getByRole('article')
    await expect(entry).toContainText('Includes 1 change you can’t view.')
    await expect(entry.getByRole('button')).toHaveText([
        'Request changes',
        'Reject',
    ])
    await entry.getByRole('button', { name: 'Request changes' }).click()
    const dialog = page.getByRole('alertdialog')
    await dialog.getByRole('textbox').fill('Check the price.')
    await dialog.getByRole('button', { name: 'Request changes' }).click()
    await expect(entry).toContainText('Changes requested')
    await expect(entry).toContainText('Check the price.')
    await expect(entry.getByRole('button')).toHaveCount(0)
})

test('approved changes distinguish applied values from requests and replaced rounds are no longer awaiting review', async (context) => {
    const current = approval({
        input: [],
        status: 'approved',
        fields: [
            {
                name: 'price',
                label: 'Price',
                original: '£105',
                current: '£100',
                suggested: '£98',
                reviewed: '£96',
            },
            {
                name: 'sale',
                label: 'Sale ends',
                original: 'May 20',
                current: null,
                suggested: 'June 1',
                reviewed: null,
            },
            {
                name: 'note',
                label: 'Note',
                original: 'Limited',
                current: 'New',
                suggested: null,
                reviewed: 'New',
            },
            {
                name: 'stock',
                label: 'In stock',
                original: 12,
                current: 30,
                suggested: '30',
                reviewed: 30,
            },
        ],
        hiddenFields: 0,
        canApply: false,
    })
    current.entries.push({
        ...approval({ superseded: true }).entries[0],
        id: 'previous',
    })
    const page = await schemaPage(context, [
        { type: 'timeline', key: 'activity', props: { sources: [current] } },
    ])
    const applied = page.getByRole('article').filter({ hasText: 'Approved' })
    await expect(applied.getByRole('definition')).toHaveText([
        '£105→to£96',
        'Originally requested: £98',
        'May 20→toNot set',
        'Originally requested: June 1',
        'Limited→toNew',
        'Originally requested: Not set',
        '12→to30',
    ])
    await expect(page.getByText('Replaced by a newer request')).toBeVisible()
    await expect(page.getByText('Awaiting review')).toHaveCount(0)
})

test('a decision someone else already made reloads the approval instead of keeping stale buttons', async (context) => {
    let current = approval({ canDecide: true })
    const page = await schemaPage(
        context,
        [{ type: 'timeline', key: 'activity', props: { sources: [current] } }],
        () => ({ result: { sources: [current] } }),
    )
    await page.route('http://filament.test/', (route) => {
        if (route.request().postDataJSON()?.method !== 'approvals:decide')
            return route.fallback()
        current = approval({
            status: 'rejected',
            reviewer: 'Sam',
            decidedAt: '2026-01-02T01:00:00.000000Z',
            explanation: 'Outside the policy.\nCheck the order date.',
        })
        return route.fulfill({
            status: 409,
            json: { message: 'This request is no longer awaiting review.' },
        })
    })
    const entry = page.getByRole('article', { name: 'Refund' })
    await entry.getByRole('button', { name: 'Approve' }).click()
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Approve' })
        .click()
    await expect(
        page.getByRole('alert').filter({ hasText: 'This request changed.' }),
    ).toBeVisible()
    await expect(entry).toContainText('Rejected by Sam')
    await expect(entry.getByRole('button', { name: 'Approve' })).toHaveCount(0)
    // Line breaks the reviewer typed survive.
    expect(
        await entry
            .getByRole('blockquote')
            .evaluate((element) => element.getBoundingClientRect().height),
    ).toBeGreaterThan(
        (await entry
            .getByText('Requested by')
            .evaluate((element) => element.getBoundingClientRect().height)) *
            1.5,
    )
})
