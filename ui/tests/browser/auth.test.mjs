import { build } from 'esbuild'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import { confirmedButton } from './fixtures/repeater.mjs'

const bundle = await build({
    stdin: {
        resolveDir: 'ui',
        loader: 'jsx',
        contents: `
            import { createInertiaApp } from '@inertiajs/react'
            import { createPageResolver } from './react/pages'
            import { builtInRenderers, Button, openAction } from './react/index'

            const button = Object.assign((props, context) => builtInRenderers.button({
                ...props,
                extraAttributes: { ...props.extraAttributes, 'data-rendered-key': context.key },
            }, context), builtInRenderers.button)

            const shortcut = ({ label, target }, { key }) => (
                <Button onClick={() => openAction(target, { source: key })}>{label}</Button>
            )

            void createInertiaApp({
                resolve: createPageResolver(undefined, { components: { button, shortcut } }),
                progress: false,
            })
        `,
    },
    plugins: [
        {
            name: 'filament-packages',
            setup(build) {
                build.onResolve(
                    { filter: /^virtual:filament\/components$/ },
                    ({ path }) => ({ path, namespace: 'virtual' }),
                )
                build.onLoad({ filter: /.*/, namespace: 'virtual' }, () => ({
                    contents: 'export const components = {}',
                }))
            },
        },
    ],
    bundle: true,
    write: false,
    jsx: 'automatic',
})

const localization = { locale: 'en', direction: 'ltr', translations: {} }
const panel = { id: 'admin', path: '/admin', brandName: 'Acme', navigation: [] }
const signOut = {
    type: 'button',
    key: 'logout',
    props: {
        label: 'Sign out',
        color: 'gray',
        url: '/admin/logout',
        postToUrl: true,
    },
}
const authenticated = {
    ...panel,
    userMenu: { name: 'Ada', before: [], groups: [[signOut]] },
}
const loginUrl = '/admin/login'
const email = 'ada@example.com'
const password = 'example password'

const text = (content) => ({ type: 'text', props: { content } })
const hidden = (name) => ({
    type: 'hidden',
    key: `form.${name}`,
    props: { name },
})
const link = (label, url) => ({
    type: 'button',
    props: { label, url, trigger: 'link' },
})
const input = (name, label, type, options = {}) => ({
    type: 'text-input',
    key: `form.${name}`,
    props: { name, label, type, required: true, ...options },
})
const section = (...schema) => ({
    type: 'section',
    props: { heading: null, description: null },
    schema,
})
const form = (submitActionLabel, state, schema) => ({
    type: 'form',
    key: 'form',
    props: { submitActionLabel, state, submitDirectly: true },
    schema,
})

const submitAction = (button) => ({
    type: 'slot',
    key: 'form.submitAction',
    props: { slot: 'submitAction' },
    schema: [button],
})

function account(
    route,
    { registrationUrl, passwordRequestUrl, email: address, ...options } = {},
    errors = {},
) {
    const [title, submit = title] = {
        login: ['Sign in'],
        register: ['Sign up'],
        forgotPassword: ['Forgot password?', 'Send email'],
        resetPassword: ['Reset your password', 'Reset password'],
        verifyEmail: ['Verify your email address', 'Resend verification email'],
    }[route]
    const header = {
        type: 'simple-header',
        props: { logo: true, heading: title },
        schemaLayout: { alignment: 'center' },
        schema: [],
    }
    if (registrationUrl) {
        header.schema.push(
            text('Or'),
            link('sign up for an account', registrationUrl),
        )
    } else if (route === 'verifyEmail') {
        header.schema.push(text(`Follow the link sent to ${email}.`))
    } else if (route !== 'login') {
        header.schema.push(link('Back to login', loginUrl))
    }

    const fields = []
    if (route === 'register') fields.push(input('name', 'Name', 'text'))
    if (route !== 'verifyEmail') {
        fields.push(
            input('email', 'Email address', 'email', { readOnly: !!address }),
        )
    }
    if (['login', 'register', 'resetPassword'].includes(route)) {
        const secret = input('password', 'Password', 'password', {
            revealable: true,
        })
        if (passwordRequestUrl) {
            secret.schema = [
                {
                    type: 'slot',
                    props: { slot: 'hintActions' },
                    schema: [link('Forgot password?', passwordRequestUrl)],
                },
            ]
        }
        fields.push(secret)
        fields.push(
            route === 'login'
                ? {
                      type: 'checkbox',
                      key: 'form.remember',
                      props: {
                          name: 'remember',
                          label: 'Remember me',
                          inline: true,
                      },
                  }
                : input(
                      'password_confirmation',
                      'Confirm password',
                      'password',
                  ),
        )
    }
    const first = fields.find((field) => !field.props.readOnly)
    if (first) first.props.autofocus = true
    const state = Object.fromEntries(
        fields.map(({ props, type }) => [
            props.name,
            type === 'checkbox' ? false : null,
        ]),
    )
    if (address) state.email = address
    const { token, notification, schema, ...pageOptions } = options
    if (token) {
        state.token = token
        fields.push(hidden('token'))
    }
    const body =
        route === 'verifyEmail'
            ? {
                  type: 'button',
                  key: 'resend',
                  props: {
                      label: submit,
                      extraAttributes: { class: 'fi-simple-page-action' },
                      action: { method: 'action', writing: true },
                      successNotificationTitle: 'Email sent.',
                  },
              }
            : form(submit, state, fields)

    return {
        component: 'filament/Page',
        url: `/admin/${route}`,
        version: null,
        ...(notification && {
            flash: {
                filamentNotifications: [
                    {
                        id: notification,
                        title: notification,
                        status: 'success',
                    },
                ],
            },
        }),
        props: {
            localization,
            panel: route === 'verifyEmail' ? authenticated : panel,
            page: {
                simple: true,
                heading: title,
                title,
                schema: [
                    ...(schema ?? [
                        {
                            type: 'center',
                            props: { maxWidth: 'md' },
                            schema: [
                                {
                                    ...section(header, body),
                                    props: {
                                        extraAttributes: {
                                            class: 'fi-simple-page-card',
                                        },
                                    },
                                },
                            ],
                        },
                    ]),
                ],
                methodsUrl: `/admin/${route}`,
                ...pageOptions,
            },
            errors,
        },
    }
}

function popup(page, title) {
    return page
        .getByRole('region', { name: 'Notifications' })
        .getByRole('listitem', { name: title })
}

function documentResponse(page) {
    return {
        contentType: 'text/html',
        body: `<!doctype html><html lang="en"><body><script data-page="app" type="application/json">${JSON.stringify(page)}</script><div id="app"></div></body></html>`,
    }
}

async function boot(page) {
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
}

async function start(context, initial) {
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({
        viewport: { width: 320, height: 640 },
    })
    page.setDefaultTimeout(5000)
    await page.route(`https://filament.test${initial.url}`, (route) =>
        route.fulfill(documentResponse(initial)),
    )
    await page.goto(`https://filament.test${initial.url}`)
    await boot(page)

    return page
}

async function visit(page, role, name, url, response, data) {
    const target = `https://filament.test${url}`
    if (role === 'menuitem')
        await page.getByRole('button', { name: 'User menu' }).click()
    await page.route(
        target,
        (route) =>
            route.fulfill(
                data
                    ? {
                          headers: { 'X-Inertia': 'true' },
                          json: response,
                      }
                    : documentResponse(response),
            ),
        { times: 1 },
    )
    const [request] = await Promise.all([
        page.waitForRequest(target),
        page.getByRole(role, { name }).click(),
    ])
    expect(request.method()).toBe(data ? 'POST' : 'GET')
    if (data) {
        expect(request.headers()['x-inertia']).toBe('true')
        expect(request.postDataJSON()).toEqual(data)
    } else {
        expect(request.isNavigationRequest()).toBe(true)
        await page.waitForURL(target)
        await boot(page)
    }
}

test('direct submission keeps the range, hidden clock precision and the offset of an unchanged repeated hour', async (context) => {
    const stay = { start: '2026-10-31', end: '2026-11-02' }
    const state = {
        stay,
        alarm: '08:30:22.125',
        arrival: '2026-11-01T01:30-05:00',
    }
    const initial = account('login', {
        schema: [
            form('Save', state, [
                {
                    type: 'date-range-picker',
                    key: 'form.stay',
                    props: {
                        name: 'stay',
                        label: 'Stay',
                        date: true,
                        native: false,
                        displayValue: stay,
                        presets: [],
                    },
                },
                {
                    type: 'date-time-picker',
                    key: 'form.alarm',
                    props: {
                        name: 'alarm',
                        label: 'Alarm',
                        native: false,
                        date: false,
                        time: true,
                        seconds: false,
                        locale: 'en',
                        displayValue: state.alarm,
                        minutesStep: 15,
                    },
                },
                {
                    type: 'date-time-picker',
                    key: 'form.arrival',
                    props: {
                        name: 'arrival',
                        label: 'Arrival',
                        native: true,
                        date: true,
                        time: true,
                        datalist: [],
                    },
                },
            ]),
        ],
    })
    const page = await start(context, initial)
    await page.getByRole('button', { name: /^Alarm/ }).click()
    await page.getByRole('spinbutton', { name: 'Minute' }).press('ArrowUp')
    await page.keyboard.press('Escape')
    await visit(page, 'button', 'Save', loginUrl, initial, {
        ...state,
        alarm: '08:45:22.125',
    })
})

test('direct and ordinary forms isolate edits and errors for the same field name', async (context) => {
    const contact = form('Save', { email: '' }, [
        input('email', 'Contact', 'email'),
    ])
    delete contact.props.submitDirectly
    const invite = form('Invite', { email: '' }, [
        input('email', 'Invitee', 'email', { live: { onBlur: true } }),
    ])
    invite.key = 'team.invite'
    invite.schema[0].key = 'team.invite.email'
    const other = form('Join', { email: '' }, [
        input('email', 'Member', 'email'),
    ])
    other.key = 'join'
    other.schema[0].key = 'join.email'
    const options = { schema: [contact, invite, other] }
    const page = await start(context, account('login', options))
    await expect(
        page.locator('form > .fi-sc-actions > .fi-fo-submit'),
    ).toHaveAttribute('data-rendered-key', 'form.submit')
    await expect(
        page.locator('form > .fi-fo-submit').filter({ hasText: 'Invite' }),
    ).toHaveAttribute('data-rendered-key', 'team.invite.submit')

    const requests = []
    const pending = Promise.withResolvers()
    await page.route('https://filament.test/admin/login', async (route) => {
        const request = route.request()
        const target = request.headers()['x-filament-form']
        requests.push([target, request.postDataJSON()])
        if (target) {
            await pending.promise
            invite.props.state.email = 'next@example.com'
            return route.fulfill({
                headers: { 'X-Inertia': 'true' },
                json: account('login', options, { email: 'Invite expired.' }),
            })
        }
        return route.fulfill({
            json: {
                result: null,
                errors: { email: 'Contact already exists.' },
            },
        })
    })
    await page.getByLabel('Invitee').fill(email)
    await page.getByLabel('Member').fill('member@example.com')
    await page.getByLabel('Contact').fill('contact@example.com')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.getByLabel('Contact')).toHaveAccessibleDescription(
        'Contact already exists.',
    )
    await page.getByLabel('Invitee').press('Enter')
    await expect(page.getByRole('button', { name: 'Join' })).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Save' })).toBeEnabled()
    await page.getByLabel('Member').press('Enter')
    pending.resolve()
    await expect(page.getByLabel('Invitee')).toHaveAccessibleDescription(
        'Invite expired.',
    )
    await expect(page.getByRole('button', { name: 'Join' })).toBeEnabled()
    await expect(page.getByLabel('Invitee')).toHaveValue('next@example.com')
    await expect(page.getByLabel('Member')).toBeFocused()
    await expect(page.getByLabel('Member')).toHaveValue('member@example.com')
    await expect(page.getByLabel('Member')).toHaveAccessibleDescription('')
    await expect(page.getByLabel('Contact')).toHaveAccessibleDescription(
        'Contact already exists.',
    )
    expect(requests).toEqual([
        [
            undefined,
            expect.objectContaining({
                component: 'form',
                method: 'submit',
                state: { email: 'contact@example.com' },
            }),
        ],
        ['team.invite', { email }],
    ])
})

test('switching a form to direct submission discards an obsolete review on a preserved visit', async (context) => {
    const contact = form('Save', { email }, [
        input('email', 'Contact', 'email'),
    ])
    delete contact.props.submitDirectly
    contact.props.editBaseline = 'opening'
    const next = { ...form('Next', {}, []), key: 'next' }
    const page = await start(
        context,
        account('login', { schema: [contact, next] }),
    )
    await page.route('https://filament.test/admin/login', (route) =>
        route.fulfill({
            json: {
                result: null,
                conflict: { fields: [{ path: 'email', token: 'changed' }] },
            },
        }),
    )
    await page.getByLabel('Contact').fill('draft@example.com')
    await page.getByRole('button', { name: 'Save' }).click()
    await page.getByRole('button', { name: 'Back to form' }).click()
    await expect(
        page.locator('form').getByRole('button', { name: 'Save' }),
    ).toBeDisabled()

    const direct = form('Invite', { email }, contact.schema)
    await visit(
        page,
        'button',
        'Next',
        loginUrl,
        account('login', { schema: [direct, next] }),
        {},
    )
    await expect(page.getByRole('button', { name: 'Invite' })).toBeEnabled()
    await expect(page.getByLabel('Contact')).toHaveValue(email)
})

for (const failure of ['lost response', 'forbidden refresh']) {
    test(`a direct form blocks only its own submitters after a ${failure}`, async (context) => {
        const options = {
            schema: [
                form('Invite', { email: '' }, [
                    input('email', 'Invitee', 'email'),
                ]),
                {
                    type: 'button',
                    key: 'another',
                    props: {
                        label: 'Invite another',
                        submit: 'form',
                        resetFormAfterSubmit: [],
                    },
                },
                { ...form('Join', {}, []), key: 'join' },
            ],
        }
        const initial = account('register', options)
        const page = await start(context, initial)
        const address = page.getByLabel('Invitee')
        await address.fill(email)
        await visit(
            page,
            'button',
            'Invite another',
            initial.url,
            account('register', options, { email: 'Try again.' }),
            { email },
        )
        await expect(address).toHaveAccessibleDescription('Try again.')

        let attempts = 0
        await page.route(`https://filament.test${initial.url}`, (route) => {
            attempts++
            if (failure === 'lost response') return route.abort()
            return route.fulfill({
                status: 403,
                headers: { 'X-Inertia': 'true' },
                json: initial,
            })
        })
        const other = page.getByRole('button', { name: 'Invite another' })
        await other.click()
        await expect(page.getByText(/couldn't confirm/)).toBeVisible()
        await expect(address).toHaveValue(email)
        await expect(address).toHaveAccessibleDescription('')
        await expect(other).toBeDisabled()
        await expect(
            page.getByRole('button', { name: 'Invite', exact: true }),
        ).toBeDisabled()
        await expect(page.getByRole('button', { name: 'Join' })).toBeEnabled()
        await address.press('Enter')
        expect(attempts).toBe(1)
    })
}

test('Enter uses Save before a sibling submitter and follows a replaced submit action', async (context) => {
    const field = input('name', 'Name', 'text', { live: { onBlur: true } })
    const button = (key) => ({
        type: 'button',
        key,
        props: { label: key, submit: true, arguments: { key } },
    })
    const editor = form(null, { name: '' }, [field, button('form.original')])
    delete editor.props.submitDirectly
    const invitation = form('Save', { email: '' }, [
        input('email', 'Email', 'email'),
    ])
    invitation.key = 'invitation'
    invitation.schema[0].key = 'invitation.email'
    const repeat = button('repeat')
    repeat.props.submit = 'invitation'
    const options = { schema: [editor, invitation, repeat] }
    const page = await start(context, account('login', options))
    const requests = []
    await page.route('https://filament.test/admin/login', (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        if (!request.component)
            return route.fulfill({
                headers: { 'X-Inertia': 'true' },
                json: account('login', options),
            })
        return route.fulfill({
            json: {
                result: null,
                state: request.state,
                schema: [field, button('form.publish')],
            },
        })
    })
    await page.getByLabel('Email').fill(email)
    await page.getByLabel('Email').press('Enter')
    await expect.poll(() => requests.length).toBe(1)
    await expect(page.getByRole('button', { name: 'Save' })).toBeEnabled()
    await page.getByLabel('Name').fill('Asha')
    await page.getByLabel('Name').blur()
    await expect(
        page.getByRole('button', { name: 'form.publish' }),
    ).toBeVisible()
    await page.getByLabel('Name').press('Enter')
    await expect.poll(() => requests.length).toBe(3)
    expect(requests[0]).toEqual({ email })
    expect(requests[2]).toMatchObject({
        method: 'submit',
        arguments: { key: 'form.publish' },
    })
})

test('Enter follows a named header action and reports only the submitted direct form’s result', async (context) => {
    const editor = form(null, { email }, [
        {
            type: 'slot',
            key: 'form.header',
            props: { slot: 'header' },
            schemaLayout: { alignment: 'end' },
            schema: [
                {
                    type: 'button',
                    key: 'form.header.invite',
                    props: { label: 'Invite', submit: 'form' },
                },
            ],
        },
        input('email', 'Invitee', 'email'),
    ])
    editor.props.successNotification = { title: 'Invitation sent' }
    editor.props.failureNotification = { title: 'Could not send invitation' }
    const other = form('Join', { email: '' }, [
        input('email', 'Member', 'email'),
    ])
    other.key = 'other'
    other.schema[0].key = 'other.email'
    const options = { schema: [other, editor] }
    const page = await start(context, account('login', options))
    const requests = []
    const pending = Promise.withResolvers()
    context.after(() => pending.resolve())
    await page.route(`https://filament.test${loginUrl}`, async (route) => {
        requests.push(route.request().headers()['x-filament-form'])
        await pending.promise
        return route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: account(
                'login',
                options,
                requests.length === 1 ? { email: 'Already invited.' } : {},
            ),
        })
    })
    const invitee = page.getByLabel('Invitee')
    await invitee.press('Enter')
    const status = page.getByRole('status').filter({ hasText: 'Submitting…' })
    await expect(status).toHaveCSS('position', 'absolute')
    await expect(page.getByRole('button', { name: 'Invite' })).toHaveAttribute(
        'aria-busy',
        'true',
    )
    pending.resolve()
    const popups = page.getByRole('region', { name: 'Notifications' })
    await expect(invitee).toHaveAccessibleDescription('Already invited.')
    await expect(status).toHaveCount(0)
    await expect(popups).toContainText('Could not send invitation')
    await expect(page.locator('form').getByText('Could not send')).toHaveCount(
        0,
    )
    await expect(page.getByLabel('Member')).toHaveAccessibleDescription('')
    await page.getByRole('button', { name: 'Invite' }).click()
    await expect(popups).toContainText('Invitation sent')
    await expect(popups).not.toContainText('Could not send invitation')
    expect(requests).toEqual(['form', 'form'])
})

test('a form lays out its footer with the primary action and submits fields in both slots', async (context) => {
    const editor = form(null, { 'header.name': '', 'footer.name': '' }, [
        {
            type: 'slot',
            key: 'form.header',
            props: { slot: 'header' },
            schema: [input('header.name', 'First name', 'text')],
        },
        text('Check your details before saving.'),
        {
            type: 'slot',
            key: 'form.footer',
            props: { slot: 'footer' },
            schemaLayout: { alignment: 'end' },
            schema: [
                input('footer.name', 'Last name', 'text'),
                link('Cancel', '/admin'),
            ],
        },
        submitAction({
            type: 'button',
            key: 'form.submitAction.submit',
            props: {
                label: 'Save',
                submit: true,
                arguments: { publish: true },
            },
        }),
    ])
    delete editor.props.submitDirectly
    editor.props.successNotification = {
        title: 'Profile saved',
        body: 'Ada is up to date.',
    }
    editor.props.failureNotification = { title: 'Profile not saved' }
    const page = await start(context, account('login', { schema: [editor] }))
    await page.setViewportSize({ width: 800, height: 600 })
    const requests = []
    const pending = Promise.withResolvers()
    await page.route(`https://filament.test${loginUrl}`, async (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        if (requests.length === 1) {
            return route.fulfill({
                json: {
                    result: null,
                    errors: { 'footer.name': 'Enter a last name.' },
                },
            })
        }
        await pending.promise
        return route.fulfill({
            json: {
                result: null,
                submitted: { state: request.state, schema: editor.schema },
            },
        })
    })
    const first = page.getByLabel('First name')
    const last = page.getByLabel('Last name')
    const save = page.getByRole('button', { name: 'Save' })
    const cancel = page.getByRole('link', { name: 'Cancel' })
    await first.fill('Ada')
    await first.press('Enter')
    await expect(last).toBeFocused()
    const popups = page.getByRole('region', { name: 'Notifications' })
    await expect(last).toHaveAccessibleDescription('Enter a last name.')
    await expect(popups).toContainText('Profile not saved')
    // The popup summarizes the errors, so the field's own error isn't repeated beside Save.
    await expect(page.locator('.fi-fo-actions-error')).toBeEmpty()
    await last.fill('Lovelace')
    const button = await save.boundingBox()
    const linkBox = await cancel.boundingBox()
    expect(linkBox.x).toBeLessThan(button.x)
    expect(
        Math.abs(linkBox.y + linkBox.height / 2 - button.y - button.height / 2),
    ).toBeLessThan(2)
    await save.click()
    await expect(save).toBeDisabled()
    await last.press('Enter')
    pending.resolve()
    await expect(
        popups.getByRole('listitem', { name: 'Profile saved' }),
    ).toContainText('Ada is up to date.')
    expect(requests).toHaveLength(2)
    expect(requests[0].arguments).toEqual({ publish: true })
    expect(requests[1]).toMatchObject({
        component: 'form',
        method: 'submit',
        state: { 'header.name': 'Ada', 'footer.name': 'Lovelace' },
    })
})

test('an ordinary page posts autofilled controls and hidden fields without sending edits', async (context) => {
    const support = {
        component: 'filament/Page',
        url: '/admin/support',
        version: null,
        props: {
            localization,
            panel,
            errors: {},
            page: {
                title: 'Support',
                heading: 'Contact support',
                methodsUrl: '/admin/tickets',
                schema: [
                    form(
                        'Send request',
                        {
                            'contact.email': '',
                            source: 'other',
                            queue: 'billing',
                            region: null,
                            quantity: null,
                        },
                        [
                            input('contact.email', 'Contact email', 'email', {
                                live: { onBlur: false, debounce: 1 },
                            }),
                            input('source', 'Source', 'text'),
                            {
                                ...hidden('queue'),
                                props: {
                                    name: 'queue',
                                    live: { onBlur: false, debounce: 1 },
                                },
                            },
                            {
                                type: 'select',
                                key: 'form.region',
                                props: {
                                    name: 'region',
                                    label: 'Region',
                                    options: [{ value: 'eu', label: 'Europe' }],
                                },
                            },
                            input('quantity', 'Quantity', 'integer', {
                                required: false,
                                step: 1,
                            }),
                            {
                                ...text('Choose a region'),
                                hiddenWhen: {
                                    not: {
                                        eq: [
                                            { state: 'region' },
                                            { value: null },
                                        ],
                                    },
                                },
                            },
                        ],
                    ),
                ],
            },
        },
    }
    const page = await start(context, support)
    await expect(page.getByRole('navigation')).toBeVisible()
    await expect(page.getByRole('heading')).toHaveText('Contact support')
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const contact = page.getByLabel('Contact email')
    await contact.fill('initial@example.com')
    await contact.blur()
    const queue = page.locator('input[type=hidden][name=queue]')
    await queue.evaluate((input) => {
        input.value = 'support'
        input.dispatchEvent(new Event('input', { bubbles: true }))
    })
    await expect(queue).toHaveValue('support')
    await contact.evaluate((control, address) => {
        Object.getOwnPropertyDescriptor(
            HTMLInputElement.prototype,
            'value',
        ).set.call(control, address)
    }, email)
    await expect(contact).toHaveValue(email)
    await expect(page.getByText('Choose a region')).toBeVisible()
    const increase = page.getByRole('button', { name: 'Increase quantity' })
    await expect(increase).toBeVisible()
    await queue.evaluate((input) => {
        input.value = 'priority'
    })
    support.props.errors = { 'contact.email': 'Use a work address.' }
    await visit(page, 'button', 'Send request', '/admin/tickets', support, {
        'contact.email': email,
        source: 'other',
        queue: 'priority',
        region: null,
        quantity: null,
    })
    await expect(contact).toHaveAccessibleDescription('Use a work address.')
    await expect(contact).toBeFocused()
    await expect(contact).toHaveValue(email)
    await expect(page.getByText('Choose a region')).toBeVisible()
    await expect(increase).toBeVisible()
    await expect(page.getByLabel('Source')).toHaveValue('other')
    expect(requests).toEqual(['https://filament.test/admin/tickets'])
})

test('direct submit actions reject method arguments and apply `resetFormAfterSubmit` only on success', async (context) => {
    const options = {
        schema: [
            form(null, { email: '', name: 'Guest', passcode: null }, [
                {
                    ...input('email', 'Email', 'email'),
                    hiddenWhen: {
                        eq: [{ state: 'name' }, { value: 'Anonymous' }],
                    },
                },
                input('name', 'Name', 'text'),
                input('passcode', 'Passcode', 'password'),
                {
                    type: 'button',
                    key: 'form.unsupported',
                    props: {
                        label: 'Unsupported',
                        submit: true,
                        arguments: { repeat: true },
                    },
                },
            ]),
            {
                type: 'button',
                key: 'repeat',
                props: {
                    label: 'Add another',
                    submit: 'form',
                    resetFormAfterSubmit: ['email', 'passcode'],
                },
            },
        ],
    }
    const page = await start(context, account('register', options))
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const address = page.getByLabel('Email')
    const name = page.getByLabel('Name')
    const code = page.getByLabel('Passcode')
    await address.fill(email)
    await name.fill('Ada')
    await code.fill(password)
    await page.getByRole('button', { name: 'Unsupported' }).click()
    await expect(page.getByRole('main').getByRole('alert')).toContainText(
        'do not support action arguments',
    )
    expect(requests).toEqual([])

    const sent = { email, name: 'Ada', passcode: password }
    await visit(
        page,
        'button',
        'Add another',
        '/admin/register',
        account('register', options, { name: 'Try again.' }),
        sent,
    )
    await expect(name).toHaveAccessibleDescription('Try again.')
    await expect(name).toHaveValue('Ada')
    await expect(code).toHaveValue('')
    await name.fill('Anonymous')
    await expect(address).toHaveCount(0)
    await code.fill(password)
    await visit(
        page,
        'button',
        'Add another',
        '/admin/register',
        account('register', { ...options, notification: 'Added.' }),
        { name: 'Anonymous', passcode: password },
    )
    await expect(popup(page, 'Added.')).toBeVisible()
    await expect(name).toHaveValue('Guest')
    await expect(address).toHaveValue(email)
    await expect(code).toHaveValue('')

    await name.fill('Asha')
    await code.fill(password)
    options.schema[0].props.state.name = 'Asha'
    await visit(
        page,
        'button',
        'Add another',
        '/admin/register',
        account('register', { ...options, notification: 'Updated.' }),
        { email, name: 'Asha', passcode: password },
    )
    await expect(popup(page, 'Updated.')).toBeVisible()
    await expect(name).toHaveValue('Asha')
})

test('changing initial direct form state resets only that form on a preserved page', async (context) => {
    const first = account('resetPassword', {
        email,
        token: 'first-link',
    })
    first.props.panel = authenticated
    const page = await start(context, first)
    const secret = page.getByLabel('Password', { exact: true })
    await secret.fill(password)
    const secondEmail = 'grace@example.com'
    const next = account('resetPassword', {
        email: secondEmail,
        token: 'second-link',
    })
    await visit(page, 'menuitem', 'Sign out', signOut.props.url, next, {})
    await expect(page.getByLabel('Email address')).toHaveValue(secondEmail)
    await expect(secret).toHaveValue('')
    await expect(page.locator('input[type=hidden][name=token]')).toHaveValue(
        'second-link',
    )
    await expect(page).toHaveURL('https://filament.test/admin/resetPassword')
    await secret.fill(password)
    await page.getByLabel('Confirm password').fill(password)
    await visit(
        page,
        'button',
        'Reset password',
        next.props.page.methodsUrl,
        next,
        {
            email: secondEmail,
            password,
            password_confirmation: password,
            token: 'second-link',
        },
    )
})

test('header presence follows a direct-submit field without sending its value', async (context) => {
    const page = await start(context, {
        component: 'filament/Page',
        url: '/admin/profile',
        version: null,
        props: {
            localization,
            panel,
            errors: {},
            page: {
                title: 'Profile',
                heading: 'Profile',
                methodsUrl: '/admin/profile',
                header: [
                    {
                        type: 'presence',
                        key: 'header.presence',
                        props: {
                            subscription: {
                                channel: 'private-profile',
                                scope: 'viewer',
                            },
                        },
                    },
                ],
                schema: [
                    form('Save', { name: 'Private' }, [
                        input('name', 'Name', 'text'),
                    ]),
                ],
            },
        },
    })
    const focus = { form: 'form', path: 'name' }
    const requests = []
    await page.route('https://filament.test/admin/profile', (route) => {
        requests.push(route.request().postDataJSON())
        return route.fulfill({
            json: { result: [{ name: 'Ada', fields: [focus] }] },
        })
    })
    await page.getByRole('textbox').focus()
    await expect(page.locator('header')).toContainText('Ada')
    await expect(page.locator('.fi-presence-focus')).toContainText('Ada')
    await expect
        .poll(() => requests.at(-1))
        .toMatchObject({
            method: 'filament:presence',
            arguments: { focus },
            state: {},
        })
})

for (const custom of [false, true]) {
    test(`a ${custom ? 'custom' : 'standard'} page header keeps the heading and calls the page method`, async (context) => {
        const key = custom ? 'header.export' : 'headerActions.export'
        const action = {
            type: 'button',
            key,
            props: {
                label: 'Export reports',
                action: { method: 'action', writing: false },
            },
        }
        const page = await start(context, {
            component: 'filament/Page',
            url: '/admin/reports',
            version: null,
            props: {
                localization,
                panel,
                errors: {},
                page: {
                    title: 'Reports',
                    heading: 'Quarterly reports',
                    subheading: 'Latest financial results',
                    methodsUrl: '/admin/reports?year=2026',
                    schema: [text('Report details')],
                    ...(custom
                        ? {
                              header: [text('2026 results'), action],
                              headerLayout: { alignment: 'between' },
                          }
                        : { headerActions: [action] }),
                },
            },
        })
        const heading = page.getByRole('heading', { level: 1 })
        await expect(heading).toHaveText('Quarterly reports')
        const button = page.getByRole('button', { name: 'Export reports' })
        await expect(page.locator('header')).toContainText('Export reports')
        await expect(page.locator('.fi-page-content')).toHaveText(
            'Report details',
        )
        if (custom) {
            await expect(heading).toHaveCSS('position', 'absolute')
            await expect(
                page.getByText('Latest financial results'),
            ).toHaveCount(0)
            await expect(
                page.locator('header [data-alignment="between"]'),
            ).toContainText('2026 results')
        } else {
            await expect(
                page.getByText('Latest financial results'),
            ).toBeVisible()
            expect((await button.boundingBox()).y).toBeGreaterThan(
                (await heading.boundingBox()).y,
            )
            await page.setViewportSize({ width: 1024, height: 768 })
            expect((await button.boundingBox()).x).toBeGreaterThan(
                (await heading.boundingBox()).x,
            )
            await page.locator('html').evaluate((root) => (root.dir = 'rtl'))
            expect((await button.boundingBox()).x).toBeLessThan(
                (await heading.boundingBox()).x,
            )
        }

        await page.route(
            'https://filament.test/admin/reports?year=2026',
            (route) => route.fulfill({ json: { result: null } }),
        )
        const request = page.waitForRequest(
            (request) => request.method() === 'POST',
        )
        await button.press('Enter')
        expect((await request).postDataJSON()).toMatchObject({
            component: key,
            method: 'action',
        })
        await assertAccessible(page)
    })
}

const checkoutMethodsUrl = '/admin/checkout?order=42'

function checkout(options) {
    return {
        component: 'filament/Page',
        url: '/admin/checkout',
        version: null,
        props: {
            localization,
            panel,
            errors: {},
            page: {
                title: 'Checkout',
                heading: 'Checkout',
                methodsUrl: checkoutMethodsUrl,
                ...options,
            },
        },
    }
}

test('the page header and form footer submit only the named address form', async (context) => {
    const editor = (key, label) => ({
        type: 'form',
        key,
        props: { submitActionLabel: `Save ${key}`, state: { name: '' } },
        schema: [{ ...input('name', label, 'text'), key: `${key}.name` }],
    })
    const address = editor('address', 'Street name')
    const initial = checkout({
        headerActions: [
            {
                type: 'button',
                key: 'headerActions.save',
                props: {
                    label: 'Update address',
                    submit: 'address',
                    arguments: { source: 'header' },
                },
            },
        ],
        schema: [editor('payment', 'Cardholder name'), address],
    })
    const page = await start(context, initial)
    const requests = []
    let pending = Promise.withResolvers()
    context.after(() => pending.resolve())
    await page.route(
        `https://filament.test${checkoutMethodsUrl}`,
        async (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            if (requests.length === 1) {
                return route.fulfill({
                    json: { result: null, errors: { name: 'Unknown street.' } },
                })
            }
            await pending.promise
            return route.fulfill({
                json: {
                    result: null,
                    submitted: {
                        state: { name: request.state.name.toUpperCase() },
                        schema: address.schema,
                    },
                },
            })
        },
    )

    const street = page.getByLabel('Street name')
    const cardholder = page.getByLabel('Cardholder name')
    const header = page.getByRole('button', { name: 'Update address' })
    const footer = page.getByRole('button', { name: 'Save address' })
    await cardholder.fill('Ada Lovelace')
    await street.fill('Unknown')
    await header.click()
    await expect(street).toHaveAccessibleDescription('Unknown street.')
    await expect(street).toBeFocused()
    await expect(cardholder).toHaveAccessibleDescription('')

    await street.fill('Oak')
    await header.click()
    await expect.poll(() => requests.length).toBe(2)
    await expect(header).toBeDisabled()
    await expect(footer).toBeDisabled()
    await expect(
        page.getByRole('button', { name: 'Save payment' }),
    ).toBeEnabled()
    await street.press('Enter')
    pending.resolve()
    await expect(street).toHaveValue('OAK')
    await expect(street).toHaveAccessibleDescription('')
    await expect(header).toBeEnabled()

    pending = Promise.withResolvers()
    await street.fill('Elm')
    await footer.click()
    await expect.poll(() => requests.length).toBe(3)
    await expect(header).toBeDisabled()
    await expect(footer).toBeDisabled()
    await expect(
        page.getByRole('button', { name: 'Save payment' }),
    ).toBeEnabled()
    await street.press('Enter')
    pending.resolve()
    await expect(street).toHaveValue('ELM')
    await expect(header).toBeEnabled()
    await expect(cardholder).toHaveValue('Ada Lovelace')

    const submission = (name, previous, methodArguments = {}) => ({
        component: 'address',
        method: 'submit',
        arguments: methodArguments,
        state: { name },
        updated: ['name'],
        old: { name: previous },
    })
    expect(requests).toEqual([
        submission('Unknown', '', { source: 'header' }),
        submission('Oak', 'Unknown', { source: 'header' }),
        submission('Elm', 'OAK'),
    ])
})

test('a custom page subheading opens and confirms a shared footer action', async (context) => {
    const initial = checkout({
        breadcrumbs: [
            { label: 'Orders', url: '/admin/orders' },
            { label: 'Draft', url: 'javascript:alert(1)' },
            { label: 'Checkout' },
        ],
        headingSchema: [
            { ...text('Review order'), key: 'heading.title' },
            { type: 'text', props: { content: 'Pending', badge: true } },
        ],
        headingLayout: { rootHeadingLevel: 3 },
        subheadingSchema: [
            {
                type: 'shortcut',
                key: 'subheading.shortcut',
                props: { label: 'Send receipt', target: 'footer.send' },
            },
        ],
        schema: [text('Order details')],
        footer: [
            confirmedButton(
                'footer.send',
                {
                    label: 'Send',
                    hiddenTrigger: true,
                    action: { method: 'action', writing: true },
                },
                {
                    props: {
                        heading: 'Send receipt?',
                        submitActionLabel: 'Confirm',
                    },
                },
            ),
        ],
    })
    const page = await start(context, initial)
    const requests = []
    await page.route(`https://filament.test${checkoutMethodsUrl}`, (route) => {
        requests.push(route.request().postDataJSON())
        return route.fulfill({ json: { result: null } })
    })
    await expect(page).toHaveTitle('Checkout - Acme')
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Checkout')
    await expect(page.locator('.fi-breadcrumbs')).toBeHidden()
    await page.setViewportSize({ width: 900, height: 720 })
    const trail = page.getByRole('navigation', { name: 'Breadcrumb' })
    await expect(trail.getByRole('link')).toHaveAttribute(
        'href',
        '/admin/orders',
    )
    await expect(trail.locator('[aria-current="page"]')).toHaveText('Checkout')
    await expect(page.getByText('Review order')).toBeVisible()
    const title = await page.getByText('Review order').boundingBox()
    const badge = await page.getByText('Pending').boundingBox()
    expect(badge.x).toBeGreaterThan(title.x + title.width)
    await page.getByRole('button', { name: 'Send receipt' }).press('Enter')
    const dialog = page.getByRole('alertdialog', { name: 'Send receipt?' })
    await expect(dialog).toBeVisible()
    expect(requests).toEqual([])
    await dialog.getByRole('button', { name: 'Confirm' }).click()
    await expect(dialog).toBeHidden()
    expect(requests).toMatchObject([
        {
            component: 'footer.send',
            method: 'action',
            arguments: { source: 'subheading.shortcut' },
        },
    ])
})

test('panel actions post once through Inertia without changing ordinary URL actions', async (context) => {
    const login = account('login')
    const registration = account('register')
    const post = (label, url) => ({
        type: 'button',
        key: label,
        props: { label, url, postToUrl: true },
    })
    login.props.panel = {
        ...panel,
        userMenu: {
            name: 'Ada',
            before: [],
            groups: [
                [
                    post('Switch', '/switch'),
                    post('Remote', 'https://other.test/'),
                ],
            ],
        },
    }
    registration.props.panel = login.props.panel
    registration.props.page.schema.push(post('Download', '/download'))
    const page = await start(context, login)
    const secret = page.getByLabel('Password', { exact: true })
    await secret.fill(password)
    await page.evaluate(() => {
        document.cookie = 'XSRF-TOKEN=example%3D; Path=/'
    })
    const requests = []
    page.on('request', (request) => requests.push(request))
    await page.getByRole('button', { name: 'User menu' }).click()
    await page.getByRole('menuitem', { name: 'Remote' }).click()
    await expect(
        page.getByText('POST navigation requires a same-origin URL.'),
    ).toBeVisible()
    expect(requests).toHaveLength(0)
    await page.getByRole('button', { name: 'Dismiss notification' }).click()

    const hold = Promise.withResolvers()
    await page.route('https://filament.test/switch', async (route) => {
        await hold.promise
        await route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: registration,
        })
    })
    const action = page.getByRole('menuitem', { name: 'Switch' })
    await page.getByRole('button', { name: 'User menu' }).click()
    await page.evaluate(() => {
        document.addEventListener(
            'inertia:before',
            (event) => event.preventDefault(),
            { once: true },
        )
    })
    await action.click()
    await page.getByRole('button', { name: 'User menu' }).click()
    await expect(action).toBeEnabled()
    expect(requests).toHaveLength(0)
    await action.evaluate((button) => {
        button.click()
        button.click()
    })
    await page.getByRole('button', { name: 'User menu' }).click()
    await expect(action).toBeDisabled()
    await expect.poll(() => requests.length).toBe(1)
    expect(requests[0].method()).toBe('POST')
    expect(requests[0].headers()['x-inertia']).toBe('true')
    expect(requests[0].headers()['x-xsrf-token']).toBe('example=')
    expect(requests[0].postDataJSON()).toEqual({})
    hold.resolve()
    await expect(page.getByRole('heading')).toHaveText('Sign up')
    await page.getByRole('button', { name: 'User menu' }).click()
    await expect(action).toBeEnabled()
    await page.keyboard.press('Escape')
    await expect(secret).toHaveValue('')
    expect(requests).toHaveLength(1)

    await page.route('https://filament.test/download', (route) =>
        route.fulfill({ status: 204 }),
    )
    await page.getByRole('button', { name: 'Download' }).click()
    await expect.poll(() => requests.length).toBe(2)
    expect(requests[1].method()).toBe('POST')
    expect(requests[1].isNavigationRequest()).toBe(true)
    expect(requests[1].headers()['x-inertia']).toBeUndefined()
})

test('login posts a boolean `remember`, displays validation errors and never remembers the password', async (context) => {
    const page = await start(context, account('login'))
    await expect(page.getByRole('heading')).toHaveText('Sign in')
    await expect(page.getByRole('link')).toHaveCount(0)
    await expect(page.getByRole('navigation')).toHaveCount(0)
    const address = page.getByLabel('Email address')
    const secret = page.getByLabel('Password', { exact: true })
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(address).toBeFocused()
    await address.fill(email)
    await page.getByRole('button', { name: 'Sign in' }).click()
    await expect(secret).toBeFocused()
    await secret.fill(password)
    await page.getByRole('button', { name: 'Show password' }).click()
    await expect(secret).toHaveAttribute('type', 'text')
    await visit(
        page,
        'button',
        'Sign in',
        loginUrl,
        account('login', {}, { email: 'Invalid credentials.' }),
        { email, password, remember: false },
    )
    await expect(address).toHaveAccessibleDescription('Invalid credentials.')
    await expect(page.getByText('Invalid credentials.')).toHaveCount(1)
    await expect(address).toBeFocused()
    await expect(address).toHaveValue(email)
    await expect(secret).toHaveValue('')
    await expect(secret).toHaveAttribute('type', 'password')
    expect(
        await page.evaluate(() => JSON.stringify(history.state)),
    ).not.toContain(password)
    await assertAccessible(page)

    await secret.fill(password)
    const remember = page.getByRole('checkbox', { name: 'Remember me' })
    await remember.press('Space')
    await expect(remember).toBeChecked()
    const dashboard = {
        component: 'filament/Page',
        url: '/admin',
        version: null,
        encryptHistory: true,
        props: {
            localization,
            panel: authenticated,
            page: {
                heading: 'Dashboard',
                title: 'Dashboard',
                methodsUrl: '/methods',
                schema: [],
            },
            errors: {},
        },
    }
    await visit(page, 'button', 'Sign in', loginUrl, dashboard, {
        email,
        password,
        remember: true,
    })
    await expect(page.getByRole('button', { name: 'User menu' })).toBeVisible()
    await expect(page.getByRole('main')).toBeFocused()
    await visit(
        page,
        'menuitem',
        'Sign out',
        signOut.props.url,
        { ...account('login'), clearHistory: true },
        {},
    )
    await expect(page.getByRole('heading')).toHaveText('Sign in')
    await expect(address).toBeFocused()
    await expect(page.locator('[aria-live="polite"]')).toHaveText('Sign in')
    await expect(secret).toHaveValue('')

    await page.route('https://filament.test/admin', (route) =>
        route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: account('login'),
        }),
    )
    await Promise.all([
        page.waitForRequest('https://filament.test/admin'),
        page.goBack(),
    ])
    await expect(page).toHaveURL(`https://filament.test${loginUrl}`)
    await expect(page.getByRole('heading')).toHaveText('Sign in')
})

test('registration leads to verification with separate resend and sign-out actions', async (context) => {
    const registrationUrl = '/admin/register'
    const page = await start(context, account('login', { registrationUrl }))
    await expect(
        page.getByRole('link', { name: 'sign up for an account' }),
    ).toBeVisible()
    await assertAccessible(page)
    await visit(
        page,
        'link',
        'sign up for an account',
        registrationUrl,
        account('register'),
    )
    await expect(
        page.getByRole('link', { name: 'Back to login' }),
    ).toHaveAttribute('href', loginUrl)
    await page.getByLabel('Name').fill('Ada')
    await page.getByLabel('Email address').fill(email)
    await page.getByLabel('Password', { exact: true }).fill(password)
    await page.getByLabel('Confirm password').fill(password)
    await visit(
        page,
        'button',
        'Sign up',
        registrationUrl,
        account('verifyEmail'),
        {
            name: 'Ada',
            email,
            password,
            password_confirmation: password,
        },
    )
    await expect(page.getByRole('heading')).toHaveText(
        'Verify your email address',
    )
    await expect(
        page.getByText(`Follow the link sent to ${email}.`),
    ).toBeVisible()
    await expect(page.locator('input')).toHaveCount(0)
    await expect(page.locator('form')).toHaveCount(0)
    await page.route('https://filament.test/admin/verifyEmail', (route) =>
        route.fulfill({ json: { result: null } }),
    )
    const resend = page.waitForRequest(
        'https://filament.test/admin/verifyEmail',
    )
    await page
        .getByRole('button', { name: 'Resend verification email' })
        .click()
    expect((await resend).postDataJSON()).toMatchObject({
        component: 'resend',
        method: 'action',
    })
    await expect(page.getByText('Email sent.').first()).toBeVisible()
    await page.getByRole('button', { name: 'Dismiss notification' }).click()
    await visit(
        page,
        'menuitem',
        'Sign out',
        signOut.props.url,
        account('login'),
        {},
    )
    await expect(page.getByRole('heading')).toHaveText('Sign in')
})

test('a verification page without the resend form still offers sign-out', async (context) => {
    const prompt = account('verifyEmail')
    const [header] = prompt.props.page.schema[0].schema[0].schema
    prompt.props.page.schema = [header]
    const page = await start(context, prompt)
    await expect(page.getByRole('heading')).toHaveText(
        'Verify your email address',
    )
    await expect(page.getByRole('button')).toHaveCount(1)
    await visit(
        page,
        'menuitem',
        'Sign out',
        signOut.props.url,
        account('login'),
        {},
    )
    await expect(page.getByRole('heading')).toHaveText('Sign in')
})

test('the reset request submits only the email and announces the server notification', async (context) => {
    const passwordRequestUrl = '/admin/forgotPassword'
    const page = await start(context, account('login', { passwordRequestUrl }))
    await visit(
        page,
        'link',
        'Forgot password?',
        passwordRequestUrl,
        account('forgotPassword'),
    )
    await page.getByLabel('Email address').fill(email)
    await visit(
        page,
        'button',
        'Send email',
        passwordRequestUrl,
        account('forgotPassword', { notification: 'Check your email.' }),
        { email },
    )
    await expect(popup(page, 'Check your email.')).toBeVisible()
    await expect(page.locator('[aria-live="polite"]')).toContainText(
        'Check your email.',
    )
    await visit(page, 'link', 'Back to login', loginUrl, account('login'))
    await expect(page.getByRole('heading')).toHaveText('Sign in')
})

test('a password reset posts the supplied email and token and shows token errors', async (context) => {
    const reset = { email, token: 'example-token' }
    const page = await start(context, account('resetPassword', reset))
    await expect(page.getByLabel('Email address')).toHaveValue(email)
    await page.getByLabel('Password', { exact: true }).fill(password)
    await page.getByLabel('Confirm password').fill(password)
    await visit(
        page,
        'button',
        'Reset password',
        '/admin/resetPassword',
        account('resetPassword', reset, { token: 'This link expired.' }),
        {
            email,
            token: 'example-token',
            password,
            password_confirmation: password,
        },
    )
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(
        'This link expired.',
    )
    await expect(page.getByLabel('Password', { exact: true })).toHaveValue('')
    await expect(page.getByLabel('Confirm password')).toHaveValue('')
    await assertAccessible(page)
})

test('a centered login fits narrow screens and can fill one half of a split page', async (context) => {
    const login = account('login')
    const page = await start(context, login)
    const card = page.locator('section')
    await expect(card).toBeVisible()
    const small = await card.boundingBox()
    expect(small.x).toBeGreaterThan(0)
    expect(small.x * 2 + small.width).toBeCloseTo(320)
    await page.setViewportSize({ width: 1440, height: 900 })
    const centered = await card.boundingBox()
    expect(centered.width).toBe(448)
    expect(centered.x * 2 + centered.width).toBeCloseTo(1440)
    expect(centered.y * 2 + centered.height).toBeCloseTo(900, 0)
    await expect(card.locator('.fi-section-content')).toHaveCSS(
        'padding',
        '48px',
    )
    await expect(card.getByRole('button', { name: 'Sign in' })).toHaveCSS(
        'width',
        '352px',
    )

    login.props.page.schemaLayout = { columns: { lg: 2 }, gap: 'none' }
    login.props.page.schema.push({
        type: 'center',
        props: { extraAttributes: { id: 'photo' } },
        schema: [text('Workspace')],
    })
    const split = await start(context, login)
    await split.setViewportSize({ width: 1440, height: 900 })
    await expect(split.locator('#photo')).toBeVisible()
    expect(await split.locator('#photo').boundingBox()).toEqual({
        x: 720,
        y: 0,
        width: 720,
        height: 900,
    })
    const left = await split.locator('section').boundingBox()
    expect(left.x * 2 + left.width).toBeCloseTo(720)
    expect(left.y * 2 + left.height).toBeCloseTo(900, 0)
})

test('a centered schema follows the responsive container and local width expressions', async (context) => {
    const login = account('login', {
        schema: [
            form('Continue', { email: '' }, [
                {
                    type: 'center',
                    props: { maxWidth: 'container' },
                    expressions: {
                        maxWidth: {
                            if: [
                                { filled: { state: 'email' } },
                                { value: 'sm' },
                                { value: 'container' },
                            ],
                        },
                    },
                    schema: [input('email', 'Email address', 'email')],
                },
            ]),
        ],
    })
    const page = await start(context, login)
    const content = page.locator('.fi-sc-center-content')
    await page.setViewportSize({ width: 1440, height: 900 })
    await expect(content).toHaveCSS('width', '1280px')
    await page.setViewportSize({ width: 1100, height: 900 })
    await expect(content).toHaveCSS('width', '1024px')
    await page.getByLabel('Email address').fill(email)
    await expect(content).toHaveCSS('width', '384px')
})

test('a custom login schema lays out the header outside the section and keeps live edits local', async (context) => {
    const options = {
        title: 'Staff portal',
        methodsUrl: '/staff/session',
        schemaLayout: { columns: { md: 2 } },
        schema: [
            {
                type: 'simple-header',
                props: {
                    heading: 'Welcome back',
                    logo: false,
                    extraAttributes: { id: 'welcome' },
                },
                schema: [text('Use your work account.')],
            },
            section(
                form('Continue', { email: null, password: null }, [
                    input('email', 'Work email', 'email', {
                        placeholder: 'you@work.test',
                        live: { onBlur: true, debounce: null },
                    }),
                    {
                        ...text('Never share your password.'),
                        hiddenWhen: { not: { filled: { state: 'email' } } },
                    },
                    input('password', 'Passphrase', 'password', {
                        live: { onBlur: false, debounce: 1 },
                    }),
                ]),
            ),
        ],
    }
    const page = await start(context, account('login', options))
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    await expect(page).toHaveTitle('Staff portal - Acme')
    await expect(page.locator('#welcome h1')).toHaveText('Welcome back')
    await expect(page.getByText('Use your work account.')).toBeVisible()
    await expect(page.locator('section header, .fi-logo')).toHaveCount(0)
    await expect(page.getByRole('checkbox')).toHaveCount(0)
    const address = page.getByLabel('Work email')
    await expect(address).toHaveAttribute('placeholder', 'you@work.test')
    const notice = page.getByText('Never share your password.')
    await expect(notice).toHaveCount(0)
    await address.fill(email)
    await expect(notice).toBeVisible()
    const secret = page.getByLabel('Passphrase')
    await secret.fill(password)
    await page.setViewportSize({ width: 1280, height: 800 })
    const heading = await page.locator('#welcome').boundingBox()
    const card = await page.locator('section').boundingBox()
    expect(card.x).toBeGreaterThan(heading.x + heading.width)
    expect(card.width).toBeGreaterThan(400)
    await assertAccessible(page)
    await visit(
        page,
        'button',
        'Continue',
        options.methodsUrl,
        account('login', options, { password: 'Try again.' }),
        { email, password },
    )
    await expect(secret).toHaveAccessibleDescription('Try again.')
    await expect(secret).toHaveValue('')
    await expect(secret).toBeFocused()
    expect(requests).toEqual([`https://filament.test${options.methodsUrl}`])
})

test('a custom account form submits boolean fields and clears renamed passwords', async (context) => {
    const options = {
        schema: [
            form('Continue', { passcode: '', updates: true, terms: false }, [
                input('passcode', 'Access code', 'password', {
                    revealable: true,
                    allowHtmlValidationMessages: true,
                }),
                {
                    type: 'checkbox',
                    key: 'form.updates',
                    props: {
                        name: 'updates',
                        label: 'Email updates',
                        inline: true,
                    },
                },
                {
                    type: 'checkbox',
                    key: 'form.terms',
                    props: {
                        name: 'terms',
                        label: 'Accept terms',
                        inline: false,
                    },
                },
            ]),
        ],
    }
    const page = await start(context, account('register', options))
    const code = page.getByLabel('Access code')
    await code.fill(password)
    await page.getByRole('button', { name: 'Show password' }).click()
    await page.getByRole('checkbox', { name: 'Email updates' }).uncheck()
    await page.getByRole('checkbox', { name: 'Accept terms' }).check()
    await visit(
        page,
        'button',
        'Continue',
        '/admin/register',
        account('register', options, {
            registration: {
                passcode: ['Invalid <strong>code</strong>.'],
                account: 'Contact your administrator.',
            },
        }),
        { passcode: password, updates: false, terms: true },
    )
    await expect(code).toHaveAccessibleDescription('Invalid code.')
    await expect(
        page.locator('.fi-fo-field-wrp-error-message strong'),
    ).toHaveText('code')
    await expect(page.locator('.fi-fo-actions-error')).toHaveText(
        'Contact your administrator.',
    )
    await expect(code).toHaveValue('')
    await expect(code).toHaveAttribute('type', 'password')
})

test('clearing a multiple account select submits an empty list without including unavailable fields', async (context) => {
    const topics = (name, props = {}) => ({
        type: 'select',
        key: `form.${name}`,
        props: {
            name,
            label: name,
            multiple: true,
            options: [{ value: 'draft', label: 'Draft' }],
            ...props,
        },
    })
    const options = {
        schema: [
            form('Continue', { topics: ['draft'], locked: [], other: [] }, [
                topics('topics'),
                topics('locked', { disabled: true }),
                { ...topics('other'), hidden: true },
            ]),
        ],
    }
    const page = await start(context, account('register', options))
    await page.getByRole('button', { name: 'Remove Draft' }).click()
    await visit(
        page,
        'button',
        'Continue',
        '/admin/register',
        account('register', options),
        {
            topics: [],
        },
    )
})

test('a static account select drives expressions locally and submits its native value', async (context) => {
    const options = {
        schema: [
            form('Continue', { region: 'eu', password: null }, [
                input('password', 'Password', 'password'),
                {
                    type: 'select',
                    key: 'form.region',
                    props: {
                        name: 'region',
                        label: 'Region',
                        live: { onBlur: false, debounce: null },
                        options: [
                            { value: 'eu', label: 'Europe' },
                            { value: 'us', label: 'United States' },
                        ],
                    },
                },
                {
                    ...text('US account'),
                    hiddenWhen: { eq: [{ state: 'region' }, { value: 'eu' }] },
                },
                {
                    type: 'select',
                    key: 'form.city',
                    props: {
                        name: 'city',
                        label: 'City',
                        searchesServer: true,
                        options: [],
                    },
                },
                {
                    type: 'file-upload',
                    props: { name: 'avatar', label: 'Avatar' },
                },
                {
                    type: 'repeater',
                    props: { name: 'contacts', label: 'Contacts' },
                    schema: [],
                },
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const region = page.getByRole('combobox', { name: 'Region' })
    await expect(region).toHaveValue('eu')
    await expect(page.getByRole('combobox', { name: 'City' })).toBeDisabled()
    await expect(page.getByText('Avatar')).toHaveCount(0)
    await expect(page.getByText('Contacts')).toHaveCount(0)
    await expect(page.getByText('US account')).toHaveCount(0)
    await page.getByLabel('Password').fill(password)
    await region.selectOption('us')
    await expect(page.getByText('US account')).toBeVisible()
    await visit(
        page,
        'button',
        'Continue',
        loginUrl,
        account('login', options, { region: 'Choose another region.' }),
        { region: 'us', password },
    )
    await expect(region).toHaveAccessibleDescription('Choose another region.')
    await expect(region).toBeFocused()
    expect(requests).toEqual([`https://filament.test${loginUrl}`])
})

test('account submit actions target their enclosing form or its key and respect native validation', async (context) => {
    const options = {
        schema: [
            form(null, { email: null, password: null }, [
                input('email', 'Email address', 'email', {
                    extraInputAttributes: { id: 'querySelector' },
                }),
                input('password', 'Password', 'password', {
                    extraInputAttributes: { id: 'querySelectorAll' },
                }),
                {
                    type: 'button',
                    key: 'form.submit',
                    props: { label: 'Submit here', submit: true },
                },
            ]),
            {
                type: 'button',
                key: 'submit',
                props: { label: 'Submit outside', submit: 'form' },
            },
        ],
    }
    const page = await start(context, account('login', options))
    const address = page.getByLabel('Email address')
    const secret = page.getByLabel('Password')
    await page.getByRole('button', { name: 'Submit outside' }).click()
    await expect(address).toBeFocused()
    await address.fill(email)
    for (const name of ['Submit here', 'Submit outside']) {
        await secret.fill(password)
        await visit(
            page,
            'button',
            name,
            loginUrl,
            account('login', { ...options, notification: name }),
            { email, password },
        )
        await expect(popup(page, name)).toBeVisible()
        await expect(secret).toHaveValue('')
    }
})

test('Enter respects a customized submit action on an ordinary form after a live update', async (context) => {
    const field = input('name', 'Name', 'text', { live: { onBlur: true } })
    const schema = (label) => [
        field,
        {
            type: 'button',
            key: 'form.other',
            props: { label: 'Other', submit: true },
        },
        submitAction({
            type: 'button',
            key: 'form.submitAction.submit',
            props: { label, submit: true, arguments: { publish: true } },
            hiddenWhen: { eq: [{ state: 'name' }, { value: 'hidden' }] },
            expressions: {
                label: {
                    if: [
                        { filled: { state: 'name' } },
                        { value: label },
                        { value: '' },
                    ],
                },
                disabled: { eq: [{ state: 'name' }, { value: 'disabled' }] },
            },
        }),
    ]
    const editor = form(null, { name: '' }, schema('Publish'))
    delete editor.props.submitDirectly
    const page = await start(context, account('login', { schema: [editor] }))
    const requests = []
    await page.route(`https://filament.test${loginUrl}`, (route) => {
        const request = route.request().postDataJSON()
        requests.push(request)
        return route.fulfill({
            json: {
                result: null,
                state: request.state,
                schema: schema('Publish now'),
            },
        })
    })
    const name = page.getByLabel('Name')
    const primary = page.locator('form > .fi-sc-actions > .fi-fo-submit')
    await expect(primary).toHaveCount(0)
    await name.fill('Asha')
    await expect(primary).toHaveText('Publish')
    await name.fill('hidden')
    await expect(primary).toHaveCount(0)
    await name.press('Enter')
    await name.fill('disabled')
    await expect(primary).toBeDisabled()
    await name.press('Enter')
    await name.fill('Harbour')
    await name.blur()
    await expect(primary).toHaveText('Publish now')
    await name.press('Enter')
    await expect
        .poll(() => requests.map(({ method }) => method))
        .toEqual(['afterStateUpdated', 'submit'])
    expect(requests[1].arguments).toEqual({ publish: true })
})

test('confirming a login action submits the enclosing account form exactly once', async (context) => {
    const label = {
        if: [
            { state: 'remember' },
            { value: 'Sign in and remember me' },
            { value: 'Sign in' },
        ],
    }
    const button = confirmedButton(
        'form.submitAction.submit',
        {
            label: 'Sign in',
            submit: true,
            color: 'success',
            icon: 'heroicon-arrow-right',
        },
        {
            props: { heading: 'Sign in', submitActionLabel: 'Proceed' },
            expressions: { heading: label },
        },
    )
    const options = {
        schema: [
            form(null, { email, password: null, remember: false }, [
                input('email', 'Email address', 'email', {
                    extraInputAttributes: { id: 'requestSubmit' },
                }),
                input('password', 'Password', 'password', {
                    extraInputAttributes: { id: 'reportValidity' },
                }),
                {
                    type: 'checkbox',
                    key: 'form.remember',
                    props: {
                        name: 'remember',
                        label: 'Remember me',
                        inline: true,
                    },
                },
                submitAction({ ...button, expressions: { label } }),
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const secret = page.getByLabel('Password')
    const login = page.getByRole('button', { name: 'Sign in' })
    await expect(login).toHaveAttribute(
        'data-rendered-key',
        'form.submitAction.submit',
    )
    await expect(login).toHaveClass(/fi-fo-submit/)
    await login.click()
    await expect(secret).toBeFocused()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    expect(requests).toEqual([])

    await secret.fill(password)
    const remember = page.getByRole('checkbox', { name: 'Remember me' })
    await remember.check()
    await expect(login).toHaveText('Sign in and remember me')
    await login.click()
    await expect(
        page.getByRole('alertdialog', { name: 'Sign in and remember me' }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    await expect(login).toBeFocused()
    await expect(secret).toHaveValue(password)
    await remember.uncheck()
    expect(requests).toEqual([])

    const hold = Promise.withResolvers()
    const target = `https://filament.test${loginUrl}`
    await page.route(
        target,
        async (route) => {
            await hold.promise
            await route.fulfill({
                headers: { 'X-Inertia': 'true' },
                json: account('login', options, { email: 'Check your email.' }),
            })
        },
        { times: 1 },
    )
    await secret.press('Enter')
    await page.getByRole('button', { name: 'Proceed' }).click()
    await expect(login).toBeFocused()
    hold.resolve()
    await expect(page.getByLabel('Email address')).toBeFocused()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    expect(requests).toEqual([target])

    await secret.fill(password)
    await secret.press('Enter')
    await visit(
        page,
        'button',
        'Proceed',
        loginUrl,
        account('login', { ...options, notification: 'Submitted' }),
        { email, password, remember: false },
    )
    await expect(popup(page, 'Submitted')).toBeVisible()
    await expect(secret).toHaveValue('')
    expect(requests).toEqual([target, target])
})

test('account errors reveal collapsed fields without resetting other disclosures', async (context) => {
    const options = {
        schema: [
            form('Continue', { email, password: null }, [
                {
                    ...section(input('email', 'Email address', 'email')),
                    key: 'form.contact',
                    props: {
                        heading: 'Contact',
                        collapsible: true,
                        collapsed: true,
                    },
                },
                {
                    ...section(text('Additional instructions')),
                    props: {
                        heading: 'Help',
                        collapsible: true,
                        collapsed: true,
                    },
                },
                input('password', 'Password', 'password', { revealable: true }),
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const address = page.getByLabel('Email address')
    await expect(address).toBeHidden()
    await page.getByRole('button', { name: 'Help' }).click()
    await expect(page.getByText('Additional instructions')).toBeVisible()
    const secret = page.getByLabel('Password', { exact: true })
    await secret.fill(password)
    await page.getByRole('button', { name: 'Show password' }).click()
    await expect(secret).toHaveAttribute('type', 'text')
    await visit(
        page,
        'button',
        'Continue',
        loginUrl,
        account('login', options, {
            contact: 'Check your contact details.',
            email: 'Check your address.',
        }),
        { email, password },
    )
    await expect(address).toHaveAccessibleDescription('Check your address.')
    await expect(page.getByText('Check your contact details.')).toBeVisible()
    await expect(page.getByRole('main').getByRole('alert')).toBeEmpty()
    await expect(address).toBeFocused()
    await expect(page.getByText('Additional instructions')).toBeVisible()
    await expect(secret).toHaveValue('')
    await expect(secret).toHaveAttribute('type', 'password')
})

test('a group error reveals its collapsed parent without an invalid control', async (context) => {
    const contact = {
        ...section(input('email', 'Email address', 'email')),
        key: 'form.contact',
    }
    const options = {
        schema: [
            form('Continue', { email }, [
                {
                    ...section(contact),
                    props: {
                        heading: 'Account',
                        collapsible: true,
                        collapsed: true,
                    },
                },
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const accountToggle = page.getByRole('button', { name: 'Account' })
    await expect(accountToggle).toHaveAttribute('aria-expanded', 'false')
    await visit(
        page,
        'button',
        'Continue',
        loginUrl,
        account('login', options, { contact: 'Check your contact details.' }),
        { email },
    )
    await expect(page.getByText('Check your contact details.')).toBeVisible()
    await expect(accountToggle).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('main').getByRole('alert')).toBeEmpty()
    await expect(page.locator('[aria-invalid="true"]')).toHaveCount(0)
})

test('native account validation reveals collapsed fields and respects a later focus change', async (context) => {
    const page = await start(
        context,
        account('login', {
            schema: [
                form('Continue', { email: null, password: null }, [
                    {
                        ...section(input('email', 'Email address', 'email')),
                        props: {
                            heading: 'Contact',
                            collapsible: true,
                            collapsed: true,
                        },
                    },
                    input('password', 'Password', 'password', {
                        extraInputAttributes: { id: 'contains' },
                    }),
                ]),
            ],
        }),
    )
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const address = page.getByLabel('Email address')
    const secret = page.getByLabel('Password')
    const submit = page.getByRole('button', { name: 'Continue' })
    await expect(address).toBeHidden()
    await submit.click()
    await expect(address).toBeFocused()
    await address.fill('malformed')
    await address.evaluate((input) => {
        input.addEventListener('invalid', (event) => {
            if (!event.defaultPrevented && input.validity.typeMismatch) {
                input.dataset.reported = input.validationMessage
            }
        })
    })
    await page.getByRole('button', { name: 'Contact' }).click()
    await expect(address).toBeHidden()
    await submit.click()
    await expect(address).toBeFocused()
    await expect(address).toHaveAttribute('data-reported', /.+/)
    await page.getByRole('button', { name: 'Contact' }).click()
    await expect(address).toBeHidden()
    await submit.evaluate((button) => {
        button.click()
        button.form.elements.namedItem('password').focus()
    })
    await expect(address).toBeVisible()
    await page.waitForFunction(() => !document.getAnimations().length)
    await expect(secret).toBeFocused()
    expect(requests).toEqual([])
})

test('the account error summary includes deduplicated registration errors for expression-hidden fields', async (context) => {
    const options = {
        schema: [
            form('Register', { code: null, email: '' }, [
                {
                    ...input('code', 'Invitation code', 'password', {
                        allowHtmlValidationMessages: true,
                    }),
                    hiddenWhen: { filled: { state: 'email' } },
                },
                input('email', 'Email address', 'email'),
            ]),
        ],
    }
    const page = await start(context, account('register', options))
    const code = page.getByLabel('Invitation code')
    await code.fill(password)
    await page.getByLabel('Email address').fill(email)
    await expect(code).toHaveCount(0)
    await visit(
        page,
        'button',
        'Register',
        '/admin/register',
        account('register', options, {
            code: ['Enter a <em>code</em>.', 'Enter a <em>code</em>.'],
        }),
        { email },
    )
    const summary = page.getByRole('main').getByRole('alert')
    await expect(summary).toHaveText('Enter a code.')
    await expect(summary.locator('em')).toHaveText('code')
    await page.getByLabel('Email address').clear()
    await expect(code).toHaveValue('')
    await expect(summary).toBeEmpty()
})

test('a sibling account action cannot resubmit while an Inertia response is pending', async (context) => {
    const options = {
        schema: [
            form('Continue', { email }, [
                input('email', 'Email address', 'email'),
            ]),
            {
                type: 'button',
                key: 'resend',
                props: { label: 'Send again', submit: 'form' },
            },
        ],
    }
    const page = await start(context, account('forgotPassword', options))
    const target = 'https://filament.test/admin/forgotPassword'
    const requests = []
    const hold = Promise.withResolvers()
    await page.route(target, async (route) => {
        requests.push(route.request().postDataJSON())
        await hold.promise
        await route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: account('forgotPassword', {
                ...options,
                notification: `Sent ${requests.length}`,
            }),
        })
    })
    const submit = page.getByRole('button', { name: 'Continue' })
    const sibling = page.getByRole('button', { name: 'Send again' })
    await submit.click()
    await expect(submit).toBeDisabled()
    await expect.poll(() => requests.length).toBe(1)
    await expect(sibling).toBeDisabled()
    await sibling.click({ force: true })
    hold.resolve()
    await expect(popup(page, 'Sent 1')).toBeVisible()
    await expect(submit).toBeEnabled()
    await expect(sibling).toBeEnabled()
    expect(requests).toEqual([{ email }])
    await sibling.click()
    await expect(popup(page, 'Sent 2')).toBeVisible()
})

test('local account edits reconcile dynamic field types for expressions and native submission', async (context) => {
    const options = {
        schema: [
            form('Continue', { mode: 'text', 'plan.amount': ' 12.50 ' }, [
                input('mode', 'Input type', 'text'),
                {
                    ...input('plan.amount', 'Amount', 'text'),
                    expressions: { type: { state: 'mode' } },
                },
                {
                    ...text('Numeric value'),
                    hiddenWhen: {
                        not: {
                            eq: [{ state: 'plan.amount' }, { value: 12.5 }],
                        },
                    },
                },
            ]),
        ],
    }
    const page = await start(context, account('register', options))
    const mode = page.getByLabel('Input type')
    const notice = page.getByText('Numeric value')
    await expect(notice).toHaveCount(0)
    await mode.fill('numeric')
    await expect(notice).toBeVisible()
    await visit(
        page,
        'button',
        'Continue',
        '/admin/register',
        account('register', options),
        { mode: 'numeric', 'plan.amount': 12.5 },
    )
    await mode.fill('text')
    await expect(notice).toHaveCount(0)
    await visit(
        page,
        'button',
        'Continue',
        '/admin/register',
        account('register', options),
        { mode: 'text', 'plan.amount': '12.5' },
    )
})

test('Enter follows the conditional account submit action without bypassing it', async (context) => {
    const options = {
        schema: [
            form(null, { email, password: null }, [
                input('email', 'Email address', 'email'),
                input('password', 'Password', 'password'),
                {
                    type: 'button',
                    key: 'form.login',
                    props: { label: 'Log in', submit: true },
                    hiddenWhen: {
                        eq: [{ state: 'password' }, { value: 'hidden' }],
                    },
                    expressions: {
                        disabled: {
                            eq: [{ state: 'password' }, { value: 'disabled' }],
                        },
                    },
                },
                {
                    type: 'button',
                    key: 'form.alternate',
                    props: { label: 'Alternate', submit: true },
                },
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const requests = []
    await page.route(`https://filament.test${loginUrl}`, (route) => {
        requests.push(route.request().postDataJSON())
        return route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: account('login', { ...options, notification: 'Submitted' }),
        })
    })
    const secret = page.getByLabel('Password')
    const submit = page.getByRole('button', { name: 'Log in' })
    await secret.fill('hidden')
    await expect(submit).toHaveCount(0)
    await secret.press('Enter')
    await secret.fill('disabled')
    await expect(submit).toBeDisabled()
    await secret.press('Enter')
    await secret.fill(password)
    await expect(submit).toBeEnabled()
    await submit.evaluate((button) =>
        button.addEventListener('click', () => {
            button.dataset.clicked = 'yes'
        }),
    )
    await secret.press('Enter')
    await expect(popup(page, 'Submitted')).toBeVisible()
    await expect(submit).toHaveAttribute('data-clicked', 'yes')
    expect(requests).toEqual([{ email, password }])
})

test('Enter activates a sibling account action targeting the form by key', async (context) => {
    const options = {
        schema: [
            confirmedButton(
                'login',
                { label: 'Log in', submit: 'form' },
                {
                    props: {
                        heading: 'Sign in?',
                        submitActionLabel: 'Proceed',
                    },
                },
            ),
            form(null, { email, password: null }, [
                input('email', 'Email address', 'email'),
                input('password', 'Password', 'password'),
                {
                    type: 'button',
                    key: 'form.alternate',
                    props: { label: 'Alternate', submit: true },
                },
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const secret = page.getByLabel('Password')
    await secret.fill(password)
    await page.route(`https://filament.test${loginUrl}`, (route) =>
        route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: account('login', { ...options, notification: 'Submitted' }),
        }),
    )
    await secret.press('Enter')
    await page.getByRole('button', { name: 'Proceed' }).click()
    await expect(popup(page, 'Submitted')).toBeVisible()
    await expect(secret).toHaveValue('')
})
