import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { assertAccessible } from './fixtures/accessibility.mjs'
import { renderRepeater } from './fixtures/repeater.mjs'

function tagsInput(props = {}) {
    return {
        type: 'tags-input',
        key: 'settings.tags',
        props: {
            name: 'tags',
            label: 'Tags',
            disabled: false,
            required: false,
            helperText: null,
            live: null,
            prefix: null,
            suffix: null,
            prefixIcon: null,
            suffixIcon: null,
            prefixIconColor: 'gray',
            suffixIconColor: 'gray',
            inlinePrefix: false,
            inlineSuffix: false,
            placeholder: 'New tag',
            readOnly: false,
            suggestions: [],
            splitKeys: [],
            tagPrefix: null,
            tagSuffix: null,
            color: 'primary',
            reorderable: false,
            loadingPlaceholder: null,
            ...props,
        },
    }
}

async function render(context, props, { tags = ['laravel'], direction } = {}) {
    const submitted = []
    const page = await renderRepeater(
        context,
        (route) => {
            const request = route.request().postDataJSON()
            if (request.method === 'submit') submitted.push(request.state.tags)
            return route.fulfill({ json: { result: null } })
        },
        { component: tagsInput(props), state: { tags }, direction },
    )
    await expect(page.locator('.fi-fo-tags-input')).toBeVisible()
    await expect(page.locator('.fi-fo-tags-input-loading')).toHaveCount(0)
    const tagsShown = () =>
        page
            .locator('.fi-badge-label')
            .evaluateAll((labels) => labels.map((label) => label.textContent))

    return { page, submitted, tagsShown }
}

test('a tags input adds tags with Enter, split keys, Tab and paste, skipping blank and repeated tags', async (context) => {
    const { page, submitted, tagsShown } = await render(context, {
        splitKeys: [',', 'Tab'],
        tagSuffix: '%',
    })
    const input = page.getByRole('combobox', { name: /^Tags/ })

    await input.fill('react')
    await input.press('Enter')
    await input.pressSequentially('inertia,  ,laravel,')
    assert.deepEqual(await tagsShown(), ['laravel%', 'react%', 'inertia%'])
    await expect(
        page.getByRole('status').filter({ hasText: 'Added' }),
    ).toHaveText('Added: inertia%')

    await input.fill('vue')
    await input.press('Tab')
    await expect(input).toBeFocused()
    await input.press('Tab')
    await expect(input).not.toBeFocused()

    await input.focus()
    await page.evaluate(() => {
        const data = new DataTransfer()
        data.setData('text', 'go, rust\nzig')
        document
            .querySelector('.fi-fo-tags-input input:not([type=hidden])')
            .dispatchEvent(
                new ClipboardEvent('paste', {
                    clipboardData: data,
                    bubbles: true,
                    cancelable: true,
                }),
            )
    })
    assert.deepEqual(await tagsShown(), [
        'laravel%',
        'react%',
        'inertia%',
        'vue%',
        'go%',
        'rust zig%',
    ])

    await page.getByRole('button', { name: 'Delete react%' }).click()
    await expect(input).toBeFocused()
    await expect(
        page.getByRole('status').filter({ hasText: 'Removed' }),
    ).toHaveText('Removed: react%')

    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => submitted.length).toBe(1)
    assert.deepEqual(submitted[0], [
        'laravel',
        'inertia',
        'vue',
        'go',
        'rust zig',
    ])
})

test('a split key that a virtual keyboard types into the text still finishes the tag', async (context) => {
    const { page, tagsShown } = await render(context, { splitKeys: [','] })
    const input = page.getByRole('combobox', { name: /^Tags/ })

    // `fill()` sends the text without key events, as Android keyboards do.
    await input.fill('kotlin,swi')
    assert.deepEqual(await tagsShown(), ['laravel', 'kotlin'])
    await expect(input).toHaveValue('swi')
})

test('a tags input suggests tags it doesn’t have yet, and adds the one the pointer chooses', async (context) => {
    const { page, tagsShown } = await render(context, {
        suggestions: ['laravel', 'livewire', 'react'],
    })
    const input = page.getByRole('combobox', { name: /^Tags/ })

    await input.fill('l')
    await expect(page.getByRole('option')).toHaveText(['livewire'])
    await page.getByRole('option', { name: 'livewire' }).click()
    assert.deepEqual(await tagsShown(), ['laravel', 'livewire'])
    await expect(input).toHaveValue('')
})

for (const direction of ['ltr', 'rtl']) {
    test(`the keyboard moves a tag forward with the ${direction === 'rtl' ? 'left' : 'right'} arrow key when the page is ${direction.toUpperCase()}`, async (context) => {
        const { page, tagsShown } = await render(
            context,
            { reorderable: true },
            { tags: ['a', 'b', 'c'], direction },
        )

        await page
            .getByRole('button', { name: 'a, position 1 of 3', exact: true })
            .focus()
        await page.keyboard.press('Space')
        await page.keyboard.press(
            direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight',
        )
        await page.keyboard.press('Space')
        await expect.poll(tagsShown).toEqual(['b', 'a', 'c'])
        await expect(
            page.getByRole('button', {
                name: 'a, position 2 of 3',
                exact: true,
            }),
        ).toBeFocused()
    })
}

test('a read-only tags input ignores pastes and can’t remove or move its tags, and a disabled one shows only its tags', async (context) => {
    const { page, tagsShown } = await render(context, {
        readOnly: true,
        reorderable: true,
        placeholder: null,
    })
    const input = page.getByRole('combobox', { name: /^Tags/ })

    await input.focus()
    await page.evaluate(() => {
        const data = new DataTransfer()
        data.setData('text', 'php')
        document.activeElement.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData: data,
                bubbles: true,
                cancelable: true,
            }),
        )
    })
    assert.deepEqual(await tagsShown(), ['laravel'])
    await expect(page.getByRole('button', { name: /Delete/ })).toHaveCount(0)
    await expect(page.locator('.fi-badge-label[role=button]')).toHaveCount(0)

    const disabled = await render(context, {
        disabled: true,
        placeholder: null,
    })
    await expect(
        disabled.page.locator('.fi-fo-tags-input input:not([type=hidden])'),
    ).toHaveCount(0)
    assert.equal(
        await disabled.page
            .locator('.fi-fo-tags-input-tags-ctn')
            .evaluate((element) => getComputedStyle(element).borderTopWidth),
        '0px',
    )
})

test('a required tags input says so, names its group and passes accessibility checks', async (context) => {
    const { page } = await render(context, {
        required: true,
        reorderable: true,
        suggestions: ['react'],
    })

    await expect(page.getByRole('group', { name: 'Tags' })).toBeVisible()
    await expect(
        page.getByRole('combobox', { name: 'Tags (required)' }),
    ).toBeVisible()
    await assertAccessible(page)
})
