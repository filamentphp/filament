import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { assertAccessible } from './fixtures/accessibility.mjs'
import {
    modalButton,
    renderRepeater,
    repeater,
    surfaceContent,
    surfaceField,
} from './fixtures/repeater.mjs'

const state = {
    body: ['first', 'hidden', 'last'],
    'body.first.type': 'title',
    'body.first.data.text': 'Welcome',
    'body.hidden.type': 'draft',
    'body.hidden.data.text': 'Unpublished',
    'body.last.type': 'title',
    'body.last.data.text': 'Contact us',
}

function action(owner, operation, label, modal) {
    const slot = `${operation}Button`
    const key = `${owner.key}.@${slot}`
    const trigger = modal
        ? modalButton(`${key}.button`, { label })
        : {
              type: 'button',
              key: `${key}.button`,
              props: {
                  label,
                  action: {
                      method: 'action',
                      writing: true,
                      repeaterOperation: operation,
                  },
              },
          }
    owner.schema.push({ type: 'slot', key, props: { slot }, schema: [trigger] })
}

function builder(values = state, props = {}) {
    const field = repeater(values.body, {
        name: 'body',
        label: 'Body',
        collapsible: true,
        addBetween: true,
        reorderableWithDragAndDrop: true,
    })
    field.type = 'builder'
    Object.assign(field.props, {
        itemIdentity: 'type',
        blockLabels: true,
        itemNumbers: true,
        blockPreviews: false,
        interactiveBlockPreviews: false,
        searchable: true,
        searchPrompt: 'Find a block',
        noSearchResultsMessage: 'No matching blocks',
        blockPickerWidth: 'md',
        blockPickerColumns: { md: 2 },
        blocks: [
            { name: 'text', label: 'Paragraph', icon: null, group: 'Text' },
            {
                name: 'title',
                label: 'Heading',
                icon: 'heroicon-h1',
                group: null,
            },
            {
                name: 'image',
                label: 'Image',
                icon: 'heroicon-photo',
                group: 'Media',
            },
        ],
        ...props,
    })
    for (const row of field.schema) {
        const { item } = row.props
        row.type = 'builder-item'
        Object.assign(row.props, {
            label: values[`body.${item}.data.text`],
            visible: item !== 'hidden',
            icon: 'heroicon-h1',
            preview: item === 'first' ? 'heading' : null,
        })
        const input = row.schema[0]
        input.key = `${row.key}.data.text`
        input.props.name = `body.${item}.data.text`
        input.props.label = 'Text'
        action(row, 'addBetween', 'Insert', field.props.blockPreviews)
        if (field.props.blockPreviews) action(row, 'edit', 'Change', true)
    }
    action(field, 'add', 'Add section', field.props.blockPreviews)
    return field
}

test('the block picker filters locally, resets, and runs just the chosen add action', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            const values = {
                ...request.state,
                body: ['first', 'new', 'hidden', 'last'],
                'body.new.type': request.arguments.block,
                'body.new.data.text': '',
            }
            return route.fulfill({
                json: {
                    result: true,
                    state: values,
                    nodes: { 'settings.body': builder(values, { blocks: [] }) },
                },
            })
        },
        { state, component: builder(), strict: true },
    )
    const add = page.getByRole('button', { name: 'Add section' })
    await add.click()
    const search = page.getByRole('combobox', { name: 'Find a block' })
    await expect(search).toBeFocused()
    const picker = page.getByRole('dialog', { name: 'Add section' })
    await expect(picker.getByRole('option')).toHaveText([
        'Heading',
        'Paragraph',
        'Image',
    ])
    await expect(picker).toHaveCSS('width', '448px')
    await expect(
        picker.locator('.fi-fo-builder-block-picker-groups'),
    ).toHaveCSS('column-count', '2')
    await search.fill('IMAG')
    await expect(picker.getByText('Media')).toBeVisible()
    await expect(picker.getByText('Text', { exact: true })).toBeHidden()
    await expect(picker.getByRole('option')).toHaveText(['Image'])
    await search.fill('absent')
    await expect(picker.getByRole('status')).toHaveText('No matching blocks')
    await search.press('Escape')
    await expect(search).toHaveValue('')
    await search.press('Escape')
    await expect(add).toBeFocused()
    await expect(picker).toHaveCount(0)
    await add.click()
    await search.fill('Heading')
    await add.click()
    await expect(picker).toHaveCount(0)
    await add.click()
    await expect(search).toHaveValue('')
    await search.press('Escape')
    await expect(picker).toHaveCount(0)
    await page
        .getByRole('button', { name: 'Insert blocks 1 and 2 of body' })
        .click()
    await search.press('ArrowDown')
    assert.equal(requests.length, 0)
    await expect(search).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('textbox').nth(1)).toBeFocused()
    assert.equal(requests.length, 1)
    assert.equal(
        requests[0].component,
        'settings.body.first.@addBetweenButton.button',
    )
    assert.deepEqual(requests[0].arguments, {
        block: 'text',
        identity: 'title',
    })
    await expect(add).toHaveCount(0)
    await expect(page.getByRole('button', { name: /Insert/ })).toHaveCount(0)
})

test('the default picker supports keyboard navigation without a search field', async (context) => {
    const page = await renderRepeater(
        context,
        (route) => route.fulfill({ json: { result: true, state } }),
        { state, component: builder(state, { searchable: false }) },
    )
    const add = page.getByRole('button', { name: 'Add section' })
    await add.press('ArrowDown')
    await expect(page.getByRole('menuitem', { name: 'Heading' })).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(add).toBeFocused()
    await add.press('ArrowDown')
    await page.keyboard.press('ArrowDown')
    const request = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.keyboard.press('Enter')
    assert.deepEqual((await request).postDataJSON().arguments, {
        block: 'text',
    })
})

test('moving repeated block types keeps their own drafts, collapsed state and hidden siblings', async (context) => {
    const requests = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            requests.push(request)
            const values = { ...request.state, body: request.arguments.items }
            return route.fulfill({
                json: {
                    result: true,
                    state: values,
                    nodes: { 'settings.body': builder(values) },
                },
            })
        },
        { state, component: builder(), direction: 'rtl' },
    )
    const labels = page.locator('.fi-fo-builder-item-header-label')
    await expect(labels).toHaveText(['Welcome 1', 'Contact us 2'])
    await page.getByRole('textbox').first().fill('My draft')
    await page.getByRole('button', { name: 'Collapse block 2 of body' }).click()
    const handle = page.getByRole('button', {
        name: 'Move block 1 of body',
        exact: true,
    })
    await handle.press('Space')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Space')
    await expect(labels).toHaveText(['Contact us 1', 'My draft 2'])
    assert.deepEqual(requests[0].arguments.items, ['last', 'first', 'hidden'])
    assert.equal(requests[0].state['body.hidden.data.text'], 'Unpublished')
    await expect(page.getByRole('textbox')).toHaveValue('My draft')
    await page.getByRole('button', { name: 'Move up block 2 of body' }).click()
    await expect(labels).toHaveText(['My draft 1', 'Contact us 2'])
    assert.deepEqual(requests[1].arguments, {
        items: ['first', 'last', 'hidden'],
        identity: 'title',
    })
    await page.getByRole('button', { name: 'Expand all' }).click()
    await expect(page.getByRole('textbox')).toHaveCount(2)
})

test('a lone headerless block stays accessible when initially collapsed', async (context) => {
    const values = { ...state, body: ['first', 'hidden'] }
    const page = await renderRepeater(
        context,
        () => assert.fail('Unexpected request'),
        {
            state: values,
            component: builder(values, { itemHeaders: false, collapsed: true }),
        },
    )
    await expect(page.getByRole('textbox')).toHaveValue('Welcome')
    await expect(page.getByRole('textbox')).toBeVisible()
})

test('custom move buttons move past hidden blocks', async (context) => {
    const field = builder(state, { reorderableWithButtons: true })
    action(field.schema[0], 'moveDown', 'Later', false)
    const page = await renderRepeater(
        context,
        (route) =>
            route.fulfill({
                json: {
                    result: true,
                    state: { body: ['last', 'first', 'hidden'] },
                },
            }),
        { state, component: field },
    )
    const request = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.getByRole('button', { name: 'Later block 1 of body' }).click()
    assert.deepEqual((await request).postDataJSON().arguments, {
        identity: 'title',
        items: ['last', 'first', 'hidden'],
    })
})

for (const interactive of [false, true]) {
    test(`${interactive ? 'interactive' : 'inert'} previews use block data and retain the configured edit and add dialogs`, async (context) => {
        const requests = []
        const page = await renderRepeater(
            context,
            (route) => {
                const request = route.request().postDataJSON()
                requests.push(request)
                return route.fulfill({
                    json: {
                        result: surfaceContent({ name: 'Welcome' }, [
                            surfaceField(),
                        ]),
                    },
                })
            },
            {
                state,
                component: builder(state, {
                    blockPreviews: true,
                    interactiveBlockPreviews: interactive,
                    blockLabels: false,
                }),
            },
        )
        const preview = page.locator('.fi-fo-builder-item-preview')
        await expect(preview).toHaveText('Welcome')
        await expect(
            page.locator('.fi-fo-builder-item-header-label'),
        ).toHaveCount(0)
        await expect(page.getByRole('textbox')).toHaveValue('Contact us')
        if (interactive) {
            await page.getByRole('link', { name: 'Welcome' }).click()
            await expect(page).toHaveURL(/#heading$/)
            await page
                .getByRole('button', { name: 'Change block 1 of body' })
                .click()
        } else {
            await preview.locator('a').focus()
            await expect(preview.locator('a')).not.toBeFocused()
            await page
                .locator('.fi-fo-builder-item-preview-edit-overlay')
                .click()
        }
        const editDialog = page.getByRole('dialog', {
            name: 'Change',
            exact: true,
        })
        await expect(
            editDialog.getByRole('textbox', { name: 'Member name' }),
        ).toHaveValue('Welcome')
        await editDialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        assert.equal(
            requests[0].component,
            'settings.body.first.@editButton.button',
        )
        assert.deepEqual(requests[0].arguments.mount, { identity: 'title' })
        await expect(preview).toHaveText('Welcome')
        await page.getByRole('button', { name: 'Add section' }).click()
        const search = page.getByRole('combobox')
        await search.fill('Image')
        await search.press('Enter')
        const addDialog = page.getByRole('dialog', {
            name: 'Add section',
            exact: true,
        })
        await expect(
            addDialog.getByRole('textbox', { name: 'Member name' }),
        ).toHaveValue('Welcome')
        await addDialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click()
        assert.equal(requests[1].component, 'settings.body.@addButton.button')
        assert.deepEqual(requests[1].arguments.mount, { block: 'image' })
        await expect(
            page.getByRole('button', { name: 'Add section' }),
        ).toBeFocused()
        await expect(preview).toHaveText('Welcome')
    })
}

test('a narrow RTL picker fits the viewport and remains accessible in dark and light themes', async (context) => {
    const component = builder(state, {
        searchPrompt: 'ابحث عن وحدة',
        searchable: true,
    })
    const page = await renderRepeater(
        context,
        () => assert.fail('Unexpected request'),
        { state, component, direction: 'rtl' },
    )
    await page.setViewportSize({ width: 390, height: 800 })
    await page.getByRole('button', { name: 'Add section' }).click()
    await expect(
        page.getByRole('combobox', { name: 'ابحث عن وحدة' }),
    ).toBeFocused()
    const picker = page.locator('.fi-fo-builder-block-picker')
    await expect(
        picker.locator('.fi-fo-builder-block-picker-groups'),
    ).toHaveCSS('column-count', '1')
    const bounds = await picker.boundingBox()
    assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= 390)
    await assertAccessible(page)
})
