import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton, repeater, surfaceContent } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const attachments = {
    enabled: true,
    acceptedFileTypes: ['image/png'],
    minSize: null,
    maxSize: 128,
    direct: false,
    chunkSize: null,
    uploadingFileMessage: 'Sending picture…',
    resizableImages: false,
}

const field = {
    type: 'rich-editor',
    key: 'post.body',
    props: {
        name: 'body',
        label: 'Body',
        toolbarButtons: [['attachFiles', 'bold', 'undo', 'redo']],
        floatingToolbars: [],
        linkProtocols: [],
        textColors: {},
        fileAttachments: attachments,
    },
    surfaces: {
        attachFiles: {
            ...modalButton('attachFiles', { label: 'Edit image' }).surfaces
                .modal,
            key: 'attachFiles',
        },
    },
}

const picture = {
    name: 'garden.png',
    mimeType: 'image/png',
    buffer: Buffer.from('png'),
}
const image = (id, attributes = {}) => ({
    type: 'image',
    attrs: { id, alt: '', ...attributes },
})
const paragraph = (...content) => ({ type: 'paragraph', content })
const documentValue = (...content) => ({
    document: JSON.stringify({ type: 'doc', content }),
})

async function render(context, value = null, props = {}, submit) {
    const uploads = []
    const mounts = []
    const submitted = []
    const sources = []
    const lookups = []
    const alt = {
        type: 'text-input',
        key: 'editor.alt',
        props: {
            name: 'alt',
            label: 'Alternative text',
            type: 'text',
            autofocus: true,
        },
    }
    const fields = [alt]
    if (props.fileAttachments?.resizableImages)
        fields.push({
            type: 'text-input',
            key: 'editor.width',
            props: {
                name: 'width',
                label: 'Width (pixels)',
                type: 'integer',
                minValue: 1,
                maxValue: 10000,
                step: 1,
            },
        })
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'post',
                props: { state: { body: value }, submitActionLabel: 'Save' },
                schema: [{ ...field, props: { ...field.props, ...props } }],
            },
        ],
        (request) => {
            if (request.method === 'prepareSurface') {
                mounts.push(request.arguments.mount)
                return {
                    result: surfaceContent(request.arguments.mount, fields),
                }
            }
            if (request.method === 'applySurface') {
                const state = request.arguments.request.state
                return {
                    result: {
                        result: { ...state, alt: state.alt || null },
                        submitted: { state, schema: fields },
                        completion: { close: true },
                    },
                }
            }
            submitted.push(JSON.parse(request.state.body.document).content)
            if (submit) return submit(request.state)
            return { result: null, errors: { body: 'Review' } }
        },
        async (page) => {
            await page.route('http://filament.test/', (route) => {
                const request = route.request()
                if (request.headers()['x-filament-upload'] === 'upload') {
                    uploads.push(route)
                    return
                }
                const { reference } = request.postDataJSON()
                const first = !lookups.includes(reference)
                lookups.push(reference)
                if (reference === 'limited' && first)
                    return route.fulfill({
                        status: 429,
                        headers: { 'Retry-After': '1' },
                        json: {},
                    })
                if (reference === 'missing')
                    return route.fulfill({ status: 404, json: {} })
                const previewUrl =
                    reference === 'unsafe'
                        ? '//other.test/private'
                        : `/preview/${reference}`
                return route.fulfill({
                    json: {
                        reference,
                        mimeType: 'image/png',
                        size: 3,
                        previewUrl,
                    },
                })
            })
            await page.route('**/*', (route) => {
                if (route.request().resourceType() !== 'image')
                    return route.fallback()
                sources.push(route.request().url())
                return route.fulfill({
                    contentType: 'image/svg+xml',
                    body: '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="100"><rect width="200" height="100" fill="green"/></svg>',
                })
            })
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    const button = (name) => page.getByRole('button', { name, exact: true })
    async function next() {
        await expect.poll(() => uploads.length).toBeGreaterThan(0)
        return uploads.shift()
    }
    async function pick(name = 'Attach files') {
        const picker = page.waitForEvent('filechooser')
        await button(name).click()
        await (await picker).setFiles(picture)
        return next()
    }
    async function save() {
        await button('Save').click()
        await expect.poll(() => submitted.length).toBe(1)
        return submitted.shift()
    }
    return {
        page,
        body,
        button,
        next,
        pick,
        save,
        mounts,
        sources,
        uploads,
        lookups,
    }
}

async function accept(route, reference) {
    await route.fulfill({
        status: 201,
        json: { reference, mimeType: 'image/png', size: 3 },
    })
}

async function transfer(body, action, names = ['garden.png']) {
    const handled = await body.evaluate(
        (element, { action, names }) => {
            const data = new DataTransfer()
            for (const name of names)
                data.items.add(
                    new File(['png'], name, {
                        type: name.endsWith('.png')
                            ? 'image/png'
                            : 'text/plain',
                    }),
                )
            const options = { bubbles: true, cancelable: true }
            const rect = element.getBoundingClientRect()
            const event =
                action === 'drop'
                    ? new DragEvent('drop', {
                          ...options,
                          dataTransfer: data,
                          clientX: rect.left + 10,
                          clientY: rect.top + 10,
                      })
                    : new ClipboardEvent('paste', {
                          ...options,
                          clipboardData: data,
                      })
            return !element.dispatchEvent(event)
        },
        { action, names },
    )
    assert.equal(handled, true)
}

test('`attachFiles` tracks edits while uploading, retries at the original caret, and supports undo', async (context) => {
    const { page, body, button, pick, next, save } = await render(context)
    await body.pressSequentially('LeftRight')
    for (let index = 0; index < 5; index++) await body.press('ArrowLeft')
    assert.equal(await page.evaluate(() => getSelection().anchorOffset), 4)
    const first = await pick()
    await expect(
        page.getByRole('status').filter({ hasText: 'garden.png' }),
    ).toContainText('Sending picture…')
    await expect(button('Save')).toBeDisabled()
    await selectText(body, 0)
    await page.keyboard.type('Far ')
    await expect(body).toHaveText('Far LeftRight')
    await first.fulfill({ status: 503, json: {} })
    await button('Retry').click()
    await accept(await next(), 'tmp:picture')
    await expect(body.locator('img[src]')).toHaveAttribute(
        'src',
        '/preview/tmp:picture',
    )
    await expect(body.locator('p')).toHaveText(['Far LeftRight'])
    await button('Undo').click()
    await expect(body).toHaveText('Far LeftRight')
    await button('Redo').click()
    const content = await save()
    assert.deepEqual(content[0].content, [
        { type: 'text', text: 'Far Left' },
        image('tmp:picture'),
        { type: 'text', text: 'Right' },
    ])
})

async function selectText(body, anchor, head = anchor) {
    await body.locator('p').evaluate(
        ({ firstChild }, [start, end]) => {
            const selection = getSelection()
            if (
                selection.anchorNode === firstChild &&
                selection.focusNode === firstChild &&
                selection.anchorOffset === start &&
                selection.focusOffset === end
            )
                return
            return new Promise((resolve) => {
                document.addEventListener('selectionchange', () => resolve(), {
                    once: true,
                })
                selection.setBaseAndExtent(firstChild, start, firstChild, end)
            })
        },
        [anchor, head],
    )
}

test('a late upload never replaces text edited inside the selected word', async (context) => {
    const { body, button, page, next } = await render(context)
    await body.pressSequentially('Word')
    await selectText(body, 0, 4)
    await transfer(body, 'paste')
    const upload = await next()
    await selectText(body, 1)
    await page.keyboard.type('x')
    await expect(body).toHaveText('Wxord')
    await accept(upload, 'tmp:stale')
    await expect(button('Save')).toBeEnabled()
    await expect(body).toHaveText('Wxord')
    await expect(body.locator('img')).toHaveCount(0)
})

test('a late upload replaces only the reverse selection, keeping edits on both edges', async (context) => {
    const { body, page, next } = await render(context)
    await body.pressSequentially('aWordz')
    await selectText(body, 5, 1)
    await transfer(body, 'paste')
    const upload = await next()
    await selectText(body, 5)
    await page.keyboard.type('R')
    await expect(body).toHaveText('aWordRz')
    await selectText(body, 1)
    await page.keyboard.type('L')
    await expect(body).toHaveText('aLWordRz')
    await accept(upload, 'tmp:middle')
    await expect(body.locator('img[src]')).toHaveAttribute(
        'src',
        '/preview/tmp:middle',
    )
    await expect(body.locator('p')).toHaveText('aLRz')
})

test('a delayed refill replaces temporary images before further edits, undo or another save', async (context) => {
    const first = Promise.withResolvers()
    const second = Promise.withResolvers()
    context.after(() => {
        first.resolve()
        second.resolve()
    })
    const { body, button, save } = await render(
        context,
        documentValue(paragraph(image('tmp:garden'))),
        {},
        async (state) => {
            const temporary = state.body.document.includes('tmp:garden')
            await (temporary ? first : second).promise
            const body = {
                document: state.body.document.replace('tmp:garden', 'stored'),
            }
            return {
                result: null,
                submitted: { state: { body }, schema: [field] },
            }
        },
    )
    await body.pressSequentially('Draft')
    assert.deepEqual((await save())[0].content[1], image('tmp:garden'))
    const editable = await body.evaluate((element) => element.isContentEditable)
    const undoDisabled = await button('Undo').isDisabled()
    await body.press('End')
    await body.press('x')
    first.resolve()
    await expect(button('Save')).toBeEnabled()
    const saved = await save()
    assert.deepEqual(saved[0].content[1], image('stored'))
    assert.equal(editable, false)
    assert.equal(undoDisabled, true)
    await expect(body).toHaveText('Draft')
    await expect(body).toBeEditable()
    await expect(button('Undo')).toBeDisabled()
    await body.press('End')
    await body.press('y')
    second.resolve()
    await expect(button('Save')).toBeEnabled()
    await expect(body).toHaveText('Drafty')
    await body.press('Control+z')
    await expect(body).toHaveText('Draft')
    await expect(body.locator('img[src]')).toHaveAttribute(
        'src',
        '/preview/stored',
    )
})

test('code block formatting preserves images anywhere in the affected paragraphs', async (context) => {
    const { body, button, page, save } = await render(
        context,
        documentValue(
            paragraph({ type: 'text', text: 'Garden' }, image('stored')),
            paragraph({ type: 'text', text: 'Example' }),
        ),
        { toolbarButtons: [['codeBlock']] },
    )
    await body.press('Control+Home')
    await body.press('Control+Alt+c')
    await expect(body.locator('img[src]')).toHaveAttribute(
        'src',
        '/preview/stored',
    )
    await expect(button('Code block')).toBeDisabled()
    await page.keyboard.type('``` ')
    await expect(body.locator('p').first()).toHaveText('``` Garden')
    await body.press('Control+a')
    await expect(button('Code block')).toBeDisabled()
    await body.press('Control+Alt+c')
    await expect(body.locator('pre')).toHaveCount(0)
    await body.press('Control+End')
    await button('Code block').click()
    await expect(body.locator('pre')).toHaveText('Example')
    assert.deepEqual((await save())[0].content[1], image('stored'))
})

test('joining a paragraph to code cannot delete an unselected image', async (context) => {
    const { body, save } = await render(
        context,
        documentValue(
            { type: 'codeBlock', content: [{ type: 'text', text: 'Example' }] },
            paragraph({ type: 'text', text: 'Plain' }),
            paragraph({ type: 'text', text: 'Garden' }, image('stored')),
        ),
    )
    await body.press('Control+Home')
    await body.press('End')
    await body.press('Delete')
    await expect(body.locator('pre')).toHaveText('ExamplePlain')
    await body.press('End')
    await body.press('Delete')
    await expect(body.locator('pre')).toHaveText('ExamplePlain')
    await body.press('Control+End')
    await body.press('Home')
    await body.press('Backspace')
    assert.deepEqual((await save())[1].content[1], image('stored'))
})

test('F2 edits a selected image from the keyboard without an upload tool', async (context) => {
    const { page, body, button, lookups } = await render(
        context,
        documentValue(paragraph(image('saved', { alt: 'Garden' }))),
        {
            fileAttachments: {
                ...attachments,
                enabled: false,
                resizableImages: true,
                previews: { saved: '/authorized/garden' },
            },
            toolbarButtons: [],
        },
    )
    await body.press('Control+Home')
    await body.press('ArrowRight')
    await expect(body.locator('[data-resize-handle]')).toHaveCount(4)
    await body.press('F2')
    await expect(
        page.getByRole('textbox', { name: 'Alternative text' }),
    ).toBeFocused()
    await page.keyboard.press('Tab')
    await page.keyboard.type('256')
    await page.keyboard.press('Tab')
    await expect(button('Apply')).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(body.getByRole('img')).toHaveAttribute('width', '256')
    await expect(body.getByRole('img')).toHaveAttribute(
        'src',
        '/authorized/garden',
    )
    assert.deepEqual(lookups, [])
    await expect(body).toBeFocused()
    await expect(button('Replace image')).toHaveCount(0)
})

test('editing alt text, resizing, cancelling and replacing keep one image with only its portable attributes', async (context) => {
    const { page, body, button, mounts, pick, save } = await render(
        context,
        documentValue(paragraph(image('existing', { alt: 'Garden' }))),
        { fileAttachments: { ...attachments, resizableImages: true } },
    )
    const preview = body.getByRole('img')
    await expect(button('Edit image')).toBeDisabled()
    await expect(button('Attach files')).toBeEnabled()
    await preview.click()
    await expect(button('Replace image')).toBeEnabled()
    await button('Edit image').click()
    const alt = page.getByRole('textbox', { name: 'Alternative text' })
    await expect(alt).toHaveValue('Garden')
    assert.deepEqual(mounts, [{ alt: 'Garden', width: null }])
    await alt.fill('Wildflowers')
    await alt.press('Tab')
    const width = page.getByRole('textbox', { name: 'Width (pixels)' })
    await expect(width).toBeFocused()
    await width.pressSequentially('238')
    await width.press('Tab')
    await expect(button('Apply')).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(preview).toHaveAccessibleName('Wildflowers')
    await expect(preview).toHaveCSS('height', '119px')
    await button('Undo').click()
    await expect(preview).toHaveAccessibleName('Garden')
    await expect(preview).not.toHaveAttribute('width')
    await button('Redo').click()
    await button('Edit image').click()
    await expect(width).toHaveValue('238')
    await width.fill('')
    await button('Apply').click()
    await expect(preview).not.toHaveAttribute('width')
    const handle = body.locator('[data-resize-handle="bottom-right"]')
    await handle.hover()
    const bounds = await handle.boundingBox()
    await page.mouse.down()
    await page.mouse.move(bounds.x + bounds.width / 2 - 60, bounds.y + 30)
    await page.mouse.up()
    await expect(preview).toHaveAttribute('width', '140')
    await expect(preview).toHaveCSS('height', '70px')
    await button('Undo').click()
    await expect(preview).not.toHaveAttribute('width')
    await button('Redo').click()
    await preview.click()
    const cancelled = await pick('Replace image')
    await button('Cancel').click()
    await accept(cancelled, 'tmp:cancelled')
    await expect(preview).toHaveAttribute('src', '/preview/existing')
    await accept(await pick('Replace image'), 'tmp:replacement')
    await expect(preview).toHaveAttribute('src', '/preview/tmp:replacement')
    await checkAccessibility(page)
    assert.deepEqual(
        (await save()).flatMap((node) => node.content),
        [image('tmp:replacement', { alt: 'Wildflowers', width: 140 })],
    )
})

test('paste and drop validate files even without a toolbar and ignore a deleted target', async (context) => {
    const { body, button, next, uploads } = await render(context, null, {
        toolbarButtons: [],
    })
    await body.focus()
    await transfer(body, 'paste', ['notes.txt'])
    await button('Dismiss').click()
    assert.equal(uploads.length, 0)
    await transfer(body, 'drop', ['first.png', 'second.png'])
    await accept(await next(), 'tmp:first')
    await expect(button('Save')).toBeDisabled()
    await accept(await next(), 'tmp:second')
    const images = body.locator('img[src]')
    await expect(images).toHaveCount(2)
    await expect(images.first()).toHaveAttribute('src', '/preview/tmp:first')
    await images.first().click()
    await expect(body.locator('[data-resize-handle]')).toHaveCount(0)
    await transfer(body, 'paste')
    const pending = await next()
    await body.press('Delete')
    await accept(pending, 'tmp:stale')
    await expect(button('Save')).toBeEnabled()
    await expect(images).toHaveCount(1)
    await expect(images).toHaveAttribute('src', '/preview/tmp:second')

    // Dropping beside an image must not replace it, even when it's selected.
    await images.click()
    await transfer(images, 'drop')
    await accept(await next(), 'tmp:before')
    await expect(images).toHaveCount(2)
    await expect(images.first()).toHaveAttribute('src', '/preview/tmp:before')
    await expect(images.last()).toHaveAttribute('src', '/preview/tmp:second')
})

test('repeated images share a preview request and retry throttling but not denials', async (context) => {
    const { body, lookups } = await render(
        context,
        documentValue(
            paragraph(image('limited'), image('missing'), image('limited')),
        ),
    )
    await expect(body.locator('img[src="/preview/limited"]')).toHaveCount(2)
    await expect(body.getByText('Image unavailable')).toHaveCount(1)
    assert.deepEqual(
        lookups.sort((first, second) => first.localeCompare(second)),
        ['limited', 'limited', 'missing'],
    )
})

test('a live change rechecks image access once for each distinct reference', async (context) => {
    const schema = [
        {
            type: 'text-input',
            key: 'post.album',
            props: {
                name: 'album',
                label: 'Album',
                type: 'text',
                live: { debounce: 0, onBlur: false },
            },
        },
        field,
    ]
    const body = documentValue(paragraph(image('garden'), image('garden')))
    const lookups = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'post',
                props: { state: { album: 'A', body } },
                schema,
            },
        ],
        () => ({ result: null, schema }),
        async (page) => {
            await page.route('**/preview/garden', (route) =>
                route.fulfill({
                    contentType: 'image/svg+xml',
                    body: '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>',
                }),
            )
            await page.route('http://filament.test/', (route) => {
                const { state, reference } = route.request().postDataJSON()
                lookups.push(state.album)
                if (state.album !== 'A')
                    return route.fulfill({ status: 404, json: {} })
                return route.fulfill({
                    json: {
                        reference,
                        mimeType: 'image/png',
                        size: 3,
                        previewUrl: '/preview/garden',
                    },
                })
            })
        },
    )
    const images = page.locator('img[src="/preview/garden"]')
    await expect(images).toHaveCount(2)
    const album = page.getByRole('textbox', { name: 'Album' })
    await album.fill('B')
    await expect(page.getByText('Image unavailable')).toHaveCount(2)
    await expect(images).toHaveCount(0)
    await album.fill('A')
    await expect(images).toHaveCount(2)
    assert.deepEqual(lookups, ['A', 'B', 'A'])
})

test('only verified preview URLs load and clipboard images cannot carry a source or unbounded size', async (context) => {
    const { body, sources, save } = await render(
        context,
        documentValue(
            { type: 'paragraph' },
            paragraph(image('unsafe', { src: '/raw' }), image('missing')),
        ),
    )
    await expect(body.getByText('Image unavailable')).toHaveCount(2)
    await body.press('Control+Home')
    await body.evaluate((element) => {
        const data = new DataTransfer()
        data.setData(
            'text/html',
            `<img src="/foreign"><img src="/raw" data-id="saved" width="10001" height="300" alt="${'x'.repeat(1001)}">`,
        )
        element.dispatchEvent(
            new ClipboardEvent('paste', {
                bubbles: true,
                cancelable: true,
                clipboardData: data,
            }),
        )
    })
    const preview = body.locator('img[src]')
    await expect(preview).toHaveAttribute('src', '/preview/saved')
    await preview.click()
    const copied = await body.evaluate((element) => {
        const data = new DataTransfer()
        element.dispatchEvent(
            new ClipboardEvent('copy', {
                bubbles: true,
                cancelable: true,
                clipboardData: data,
            }),
        )
        return data.getData('text/html')
    })
    assert.match(copied, /data-id="saved"/)
    assert.doesNotMatch(copied, /src=|height=|width=/)
    assert.deepEqual(sources, ['http://filament.test/preview/saved'])
    const content = await save()
    assert.deepEqual(
        content
            .flatMap((node) => node.content ?? [])
            .filter((node) => node.type === 'image'),
        [
            image('saved', { alt: 'x'.repeat(1000) }),
            image('unsafe'),
            image('missing'),
        ],
    )
})

test('disabled fields and modal editors reject file transfers without disabling ordinary modal edits', async (context) => {
    const sources = []
    const previews = {
        garden: '/preview/garden',
        unsafe: '//other.test/private',
        'tmp:pending': '/preview/temporary',
    }
    const draft = documentValue(
        { type: 'paragraph' },
        paragraph(
            image('garden', { alt: 'Garden', src: '/raw' }),
            image('unsafe'),
            image('tmp:pending'),
            image('constructor'),
        ),
    )
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'post',
                props: { state: { body: null } },
                schema: [
                    { ...field, props: { ...field.props, disabled: true } },
                ],
            },
            modalButton('edit'),
        ],
        () => ({
            result: surfaceContent({ body: draft }, [
                {
                    ...field,
                    key: 'editor.body',
                    props: {
                        ...field.props,
                        fileAttachments: { ...attachments, previews },
                    },
                },
            ]),
        }),
        (page) =>
            page.route('**/*', (route) => {
                const request = route.request()
                if (
                    request.resourceType() !== 'image' &&
                    !request.headers()['x-filament-upload']
                )
                    return route.fallback()
                sources.push(request.url())
                return route.fulfill({
                    contentType: 'image/svg+xml',
                    body: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"/>',
                })
            }),
    )
    const disabled = page.getByRole('textbox', { name: 'Body' })
    await expect(disabled).not.toBeEditable()
    await expect(page.getByRole('toolbar')).toHaveCount(0)
    await transfer(disabled, 'drop')
    await page.getByRole('button', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog')
    const body = dialog.getByRole('textbox')
    await expect(body).toBeFocused()
    await expect(body.getByRole('img', { name: 'Garden' })).toHaveAttribute(
        'src',
        '/preview/garden',
    )
    await expect(body.getByText('Image unavailable')).toHaveCount(3)
    await expect(
        dialog.getByRole('button', { name: 'Attach files' }),
    ).toHaveCount(0)
    await expect(
        dialog.getByRole('button', { name: 'Edit image' }),
    ).toBeDisabled()
    await transfer(body, 'paste')
    await transfer(body, 'drop')
    await dialog.getByRole('button', { name: 'Bold' }).click()
    await page.keyboard.type('Draft')
    await expect(body.locator('strong')).toHaveText('Draft')
    assert.deepEqual(sources, ['http://filament.test/preview/garden'])
})

test('repeater items with nested temporary images cannot be cloned', async (context) => {
    const rows = repeater(['first', 'second'], { root: 'post', name: 'rows' })
    for (const row of rows.schema)
        row.schema = [
            {
                ...field,
                key: `${row.key}.body`,
                props: { ...field.props, name: `rows.${row.props.item}.body` },
            },
        ]
    const state = {
        rows: ['first', 'second'],
        'rows.first.body': documentValue({
            type: 'blockquote',
            content: [paragraph(image('tmp:pending'))],
        }),
        'rows.second.body': documentValue(paragraph(image('stored')), {
            type: 'customBlock',
            attrs: {
                id: 'other',
                config: { nested: image('tmp:not-an-attachment') },
            },
        }),
    }
    const page = await schemaPage(
        context,
        [{ type: 'form', key: 'post', props: { state }, schema: [rows] }],
        undefined,
        (page) =>
            page.route('http://filament.test/', (route) =>
                route.fulfill({ status: 404, json: {} }),
            ),
    )
    const clone = page.getByRole('button', { name: /Clone item/ })
    await expect(clone.first()).toBeDisabled()
    await expect(clone.last()).toBeEnabled()
})
