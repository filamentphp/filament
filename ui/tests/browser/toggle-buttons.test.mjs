import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

const statuses = [
    { value: 'draft', label: 'Draft' },
    { value: 'scheduled', label: 'Scheduled' },
    { value: 'published', label: 'Published' },
    { value: 'archived', label: 'Archived', disabled: true },
]

function form(status, props = {}) {
    return {
        type: 'form',
        key: 'settings',
        props: { state: { status }, submitActionLabel: 'Save' },
        schema: [
            {
                type: 'toggle-buttons',
                key: 'settings.status',
                props: {
                    name: 'status',
                    label: 'Status',
                    helperText: null,
                    required: false,
                    disabled: false,
                    live: null,
                    options: statuses,
                    colors: { draft: 'gray', published: 'success' },
                    icons: {},
                    tooltips: {},
                    multiple: false,
                    inline: true,
                    grouped: false,
                    fullWidth: false,
                    hiddenButtonLabels: false,
                    size: 'md',
                    ...props,
                },
            },
        ],
    }
}

async function submitted(page, requests) {
    const count = requests.length
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(count + 1)

    return requests.at(-1).state.status
}

// A successful submission without `submitted` would leave the form waiting to navigate.
async function formPage(context, settings) {
    const requests = []
    const page = await schemaPage(context, [settings], (request) => {
        requests.push(request)
        return {
            result: null,
            submitted: { state: request.state, schema: settings.schema },
        }
    })

    return { page, requests }
}

test('optional `ToggleButtons` press one button at a time and clear the value when pressed again', async (context) => {
    const { page, requests } = await formPage(context, form('draft'))
    const group = page.getByRole('group', { name: 'Status' })
    const draft = group.getByRole('button', { name: 'Draft' })
    const published = group.getByRole('button', { name: 'Published' })
    await expect(group.getByRole('radio')).toHaveCount(0)
    await expect(draft).toHaveAttribute('aria-pressed', 'true')

    await published.click()
    await expect(published).toHaveAttribute('aria-pressed', 'true')
    await expect(draft).toHaveAttribute('aria-pressed', 'false')
    expect(await submitted(page, requests)).toBe('published')

    await published.click()
    await expect(published).toHaveAttribute('aria-pressed', 'false')
    expect(await submitted(page, requests)).toBeNull()
    await checkAccessibility(page)
})

test('required `ToggleButtons` move the choice with arrow keys and cannot be cleared', async (context) => {
    const { page, requests } = await formPage(
        context,
        form('draft', { required: true, grouped: true }),
    )
    const group = page.getByRole('radiogroup', { name: 'Status' })
    await expect(group).toHaveAttribute('aria-required', 'true')
    const draft = group.getByRole('radio', { name: 'Draft' })
    const scheduled = group.getByRole('radio', { name: 'Scheduled' })
    const published = group.getByRole('radio', { name: 'Published' })
    await expect(draft).toBeChecked()
    await expect(group.getByRole('radio', { name: 'Archived' })).toBeDisabled()

    await draft.click()
    await expect(draft).toBeChecked()
    await draft.press('ArrowRight')
    await expect(scheduled).toBeFocused()
    await expect(scheduled).toBeChecked()
    await scheduled.press('ArrowRight')
    await expect(published).toBeChecked()
    await published.press('ArrowRight')
    await expect(draft).toBeFocused()
    await expect(draft).toBeChecked()
    expect(await submitted(page, requests)).toBe('draft')

    await published.click()
    await published.click()
    await expect(published).toBeChecked()
    expect(await submitted(page, requests)).toBe('published')
    await checkAccessibility(page)
})

test('multiple `ToggleButtons` press several buttons, keep the options order and can be emptied', async (context) => {
    const { page, requests } = await formPage(
        context,
        form([], { multiple: true, required: true }),
    )
    const group = page.getByRole('group', { name: 'Status' })
    const draft = group.getByRole('button', { name: 'Draft' })
    const published = group.getByRole('button', { name: 'Published' })

    await published.click()
    await draft.click()
    await expect(published).toHaveAttribute('aria-pressed', 'true')
    await expect(draft).toHaveAttribute('aria-pressed', 'true')
    expect(await submitted(page, requests)).toEqual(['draft', 'published'])

    await draft.click()
    await published.click()
    await expect(group.locator('[aria-pressed="true"]')).toHaveCount(0)
    expect(await submitted(page, requests)).toEqual([])
    await checkAccessibility(page)
})

test('optional and multiple `ToggleButtons` focus their invalid button after a failed submission', async (context) => {
    for (const multiple of [false, true]) {
        const page = await schemaPage(
            context,
            [
                form(multiple ? [] : null, {
                    multiple,
                    helperText: 'Choose one.',
                    tooltips: { draft: 'Only editors can see it.' },
                }),
            ],
            () => ({ result: null, errors: { status: 'Select a status.' } }),
        )
        const group = page.getByRole('group', { name: 'Status' })
        const draft = group.getByRole('button', { name: 'Draft' })
        await page.getByRole('button', { name: 'Save' }).click()

        await expect(draft).toBeFocused()
        await expect(draft).toHaveAttribute('aria-invalid', 'true')
        await expect(draft).toHaveAccessibleDescription(
            /^Choose one\. Select a status\./,
        )
        await expect(
            group.getByRole('button', { name: 'Published' }),
        ).not.toHaveAttribute('aria-invalid')
        await expect(group).not.toHaveAttribute('aria-describedby')
    }
})

test('a disabled `ToggleButtons` option with a tooltip stays focusable but is not chosen', async (context) => {
    for (const required of [false, true]) {
        const { page, requests } = await formPage(
            context,
            form('draft', {
                required,
                tooltips: { archived: 'Only admins can archive posts.' },
            }),
        )
        const role = required ? 'radio' : 'button'
        const state = required ? 'aria-checked' : 'aria-pressed'
        const published = page.getByRole(role, { name: 'Published' })
        const archived = page.getByRole(role, { name: 'Archived' })
        await expect(archived).toHaveAttribute('aria-disabled', 'true')
        await expect(archived).not.toHaveAttribute('disabled')

        await published.focus()
        await page.keyboard.press('ArrowRight')
        await expect(archived).toBeFocused()
        await expect(page.getByRole('tooltip')).toHaveText(
            'Only admins can archive posts.',
        )
        await page.keyboard.press('Space')
        await archived.click({ force: true })
        await expect(archived).toHaveAttribute(state, 'false')
        expect(await submitted(page, requests)).toBe('draft')
    }
})

test('`ToggleButtons` with hidden labels keep the labels as accessible names', async (context) => {
    const { page } = await formPage(
        context,
        form('draft', {
            hiddenButtonLabels: true,
            icons: {
                draft: 'heroicon-m-pencil',
                scheduled: 'heroicon-m-clock',
                published: 'heroicon-m-check-circle',
            },
            options: [
                ...statuses.slice(0, 2),
                {
                    value: 'published',
                    label: {
                        html: '<strong>Published</strong>',
                        plain: 'Published',
                    },
                },
                statuses[3],
            ],
        }),
    )
    const group = page.getByRole('group', { name: 'Status' })
    for (const name of ['Draft', 'Scheduled', 'Published']) {
        const button = group.getByRole('button', { name, exact: true })
        await expect(button).toHaveText('')
        await expect(button.locator('svg')).toBeVisible()
    }
    await expect(
        group.getByRole('button', { name: 'Archived', exact: true }),
    ).toHaveText('Archived')
    await checkAccessibility(page)
})
