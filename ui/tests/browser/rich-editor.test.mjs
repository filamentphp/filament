import { test } from 'node:test'
import { expect } from 'playwright/test'

import { modalButton, surfaceContent } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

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
    await body.press('Control+End')
    await body.press('Enter')
    await body.pressSequentially('```js ')
    await page.keyboard.type('example()')
    await body.press('ArrowLeft')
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
    await expect(body.getByRole('link', { name: 'OneTwo' })).toHaveAttribute(
        'href',
        '/both',
    )
    await expect.poll(selection).toBe('OneTwo')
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

test('a dialog focuses its first rich editor and locks it while applying the draft', async (context) => {
    const fields = [
        {
            type: 'rich-editor',
            key: 'editor.body',
            props: {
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
