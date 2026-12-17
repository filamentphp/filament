import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import { repeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

function checkbox(name, label, props = {}) {
    return {
        type: 'checkbox',
        key: `settings.${name}`,
        props: { name, label, inline: true, ...props },
    }
}

function form(state, schema) {
    return {
        type: 'form',
        key: 'settings',
        props: { state, submitActionLabel: 'Save' },
        schema,
    }
}

test('`Checkbox` merges both sets of attributes on the focusable control without changing the native form value', async (context) => {
    const page = await schemaPage(context, [
        form({ updates: false, alerts: true }, [
            checkbox('updates', 'Email updates', {
                autofocus: true,
                extraAttributes: {
                    id: 'notifications',
                    class: 'preference',
                    'aria-describedby': 'frequency',
                },
                extraInputAttributes: {
                    class: 'subscription',
                    'aria-describedby': 'delivery',
                    name: 'other',
                    disabled: true,
                    checked: true,
                },
                extraFieldWrapperAttributes: { class: 'preferences' },
            }),
            checkbox('alerts', 'Security alerts', {
                inline: false,
                disabled: true,
                required: true,
                extraAttributes: { id: 'alerts' },
                extraInputAttributes: { id: 'security' },
            }),
            ...['frequency', 'delivery'].map((id) => ({
                type: 'text',
                props: { content: id, extraAttributes: { id } },
            })),
        ]),
    ])
    await addTheme(page)
    const updates = page.getByRole('checkbox', { name: 'Email updates' })
    const alerts = page.getByRole('checkbox', {
        name: 'Security alerts',
        exact: true,
    })
    await expect(updates).toBeFocused()
    await expect(updates).toHaveId('notifications')
    await expect(updates).toContainClass(
        'fi-checkbox-input fi-valid preference subscription',
    )
    await expect(updates).toHaveAccessibleDescription('frequency delivery')
    await expect(page.locator('.preferences')).toContainText('Email updates')
    await expect(alerts).toHaveId('security')
    await expect(alerts).toBeDisabled()
    await page.getByText('Security alerts').click({ force: true })
    await expect(alerts).toBeChecked()
    await expect(
        page.locator('input[type="checkbox"][name="alerts"]'),
    ).toBeDisabled()

    const input = page.locator('input[type="checkbox"][name="updates"]')
    await expect(input).not.toBeChecked()
    await page.getByText('Email updates').click()
    await expect(updates).toBeFocused()
    await expect(input).toBeChecked()
    await page.keyboard.press('Tab')
    await expect(page.getByRole('button', { name: 'Save' })).toBeFocused()
})

test('`live.onBlur` waits for focus to leave even when `inline` changes after a key press', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            form({ weekly: true }, [
                {
                    ...checkbox('weekly', 'Weekly summary', {
                        live: { onBlur: true, debounce: null },
                    }),
                    expressions: { inline: { state: 'weekly' } },
                    schema: [
                        {
                            type: 'slot',
                            props: { slot: 'aboveLabel' },
                            schema: [
                                {
                                    type: 'text',
                                    props: { content: 'Projects' },
                                },
                            ],
                        },
                        {
                            type: 'slot',
                            props: { slot: 'aboveContent' },
                            schema: [
                                { type: 'text', props: { content: 'Reports' } },
                            ],
                        },
                    ],
                },
            ]),
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )
    await addTheme(page)
    const weekly = page.getByRole('checkbox', { name: 'Weekly summary' })
    const label = page.getByText('Weekly summary')
    await expect(weekly).toBeChecked()
    const control = await weekly.boundingBox()
    const text = await label.boundingBox()
    for (const slot of ['Projects', 'Reports']) {
        const above = await page.getByText(slot).boundingBox()
        expect(above.y + above.height).toBeLessThan(control.y)
    }
    expect(control.x).toBeLessThan(text.x)
    expect(control.y + control.height / 2).toBeCloseTo(
        text.y + text.height / 2,
        0,
    )
    await weekly.press('Space')
    await expect(weekly).not.toBeChecked()
    await expect(weekly).toBeFocused()
    expect((await weekly.boundingBox()).y).toBeGreaterThan(
        (await label.boundingBox()).y,
    )
    expect(calls).toHaveLength(0)
    await page.keyboard.press('Tab')
    await expect.poll(() => calls.length).toBe(1)
    expect(calls[0]).toMatchObject({
        method: 'afterStateUpdated',
        state: { weekly: false },
        updated: ['weekly'],
    })
})

test('`required()` allows false while an `accepted()` error describes and focuses the checkbox', async (context) => {
    const calls = []
    const page = await schemaPage(
        context,
        [
            form({ marketing: false, terms: false }, [
                checkbox('marketing', 'Marketing', {
                    required: true,
                    hiddenLabel: true,
                }),
                checkbox('terms', 'Terms', {
                    required: false,
                    markedAsRequired: true,
                    inlineLabel: true,
                    helperText: 'Read the terms.',
                }),
            ]),
        ],
        (request) => {
            calls.push(request)
            return request.state.terms
                ? { result: null }
                : { result: null, errors: { terms: 'Accept the terms.' } }
        },
    )
    await addTheme(page)
    await expect(
        page.getByRole('checkbox', { name: 'Marketing (required)' }),
    ).toBeVisible()
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    const terms = page.getByRole('checkbox', { name: 'Terms (required)' })
    await expect(terms).toBeFocused()
    expect(calls[0].state).toEqual({ marketing: false, terms: false })
    await expect(terms).toHaveAttribute('aria-invalid', 'true')
    await expect(terms).toHaveAccessibleDescription(
        'Read the terms. Accept the terms.',
    )
    await checkAccessibility(page)
    await page.keyboard.press('Space')
    await expect(terms).toBeChecked()
    await save.click()
    await expect(terms).toHaveAccessibleDescription('Read the terms.')
    expect(calls[1].state).toEqual({ marketing: false, terms: true })
})

test('a simple repeater hides the label without hiding an inline checkbox', async (context) => {
    const members = repeater(['ada'], { simple: true })
    members.schema[0].schema = [checkbox('members.ada', 'Active')]
    const page = await schemaPage(context, [
        form({ members: ['ada'], 'members.ada': true }, [members]),
    ])
    await addTheme(page)
    const active = page.getByRole('checkbox', { name: 'Active' })
    await active.uncheck()
    await expect(active).not.toBeChecked()
})
