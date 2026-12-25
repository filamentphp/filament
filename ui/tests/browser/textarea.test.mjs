import { test } from 'node:test'
import { expect } from 'playwright/test'

import { repeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

function textarea(name, label, props) {
    return {
        type: 'textarea',
        key: `settings.${name}`,
        props: { name, label, ...props },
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

test('`Textarea` grows and shrinks to its rows and keeps read-only text focusable', async (context) => {
    const page = await schemaPage(context, [
        form({ notes: '', terms: 'Standard terms', draft: '' }, [
            textarea('notes', 'Notes', {
                rows: 3,
                cols: 40,
                autosize: true,
                grammarlyDisabled: true,
                extraInputAttributes: { spellcheck: 'false' },
                autocomplete: 'off',
                helperText: 'Internal only.',
                autofocus: true,
            }),
            textarea('terms', 'Terms', { readOnly: true, required: true }),
            textarea('draft', 'Draft', { disabled: true }),
        ]),
    ])
    const notes = page.getByRole('textbox', { name: 'Notes' })
    await expect(notes).toBeFocused()
    await expect(notes).toHaveAccessibleDescription('Internal only.')
    await expect(notes).toHaveAttribute('cols', '40')
    await expect(notes).toHaveAttribute('autocomplete', 'off')
    for (const attribute of [
        'spellcheck',
        'data-gramm',
        'data-gramm_editor',
        'data-enable-grammarly',
    ]) {
        await expect(notes).toHaveAttribute(attribute, 'false')
    }
    await expect(notes).toHaveCSS('resize', 'none')
    const height = async () => (await notes.boundingBox()).height
    const initial = await height()
    await notes.fill('one\ntwo\nthree')
    expect(await height()).toBe(initial)
    await notes.press('Enter')
    await expect.poll(height).toBeGreaterThan(initial)
    await notes.fill('one')
    await expect.poll(height).toBe(initial)
    await notes.press('Tab')
    const terms = page.getByRole('textbox', { name: 'Terms' })
    await expect(terms).toBeFocused()
    await expect(terms).not.toBeEditable()
    await expect(terms).toHaveJSProperty('required', false)
    await expect(terms).toHaveCSS('resize', 'vertical')
    await expect(page.getByLabel('Draft')).toBeDisabled()
    await checkAccessibility(page)
})

test('`Textarea` only sends committed characters from a live repeater item and preserves raw edits on error', async (context) => {
    const calls = []
    const members = repeater(['ada', 'grace'])
    for (const item of members.schema) {
        item.schema = [
            textarea(`members.${item.props.item}.bio`, 'Biography', {
                minLength: 3,
                maxLength: 4,
                live: { onBlur: false, debounce: 1 },
            }),
        ]
    }
    const page = await schemaPage(
        context,
        [
            form(
                {
                    members: ['ada', 'grace'],
                    'members.ada.bio': '🙂\n',
                    'members.grace.bio': 'Grace',
                    note: '',
                },
                [
                    members,
                    textarea('note', 'Note', {
                        hasStateCleanup: true,
                        maxLength: 2,
                        live: { onBlur: true },
                    }),
                ],
            ),
        ],
        (request) => {
            calls.push(request)
            return request.method === 'submit'
                ? { result: null, errors: { note: 'Use two characters.' } }
                : { result: null }
        },
    )
    const bio = page.getByLabel('Biography').first()
    await expect(bio).toHaveValue('🙂\n')
    expect(await bio.evaluate((input) => input.validity.valid)).toBe(false)
    await bio.press('Control+End')
    const session = await page.context().newCDPSession(page)
    await session.send('Input.imeSetComposition', {
        text: 'zhongwen',
        selectionStart: 8,
        selectionEnd: 8,
    })
    await expect(bio).toHaveValue('🙂\nzhongwen')
    expect(calls).toHaveLength(0)
    await session.send('Input.insertText', { text: '中文啊' })
    await expect(bio).toHaveValue('🙂\n中文')
    expect(await bio.evaluate((input) => input.validity.valid)).toBe(true)
    await expect.poll(() => calls.length).toBe(1)
    expect(calls[0]).toMatchObject({
        method: 'afterStateUpdated',
        updated: ['members.ada.bio'],
        state: { 'members.ada.bio': '🙂\n中文', 'members.grace.bio': 'Grace' },
    })

    const note = page.getByLabel('Note', { exact: true })
    await note.fill('  A\nB  ')
    expect(calls).toHaveLength(1)
    await note.press('Tab')
    await expect.poll(() => calls.length).toBe(2)
    expect(calls[1].state.note).toBe('  A\nB  ')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(note).toHaveAttribute('aria-invalid', 'true')
    await expect(note).toHaveAccessibleDescription('Use two characters.')
    await expect(note).toHaveValue('  A\nB  ')
})
