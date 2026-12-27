import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const message = {
    title: 'Projects · Station entrance',
    url: '/admin/projects/7?view=details#timeline=activity&source=team&entry=12',
    preview: 'Review <strong>both</strong> plans.',
    occurredAt: '2026-05-07T14:20:00Z',
    read: false,
}
const counts = { joined: 1, following: 1, unread: 26, mentions: 0 }
const center = {
    type: 'collaboration-center',
    key: 'collaborationCenter',
    props: {
        counts,
        items: [message],
        extraAttributes: { 'data-testid': 'discussions' },
    },
}

test('the collaboration center pages through messages, refreshes every count and links to the original timeline without writing', async (context) => {
    const calls = []
    const page = await schemaPage(context, [center], (request) => {
        calls.push(request)
        const { tab, page } = request.arguments
        const items = {
            joined: [],
            following: [
                {
                    ...message,
                    read: true,
                    preview: null,
                    occurredAt: null,
                    url: '/projects/8',
                },
            ],
            unread:
                page === 1
                    ? [
                          message,
                          {
                              ...message,
                              url: '#timeline=activity&source=team&entry=11',
                              preview: 'Ready?',
                          },
                      ]
                    : [{ ...message, preview: 'First draft' }],
            mentions: [],
        }
        return {
            result: { counts: { ...counts, joined: 0 }, items: items[tab] },
        }
    })
    const discussions = page.getByTestId('discussions')
    const tab = (name) => discussions.getByRole('tab', { name })
    const links = discussions.getByRole('link')
    await expect(tab('Joined 1')).toHaveAttribute('aria-selected', 'true')
    await expect(links).toHaveAttribute('href', message.url)
    await expect(links).toHaveAccessibleName(
        /Unread: Projects · Station entrance/,
    )
    await expect(links).toContainText(message.preview)
    await expect(links.locator('time')).toHaveAttribute(
        'datetime',
        message.occurredAt,
    )
    await checkAccessibility(page)

    await tab('Joined').press('ArrowRight')
    await expect(tab('Following')).toBeFocused()
    expect(calls).toHaveLength(0)
    await page.keyboard.press('Enter')
    await expect(links).toContainText('No messages yet')
    await expect(links.locator('time')).toHaveCount(0)
    await expect(tab('Joined 0')).toBeVisible()

    await tab('Unread').click()
    await expect(links).toHaveCount(2)
    await expect(discussions.getByText('Page 1 of 2')).toBeVisible()
    await checkAccessibility(page)
    await page.getByRole('button', { name: 'Next' }).click()
    await expect(links).toContainText('First draft')
    await expect(tab('Unread')).toBeFocused()
    await expect(page.getByRole('button', { name: 'Next' })).toBeDisabled()
    await page.getByRole('button', { name: 'Previous' }).click()
    await expect(links).toHaveCount(2)
    await tab('Mentions').click()
    await expect(discussions.getByText('No mentions yet')).toBeVisible()
    await tab('Joined').click()
    await expect(discussions.getByText('No discussions joined')).toBeVisible()
    await checkAccessibility(page)
    await tab('Unread').click()
    await links.last().click()
    await expect(page).toHaveURL(/#timeline=activity&source=team&entry=11$/)
    expect(calls.map((request) => request.arguments)).toEqual([
        { tab: 'following', page: 1 },
        { tab: 'unread', page: 1 },
        { tab: 'unread', page: 2 },
        { tab: 'unread', page: 1 },
        { tab: 'mentions', page: 1 },
        { tab: 'joined', page: 1 },
        { tab: 'unread', page: 1 },
    ])
    for (const request of calls) {
        expect(request.component).toBe(center.key)
        expect(request.method).toBe('getDiscussions')
    }
})

test('same-page discussion links revisit the destination even for the current fragment', async (context) => {
    const url = '#timeline=activity&source=team&entry=12'
    const page = await schemaPage(context, [
        { ...center, props: { counts, items: [{ ...message, url }] } },
    ])
    await page.goto(`http://filament.test/${url}`)
    await page.route('http://filament.test/', (route) =>
        route.fulfill({
            status: 403,
            contentType: 'text/html',
            body: 'Access revoked',
        }),
    )
    await page.getByRole('link').click()
    await expect(page.getByText('Access revoked')).toBeVisible()
    await expect(page.getByText(message.preview)).toHaveCount(0)
})

test('an older tab cannot restore results after a failed load, retry or login redirect', async (context) => {
    const page = await schemaPage(context, [center])
    const pending = Promise.withResolvers()
    const tabs = []
    await page.route('http://filament.test/', (route) => {
        tabs.push(route.request().postDataJSON().arguments.tab)
        if (tabs.length === 1) return pending.resolve(route)
        if (tabs.length === 2) return route.fulfill({ status: 500 })
        if (tabs.length === 3)
            return route.fulfill({
                json: {
                    result: {
                        counts: { ...counts, mentions: 1 },
                        items: [{ ...message, preview: 'New mention' }],
                    },
                },
            })
        return route.fulfill({ status: 302, headers: { Location: '/login' } })
    })
    await page.getByRole('tab', { name: 'Unread' }).click()
    const previous = await pending.promise
    await expect(page.getByRole('tablist')).toContainText('26')
    await expect(page.getByText(message.preview)).toBeVisible()
    await expect(page.getByRole('link')).toHaveCount(0)
    await page.getByRole('tab', { name: 'Mentions' }).click()
    await expect(page.getByRole('alert')).toContainText(
        'Could not load discussions',
    )
    await expect(page.getByRole('tablist')).not.toContainText('26')
    await page.getByRole('button', { name: 'Retry' }).click()
    await expect(page.getByText('New mention')).toBeVisible()
    await previous.fulfill({ json: { result: center.props } })
    await expect(page.getByRole('link')).toContainText('New mention')
    await page.getByRole('tab', { name: 'Joined' }).click()
    await expect(page.getByTestId('discussions')).toHaveCount(0)
    expect(tabs).toEqual(['unread', 'mentions', 'mentions', 'joined'])
})

test('revealing a hidden center cannot restore revoked previews or counts from the form', async (context) => {
    let result = center.props
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { show: true }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'checkbox',
                        key: 'settings.show',
                        props: { name: 'show', label: 'Show discussions' },
                    },
                    {
                        ...center,
                        key: 'settings.collaborationCenter',
                        hiddenWhen: { not: { state: 'show' } },
                    },
                ],
            },
        ],
        () => ({ result }),
    )
    await expect(page.getByText(message.preview)).toBeVisible()
    result = {
        counts: { joined: 0, following: 0, unread: 0, mentions: 0 },
        items: [],
    }
    await page.getByRole('tab', { name: 'Unread' }).click()
    await expect(page.getByText('No unread messages')).toBeVisible()
    const toggle = page.getByRole('checkbox')
    await toggle.uncheck()
    await expect(page.getByRole('tablist')).toHaveCount(0)
    const pending = Promise.withResolvers()
    await page.route('http://filament.test/', (route) => pending.resolve(route))
    await toggle.check()
    await expect(
        page.getByTestId('discussions').getByRole('status'),
    ).toContainText('Loading discussions')
    await expect(page.getByText(message.preview)).toHaveCount(0)
    await expect(page.getByRole('tablist')).not.toContainText('26')
    await (await pending.promise).fulfill({ json: { result } })
    await expect(page.getByText('No discussions joined')).toBeVisible()
})

test('restoring a cached page rechecks the active tab before displaying private data', async (context) => {
    const page = await schemaPage(context, [center], () => ({
        result: center.props,
    }))
    await page.getByRole('tab', { name: 'Unread' }).click()
    await expect(page.getByRole('link')).toBeVisible()
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pagehide', { persisted: true }),
        ),
    )
    await expect(page.getByRole('link')).toHaveCount(0)
    await expect(page.getByRole('tablist')).not.toContainText('26')
    const calls = []
    await page.route('http://filament.test/', (route) => {
        calls.push(route.request().postDataJSON().arguments)
        return route.fulfill({ status: 403 })
    })
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pageshow', { persisted: true }),
        ),
    )
    await expect(page.getByTestId('discussions')).toHaveCount(0)
    expect(calls).toEqual([{ tab: 'unread', page: 1 }])
})

test('new server props replace a loaded tab and reset the collaboration center to Joined', async (context) => {
    const component = {
        ...center,
        realtime: { channel: 'private-center', scope: 'viewer' },
    }
    let current = {
        ...component,
        props: { counts: { ...counts, mentions: 1 }, items: [message] },
    }
    const page = await schemaPage(context, [component], ({ method }) => ({
        result:
            method === 'getDiscussions'
                ? {
                      counts: current.props.counts,
                      items: [{ ...message, preview: 'Private mention' }],
                  }
                : current,
    }))
    await page.getByRole('tab', { name: 'Mentions 1' }).click()
    await expect(page.getByText('Private mention')).toBeVisible()
    current = {
        ...component,
        props: { counts: { ...counts, joined: 0, unread: 0 }, items: [] },
    }
    await page.evaluate(() =>
        document.dispatchEvent(new Event('visibilitychange')),
    )
    await expect(page.getByRole('tab', { name: 'Joined 0' })).toHaveAttribute(
        'aria-selected',
        'true',
    )
    await expect(page.getByText('Private mention')).toHaveCount(0)
    await expect(page.getByText('No discussions joined')).toBeVisible()
})
