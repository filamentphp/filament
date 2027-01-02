import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton, surfaceContent } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const paragraph = (text) => ({
    type: 'paragraph',
    content: [{ type: 'text', text }],
})
const block = (id, config = {}) => ({
    type: 'customBlock',
    attrs: { id, config },
})
const heading = {
    type: 'text-input',
    key: 'editor.heading',
    props: { name: 'heading', label: 'Heading', type: 'text' },
}

function post(content, settings = {}) {
    return {
        type: 'form',
        key: 'post',
        props: {
            state: {
                body: { document: JSON.stringify({ type: 'doc', content }) },
            },
            submitActionLabel: 'Save',
        },
        schema: [
            {
                type: 'rich-editor',
                key: 'post.body',
                props: {
                    name: 'body',
                    label: 'Body',
                    toolbarButtons: [['customBlocks'], ['undo', 'redo']],
                    floatingToolbars: [],
                    linkProtocols: [],
                    textColors: {},
                    customBlocks: [
                        {
                            label: '',
                            blocks: [
                                {
                                    id: 'hours',
                                    label: 'Opening hours',
                                    icon: null,
                                },
                            ],
                        },
                        {
                            label: 'Éditorial',
                            blocks: [
                                {
                                    id: 'hero',
                                    label: 'Hero',
                                    icon: 'heroicon-o-photo',
                                    action: 'configureHero',
                                },
                                { id: 'quote', label: 'Quote', icon: null },
                            ],
                        },
                    ],
                    ...settings,
                },
                surfaces: {
                    configureHero: {
                        ...modalButton('hero', { label: 'Hero' }).surfaces
                            .modal,
                        key: 'configureHero',
                    },
                },
            },
        ],
    }
}

function previews({ customBlocks }) {
    return {
        result: customBlocks
            .map(({ key, id, config }) => ({
                key,
                label: id === 'hero' ? 'Featured story' : id,
                preview:
                    id === 'hours'
                        ? null
                        : `<section class="story" onclick="alert(1)"><h2>${config.heading === 'New' ? 'New' : 'Story'}</h2></section>`,
                shouldApplyProseStylingToPreview: id === 'hero',
            }))
            .reverse(),
    }
}

test('a confirmation-only block waits for insertion and has no edit action', async (context) => {
    const form = post([paragraph('Start')], { activePanel: 'customBlocks' })
    form.schema[0].props.customBlocks[1].blocks[0].confirmationOnly = true
    const page = await schemaPage(
        context,
        [form],
        ({ method, arguments: parameters }) => {
            if (method === 'getCustomBlockPreviewsForJs')
                return previews(parameters)
            if (method === 'prepareSurface') return { result: surfaceContent() }
            return {
                result: {
                    result: {},
                    submitted: { state: {}, schema: [] },
                    completion: { close: true },
                },
            }
        },
    )
    const hero = page.locator('[data-id="hero"]')
    await page.getByRole('button', { name: 'Hero' }).click()
    await expect(page.getByRole('dialog')).toBeVisible()
    await expect(hero).toHaveCount(0)
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(hero).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit block' })).toHaveCount(
        0,
    )
    await page.keyboard.press('F2')
    await expect(page.getByRole('dialog')).toHaveCount(0)
})

test('the block picker keeps the text selection through search and cancellation, then edits through the configured surface', async (context) => {
    const form = post([paragraph('Before here after')], {
        searchableCustomBlocks: true,
        customBlocksGrid: true,
    })
    const mounts = []
    let saved
    const page = await schemaPage(
        context,
        [form],
        ({ method, arguments: parameters, state }) => {
            if (method === 'getCustomBlockPreviewsForJs')
                return previews(parameters)
            if (method === 'prepareSurface') {
                mounts.push(parameters.mount)
                return {
                    result: surfaceContent(
                        { heading: '', ...parameters.mount.config },
                        [heading],
                    ),
                }
            }
            if (method === 'applySurface') {
                const { state } = parameters.request
                return {
                    result: {
                        result: state.heading ? state : [],
                        submitted: { state, schema: [heading] },
                        completion: { close: true },
                    },
                }
            }
            saved = JSON.parse(state.body.document)
            return { result: null, submitted: { state, schema: form.schema } }
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    const button = (name) => page.getByRole('button', { name, exact: true })
    const search = page.getByRole('searchbox', { name: 'Search blocks' })
    const hero = body.locator('[data-id="hero"]')
    const field = page.getByRole('textbox', { name: 'Heading' })
    await expect(search).toHaveCount(0)
    await body.focus()
    await body.press('Control+Home')
    await body.press('Control+ArrowRight')
    await body.press('ArrowRight')
    for (let index = 0; index < 4; index++) await body.press('Shift+ArrowRight')
    expect(await page.evaluate(() => getSelection().toString())).toBe('here')
    await body.press('Alt+F10')
    await expect(button('Blocks')).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(search).toBeFocused()
    const status = page
        .getByRole('region', { name: 'Blocks' })
        .getByRole('status')
    await expect(status).toHaveText('')
    await search.fill('  éDiToRiAl  ')
    await expect(button('Opening hours')).toHaveCount(0)
    await expect(button('Hero').locator('svg')).toBeVisible()
    await expect(button('Quote')).toBeVisible()
    await search.fill('Missing')
    await search.press('Enter')
    await expect(status).toHaveText('No blocks match your search.')
    await expect(status).toBeVisible()
    expect(saved).toBeUndefined()
    await button('Clear search').click()
    await expect(search).toHaveValue('')
    await expect(status).toHaveText('')
    await search.fill(' hERO ')
    await expect(button('Quote')).toHaveCount(0)
    await search.press('ArrowDown')
    await expect(button('Hero')).toBeFocused()
    await page.keyboard.press('Enter')
    await field.fill('Discard')
    await button('Cancel').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(body).toBeFocused()
    await expect
        .poll(() => page.evaluate(() => getSelection().toString()))
        .toBe('here')
    await expect(hero).toHaveCount(0)

    await button('Hero').click()
    await expect(field).toHaveValue('')
    await button('Apply').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(hero.locator('section.story')).toHaveText('Story')
    await expect(hero.locator('[onclick]')).toHaveCount(0)
    await expect(body).toBeFocused()
    await expect(body.locator(':scope > p')).toHaveText(['Before', 'after'])
    await button('Edit block').click()
    await field.fill('New')
    await button('Apply').click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(hero.locator('h2')).toHaveText('New')
    await expect(body).toBeFocused()
    await body.press('F2')
    await expect(field).toHaveValue('New')
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    expect(mounts).toEqual([
        { mode: 'insert', config: {} },
        { mode: 'insert', config: {} },
        { mode: 'edit', config: {} },
        { mode: 'edit', config: { heading: 'New' } },
    ])
    await search.fill('quote')
    await button('Quote').click()
    await expect(body.locator('[data-type="customBlock"]')).toHaveCount(2)
    await button('Close panel').click()
    await expect(button('Blocks')).toHaveAttribute('aria-pressed', 'false')
    await button('Save').click()
    await expect
        .poll(() => saved?.content.slice(1, 3))
        .toEqual([block('hero', { heading: 'New' }), block('quote')])
})

for (const mode of ['insert', 'edit']) {
    test(`a block ${mode} modal can apply twice without reusing the original target`, async (context) => {
        const form = post(
            mode === 'insert'
                ? [paragraph('Before here after')]
                : [paragraph('Before'), block('hero'), paragraph('after')],
            { activePanel: 'customBlocks' },
        )
        let saved
        const page = await schemaPage(
            context,
            [form],
            ({ method, arguments: parameters, state }) => {
                if (method === 'getCustomBlockPreviewsForJs')
                    return previews(parameters)
                if (method === 'prepareSurface')
                    return {
                        result: surfaceContent({ heading: '' }, [heading]),
                    }
                if (method === 'applySurface') {
                    const { state } = parameters.request
                    return {
                        result: {
                            result: state,
                            submitted: { state, schema: [heading] },
                            completion: { close: state.heading === 'Second' },
                        },
                    }
                }
                saved = JSON.parse(state.body.document)
                return {
                    result: null,
                    submitted: { state, schema: form.schema },
                }
            },
        )
        const body = page.getByRole('textbox', { name: 'Body' })
        if (mode === 'insert') {
            await body.press('Control+Home')
            await body.press('Control+ArrowRight')
            await body.press('ArrowRight')
            for (let index = 0; index < 4; index++)
                await body.press('Shift+ArrowRight')
            expect(await page.evaluate(() => getSelection().toString())).toBe(
                'here',
            )
            await page.getByRole('button', { name: 'Hero' }).click()
        } else await page.getByRole('button', { name: 'Edit block' }).click()
        const field = page.getByRole('textbox', { name: 'Heading' })
        const apply = page.getByRole('button', { name: 'Apply' })
        await field.fill('New')
        await apply.click()
        await expect(page.locator('[data-id="hero"] h2')).toHaveText('New')
        await field.fill('Second')
        await apply.click()
        await expect(body).toBeFocused()
        await page.getByRole('button', { name: 'Save' }).click()
        await expect
            .poll(() =>
                saved?.content.map((node) =>
                    node.type === 'paragraph' ? node.content[0].text : node,
                ),
            )
            .toEqual([
                mode === 'insert' ? 'Before ' : 'Before',
                ...(mode === 'insert'
                    ? [block('hero', { heading: 'New' })]
                    : []),
                block('hero', { heading: 'Second' }),
                mode === 'insert' ? ' after' : 'after',
            ])
    })
}

test('deletion shortcuts select the adjacent block before deleting it and undo restores it', async (context) => {
    const form = post([paragraph('Before'), block('hero'), paragraph('After')])
    const page = await schemaPage(
        context,
        [form],
        ({ arguments: parameters }) => previews(parameters),
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    const hero = body.locator('[data-id="hero"]')
    await expect(hero.locator('h2')).toBeVisible()
    for (const key of [
        'Backspace',
        'Control+Backspace',
        'Shift+Backspace',
        'Delete',
        'Control+Delete',
    ]) {
        const backward = key.endsWith('Backspace')
        await body.press(backward ? 'Control+End' : 'Control+Home')
        await body.press(backward ? 'Home' : 'End')
        await body.press(key)
        await expect(hero, key).toHaveAttribute('data-selected', 'true')
        await body.press(key)
        await expect(hero, key).toHaveCount(0)
        await body.press('Control+z')
        await expect(hero, key).toBeVisible()
        await expect(body.locator(':scope > p')).toHaveText(['Before', 'After'])
    }
})

test('F2 does not edit a previously selected block from another toolbar', async (context) => {
    const form = post([
        block('hero', { heading: 'First' }),
        block('hero', { heading: 'Second' }),
    ])
    const page = await schemaPage(
        context,
        [form],
        ({ method, arguments: parameters }) => {
            if (method === 'getCustomBlockPreviewsForJs')
                return previews(parameters)
            return {
                result: surfaceContent(parameters.mount.config, [heading]),
            }
        },
    )
    const heroes = page.locator('[data-id="hero"]')
    const controls = page.getByRole('button', { name: 'Edit block' })
    await controls.first().press('Escape')
    await expect(page.getByRole('textbox', { name: 'Body' })).toBeFocused()
    await expect(heroes.first()).toHaveAttribute('data-selected', 'true')
    await controls.last().focus()
    await expect(controls.last()).toBeFocused()
    await page.keyboard.press('F2')
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await page.keyboard.press('Enter')
    await expect(page.getByRole('textbox', { name: 'Heading' })).toHaveValue(
        'Second',
    )
})

test('blocks support drag and drop, keyboard moves, deletion and history without trusting pasted or stored previews', async (context) => {
    const unknown = block('retired', { message: 'Keep this' })
    const forged = {
        type: 'customBlock',
        attrs: { ...unknown.attrs, preview: '<b>Forged</b>', label: 'Fake' },
    }
    const form = post([paragraph('First'), forged, paragraph('Last')], {
        activePanel: 'customBlocks',
        minimalCustomBlockControls: true,
    })
    let saved
    const page = await schemaPage(
        context,
        [form],
        ({ method, arguments: parameters, state }) => {
            if (method === 'getCustomBlockPreviewsForJs')
                return previews(parameters)
            saved = JSON.parse(state.body.document)
            return { result: null, submitted: { state, schema: form.schema } }
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    const quote = body.locator('[data-id="quote"]')
    await expect(body.getByText('Block unavailable')).toBeVisible()
    await expect(body).not.toContainText('Fake')
    await page
        .getByRole('button', { name: 'Quote' })
        .dragTo(body.getByText('Last'), { targetPosition: { x: 1, y: 5 } })
    await expect(quote).toHaveClass(/custom-block-minimal/)
    await expect(quote.locator('.fi-not-prose section.story')).toBeVisible()
    const ids = () =>
        body
            .locator('[data-type="customBlock"]')
            .evaluateAll((blocks) => blocks.map((block) => block.dataset.id))
    await expect.poll(ids).toEqual(['retired', 'quote'])
    await quote.dragTo(body.getByText('First'))
    await expect.poll(ids).toEqual(['quote', 'retired'])
    await quote.getByRole('button', { name: 'Move block down' }).click()
    await expect.poll(ids).toEqual(['retired', 'quote'])
    await quote.getByRole('button', { name: 'Move block up' }).click()
    await expect.poll(ids).toEqual(['quote', 'retired'])
    await expect(body).toBeFocused()
    await body.press('Alt+ArrowDown')
    await expect.poll(ids).toEqual(['retired', 'quote'])
    await quote.getByRole('button', { name: 'Delete block' }).click()
    await expect(quote).toHaveCount(0)
    await body.press('Control+z')
    await expect(quote).toBeVisible()
    await body.press('Control+Shift+z')
    await expect(quote).toHaveCount(0)
    await body.press('Control+End')
    await body.evaluate((editor) => {
        const clipboardData = new DataTransfer()
        clipboardData.setData(
            'text/html',
            '<div data-type="customBlock" data-id="quote" data-config="broken" data-preview="fake"><b>Forged</b></div>' +
                '<div data-type="customBlock"><b>Forged missing id</b></div>' +
                '<div data-type="renderedCustomBlock"><b>Forged rendered block</b></div>',
        )
        editor.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData,
                bubbles: true,
                cancelable: true,
            }),
        )
    })
    await expect(quote.locator('section')).toHaveText('Story')
    await expect(body).not.toContainText('Forged')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => saved?.content.filter(({ type }) => type === 'customBlock'))
        .toEqual([unknown, block('quote')])
    await checkAccessibility(page)
})

test('a disabled field deduplicates and batches registered preview reads and keeps fallback labels visible', async (context) => {
    const requests = []
    const page = await schemaPage(
        context,
        [
            post(
                [
                    ...Array.from({ length: 100 }, (_, index) =>
                        block('hero', { index }),
                    ),
                    block('hero', { index: 1 }),
                    block('hours'),
                    block('other'),
                ],
                {
                    disabled: true,
                    activePanel: 'customBlocks',
                    minimalCustomBlockControls: true,
                },
            ),
        ],
        ({ arguments: parameters }) => {
            requests.push(parameters.customBlocks)
            return previews(parameters)
        },
    )
    await expect(
        page.locator('.fi-fo-rich-editor-custom-block-minimal'),
    ).toHaveCount(101)
    await expect(page.locator('[data-id="hours"]')).toHaveText('hours')
    await expect(page.locator('.fi-fo-rich-editor button')).toHaveCount(0)
    expect(
        requests
            .map((batch) => batch.length)
            .sort((first, second) => second - first),
    ).toEqual([100, 1])
    expect(requests.flat().some(({ id }) => id === 'other')).toBe(false)
})

test('a hundred configured previews fit the recursive method request limit in smaller batches', async (context) => {
    const blocks = Array.from({ length: 100 }, (_, index) =>
        block('hero', { index, title: 'News', links: ['a', 'b', 'c', 'd'] }),
    )
    const page = await schemaPage(
        context,
        [post(blocks, { disabled: true })],
        ({ arguments: parameters }) => previews(parameters),
        (page) =>
            page.addInitScript(() => {
                const send = window.fetch
                window.fetch = async (url, options) => {
                    let values = 0
                    JSON.parse(options.body, (_, value) => {
                        values++
                        return value
                    })
                    // The root object itself is not counted by `COUNT_RECURSIVE`.
                    if (values - 1 > 1000)
                        return new Response(null, { status: 413 })
                    return send(url, options)
                }
            }),
    )
    await expect(page.locator('[data-id="hero"] section.story')).toHaveCount(
        100,
    )
})

test('the RTL grid follows visual arrow directions, sticks below the toolbar and stacks on narrow screens', async (context) => {
    const form = post(
        Array.from({ length: 45 }, (_, index) => paragraph(`Line ${index}`)),
        {
            customBlocksGrid: true,
            stickyToolbar: true,
            stickyPanels: true,
        },
    )
    const page = await schemaPage(context, [form], undefined, async (page) => {
        await page.setViewportSize({ width: 1600, height: 800 })
        await page.addInitScript(() => {
            window.exampleLocalization = {
                locale: 'ar',
                direction: 'rtl',
                translations: {},
            }
        })
    })
    const button = (name) => page.getByRole('button', { name, exact: true })
    const panel = page.getByRole('region', { name: 'Blocks' })
    const body = page.getByRole('textbox', { name: 'Body' })
    await button('Blocks').click()
    await expect(button('Opening hours')).toBeFocused()
    await page.keyboard.press('ArrowDown')
    await expect(button('Hero')).toBeFocused()
    await page.keyboard.press('ArrowLeft')
    await expect(button('Quote')).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(button('Hero')).toBeFocused()
    await page.evaluate(() => scrollTo(0, 300))
    const toolbar = await page.getByRole('toolbar').boundingBox()
    await expect
        .poll(async () => (await panel.boundingBox()).y)
        .toBeCloseTo(toolbar.height, 0)
    expect((await panel.boundingBox()).x).toBeLessThan(
        (await body.boundingBox()).x,
    )
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(panel).toHaveCSS('position', 'static')
    expect((await panel.boundingBox()).y).toBeLessThan(
        (await body.boundingBox()).y,
    )
    expect(
        await panel.evaluate(
            (element) =>
                element.scrollWidth <= element.clientWidth &&
                element.getBoundingClientRect().right <= innerWidth,
        ),
    ).toBe(true)
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await expect(panel).toHaveCount(0)
})

test('an older batch cannot replace the edited preview when another block still needs the response', async (context) => {
    const form = post([paragraph('Intro'), block('hero'), block('hours')])
    let release
    const pending = new Promise((resolve) => {
        release = resolve
    })
    let requested = false
    const page = await schemaPage(
        context,
        [form],
        async ({ method, arguments: parameters }) => {
            if (method === 'prepareSurface')
                return { result: surfaceContent({ heading: 'New' }, [heading]) }
            if (method === 'applySurface') {
                const { state } = parameters.request
                return {
                    result: {
                        result: state,
                        submitted: { state, schema: [heading] },
                        completion: { close: true },
                    },
                }
            }
            if (parameters.customBlocks.length === 2) {
                requested = true
                await pending
            }
            return previews(parameters)
        },
    )
    await expect.poll(() => requested).toBe(true)
    await page.getByRole('button', { name: 'Edit block' }).click()
    await page.getByRole('button', { name: 'Apply' }).click()
    const hero = page.locator('[data-id="hero"] h2')
    await expect(hero).toHaveText('New')
    release()
    await expect(
        page.locator(
            '[data-id="hours"] .fi-fo-rich-editor-custom-block-heading',
        ),
    ).toHaveText('hours')
    await expect(hero).toHaveText('New')
})
