import { test } from 'node:test'
import { expect } from 'playwright/test'

import { repeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const input = (name) => ({
    type: 'text-input',
    key: `edit.${name}`,
    props: { name, label: name, type: 'text' },
})
const tab = (label, schema = [], props = {}) => ({
    type: 'tab',
    key: `edit.${label.toLowerCase()}`,
    props: { label, ...props },
    schema,
})
const tabs = (schema, props = {}) => ({
    type: 'tabs',
    props: { label: 'Settings', ...props },
    schema,
})
const form = (schema) => ({
    type: 'form',
    key: 'edit',
    props: { state: { name: '', email: '' }, submitActionLabel: 'Save' },
    schema,
})

test('a revealed tab measures its own grid container', async (context) => {
    const account = tab('Account', [input('name'), input('email')])
    account.gridContainer = true
    account.schemaLayout = { columns: { '@md': 2 } }
    const page = await schemaPage(context, [
        form([tabs([tab('Profile'), account])]),
    ])
    await page.getByRole('tab', { name: 'Account' }).click()
    const panel = page.getByRole('tabpanel')
    await expect(panel.locator('[data-columns]')).toHaveCSS(
        'grid-template-columns',
        /^\S+px \S+px$/,
    )
    await panel.evaluate((element) => {
        element.style.width = '400px'
    })
    await expect(panel.locator('[data-columns]')).toHaveCSS(
        'grid-template-columns',
        /^\S+px$/,
    )
})

test('manual activation keeps drafts, loads a badge independently and reveals a nested deferred error', async (context) => {
    const requests = []
    const billing = tab('Billing', [], { lazyLoadedBadge: true })
    const page = await schemaPage(
        context,
        [
            form([
                tabs([
                    tab('Profile', [input('name')], { badge: 0 }),
                    tab('Account', [
                        tabs(
                            [
                                tab('Profile'),
                                {
                                    ...billing,
                                    lazyLoaded: {
                                        target: 'schema',
                                        fields: ['email'],
                                    },
                                },
                            ],
                            {
                                label: 'Account settings',
                                vertical: true,
                                activateTabOnFocus: true,
                            },
                        ),
                    ]),
                ]),
            ]),
        ],
        (request) => {
            requests.push(request.method)
            if (request.method === 'getBadge')
                return {
                    result: {
                        props: { badge: 3, badgeColor: 'success' },
                        expressions: {
                            badge: {
                                if: [
                                    {
                                        eq: [
                                            { state: 'name' },
                                            { value: 'Ada' },
                                        ],
                                    },
                                    { value: 3 },
                                    { value: 5 },
                                ],
                            },
                        },
                    },
                }
            if (request.method === 'filament:load')
                return { result: { ...billing, schema: [input('email')] } }
            return { result: null, errors: { email: 'Enter an email' } }
        },
    )
    const profile = page.getByRole('tab', { name: 'Profile 0' })
    const account = page.getByRole('tab', { name: 'Account' })
    await page.getByLabel('name').fill('Ada')
    await profile.press('ArrowRight')
    await expect(account).toBeFocused()
    await expect(profile).toHaveAttribute('aria-selected', 'true')
    expect(requests).toEqual([])
    await account.press('Enter')
    const billingTab = page.getByRole('tab', { name: 'Billing 3' })
    await expect(billingTab).toBeVisible()
    expect(requests).toEqual(['getBadge'])
    await profile.click()
    await expect(page.getByLabel('name')).toHaveValue('Ada')
    await page.getByLabel('name').fill('Grace')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByLabel('email')).toBeFocused()
    await expect(page.getByText('Enter an email').last()).toBeVisible()
    await page.getByRole('tab', { name: 'Billing 5' }).press('ArrowUp')
    await expect(page.getByLabel('email')).toBeHidden()
    await page.getByRole('tab', { name: 'Profile', exact: true }).press('End')
    await expect(page.getByLabel('email')).toHaveAttribute(
        'aria-invalid',
        'true',
    )
    expect(requests).toEqual(['getBadge', 'submit', 'filament:load'])
    const ids = await page
        .locator('[role=tab], [role=tabpanel]')
        .evaluateAll((elements) => elements.map((element) => element.id))
    expect(new Set(ids).size).toBe(8)
    await checkAccessibility(page)
})

test('a deferred tab loads inside its panel without exposing deferred siblings', async (context) => {
    const requests = []
    const deferred = (relativeKey) => ({
        type: 'tab',
        key: `edit.${relativeKey}`,
        props: {},
        lazyLoaded: { target: 'component', relativeKey },
    })
    const page = await schemaPage(
        context,
        [
            tabs(
                [
                    tab('Profile'),
                    deferred('project.stats'),
                    deferred('account.stats'),
                    { ...tab('Billing'), lazyLoaded: { target: 'schema' } },
                ],
                { tabQueryStringKey: 'panel' },
            ),
        ],
        ({ component }) => {
            requests.push(component)
            return requests.length === 1
                ? {}
                : {
                      result: {
                          ...tab(
                              'Stats',
                              [
                                  {
                                      type: 'text',
                                      props: { content: 'Published' },
                                  },
                              ],
                              { tabKey: 'account.stats' },
                          ),
                          key: component,
                      },
                  }
        },
        (page) =>
            page.addInitScript(() =>
                history.replaceState({}, '', '?panel=account.stats'),
            ),
    )
    await expect(page.getByRole('tab')).toHaveCount(4)
    await page.getByRole('button', { name: /retry/i }).click({ timeout: 3000 })
    await expect(page.getByText('Published')).toBeVisible()
    await expect(page.getByRole('tabpanel')).toHaveAccessibleName('Stats')
    expect(requests).toEqual(['edit.account.stats', 'edit.account.stats'])
    expect(new URL(page.url()).searchParams.get('panel')).toBe('account.stats')
})

test('a tooltip arriving with a deferred badge keeps keyboard focus on the header', async (context) => {
    const page = await schemaPage(
        context,
        [tabs([tab('Profile'), tab('Billing', [], { lazyLoadedBadge: true })])],
        undefined,
        (page) =>
            page.addInitScript(() => {
                window.fetch = () =>
                    new Promise((resolve) => {
                        window.finishBadge = () =>
                            resolve(
                                Response.json({
                                    result: {
                                        props: {
                                            badge: 3,
                                            badgeTooltip: 'Overdue invoices',
                                        },
                                    },
                                }),
                            )
                    })
            }),
    )
    await page.getByRole('tab', { name: 'Profile' }).press('ArrowRight')
    await expect(page.getByRole('tab', { name: 'Billing' })).toBeFocused()
    await page.waitForFunction(() => !!window.finishBadge)
    await page.evaluate(() => window.finishBadge())
    await expect(page.getByRole('tab', { name: 'Billing 3' })).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('tabpanel')).toHaveAccessibleName('Billing 3')
})

for (const submitDirectly of [false, true]) {
    test(`${submitDirectly ? 'native' : 'server'} validation can reveal an invalid field behind a disabled header`, async (context) => {
        const name = input('name')
        name.props.required = true
        const editor = form([
            tabs([
                tab('Profile', [name], { extraAttributes: { disabled: true } }),
                tab('Account', [input('email')]),
            ]),
        ])
        editor.props.submitDirectly = submitDirectly
        const page = await schemaPage(context, [editor], () => ({
            result: null,
            errors: { name: 'Enter a name', email: 'Enter an email' },
        }))
        await expect(page.getByRole('tab', { name: 'Profile' })).toBeDisabled()
        await expect(page.getByLabel('email')).toBeVisible()
        await page.getByRole('button', { name: 'Save' }).click()
        await expect(page.getByLabel('name', { exact: true })).toBeFocused()
        await page.getByRole('tab', { name: 'Account' }).click()
        await expect(page.getByLabel('email')).toBeVisible()
    })
}

test('disabled repeater fields leave each row’s tabs usable and independently labelled', async (context) => {
    const members = repeater(['ada', 'grace'], { root: 'edit', disabled: true })
    for (const row of members.schema) {
        row.schema = [
            tabs([
                tab('Overview'),
                tab('Details', row.schema, {
                    extraAttributes: { id: 'details' },
                    extraPanelAttributes: { id: 'member-panel' },
                }),
            ]),
        ]
    }
    const page = await schemaPage(context, [
        {
            ...form([members]),
            props: {
                state: {
                    members: ['ada', 'grace'],
                    'members.ada.name': 'Ada',
                    'members.grace.name': 'Grace',
                },
            },
        },
    ])
    const details = page.getByRole('tab', { name: 'Details' })
    await details.last().click({ timeout: 3000 })
    await expect(
        page.getByLabel('Member name').filter({ visible: true }),
    ).toHaveValue('Grace')
    await expect(page.getByLabel('Member name').last()).toBeDisabled()
    await page
        .getByRole('tab', { name: 'Overview' })
        .first()
        .press('ArrowRight')
    await expect(details.first()).toBeFocused()
    await page.keyboard.press('Space')
    await expect(page.getByLabel('Member name').first()).toBeVisible()
    for (const header of await details.all()) {
        await expect(header).toHaveAttribute('id', /^details-/)
        await expect(header).toHaveAttribute('aria-controls', /^member-panel-/)
        expect(
            await header.evaluate((element) => {
                const panel = document.getElementById(
                    element.getAttribute('aria-controls'),
                )
                return (
                    document.getElementById(
                        panel.getAttribute('aria-labelledby'),
                    ) === element
                )
            }),
        ).toBe(true)
    }
})

test('a deferred group keeps its initial tab when an earlier tab disappears and preserves dotted keys', async (context) => {
    const group = {
        ...tabs([], { activeTab: 2, tabQueryStringKey: 'address' }),
        key: 'edit.addresses',
    }
    const page = await schemaPage(
        context,
        [form([input('name'), { ...group, lazyLoaded: { target: 'schema' } }])],
        () => ({
            result: {
                ...group,
                schema: [
                    {
                        ...tab('General'),
                        hiddenWhen: {
                            eq: [{ state: 'name' }, { value: 'hide' }],
                        },
                    },
                    {
                        ...tab('Billing', [], { tabKey: 'billing.address' }),
                        key: 'edit.addresses.billing.address',
                    },
                    {
                        ...tab('Shipping', [], { tabKey: 'shipping.address' }),
                        key: 'edit.addresses.shipping.address',
                    },
                ],
            },
        }),
    )
    const selected = page.getByRole('tab', { selected: true })
    await expect(selected).toHaveText('Billing')
    await page.getByLabel('name').fill('hide')
    await expect(selected).toHaveText('Billing')
    await page.getByRole('tab', { name: 'Shipping' }).click()
    await expect(selected).toHaveText('Shipping')
    expect(new URL(page.url()).searchParams.get('address')).toBe(
        'shipping.address',
    )
})

test('URL selection takes priority over storage and falls back when a tab disappears', async (context) => {
    const page = await schemaPage(
        context,
        [
            form([
                input('name'),
                tabs(
                    [
                        tab('General'),
                        tab('Billing'),
                        {
                            ...tab('Advanced'),
                            hiddenWhen: {
                                eq: [{ state: 'name' }, { value: 'hide' }],
                            },
                        },
                    ],
                    {
                        activeTab: 2,
                        tabQueryStringKey: 'panel',
                        persistTab: true,
                        extraAttributes: { id: 'workspace' },
                    },
                ),
            ]),
        ],
        undefined,
        async (page) =>
            page.addInitScript(() => {
                localStorage.setItem(
                    'filament:tabs:active:workspace',
                    'general',
                )
                history.replaceState(
                    {},
                    '',
                    '?other=123&panel=advanced#section',
                )
            }),
    )
    await expect(page.getByRole('tab', { selected: true })).toHaveText(
        'Advanced',
    )
    await page.getByLabel('name').fill('hide')
    await expect(page.getByRole('tab', { selected: true })).toHaveText(
        'Billing',
    )
    await expect(page.getByLabel('name')).toBeFocused()
    expect(page.url()).toBe(
        'http://filament.test/?other=123&panel=billing#section',
    )
    expect(
        await page.evaluate(() =>
            localStorage.getItem('filament:tabs:active:workspace'),
        ),
    ).toBe('billing')
})

test('scrollable tabs bring the default header into view without moving focus', async (context) => {
    const page = await schemaPage(
        context,
        [
            tabs(
                ['Profile', 'Permissions', 'Notifications', 'Integrations'].map(
                    (label) => tab(label),
                ),
                { activeTab: 4 },
            ),
        ],
        undefined,
        (page) => page.setViewportSize({ width: 375, height: 640 }),
    )
    const selected = page.getByRole('tab', { selected: true })
    await expect(selected).toHaveText('Integrations')
    await expect(selected).toBeInViewport({ ratio: 1 })
    await expect(selected).not.toBeFocused()
})

test('overflow keeps the selected tab visible, returns focus and adapts to resizing', async (context) => {
    const page = await schemaPage(context, [
        tabs(
            [
                'Profile',
                'Billing',
                'Permissions',
                'Notifications',
                'Security',
                'Integrations',
            ].map((label) =>
                tab(
                    label,
                    [{ type: 'text', props: { content: label } }],
                    label === 'Profile'
                        ? { badge: 3, badgeTooltip: 'Incomplete fields' }
                        : {},
                ),
            ),
            { scrollable: false },
        ),
    ])
    await page.setViewportSize({ width: 390, height: 600 })
    const more = page.getByRole('button', { name: 'More tabs' })
    await more.click({ timeout: 3000 })
    await expect(page.getByRole('tab').last()).toBeInViewport({ ratio: 1 })
    await page.keyboard.press('Escape')
    await expect(more).toBeFocused()
    await more.press('Enter')
    await page.getByRole('menuitem', { name: 'Integrations' }).press('Enter')
    const selected = page.getByRole('tab', { name: 'Integrations' })
    await expect(selected).toBeFocused()
    await expect(page.getByRole('tabpanel')).toHaveAccessibleName(
        'Integrations',
    )
    await expect(selected).toBeInViewport()
    await page.setViewportSize({ width: 1800, height: 700 })
    await expect(more).toBeHidden()
    await expect(page.getByRole('tab')).toHaveCount(6)

    await selected.press('ArrowLeft')
    await expect(page.getByRole('tab', { name: 'Security' })).toBeFocused()
    await page.setViewportSize({ width: 390, height: 600 })
    await expect(selected).toBeFocused()
    await selected.press('Tab')
    await expect(more).toBeFocused()
    await page.setViewportSize({ width: 1800, height: 700 })
    await expect(selected).toBeFocused()
})
