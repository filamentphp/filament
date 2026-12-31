import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

const input = (name, label) => ({
    type: 'text-input',
    key: `settings.${name}`,
    props: {
        name,
        label,
        type: 'text',
        helperText: null,
        required: false,
        disabled: false,
        live: null,
    },
})

const section = (
    key,
    props = {},
    schema = [input('email', 'Billing email')],
) => ({
    type: 'section',
    key,
    props: {
        heading: 'Advanced',
        description: 'Optional workspace configuration.',
        collapsible: true,
        ...props,
    },
    schema,
})

const form = (
    schema,
    state = { email: 'billing@example.com', mode: 'open' },
) => [
    {
        type: 'form',
        key: 'settings',
        props: {
            state,
            submitActionLabel: 'Save settings',
            successNotification: { title: 'Saved' },
        },
        schema,
    },
]

async function renderDisclosure(
    context,
    schema,
    { blockedStorage = false } = {},
) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const require = createRequire(resolve('laravel-go/demo/package.json'))
    const { compile } = await import(require.resolve('@tailwindcss/node'))
    const compiler = await compile(readFileSync('ui/core/theme.css', 'utf8'), {
        base: resolve('ui/core'),
        onDependency() {},
        customCssResolver: async (id) =>
            id.startsWith('.') ? undefined : require.resolve(id),
    })
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/disclosure.tsx'],
        outfile: 'disclosure.js',
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/react': resolve('ui/react/index.ts'),
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({
        viewport: { width: 1280, height: 900 },
    })
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))
    context.after(() => assert.deepEqual(errors, []))
    if (blockedStorage) {
        await page.addInitScript(() => {
            Object.defineProperty(window, 'localStorage', {
                get() {
                    throw new DOMException('Blocked', 'SecurityError')
                },
            })
        })
    }
    await page.route('http://filament.test/**', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><html lang="en"><title>Disclosures</title><style>${compiler.build([])}</style><body><div id="root"></div><script>window.exampleSchema=${JSON.stringify(schema)}</script><script src="/disclosure.js"></script></body></html>`,
        }),
    )
    await page.route('http://filament.test/disclosure.js', (route) =>
        route.fulfill({
            contentType: 'text/javascript',
            body: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
                .text,
        }),
    )
    await page.goto('http://filament.test/')
    return page
}

test('`Section` disclosure preserves body and footer values, separates header controls, and supports keyboard and custom disclosures', async (context) => {
    const page = await renderDisclosure(
        context,
        form([
            section('settings.advanced', { collapsed: true }, [
                {
                    type: 'slot',
                    key: 'settings.advanced.afterHeader',
                    props: { slot: 'afterHeader' },
                    schema: [input('reference', 'Header reference')],
                },
                input('email', 'Billing email'),
                {
                    type: 'slot',
                    key: 'settings.advanced.footer',
                    props: { slot: 'footer' },
                    schema: [input('note', 'Footer note')],
                },
            ]),
            section(
                'settings.fixed',
                {
                    heading: 'Always visible',
                    collapsible: false,
                    collapsed: true,
                },
                [input('fixed', 'Fixed value')],
            ),
            section(
                'settings.unnamed',
                { heading: '', description: null, collapsed: true },
                [input('unnamed', 'Unnamed value')],
            ),
        ]),
    )
    const toggle = page.getByRole('button', { name: 'Advanced', exact: true })
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    const controlled = await toggle.getAttribute('aria-controls')
    assert.ok(controlled)
    await expect(page.locator(`[id="${controlled}"]`)).toBeAttached()
    await expect(page.getByLabel('Billing email')).toBeHidden()
    await expect(page.getByLabel('Footer note')).toBeHidden()
    await expect(page.getByLabel('Fixed value')).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Always visible' }),
    ).toHaveCount(0)
    await page.getByLabel('Header reference').fill('Finance')
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await toggle.focus()
    await toggle.press('Enter')
    await expect(toggle).toBeFocused()
    await page.getByLabel('Billing email').fill('edited@example.com')
    await page.getByLabel('Footer note').fill('Internal')
    await toggle.focus()
    await toggle.press('Space')
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await expect(toggle).toBeFocused()
    await toggle.press('Shift+Tab')
    await expect(page.getByLabel('Header reference')).toBeFocused()
    await toggle.click()
    await expect(page.getByLabel('Billing email')).toHaveValue(
        'edited@example.com',
    )
    await expect(page.getByLabel('Footer note')).toHaveValue('Internal')
    await page.getByRole('button', { name: 'Expand section' }).click()
    await expect(
        page.getByRole('button', { name: 'Collapse section' }),
    ).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByLabel('Unnamed value')).toBeVisible()

    const custom = page.getByRole('button', { name: 'Custom disclosure' })
    await custom.click()
    await page.getByLabel('Custom value').fill('Custom edit')
    await custom.click()
    await custom.click()
    await expect(page.getByLabel('Custom value')).toHaveValue('Custom edit')
})

test('`Section` only offers a toggle when it has content to hide', async (context) => {
    const page = await renderDisclosure(
        context,
        form([
            section('settings.empty', { heading: 'Summary' }, []),
            input('mode', 'Mode'),
            section('settings.dynamic', { heading: 'Details' }, [
                { type: 'text-input', key: 'settings.hidden', hidden: true },
                {
                    ...input('email', 'Email'),
                    hiddenWhen: {
                        eq: [{ state: 'mode' }, { value: 'hidden' }],
                    },
                },
            ]),
            section('settings.footer', { heading: 'Notes' }, [
                {
                    type: 'slot',
                    key: 'settings.footer.notes',
                    props: { slot: 'footer' },
                    schema: [input('note', 'Note')],
                },
            ]),
        ]),
    )
    await expect(page.getByRole('heading', { name: 'Summary' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Summary' })).toHaveCount(0)
    const details = page.getByRole('button', { name: 'Details' })
    await details.click()
    await page.getByLabel('Mode').fill('hidden')
    await expect(details).toHaveCount(0)
    await page.getByLabel('Mode').fill('open')
    await expect(details).toHaveAttribute('aria-expanded', 'false')
    await page.getByRole('button', { name: 'Notes' }).click()
    await expect(page.getByLabel('Note', { exact: true })).toBeHidden()
})

test('`Section` exposes read-only repeater values without losing the collapsed choice', async (context) => {
    const page = await renderDisclosure(
        context,
        form(
            [
                input('mode', 'Mode'),
                {
                    type: 'repeater',
                    key: 'settings.members',
                    props: {
                        name: 'members',
                        label: 'Members',
                        addable: false,
                        reorderable: false,
                        disabled: false,
                    },
                    expressions: {
                        disabled: {
                            eq: [{ state: 'mode' }, { value: 'locked' }],
                        },
                    },
                    schema: [
                        {
                            type: 'repeater-item',
                            key: 'settings.members.ada',
                            props: { item: 'ada' },
                            schema: [
                                section('settings.members.ada.details', {}, [
                                    input('members.ada.email', 'Member email'),
                                ]),
                            ],
                        },
                    ],
                },
            ],
            {
                mode: 'open',
                members: ['ada'],
                'members.ada.email': 'ada@example.com',
            },
        ),
    )
    const email = page.getByLabel('Member email')
    await page.getByRole('button', { name: 'Advanced' }).click()
    await expect(email).toBeHidden()
    await page.getByLabel('Mode').fill('locked')
    await expect(email).toBeDisabled()
    await expect(email).toBeVisible()
    await expect(page.getByRole('button', { name: 'Advanced' })).toHaveCount(0)
    await page.getByLabel('Mode').fill('open')
    await expect(email).toBeHidden()
})

test('`Section` expressions change initial state and collapsibility without requests or remounting fields', async (context) => {
    const dynamic = section('settings.dynamic')
    dynamic.expressions = {
        collapsible: { not: { eq: [{ state: 'mode' }, { value: 'fixed' }] } },
        collapsed: {
            any: [
                { eq: [{ state: 'mode' }, { value: 'closed' }] },
                { eq: [{ state: 'email' }, { value: 'collapse' }] },
            ],
        },
    }
    const page = await renderDisclosure(
        context,
        form([input('mode', 'Disclosure mode'), dynamic]),
    )
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const mode = page.getByLabel('Disclosure mode')
    const email = page.getByLabel('Billing email')
    await email.fill('kept@example.com')
    await mode.fill('closed')
    await expect(email).toBeHidden()
    await mode.fill('fixed')
    await expect(email).toBeVisible()
    await expect(
        page.getByRole('button', { name: 'Advanced', exact: true }),
    ).toHaveCount(0)
    await mode.fill('open')
    const toggle = page.getByRole('button', { name: 'Advanced', exact: true })
    await email.fill('collapse')
    await expect(email).toBeHidden()
    await expect(toggle).toBeFocused()
    await toggle.press('Enter')
    await expect(email).toHaveValue('collapse')
    await toggle.click()
    await mode.fill('fixed')
    await expect(email).toBeVisible()
    await mode.fill('open')
    await expect(email).toBeHidden()
    await toggle.click()
    await expect(email).toHaveValue('collapse')
    assert.deepEqual(requests, [])
})

test('`Section` persists under its component key, independently of its heading, and per panel and page', async (context) => {
    const first = section('settings.first', { persistCollapsed: true })
    first.expressions = {
        heading: {
            if: [
                { eq: [{ state: 'heading' }, { value: 'Erweitert' }] },
                { value: 'Erweitert' },
                { value: 'Advanced' },
            ],
        },
        persistCollapsed: {
            eq: [{ state: 'persistence' }, { value: 'on' }],
        },
    }
    const page = await renderDisclosure(
        context,
        form(
            [
                input('heading', 'Section title'),
                input('persistence', 'Persistence'),
                first,
                section('settings.second', { persistCollapsed: true }, [
                    input('other', 'Other value'),
                ]),
                section('settings.transient', { heading: 'Temporary' }, [
                    input('temporary', 'Temporary value'),
                ]),
            ],
            {
                email: 'billing@example.com',
                heading: 'Advanced',
                persistence: 'on',
            },
        ),
    )
    const toggles = page.getByRole('button', { name: 'Advanced', exact: true })
    await toggles.nth(0).click()
    const preferences = await page.evaluate(() => Object.entries(localStorage))
    assert.equal(preferences.length, 1)
    await page.getByLabel('Section title').fill('Erweitert')
    await expect(
        page.getByRole('button', { name: 'Erweitert', exact: true }),
    ).toHaveAttribute('aria-expanded', 'false')
    await page.getByLabel('Persistence').fill('off')
    await expect(
        page.getByRole('button', { name: 'Erweitert', exact: true }),
    ).toHaveAttribute('aria-expanded', 'true')
    await page.getByRole('button', { name: 'Erweitert', exact: true }).click()
    await page.getByRole('button', { name: 'Erweitert', exact: true }).click()
    assert.deepEqual(
        await page.evaluate(() => Object.entries(localStorage)),
        preferences,
    )
    await page.getByLabel('Persistence').fill('on')
    await expect(
        page.getByRole('button', { name: 'Erweitert', exact: true }),
    ).toHaveAttribute('aria-expanded', 'false')
    await page.getByRole('button', { name: 'Temporary' }).click()
    await page.reload()
    await expect(toggles.nth(0)).toHaveAttribute('aria-expanded', 'false')
    await expect(toggles.nth(1)).toHaveAttribute('aria-expanded', 'true')
    await expect(
        page.getByRole('button', { name: 'Temporary' }),
    ).toHaveAttribute('aria-expanded', 'true')
    assert.equal(await page.evaluate(() => localStorage.length), 1)
    for (const url of ['/?panel=app', '/?page=/profile']) {
        await page.goto(`http://filament.test${url}`)
        await expect(toggles.nth(0)).toHaveAttribute('aria-expanded', 'true')
    }
    await page.goto('http://filament.test/?page=/settings?tab=billing')
    await expect(toggles.nth(0)).toHaveAttribute('aria-expanded', 'false')
    await page.evaluate(() => {
        for (const key of Object.keys(localStorage))
            localStorage.setItem(key, 'corrupt')
    })
    await page.reload()
    await expect(toggles.nth(0)).toHaveAttribute('aria-expanded', 'true')
})

test('a discussion link overrides a persisted collapse only for the linked visit', async (context) => {
    const page = await renderDisclosure(context, [
        section('details', { persistCollapsed: true }, [
            {
                type: 'timeline',
                key: 'details.updates',
                props: {
                    sources: [
                        {
                            type: 'discussion',
                            key: 'team',
                            props: { scope: 'project', following: true },
                            entries: [],
                            nextCursor: null,
                        },
                    ],
                },
            },
        ]),
    ])
    const toggle = page.getByRole('button', { name: 'Advanced', exact: true })
    await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await page.goto(
        'http://filament.test/?ref=center#timeline=details.updates&source=team',
    )
    await expect(page.getByRole('group', { name: 'Team' })).toBeFocused()
    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await page.goto('http://filament.test/')
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
})

test('`Section` remains usable when browser storage is unavailable', async (context) => {
    const page = await renderDisclosure(
        context,
        form([
            section('settings.advanced', {
                collapsed: true,
                persistCollapsed: true,
            }),
        ]),
        { blockedStorage: true },
    )
    const toggle = page.getByRole('button', { name: 'Advanced', exact: true })
    await toggle.click()
    await page.getByLabel('Billing email').fill('private@example.com')
    await toggle.click()
    await toggle.click()
    await expect(page.getByLabel('Billing email')).toHaveValue(
        'private@example.com',
    )
})

test('`Section` reveals nested invalid content, focuses the first invalid field, and submits collapsed values without changing stored preferences', async (context) => {
    const page = await renderDisclosure(
        context,
        form([
            section(
                'settings.outer',
                { heading: 'Account', persistCollapsed: true },
                [
                    {
                        type: 'slot',
                        key: 'settings.outer.afterHeader',
                        props: { slot: 'afterHeader' },
                        schema: [input('reference', 'Header reference')],
                    },
                    section('settings.outer.inner', {
                        heading: 'Contact',
                        persistCollapsed: true,
                    }),
                ],
            ),
        ]),
    )
    const requests = []
    await page.route('http://filament.test/methods', async (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        await route.fulfill({
            json: {
                result: null,
                errors:
                    requests.length === 1
                        ? { reference: 'Enter a reference.' }
                        : { email: 'Enter a valid billing email.' },
            },
        })
    })
    const outer = page.getByRole('button', { name: 'Account', exact: true })
    const inner = page.getByRole('button', { name: 'Contact', exact: true })
    await page.getByLabel('Billing email').fill('invalid')
    await inner.click()
    await outer.click()
    // Save moves up once the collapse ends, so click it only after that.
    await expect(page.getByLabel('Billing email')).toBeHidden()
    const preferences = await page.evaluate(() =>
        Object.fromEntries(Object.entries(localStorage)),
    )
    await page.getByRole('button', { name: 'Save settings' }).click()
    await expect(page.getByLabel('Header reference')).toBeFocused()
    await expect(outer).toHaveAttribute('aria-expanded', 'false')
    await page.getByRole('button', { name: 'Save settings' }).click()
    await expect(outer).toHaveAttribute('aria-expanded', 'true')
    await expect(inner).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByLabel('Billing email')).toBeFocused()
    await expect(page.getByLabel('Billing email')).toHaveAttribute(
        'aria-invalid',
        'true',
    )
    assert.equal(requests.length, 2)
    assert.equal(requests[0].state.email, 'invalid')
    assert.deepEqual(
        await page.evaluate(() =>
            Object.fromEntries(Object.entries(localStorage)),
        ),
        preferences,
    )
    await outer.click()
    await expect(page.getByLabel('Billing email')).toBeHidden()
    await page.getByRole('button', { name: 'Save settings' }).click()
    await expect(page.getByLabel('Billing email')).toBeFocused()
    assert.equal(requests.length, 3)
})

test('a save without a reload stays visible and cannot be resubmitted', async (context) => {
    const page = await renderDisclosure(
        context,
        form([section('settings.contact')]),
    )
    let submissions = 0
    await page.route('http://filament.test/methods', (route) => {
        submissions++
        return route.fulfill({
            json: { result: null, savedWithoutReload: true },
        })
    })

    const save = page.getByRole('button', { name: 'Save settings' })
    await save.click()
    await expect(page.getByRole('alert')).toContainText(/saved.*reload/i)
    await expect(save).toBeDisabled()
    await page.getByLabel('Billing email').press('Enter')
    await save.press('Space')
    await expect(page.getByRole('alert')).not.toBeEmpty()
    assert.equal(submissions, 1)
})

test('form errors and messages without a visible field stay readable beside Save', async (context) => {
    const page = await renderDisclosure(
        context,
        form([
            input('mode', 'Mode'),
            section(
                'settings.contact',
                {
                    collapsed: true,
                },
                [
                    {
                        ...input('email', 'Billing email'),
                        hiddenWhen: {
                            eq: [{ state: 'mode' }, { value: 'hidden' }],
                        },
                    },
                ],
            ),
        ]),
    )
    const responses = [
        {
            errors: { email: 'Invalid email.', missing: 'Missing team.' },
            formErrors: ['Unknown member.'],
        },
        { formErrors: ['Review your settings.'] },
        { submitted: { state: {}, schema: [] } },
    ]
    await page.route('http://filament.test/methods', (route) =>
        route.fulfill({ json: { result: null, ...responses.shift() } }),
    )
    const save = page.getByRole('button', { name: 'Save settings' })
    const summary = page.locator('.fi-fo-actions-error')
    await save.click()
    await expect(page.getByLabel('Billing email')).toBeFocused()
    await expect(summary).toContainText('Missing team.')
    await expect(summary).toContainText('Unknown member.')
    await expect(summary).not.toContainText('Invalid email.')
    await page.getByLabel('Mode').fill('hidden')
    await expect(summary).toContainText('Invalid email.')
    await save.click()
    await expect(summary).toHaveText('Review your settings.')
    const popups = page.getByRole('region', { name: 'Notifications' })
    await expect(popups).toBeHidden()
    await save.click()
    await expect(popups.getByRole('listitem')).toHaveText(['Saved'])
    await expect(summary).toBeEmpty()
})

test('a form pops its failure reason, or its failure notification without one, and closes its earlier result when submitting again', async (context) => {
    const [settings] = form([input('email', 'Billing email')])
    settings.props.failureNotification = { title: 'Review your settings' }
    const page = await renderDisclosure(context, [settings])
    const responses = [
        { submitted: { state: settings.props.state, schema: settings.schema } },
        { outcome: 'failure', message: 'Billing is locked.' },
        { outcome: 'failure' },
        { errors: { email: 'Invalid email.' } },
    ]
    await page.route('http://filament.test/methods', (route) =>
        route.fulfill({ json: { result: null, ...responses.shift() } }),
    )
    const save = page.getByRole('button', { name: 'Save settings' })
    const popups = page
        .getByRole('region', { name: 'Notifications' })
        .getByRole('listitem')
    const summary = page.locator('.fi-fo-actions-error')
    await save.click()
    await expect(popups).toHaveText(['Saved'])
    // Submitting again closes the earlier result, as it cleared the inline feedback.
    await save.click()
    await expect(popups).toHaveText(['Billing is locked.'])
    await expect(page.locator('[aria-live="assertive"]')).toContainText(
        'Billing is locked.',
    )
    await expect(summary).toBeEmpty()
    await save.click()
    await expect(popups).toHaveText(['Review your settings'])
    await expect(summary).toBeEmpty()
    await save.click()
    await expect(page.getByLabel('Billing email')).toHaveAccessibleDescription(
        'Invalid email.',
    )
    await expect(popups).toHaveText(['Review your settings'])
    await expect(summary).toBeEmpty()
})

for (const opening of ['validation', 'trigger', 'interrupted', 'typing']) {
    const scenario =
        opening === 'typing'
            ? 'preserves focus when typing continues after Enter submission'
            : opening === 'interrupted'
              ? 'preserves focus when the user edits another field during opening'
              : `waits for ${opening}-initiated opening before focusing a new validation error`
    test(`\`Section\` ${scenario}`, async (context) => {
        const page = await renderDisclosure(
            context,
            form([
                input('mode', 'Mode'),
                section('settings.advanced', { collapsed: true }),
            ]),
        )
        await page.addStyleTag({
            content: `
                [data-slot="collapsible-panel"] {
                    height: var(--collapsible-panel-height);
                    overflow: hidden;
                    transition: height 1s ease-out;
                }
                [data-slot="collapsible-panel"]:is([data-starting-style], [data-ending-style]) {
                    height: 0;
                }
            `,
        })
        let submissions = 0
        await page.route('http://filament.test/methods', (route) =>
            route.fulfill({
                json: {
                    result: null,
                    errors: { email: `Validation response ${++submissions}` },
                },
            }),
        )
        const toggle = page.getByRole('button', {
            name: 'Advanced',
            exact: true,
        })
        const save = page.getByRole('button', { name: 'Save settings' })
        const email = page.getByLabel('Billing email')
        const panelId = await toggle.getAttribute('aria-controls')
        await (opening === 'validation' ? save : toggle).click()
        await page.waitForFunction(
            (panelId) =>
                document.getElementById(panelId).getAnimations().length > 0,
            panelId,
        )
        await page.evaluate((panelId) => {
            for (const animation of document
                .getElementById(panelId)
                .getAnimations()) {
                animation.pause()
            }
        }, panelId)

        const mode = page.getByLabel('Mode')
        if (opening === 'typing') await mode.press('Enter')
        else await save.click()
        await expect(
            page
                .getByRole('region', { name: 'Advanced' })
                .getByText(
                    `Validation response ${opening === 'validation' ? 2 : 1}`,
                    { exact: true },
                ),
        ).toBeVisible()
        await expect(email).not.toBeFocused()
        const editing = opening === 'interrupted' || opening === 'typing'
        if (editing) await mode.fill('editing')
        await page.evaluate((panelId) => {
            for (const animation of document
                .getElementById(panelId)
                .getAnimations()) {
                animation.finish()
            }
        }, panelId)
        await page.evaluate(
            () =>
                new Promise((resolve) =>
                    requestAnimationFrame(() => requestAnimationFrame(resolve)),
                ),
        )
        await expect(editing ? mode : email).toBeFocused()
    })
}
