import { test } from 'node:test'
import { expect } from 'playwright/test'

import { repeater } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

function toggle(name, label, props = {}) {
    return {
        type: 'toggle',
        key: `settings.${name}`,
        props: {
            name,
            label,
            inline: true,
            onIcon: null,
            offIcon: null,
            onColor: 'primary',
            offColor: null,
            ...props,
        },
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

test('`Toggle` binds labels, keyboard edits, disabled state and validation to boolean form values', async (context) => {
    const calls = []
    const fields = [
        toggle('marketing', 'Marketing', { required: true }),
        toggle('terms', 'Terms', {
            helperText: 'Read the terms.',
            onIcon: 'heroicon-m-check',
            offIcon: 'heroicon-m-x-mark',
            onColor: 'success',
            offColor: 'danger',
            extraAttributes: { class: 'preference' },
            extraInputAttributes: { id: 'terms', class: 'consent' },
        }),
        toggle('locked', 'Locked', { disabled: true }),
    ]
    const page = await schemaPage(
        context,
        [form({ marketing: false, terms: false, locked: true }, fields)],
        (request) => {
            calls.push(request)
            return request.state.terms
                ? {
                      result: null,
                      submitted: { state: request.state, schema: fields },
                  }
                : { result: null, errors: { terms: 'Accept the terms.' } }
        },
    )
    const terms = page.getByRole('switch', { name: 'Terms', exact: true })
    await expect(terms).toHaveId('terms')
    await expect(terms).toContainClass('preference consent')
    await expect(terms.locator('svg')).toHaveCount(1)
    const offIcon = await terms.locator('svg').innerHTML()
    await expect(page.getByRole('switch', { name: 'Locked' })).toBeDisabled()
    await page.getByText('Locked', { exact: true }).click({ force: true })
    await expect(page.getByRole('switch', { name: 'Locked' })).toBeChecked()
    await page.getByRole('button', { name: 'Save' }).click()
    expect(calls[0].state).toEqual({
        marketing: false,
        terms: false,
        locked: true,
    })
    await expect(terms).toBeFocused()
    await expect(terms).toHaveAttribute('aria-invalid', 'true')
    await expect(terms).toHaveAccessibleDescription(
        'Read the terms. Accept the terms.',
    )
    await terms.press('Space')
    await expect(terms).toBeChecked()
    expect(await terms.locator('svg').innerHTML()).not.toBe(offIcon)
    await page.getByText('Terms', { exact: true }).click()
    await expect(terms).not.toBeChecked()
    await terms.press('Space')
    await page.getByRole('button', { name: 'Save' }).click()
    expect(calls[1].state).toEqual({
        marketing: false,
        terms: true,
        locked: true,
    })
    await expect(terms).toHaveAccessibleDescription('Read the terms.')
    await checkAccessibility(page)
})

test('`Toggle` retains focus through dynamic inline layouts and commits `live.onBlur` only on blur', async (context) => {
    const calls = []
    const members = repeater(['ada'], { simple: true })
    members.schema[0].schema = [toggle('members.ada', 'Active')]
    const page = await schemaPage(
        context,
        [
            form({ weekly: true, members: ['ada'], 'members.ada': true }, [
                {
                    ...toggle('weekly', 'Weekly summary', {
                        live: { onBlur: true, debounce: null },
                    }),
                    expressions: { inline: { state: 'weekly' } },
                },
                members,
            ]),
        ],
        (request) => {
            calls.push(request)
            return { result: null }
        },
    )
    const weekly = page.getByRole('switch', { name: 'Weekly summary' })
    await weekly.press('Space')
    await expect(weekly).not.toBeChecked()
    await expect(weekly).toBeFocused()
    const control = await weekly.boundingBox()
    const label = await page
        .getByText('Weekly summary', { exact: true })
        .boundingBox()
    expect(control.y).toBeGreaterThan(label.y)
    expect(calls).toHaveLength(0)
    await page.keyboard.press('Tab')
    await expect.poll(() => calls.length).toBe(1)
    expect(calls[0]).toMatchObject({
        method: 'afterStateUpdated',
        state: { weekly: false },
        updated: ['weekly'],
    })
    const active = page.getByRole('switch', { name: 'Active' })
    await expect(active).toBeVisible()
    await active.press('Space')
    await expect(active).not.toBeChecked()
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    await active.press('Space')
    await expect
        .poll(async () => {
            const track = await active.boundingBox()
            const thumb = await active.locator('.fi-toggle-thumb').boundingBox()
            return thumb.x - track.x
        })
        .toBeLessThan(5)
})

test('`Toggle` keeps its thumb distinguishable from semantic and authored tracks in both themes', async (context) => {
    const colors = [
        'primary',
        'gray',
        'success',
        'info',
        'warning',
        'danger',
        'authored',
    ]
    const page = await schemaPage(context, [
        form(
            Object.fromEntries(colors.map((color) => [color, true])),
            colors.map((color) =>
                toggle(color, color, {
                    onColor: color,
                    ...(color === 'authored'
                        ? {
                              extraAttributes: {
                                  style: '--authored: #00c950',
                              },
                          }
                        : {}),
                }),
            ),
        ),
    ])
    await page.emulateMedia({ reducedMotion: 'reduce' })
    await expect(
        page.getByRole('switch', { name: 'success', exact: true }),
    ).toBeChecked()
    for (const dark of [false, true]) {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            dark,
        )
        await expect(
            page.getByRole('switch', { name: 'authored', exact: true }),
        ).toHaveCSS('background-color', 'rgb(0, 201, 80)')
        await page.evaluate(
            () =>
                new Promise((resolve) =>
                    requestAnimationFrame(() => requestAnimationFrame(resolve)),
                ),
        )
        await expect
            .poll(
                () =>
                    page
                        .getByRole('switch')
                        .evaluateAll((elements) =>
                            elements.map((element) => {
                                const canvas = document
                                    .createElement('canvas')
                                    .getContext('2d')
                                const luminance = (color) => {
                                    canvas.fillStyle = color
                                    canvas.fillRect(0, 0, 1, 1)
                                    const channels = [
                                        ...canvas.getImageData(0, 0, 1, 1).data,
                                    ]
                                        .slice(0, 3)
                                        .map((channel) => {
                                            channel /= 255
                                            return channel <= 0.04045
                                                ? channel / 12.92
                                                : ((channel + 0.055) / 1.055) **
                                                      2.4
                                        })
                                    return channels.reduce(
                                        (sum, channel, index) =>
                                            sum +
                                            channel *
                                                [0.2126, 0.7152, 0.0722][index],
                                        0,
                                    )
                                }
                                const track = luminance(
                                    getComputedStyle(element).backgroundColor,
                                )
                                const thumb = luminance(
                                    getComputedStyle(
                                        element.querySelector(
                                            '.fi-toggle-thumb',
                                        ),
                                    ).backgroundColor,
                                )
                                return (
                                    (Math.max(track, thumb) + 0.05) /
                                    (Math.min(track, thumb) + 0.05)
                                )
                            }),
                        )
                        .then((ratios) => Math.min(...ratios)),
                { message: `${dark ? 'Dark' : 'Light'} thumb contrast` },
            )
            .toBeGreaterThanOrEqual(3)
    }
})

test('`Toggle` draws an unset off color as a light neutral, apart from an explicit `gray`', async (context) => {
    const page = await schemaPage(context, [
        form({ unset: false, gray: false, empty: false, flag: false }, [
            toggle('unset', 'Unset'),
            toggle('gray', 'Gray', { offColor: 'gray' }),
            {
                ...toggle('empty', 'Empty'),
                expressions: {
                    offColor: {
                        if: [
                            { eq: [{ state: 'flag' }, { value: true }] },
                            { value: 'danger' },
                            { value: '' },
                        ],
                    },
                },
            },
            toggle('flag', 'Flag'),
        ]),
    ])
    await page.emulateMedia({ reducedMotion: 'reduce' })
    const unset = page.getByRole('switch', { name: 'Unset', exact: true })
    const gray = page.getByRole('switch', { name: 'Gray', exact: true })
    const empty = page.getByRole('switch', { name: 'Empty', exact: true })
    const light = await unset.evaluate(
        (element) => getComputedStyle(element).backgroundColor,
    )
    await expect(gray).toContainClass('fi-color')
    await expect(gray).not.toHaveCSS('background-color', light)
    await expect(unset).not.toContainClass('fi-color')
    await expect(empty).not.toContainClass('fi-color')
    await expect(empty).toHaveCSS('background-color', light)

    await unset.press('Space')
    await expect(unset).toContainClass('fi-color')
    await unset.press('Space')
    await expect(unset).not.toContainClass('fi-color')
    await expect(unset).toHaveCSS('background-color', light)
})
