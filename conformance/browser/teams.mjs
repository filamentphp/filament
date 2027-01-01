import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect as playwrightExpect } from 'playwright/test'
import { openAsAdmin } from './admin.mjs'

const expect = playwrightExpect.configure({ timeout: 30_000 })
const args = process.argv.slice(2)
const implementations = ['PHP', 'Rust', 'Go']
const origins = new Map()
if (args.length === 3) {
    implementations.forEach((name, index) => origins.set(name, args[index]))
} else if (args.length === 2 && implementations.includes(args[0])) {
    origins.set(args[0], args[1])
} else {
    throw new Error(
        'Pass three browser fixture URLs in PHP, Rust, Go order, or PHP|Rust|Go and one URL.',
    )
}

function button(owner, name) {
    return owner.getByRole('button', { name, exact: true })
}

function memberNames(owner) {
    return owner.getByRole('textbox', { name: 'Member name' })
}

for (const [implementation, origin] of origins) {
    test(`Laravel ${implementation}: refuse the panel to a signed-in member`, async (context) => {
        const url = new URL('/admin/teams', origin).href
        const browser = await chromium.launch()
        context.after(() => browser.close())
        const page = await browser.newPage()
        await page.goto(url)
        await page.getByLabel('Email address').fill('member@example.com')
        await page.getByLabel('Password', { exact: true }).fill('password')
        await page.getByRole('button', { name: 'Sign in' }).click()
        await expect(
            page
                .getByText('These credentials do not match our records.')
                .first(),
        ).toBeVisible()
        await page.goto(url)
        await expect(page).toHaveURL(new URL('/admin/login', origin).href)
    })

    test(`Laravel ${implementation}: open team tools and prepare successive invitations`, async (context) => {
        const url = new URL('/admin/teams', origin)
        const browser = await chromium.launch()
        context.after(() => browser.close())
        const page = await browser.newPage()
        const errors = []
        page.on('pageerror', (error) => errors.push(error.message))
        await openAsAdmin(page, url.href)
        const tools = button(page, 'Team tools')
        await tools.click()
        await expect(page.getByRole('menuitem')).toHaveCount(2)
        await page.getByRole('menuitem', { name: 'More' }).press('ArrowRight')
        const guide = page.getByRole('menuitem', { name: 'Team guide' })
        await expect(guide).toHaveAttribute('target', '_blank')
        await guide.press('Escape')
        await page.getByRole('menuitem', { name: 'Invite member' }).click()
        const dialog = page.getByRole('dialog', {
            name: 'Invite member',
            exact: true,
        })
        const email = dialog.getByRole('textbox', { name: 'Email' })
        const preview = page.getByRole('dialog', { name: 'Invitation preview' })
        await expect(email).toBeVisible()
        const preparations = []
        page.on('request', (request) => {
            if (request.method() !== 'POST') return
            const body = request.postDataJSON()
            if (body.method === 'prepareSurface')
                preparations.push(body.component)
        })
        const another = button(dialog, 'Invite and add another')
        await another.click()
        await expect(email).toHaveAttribute('aria-invalid', 'true')
        await email.fill('ada@example.com')
        const nextInvitation = () =>
            page.waitForRequest(
                (request) =>
                    request.method() === 'POST' &&
                    request.postDataJSON().method === 'applySurface',
            )
        const submitted = nextInvitation()
        await another.click()
        const repeated = (await submitted).postDataJSON().arguments
        expect(repeated.mount.repeat).toBe(true)
        expect(repeated.request.state.email).toBe('ada@example.com')
        await expect(email).toHaveValue('')
        await expect(
            page.getByText('Invitation prepared', { exact: true }).first(),
        ).toBeVisible()
        await email.fill('grace@example.com')
        await expect(button(dialog, 'Invite')).toBeEnabled()
        expect(preparations).toEqual([])
        const second = nextInvitation()
        await email.press('Enter')
        const ordinary = (await second).postDataJSON().arguments
        expect(ordinary.mount?.repeat).toBeUndefined()
        expect(ordinary.request.state.email).toBe('grace@example.com')
        await expect(dialog).toBeHidden()
        await expect(preview).toContainText('Prepared for grace@example.com')
        await expect(preview.locator('svg path').first()).toBeVisible()
        expect(preparations).toEqual(['shortcuts.tools.review'])
        await page.keyboard.press('Escape')
        await expect(preview).toBeHidden()
        await expect(tools).toBeFocused()
        await button(page, 'Help New').hover()
        await expect(page.getByRole('tooltip')).toHaveText('View team help')
        await button(page, 'Help New').click()
        const confirmation = page.getByRole('alertdialog', {
            name: 'View help?',
        })
        await button(confirmation, 'Cancel').click()
        await expect(confirmation).toHaveCount(0)
        expect(page.context().pages()).toHaveLength(1)
        await button(page, 'Help New').click()
        const opened = page.waitForEvent('popup')
        await button(confirmation, 'Confirm').click()
        const help = await opened
        await expect(
            help.getByRole('dialog', { name: 'Working with team drafts' }),
        ).toBeVisible()
        await help.close()
        await page.setViewportSize({ width: 390, height: 680 })
        url.searchParams.set('action', 'shortcuts.tools.invite')
        await page.goto(url.href)
        await expect(email).toHaveValue('')
        await expect(another).toBeInViewport({ ratio: 1 })
        await button(dialog, 'Close dialog').click()
        await expect(dialog).toBeHidden()
        expect(errors).toEqual([])
    })

    test(`Laravel ${implementation}: edit, organize and save team members`, async (context) => {
        const url = new URL('/admin/teams', origin).href
        const browser = await chromium.launch()
        context.after(() => browser.close())
        const page = await browser.newPage()
        await openAsAdmin(page, url)
        const members = page
            .getByRole('group', { name: 'Members', exact: true })
            .filter({ has: button(page, 'Add member') })
        const names = memberNames(members)
        const preview = page
            .getByRole('region', { name: 'Directory preview' })
            .getByRole('group', { name: 'Member', exact: true })

        async function expectOrder(...values) {
            await expect(names).toHaveCount(values.length)
            for (const [position, value] of values.entries()) {
                await expect(names.nth(position)).toHaveValue(value)
            }
        }

        await expectOrder('Ada Lovelace')
        await button(page, 'How team drafts work').click()
        const help = page.getByRole('dialog', {
            name: 'Working with team drafts',
        })
        await expect(button(help, 'Close dialog')).toBeVisible()
        await button(help, 'Close').click()
        await expect(help).toBeHidden()
        await button(members, 'Edit member').click()
        const editor = page.getByRole('dialog', {
            name: 'Edit member',
            exact: true,
        })
        await memberNames(editor).fill('Ada Byron')
        await button(editor, 'Edit name separately').click()
        const nested = page.getByRole('dialog', { name: 'Edit member name' })
        await expect(memberNames(nested)).toHaveValue('Ada Byron')
        await memberNames(nested).fill('Discard this name')
        await button(nested, 'Cancel').click()
        await expect(nested).toBeHidden()
        await expect(memberNames(editor)).toHaveValue('Ada Byron')
        await button(editor, 'Edit name separately').click()
        await expect(memberNames(nested)).toHaveValue('Ada Byron')
        await memberNames(nested).fill('')
        const rejected = page.waitForResponse(
            (response) =>
                response.url() === url &&
                response.request().method() === 'POST',
        )
        await button(nested, 'Apply name').click()
        expect((await rejected).status()).toBe(200)
        await expect(memberNames(nested)).toHaveAttribute(
            'aria-invalid',
            'true',
        )
        await expect(memberNames(nested)).toHaveAccessibleDescription(
            /required/i,
        )
        await memberNames(nested).fill('Ada')
        await button(nested, 'Apply name').click()
        await expect(nested).toBeHidden()
        await expect(memberNames(editor)).toHaveValue('Ada')
        await button(editor, 'Submit').click()
        await expectOrder('Ada')

        await button(members, 'Add member').click()
        await expectOrder('Ada', '')
        await names.nth(1).fill('Grace')
        await button(members, 'Insert member items 1 and 2 of members').click()
        await expectOrder('Ada', '', 'Grace')
        await names.nth(1).fill('Linus')
        await button(members, 'Move up item 3 of members').click()
        await expectOrder('Ada', 'Grace', 'Linus')
        await button(members, 'Move down item 1 of members').click()
        await expectOrder('Grace', 'Ada', 'Linus')
        await button(members, 'Clone item 2 of members').click()
        await expectOrder('Grace', 'Ada', 'Ada', 'Linus')
        await names.nth(2).fill('Margaret')
        const remove = button(members, 'Remove item 4 of members')
        const removal = page.getByRole('alertdialog', {
            name: 'Remove this member?',
        })
        await remove.click()
        await button(removal, 'Keep member').click()
        await expect(removal).toBeHidden()
        await expectOrder('Grace', 'Ada', 'Margaret', 'Linus')
        await remove.click()
        await button(removal, 'Remove member').click()
        await expect(removal).toBeHidden()
        await expectOrder('Grace', 'Ada', 'Margaret')
        await expect(preview).toHaveCount(3)
        await expect(preview).toContainText(['Grace', 'Ada', 'Margaret'])

        await button(page, 'Save teams').click()
        await expect(
            page.getByRole('region', { name: 'Notifications' }),
        ).toContainText('Saved')
        await page.reload()
        await expectOrder('Grace', 'Ada', 'Margaret')
        await expect(members.locator('select option:checked')).toHaveText([
            'Member',
            'Team lead',
            'Team lead',
        ])

        const visitor = await browser.newPage()
        await openAsAdmin(visitor, url)
        await expect(memberNames(visitor)).toHaveCount(1)
        await expect(memberNames(visitor)).toHaveValue('Ada Lovelace')

        await button(page, 'Reset teams').click()
        const reset = page.getByRole('alertdialog', {
            name: 'Reset the teams?',
        })
        await button(reset, 'Confirm').click()
        await expect(reset).toBeHidden()
        await page.reload()
        await expectOrder('Ada Lovelace')
        await expect(members.locator('select option:checked')).toHaveText(
            'Team lead',
        )
    })
}
