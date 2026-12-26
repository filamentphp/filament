import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

test('`Callout` gives a status a text equivalent at its heading level without making fixed instructions live', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'callout',
            props: {
                heading: 'Save <em>first</em>',
                description: {
                    html: 'Read the <strong>guide</strong>.<img src="bad"><script>bad()</script>',
                    plain: 'Read the guide.',
                },
                status: 'warning',
                color: null,
            },
        },
        {
            type: 'callout',
            props: {
                heading: null,
                description: 'Offline',
                status: 'danger',
                iconSize: 'sm',
            },
        },
        {
            type: 'callout',
            props: {
                heading: 'Restore points',
                description: null,
                headingLevel: 'h3',
            },
        },
    ])

    const notice = page.locator('.fi-callout').first()
    await expect(notice.getByRole('heading', { level: 2 })).toHaveAccessibleName(
        'Warning: Save <em>first</em>',
    )
    await expect(notice.locator('strong')).toHaveText('guide')
    await expect(notice.locator('em, img, script')).toHaveCount(0)
    await expect(notice.locator('.fi-sr-only')).toHaveCount(1)
    await expect(notice.locator('svg.fi-size-lg')).toHaveAttribute(
        'aria-hidden',
        'true',
    )
    await expect(notice).not.toHaveClass(/fi-color/)

    const error = page.locator('.fi-callout').nth(1)
    await expect(error.getByRole('heading')).toHaveCount(0)
    await expect(error.locator('p')).toHaveText('Error: Offline')
    await expect(error.locator('svg.fi-size-sm')).toBeVisible()
    await expect(
        page.locator('.fi-callout:is([role], [aria-live])'),
    ).toHaveCount(0)
    await expect(
        page.locator('.fi-callout').last().getByRole('heading', { level: 3 }),
    ).toHaveAccessibleName('Restore points')
    await checkAccessibility(page)
})

test('`Callout` reveals live feedback and updates its status and visible slots with the form', async (context) => {
    const filled = { filled: { state: 'name' } }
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
                    type: 'callout',
                    props: {
                        heading: 'Profile',
                        description: null,
                        status: 'info',
                    },
                    expressions: {
                        status: {
                            if: [
                                filled,
                                { value: 'success' },
                                { value: 'info' },
                            ],
                        },
                    },
                    schema: [
                        {
                            type: 'slot',
                            props: { slot: 'footer' },
                            schemaLayout: { alignment: 'end' },
                            schema: [
                                {
                                    type: 'plain',
                                    props: { content: 'Enter a name' },
                                    hiddenWhen: filled,
                                },
                            ],
                        },
                        {
                            type: 'slot',
                            props: { slot: 'controls' },
                            schema: [
                                {
                                    type: 'button',
                                    props: { label: 'Help', url: '/help' },
                                },
                            ],
                        },
                    ],
                },
                {
                    type: 'callout',
                    hiddenWhen: { not: filled },
                    props: {
                        heading: null,
                        description: 'Ready to save',
                        status: 'success',
                        extraAttributes: { role: 'status' },
                    },
                },
            ],
        },
    ])

    const notice = page.locator('.fi-callout').first()
    const feedback = page.locator('.fi-callout[role="status"]')
    await expect(feedback).toHaveCount(0)
    await expect(notice.getByRole('heading')).toHaveAccessibleName(
        'Note: Profile',
    )
    await expect(
        notice.locator('.fi-callout-footer [data-alignment="end"]'),
    ).toHaveText('Enter a name')
    await expect(notice.getByRole('link', { name: 'Help' })).toHaveAttribute(
        'href',
        '/help',
    )
    await page.getByLabel('Name').fill('Ada')
    await expect(notice.getByRole('heading')).toHaveAccessibleName(
        'Success: Profile',
    )
    await expect(notice.locator('.fi-callout-footer')).toHaveCount(0)
    await expect(feedback).toHaveText('Success: Ready to save')
    await checkAccessibility(page)
})
