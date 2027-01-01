import { test } from 'node:test'
import { expect } from 'playwright/test'

import { checkAccessibility, schemaPage } from './schema-page.mjs'

function form(state, props = {}) {
    return {
        type: 'form',
        key: 'brand',
        props: { state, submitActionLabel: 'Save' },
        schema: [
            {
                type: 'color-picker',
                key: 'brand.color',
                props: {
                    name: 'color',
                    label: 'Brand color',
                    helperText: null,
                    required: false,
                    disabled: false,
                    live: null,
                    prefix: null,
                    suffix: null,
                    prefixIcon: null,
                    suffixIcon: null,
                    prefixIconColor: 'gray',
                    suffixIconColor: 'gray',
                    inlinePrefix: false,
                    inlineSuffix: false,
                    format: 'hex',
                    placeholder: null,
                    readOnly: false,
                    presetColors: [
                        { color: '#EF4444', label: 'Red' },
                        { color: '#3b82f6', label: 'Blue' },
                    ],
                    eyeDropper: false,
                    copyable: false,
                    copyMessage: 'Copied',
                    loadingPlaceholder: null,
                    ...props,
                },
            },
        ],
    }
}

async function drag(page) {
    const box = await page
        .locator('.fi-fo-color-picker-panel .fi-fo-color-picker-area')
        .boundingBox()
    await page.mouse.move(box.x + box.width * 0.25, box.y + box.height * 0.5)
    await page.mouse.down()
    await page.mouse.move(box.x + box.width * 0.75, box.y + box.height * 0.25)
    await page.mouse.up()
}

test('a `ColorPicker` opens when its input is pressed, submits a preset exactly as written and keeps badly formed text as typed', async (context) => {
    const submissions = []
    const settings = form({ color: '#3b82f6' })
    const page = await schemaPage(context, [settings], (request) => {
        submissions.push(request.state.color)
        return {
            result: null,
            submitted: { state: request.state, schema: settings.schema },
        }
    })
    const input = page.getByRole('textbox', { name: 'Brand color' })
    const panel = page.getByRole('dialog', { name: 'Color picker' })

    await input.focus()
    await expect(panel).toBeHidden()
    await input.click()
    await expect(panel).toBeVisible()
    const presets = panel.getByRole('listbox', { name: 'Preset colors' })
    await expect(presets.getByRole('option', { name: 'Blue' })).toHaveAttribute(
        'aria-selected',
        'true',
    )
    await checkAccessibility(page)

    // The preset's uppercase spelling is what the developer wrote.
    await presets.getByRole('option', { name: 'Red' }).click()
    await expect(input).toHaveValue('#EF4444')
    await input.press('Escape')
    await expect(panel).toBeHidden()
    await expect(input).toBeFocused()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect.poll(() => submissions).toEqual(['#EF4444'])

    // Direct submission reads named inputs, and only the typed text names the field.
    await expect(page.locator('input[name="color"]')).toHaveCount(1)
    await input.fill('url(https://example.com/x.png)')
    await expect(panel).toBeHidden()
    const preview = page.locator('.fi-fo-color-picker-preview')
    await expect(preview).toHaveAttribute('data-invalid', 'true')
    await expect(preview).not.toHaveAttribute('style')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => submissions.at(-1))
        .toBe('url(https://example.com/x.png)')

    await input.fill('')
    await expect(preview).toHaveAttribute('data-empty', 'true')

    // Enter submits the form, as in any text input.
    await expect(input).toHaveAttribute('aria-haspopup', 'dialog')
    await input.fill('#22c55e')
    await input.press('Enter')
    await expect.poll(() => submissions.at(-1)).toBe('#22c55e')
    await expect(panel).toBeHidden()
})

test('a live RGBA `ColorPicker` writes dragged colors in its format and keeps its error through live updates', async (context) => {
    const updates = []
    const page = await schemaPage(
        context,
        [
            form(
                { color: 'rgba(14, 165, 233, 0.5)' },
                { format: 'rgba', live: { onBlur: false, debounce: null } },
            ),
        ],
        (request) => {
            if (request.method === 'submit') {
                return {
                    result: null,
                    errors: { color: 'The brand color is too bright.' },
                }
            }
            updates.push(request.state.color)
            return { result: null }
        },
    )
    const input = page.getByRole('textbox', { name: 'Brand color' })

    await page.getByRole('button', { name: 'Save' }).click()
    await expect(input).toHaveAccessibleDescription(
        'The brand color is too bright.',
    )

    await page
        .getByRole('button', { name: 'Open the color picker for brand color' })
        .click()
    await expect(page.getByRole('slider', { name: 'Opacity' })).toBeVisible()
    await drag(page)
    await expect(input).toHaveValue(/^rgba\(\d{1,3}, \d{1,3}, \d{1,3}, 0\.5\)$/)
    await expect.poll(() => updates.at(-1)).toBe(await input.inputValue())
    await expect(input).toHaveAccessibleDescription(
        'The brand color is too bright.',
    )
})

test('a read-only `ColorPicker` shows its color without opening the panel', async (context) => {
    const page = await schemaPage(
        context,
        [form({ color: '#22c55e' }, { readOnly: true })],
        () => ({ result: null }),
    )
    const input = page.getByRole('textbox', { name: 'Brand color' })

    await expect(input).not.toHaveAttribute('aria-haspopup')
    await input.focus()
    await input.press('ArrowDown')
    await expect(page.getByRole('dialog')).toBeHidden()
    await expect(input).toHaveValue('#22c55e')
    await expect(
        page.getByRole('button', {
            name: 'Open the color picker for brand color',
        }),
    ).toBeDisabled()
})

test('a `ColorPicker` returns focus to its input when Escape closes the panel from inside, and works without an eye dropper', async (context) => {
    const page = await schemaPage(
        context,
        [form({ color: '#3b82f6' }, { presetColors: [], eyeDropper: true })],
        () => ({ result: null }),
        (page) => page.addInitScript(() => delete window.EyeDropper),
    )
    const input = page.getByRole('textbox', { name: 'Brand color' })
    const panel = page.getByRole('dialog', { name: 'Color picker' })

    await input.click()
    await expect(
        panel.getByRole('button', { name: 'Pick a color from the screen' }),
    ).toBeHidden()
    // Only the unsupported eye dropper is left, so its row takes no space.
    await expect(panel.locator('.fi-fo-color-picker-controls')).toBeHidden()

    await panel.getByRole('slider', { name: 'Hue' }).focus()
    await page.keyboard.press('Escape')
    await expect(panel).toBeHidden()
    await expect(input).toBeFocused()

    await input.fill('#22c55e')
    await expect(input).toHaveValue('#22c55e')
})

test('a `ColorPicker` keeps its thumbs on their tracks right to left', async (context) => {
    const page = await schemaPage(
        context,
        [form({ color: '#ff0000' })],
        () => ({ result: null }),
    )
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    await page.getByRole('textbox', { name: 'Brand color' }).click()

    const centre = async (selector) => {
        const box = await page.locator(selector).boundingBox()
        return { x: box.x + box.width / 2, box }
    }
    // Full saturation is the area's far end, which is its left edge right to left.
    const area = await page.locator('.fi-fo-color-picker-area').boundingBox()
    const areaThumb = await centre(
        '.fi-fo-color-picker-area .fi-fo-color-picker-thumb',
    )
    expect(Math.abs(areaThumb.x - area.x)).toBeLessThan(1)
    // Hue 0 is the slider's start, its right edge.
    const slider = await page
        .locator('.fi-fo-color-picker-slider')
        .boundingBox()
    const hueThumb = await centre(
        '.fi-fo-color-picker-slider .fi-fo-color-picker-thumb',
    )
    expect(Math.abs(hueThumb.x - (slider.x + slider.width))).toBeLessThan(1)
    await expect(page.getByRole('slider', { name: 'Hue' })).toHaveAttribute(
        'aria-valuetext',
        '0 degrees',
    )
})
