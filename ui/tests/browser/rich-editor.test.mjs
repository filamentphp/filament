import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton, surfaceContent } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const formatting = {
    toolbarButtons: [
        ['bold', 'italic', 'link'],
        ['codeBlock', 'table'],
    ],
    floatingToolbars: [
        { node: 'table', buttons: ['tableAddRowAfter', 'tableDelete'] },
    ],
    minHeight: '10rem',
    maxHeight: null,
    stickyToolbar: false,
    textColors: {},
}

test('an RTL editor uses translated tool and details labels without changing the field label', async (context) => {
    const form = {
        type: 'form',
        key: 'post',
        props: { state: { body: null } },
        schema: [
            {
                type: 'rich-editor',
                key: 'post.body',
                props: {
                    ...formatting,
                    name: 'body',
                    label: 'Body',
                    toolbarButtons: [['bulletList', 'details']],
                    linkProtocols: [],
                },
            },
        ],
    }
    const page = await schemaPage(context, [
        {
            type: 'embedded',
            key: 'arabic',
            props: {
                url: '/',
                nodes: [form],
                localization: {
                    locale: 'ar',
                    direction: 'rtl',
                    translations: {
                        'filament-forms::components.rich_editor.toolbar.label':
                            'التنسيق',
                        'filament-forms::components.rich_editor.tools.bullet_list':
                            'قائمة نقطية',
                        'filament-forms::components.rich_editor.tools.details':
                            'التفاصيل',
                        'filament-forms::components.rich_editor.details.expand':
                            'عرض التفاصيل',
                        'filament-forms::components.rich_editor.details.collapse':
                            'إخفاء التفاصيل',
                    },
                },
            },
        },
    ])
    const toolbar = page.getByRole('toolbar', { name: 'التنسيق' })
    await expect(
        toolbar.getByRole('button', { name: 'قائمة نقطية' }),
    ).toBeVisible()
    await toolbar.getByRole('button', { name: 'التفاصيل' }).click()
    const body = page.getByRole('textbox', { name: 'Body' })
    await body.getByRole('button', { name: 'عرض التفاصيل' }).click()
    await expect(
        body.getByRole('button', { name: 'إخفاء التفاصيل' }),
    ).toHaveAttribute('aria-expanded', 'true')
})

test('the rich editor preserves selections across link actions and submits the formatted document', async (context) => {
    const url = {
        type: 'text-input',
        key: 'editor.url',
        props: { name: 'url', label: 'URL', type: 'text' },
    }
    const field = {
        type: 'rich-editor',
        key: 'post.body',
        props: {
            ...formatting,
            name: 'body',
            label: 'Body',
            helperText: 'Public',
            placeholder: 'Write a post…',
            disabled: false,
            required: true,
            linkProtocols: ['https'],
        },
        surfaces: {
            link: {
                ...modalButton('link', { label: 'Link' }).surfaces.modal,
                key: 'link',
            },
        },
    }
    let submitted
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'post',
                props: { state: { body: null }, submitActionLabel: 'Save' },
                schema: [
                    field,
                    {
                        ...field,
                        key: 'post.review',
                        props: {
                            ...field.props,
                            name: 'review',
                            label: 'Review',
                            disabled: true,
                        },
                    },
                ],
            },
        ],
        (request) => {
            if (request.method === 'prepareSurface')
                return {
                    state: {
                        body: {
                            document: JSON.stringify(
                                JSON.parse(request.state.body.document),
                                (key, value) =>
                                    key === 'language' ? undefined : value,
                            ),
                        },
                    },
                    result: surfaceContent(request.arguments.mount, [url]),
                }
            if (request.method === 'applySurface') {
                const state = request.arguments.request.state
                return {
                    result: {
                        result: state,
                        submitted: { state, schema: [url] },
                        completion: { close: true },
                    },
                }
            }
            submitted = JSON.parse(request.state.body.document)
            return {
                result: null,
                submitted: { state: request.state, schema: [field] },
            }
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    const link = page.getByRole('button', { name: 'Link', exact: true })
    const selection = () => page.evaluate(() => getSelection().toString())
    await expect(body).toHaveAccessibleDescription('Public')
    await expect
        .poll(() =>
            body.evaluate(
                (element) =>
                    getComputedStyle(element.parentElement, '::before').content,
            ),
        )
        .toContain('Write a post…')
    await expect(
        page.getByRole('textbox', { name: 'Review' }),
    ).not.toBeEditable()
    await page.keyboard.press('Tab')
    await expect(page.getByRole('button', { name: 'Bold' })).toBeFocused()
    await page.keyboard.press('Tab')
    await expect(body).toBeFocused()
    await body.pressSequentially('See schedule')
    await body.press('Control+Shift+ArrowLeft')
    await body.press('Control+b')
    await expect(body.locator('strong')).toHaveText('schedule')
    await body.press('Alt+F10')
    await expect(page.getByRole('button', { name: 'Bold' })).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(page.getByRole('button', { name: 'Italic' })).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await expect.poll(selection).toBe('schedule')
    await link.click()
    await page.getByRole('textbox', { name: 'URL' }).fill('/hours')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(link).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await expect(body.getByRole('link', { name: 'schedule' })).toHaveAttribute(
        'href',
        '/hours',
    )
    await expect.poll(selection).toBe('schedule')
    await link.click()
    await expect(page.getByRole('textbox', { name: 'URL' })).toHaveValue(
        '/hours',
    )
    await page.keyboard.press('Escape')
    await expect(link).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await expect.poll(selection).toBe('schedule')
    await page.getByRole('button', { name: 'Save' }).click()
    await expect
        .poll(() => submitted)
        .toMatchObject({
            type: 'doc',
            content: [
                {
                    type: 'paragraph',
                    content: [
                        { text: 'See ' },
                        {
                            text: 'schedule',
                            marks: [
                                { type: 'link', attrs: { href: '/hours' } },
                                { type: 'bold' },
                            ],
                        },
                    ],
                },
            ],
        })
    await checkAccessibility(page)
    await body.click()
    await body.press('Control+a')
    await body.press('Backspace')
    await page.getByRole('button', { name: 'Bold' }).click()
    await expect(page.getByRole('button', { name: 'Bold' })).toHaveAttribute(
        'aria-pressed',
        'true',
    )
    await link.click()
    await page.getByRole('textbox', { name: 'URL' }).fill('/today')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(link).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await page.keyboard.type('Today')
    await expect(body.getByRole('link', { name: 'Today' })).toHaveAttribute(
        'href',
        '/today',
    )
    await expect(
        body.getByRole('link', { name: 'Today' }).locator('strong'),
    ).toHaveText('Today')
    await expect(body).toHaveText('Today')

    await body.press('Control+a')
    await body.evaluate((element) => {
        const clipboardData = new DataTransfer()
        clipboardData.setData(
            'text/html',
            '<p><a href="/one">One</a><a href="/two" title="Old title" class="copied">Two</a></p>',
        )
        element.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData,
                bubbles: true,
                cancelable: true,
            }),
        )
    })
    const second = body.getByRole('link', { name: 'Two' })
    await expect(second).toHaveAttribute('href', '/two')
    await expect(second).not.toHaveAttribute('title')
    await expect(second).not.toHaveClass(/copied/)
    await second.evaluate((element) =>
        getSelection().collapse(element.firstChild, 0),
    )
    await link.click()
    const address = page.getByRole('textbox', { name: 'URL' })
    await expect(address).toHaveValue('/two')
    await address.clear()
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(second).toHaveCount(0)
    await expect(body.getByRole('link', { name: 'One' })).toHaveAttribute(
        'href',
        '/one',
    )
    await expect(body).toHaveText('OneTwo')
    await expect(link).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await body.press('Control+End')
    await body.press('Enter')
    await body.pressSequentially('```js ')
    await page.keyboard.type('example()')
    // A synthetic paste can run before the browser delivers the new caret to the editor.
    await body.locator('pre code').evaluate(({ firstChild }) => {
        return new Promise((resolve) => {
            document.addEventListener('selectionchange', () => resolve(), {
                once: true,
            })
            getSelection().collapse(firstChild, 8)
        })
    })
    await body.evaluate((element) => {
        const clipboardData = new DataTransfer()
        clipboardData.setData('text/plain', '\ud83d')
        element.dispatchEvent(
            new ClipboardEvent('paste', {
                clipboardData,
                bubbles: true,
                cancelable: true,
            }),
        )
    })
    await page.keyboard.type('!')
    await expect(body.locator('pre')).toHaveText('example(�!)')
    await body
        .locator('p')
        .first()
        .evaluate((paragraph) => getSelection().selectAllChildren(paragraph))
    await expect.poll(selection).toBe('OneTwo')
    await link.click()
    await address.fill('/both')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(link).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body.getByRole('link', { name: 'OneTwo' })).toHaveAttribute(
        'href',
        '/both',
    )
    await expect.poll(selection).toBe('OneTwo')
})

test('formatting menus and contextual toolbars work from the keyboard', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'post',
            props: { state: { body: null }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'rich-editor',
                    key: 'post.body',
                    props: {
                        ...formatting,
                        name: 'body',
                        label: 'Body',
                        linkProtocols: ['https'],
                        toolbarButtons: [
                            [
                                {
                                    label: 'Style',
                                    buttons: ['paragraph', 'h2'],
                                    textualButtons: true,
                                },
                                'table',
                            ],
                        ],
                        floatingToolbars: [
                            ...formatting.floatingToolbars,
                            {
                                node: 'paragraph',
                                buttons: ['highlight', 'italic'],
                            },
                        ],
                    },
                },
            ],
        },
    ])
    const body = page.getByRole('textbox', { name: 'Body' })
    const button = (name) => page.getByRole('button', { name, exact: true })
    await body.pressSequentially('Opening hours')
    await body.press('Shift+Home')
    await body.press('Alt+F10')
    await expect(button('Highlight')).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(body.locator('mark')).toHaveText('Opening hours')
    await expect(body).toBeFocused()
    await body.press('Tab')
    await expect(button('Save')).toBeFocused()
    await expect(button('Highlight')).toHaveCount(0)
    await page.keyboard.press('Shift+Tab')
    await expect(body).toBeFocused()
    await body.press('End')
    await body.press('Alt+F10')
    await expect(button('Style')).toBeFocused()
    await page.keyboard.press('Enter')
    await page.keyboard.press('End')
    await page.keyboard.press('Enter')
    await expect(body.getByRole('heading', { level: 2 })).toHaveText(
        'Opening hours',
    )
    await expect(body).toBeFocused()
    await body.press('Enter')
    await button('Insert table').click()
    await expect(body.getByRole('row')).toHaveCount(2)
    await body.press('Alt+F10')
    await expect(button('Add row after')).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(body.getByRole('row')).toHaveCount(3)
    await expect(body).toBeFocused()
    await body.press('Alt+F10')
    await page.keyboard.press('Alt+F10')
    await expect(
        page
            .getByRole('toolbar', { name: 'Formatting', exact: true })
            .locator(':focus'),
    ).toHaveCount(1)
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
})

test('registered tools use extension shortcuts and apply dialog results to the selection', async (context) => {
    const author = {
        type: 'text-input',
        key: 'editor.author',
        props: { name: 'author', label: 'Author', type: 'text' },
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'post',
                props: { state: { body: null } },
                schema: [
                    {
                        type: 'rich-editor',
                        key: 'post.body',
                        props: {
                            ...formatting,
                            name: 'body',
                            label: 'Body',
                            linkProtocols: ['https'],
                            toolbarButtons: [
                                [
                                    {
                                        label: 'Insert',
                                        buttons: ['bold', 'italic'],
                                    },
                                    {
                                        label: 'Insert',
                                        buttons: ['keyboard', 'citation'],
                                    },
                                ],
                            ],
                            extensions: ['keyboard'],
                            tools: [
                                {
                                    name: 'keyboard',
                                    label: 'Keyboard',
                                    toggle: true,
                                    extraAttributes: {
                                        'data-shortcut': 'Ctrl+Shift+K',
                                    },
                                },
                                {
                                    name: 'citation',
                                    label: 'Citation',
                                    action: 'source',
                                },
                            ],
                        },
                        surfaces: {
                            source: {
                                ...modalButton('source', { label: 'Source' })
                                    .surfaces.modal,
                                key: 'source',
                            },
                        },
                    },
                ],
            },
        ],
        (request) => {
            if (request.method === 'prepareSurface')
                return {
                    result: surfaceContent(request.arguments.mount, [author]),
                }
            const state = request.arguments.request.state
            return {
                result: {
                    result: { author: state.author.trim() },
                    submitted: { state, schema: [author] },
                    completion: { close: state.author === 'Kim' },
                },
            }
        },
    )
    const body = page.getByRole('textbox', { name: 'Body' })
    await body.pressSequentially('Press Control')
    await body.press('Control+Shift+ArrowLeft')
    await body.press('Control+Shift+k')
    await expect(body.locator('kbd')).toHaveText('Control')
    const trigger = page
        .getByRole('button', { name: 'Insert', exact: true })
        .last()
    await trigger.press('Enter')
    const keyboard = page.getByRole('menuitemcheckbox', { name: 'Keyboard' })
    await expect(keyboard).toBeChecked()
    await expect(keyboard).toHaveAttribute('data-shortcut', 'Ctrl+Shift+K')
    await keyboard.click()
    await expect(body.locator('kbd')).toHaveCount(0)
    await expect(body).toBeFocused()
    await trigger.press('Enter')
    await expect(keyboard).toHaveAttribute('data-highlighted', '')
    await page.keyboard.press('ArrowRight')
    await page.keyboard.press('Enter')
    const input = page.getByRole('textbox', { name: 'Author' })
    await expect(input).toHaveValue('Control')
    await input.fill('  <Lee>  ')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(body).toHaveText('Press (<Lee>)')
    await input.fill('Kim')
    await page.getByRole('button', { name: 'Apply' }).click()
    await expect(trigger).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(body).toBeFocused()
    await page.keyboard.type('.')
    await expect(body).toHaveText('Press (<Lee>)(Kim).')
})

test('editors sharing a draft keep the text when a mark is unavailable', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'post',
            props: {
                state: {
                    body: {
                        document: JSON.stringify({
                            type: 'doc',
                            content: [
                                {
                                    type: 'paragraph',
                                    content: [
                                        {
                                            type: 'text',
                                            text: 'Control',
                                            marks: [{ type: 'keyboard' }],
                                        },
                                    ],
                                },
                            ],
                        }),
                    },
                },
            },
            schema: ['Full', 'Simple'].map((label) => ({
                type: 'rich-editor',
                key: `post.${label}`,
                props: {
                    ...formatting,
                    label,
                    name: 'body',
                    linkProtocols: ['https'],
                    extensions: label === 'Full' ? ['keyboard'] : [],
                },
            })),
        },
    ])
    const full = page.getByRole('textbox', { name: 'Full' })
    const simple = page.getByRole('textbox', { name: 'Simple' })
    await expect(simple).toHaveText('Control')
    await full.press('End')
    await page.keyboard.type(' key')
    await expect(full.locator('kbd')).toHaveText('Control key')
    await expect(simple).toHaveText('Control key')
    await simple.press('End')
    await page.keyboard.type('.')
    await expect(full).toHaveText('Control key.')
})

test('a live change updates colors and removes unavailable dropdown tools without losing edits', async (context) => {
    const palette = {
        type: 'text-input',
        key: 'post.brand',
        props: {
            name: 'brand',
            type: 'text',
            label: 'Brand',
            live: { debounce: 0, onBlur: false },
        },
    }
    const field = (color, tools = []) => ({
        type: 'rich-editor',
        key: 'post.body',
        props: {
            ...formatting,
            name: 'body',
            label: 'Body',
            linkProtocols: ['https'],
            textColors: { brand: { color, darkColor: '#abcdef' } },
            tools,
            toolbarButtons: [
                [{ label: 'Insert', buttons: ['bold', 'citation'] }],
            ],
            floatingToolbars: [
                {
                    node: 'paragraph',
                    buttons: [{ label: 'Source', buttons: ['citation'] }],
                },
            ],
        },
    })
    const body = {
        document: JSON.stringify({
            type: 'doc',
            content: [
                {
                    type: 'paragraph',
                    content: [
                        {
                            type: 'text',
                            text: 'Studio',
                            marks: [
                                {
                                    type: 'textColor',
                                    attrs: { 'data-color': 'brand' },
                                },
                            ],
                        },
                    ],
                },
            ],
        }),
    }
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'post',
                props: { state: { body, brand: '' } },
                schema: [
                    palette,
                    field('#123456', [{ name: 'citation', label: 'Citation' }]),
                ],
            },
        ],
        () => ({ result: null, schema: [palette, field('#0369a1')] }),
    )
    const editor = page.getByRole('textbox', { name: 'Body' })
    const title = editor.locator('span.color')
    await expect(title).toHaveCSS('color', 'rgb(18, 52, 86)')
    await editor.press('Control+a')
    await expect(page.getByRole('button', { name: 'Source' })).toBeVisible()
    await editor.press('End')
    await page.keyboard.type(' hours')
    await page.getByRole('textbox', { name: 'Brand' }).fill('Ocean')
    await expect(title).toHaveCSS('color', 'rgb(3, 105, 161)')
    await editor.press('Control+z')
    await expect(editor).toHaveText('Studio')
    await editor.press('Control+a')
    await editor.press('Alt+F10')
    await expect(
        page.getByRole('button', { name: 'Insert', exact: true }),
    ).toBeFocused()
    await expect(page.getByRole('button', { name: 'Source' })).toHaveCount(0)
    await page.keyboard.press('Enter')
    await expect(
        page.getByRole('menuitemcheckbox', { name: 'Bold' }),
    ).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Citation' })).toHaveCount(
        0,
    )
    await page.evaluate(() => document.documentElement.classList.add('dark'))
    await expect(title).toHaveCSS('color', 'rgb(171, 205, 239)')
})

test('automatic links respect the allowed protocols when pasting URLs', async (context) => {
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'post',
            props: { state: { body: null } },
            schema: [
                {
                    type: 'rich-editor',
                    key: 'post.body',
                    props: {
                        ...formatting,
                        name: 'body',
                        label: 'Body',
                        linkProtocols: ['https'],
                    },
                },
            ],
        },
    ])
    const body = page.getByRole('textbox', { name: 'Body' })
    const paste = (text) =>
        body.evaluate((element, text) => {
            const clipboardData = new DataTransfer()
            clipboardData.setData('text/plain', text)
            element.dispatchEvent(
                new ClipboardEvent('paste', {
                    clipboardData,
                    bubbles: true,
                    cancelable: true,
                }),
            )
        }, text)
    await body.pressSequentially('Schedule')
    await body.press('Control+a')
    await paste('http://example.com')
    await expect(body.locator('a')).toHaveCount(0)
    await body.press('Control+End')
    await body.press('Enter')
    await paste('example.com team@example.com https://example.com')
    await expect(body.locator('a')).toHaveCount(1)
    await expect(body.locator('a')).toHaveAttribute(
        'href',
        'https://example.com',
    )
})

test('the sticky toolbar stays below the slide-over heading while scrolling', async (context) => {
    const edit = modalButton('edit')
    edit.surfaces.modal.props.slideOver = true
    const document = JSON.stringify({
        type: 'doc',
        content: Array.from({ length: 60 }, (_, index) => ({
            type: 'paragraph',
            content: [{ type: 'text', text: `Paragraph ${index}` }],
        })),
    })
    const page = await schemaPage(context, [edit], () => ({
        result: surfaceContent({ body: { document } }, [
            {
                type: 'rich-editor',
                key: 'editor.body',
                props: {
                    ...formatting,
                    stickyToolbar: true,
                    name: 'body',
                    label: 'Body',
                    linkProtocols: ['https'],
                },
            },
        ]),
    }))
    await page.getByRole('button', { name: 'Edit' }).click()
    const dialog = page.getByRole('dialog')
    const bold = dialog.getByRole('button', { name: 'Bold' })
    await expect(dialog.getByRole('textbox')).toBeFocused()
    await dialog.evaluate((element) => (element.scrollTop = 600))
    await expect
        .poll(() =>
            bold.evaluate((button) => {
                const { x, y, width, height } = button.getBoundingClientRect()
                return button.contains(
                    document.elementFromPoint(x + width / 2, y + height / 2),
                )
            }),
        )
        .toBe(true)
    await expect(dialog).toHaveJSProperty('scrollTop', 600)
})

test('a dialog focuses its first rich editor and locks it while applying the draft', async (context) => {
    const fields = [
        {
            type: 'rich-editor',
            key: 'editor.body',
            props: {
                ...formatting,
                name: 'body',
                label: 'Body',
                disabled: false,
                linkProtocols: ['https'],
            },
        },
        {
            type: 'text-input',
            key: 'editor.title',
            props: { name: 'title', label: 'Title', type: 'text' },
        },
    ]
    const page = await schemaPage(context, [modalButton('edit')], () => ({
        result: surfaceContent({ body: null, title: '' }, fields),
    }))
    await page.getByRole('button', { name: 'Edit' }).click()
    const body = page.getByRole('textbox', { name: 'Body' })
    await expect(body).toBeFocused()
    await page.keyboard.type('Draft')
    const pending = Promise.withResolvers()
    await page.route('http://filament.test/', (route) => pending.resolve(route))
    await page.getByRole('button', { name: 'Apply' }).click()
    const route = await pending.promise
    await expect(body).not.toBeEditable()
    await route.fulfill({
        json: { result: { result: null, errors: { title: 'Enter a title.' } } },
    })
    await expect(body).toBeEditable()
    await expect(body).toHaveText('Draft')
})
