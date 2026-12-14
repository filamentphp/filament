import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme, assertAccessible } from './fixtures/accessibility.mjs'
import {
    confirmedButton,
    modalButton,
    renderRepeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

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

test('an open draft survives the last menu item or its own trigger disappearing and returning', async (context) => {
    const editor = modalButton('settings.tools.edit')
    editor.surfaces.modal.content = surfaceContent({ name: 'Ada' }, [
        surfaceField(),
    ])
    const field = surfaceField('settings')
    field.props.live = { debounce: 0 }
    const tools = (show, trigger) => ({
        type: 'action-group',
        key: 'settings.tools',
        props: { label: 'Tools' },
        schema: [
            { ...editor, props: { ...editor.props, trigger } },
            ...(show
                ? [
                      {
                          type: 'button',
                          key: 'settings.tools.help',
                          props: { label: 'Help', url: '/help' },
                      },
                  ]
                : []),
        ],
    })
    let release
    const page = await renderRepeater(
        context,
        async (route) => {
            const [show, trigger] = await release.promise
            return route.fulfill({
                json: { result: null, schema: [field, tools(show, trigger)] },
            })
        },
        {
            state: { name: 'Team' },
            component: {
                type: 'section',
                props: { heading: 'Team' },
                schema: [field, tools(true, false)],
            },
        },
    )
    const menu = page.getByRole('button', {
        name: 'Tools',
        includeHidden: true,
    })
    await expect(menu).toHaveCount(1)
    for (const [index, [show, trigger]] of [
        [false, false],
        [true, false],
        [false, false],
        [false, true],
        [false, false],
    ].entries()) {
        release = Promise.withResolvers()
        const update = page.waitForRequest(
            (request) => request.method() === 'POST',
        )
        await page.getByRole('textbox').fill(`Update ${index}`)
        await update
        await page.evaluate(() =>
            window.dispatchEvent(
                new CustomEvent('filament:open-action', {
                    cancelable: true,
                    detail: { key: 'settings.tools.edit' },
                }),
            ),
        )
        const draft = page.getByRole('dialog').getByRole('textbox')
        await draft.fill('Unsaved')
        release.resolve([show, trigger])
        await expect(menu).toHaveCount(show || trigger ? 1 : 0)
        await expect(draft).toHaveValue('Unsaved')
        await page.keyboard.press('Escape')
        await expect(draft).toHaveCount(0)
    }
})
