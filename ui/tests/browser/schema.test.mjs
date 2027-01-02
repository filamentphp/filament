import { test } from 'node:test'
import { expect } from 'playwright/test'

import { confirmedButton, repeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

function field(name, label, live = null) {
    return {
        type: 'text-input',
        key: `settings.${name}`,
        props: { name, label, type: 'text', live },
    }
}

function details(columns) {
    return {
        type: 'section',
        key: 'settings.details',
        props: { heading: 'Details' },
        ...(columns && {
            schemaLayout: { columns: { lg: columns }, gap: 'compact' },
            columnSpan: { lg: 2 },
        }),
        schema: [field('first', 'First name'), field('last', 'Last name')],
    }
}

test('a create page submits once per draft, including while the redirect is pending', async (context) => {
    const state = { name: '', team: '' }
    const schema = [
        field('name', 'Project name'),
        field('team', 'Team'),
        {
            type: 'slot',
            props: { slot: 'footer' },
            schemaLayout: { alignment: 'start' },
            schema: [
                {
                    type: 'button',
                    key: 'settings.footer.repeat',
                    props: {
                        label: 'Create another',
                        submit: true,
                        arguments: { another: true },
                        resetFormAfterSubmit: [],
                    },
                },
                {
                    type: 'button',
                    key: 'settings.footer.cancel',
                    props: { label: 'Cancel', url: '/' },
                },
            ],
        },
    ]
    const repeat = Promise.withResolvers()
    context.after(() => repeat.resolve())
    const submissions = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state,
                    usesFreshDefaults: true,
                    submitActionLabel: 'Create',
                },
                schema,
            },
        ],
        async (request) => {
            submissions.push(request.arguments)
            if (request.arguments.another) await repeat.promise
            return {
                result: null,
                submitted: { state: { ...state, name: 'Next' }, schema },
                notifications: [{ title: `Created ${request.state.name}` }],
                actionSuccess: request.arguments.another
                    ? { preserve: { team: request.state.team } }
                    : { redirectUrl: '/projects/2' },
            }
        },
    )
    const name = page.getByLabel('Project name')
    const team = page.getByLabel('Team')
    await name.fill('Atlas')
    await team.fill('North')
    const create = page.getByRole('button', { name: 'Create', exact: true })
    const another = page.getByRole('button', { name: 'Create another' })
    const cancel = page.getByRole('link', { name: 'Cancel' })
    expect((await create.boundingBox()).x).toBeLessThan(
        (await another.boundingBox()).x,
    )
    expect((await another.boundingBox()).x).toBeLessThan(
        (await cancel.boundingBox()).x,
    )
    const bounds = await another.boundingBox()
    await another.click()
    await expect(another).toHaveAttribute('aria-busy', 'true')
    await expect(create).not.toHaveAttribute('aria-busy', 'true')
    await expect(create).toBeDisabled()
    const status = page.getByRole('status').filter({ hasText: 'Submitting…' })
    await expect(status).toHaveCSS('position', 'absolute')
    expect(await another.boundingBox()).toEqual(bounds)
    repeat.resolve()
    await expect(name).toHaveValue('Next')
    await expect(another).not.toHaveAttribute('aria-busy', 'true')
    await expect(name).toBeFocused()
    await expect(team).toHaveValue('North')
    const redirect = Promise.withResolvers()
    await page.route('**/projects/2', async (route) => {
        await redirect.promise
        await route.fulfill({ body: 'Beacon', contentType: 'text/html' })
    })
    await name.fill('Beacon')
    await page.evaluate(() => {
        window.addEventListener('pagehide', () => {
            sessionStorage.setItem(
                'lastDraft',
                JSON.stringify({
                    name: document.querySelector('input[name="name"]').value,
                    disabled: document
                        .querySelector('[data-fi-action="settings.submit"]')
                        .matches(':disabled, [aria-disabled="true"]'),
                    notified:
                        document.body.innerText.includes('Created Beacon'),
                }),
            )
        })
    })
    const navigation = page.waitForRequest('**/projects/2')
    await name.press('Enter', { noWaitAfter: true })
    await navigation
    await page.keyboard.press('Enter')
    redirect.resolve()
    await expect(page).toHaveURL(/\/projects\/2$/)
    const pending = await page.evaluate(() =>
        JSON.parse(sessionStorage.getItem('lastDraft')),
    )
    expect(pending).toEqual({ name: 'Beacon', disabled: true, notified: false })
    expect(submissions).toEqual([{ another: true }, {}])
})

test('a retryable create page sends a fresh request ID with each submission', async (context) => {
    const state = { name: '' }
    const schema = [field('name', 'Project name')]
    const submissions = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state,
                    requiresRequestId: true,
                    usesFreshDefaults: true,
                    submitActionLabel: 'Create',
                },
                schema,
            },
        ],
        (request) => {
            submissions.push(request.arguments)
            return request.state.name
                ? { result: null, submitted: { state, schema } }
                : { result: null, errors: { name: 'Enter a name.' } }
        },
    )
    const create = page.getByRole('button', { name: 'Create' })
    await create.click()
    await expect(page.getByText('Enter a name.')).toBeVisible()
    await page.getByLabel('Project name').fill('Atlas')
    await create.click()
    await expect(page.getByLabel('Project name')).toHaveValue('')
    expect(submissions).toEqual([
        { requestId: expect.any(String) },
        { requestId: expect.any(String) },
    ])
    expect(submissions[0].requestId).not.toBe(submissions[1].requestId)
})

test('a create page settles the saved draft when the redirect leaves the page open', async (context) => {
    const state = { name: '' }
    const schema = [field('name', 'Project name')]
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state,
                    usesFreshDefaults: true,
                    submitActionLabel: 'Create',
                },
                schema,
            },
        ],
        () => ({
            result: null,
            submitted: { state, schema },
            notifications: [{ title: 'Created Atlas' }],
            actionSuccess: { redirectUrl: '/projects/1' },
        }),
    )
    await page.clock.install()
    await page.route('**/projects/1', (route) => route.fulfill({ status: 204 }))
    const name = page.getByLabel('Project name')
    await name.fill('Atlas')
    const navigation = page.waitForResponse('**/projects/1')
    const create = page.getByRole('button', { name: 'Create' })
    await create.click()
    await navigation
    await expect(create).toBeDisabled()
    await page.clock.fastForward(16000)
    await expect(name).toHaveValue('')
    await expect(create).toBeEnabled()
    await expect(
        page.getByRole('region', { name: 'Notifications' }),
    ).toContainText('Created Atlas')
    expect(
        await page.evaluate(() =>
            sessionStorage.getItem('filament.notifications'),
        ),
    ).toBeNull()
})

test('embedded copies ignore the host action URL and direct form submission', async (context) => {
    const edit = {
        type: 'button',
        props: { label: 'Edit', action: { method: 'action', writing: true } },
    }
    const nodes = [
        confirmedButton(
            'review',
            { label: 'Review', openFromUrl: true },
            { props: { heading: 'Review?' } },
        ),
        { type: 'action-group', props: { label: 'Changes' }, schema: [edit] },
        {
            type: 'action-group',
            props: { label: 'More' },
            schema: [
                edit,
                {
                    type: 'button',
                    props: { label: 'Details', url: '/details' },
                },
            ],
        },
        {
            type: 'form',
            key: 'settings',
            props: {
                state: { country: 'UK' },
                submitDirectly: true,
                submitActionLabel: 'Save',
            },
            schema: [
                field('country', 'Country'),
                {
                    type: 'file-upload',
                    key: 'settings.file',
                    props: { name: 'file', label: 'File' },
                },
            ],
        },
    ]
    const props = { nodes, url: '/_schemas/directory' }
    const requests = []
    const page = await schemaPage(
        context,
        [
            { type: 'embedded', key: 'one', props },
            { type: 'embedded', key: 'two', props },
        ],
        undefined,
        async (page) => {
            await page.addInitScript(() =>
                history.replaceState(null, '', '?action=review'),
            )
            await page.route('**/_schemas/directory', (route) => {
                requests.push(route.request().method())
                return route.fulfill({ status: 403 })
            })
        },
    )
    const countries = page.getByRole('textbox', { name: 'Country' })
    await expect(countries).toHaveCount(2)
    await countries.first().press('Enter')
    await expect(page.getByRole('button', { name: /Review|Save/ })).toHaveCount(
        0,
    )
    await expect(page.locator('form[action]')).toHaveCount(0)
    await expect(page.locator('input[type=file]')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Changes' })).toHaveCount(0)
    await page.getByRole('button', { name: 'More' }).first().click()
    await expect(page.getByRole('menuitem', { name: 'Details' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Edit' })).toHaveCount(0)
    expect(requests).toEqual([])
})

test('a search uses only its embedded copy’s draft and cannot submit it', async (context) => {
    const nodes = [
        {
            type: 'form',
            key: 'settings',
            props: {
                state: { country: 'UK', owner: null },
                submitActionLabel: 'Save',
            },
            schema: [
                field('country', 'Country', { onBlur: false, debounce: 0 }),
                {
                    type: 'select',
                    key: 'settings.owner',
                    props: {
                        name: 'owner',
                        label: 'Owner',
                        options: [],
                        searchable: true,
                        searchesServer: true,
                        searchDebounce: 0,
                    },
                },
            ],
        },
    ]
    const props = { nodes, url: '/_schemas/directory?team=north' }
    const page = await schemaPage(context, [
        { type: 'embedded', key: 'one', props },
        { type: 'embedded', key: 'two', props },
    ])
    const requests = []
    await page.route('**/_schemas/directory?team=north', (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        return route.fulfill({
            json: {
                result: [
                    { value: '1', label: `Ada in ${request.state.country}` },
                ],
            },
        })
    })
    const countries = page.getByRole('textbox', { name: 'Country' })
    await countries.last().fill('France')
    await countries.last().press('Enter')
    await expect(page.getByRole('button', { name: 'Save' })).toHaveCount(0)
    const owners = page.getByRole('combobox', { name: 'Owner', exact: true })
    await expect(owners).toHaveCount(2)
    for (const [owner, country] of [
        [owners.last(), 'France'],
        [owners.first(), 'UK'],
    ]) {
        await owner.press('Enter')
        await expect(owner).toHaveAttribute('aria-expanded', 'true')
        const search = page.getByRole('combobox', {
            name: 'Search owner',
            expanded: true,
        })
        await expect(search).toBeFocused()
        await search.fill('Ada')
        await expect(
            page.getByRole('option', { name: `Ada in ${country}` }),
        ).toBeVisible()
        await search.press('Escape')
        await expect(owner).toHaveAttribute('aria-expanded', 'false')
        await expect(page.getByRole('listbox')).toHaveCount(0)
        await expect(owner).toBeFocused()
    }
    expect(requests.map((request) => request.method)).toEqual([
        'search',
        'search',
    ])
})

for (const failure of ['csrf', 'expired', 'forbidden']) {
    test(`a protected form distinguishes ${failure} from lost record access`, async (context) => {
        const page = await schemaPage(context, [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: { name: 'Original' },
                    submitActionLabel: 'Save',
                    editBaseline: 'baseline',
                },
                schema: [field('name', 'Name')],
            },
        ])
        await page.route('http://filament.test/', (route) =>
            route.fulfill({
                status: failure === 'expired' ? 419 : 403,
                headers:
                    failure === 'csrf'
                        ? { 'X-CSRF-Error': 'token-mismatch' }
                        : {},
                json: {},
            }),
        )
        await page.getByLabel('Name', { exact: true }).fill('My draft')
        await page.getByRole('button', { name: 'Save', exact: true }).click()

        if (failure === 'forbidden') {
            await expect(
                page.getByText('Record unavailable', { exact: true }),
            ).toBeVisible()
            await expect(page.getByLabel('Name', { exact: true })).toHaveCount(
                0,
            )
        } else {
            await expect(page.getByRole('alert')).toContainText(
                'This page has expired. Reload it to continue.',
            )
            await expect(page.getByLabel('Name', { exact: true })).toHaveValue(
                'My draft',
            )
            await expect(
                page.getByText('Record unavailable', { exact: true }),
            ).toHaveCount(0)
        }
    })
}

for (const live of [null, { onBlur: false, debounce: 1 }, { onBlur: true }]) {
    test(`a hidden input binds input events to nested state with live=${JSON.stringify(live)}`, async (context) => {
        const calls = []
        const page = await schemaPage(
            context,
            [
                {
                    type: 'form',
                    key: 'settings',
                    props: {
                        state: { 'meta.token': 'initial', name: 'Ada' },
                        submitActionLabel: 'Save',
                    },
                    schema: [
                        field('name', 'Name'),
                        {
                            type: 'section',
                            props: { heading: 'Metadata' },
                            schema: [
                                {
                                    type: 'hidden',
                                    key: 'settings.meta.token',
                                    props: { name: 'meta.token', live },
                                },
                            ],
                        },
                    ],
                },
            ],
            (request) => {
                calls.push(request)
                return request.method === 'submit'
                    ? {
                          result: null,
                          errors: { 'meta.token': 'The token is invalid.' },
                      }
                    : { result: null }
            },
        )
        const input = page.locator('input[type=hidden][name="meta.token"]')
        await expect(input).toHaveValue('initial')
        await input.evaluate((input) => {
            input.value = 'unbound'
            input.dispatchEvent(new Event('change', { bubbles: true }))
        })
        await page.getByRole('button', { name: 'Save' }).click()
        await expect.poll(() => calls.length).toBe(1)
        expect(calls[0].state['meta.token']).toBe('initial')
        await expect(page.getByRole('alert')).toHaveText(
            'The token is invalid.',
        )

        await input.evaluate((input) => {
            input.value = 'edited'
            input.dispatchEvent(new Event('input', { bubbles: true }))
        })
        if (live?.onBlur) {
            await page.waitForTimeout(350)
            expect(calls).toHaveLength(1)
            await input.dispatchEvent('focusout')
        }
        if (live) {
            await expect.poll(() => calls.length).toBe(2)
            expect(calls[1]).toMatchObject({
                method: 'afterStateUpdated',
                state: { 'meta.token': 'edited', name: 'Ada' },
                updated: ['meta.token'],
                old: { 'meta.token': 'initial' },
            })
        }
        await page.getByRole('button', { name: 'Save' }).click()
        await expect.poll(() => calls.length).toBe(live ? 3 : 2)
        expect(calls.at(-1)).toMatchObject({
            method: 'submit',
            state: { 'meta.token': 'edited', name: 'Ada' },
        })
        await expect(page.getByLabel('Name')).toHaveValue('Ada')
    })
}

test('a `checkbox` updates a `simple-header` and sends booleans through a regular form', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { weekly: true }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'simple-header',
                        props: { heading: 'Notifications', logo: false },
                        schema: [
                            {
                                type: 'text',
                                props: {
                                    content: 'A summary arrives on Fridays.',
                                },
                                hiddenWhen: { not: { state: 'weekly' } },
                            },
                        ],
                    },
                    {
                        type: 'checkbox',
                        key: 'settings.weekly',
                        props: {
                            name: 'weekly',
                            label: 'Weekly summary',
                            inline: true,
                            helperText: 'Delivered by email.',
                            extraInputAttributes: { id: 'summary' },
                            live: { onBlur: false, debounce: null },
                        },
                    },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            return request.method === 'submit'
                ? { result: null, errors: { weekly: 'Keep this enabled.' } }
                : { result: null }
        },
    )
    const checkbox = page.getByRole('checkbox', { name: 'Weekly summary' })
    await expect(checkbox).toBeChecked()
    await expect(checkbox).toHaveAttribute('id', 'summary')
    await expect(checkbox).toHaveAccessibleDescription('Delivered by email.')
    const subheading = page.getByText('A summary arrives on Fridays.')
    await expect(subheading).toBeVisible()
    await page.getByText('Weekly summary').click()
    await expect(checkbox).not.toBeChecked()
    await expect(subheading).toHaveCount(0)
    await expect.poll(() => calls.length).toBe(1)
    expect(calls[0]).toMatchObject({
        method: 'afterStateUpdated',
        state: { weekly: false },
    })
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(checkbox).toBeFocused()
    await expect(checkbox).toHaveAccessibleDescription(
        'Delivered by email. Keep this enabled.',
    )
    await checkbox.press('Space')
    await expect(subheading).toBeVisible()
    await expect.poll(() => calls.length).toBe(3)
    expect(calls[2]).toMatchObject({
        method: 'afterStateUpdated',
        state: { weekly: true },
    })
})

test('custom types reuse built-in conversion, empty slots and schema visibility', async (context) => {
    const members = repeater([])
    members.type = 'members'
    members.schema.push({
        type: 'slot',
        props: { slot: 'addButton' },
        schema: [],
    })
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: { mode: 'text', amount: '12.5', members: [] },
                    submitActionLabel: 'Save',
                },
                schema: [
                    field('mode', 'Mode'),
                    {
                        ...field('amount', 'Amount'),
                        type: 'amount',
                        expressions: { type: { state: 'mode' } },
                    },
                    members,
                    {
                        type: 'summary',
                        props: {},
                        schema: [
                            {
                                type: 'button',
                                key: 'settings.preview',
                                props: {
                                    label: 'Preview',
                                    hiddenTrigger: true,
                                },
                            },
                            {
                                type: 'group',
                                props: {},
                                schema: [
                                    {
                                        type: 'text',
                                        props: { content: 'Numeric details' },
                                        hiddenWhen: {
                                            eq: [
                                                { state: 'mode' },
                                                { value: 'text' },
                                            ],
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )

    await expect(page.getByText('No details')).toBeVisible()
    await expect(page.getByRole('group', { name: 'Members' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Add member' })).toHaveCount(
        0,
    )
    await page.getByLabel('Mode').fill('numeric')
    await expect(page.getByText('Numeric details')).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => calls[0]?.state.amount).toBe(12.5)
})

test('a custom rating field focuses the selected star and sends one update on leaving the group', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { rating: 2 }, submitActionLabel: 'Save' },
                schema: [
                    {
                        type: 'rating',
                        key: 'settings.rating',
                        props: {
                            name: 'rating',
                            label: 'Rating',
                            stars: 5,
                            autofocus: true,
                            helperText: 'Choose a star.',
                            hiddenLabel: true,
                            inlineLabel: true,
                            hintIcon: 'heroicon-o-information-circle',
                            hintIconTooltip: 'Rate your last visit.',
                            extraInputAttributes: {
                                id: 'score',
                                'aria-describedby': 'quality',
                            },
                            live: { onBlur: true },
                        },
                        schema: [
                            {
                                type: 'slot',
                                props: { slot: 'aboveContent' },
                                schema: [
                                    {
                                        type: 'text',
                                        props: {
                                            content: 'Service quality',
                                            extraAttributes: { id: 'quality' },
                                        },
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        ],
        (request) => {
            calls.push(request)
            return request.method === 'submit'
                ? { result: null, errors: { rating: 'Choose another rating.' } }
                : { result: null }
        },
    )
    const group = page.getByRole('group', { name: 'Rating' })
    await expect(group.getByText('Service quality')).toBeVisible()
    await expect(
        group.getByRole('radio', { name: '2 of 5 stars' }),
    ).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('ArrowRight')
    const fourth = group.getByRole('radio', { name: '4 of 5 stars' })
    await expect(fourth).toBeChecked()
    await expect(group.locator('#score')).toBeFocused()
    expect(calls).toHaveLength(0)
    await page.keyboard.press('Shift+Tab')
    await expect(page.getByRole('tooltip')).toHaveText('Rate your last visit.')
    await expect.poll(() => calls.length).toBe(1)
    expect(calls[0]).toMatchObject({
        method: 'afterStateUpdated',
        state: { rating: 4 },
    })
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(fourth).toHaveAttribute('aria-invalid', 'true')
    await expect(fourth).toHaveAccessibleDescription(
        'Service quality Choose a star. Choose another rating.',
    )
})

test('field descriptions include explicit instructions and errors, never nested controls', async (context) => {
    const schema = [
        'text',
        'password',
        'numeric',
        'select',
        'enhanced',
        'multiple',
        'search',
    ].map((name, index) => ({
        type: index < 3 ? 'text-input' : 'select',
        key: `settings.${name}`,
        props: {
            name,
            label: name,
            type: name,
            revealable: name === 'password',
            native: name !== 'enhanced',
            multiple: name === 'multiple' || name === 'search',
            searchable: name === 'search',
            options: [{ value: 'one', label: 'One' }],
            helperText: 'Helper',
            hiddenLabel: true,
            hint: 'Hint',
            extraInputAttributes: {
                id: `control-${name}`,
                'aria-describedby': 'instructions instructions',
                value: 'Replaced',
                disabled: true,
                required: true,
                onClick: 'ignored',
            },
        },
    }))
    schema[0].schema = [
        {
            type: 'slot',
            props: { slot: 'belowLabel' },
            schema: [
                {
                    type: 'text',
                    props: {
                        content: 'A & <b>B</b>',
                        extraAttributes: { id: 'instructions' },
                    },
                },
                field('child', 'Separate field'),
            ],
        },
    ]
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { text: 'Draft' }, submitActionLabel: 'Save' },
                schema,
            },
        ],
        () => ({
            result: null,
            errors: Object.fromEntries([
                ...schema.map(({ props }) => [props.name, 'Invalid']),
                ['child', 'Separate error'],
            ]),
        }),
    )
    const check = async (invalid) => {
        for (const {
            props: { name },
        } of schema) {
            const control = page.locator(`#control-${name}`)
            await expect(control).toBeEnabled()
            await expect(control).not.toHaveAttribute('required')
            await expect(control).toHaveAccessibleName(name)
            await expect(control).toHaveAccessibleDescription(
                invalid ? 'A & <b>B</b> Helper Invalid' : 'A & <b>B</b> Helper',
            )
        }
    }
    await check(false)
    await expect(page.locator('#control-text')).toHaveValue('Draft')
    await page.getByRole('button', { name: 'Save' }).click()
    await check(true)
    await expect(page.getByLabel('Separate field')).toHaveAccessibleDescription(
        'Separate error',
    )
})

test('repeated IDs and local references follow the item while global references stay unchanged', async (context) => {
    const members = repeater(['one', 'two'])
    members.props.extraInputAttributes = {
        id: 'add-member',
        'data-add': 'yes',
        'aria-describedby': 'global',
    }
    members.props.extraAttributes = { class: 'outer' }
    members.props.extraFieldWrapperAttributes = { class: 'wrapper' }
    const guests = repeater([], {
        name: 'guests',
        label: 'Guests',
        addable: false,
    })
    guests.props.helperText = 'No invitations.'
    guests.props.extraInputAttributes = {
        id: 'guests',
        'aria-describedby': 'global',
    }
    for (const row of members.schema) {
        row.schema[0].props.extraInputAttributes = {
            id: 'member',
            'aria-describedby': 'note global',
        }
        row.schema[0].schema = [
            {
                type: 'slot',
                props: { slot: 'suffixActions' },
                schema: [
                    {
                        type: 'action-group',
                        props: {
                            label: 'Tools',
                            extraDropdownAttributes: {
                                id: 'tools',
                                'aria-describedby': 'note',
                            },
                        },
                        schema: [{ type: 'button', props: { label: 'Edit' } }],
                    },
                ],
            },
        ]
        row.schema.push({
            type: 'text',
            props: { content: row.props.item, extraAttributes: { id: 'note' } },
        })
    }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: {
                state: { members: ['one', 'two'], guests: [] },
                extraAttributes: { name: 'directory' },
            },
            schema: [
                {
                    type: 'text',
                    props: {
                        content: 'All',
                        extraAttributes: { id: 'global' },
                    },
                },
                members,
                guests,
            ],
        },
    ])
    const controls = page
        .locator('form[name=directory]')
        .getByLabel('Member name')
    await expect(controls.first()).toHaveAccessibleDescription('one All')
    await expect(controls.last()).toHaveAccessibleDescription('two All')
    expect(await controls.first().getAttribute('id')).not.toBe(
        await controls.last().getAttribute('id'),
    )
    for (const [index, item] of ['one', 'two'].entries()) {
        await page.getByRole('button', { name: 'Tools' }).nth(index).click()
        const menu = page.getByRole('menu')
        await expect(menu).toHaveAccessibleDescription(item)
        await expect(menu).not.toHaveAttribute('id', 'tools')
        await page.keyboard.press('Escape')
    }
    await expect(
        page.locator('.outer.wrapper #add-member[data-add=yes]'),
    ).toHaveAccessibleDescription('All')
    await expect(page.locator('fieldset#guests')).toHaveAccessibleDescription(
        'All No invitations.',
    )
})

test('affix actions run inside the input wrapper with the current form state', async (context) => {
    const calls = []
    const inputs = ['text', 'password', 'integer'].map((type) => ({
        ...field(type, type),
        props: {
            name: type,
            label: type,
            type,
            revealable: type === 'password',
            copyable: true,
        },
    }))
    const choices = ['category', 'tags', 'topics'].map((name) => ({
        type: 'select',
        key: `settings.${name}`,
        props: {
            name,
            label: name,
            multiple: name !== 'category',
            searchable: name === 'topics',
            prefix: `Choose ${name}`,
            options: [{ value: 'one', label: 'One' }],
        },
    }))
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: {
                        text: 'Ada',
                        password: 'example',
                        integer: 2,
                        category: 'one',
                        tags: [],
                        topics: [],
                    },
                },
                schema: [...inputs, ...choices].map((control) => ({
                    ...control,
                    schema: ['prefixActions', 'suffixActions'].map((slot) => ({
                        type: 'slot',
                        key: `${control.key}.@${slot}`,
                        props: { slot },
                        schema: [
                            {
                                type: 'button',
                                key: `${control.key}.@${slot}.inspect`,
                                hiddenWhen: {
                                    eq: [{ state: 'text' }, { value: 'Ada' }],
                                },
                                props: {
                                    label: `Inspect ${control.props.name} ${slot}`,
                                    actionName: 'inspect',
                                    trigger: 'iconButton',
                                    size: 'sm',
                                    icon: 'heroicon-magnifying-glass',
                                    action: {
                                        method: 'action',
                                        writing: false,
                                    },
                                },
                            },
                            {
                                type: 'button',
                                key: `${control.key}.@${slot}.edit`,
                                props: {
                                    label: 'Edit',
                                    trigger: 'iconButton',
                                    size: 'sm',
                                    icon: 'heroicon-pencil',
                                },
                            },
                        ],
                    })),
                })),
            },
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )

    await expect(page.getByRole('button', { name: /^Inspect / })).toHaveCount(0)
    await page.getByRole('textbox', { name: 'text', exact: true }).fill('Grace')
    for (const { props } of choices) {
        await page.getByText(props.prefix).click()
        await expect(
            page.getByRole('combobox', { name: props.label }),
        ).toBeFocused()
    }
    for (const control of [...inputs, ...choices]) {
        const name = control.props.name
        for (const side of ['prefix', 'suffix']) {
            const button = page
                .locator(`.fi-input-wrp-${side}`)
                .getByRole('button', { name: `Inspect ${name} ${side}Actions` })
            await button.focus()
            await page.keyboard.press('Enter')
            await expect
                .poll(() => calls.at(-1)?.component)
                .toBe(`${control.key}.@${side}Actions.inspect`)
            expect(calls.at(-1).state.text).toBe('Grace')
            await expect(page.getByRole('listbox')).toHaveCount(0)
        }
    }

    await page.getByRole('button', { name: 'Show password' }).click()
    for (const [name, builtins] of Object.entries({
        text: ['Copy text'],
        password: ['Show password', 'Copy password'],
        integer: ['Decrease integer', 'Increase integer', 'Copy integer'],
    })) {
        const buttons = page
            .locator('.fi-input-wrp-suffix')
            .filter({
                has: page.getByRole('button', {
                    name: `Inspect ${name} suffixActions`,
                }),
            })
            .getByRole('button')
        const labels = [`Inspect ${name} suffixActions`, 'Edit', ...builtins]
        await expect(buttons).toHaveCount(labels.length)
        for (const [index, label] of labels.entries()) {
            await expect(buttons.nth(index)).toHaveAccessibleName(label)
        }
    }
    await page.getByRole('button', { name: 'Increase integer' }).click()
    await expect(page.getByRole('textbox', { name: 'integer' })).toHaveValue(
        '3',
    )
    expect(calls.map(({ method }) => method)).toEqual(Array(12).fill('action'))
})

test('field controls preserve acronyms and internal capitals in their accessible names', async (context) => {
    for (const [label, sentenceLabel] of [
        ['API keys', 'API keys'],
        ['Contract ID', 'contract ID'],
        ['AⅠ', 'AⅠ'],
    ]) {
        const page = await schemaPage(context, [
            {
                type: 'form',
                key: 'settings',
                props: {
                    state: {
                        count: 2,
                        choice: 'one',
                        members: ['ada', 'grace'],
                    },
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'settings.count',
                        props: {
                            name: 'count',
                            label,
                            type: 'integer',
                            copyable: true,
                        },
                    },
                    {
                        type: 'select',
                        key: 'settings.choice',
                        props: {
                            name: 'choice',
                            label,
                            searchable: true,
                            options: [{ value: 'one', label: 'One' }],
                        },
                    },
                    repeater(['ada', 'grace'], {
                        label,
                        addActionLabel: '',
                        addBetween: true,
                    }),
                ],
            },
        ])

        for (const name of [
            `Increase ${sentenceLabel}`,
            `Decrease ${sentenceLabel}`,
            `Copy ${sentenceLabel}`,
            `Clear ${sentenceLabel}`,
            `Add to ${sentenceLabel}`,
            `Delete item 1 of ${sentenceLabel}`,
            `Insert between items 1 and 2 of ${sentenceLabel}`,
        ]) {
            await expect(
                page.getByRole('button', { name, exact: true }),
            ).toHaveCount(1)
        }
        await page.getByRole('combobox', { name: label, exact: true }).click()
        await expect(
            page.getByLabel(`Search ${sentenceLabel}`, { exact: true }),
        ).toBeVisible()
        await page.close()
    }
})

test('schema grids isolate nested defaults, render raw children and reset partial layout without resetting form state', async (context) => {
    const prototypeNames = ['constructor', 'toString', '__proto__']
    const fields = [
        field('mode', 'Mode', { onBlur: true }),
        details(3),
        ...prototypeNames.map((name) => field(name, `Field ${name}`)),
    ]
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                schemaLayout: { columns: { lg: 2 } },
                props: {
                    submitActionLabel: 'Save',
                    state: { mode: 'wide', first: 'Ada', last: 'Lovelace' },
                },
                schema: fields,
            },
            {
                type: 'section',
                props: { heading: 'One-column default' },
                schema: [
                    { type: 'text', props: { content: 'First default child' } },
                    {
                        type: 'text',
                        props: { content: 'Second default child' },
                    },
                    {
                        type: 'raw',
                        props: {},
                        schemaLayout: { columns: { lg: 2 } },
                        schema: [
                            {
                                type: 'text',
                                props: { content: 'First raw child' },
                            },
                            {
                                type: 'text',
                                props: { content: 'Second raw child' },
                            },
                        ],
                    },
                ],
            },
        ],
        () => ({ result: null, nodes: { 'settings.details': details() } }),
    )

    const mode = page.getByRole('textbox', { name: 'Mode', exact: true })
    const first = page.getByRole('textbox', { name: 'First name', exact: true })
    const last = page.getByRole('textbox', { name: 'Last name', exact: true })
    const defaultFirst = page.getByText('First default child', { exact: true })
    const defaultSecond = page.getByText('Second default child', {
        exact: true,
    })
    const rawFirst = page.getByText('First raw child', { exact: true })
    const rawSecond = page.getByText('Second raw child', { exact: true })
    const position = (locator) => locator.boundingBox()

    await expect(first).toHaveValue('Ada')
    const section = page.getByRole('region', { name: 'Details' })
    const form = page.locator('form')
    expect((await position(section)).width).toBe((await position(form)).width)
    await expect
        .poll(
            async () => (await position(first)).y === (await position(last)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(defaultSecond)).y >
                (await position(defaultFirst)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(defaultFirst)).x > (await position(mode)).x,
        )
        .toBe(true)

    await page.setViewportSize({ width: 1023, height: 900 })
    await expect
        .poll(async () => (await position(last)).y > (await position(first)).y)
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(rawSecond)).y > (await position(rawFirst)).y,
        )
        .toBe(true)
    await page.setViewportSize({ width: 1024, height: 900 })
    await expect
        .poll(
            async () => (await position(first)).y === (await position(last)).y,
        )
        .toBe(true)
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)

    for (const name of prototypeNames) {
        const control = page.getByRole('textbox', {
            name: `Field ${name}`,
            exact: true,
        })
        await expect(control).toHaveValue('')
        await expect(control).not.toHaveAttribute('aria-invalid', 'true')
        await control.fill(`Own ${name}`)
    }

    await first.fill('Grace')
    await mode.fill('narrow')
    const response = page.waitForResponse(
        (response) => response.request().method() === 'POST',
    )
    await mode.press('Tab')
    const update = await response
    for (const name of prototypeNames) {
        expect(update.request().postDataJSON().state[name]).toBe(`Own ${name}`)
        await expect(
            page.getByRole('textbox', { name: `Field ${name}`, exact: true }),
        ).toHaveValue(`Own ${name}`)
    }
    await expect
        .poll(async () => (await position(last)).y > (await position(first)).y)
        .toBe(true)
    await expect(first).toHaveValue('Grace')
    await expect(last).toHaveValue('Lovelace')
    await expect(first).toBeFocused()
    expect((await position(section)).width).toBeLessThan(
        (await position(form)).width / 2,
    )
    await expect
        .poll(
            async () =>
                (await position(rawFirst)).y === (await position(rawSecond)).y,
        )
        .toBe(true)
})

test('responsive spans follow the immediate grid without changing contact field order', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { submitActionLabel: 'Save', state: {} },
            columnSpan: { default: 'full' },
            schemaLayout: { columns: { sm: 2 }, gap: 'none' },
            schema: [
                {
                    type: 'raw',
                    props: {},
                    columnSpan: { default: 3 },
                    schemaLayout: {
                        columns: { md: 2, xl: 4, '2xl': 3 },
                        gap: 'compact',
                    },
                    schema: [
                        field('first', 'First name'),
                        { type: 'text', props: {}, hidden: true },
                        { type: 'metadata', props: {} },
                        field('last', 'Last name'),
                        {
                            ...field('email', 'Email'),
                            columnSpan: { default: 'full', xl: 2 },
                        },
                    ],
                },
                field('city', 'City'),
                field('country', 'Country'),
            ],
        },
    ])

    const [first, last, email, city, country] = [
        'First name',
        'Last name',
        'Email',
        'City',
        'Country',
    ].map((name) => page.getByRole('textbox', { name, exact: true }))
    await first.fill('Grace')
    for (const width of [390, 640, 767, 768, 1024, 1280, 1536]) {
        await page.setViewportSize({ width, height: 900 })
        const [firstBox, lastBox, emailBox, cityBox, countryBox] =
            await Promise.all(
                [first, last, email, city, country].map((control) =>
                    control.boundingBox(),
                ),
            )
        const formWidth = (await page.locator('form').boundingBox()).width
        expect(formWidth).toBe(
            (await page.getByRole('main').boundingBox()).width,
        )
        expect(cityBox.y === countryBox.y).toBe(width >= 640)
        if (width >= 640)
            expect(countryBox.x - cityBox.x).toBeCloseTo(cityBox.width, 1)
        expect(firstBox.y === lastBox.y).toBe(width >= 768)
        if (width >= 768)
            expect(lastBox.x - firstBox.x - firstBox.width).toBeCloseTo(12, 1)
        expect(emailBox.y === firstBox.y).toBe(width === 1280)
        expect(emailBox.width).toBeCloseTo(
            width < 1280 ? formWidth : 2 * firstBox.width + 12,
            1,
        )
        await expect(first).toBeFocused()
    }

    await page.evaluate(() => {
        document.documentElement.dir = 'rtl'
    })
    expect((await first.boundingBox()).x).toBeGreaterThan(
        (await last.boundingBox()).x,
    )
    await expect(first).toHaveValue('Grace')
    for (const control of [
        last,
        email,
        city,
        country,
        page.getByRole('button', { name: 'Save' }),
    ]) {
        await page.keyboard.press('Tab')
        await expect(control).toBeFocused()
    }
    await checkAccessibility(page)
})

test('a query container fills the available width in a centered schema', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { state: {}, submitActionLabel: null },
            schemaLayout: { alignment: 'center' },
            schema: [
                {
                    type: 'grid',
                    props: {},
                    gridContainer: true,
                    schemaLayout: { columns: { '@md': 2 }, gap: 'none' },
                    schema: [field('city', 'City'), field('region', 'Region')],
                },
            ],
        },
    ])
    for (const width of [447, 448]) {
        await page.locator('form').evaluate((form, width) => {
            form.style.width = `${width}px`
        }, width)
        expect((await page.getByLabel('City').boundingBox()).width).toBe(
            width === 447 ? 447 : 224,
        )
    }
})

test('hidden inputs stay mounted without reserving a group cell', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { state: { token: 'saved' }, submitActionLabel: 'Save' },
            schemaLayout: { columns: { default: 2 } },
            schema: [
                {
                    type: 'group',
                    props: {},
                    schema: [
                        {
                            type: 'hidden',
                            key: 'settings.token',
                            props: { name: 'token' },
                        },
                        {
                            ...field('extra', 'Extra'),
                            hiddenWhen: { filled: { state: 'name' } },
                        },
                    ],
                },
                field('name', 'Name'),
                field('city', 'City'),
            ],
        },
    ])
    const name = page.getByLabel('Name')
    const city = page.getByLabel('City')
    expect((await city.boundingBox()).y).toBeGreaterThan(
        (await name.boundingBox()).y,
    )
    await name.fill('Ada')
    await expect(page.getByLabel('Extra')).toHaveCount(0)
    expect((await city.boundingBox()).y).toBe((await name.boundingBox()).y)
    expect(
        await page
            .locator('form')
            .evaluate((form) => new FormData(form).get('token')),
    ).toBe('saved')
})

test('nested grids use the nearest container, clamp placement and keep keyboard order', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            columnSpan: { default: 'full' },
            props: { submitActionLabel: 'Save', state: {} },
            gridContainer: true,
            schemaLayout: { columns: { '@md': 2 }, gap: 'none' },
            schema: [
                {
                    type: 'grid',
                    props: {},
                    gridContainer: true,
                    schemaLayout: {
                        columns: { '@md': 3, '!@md': 5 },
                        gap: 'none',
                    },
                    schema: [
                        {
                            ...field('first', 'First name'),
                            columnStart: { '@md': 2 },
                            columnSpan: { default: 4 },
                        },
                        {
                            ...field('last', 'Last name'),
                            columnOrder: { '@md': -1 },
                        },
                        {
                            ...field('email', 'Email'),
                            columnStart: { default: 9 },
                        },
                    ],
                },
            ],
        },
    ])
    const first = page.getByLabel('First name')
    const last = page.getByLabel('Last name')
    const email = page.getByLabel('Email')
    await first.fill('Ada')
    for (const width of [894, 896, 894]) {
        await page.locator('form').evaluate((form, width) => {
            form.style.width = `${width}px`
        }, width)
        const [firstBox, lastBox, emailBox] = await Promise.all(
            [first, last, email].map((input) => input.boundingBox()),
        )
        if (width === 894) {
            expect(firstBox.width).toBe(447)
            expect(lastBox.y).toBeGreaterThan(firstBox.y)
            expect(emailBox.x).toBe(firstBox.x)
        } else {
            expect(firstBox.width).toBeCloseTo((448 * 2) / 3, 1)
            expect(lastBox.y).toBe(firstBox.y)
            expect(lastBox.x).toBeLessThan(firstBox.x)
            expect(emailBox.x + emailBox.width).toBeCloseTo(
                firstBox.x + firstBox.width,
                1,
            )
            await first.press('Tab')
            await expect(last).toBeFocused()
            await last.press('Tab')
            await expect(email).toBeFocused()
        }
    }
    await expect(first).toHaveValue('Ada')
})

test('a custom field reflows with form state without losing its value, focus or identity', async (context) => {
    const filled = { filled: { state: 'amount' } }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { submitActionLabel: 'Save', state: {} },
            schema: [
                {
                    type: 'group',
                    props: { extraAttributes: { id: 'prices' } },
                    schemaLayout: {
                        columns: [
                            { default: 2 },
                            {
                                if: [
                                    filled,
                                    { value: { md: 3 } },
                                    { value: { md: 2 } },
                                ],
                            },
                        ],
                        gap: 'none',
                    },
                    schema: [
                        {
                            ...field('amount', 'Amount'),
                            type: 'amount',
                            columnStart: [
                                { md: 2 },
                                {
                                    if: [
                                        filled,
                                        { value: { md: null } },
                                        { value: { md: 2 } },
                                    ],
                                },
                            ],
                            columnSpan: [
                                {
                                    if: [
                                        filled,
                                        { value: { default: 'full' } },
                                        { value: { default: 1 } },
                                    ],
                                },
                            ],
                        },
                        {
                            ...field('currency', 'Currency'),
                            hiddenWhen: filled,
                        },
                        field('tax', 'Tax'),
                    ],
                },
            ],
        },
    ])
    const amount = page.getByLabel('Amount')
    const original = await amount.elementHandle()
    const width = (await page.locator('#prices').boundingBox()).width
    await expect(amount).toHaveValue('')
    expect((await amount.boundingBox()).x).toBeGreaterThan(
        (await page.locator('#prices').boundingBox()).x,
    )
    expect((await amount.boundingBox()).width).toBeCloseTo(width / 2, 1)
    await amount.fill('45')
    await expect(page.getByLabel('Currency')).toHaveCount(0)
    expect((await amount.boundingBox()).width).toBe(width)
    expect((await page.getByLabel('Tax').boundingBox()).width).toBeCloseTo(
        width / 3,
        1,
    )
    expect(
        await original.evaluate((input) => input === document.activeElement),
    ).toBe(true)
    await expect(amount).toHaveValue('45')
    await amount.clear()
    await expect(page.getByLabel('Currency')).toBeVisible()
    expect((await amount.boundingBox()).width).toBeCloseTo(width / 2, 1)
})

test('only titled sections advance the heading level through nested layouts', async (context) => {
    const section = (heading, schema = [], props = {}) => ({
        type: 'section',
        props: { heading, ...props },
        schema,
    })
    const page = await schemaPage(context, [
        {
            type: 'grid',
            props: {},
            schemaLayout: { rootHeadingLevel: 5 },
            schema: [
                section('Account', [
                    {
                        type: 'group',
                        props: {},
                        schema: [
                            section(null, [
                                section('Billing', [section('Notes')]),
                                section('Delivery', [section('Address')], {
                                    headingLevel: 'h2',
                                }),
                                {
                                    type: 'flex',
                                    props: { from: 'md' },
                                    schemaLayout: { rootHeadingLevel: 4 },
                                    schema: [section('Contact')],
                                },
                                {
                                    type: 'repeatable-entry',
                                    props: {
                                        label: 'Offices',
                                        table: [{ label: 'Branch' }],
                                    },
                                    schema: [
                                        {
                                            type: 'repeatable-item',
                                            key: 'west',
                                            props: {},
                                            schemaLayout: {
                                                rootHeadingLevel: 3,
                                            },
                                            schema: [section('Bristol')],
                                        },
                                    ],
                                },
                            ]),
                        ],
                    },
                ]),
            ],
        },
    ])
    for (const [name, level] of [
        ['Account', 5],
        ['Billing', 6],
        ['Delivery', 2],
        ['Address', 3],
        ['Contact', 4],
        ['Bristol', 3],
    ]) {
        await expect(page.getByRole('heading', { name, level })).toBeVisible()
    }
    await expect(page.locator('p').filter({ hasText: 'Notes' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Notes' })).toHaveCount(0)
})

test('spans recover after a narrower grid and hidden fields release their cells and tab stops', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { submitActionLabel: 'Save', state: {} },
            columnSpan: { default: 'full' },
            schemaLayout: {
                columns: { sm: 4, md: 2, lg: 4, '2xl': 1 },
                gap: 'none',
            },
            schema: [
                field('country', 'Country'),
                {
                    ...field('province', 'Province'),
                    columnSpan: { sm: 3, xl: 1 },
                    hiddenWhen: { eq: [{ state: 'country' }, { value: 'UK' }] },
                },
                field('city', 'City'),
            ],
        },
    ])
    const country = page.getByLabel('Country')
    const province = page.getByLabel('Province')
    const city = page.getByLabel('City')
    await country.fill('Canada')
    await province.fill('Ontario')
    await city.fill('Ottawa')
    for (const [width, columns, span] of [
        [767, 4, 3],
        [768, 2, 2],
        [1024, 4, 3],
        [1280, 4, 1],
        [1536, 1, 1],
        [1024, 4, 3],
    ]) {
        await page.setViewportSize({ width, height: 900 })
        const columnWidth =
            (await page.locator('form').boundingBox()).width / columns
        expect((await country.boundingBox()).width).toBeCloseTo(columnWidth, 1)
        expect((await province.boundingBox()).width).toBeCloseTo(
            span * columnWidth,
            1,
        )
    }

    const original = await city.boundingBox()
    await country.fill('UK')
    await expect(province).toHaveCount(0)
    const start = await country.boundingBox()
    expect((await city.boundingBox()).y).toBe(start.y)
    expect((await city.boundingBox()).x).toBe(start.x + start.width)
    await page.keyboard.press('Tab')
    await expect(city).toBeFocused()

    await country.fill('Canada')
    await expect(province).toHaveValue('Ontario')
    await expect(city).toHaveValue('Ottawa')
    expect((await city.boundingBox()).y).toBe(original.y)
    expect(original.y).toBeGreaterThan(start.y)
    await page.keyboard.press('Tab')
    await expect(province).toBeFocused()
})

test('a form uses its own draft and refreshed placement in the surrounding grid', async (context) => {
    const schema = [field('mode', 'Mode', { onBlur: true })]
    const page = await schemaPage(
        context,
        [
            {
                type: 'grid',
                props: {},
                schemaLayout: { columns: { default: 2 }, gap: 'none' },
                schema: [
                    {
                        type: 'form',
                        key: 'settings',
                        schema,
                        props: {
                            submitActionLabel: 'Save',
                            state: { mode: 'wide' },
                        },
                        columnSpan: [
                            {
                                if: [
                                    {
                                        eq: [
                                            { state: 'mode' },
                                            { value: 'wide' },
                                        ],
                                    },
                                    { value: { default: 'full' } },
                                    { value: { default: 1 } },
                                ],
                            },
                        ],
                    },
                ],
            },
        ],
        ({ method, state }) =>
            method === 'submit'
                ? {
                      result: null,
                      submitted: { state, schema },
                      gridPlacement: null,
                  }
                : {
                      result: null,
                      schema,
                      gridPlacement: {
                          columnStart: { default: 2 },
                          gridContainer: true,
                      },
                  },
    )
    const mode = page.getByLabel('Mode')
    const form = page.locator('form')
    const wide = await form.boundingBox()
    await mode.fill('short')
    await expect
        .poll(async () => (await form.boundingBox()).width)
        .toBeCloseTo(wide.width / 2, 1)
    await mode.press('Tab')
    await expect
        .poll(async () => (await form.boundingBox()).x)
        .toBeCloseTo(wide.x + wide.width / 2, 1)
    await expect(page.locator('.fi-grid-ctn > form')).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(async () => (await form.boundingBox()).x).toBe(wide.x)
    await expect(page.locator('.fi-grid-ctn > form')).toHaveCount(0)
})

test('full updates and successful submissions replace form and section grids independently', async (context) => {
    const fields = (columns) => [
        field('mode', 'Mode', { onBlur: true }),
        field('team', 'Team'),
        details(columns),
    ]
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { submitActionLabel: 'Save', state: { mode: 'wide' } },
                columnSpan: { default: 'full' },
                schemaLayout: { columns: { md: 2 }, gap: 'none' },
                schema: fields(2),
            },
        ],
        ({ method, state }) =>
            method === 'submit'
                ? {
                      result: null,
                      schemaLayout: { columns: { md: 2 }, gap: 'none' },
                      submitted: {
                          state: { ...state, first: state.first.trim() },
                          schema: fields(3),
                      },
                  }
                : { result: null, schema: fields(1), schemaLayout: null },
    )
    const mode = page.getByLabel('Mode')
    const team = page.getByLabel('Team')
    const first = page.getByLabel('First name')
    const last = page.getByLabel('Last name')
    await first.fill('Grace ')
    const formWidth = (await page.locator('form').boundingBox()).width
    const checkGrid = async (columns, stacked = false) => {
        expect((await page.locator('form').boundingBox()).width).toBe(formWidth)
        const left = await mode.boundingBox()
        const right = await team.boundingBox()
        expect(left.width).toBe(stacked ? formWidth : formWidth / 2)
        expect(right.x).toBe(stacked ? left.x : left.x + left.width)
        expect(right.y > left.y).toBe(stacked)
        const section = page.getByRole('region', { name: 'Details' })
        expect((await section.boundingBox()).width).toBe(formWidth)
        const firstBox = await first.boundingBox()
        const lastBox = await last.boundingBox()
        expect(firstBox.y === lastBox.y).toBe(columns > 1)
        return firstBox.width * columns + (columns - 1) * 12
    }
    const contentWidth = await checkGrid(2)
    await mode.fill('stacked')
    await mode.press('Tab')
    await expect
        .poll(async () => (await last.boundingBox()).y)
        .toBeGreaterThan((await first.boundingBox()).y)
    await expect(team).toBeFocused()
    await expect(first).toHaveValue('Grace ')
    expect(await checkGrid(1, true)).toBeCloseTo(contentWidth, 1)

    await page.getByRole('button', { name: 'Save' }).click()
    await expect(first).toHaveValue('Grace')
    expect(await checkGrid(3)).toBeCloseTo(contentWidth, 1)
})

test('normal, compact and zero gaps scale on both axes with the theme layout density', async (context) => {
    const gaps = [
        [undefined, 24],
        ['compact', 12],
        ['none', 0],
    ]
    const page = await schemaPage(
        context,
        gaps.map(([gap]) => ({
            type: 'section',
            props: { heading: gap ?? 'Normal' },
            schemaLayout: { columns: { default: 2 }, gap },
            schema: ['First', 'Second', 'Third'].map((content) => ({
                type: 'text',
                props: { content },
            })),
        })),
    )
    for (const density of [1, 0.75, 1.5]) {
        await page.evaluate((density) => {
            document.documentElement.style.setProperty(
                '--fi-layout-density',
                density,
            )
        }, density)
        for (const [gap, size] of gaps) {
            const section = page.getByRole('region', { name: gap ?? 'Normal' })
            const cells = section.locator('.fi-sc-text')
            const first = await cells.filter({ hasText: 'First' }).boundingBox()
            const second = await cells
                .filter({ hasText: 'Second' })
                .boundingBox()
            const third = await cells.filter({ hasText: 'Third' }).boundingBox()
            expect(second.x - first.x - first.width).toBe(size * density)
            expect(third.y - first.y - first.height).toBe(size * density)
        }
    }
})

test('wrapped labels, a long select value and validation feedback fit a nested contact grid', async (context) => {
    const label =
        'Email address for the person responsible for receiving monthly billing updates'
    const message =
        'Enter a valid email address so that we can send the next invoice to the billing contact.'
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                columnSpan: { default: 'full' },
                props: { submitActionLabel: 'Save', state: { office: 'hq' } },
                schema: [
                    {
                        type: 'section',
                        key: 'settings.contact',
                        props: { heading: 'Billing contact' },
                        schemaLayout: { columns: { md: 2 } },
                        schema: [
                            field('email', label),
                            {
                                type: 'select',
                                key: 'settings.contact.office',
                                props: {
                                    name: 'office',
                                    label: 'Office',
                                    options: [
                                        {
                                            value: 'hq',
                                            label: 'International headquarters and regional administration office',
                                        },
                                    ],
                                },
                            },
                            {
                                ...field('notes', 'Notes'),
                                columnSpan: { default: 'full' },
                            },
                        ],
                    },
                ],
            },
        ],
        () => ({ result: null, errors: { email: message } }),
    )
    await page.setViewportSize({ width: 768, height: 900 })
    const email = page.getByRole('textbox', { name: label })
    const office = page.getByRole('combobox', { name: 'Office' })
    const section = page.getByRole('region', { name: 'Billing contact' })
    await expect(office).toContainText('International headquarters')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(email).toBeFocused()
    await expect(email).toHaveAccessibleDescription(message)
    for (const width of [768, 320]) {
        await page.setViewportSize({ width, height: 900 })
        const input = await email.boundingBox()
        const select = await office.boundingBox()
        const error = await section.getByText(message).boundingBox()
        const notes = await section.getByText('Notes').boundingBox()
        for (const text of [label, message]) {
            const visibleText = section.getByText(text, { exact: true })
            await expect(visibleText).toBeVisible()
            expect(
                await visibleText.evaluate(
                    (element) =>
                        element.scrollWidth <= element.clientWidth &&
                        element.scrollHeight <= element.clientHeight,
                ),
                text,
            ).toBe(true)
        }
        expect(select.width).toBeCloseTo(input.width, 1)
        expect(error.y).toBeGreaterThanOrEqual(input.y + input.height)
        expect(notes.y).toBeGreaterThanOrEqual(
            Math.max(error.y + error.height, select.y + select.height),
        )
        if (width === 768) {
            expect(select.x).toBeGreaterThanOrEqual(input.x + input.width)
            expect(input.y).toBeGreaterThan(select.y)
        } else {
            expect(select.y).toBeGreaterThanOrEqual(error.y + error.height)
            expect(select.x).toBe(input.x)
        }
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth),
        ).toBe(width)
    }
    await checkAccessibility(page)
})

test('a field lists every validation message, and renders them as sanitized HTML only when allowed', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                columnSpan: { default: 'full' },
                props: { submitActionLabel: 'Save', state: {} },
                schema: [
                    {
                        ...field('slug', 'Slug'),
                        props: {
                            ...field('slug', 'Slug').props,
                            allowHtmlValidationMessages: true,
                        },
                    },
                    field('code', 'Code'),
                ],
            },
        ],
        () => ({
            result: null,
            errors: {
                slug: [
                    'Use <em>letters</em> only.<img src="x" alt="" onerror="window.injected = true">',
                    'Use at least 5 characters.',
                ],
                code: 'Use <em>capitals</em>.',
            },
        }),
    )
    await page.getByRole('button', { name: 'Save' }).click()
    const slug = page.getByRole('textbox', { name: 'Slug' })
    const messages = page.locator('ul.fi-fo-field-wrp-error-list > li')
    await expect(slug).toHaveAccessibleDescription(
        'Use letters only. Use at least 5 characters.',
    )
    await expect(slug).toHaveAttribute('aria-invalid', 'true')
    await expect(messages).toHaveText([
        'Use letters only.',
        'Use at least 5 characters.',
    ])
    await expect(messages.first().locator('em')).toHaveText('letters')
    await expect(page.locator('[onerror]')).toHaveCount(0)
    await expect(
        page.getByRole('textbox', { name: 'Code' }),
    ).toHaveAccessibleDescription('Use <em>capitals</em>.')
    expect(await page.evaluate(() => window.injected)).toBeUndefined()
    await page.screenshot({
        path: '.amp/in/artifacts/validation-messages.png',
        clip: { x: 0, y: 0, width: 1280, height: 320 },
    })
    await checkAccessibility(page)
})

test('`UnorderedList` lays out visible items and preserves their identity through reordering', async (context) => {
    const reports = {
        type: 'text',
        key: 'settings.benefits.reports',
        props: { content: 'Reports <em>CSV</em>', size: 'lg' },
    }
    const access = {
        type: 'plain',
        key: 'settings.benefits.access',
        props: { content: 'basic' },
        expressions: { content: { state: 'tier' } },
        // `plain` ignores its children, so they need no registered renderer.
        schema: [{ type: 'unregistered', props: {} }],
    }
    const benefits = {
        type: 'unordered-list',
        key: 'settings.benefits',
        props: { size: 'sm' },
        expressions: {
            size: {
                if: [
                    { eq: [{ state: 'tier' }, { value: 'plus' }] },
                    { value: 'xl' },
                    { value: 'sm' },
                ],
            },
        },
        schemaLayout: { columns: { md: 2 } },
        schema: [reports, { type: 'text', hidden: true, props: {} }, access],
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { submitActionLabel: 'Save', state: { tier: 'basic' } },
                schema: [field('tier', 'Tier', { onBlur: true }), benefits],
            },
        ],
        () => ({
            result: null,
            nodes: {
                [benefits.key]: { ...benefits, schema: [access, reports] },
            },
        }),
    )
    const list = page.getByRole('list')
    const items = list.getByRole('listitem')
    const first = items.first()
    const markerSize = () =>
        first.evaluate((item) => getComputedStyle(item, '::marker').fontSize)
    const tier = page.getByRole('textbox', { name: 'Tier' })

    await expect(list).toHaveJSProperty('tagName', 'UL')
    await expect(items).toHaveText(['Reports <em>CSV</em>', 'basic'])
    await expect(first).toHaveCSS('display', 'list-item')
    await expect(first).toHaveCSS('list-style-type', 'disc')
    expect(await markerSize()).toBe('14px')
    expect((await first.boundingBox()).y).toBe(
        (await items.last().boundingBox()).y,
    )
    await checkAccessibility(page)

    const original = await first.elementHandle()
    await tier.fill('plus')
    await expect(items).toHaveText(['Reports <em>CSV</em>', 'plus'])
    expect(await markerSize()).toBe('20px')
    await expect(page.getByText('plus')).toHaveCSS('font-size', '14px')
    await expect(page.getByText('Reports <em>CSV</em>')).toHaveCSS(
        'font-size',
        '18px',
    )
    await tier.blur()
    await expect(items).toHaveText(['plus', 'Reports <em>CSV</em>'])
    expect(
        await items
            .last()
            .evaluate((item, previous) => item === previous, original),
    ).toBe(true)
})

test('`UnorderedList` omits empty items and leaves no section toggle when the last nested item disappears', async (context) => {
    const list = (schema) => ({
        type: 'unordered-list',
        props: { size: null },
        schema,
    })
    const group = (child) => ({ type: 'group', props: {}, schema: [child] })
    const backups = {
        type: 'text',
        props: { content: 'Daily backups' },
        hiddenWhen: { eq: [{ state: 'tier' }, { value: 'none' }] },
    }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: { submitActionLabel: 'Save', state: { tier: 'basic' } },
            schema: [
                field('tier', 'Tier'),
                {
                    type: 'section',
                    props: { heading: 'Benefits', collapsible: true },
                    schema: [
                        list([group(group(list([backups])))]),
                        {
                            type: 'slot',
                            props: { slot: 'footer' },
                            schema: [list([])],
                        },
                    ],
                },
            ],
        },
    ])
    const tier = page.getByRole('textbox', { name: 'Tier' })
    const toggle = page.getByRole('button', { name: 'Benefits' })
    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('listitem')).toHaveCount(2)

    await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await tier.fill('none')
    await expect(page.getByRole('list', { includeHidden: true })).toHaveCount(0)
    await expect(toggle).toHaveCount(0)

    await tier.fill('plus')
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await expect(page.getByText('Daily backups')).toBeHidden()
    await toggle.click()
    await expect(page.getByText('Daily backups')).toBeVisible()
    await checkAccessibility(page)
})

test('custom and standalone lists render only body items and leave unused slots unmounted', async (context) => {
    const slot = (name, child) => ({
        type: 'slot',
        props: { slot: name },
        schema: [child],
    })
    const items = [
        {
            type: 'card',
            props: {},
            schema: [
                slot('header', { type: 'text', props: { content: 'Reports' } }),
                slot('unused', { type: 'unregistered', props: {} }),
            ],
        },
        {
            type: 'card',
            props: {},
            schema: [slot('header', { type: 'text', hidden: true, props: {} })],
        },
        { type: 'plain', props: { content: null } },
        slot('footer', { type: 'text', props: { content: 'Summary' } }),
    ]
    const page = await schemaPage(context, [
        { type: 'ordered-list', props: {}, schema: items },
        { type: 'direct-list', props: { items } },
    ])

    await expect(page.locator('ul > li')).toHaveText(['Reports', 'Overview'])
    await expect(page.locator('ol > li')).toHaveText(['Reports', 'Overview'])
})

function contentSlot(key, slot, alignment, schema) {
    return {
        type: 'slot',
        key: `${key}.${slot}`,
        props: { slot },
        schemaLayout: alignment && { alignment },
        schema,
    }
}

test('aligned inline slots use the space beside section labels, fields and entries in both directions', async (context) => {
    const schema = []
    for (const type of ['section', 'text-input', 'text-entry']) {
        for (const slot of [
            'beforeLabel',
            'afterLabel',
            'beforeContent',
            'afterContent',
        ]) {
            if (type === 'section' && slot.endsWith('Content')) continue
            for (const alignment of ['start', 'center', 'end', 'between']) {
                const key = `alignment-${type}-${slot}-${alignment}`
                schema.push({
                    type,
                    key,
                    props: { name: key, label: 'Name', state: 'Ada' },
                    schema: [
                        contentSlot(key, slot, alignment, [
                            {
                                type: 'button',
                                props: {
                                    label: 'Preview',
                                    url: `#${key}-preview`,
                                },
                            },
                            {
                                type: 'button',
                                props: {
                                    label: 'Publish',
                                    url: `#${key}-publish`,
                                },
                            },
                        ]),
                    ],
                })
            }
        }
    }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            columnSpan: { lg: 'full' },
            props: { state: {}, submitActionLabel: null },
            schema,
        },
    ])
    await expect(page.getByRole('link', { name: 'Publish' })).toHaveCount(40)

    for (const direction of ['ltr', 'rtl']) {
        await page.evaluate(
            (direction) => (document.documentElement.dir = direction),
            direction,
        )
        const rows = await page
            .locator(
                [
                    '.fi-sc-section-label-ctn',
                    '.fi-fo-field-label-ctn',
                    '.fi-fo-field-content-ctn',
                    '.fi-in-entry-label-ctn',
                    '.fi-in-entry-content-ctn',
                ].join(','),
            )
            .evaluateAll((elements) => {
                const logicalBox = (element) => {
                    const rectangle = element.getBoundingClientRect()
                    return {
                        start:
                            document.documentElement.dir === 'rtl'
                                ? -rectangle.right
                                : rectangle.left,
                        end:
                            document.documentElement.dir === 'rtl'
                                ? -rectangle.left
                                : rectangle.right,
                        width: rectangle.width,
                    }
                }
                return elements.flatMap((row) => {
                    const links = [
                        ...row.querySelectorAll('a[href^="#alignment-"]'),
                    ]
                    if (!links.length) return []
                    const slot = links[0].closest('.fi-sc[data-alignment]')
                    return [
                        {
                            name: links[0].getAttribute('href'),
                            alignment: slot.dataset.alignment,
                            row: logicalBox(row),
                            slot: logicalBox(slot),
                            first: logicalBox(links[0]),
                            last: logicalBox(links[1]),
                        },
                    ]
                })
            })
        expect(rows).toHaveLength(40)
        for (const { name, alignment, row, slot, first, last } of rows) {
            expect(slot.width, `${direction} ${name}`).toBeGreaterThan(
                row.width * 0.6,
            )
            if (alignment === 'start' || alignment === 'between') {
                expect(first.start, name).toBeCloseTo(slot.start, 1)
            }
            if (alignment === 'end') {
                expect(first.end, name).toBeCloseTo(slot.end, 1)
            }
            if (alignment === 'between') {
                expect(last.end, name).toBeCloseTo(slot.end, 1)
            }
            if (alignment === 'center') {
                expect((first.start + last.end) / 2, name).toBeCloseTo(
                    (slot.start + slot.end) / 2,
                    1,
                )
            }
        }
    }
})

test('`Section` aligns header actions with and without a heading', async (context) => {
    const preview = {
        type: 'button',
        props: { label: 'Preview', url: '#preview' },
    }
    const section = (key, heading, alignment) => ({
        type: 'section',
        key,
        props: { heading },
        columnSpan: { lg: 'full' },
        schema: [contentSlot(key, 'afterHeader', alignment, [preview])],
    })
    const page = await schemaPage(context, [
        section('untitled', '', 'center'),
        section('article', 'Article', 'center'),
        section('default', 'Default'),
    ])

    const links = page.getByRole('link', { name: 'Preview' })
    const header = await page.locator('header').first().boundingBox()
    const untitled = await links.first().boundingBox()
    const article = await links.nth(1).boundingBox()
    expect(untitled.x + untitled.width / 2).toBeCloseTo(
        header.x + header.width / 2,
        1,
    )
    expect(article.x).toBeGreaterThan(untitled.x)
    expect(article.x).toBeLessThan((await links.last().boundingBox()).x)
})

test('a grouped footer action keeps the draft until the header submit action runs', async (context) => {
    const section = details()
    const inspect = {
        type: 'button',
        key: 'settings.details.footer.tools.inspect',
        props: {
            label: 'Inspect',
            action: { method: 'action', writing: false },
        },
    }
    section.schema.push(
        contentSlot(section.key, 'afterHeader', 'start', [
            {
                type: 'button',
                key: 'settings.details.afterHeader.save',
                props: { label: 'Save', submit: true },
            },
        ]),
        contentSlot(section.key, 'footer', 'between', [
            { type: 'plain', props: { content: 'Draft' } },
            {
                type: 'action-group',
                key: 'settings.details.footer.tools',
                props: { label: 'Tools' },
                schema: [inspect],
            },
        ]),
    )
    const form = {
        type: 'form',
        key: 'settings',
        props: { state: { first: 'Ada' }, submitActionLabel: null },
        schema: [section],
    }
    const requests = []
    const page = await schemaPage(context, [form], (request) => {
        requests.push(request)
        return { result: null }
    })

    const save = page.locator('header').getByRole('button', { name: 'Save' })
    const tools = page.locator('footer').getByRole('button', { name: 'Tools' })
    const footer = await page.locator('footer').boundingBox()
    const middle = footer.x + footer.width / 2
    expect((await save.boundingBox()).x).toBeLessThan(middle)
    expect((await page.getByText('Draft').boundingBox()).x).toBeLessThan(middle)
    expect((await tools.boundingBox()).x).toBeGreaterThan(middle)

    await page.getByLabel('First name').fill('Grace')
    await tools.click()
    await page.getByRole('menuitem', { name: 'Inspect' }).click()
    await expect.poll(() => requests.length).toBe(1)
    await save.click()
    await expect.poll(() => requests.length).toBe(2)
    expect(requests).toMatchObject([
        { component: inspect.key, method: 'action', state: { first: 'Grace' } },
        { component: 'settings', method: 'submit', state: { first: 'Grace' } },
    ])
})

test('named section slots preserve form state, expressions, errors and focus through partial renders', async (context) => {
    const header = field('billing.header.note', 'Header reference', {
        onBlur: true,
    })
    const footer = {
        type: 'slot',
        key: 'settings.billing.footer',
        props: { slot: 'footer' },
        schema: [
            field('billing.footer.note', 'Footer reference'),
            {
                type: 'text',
                key: 'settings.billing.footer.summary',
                props: { content: 'Prices exclude tax.' },
            },
        ],
    }
    const requests = []
    const respond = (request) => {
        requests.push(request)
        return request.method === 'submit'
            ? {
                  result: null,
                  errors: {
                      'billing.header.note': 'Enter a billing reference.',
                  },
              }
            : {
                  result: null,
                  nodes: {
                      ...(request.state['billing.header.note'] === 'empty'
                          ? {
                                'settings.billing.afterHeader': {
                                    type: 'slot',
                                    key: 'settings.billing.afterHeader',
                                    props: { slot: 'afterHeader' },
                                },
                            }
                          : { [header.key]: header }),
                      [footer.key]: {
                          ...footer,
                          schema: [
                              footer.schema[0],
                              {
                                  ...footer.schema[1],
                                  props: {
                                      content: 'Tax calculated at checkout.',
                                  },
                              },
                          ],
                      },
                  },
              }
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: {
                    submitActionLabel: 'Save',
                    state: {
                        'billing.header.note': 'INV-42',
                        'billing.footer.note': 'Accounts',
                        customer: 'Acme',
                    },
                },
                schema: [
                    {
                        type: 'section',
                        key: 'settings.billing',
                        props: {
                            heading: 'Billing',
                            description: 'Monthly subscription',
                        },
                        schema: [
                            {
                                type: 'slot',
                                key: 'settings.billing.afterHeader',
                                props: { slot: 'afterHeader' },
                                schema: [
                                    header,
                                    {
                                        type: 'text',
                                        props: { content: 'INV-42' },
                                        expressions: {
                                            content: {
                                                state: 'billing.header.note',
                                            },
                                        },
                                    },
                                ],
                            },
                            {
                                ...footer,
                                schemaLayout: {
                                    columns: { md: 2 },
                                    gap: 'compact',
                                },
                            },
                            field('customer', 'Customer'),
                        ],
                    },
                ],
            },
        ],
        respond,
    )
    const headerInput = page.getByRole('textbox', { name: 'Header reference' })
    const footerInput = page.getByRole('textbox', { name: 'Footer reference' })
    const customerInput = page.getByRole('textbox', { name: 'Customer' })
    await expect(headerInput).toHaveValue('INV-42')
    await expect(footerInput).toHaveValue('Accounts')
    const customerWidth = (await customerInput.boundingBox()).width
    expect((await footerInput.boundingBox()).width * 2 + 12).toBeCloseTo(
        customerWidth,
        1,
    )
    await expect
        .poll(
            async () =>
                (await headerInput.boundingBox()).y <
                    (await customerInput.boundingBox()).y &&
                (await customerInput.boundingBox()).y <
                    (await footerInput.boundingBox()).y,
        )
        .toBe(true)
    await footerInput.fill('Finance')
    await customerInput.fill('Edited customer')
    await headerInput.fill('INV-99')
    await expect(page.getByText('INV-99', { exact: true })).toBeVisible()
    const update = page.waitForResponse(
        (response) => response.request().method() === 'POST',
    )
    await customerInput.focus()
    await update
    await expect(page.getByText('Tax calculated at checkout.')).toBeVisible()
    expect((await footerInput.boundingBox()).width).toBe(customerWidth)
    expect((await customerInput.boundingBox()).width).toBe(customerWidth)
    await expect(customerInput).toBeFocused()
    await expect(customerInput).toHaveValue('Edited customer')
    await expect(footerInput).toHaveValue('Finance')
    expect(requests[0].state['billing.header.note']).toBe('INV-99')
    expect(requests[0].state['billing.footer.note']).toBe('Finance')
    await page.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(headerInput).toHaveAttribute('aria-invalid', 'true')
    await expect(headerInput).toHaveAccessibleDescription(
        'Enter a billing reference.',
    )
    const description = await headerInput.getAttribute('aria-describedby')
    await expect(page.locator(`[id="${description}"]`)).toBeVisible()
    await expect(footerInput).not.toHaveAttribute('aria-invalid', 'true')
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(headerInput).toHaveValue('INV-99')
    await expect(footerInput).toHaveValue('Finance')
    await headerInput.fill('empty')
    await customerInput.focus()
    await expect(headerInput).toHaveCount(0)
    await expect(page.locator('.fi-section-header-after-ctn')).toHaveCount(0)
    await expect(footerInput).toHaveValue('Finance')
    await expect(customerInput).toHaveValue('Edited customer')
})

test('`autofocus` focuses a field when the page loads but not when it appears later, and a shown-only required mark is announced', async (context) => {
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { submitActionLabel: 'Save', state: {} },
                schema: [
                    {
                        ...field('title', 'Title'),
                        props: {
                            ...field('title', 'Title').props,
                            autofocus: true,
                        },
                    },
                    field('name', 'Name'),
                    {
                        ...field('nickname', 'Nickname'),
                        props: {
                            ...field('nickname', 'Nickname').props,
                            autofocus: true,
                        },
                        hiddenWhen: {
                            eq: [{ state: 'name' }, { value: '' }],
                        },
                    },
                    {
                        ...field('company', 'Company'),
                        props: {
                            ...field('company', 'Company').props,
                            markedAsRequired: true,
                        },
                    },
                    {
                        ...field('code', 'Code'),
                        props: {
                            ...field('code', 'Code').props,
                            required: true,
                        },
                    },
                ],
            },
        ],
        () => ({}),
    )
    await expect(page.getByLabel('Title')).toBeFocused()

    const name = page.getByLabel('Name', { exact: true })
    await name.click()
    await name.pressSequentially('Ada')
    await expect(page.getByLabel('Nickname')).toBeVisible()
    await expect(name).toBeFocused()

    // The input announces its own required state; a mark alone needs words.
    await expect(page.getByLabel('Company (required)')).toBeVisible()
    await expect(page.getByLabel('Code', { exact: true })).toHaveAttribute(
        'required',
        '',
    )
})

test('a form element receives its extra attributes beside its own class', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'settings',
            props: {
                state: { name: '' },
                submitActionLabel: 'Save',
                extraAttributes: { class: 'compact', 'data-step': 'one' },
            },
            schema: [field('name', 'Name')],
        },
    ])
    const form = page.locator('form')

    await expect(form).toHaveAttribute('data-step', 'one')
    await expect(form).toHaveClass(/(^| )fi-fo( |$)/)
    await expect(form).toHaveClass(/(^| )compact( |$)/)
    await expect(form.getByRole('textbox', { name: 'Name' })).toBeVisible()
})

test('an unknown type or a failing component shows a placeholder while the rest of the form keeps working', async (context) => {
    const errors = []
    const broken = (fixed) => ({
        type: 'broken',
        key: 'settings.broken',
        props: { fixed },
    })
    const schema = [
        field('name', 'Project name'),
        { type: 'rating-v2', key: 'settings.rating', props: {} },
        broken(false),
        // The renderer itself throws on props it doesn't expect.
        { type: 'throwing', key: 'settings.throwing', props: {} },
    ]
    let saves = 0
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'settings',
                props: { state: { name: '' }, submitActionLabel: 'Save' },
                schema,
            },
        ],
        (request) => ({
            result: null,
            submitted: {
                state: request.state,
                schema: [field('name', 'Project name'), broken(++saves > 1)],
            },
        }),
        (page) =>
            page.on('console', (message) => {
                if (message.type() === 'error') errors.push(message.text())
            }),
    )
    const placeholders = page
        .getByRole('alert')
        .filter({ hasText: 'Unable to load.' })
    await expect(placeholders).toHaveCount(3)
    await checkAccessibility(page)

    const name = page.getByRole('textbox', { name: 'Project name' })
    await name.fill('Atlas')
    await expect(name).toHaveValue('Atlas')
    expect(errors.filter((message) => message.includes('`rating-v2`'))).toEqual(
        [
            'Filament has no component for the schema type `rating-v2`. Register it with `registerComponents()`.',
        ],
    )

    // A new node that still fails stays in its own item.
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(placeholders).toHaveCount(1)
    await expect(name).toHaveValue('Atlas')

    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByText('Recovered')).toBeVisible()
    await expect(placeholders).toHaveCount(0)
    await expect(name).toHaveValue('Atlas')
})
