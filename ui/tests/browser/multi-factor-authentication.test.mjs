import { readFile } from 'node:fs/promises'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const app = { id: 'app', enabled: true }
const email = { id: 'email', enabled: true }
const key = 'multiFactorAuthentication'
const instructions =
    "Please save the following recovery codes in a safe place. They will only be shown once, but you'll need them if you lose access to your authenticator app:"

function authentication(mode, providers, overrides = {}) {
    return {
        type: 'multi-factor-authentication',
        key,
        props: {
            mode,
            providers,
            recoverable: true,
            regenerableRecoveryCodes: true,
            revealablePasswords: true,
            ...overrides,
        },
    }
}

test('a challenge sends email on first selection, clears the previous code when switching methods and accepts recovery', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [authentication('challenge', [app, email])],
        (request) => {
            requests.push(request)
            if (request.arguments.operation === 'send') {
                return { result: {}, notifications: [{ title: 'Code sent' }] }
            }
            if (request.arguments.operation === 'resend') {
                return { result: {}, notifications: [{ title: 'Code resent' }] }
            }
            return request.arguments.provider === 'recovery'
                ? { result: { redirectUrl: '#verified' } }
                : { result: null, errors: { code: 'Invalid code.' } }
        },
    )
    const group = page.getByRole('radiogroup', {
        name: 'How would you like to verify?',
    })
    const first = group.getByRole('radio', { name: 'Authenticator app' })
    await expect(first).toBeChecked()
    await checkAccessibility(page)
    const code = page.getByRole('textbox')
    await code.fill('012345')
    await code.press('Enter')
    await expect(code).toHaveAccessibleDescription('Invalid code.')
    expect(requests).toHaveLength(1)
    await first.press('ArrowDown')
    await expect(code).toHaveValue('')
    await expect(page.getByText('Invalid code.')).toHaveCount(0)
    await expect(page.getByText('Code sent').first()).toBeVisible()
    await first.click()
    await group.getByRole('radio', { name: 'Email verification codes' }).click()
    await page.getByRole('button', { name: 'Send a new code by email' }).click()
    await expect(page.getByText('Code resent').first()).toBeVisible()
    await expect(code).toBeFocused()
    await first.click()
    const switchCode = page.getByRole('button', {
        name: 'Use a recovery code instead',
    })
    await switchCode.click()
    const recovery = page.getByLabel('Recovery code', { exact: true })
    await expect(recovery).toHaveAttribute('type', 'password')
    await expect(recovery).toBeFocused()
    await recovery.fill('discarded')
    await page
        .getByRole('button', { name: 'Use a code from your authenticator app' })
        .click()
    await expect(code).toBeFocused()
    await expect(code).toHaveValue('')
    await switchCode.click()
    await recovery.fill('example-recovery')
    await page.getByRole('button', { name: 'Confirm sign in' }).click()
    await expect(page).toHaveURL(/#verified$/)
    expect(requests).toEqual(
        [
            { operation: 'challenge', provider: 'app', code: '012345' },
            { operation: 'send', provider: 'email' },
            { operation: 'resend', provider: 'email' },
            {
                operation: 'challenge',
                provider: 'recovery',
                code: 'example-recovery',
            },
        ].map((methodArguments) => ({
            component: key,
            arguments: methodArguments,
            method: 'authenticate',
            state: {},
        })),
    )
})

test('a default email challenge sends once in `StrictMode` and does not send again on remount', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [authentication('challenge', [{ ...app, enabled: false }, email])],
        ({ arguments: methodArguments }) => {
            requests.push(methodArguments)
            return { result: {}, notifications: [{ title: 'Code sent' }] }
        },
        (page) =>
            page.addInitScript(() => {
                document.addEventListener('DOMContentLoaded', () =>
                    document.body.setAttribute('data-strict', ''),
                )
            }),
    )
    await expect(page.getByText('Code sent').first()).toBeVisible()
    await expect(page.getByRole('radio')).toHaveCount(0)
    const code = page.getByRole('textbox', { name: 'Email verification code' })
    await code.fill('example-code')
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pagehide', { persisted: true }),
        ),
    )
    await expect(code).toHaveValue('')
    await page.getByRole('button', { name: 'Send a new code by email' }).click()
    await expect(code).toBeFocused()
    expect(requests).toEqual([
        { operation: 'send', provider: 'email' },
        { operation: 'resend', provider: 'email' },
    ])
})

test('a localized recovery field keeps codes left-to-right and respects the password reveal setting', async (context) => {
    const page = await schemaPage(
        context,
        [authentication('challenge', [app], { revealablePasswords: false })],
        undefined,
        (page) =>
            page.addInitScript(() => {
                window.exampleLocalization = {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-panels::auth/multi-factor/app/provider.login_form.code.actions.use_recovery_code.label':
                            'استخدام رمز الاسترداد',
                        'filament-panels::auth/multi-factor/app/provider.login_form.recovery_code.label':
                            'رمز الاسترداد',
                    },
                }
            }),
    )
    await expect(page.getByRole('radiogroup')).toHaveCount(0)
    const choice = page.getByRole('button', { name: 'استخدام رمز الاسترداد' })
    await expect(choice).toHaveCSS('direction', 'rtl')
    await choice.click()
    const code = page.getByLabel('رمز الاسترداد', { exact: true })
    await expect(code).toHaveCSS('direction', 'ltr')
    await expect(code).toHaveAttribute('type', 'password')
    await expect(
        page.getByRole('button', { name: 'Show password' }),
    ).toHaveCount(0)
})

test('first setup handles `422` errors, keeps credentials local and waits for recovery codes to be saved', async (context) => {
    const requests = []
    const codes = ['sample-one', 'sample-two']
    const page = await schemaPage(
        context,
        [authentication('setup', [{ ...app, enabled: false }])],
        ({ arguments: methodArguments }) => {
            requests.push(methodArguments)
            return methodArguments.operation === 'begin'
                ? {
                      result: {
                          secret: 'example-key',
                          qrCode: 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg"/>',
                      },
                  }
                : { result: { recoveryCodes: codes, redirectUrl: '#complete' } }
        },
    )
    await page.route(
        'http://filament.test/',
        (route) =>
            route.fulfill({
                status: 422,
                json: { errors: { password: ['Invalid password.'] } },
            }),
        { times: 1 },
    )
    await page.getByRole('button', { name: 'Set up authenticator app' }).click()
    const password = page.getByLabel('Current password')
    await password.fill('wrong')
    await password.press('Enter')
    await expect(password).toHaveAccessibleDescription('Invalid password.')
    await password.fill('example-password')
    await password.press('Enter')
    await expect(page.getByRole('img', { name: /QR code/ })).toBeVisible()
    await expect(page.getByRole('textbox', { name: 'Setup key' })).toHaveValue(
        'example-key',
    )
    await expect(password).toHaveCount(0)
    const code = page.getByRole('textbox', { name: /6-digit/ })
    await expect(code).toBeFocused()
    await checkAccessibility(page)
    await code.fill('001234')
    await code.press('Enter')
    await expect(page.getByRole('listitem')).toHaveText(codes)
    await expect(page.getByText(instructions, { exact: true })).toBeVisible()
    await expect(page.getByLabel('Setup key')).toHaveCount(0)
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog')).toBeVisible()
    await checkAccessibility(page)
    expect(await page.evaluate(() => history.state)).toBeNull()
    await page.evaluate(() => {
        Object.defineProperty(window, 'isSecureContext', { value: true })
        Object.defineProperty(navigator, 'clipboard', {
            value: {
                writeText: async (text) => {
                    window.copied = text
                },
            },
        })
    })
    await page.getByRole('button', { name: 'Copy', exact: true }).click()
    expect(await page.evaluate(() => window.copied)).toBe(codes.join('\n'))
    const download = page.waitForEvent('download')
    await page.getByRole('button', { name: 'Download' }).click()
    const file = await download
    expect(await readFile(await file.path(), 'utf-8')).toBe(codes.join('\n'))
    await expect(page).toHaveURL('http://filament.test/')
    await page.getByRole('button', { name: 'Continue' }).click()
    await expect(page).toHaveURL(/#complete$/)
    await expect(page.getByText('sample-one')).toHaveCount(0)
    expect(requests).toEqual([
        { operation: 'begin', provider: 'app', password: 'example-password' },
        { operation: 'confirm', provider: 'app', code: '001234' },
    ])
})

test('adding email requires existing proof, resends the pending enrollment and ignores an external redirect', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [authentication('setup', [app, { ...email, enabled: false }])],
        ({ arguments: methodArguments }) => {
            requests.push(methodArguments)
            return {
                result:
                    methodArguments.operation === 'confirm'
                        ? { redirectUrl: '//other.test/' }
                        : {},
            }
        },
    )
    await expect(page.getByRole('button')).toHaveCount(1)
    await page
        .getByRole('button', { name: 'Set up email verification codes' })
        .click()
    await page
        .getByRole('button', { name: 'Use a recovery code instead' })
        .click()
    await page
        .getByLabel('Recovery code', { exact: true })
        .fill('example-proof')
    await page.getByRole('button', { name: 'Continue' }).click()
    await page.getByRole('button', { name: 'Send a new code by email' }).click()
    const code = page.getByRole('textbox', { name: 'Email verification code' })
    await code.fill('example-code')
    const navigation = page.waitForEvent('framenavigated')
    await code.press('Enter')
    await navigation
    await expect(page).toHaveURL('http://filament.test/')
    expect(requests).toEqual([
        {
            operation: 'begin',
            provider: 'email',
            proof: 'recovery',
            code: 'example-proof',
        },
        { operation: 'resend', provider: 'email' },
        { operation: 'confirm', provider: 'email', code: 'example-code' },
    ])
})

test('management sends email proof on request and uses `resend` for a replacement', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [authentication('profile', [email])],
        ({ arguments: methodArguments }) => {
            requests.push(methodArguments)
            return { result: {} }
        },
    )
    await page
        .getByRole('button', { name: 'Turn off email verification codes' })
        .click()
    const dialog = page.getByRole('dialog')
    await dialog
        .getByRole('button', { name: 'Send a code to your email' })
        .click()
    const code = dialog.getByRole('textbox')
    await code.fill('example-code')
    await dialog
        .getByRole('button', { name: 'Send a new code by email' })
        .click()
    await expect(code).toHaveValue('')
    expect(requests).toEqual([
        { operation: 'send', provider: 'email' },
        { operation: 'resend', provider: 'email' },
    ])
})

test('profile honors recovery settings and discards a late result after closing the dialog', async (context) => {
    const page = await schemaPage(context, [
        authentication('profile', [email, app], {
            regenerableRecoveryCodes: false,
        }),
    ])
    const pending = Promise.withResolvers()
    const requests = []
    await page.route('http://filament.test/', (route) => {
        requests.push(route.request().postDataJSON().arguments)
        if (requests.length === 1) return pending.resolve(route)
        return route.fulfill({ json: { result: { redirectUrl: '#disabled' } } })
    })
    await expect(page.getByText('Regenerate recovery codes')).toHaveCount(0)
    await checkAccessibility(page)
    await page
        .getByRole('button', { name: 'Turn off email verification codes' })
        .click()
    const dialog = page.getByRole('dialog')
    const code = dialog.getByRole('textbox', {
        name: 'Email verification code',
    })
    await code.fill('example-proof')
    await code.evaluate((input) => {
        input.form.requestSubmit()
        input.form.requestSubmit()
    })
    const previous = await pending.promise
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await page
        .getByRole('button', { name: 'Turn off authenticator app' })
        .click()
    await previous.fulfill({
        json: {
            result: { redirectUrl: '#stale' },
            notifications: [{ title: 'Stale response' }],
        },
    })
    await expect(code).toHaveValue('')
    await expect(page.getByText('Stale response')).toHaveCount(0)
    await expect(page).toHaveURL('http://filament.test/')
    await code.fill('other-proof')
    await dialog
        .getByRole('button', { name: 'Disable authenticator app' })
        .click()
    await expect(page).toHaveURL(/#disabled$/)
    expect(requests).toEqual([
        {
            operation: 'disable',
            provider: 'email',
            proof: 'email',
            code: 'example-proof',
        },
        {
            operation: 'disable',
            provider: 'app',
            proof: 'email',
            code: 'other-proof',
        },
    ])
})

test('regenerating recovery codes requires proof and clears the new codes before the page is cached', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [authentication('profile', [{ ...app, canDisable: false }])],
        ({ arguments: methodArguments }) => {
            requests.push(methodArguments)
            return { result: { recoveryCodes: ['new-example'] } }
        },
    )
    await expect(page.getByRole('button', { name: /Turn off/ })).toHaveCount(0)
    const regenerate = page.getByRole('button', {
        name: 'Regenerate recovery codes',
    })
    await regenerate.click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText(/invalidated immediately/)).toBeVisible()
    await expect(dialog.getByRole('radio', { name: /email/i })).toHaveCount(0)
    await dialog.getByRole('textbox').fill('000123')
    await dialog
        .getByRole('button', { name: 'Regenerate recovery codes' })
        .click()
    await expect(page.getByText('new-example')).toBeVisible()
    await expect(page.getByText(instructions, { exact: true })).toBeVisible()
    expect(requests).toEqual([
        {
            operation: 'regenerate',
            provider: 'app',
            proof: 'app',
            code: '000123',
        },
    ])
    await page.evaluate(() =>
        window.dispatchEvent(
            new PageTransitionEvent('pagehide', { persisted: true }),
        ),
    )
    await expect(page.getByText('new-example')).toHaveCount(0)
    await regenerate.click()
    await expect(dialog.getByRole('textbox')).toHaveValue('')
})
