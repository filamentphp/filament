import { test } from 'node:test'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import { modalButton, surfaceContent } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

function form(status, props) {
    return {
        type: 'form',
        key: 'settings',
        props: { state: { status }, submitActionLabel: 'Save' },
        schema: [
            {
                type: 'radio',
                key: 'settings.status',
                props: {
                    name: 'status',
                    label: 'Status',
                    options: [
                        { value: '0', label: 'Draft' },
                        {
                            value: 'archived',
                            label: 'Archived',
                            disabled: true,
                        },
                        { value: '1', label: 'Published' },
                    ],
                    descriptions: { 0: 'Not visible' },
                    ...props,
                },
            },
        ],
    }
}

test('`Radio` skips disabled choices and waits for blur outside the group to sync', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            form('1', {
                inline: true,
                autofocus: true,
                live: { onBlur: true, debounce: null },
                extraAttributes: { class: 'statuses' },
                extraInputAttributes: {
                    class: 'status',
                    name: 'override',
                    disabled: true,
                },
            }),
        ],
        (request) => {
            requests.push(request)
            return { result: null }
        },
    )
    await addTheme(page)
    const group = page.getByRole('radiogroup', { name: 'Status' })
    await expect(group).toContainClass('statuses fi-inline')
    const published = group.getByRole('radio', { name: 'Published' })
    await expect(published).toBeChecked()
    await expect(published).toBeFocused()
    await expect(group.getByRole('radio', { name: 'Archived' })).toBeDisabled()
    const draft = group.getByRole('radio', { name: 'Draft Not visible' })
    await published.press('ArrowLeft')
    await expect(draft).toBeFocused()
    await expect(draft).toBeChecked()
    await expect(draft).toContainClass('status fi-radio-input')
    expect(
        await page.locator('form').evaluate((form) => [...new FormData(form)]),
    ).toEqual([['status', '0']])
    expect(requests).toHaveLength(0)
    await draft.press('Tab')
    await expect.poll(() => requests.length).toBe(1)
    expect(requests[0]).toMatchObject({
        method: 'afterStateUpdated',
        state: { status: '0' },
        updated: ['status'],
    })
})

test('`Radio` cards wrap by column, announce errors and let the whole option select a value', async (context) => {
    const page = await schemaPage(
        context,
        [
            form(null, {
                cards: true,
                required: true,
                helperText: 'Choose one.',
                columns: { md: 2 },
            }),
        ],
        ({ state }) =>
            state.status
                ? { result: null }
                : { result: null, errors: { status: 'Select a status.' } },
    )
    await addTheme(page)
    const group = page.getByRole('radiogroup', { name: 'Status' })
    const draft = group.getByRole('radio', { name: /Draft/ })
    const published = group.getByRole('radio', { name: 'Published' })
    const save = page.getByRole('button', { name: 'Save' })
    await save.click()
    await expect(group).toHaveAccessibleDescription(
        'Choose one. Select a status.',
    )
    await expect(draft).toBeFocused()
    expect((await published.boundingBox()).x).toBeGreaterThan(
        (await draft.boundingBox()).x,
    )
    await page.setViewportSize({ width: 390, height: 720 })
    expect((await published.boundingBox()).x).toBe(
        (await draft.boundingBox()).x,
    )
    await page.getByText('Not visible').click()
    await expect(draft).toBeChecked()
    await save.click()
    await expect(group).toHaveAccessibleDescription('Choose one.')
    await checkAccessibility(page)
})

test('changing `Radio` options clears a removed choice before submission', async (context) => {
    const settings = form('1', { descriptions: {} })
    settings.props.state.restricted = false
    const [status] = settings.schema
    status.props.options[2].description = 'Visible to everyone'
    status.expressions = {
        options: {
            if: [
                { state: 'restricted' },
                { value: [] },
                { value: status.props.options },
            ],
        },
    }
    settings.schema.unshift({
        type: 'checkbox',
        key: 'settings.restricted',
        props: { name: 'restricted', label: 'Restrict', inline: true },
    })
    const requests = []
    const page = await schemaPage(context, [settings], (request) => {
        requests.push(request)
        return { result: null }
    })
    await expect(
        page.getByRole('radio', { name: 'Published Visible to everyone' }),
    ).toBeChecked()
    await page.getByRole('checkbox').click()
    await expect(page.getByRole('radio')).toHaveCount(0)
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => requests.length).toBe(1)
    expect(requests[0].state).toEqual({ restricted: true, status: null })
})

test('an action modal focuses the selected card and keeps rich descriptions non-interactive', async (context) => {
    const [status] = form('1', {
        cards: true,
        descriptions: {
            1: {
                plain: 'Public',
                html: '<a href="/public"><span class="text-blue-500"><strong>Public</strong></span></a>',
            },
        },
    }).schema
    status.key = 'editor.status'
    const page = await schemaPage(context, [modalButton('edit')], () => ({
        result: surfaceContent({ status: '1' }, [status]),
    }))
    await addTheme(page)
    await page.getByRole('button', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog')
    await expect(
        dialog.getByRole('radio', { name: 'Published Public' }),
    ).toBeFocused()
    await expect(dialog.locator('.text-blue-500 strong')).toHaveText('Public')
    await expect(dialog.getByRole('link')).toHaveCount(0)
})
