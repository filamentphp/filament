import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import { heroiconPath } from './fixtures/icon.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

test('standalone icons choose the matching artwork and stay decorative without a name', async (context) => {
    const sizes = [
        ['xs', 12, 16],
        ['sm', 16, 16],
        [undefined, 20, 20],
        ['lg', 24, 24],
        ['xl', 28, 24],
        ['2xl', 32, 24],
    ]
    const page = await schemaPage(context, [
        ...sizes.map(([size]) => ({
            type: 'icon',
            props: { icon: 'heroicon-clock', color: 'primary', size },
        })),
        {
            type: 'icon',
            props: {
                icon: 'modal.close-button',
                color: 'danger',
                tooltip: '  ',
                extraAttributes: { 'aria-label': 'Dismissed' },
            },
        },
        {
            type: 'icon',
            props: { icon: null, color: 'primary', tooltip: 'Missing' },
        },
        {
            type: 'icon',
            props: { icon: 'unknown', color: 'primary', tooltip: 'Unknown' },
        },
    ])
    await addTheme(page)

    const decorative = page.locator('.fi-sc-icon[aria-hidden="true"] svg')
    await expect(decorative).toHaveCount(sizes.length)
    for (const [index, [, pixels, artwork]] of sizes.entries()) {
        const svg = decorative.nth(index)
        await expect(svg).toHaveCSS('width', `${pixels}px`)
        await expect(svg).toHaveAttribute(
            'viewBox',
            `0 0 ${artwork} ${artwork}`,
        )
    }
    await expect(page.getByRole('img')).toHaveCount(1)
    await expect(
        page.getByRole('img', { name: 'Dismissed' }).locator('svg'),
    ).toBeVisible()
    await expect(page.locator('button, input, [tabindex]')).toHaveCount(0)
    await checkAccessibility(page)
})

test('a standalone icon uses its tooltip as a name or adds it to the existing description', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'text',
            props: { content: 'Account', extraAttributes: { id: 'account' } },
        },
        {
            type: 'text',
            props: { content: 'Verified', extraAttributes: { id: 'status' } },
        },
        {
            type: 'icon',
            props: {
                icon: 'heroicon-check-circle',
                color: 'success',
                tooltip: 'Confirmed yesterday',
                extraAttributes: {
                    'aria-labelledby': 'account',
                    'aria-describedby': 'status',
                },
            },
        },
        {
            type: 'icon',
            props: {
                icon: 'heroicon-clock',
                color: 'warning',
                tooltip: 'Pending',
            },
        },
    ])
    await addTheme(page)

    const account = page.getByRole('img', { name: 'Account' })
    const pending = page.getByRole('img', { name: 'Pending' })
    await expect(account).toHaveAccessibleDescription(
        'Verified Confirmed yesterday',
    )
    await expect(pending).toHaveAccessibleDescription('')
    await expect(page.getByRole('button')).toHaveCount(0)
    await page.keyboard.press('Tab')
    await expect(account).toBeFocused()
    await expect(page.getByRole('tooltip')).toHaveText('Confirmed yesterday')
    await page.keyboard.press('Escape')
    await expect(page.getByRole('tooltip')).toHaveCount(0)
    await expect(account).toBeFocused()
    await pending.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Pending')
    await checkAccessibility(page)
})

test('a standalone icon follows form expressions without becoming a control', async (context) => {
    const filled = { filled: { state: 'name' } }
    const whenFilled = (then, otherwise) => ({
        if: [filled, { value: then }, { value: otherwise }],
    })
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'profile',
            props: { state: { name: '' }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'text-input',
                    key: 'profile.name',
                    props: { name: 'name', label: 'Name', type: 'text' },
                },
                {
                    type: 'icon',
                    props: { icon: 'heroicon-clock', color: 'warning' },
                    expressions: {
                        icon: whenFilled(
                            'heroicon-check-circle',
                            'heroicon-clock',
                        ),
                        color: whenFilled('brand', 'warning'),
                        size: whenFilled('2xl', null),
                        tooltip: whenFilled('Complete', null),
                    },
                },
            ],
        },
    ])
    await addTheme(page)
    await page.addStyleTag({ content: ':root { --brand: #1c398e; }' })
    const graphic = page.locator('.fi-sc-icon svg')
    const path = graphic.locator('path')
    const clock = heroiconPath('20/solid/clock')
    await expect(path).toHaveAttribute('d', clock)
    await expect(graphic).toHaveCSS('width', '20px')
    await expect(page.getByRole('img')).toHaveCount(0)

    const name = page.getByRole('textbox')
    await name.fill('Ada')
    const complete = page.getByRole('img', { name: 'Complete' })
    await expect(path).toHaveAttribute(
        'd',
        heroiconPath('24/solid/check-circle'),
    )
    await expect(complete).toHaveCSS('color', 'rgb(28, 57, 142)')
    await expect(graphic).toHaveCSS('width', '32px')
    await page.keyboard.press('Tab')
    await expect(complete).toBeFocused()

    await name.clear()
    await expect(path).toHaveAttribute('d', clock)
    await expect(page.locator('.fi-sc-icon[tabindex]')).toHaveCount(0)
    await expect(graphic).not.toHaveCSS('color', 'rgb(28, 57, 142)')
})
