import { test } from 'node:test'
import { expect } from 'playwright/test'

import {
    modalButton,
    renderRepeater,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

const details = {
    type: 'section',
    key: 'settings.details',
    props: { heading: 'Details' },
}

const deferred = {
    ...details,
    lazyLoaded: {
        target: 'schema',
        fields: ['members', 'members.ada.name', 'members.grace.name'],
    },
}

const state = {
    members: ['ada', 'grace'],
    'members.ada.id': 7,
    'members.ada.name': 'Ada',
    'members.grace.id': 8,
    'members.grace.name': 'Grace',
}

function loaded() {
    const members = repeater(state.members, { root: details.key })
    members.props.itemIdentity = 'id'
    members.schema[0].schema[0].props.live = { debounce: 0 }
    return { ...details, schema: [members] }
}

for (const outcome of ['success', 'failure']) {
    test(`typing during a lazy read coalesces edits into one follow-up after a stale ${outcome}`, async (context) => {
        const routes = []
        const page = await renderRepeater(
            context,
            (route) => {
                routes.push(route)
            },
            {
                component: [
                    surfaceField('settings'),
                    { ...details, lazyLoaded: { target: 'schema' } },
                ],
                state: { name: '' },
            },
        )
        await expect.poll(() => routes.length).toBe(1)
        await page
            .getByRole('textbox')
            .pressSequentially('Customer', { delay: 35 })
        expect(routes).toHaveLength(1)
        const reply = (route, content) =>
            route.fulfill({
                json: {
                    result: {
                        ...details,
                        schema: [{ type: 'text', props: { content } }],
                    },
                },
            })
        if (outcome === 'failure')
            await routes[0].fulfill({ status: 503, json: {} })
        else await reply(routes[0], 'Old summary')
        await expect.poll(() => routes.length).toBe(2)
        expect(routes[1].request().postDataJSON().state.name).toBe('Customer')
        await expect(page.getByText('Old summary')).toHaveCount(0)
        await reply(routes[1], 'Current summary')
        await expect(page.getByText('Current summary')).toBeVisible()
        expect(routes).toHaveLength(2)
    })
}

for (const first of ['summary', 'details']) {
    test(`loading editable and read-only siblings once with ${first} first`, async (context) => {
        const summary = {
            type: 'text',
            key: 'settings.summary',
            props: {},
            lazyLoaded: { target: 'component' },
        }
        const requests = []
        const routes = new Map()
        const page = await renderRepeater(
            context,
            (route) => {
                const { component } = route.request().postDataJSON()
                requests.push(component)
                routes.set(component, route)
            },
            { component: [summary, deferred], state },
        )
        await expect.poll(() => routes.size).toBe(2)
        for (const key of first === 'summary'
            ? [summary.key, details.key]
            : [details.key, summary.key]) {
            if (key === summary.key) {
                await routes.get(key).fulfill({
                    json: {
                        result: {
                            type: 'text',
                            key,
                            props: { content: 'Two members' },
                        },
                    },
                })
                await expect(page.getByText('Two members')).toBeVisible()
            } else {
                await routes.get(key).fulfill({ json: { result: loaded() } })
                await expect(page.getByRole('textbox').first()).toHaveValue(
                    'Ada',
                )
            }
        }
        await expect(page.getByText('Two members')).toBeVisible()
        expect(requests).toHaveLength(2)
    })
}

test('a loaded field keeps focus through sibling and descendant partial renders', async (context) => {
    const summary = {
        type: 'text',
        key: 'settings.summary',
        props: { content: 'Before' },
    }
    let loads = 0
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'filament:load') {
                loads++
                return route.fulfill({ json: { result: loaded() } })
            }
            const sibling = loaded().schema[0].schema[1].schema[0]
            sibling.props.label = 'Updated member'
            return route.fulfill({
                json: {
                    result: null,
                    nodes: {
                        [summary.key]: {
                            ...summary,
                            props: { content: 'After' },
                        },
                        [sibling.key]: sibling,
                    },
                },
            })
        },
        { component: [deferred, summary], state },
    )

    const name = page.getByRole('textbox').first()
    await name.fill('Edited')
    await expect(page.getByText('After', { exact: true })).toBeVisible()
    await expect(name).toBeFocused()
    await expect(name).toHaveValue('Edited')
    await expect(
        page.getByRole('textbox', { name: 'Updated member' }),
    ).toHaveValue('Grace')
    expect(loads).toBe(1)
})

test('a live field keeps focus through full renders of its loaded ancestors', async (context) => {
    const methods = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            methods.push(request.method)
            if (request.method === 'filament:load')
                return route.fulfill({ json: { result: loaded() } })
            const summary = {
                type: 'text',
                key: 'settings.summary',
                props: { content: request.state['members.ada.name'] },
            }
            return route.fulfill({
                json: { result: null, schema: [loaded(), summary] },
            })
        },
        { component: deferred, state },
    )

    const name = page.getByRole('textbox').first()
    await name.focus()
    await page.keyboard.press('End')
    for (const value of ['Ada!', 'Ada!!']) {
        await page.keyboard.type('!')
        await expect(page.getByText(value, { exact: true })).toBeVisible()
        await expect(name).toHaveValue(value)
        await expect(name).toBeFocused()
    }
    expect(methods).toEqual([
        'filament:load',
        'afterStateUpdated',
        'afterStateUpdated',
    ])
})

test('tabbing into a loaded section keeps focus when the previous field finishes a blur update', async (context) => {
    const first = surfaceField('settings')
    first.props.live = { onBlur: true }
    const second = {
        type: 'text-input',
        key: 'settings.details.email',
        props: { name: 'email', label: 'Email', type: 'text' },
    }
    const section = { ...details, schema: [second] }
    const placeholder = {
        ...details,
        lazyLoaded: { target: 'schema', fields: ['email'] },
    }
    const requests = []
    let update
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'filament:load')
                return route.fulfill({ json: { result: section } })
            update = route
        },
        { component: [first, placeholder], state: { name: '', email: '' } },
    )

    const email = page.getByRole('textbox', { name: 'Email' })
    await expect(email).toBeVisible()
    await page.getByRole('textbox', { name: 'Member name' }).fill('Ada')
    await page.keyboard.press('Tab')
    await expect(email).toBeFocused()
    await page.keyboard.type('ada')
    await expect.poll(() => !!update).toBe(true)
    const { loadedSchemas } = update.request().postDataJSON()
    await update.fulfill({
        json: {
            result: null,
            schema: [
                first,
                loadedSchemas?.includes(details.key) ? section : placeholder,
                { type: 'text', props: { content: 'Updated' } },
            ],
        },
    })
    await expect(page.getByText('Updated')).toBeVisible()
    await expect(email).toBeFocused()
    await page.keyboard.type('@example.org')
    await expect(email).toHaveValue('ada@example.org')
    expect(requests.map(({ loadedSchemas }) => loadedSchemas)).toEqual([
        undefined,
        [details.key],
    ])
})

test('a repeat submit keeps retained and preserved fields when a loaded section becomes lazy again', async (context) => {
    const field = (name, label) => ({
        type: 'text-input',
        key: `${details.key}.${name}`,
        props: { name: `brief.${name}`, label, type: 'text' },
    })
    const section = {
        ...details,
        schema: [
            field('summary', 'Summary'),
            {
                ...field('code', 'Code'),
                expressions: { type: { state: 'mode' } },
            },
            {
                ...field('private', 'Private'),
                hiddenWhen: { eq: [{ state: 'mode' }, { value: 'text' }] },
            },
        ],
    }
    const initial = {
        mode: 'text',
        members: [],
        'brief.summary': '',
        'brief.code': '',
        'brief.private': '',
    }
    const schema = [
        {
            type: 'text-input',
            key: 'settings.mode',
            props: { name: 'mode', label: 'Mode', type: 'text' },
        },
        {
            ...details,
            lazyLoaded: {
                target: 'schema',
                fields: [
                    'brief.summary',
                    'brief.code',
                    'brief.private',
                    'members',
                ],
            },
        },
        {
            type: 'button',
            key: 'settings.repeat',
            props: {
                label: 'Repeat',
                submit: true,
                resetFormAfterSubmit: ['brief', 'members'],
            },
        },
    ]
    const loads = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'filament:load') {
                loads.push(request.state)
                const members = repeater(request.state.members, {
                    root: details.key,
                })
                return route.fulfill({
                    json: {
                        result: {
                            ...section,
                            schema: [...section.schema, members],
                        },
                    },
                })
            }
            if (request.method === 'add') {
                const members = repeater(['a'], { root: details.key })
                return route.fulfill({
                    json: {
                        result: null,
                        state: { members: ['a'], 'members.a.name': '' },
                        nodes: { [members.key]: members },
                    },
                })
            }
            return route.fulfill({
                json: {
                    result: null,
                    submitted: { state: initial, schema },
                    actionSuccess: { preserve: { 'brief.private': 'hidden' } },
                },
            })
        },
        { component: schema, state: initial },
    )

    const summary = page.getByLabel('Summary')
    await summary.fill('Retain this')
    await page.getByRole('button', { name: 'Add member' }).click()
    const member = page.getByLabel('Member name')
    await member.fill('Ada')
    await page.getByLabel('Mode').fill('password')
    await expect(page.getByLabel('Code')).toHaveAttribute('type', 'password')
    await expect(page.getByLabel('Private')).toBeVisible()
    await page.getByLabel('Code').fill('secret')
    await page.getByRole('button', { name: 'Repeat', exact: true }).click()
    await expect.poll(() => loads.length).toBe(2)
    expect(loads[1]).toEqual({
        ...initial,
        'brief.summary': 'Retain this',
        'brief.code': 'secret',
        'brief.private': 'hidden',
        members: ['a'],
        'members.a.name': 'Ada',
    })
    await expect(member).toHaveValue('Ada')
    await expect(summary).toHaveValue('Retain this')
    await expect(page.getByLabel('Code')).toHaveValue('secret')
})

test('a mounted form sends only its own loaded schemas on writes', async (context) => {
    const owner = { ...details, key: 'editor.details' }
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (request.method === 'prepareSurface')
                return route.fulfill({
                    json: {
                        result: surfaceContent({ name: 'Ada' }, [
                            {
                                ...owner,
                                lazyLoaded: {
                                    target: 'schema',
                                    fields: ['name'],
                                },
                            },
                        ]),
                    },
                })
            if (request.method === 'readSurface')
                return route.fulfill({
                    json: {
                        result: {
                            result: {
                                ...owner,
                                schema: [surfaceField(owner.key)],
                            },
                        },
                    },
                })
            return route.fulfill({
                json: {
                    result: {
                        result: null,
                        errors: { name: 'Edit this name.' },
                    },
                },
            })
        },
        { component: modalButton('settings.edit'), state: {} },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    await expect(page.getByRole('textbox')).toHaveValue('Ada')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByText('Edit this name.').first()).toBeVisible()
    expect(requests.map(({ loadedSchemas }) => loadedSchemas)).toEqual([
        undefined,
        undefined,
        undefined,
    ])
    expect(requests[1].arguments.request.loadedSchemas).toBeUndefined()
    expect(requests[2].arguments.request.loadedSchemas).toEqual([owner.key])
})

test('a surface keeps the branch revealed by its opening binding mounted on writes', async (context) => {
    const owner = { ...details, key: 'editor.details' }
    const header = 'editor.details.other.afterHeader'
    const other = {
        type: 'section',
        key: 'editor.details.other',
        props: { heading: 'Other', collapsible: true, collapsed: true },
        lazyLoaded: { target: 'schema', fields: ['email'] },
        schema: [
            {
                type: 'slot',
                key: header,
                props: { slot: 'afterHeader' },
                schema: [surfaceField(header)],
            },
        ],
    }
    let write
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'prepareSurface')
                return route.fulfill({
                    json: {
                        result: {
                            ...surfaceContent({ name: '', email: '' }, [
                                { ...owner, schema: [other] },
                            ]),
                            fill: { editor: { name: { state: 'name' } } },
                        },
                    },
                })
            write = request.arguments.request
            return route.fulfill({
                json: {
                    result: {
                        result: null,
                        errors: { name: 'Edit this name.' },
                    },
                },
            })
        },
        {
            component: [surfaceField('settings'), modalButton('settings.edit')],
            state: { name: 'Ada' },
        },
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    await expect(page.getByRole('dialog').getByRole('textbox')).toHaveValue(
        'Ada',
    )
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(page.getByText('Edit this name.').first()).toBeVisible()
    expect(write.loadedSchemas).toEqual([owner.key, header])
})

test('a full form render can replace a loaded schema with a new lazy owner at the same key', async (context) => {
    let loads = 0
    const writes = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'filament:load') {
                if (++loads === 1)
                    return route.fulfill({ json: { result: loaded() } })
                return route.fulfill({
                    json: {
                        result: {
                            ...details,
                            schema: [
                                {
                                    type: 'text',
                                    props: { content: 'Replacement' },
                                },
                            ],
                        },
                    },
                })
            }
            writes.push(request.loadedSchemas)
            if (request.method === 'submit')
                return route.fulfill({
                    json: { result: null, formErrors: ['Check your changes.'] },
                })
            return route.fulfill({
                json: {
                    result: null,
                    schema: [{ ...details, lazyLoaded: { target: 'schema' } }],
                },
            })
        },
        { component: deferred, state },
    )

    await page.getByRole('textbox').first().fill('Edited')
    await expect(page.getByText('Replacement')).toBeVisible()
    await expect(page.getByRole('textbox')).toHaveCount(0)
    expect(loads).toBe(2)
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByText('Check your changes.')).toBeVisible()
    expect(writes).toEqual([[details.key], undefined])
})

test('a queued reorder in a lazy schema cannot target a replacement record', async (context) => {
    const release = Promise.withResolvers()
    context.after(() => release.resolve())
    const methods = []
    const page = await renderRepeater(
        context,
        async (route) => {
            const { method } = route.request().postDataJSON()
            methods.push(method)
            if (method === 'filament:load')
                return route.fulfill({ json: { result: loaded() } })
            await release.promise
            return route.fulfill({
                json: {
                    result: null,
                    state: {
                        'members.ada.id': 99,
                        'members.ada.name': 'Replacement',
                    },
                },
            })
        },
        { component: deferred, state },
    )

    await page.getByRole('textbox').first().fill('Edited')
    await expect.poll(() => methods).toContain('afterStateUpdated')
    await page
        .getByRole('button', { name: 'Move down item 1 of members' })
        .click()
    release.resolve()
    await expect(page.getByRole('textbox').first()).toHaveValue('Replacement')
    await expect(
        page.getByText('The list changed. Check the items and try again.'),
    ).toBeVisible()
    expect(methods).toEqual(['filament:load', 'afterStateUpdated'])
})
