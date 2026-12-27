import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

function discussion() {
    return {
        key: 'team',
        type: 'discussion',
        props: {
            scope: 'project',
            readOnly: false,
            replyable: true,
            resolvable: true,
            mentionable: true,
            following: false,
            resolved: false,
        },
        entries: [
            {
                id: '7',
                occurredAt: '2026-01-02T00:00:00.000000Z',
                data: {
                    author: 'Maya',
                    body: 'Ready?',
                    mentions: [],
                    read: false,
                    replyTo: null,
                },
            },
        ],
        nextCursor: null,
    }
}

test('a link to an empty followed discussion reveals its collapsed section and focuses its own controls', async (context) => {
    const team = discussion()
    team.entries = []
    team.props.following = true
    const page = await schemaPage(context, [
        {
            type: 'section',
            key: 'details',
            props: { heading: 'Details', collapsible: true, collapsed: true },
            schema: [
                {
                    type: 'timeline',
                    key: 'details.updates',
                    props: { sources: [{ ...team, key: 'planning' }, team] },
                },
            ],
        },
    ])
    await page.goto(
        'http://filament.test/#timeline=details.updates&source=team',
    )
    await expect(page.getByRole('group', { name: 'Team' })).toBeFocused()
})

test('a message link loads only the matching collapsed lazy section and reveals the entry', async (context) => {
    const section = (key) => ({
        type: 'section',
        key,
        props: { heading: key, collapsible: true, collapsed: true },
    })
    const sources = [discussion()]
    const page = await schemaPage(
        context,
        ['project', 'projects'].map((key) => ({
            ...section(key),
            lazyLoaded: { target: 'schema' },
        })),
        ({ component, method }) => {
            if (method === 'getTimeline') return { result: { sources } }
            expect(component).toBe('projects')
            return {
                result: {
                    ...section(component),
                    schema: [
                        {
                            type: 'timeline',
                            key: 'projects.updates',
                            props: { sources },
                        },
                    ],
                },
            }
        },
    )
    await page.goto(
        'http://filament.test/#timeline=projects.updates&source=team&entry=7',
    )
    await expect(
        page.getByRole('listitem').filter({ hasText: 'Ready?' }),
    ).toBeFocused()
})

test('discussion links reveal only the matching inactive lazy panel', async (context) => {
    const sources = [discussion()]
    const requests = []
    const panel = (key) => ({
        type: 'tab',
        key,
        props: { label: key, tabKey: key },
    })
    const page = await schemaPage(
        context,
        [
            {
                type: 'tabs',
                props: { label: 'Workspace' },
                schema: [
                    panel('home'),
                    ...['project.stats', 'project', 'projects', 'tasks'].map(
                        (key) => ({
                            ...panel(key),
                            lazyLoaded: { target: 'schema' },
                        }),
                    ),
                ],
            },
        ],
        ({ component, method }) => {
            if (method === 'getTimeline') return { result: { sources } }
            requests.push(component)
            return {
                result: {
                    ...panel(component),
                    schema: [
                        {
                            type: 'timeline',
                            key: `${component}.updates`,
                            props: { sources },
                        },
                    ],
                },
            }
        },
        (page) =>
            page.addInitScript(() =>
                history.replaceState(
                    {},
                    '',
                    '#timeline=project.stats.updates&source=team&entry=7',
                ),
            ),
    )
    const message = page.getByRole('listitem').filter({ hasText: 'Ready?' })
    await expect(message).toBeFocused()
    await expect(page.getByRole('tabpanel')).toHaveAccessibleName(
        'project.stats',
    )
    await page.goto(
        'http://filament.test/#timeline=tasks.updates&source=team&entry=7',
    )
    await expect(page.getByRole('tabpanel')).toHaveAccessibleName('tasks')
    await expect(message).toBeFocused()
    expect(requests).toContain('project.stats')
    expect(requests).not.toContain('projects')
})

test('a disabled timeline allows reading and copying links but no discussion writes', async (context) => {
    const source = discussion()
    source.entries[0].data.replyTo = '3'
    const page = await schemaPage(context, [
        {
            type: 'timeline',
            key: 'updates',
            props: { disabled: true, sources: [source] },
        },
    ])
    await expect(page.getByRole('textbox')).toBeDisabled()
    for (const name of [
        'Follow',
        'Resolve',
        '@ Mention',
        'Post message',
        'Reply',
        'Mark as read',
    ]) {
        await expect(
            page.getByRole('button', { name, exact: true }),
        ).toBeDisabled()
    }
    await expect(page.getByRole('button', { name: 'Copy link' })).toBeEnabled()
    await expect(page.getByRole('link')).toHaveAttribute(
        'href',
        /#timeline=updates&source=team&entry=3$/,
    )
})

test('a read receipt and a rejected mention preserve an older reply draft', async (context) => {
    const older = discussion()
    const first = { ...older, entries: [], nextCursor: '8' }
    const loading = Promise.withResolvers()
    const resume = Promise.withResolvers()
    const page = await schemaPage(context, [
        { type: 'timeline', key: 'updates', props: { sources: [first] } },
    ])
    await page.route('http://filament.test/', async (route) => {
        const request = route.request().postDataJSON()
        if (request.arguments.cursors) {
            loading.resolve()
            await resume.promise
        }
        if (request.method === 'team:post')
            return route.fulfill({ status: 422 })
        if (request.method === 'team:searchMentions')
            return route.fulfill({
                json: { result: [{ key: 'user', name: 'Robin' }] },
            })
        const result =
            request.method === 'getTimeline'
                ? { sources: [request.arguments.cursors ? older : first] }
                : null
        return route.fulfill({ json: { result } })
    })
    const button = (name) => page.getByRole('button', { name, exact: true })
    await button('Show older activity').click()
    await loading.promise
    await button('Follow').click()
    await expect(button('Unfollow')).toBeEnabled()
    resume.resolve()
    await button('Reply').click()
    const draft = page.getByRole('textbox', { name: 'Reply' })
    await draft.fill('Still reviewing')
    await button('Unfollow').click()
    await expect(button('Follow')).toBeEnabled()
    await button('Mark as read').click()
    await expect(button('Mark as read')).toHaveCount(0)
    await page
        .getByRole('listitem')
        .getByRole('button', { name: '@ Mention' })
        .click()
    await page.getByRole('combobox').fill('Rob')
    await page.getByRole('option', { name: 'Robin' }).click()
    await page.keyboard.press('Escape')
    await button('Post reply').click()
    await expect(
        page.getByText('Check your message and any mentions, then try again.'),
    ).toBeVisible()
    await expect(draft).toHaveValue('Still reviewing')
})

test('losing mention access clears selected people without losing the draft', async (context) => {
    const source = discussion()
    let post
    const page = await schemaPage(
        context,
        [{ type: 'timeline', key: 'updates', props: { sources: [source] } }],
        (request) => {
            if (request.method === 'team:searchMentions')
                return { result: [{ key: 'user', name: 'Robin' }] }
            if (request.method === 'getTimeline') {
                source.props.mentionable = false
                return { result: { sources: [source] } }
            }
            if (request.method === 'team:post') post = request.arguments
            return { result: null }
        },
    )
    const controls = page.getByRole('group', { name: 'Team', exact: true })
    await controls.getByRole('textbox').fill('Ready on Friday')
    await controls.getByRole('button', { name: '@ Mention' }).click()
    await page.getByRole('combobox').fill('Rob')
    await page.getByRole('option', { name: 'Robin' }).click()
    await page.keyboard.press('Escape')
    await page.evaluate(() => {
        location.hash = 'timeline=updates&source=team&entry=7'
    })
    await expect(page.getByRole('combobox')).toHaveCount(0)
    await controls.getByRole('button', { name: 'Post message' }).click()
    await expect(controls.getByRole('textbox')).toHaveValue('')
    expect(post).toMatchObject({ body: 'Ready on Friday', mentions: [] })
})

test('a discussion routes replies and mentions independently of other activity', async (context) => {
    const source = discussion()
    const activity = {
        type: 'text',
        key: 'activity',
        props: {},
        nextCursor: null,
        entries: [
            {
                id: '7',
                occurredAt: '2026-01-01T00:00:00.000000Z',
                data: { text: 'Created' },
            },
        ],
    }
    const requests = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'timeline',
                key: 'updates',
                props: { sources: [activity, source] },
            },
        ],
        (request) => {
            requests.push(request)
            if (request.method === 'team:searchMentions')
                return { result: [{ key: 'user', name: 'Robin' }] }
            if (request.method === 'team:resolve') source.props.resolved = true
            if (request.method === 'getTimeline')
                return { result: { sources: [activity, source] } }
            return { result: null }
        },
    )
    const button = (name) => page.getByRole('button', { name, exact: true })
    await expect(page.getByRole('listitem')).toContainText([
        'Ready?',
        'Created',
    ])
    await button('Reply').click()
    await page.getByRole('textbox', { name: 'Reply' }).fill('Yes')
    await page
        .getByRole('listitem')
        .first()
        .getByRole('button', { name: '@ Mention' })
        .click()
    await page.getByRole('combobox').fill('Rob')
    await page.getByRole('option', { name: 'Robin' }).click()
    await page.keyboard.press('Escape')
    await button('Post reply').click()
    await expect(button('Post reply')).toHaveCount(0)
    expect(requests.find(({ method }) => method === 'team:post')).toMatchObject(
        {
            component: 'updates',
            arguments: {
                scope: 'project',
                body: 'Yes',
                replyTo: '7',
                mentions: [{ key: 'user', search: 'Rob' }],
            },
        },
    )
    await button('Resolve').click()
    await expect(button('Reopen')).toBeVisible()
    await expect(button('Reply')).toHaveCount(0)
    await expect(page.getByRole('textbox')).toHaveCount(0)
    await expect(button('Mark as read')).toBeVisible()
    await checkAccessibility(page)
})
