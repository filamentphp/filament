import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import { confirmedButton, renderRepeater } from './fixtures/repeater.mjs'

test('inline actions retain their semantics and nested menu actions return focus to the root trigger', async (context) => {
    const page = await renderRepeater(context, undefined, {
        inForm: false,
        component: {
            type: 'section',
            props: { heading: 'Project' },
            schema: [
                {
                    type: 'action-group',
                    props: { label: 'Project actions', buttonGroup: true },
                    schema: [
                        {
                            type: 'button',
                            props: { label: 'View', url: '/view' },
                        },
                        {
                            type: 'action-group',
                            props: { label: 'More' },
                            schema: [
                                {
                                    type: 'button',
                                    props: { label: 'Print', disabled: true },
                                },
                                {
                                    type: 'action-group',
                                    props: { label: 'Manage' },
                                    schema: [
                                        {
                                            type: 'button',
                                            props: {
                                                label: 'History',
                                                url: '#history',
                                            },
                                        },
                                        confirmedButton(
                                            'archive',
                                            {
                                                label: 'Archive',
                                                action: {
                                                    method: 'action',
                                                    writing: true,
                                                },
                                            },
                                            {
                                                props: {
                                                    heading: 'Archive project?',
                                                    submitActionLabel:
                                                        'Archive',
                                                    cancelActionLabel: 'Cancel',
                                                },
                                            },
                                        ),
                                    ],
                                },
                            ],
                        },
                    ],
                },
            ],
        },
    })
    await addTheme(page)

    const group = page.getByRole('group', { name: 'Project actions' })
    await expect(group.getByRole('link', { name: 'View' })).toHaveAttribute(
        'href',
        '/view',
    )
    const trigger = group.getByRole('button', { name: 'More' })
    const submenu = page.getByRole('menuitem', { name: 'Manage' })
    const link = page.getByRole('menuitem', { name: 'History' })
    const dialog = page.getByRole('alertdialog', { name: 'Archive project?' })

    await page.evaluate(() =>
        window.dispatchEvent(
            new CustomEvent('filament:open-action', {
                cancelable: true,
                detail: { key: 'archive' },
            }),
        ),
    )
    await expect(dialog).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toBeFocused()

    await page.keyboard.press('ArrowDown')
    await expect(page.getByRole('menuitem', { name: 'Print' })).toBeDisabled()
    await page.keyboard.press('End')
    await expect(submenu).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(link).toBeFocused()
    await assertAccessible(page)
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/#history$/)
    await expect(page.getByRole('menu')).toHaveCount(0)

    await trigger.press('ArrowUp')
    await expect(submenu).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(link).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(page.getByRole('menuitem', { name: 'Archive' })).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(dialog).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toHaveCount(0)
    await expect(trigger).toBeFocused()
    await expect(page.getByRole('menu')).toHaveCount(0)
})
