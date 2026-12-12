import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect as playwrightExpect } from 'playwright/test'

const expect = playwrightExpect.configure({ timeout: 30_000 })
const origins = process.argv.slice(2)
if (origins.length !== 3) {
    throw new Error('Pass the Laravel PHP, Rust and Go demo URLs, in order.')
}

function button(owner, name) {
    return owner.getByRole('button', { name, exact: true })
}

function memberNames(owner) {
    return owner.getByRole('textbox', { name: 'Member name' })
}

for (const [index, implementation] of ['PHP', 'Rust', 'Go'].entries()) {
    test(`Laravel ${implementation}: edit, organize and save team members`, async (context) => {
        const url = new URL('/admin/teams', origins[index]).href
        const browser = await chromium.launch()
        context.after(() => browser.close())
        const page = await browser.newPage()
        await page.goto(url)
        const members = page.getByRole('group', { name: 'Members' })
        const names = memberNames(members)

        async function expectOrder(...values) {
            await expect(names).toHaveCount(values.length)
            for (const [position, value] of values.entries()) {
                await expect(names.nth(position)).toHaveValue(value)
            }
        }

        async function confirm(action, heading, submit = 'Confirm') {
            await button(members, action).click()
            const dialog = page.getByRole('alertdialog', { name: heading })
            await button(dialog, submit).click()
            await expect(dialog).toBeHidden()
        }

        await expectOrder('Ada Lovelace')
        await button(page, 'How team drafts work').click()
        const help = page.getByRole('dialog', {
            name: 'Working with team drafts',
        })
        await button(help, 'Close').click()
        await expect(help).toBeHidden()
        await button(members, 'Edit member').click()
        const editor = page.getByRole('dialog', {
            name: 'Edit member',
            exact: true,
        })
        await button(editor, 'Edit name separately').click()
        const nested = page.getByRole('dialog', { name: 'Edit member name' })
        await expect(memberNames(nested)).toHaveValue('Ada Lovelace')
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
        await expect(nested.getByRole('alert')).toHaveText(/\S/)
        await memberNames(nested).fill('Ada')
        await button(nested, 'Apply name').click()
        await expect(memberNames(editor)).toHaveValue('Ada')
        await button(editor, 'Apply').click()
        await expectOrder('Ada')

        await confirm('Add member', 'Add a member?')
        await expectOrder('Ada', '')
        await names.nth(1).fill('Grace')
        await confirm(
            'Insert member items 1 and 2 of members',
            'Insert a member here?',
        )
        await expectOrder('Ada', '', 'Grace')
        await names.nth(1).fill('Linus')
        await confirm('Move up item 3 of members', 'Move this member up?')
        await expectOrder('Ada', 'Grace', 'Linus')
        await confirm('Move down item 1 of members', 'Move this member down?')
        await expectOrder('Grace', 'Ada', 'Linus')
        await confirm('Duplicate item 2 of members', 'Duplicate this member?')
        await expectOrder('Grace', 'Ada', 'Ada', 'Linus')
        await names.nth(2).fill('Margaret')
        await confirm(
            'Remove item 4 of members',
            'Remove this member?',
            'Remove member',
        )
        await expectOrder('Grace', 'Ada', 'Margaret')

        await button(page, 'Save teams').click()
        await expect(page.getByRole('main').getByRole('status')).toHaveText(
            'Saved.',
        )
        await page.reload()
        await expectOrder('Grace', 'Ada', 'Margaret')
        await expect(members.getByRole('combobox')).toHaveText([
            'Member',
            'Team lead',
            'Team lead',
        ])

        const visitor = await browser.newPage()
        await visitor.goto(url)
        await expect(memberNames(visitor)).toHaveCount(1)
        await expect(memberNames(visitor)).toHaveValue('Ada Lovelace')

        await button(page, 'Reset demo').click()
        const reset = page.getByRole('alertdialog', { name: 'Reset the demo?' })
        await button(reset, 'Confirm').click()
        await expect(reset).toBeHidden()
        await page.reload()
        await expectOrder('Ada Lovelace')
        await expect(members.getByRole('combobox')).toHaveText('Team lead')
    })
}
