import { build } from 'esbuild'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import { confirmedButton } from './fixtures/repeater.mjs'

const bundle = await build({
    stdin: {
        resolveDir: 'ui',
        contents: `
            import { createInertiaApp } from '@inertiajs/react'
            import { createPageResolver } from './react/pages'

            void createInertiaApp({ resolve: createPageResolver(), progress: false })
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

const panel = { id: 'admin', path: '/admin', brandName: 'Acme', navigation: [] }
const authenticated = { ...panel, logoutUrl: '/admin/logout' }
const loginUrl = '/admin/login'
const email = 'ada@example.com'
const password = 'example password'

const text = (content) => ({ type: 'text', props: { content } })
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
    props: { submitActionLabel, state },
    schema,
})

function account(
    screen,
    { registrationUrl, passwordRequestUrl, email: address, ...options } = {},
    errors = {},
) {
    const [title, submit = title] = {
        login: ['Sign in'],
        register: ['Sign up'],
        forgotPassword: ['Forgot password?', 'Send email'],
        resetPassword: ['Reset your password', 'Reset password'],
        verifyEmail: ['Verify your email address', 'Resend verification email'],
    }[screen]
    const header = {
        type: 'simple-header',
        props: { logo: panel.brandName, heading: title },
        schemaLayout: { alignment: 'center' },
        schema: [],
    }
    if (registrationUrl) {
        header.schema.push(
            text('Or'),
            link('sign up for an account', registrationUrl),
        )
    } else if (screen === 'verifyEmail') {
        header.schema.push(text(`Follow the link sent to ${email}.`))
    } else if (screen !== 'login') {
        header.schema.push(link('Back to login', loginUrl))
    }

    const fields = []
    if (screen === 'register') fields.push(input('name', 'Name', 'text'))
    if (screen !== 'verifyEmail') {
        fields.push(
            input('email', 'Email address', 'email', { readOnly: !!address }),
        )
    }
    if (['login', 'register', 'resetPassword'].includes(screen)) {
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
            screen === 'login'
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

    return {
        component: 'filament/Auth',
        url: `/admin/${screen}`,
        version: null,
        props: {
            panel: screen === 'verifyEmail' ? authenticated : panel,
            authPage: {
                screen,
                title,
                schema: [
                    {
                        type: 'center',
                        props: { maxWidth: 'md' },
                        schema: [section(header, form(submit, state, fields))],
                    },
                ],
                submitUrl: `/admin/${screen}`,
                ...options,
            },
            errors,
        },
    }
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
    await expect(
        page.getByRole('navigation').getByRole('button', { name: 'Sign out' }),
    ).toBeVisible()
    await visit(
        page,
        'button',
        'Sign out',
        authenticated.logoutUrl,
        { ...account('login'), clearHistory: true },
        {},
    )
    await expect(page.getByRole('heading')).toHaveText('Sign in')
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
    await visit(
        page,
        'button',
        'Resend verification email',
        '/admin/verifyEmail',
        account('verifyEmail', { status: 'Email sent.' }),
        {},
    )
    await expect(page.getByRole('status')).toHaveText('Email sent.')
    await visit(
        page,
        'button',
        'Sign out',
        authenticated.logoutUrl,
        account('login'),
        {},
    )
    await expect(page.getByRole('heading')).toHaveText('Sign in')
})

test('a verification page without the resend form still offers sign-out', async (context) => {
    const prompt = account('verifyEmail')
    const [header] = prompt.props.authPage.schema[0].schema[0].schema
    prompt.props.authPage.schema = [header]
    const page = await start(context, prompt)
    await expect(page.getByRole('heading')).toHaveText(
        'Verify your email address',
    )
    await expect(page.getByRole('button')).toHaveCount(1)
    await visit(
        page,
        'button',
        'Sign out',
        authenticated.logoutUrl,
        account('login'),
        {},
    )
    await expect(page.getByRole('heading')).toHaveText('Sign in')
})

test('the reset request submits only the email and announces the server status', async (context) => {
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
        account('forgotPassword', { status: 'Check your email.' }),
        { email },
    )
    await expect(page.getByRole('status')).toHaveText('Check your email.')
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
            ...reset,
            password,
            password_confirmation: password,
        },
    )
    await expect(page.getByRole('alert')).toHaveText('This link expired.')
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

    login.props.authPage.schemaLayout = { columns: { lg: 2 }, gap: 'none' }
    login.props.authPage.schema.push({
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
        submitUrl: '/staff/session',
        schemaLayout: { columns: { md: 2 } },
        schema: [
            {
                type: 'simple-header',
                props: {
                    heading: 'Welcome back',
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
        options.submitUrl,
        account('login', options, { password: 'Try again.' }),
        { email, password },
    )
    await expect(secret).toHaveAccessibleDescription('Try again.')
    await expect(secret).toHaveValue('')
    await expect(secret).toBeFocused()
    expect(requests).toEqual([`https://filament.test${options.submitUrl}`])
})

test('a custom account form submits boolean fields and clears renamed passwords', async (context) => {
    const options = {
        schema: [
            form('Continue', { passcode: '', updates: true, terms: false }, [
                input('passcode', 'Access code', 'password', {
                    revealable: true,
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
                passcode: ['Invalid code.'],
                account: 'Contact your administrator.',
            },
        }),
        { passcode: password, updates: false, terms: true },
    )
    await expect(code).toHaveAccessibleDescription('Invalid code.')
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
            account('login', { ...options, status: name }),
            { email, password },
        )
        await expect(page.getByRole('status')).toHaveText(name)
        await expect(secret).toHaveValue('')
    }
})

test('confirming a login action submits the enclosing account form exactly once', async (context) => {
    const options = {
        schema: [
            form(null, { email, password: null }, [
                input('email', 'Email address', 'email', {
                    extraInputAttributes: { id: 'requestSubmit' },
                }),
                input('password', 'Password', 'password', {
                    extraInputAttributes: { id: 'reportValidity' },
                }),
                confirmedButton(
                    'form.login',
                    { label: 'Sign in', submit: true },
                    {
                        props: {
                            heading: 'Sign in?',
                            submitActionLabel: 'Proceed',
                        },
                    },
                ),
            ]),
        ],
    }
    const page = await start(context, account('login', options))
    const requests = []
    page.on('request', (request) => requests.push(request.url()))
    const secret = page.getByLabel('Password')
    const login = page.getByRole('button', { name: 'Sign in' })
    await login.click()
    await expect(secret).toBeFocused()
    await expect(page.getByRole('alertdialog')).toHaveCount(0)
    expect(requests).toEqual([])

    await secret.fill(password)
    await login.click()
    await page.getByRole('button', { name: 'Cancel' }).click()
    await expect(login).toBeFocused()
    await expect(secret).toHaveValue(password)
    expect(requests).toEqual([])

    await secret.press('Enter')
    await visit(
        page,
        'button',
        'Proceed',
        loginUrl,
        account('login', { ...options, status: 'Submitted' }),
        { email, password },
    )
    await expect(page.getByRole('status')).toHaveText('Submitted')
    await expect(secret).toHaveValue('')
    expect(requests).toEqual([`https://filament.test${loginUrl}`])
})

test('account errors reveal collapsed fields without resetting other disclosures', async (context) => {
    const options = {
        schema: [
            form('Continue', { email, password: null }, [
                {
                    ...section(input('email', 'Email address', 'email')),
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
        account('login', options, { email: 'Check your address.' }),
        { email, password },
    )
    await expect(address).toHaveAccessibleDescription('Check your address.')
    await expect(address).toBeFocused()
    await expect(page.getByText('Additional instructions')).toBeVisible()
    await expect(secret).toHaveValue('')
    await expect(secret).toHaveAttribute('type', 'password')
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
                    ...input('code', 'Invitation code', 'password'),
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
            code: ['Enter a code.', 'Enter a code.'],
        }),
        { email },
    )
    await expect(page.getByRole('alert')).toHaveText('Enter a code.')
    await page.getByLabel('Email address').clear()
    await expect(code).toHaveValue('')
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
                status: `Sent ${requests.length}`,
            }),
        })
    })
    const submit = page.getByRole('button', { name: 'Continue' })
    const sibling = page.getByRole('button', { name: 'Send again' })
    await submit.click()
    await expect(submit).toBeDisabled()
    await expect.poll(() => requests.length).toBe(1)
    await sibling.click()
    hold.resolve()
    await expect(page.getByRole('status')).toHaveText('Sent 1')
    await expect(submit).toBeEnabled()
    expect(requests).toEqual([{ email }])
    await sibling.click()
    await expect(page.getByRole('status')).toHaveText('Sent 2')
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
            json: account('login', { ...options, status: 'Submitted' }),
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
    await expect(page.getByRole('status')).toHaveText('Submitted')
    await expect(submit).toHaveAttribute('data-clicked', 'yes')
    expect(requests).toEqual([{ email, password }])
})

test('Enter activates a sibling account action targeting the form by key', async (context) => {
    const options = {
        schema: [
            form(null, { email, password: null }, [
                input('email', 'Email address', 'email'),
                input('password', 'Password', 'password'),
            ]),
            {
                type: 'button',
                key: 'login',
                props: { label: 'Log in', submit: 'form' },
            },
        ],
    }
    const page = await start(context, account('login', options))
    const secret = page.getByLabel('Password')
    await secret.fill(password)
    await page.route(`https://filament.test${loginUrl}`, (route) =>
        route.fulfill({
            headers: { 'X-Inertia': 'true' },
            json: account('login', { ...options, status: 'Submitted' }),
        }),
    )
    await secret.press('Enter')
    await expect(page.getByRole('status')).toHaveText('Submitted')
    await expect(secret).toHaveValue('')
})
