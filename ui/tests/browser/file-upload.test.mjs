import assert from 'node:assert/strict'
import { readFile as readDownload } from 'node:fs/promises'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import fixture from '../../../conformance/cases/uploads/field.json' with { type: 'json' }
import { modalButton, surfaceContent } from './fixtures/repeater.mjs'
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const [cover, photos] =
    fixture.steps[0].response.json.props.page.schema[0].schema

async function render(
    context,
    { expressions, ...settings } = {},
    value = null,
) {
    const requests = []
    const submissions = []
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'files',
                props: {
                    state: { title: 'Draft', cover: value },
                    submitActionLabel: 'Save',
                },
                schema: [
                    {
                        type: 'text-input',
                        key: 'files.title',
                        props: {
                            name: 'title',
                            label: 'Title',
                            type: 'text',
                            live: null,
                        },
                    },
                    {
                        ...cover,
                        expressions,
                        props: {
                            ...cover.props,
                            maxSize: 100,
                            acceptedFileTypes: ['text/plain'],
                            ...settings,
                        },
                        hiddenWhen: {
                            eq: [{ state: 'title' }, { value: 'Private' }],
                        },
                    },
                ],
            },
        ],
        (request) => {
            submissions.push(request.state)
            return {
                result: null,
                errors: { cover: 'Please review your attachment.' },
            }
        },
        (page) =>
            page.route('http://filament.test/', (route) => {
                requests.push(route)
            }),
    )

    async function next() {
        await expect.poll(() => requests.length).toBeGreaterThan(0)
        return requests.shift()
    }

    const pick = async (...files) => {
        const chooser = page.waitForEvent('filechooser')
        await page.getByRole('button', { name: /Cover|Choose|Replace/ }).click()
        await (await chooser).setFiles(files)
    }
    const save = page.getByRole('button', { name: 'Save' })
    const submit = async () => {
        await save.click()
        await expect.poll(() => submissions.length).toBe(1)
        return submissions.shift()
    }
    return { page, requests, next, pick, save, submit }
}

function text(name) {
    return { name, mimeType: 'text/plain', buffer: Buffer.from(name) }
}

async function readFile(route) {
    const request = route.request()
    assert.equal(request.headers()['x-filament-upload'], 'upload')
    const data = await new Response(request.postDataBuffer(), {
        headers: request.headers(),
    }).formData()
    return data.get('file')
}

async function accept(route, reference) {
    const file = await readFile(route)
    await route.fulfill({
        status: 201,
        json: { reference, mimeType: file.type, size: file.size },
    })
    return file
}

test('a modal `FileUpload` sends only the file to its explicit page action and commits locally', async (context) => {
    const action = modalButton('actions.import', { label: 'Import' })
    const state = {
        file: { reference: 'tmp:old', name: 'old.csv' },
        cover: null,
        'columnMap.name': 'Product',
    }
    action.surfaces.modal.content = surfaceContent(state, [
        {
            ...cover,
            key: 'editor.file',
            props: {
                ...cover.props,
                name: 'file',
                label: 'CSV file',
                acceptedFileTypes: ['text/csv'],
                withFileNames: true,
                uploadTarget: action.key,
            },
        },
        { ...cover, key: 'editor.cover' },
    ])
    const requests = []
    const uploads = []
    const page = await schemaPage(
        context,
        [action],
        (request) => {
            requests.push(request)
            return {
                result: {
                    result: null,
                    submitted: {
                        state: request.arguments.request.state,
                        schema: [],
                    },
                    completion: { close: true },
                },
            }
        },
        (page) =>
            page.route('http://filament.test/', (route) => {
                uploads.push(route)
            }),
    )
    await page.getByRole('button', { name: 'Import' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('button', { name: /Cover/ })).toBeDisabled()
    await expect.poll(() => uploads.length).toBe(1)
    assert.deepEqual(uploads[0].request().postDataJSON(), {
        component: action.key,
        reference: 'tmp:old',
    })
    await uploads[0].fulfill({
        json: { reference: 'tmp:old', size: 8, mimeType: 'text/csv' },
    })

    const chooser = page.waitForEvent('filechooser')
    await dialog.getByRole('button', { name: /CSV file/ }).click()
    await (
        await chooser
    ).setFiles({
        name: 'products.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from('Product\r\nChair'),
    })
    await expect.poll(() => uploads.length).toBe(2)
    const request = uploads[1].request()
    const data = await new Response(request.postDataBuffer(), {
        headers: request.headers(),
    }).formData()
    assert.equal(data.get('component'), action.key)
    assert.equal(data.has('form'), false)
    assert.equal(data.has('state'), false)
    await dialog.locator('form').evaluate((form) => form.requestSubmit())
    const progress = dialog.getByRole('progressbar', { name: 'products.csv' })
    await expect(progress).toBeVisible()
    assert.equal(requests.length, 0)
    await accept(uploads[1], 'tmp:products')
    await expect(progress).toHaveCount(0)
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(dialog).toHaveCount(0)
    assert.equal(requests.length, 1)
    assert.equal(requests[0].method, 'applySurface')
    assert.deepEqual(requests[0].arguments.request.state, {
        ...state,
        file: { reference: 'tmp:products', name: 'products.csv' },
    })
})

test('`exampleCsv` downloads the exact server text with a localized label and file name', async (context) => {
    const exampleCsv = '\uFEFFProduct,Price\r\n"Table, oak",125\r\n'
    const action = modalButton('actions.import', { label: 'Import' })
    action.surfaces.modal.content = surfaceContent({ cover: null }, [
        {
            ...cover,
            key: 'editor.cover',
            props: { ...cover.props, uploadTarget: action.key, exampleCsv },
        },
    ])
    const page = await schemaPage(context, [action], undefined, (page) =>
        page.addInitScript(() => {
            window.exampleLocalization = {
                locale: 'ar',
                direction: 'rtl',
                translations: {
                    'filament-actions::import.modal.actions.download_example.label':
                        'تنزيل نموذج CSV',
                    'filament-actions::import.example_csv.file_name':
                        'نموذج.csv',
                },
            }
        }),
    )
    await page.getByRole('button', { name: 'Import' }).click()
    const link = page.getByRole('link', { name: 'تنزيل نموذج CSV' })
    await expect(link).toHaveAttribute('href', /^blob:/)
    const url = await link.getAttribute('href')
    const download = page.waitForEvent('download', { timeout: 5000 })
    await link.press('Enter')
    const file = await download
    assert.equal(file.suggestedFilename(), 'نموذج.csv')
    assert.equal(await readDownload(await file.path(), 'utf8'), exampleCsv)
    await checkAccessibility(page)

    await page.getByRole('button', { name: 'Cancel' }).click()
    await expect(link).toHaveCount(0)
    await expect
        .poll(() =>
            page.evaluate(
                (url) =>
                    fetch(url).then(
                        () => true,
                        () => false,
                    ),
                url,
            ),
        )
        .toBe(false)
})

test('`FileUpload` retains the authorized file and other edits on denial, cancellation and retry', async (context) => {
    const { page, pick, next, save, submit } = await render(
        context,
        { openable: true, downloadable: true },
        'existing',
    )
    const lookup = await next()
    assert.equal(lookup.request().headers()['x-filament-upload'], 'metadata')
    assert.deepEqual(lookup.request().postDataJSON(), {
        component: 'files.cover',
        form: 'files',
        state: { title: 'Draft', cover: 'existing' },
        reference: 'existing',
    })
    await lookup.fulfill({ status: 404, json: {} })
    await expect(page.getByRole('listitem').getByRole('alert')).toBeVisible()
    await expect(page.getByRole('link')).toHaveCount(0)
    await page.getByRole('button', { name: 'Retry' }).click()
    await (
        await next()
    ).fulfill({ status: 429, headers: { 'Retry-After': '17' }, json: {} })
    await expect(page.getByRole('listitem').getByRole('alert')).toContainText(
        '17',
    )
    await page.getByRole('button', { name: 'Retry' }).click()
    await (
        await next()
    ).fulfill({
        json: {
            reference: 'existing',
            mimeType: 'text/plain',
            size: 16,
            previewUrl: '/view',
            downloadUrl: '/download',
        },
    })
    await expect(page.getByRole('link', { name: 'Open' })).toHaveAttribute(
        'href',
        '/view',
    )
    await expect(page.getByRole('link', { name: 'Download' })).toHaveAttribute(
        'href',
        '/download',
    )
    await pick(text('proposal.txt'))
    const denied = await next()
    await expect(save).toBeDisabled()
    await page.getByLabel('Title').fill('Updated')
    await page.getByLabel('Title').press('Enter')
    await denied.fulfill({ status: 403, json: {} })
    await expect(page.getByRole('listitem').getByRole('alert')).toBeVisible()
    await checkAccessibility(page)
    await page.getByRole('button', { name: 'Retry' }).click()
    const retry = await next()
    assert.equal(await (await readFile(retry)).text(), 'proposal.txt')
    await page.getByRole('button', { name: 'Cancel' }).click()
    await accept(retry, 'tmp:cancelled')
    assert.deepEqual(await submit(), { title: 'Updated', cover: 'existing' })
    await expect(
        page.getByRole('button', { name: /Cover|Replace/ }),
    ).toHaveAttribute('aria-invalid', 'true')
    await pick(text('final.txt'))
    await accept(await next(), 'tmp:final')
    await expect(page.getByRole('link')).toHaveCount(0)
    assert.deepEqual(await submit(), { title: 'Updated', cover: 'tmp:final' })
})

test('browser expressions switch the picker and transfer messages', async (context) => {
    const message = (custom, fallback) => ({
        if: [
            { eq: [{ state: 'title' }, { value: 'Draft' }] },
            { value: custom },
            { value: fallback },
        ],
    })
    const { page, pick, next } = await render(context, {
        expressions: {
            placeholder: message('Choose draft', 'Choose file'),
            uploadingMessage: message('Sending draft', 'Uploading file...'),
            uploadFailedMessage: message('Draft unavailable', 'Upload failed.'),
        },
    })
    const title = page.getByLabel('Title')
    const picker = page.getByRole('button', { name: /Cover|Choose/ })
    await expect(picker).toHaveText('Choose draft')
    await title.fill('Final')
    await expect(picker).toHaveText('Choose file')
    await pick(text('draft.txt'))
    const transfer = await next()
    const item = page.getByRole('listitem')
    await expect(item.getByRole('status')).toContainText('Uploading')
    await title.fill('Draft')
    await expect(item.getByRole('status')).toContainText('Sending draft')
    await transfer.fulfill({ status: 503, json: {} })
    await expect(item.getByRole('alert')).toHaveText('Draft unavailable')
    await title.fill('Final')
    await expect(item.getByRole('alert')).toHaveText('Upload failed.')
    for (const response of [
        { status: 419 },
        { status: 403, headers: { 'X-CSRF-Error': 'token-mismatch' } },
    ]) {
        await item.getByRole('button', { name: 'Retry' }).click()
        await (await next()).fulfill({ ...response, json: {} })
        await expect(item.getByRole('alert')).toHaveText(
            'Upload failed. Your session expired. Refresh the page and try again.',
        )
    }
    await item.getByRole('button', { name: 'Retry' }).click()
    await (await next()).fulfill({ status: 403, json: {} })
    await expect(item.getByRole('alert')).toHaveText('Upload failed.')
})

test('disabling the picker preserves a committed file’s pending live update', async (context) => {
    const { page, next, pick } = await render(context, {
        live: { debounce: 10000 },
        expressions: {
            disabled: { eq: [{ state: 'title' }, { value: 'Locked' }] },
        },
    })
    await page.clock.install()
    await pick(text('report'))
    await accept(await next(), 'tmp:report')
    await page.getByRole('button', { name: /Remove/ }).waitFor()
    await page.getByLabel('Title').fill('Locked')
    await expect(page.locator('input[name=cover]')).toBeDisabled()
    const live = page.waitForRequest(
        (request) =>
            request.method() === 'POST' &&
            !request.headers()['x-filament-upload'],
    )
    await page.clock.fastForward(11000)
    const request = (await live).postDataJSON()
    assert.equal(request.method, 'afterStateUpdated')
    assert.ok(request.updated.includes('cover'))
    assert.equal(request.state.cover, 'tmp:report')
})

test('cross-origin downloads and expired links leave drafts open', async (context) => {
    const { page, next, submit } = await render(
        context,
        { downloadable: true },
        'report',
    )
    const downloadUrl = 'https://storage.test/report'
    const metadata = {
        reference: 'report',
        mimeType: 'text/plain',
        size: 6,
        downloadUrl,
    }
    await (
        await next()
    ).fulfill({ json: { ...metadata, downloadUrl: '/stale' } })
    await page.getByLabel('Title').fill('Unsaved')
    const link = page.getByRole('link', { name: 'Download' })
    await page.context().route(downloadUrl, (route) =>
        route.fulfill({
            headers: {
                'Content-Disposition': 'attachment; filename="report.txt"',
            },
            body: 'report',
        }),
    )
    const download = page.waitForEvent('download', { timeout: 5000 })
    await link.click()
    await (await next()).fulfill({ json: metadata })
    assert.equal((await download).suggestedFilename(), 'report.txt')
    await page
        .context()
        .route(downloadUrl, (route) =>
            route.fulfill({ status: 403, body: 'Expired' }),
        )
    const opened = page.waitForEvent('popup', { timeout: 5000 })
    await link.click()
    await (await next()).fulfill({ json: metadata })
    const popup = await opened
    await expect(popup.locator('body')).toContainText('Expired')
    await popup.close()
    assert.deepEqual(await submit(), { title: 'Unsaved', cover: 'report' })
})

test('opening a new document renews the link and respects withdrawal without repeating the transfer', async (context) => {
    const { page, pick, next, submit } = await render(context, {
        openable: true,
    })
    await pick(text('report'))
    const metadata = {
        reference: 'tmp:report',
        size: 6,
        mimeType: 'text/plain',
        previewUrl: '/preview',
    }
    await (
        await next()
    ).fulfill({ status: 201, json: { ...metadata, openUrl: '/first' } })
    const link = page.getByRole('link', { name: 'Open' })
    await expect(link).toHaveAttribute('href', '/first')
    await page
        .context()
        .route('**/second', (route) => route.fulfill({ body: 'report' }))
    const opened = page.waitForEvent('popup')
    await link.click({ button: 'middle' })
    const lookup = await next()
    assert.deepEqual(lookup.request().postDataJSON(), {
        component: 'files.cover',
        form: 'files',
        state: { title: 'Draft', cover: 'tmp:report' },
        reference: 'tmp:report',
    })
    await lookup.fulfill({ json: { ...metadata, openUrl: '/second' } })
    const popup = await opened
    await expect(popup).toHaveURL(/\/second$/)
    await popup.close()
    await expect(link).toHaveAttribute('href', '/second')
    await link.click()
    await (await next()).fulfill({ status: 403, json: {} })
    await expect(page.getByRole('listitem').getByRole('alert')).toBeVisible()
    await expect(link).toHaveCount(0)
    assert.equal(page.context().pages().length, 1)
    assert.equal((await submit()).cover, 'tmp:report')
})

test('`FileUpload` limits concurrent requests and preserves selection order across out-of-order responses, reorder and removal', async (context) => {
    const { page, pick, next, requests, save, submit } = await render(
        context,
        {
            multiple: true,
            withFileNames: true,
            reorderable: true,
            maxFiles: 3,
        },
        [],
    )
    await pick(...['first', 'second', 'third', 'excess'].map(text))
    const first = await next(),
        second = await next()
    assert.equal((await readFile(first)).name, 'first')
    assert.equal((await readFile(second)).name, 'second')
    await expect(page.getByRole('progressbar')).toHaveCount(2)
    await expect(page.getByRole('alert').filter({ hasText: /3/ })).toBeVisible()
    assert.equal(requests.length, 0)
    const handle = page.getByRole('button', { name: 'Reorder third' })
    await handle.click()
    await expect(
        page.getByRole('menuitem', { name: 'Move later' }),
    ).toBeDisabled()
    await page.getByRole('menuitem', { name: 'Move earlier' }).click()
    await expect(handle).toBeFocused()
    await accept(second, 'tmp:2')
    await accept(await next(), 'tmp:3')
    await expect(page.getByRole('progressbar')).toHaveCount(1)
    await expect(save).toBeDisabled()
    await accept(first, 'tmp:1')
    await expect(save).toBeEnabled()
    await expect(page.getByRole('listitem')).toHaveText([
        /^first/,
        /^third/,
        /^second/,
    ])
    await page.getByRole('button', { name: 'Remove first' }).click()
    assert.deepEqual((await submit()).cover, [
        { reference: 'tmp:3', name: 'third' },
        { reference: 'tmp:2', name: 'second' },
    ])
    assert.equal(requests.length, 0)
})

test('removing one of two files with the same name preserves the other reference and allows reselection', async (context) => {
    const { page, pick, next, submit, save } = await render(
        context,
        { multiple: true, withFileNames: true, maxFiles: 2 },
        [],
    )
    const file = text('notes.txt')
    await pick(file)
    await accept(await next(), 'tmp:first')
    await expect(save).toBeEnabled()
    await pick(file)
    await accept(await next(), 'tmp:second')
    const remove = page.getByRole('button', { name: 'Remove notes.txt' })
    await expect(remove).toHaveCount(2)
    await remove.first().click()
    await pick(file)
    await accept(await next(), 'tmp:third')
    assert.deepEqual((await submit()).cover, [
        { reference: 'tmp:second', name: 'notes.txt' },
        { reference: 'tmp:third', name: 'notes.txt' },
    ])
})

test('hiding a `FileUpload` cancels running and queued work without committing a stale response', async (context) => {
    const { page, pick, next, requests, save, submit } = await render(
        context,
        { multiple: true, maxFiles: 2, maxParallelUploads: 1 },
        [],
    )
    await pick(text('one'), text('two'))
    const pending = await next()
    await expect(save).toBeDisabled()
    await page.getByLabel('Title').fill('Private')
    await expect(save).toBeEnabled()
    await accept(pending, 'tmp:stale')
    await page.getByLabel('Title').fill('Public')
    assert.deepEqual(await submit(), { title: 'Public', cover: [] })
    assert.equal(requests.length, 0)
})

test('a live refresh keeps an upload until a different record takes the same repeater key', async (context) => {
    const state = {
        project: 'A',
        rows: ['0'],
        'rows.0._record': 'a',
        'rows.0.cover': null,
    }
    const schema = [
        {
            type: 'text-input',
            key: 'files.project',
            props: {
                name: 'project',
                label: 'Project',
                type: 'text',
                live: { onBlur: true },
            },
        },
        {
            type: 'repeater',
            key: 'files.rows',
            props: { name: 'rows', label: 'Rows', itemIdentity: '_record' },
            schema: [
                {
                    type: 'repeater-item',
                    key: 'files.rows.0',
                    props: { item: '0', deletable: false, cloneable: false },
                    schema: [
                        {
                            ...cover,
                            key: 'files.rows.0.cover',
                            props: {
                                ...cover.props,
                                name: 'rows.0.cover',
                                maxSize: 100,
                                acceptedFileTypes: ['image/png'],
                                image: {
                                    ...photos.props.image,
                                    imageEditor: false,
                                },
                            },
                        },
                    ],
                },
            ],
        },
    ]
    let pending, submitted
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'files',
                props: { state, submitActionLabel: 'Save' },
                schema,
            },
        ],
        (request) => {
            if (request.method === 'submit') submitted = request.state
            const props = schema[1].schema[0].schema[0].props
            props.image = Object.fromEntries(
                Object.entries(props.image).reverse(),
            )
            props.label = `Cover for ${request.state.project}`
            return {
                result: null,
                state: {
                    ...request.state,
                    'rows.0._record': request.state.project === 'B' ? 'b' : 'a',
                },
                schema,
            }
        },
        (page) =>
            page.route('http://filament.test/', (route) => {
                pending = route
            }),
    )
    const save = page.getByRole('button', { name: 'Save' })
    const project = page.getByLabel('Project')
    const pick = async () => {
        pending = undefined
        const chooser = page.waitForEvent('filechooser')
        await page.getByRole('button', { name: /Cover/ }).click()
        await (await chooser).setFiles(await landscape(page))
        await expect.poll(() => Boolean(pending)).toBe(true)
        await expect(save).toBeDisabled()
    }
    await pick()
    const request = pending.request()
    const data = await new Response(request.postDataBuffer(), {
        headers: request.headers(),
    }).formData()
    assert.equal(data.get('component'), 'files.rows.0.cover')
    assert.equal(data.get('form'), 'files')
    assert.deepEqual(JSON.parse(data.get('state')), state)
    await project.fill('A1')
    await project.press('Tab')
    await expect(
        page.getByRole('button', { name: /Cover for A1/ }),
    ).toBeVisible()
    await expect(save).toBeDisabled()
    await accept(pending, 'tmp:first')
    await page.getByRole('button', { name: /Remove/ }).click()
    await pick()
    await project.fill('B')
    await project.press('Tab')
    await expect(save).toBeEnabled()
    await accept(pending, 'tmp:previous')
    await save.click()
    await expect
        .poll(() => submitted)
        .toEqual({ ...state, project: 'B', 'rows.0._record': 'b' })
})

test('parent validation waits for the transfer and only rows with portable values can be cloned', async (context) => {
    const upload = Promise.withResolvers()
    const key = 'files.rows.first.@cloneButton'
    const copy = modalButton(`${key}.button`, { label: 'Clone' })
    copy.surfaces.modal.content = surfaceContent()
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'files',
                props: {
                    state: {
                        rows: ['first', 'second'],
                        'rows.first.documents': [],
                        'rows.second.documents': [
                            { reference: 'stored', name: 'saved.txt' },
                        ],
                    },
                    submitActionLabel: 'Save',
                },
                schema: [
                    {
                        type: 'repeater',
                        key: 'files.rows',
                        props: {
                            name: 'rows',
                            label: 'Rows',
                            cloneable: true,
                            itemHeaders: true,
                        },
                        schema: ['first', 'second'].map((item) => ({
                            type: 'repeater-item',
                            key: `files.rows.${item}`,
                            props: { item },
                            schema: [
                                {
                                    ...cover,
                                    key: `files.rows.${item}.documents`,
                                    props: {
                                        ...cover.props,
                                        name: `rows.${item}.documents`,
                                        multiple: true,
                                        withFileNames: true,
                                        fetchFileInformation: false,
                                        acceptedFileTypes: ['text/plain'],
                                    },
                                },
                                ...(item === 'first'
                                    ? [
                                          {
                                              type: 'slot',
                                              key,
                                              props: {
                                                  slot: 'cloneButton',
                                              },
                                              schema: [copy],
                                          },
                                      ]
                                    : []),
                            ],
                        })),
                    },
                    {
                        type: 'button',
                        key: 'files.review',
                        props: {
                            label: 'Review',
                            action: { method: 'action', writing: true },
                            validateParentForm: true,
                        },
                    },
                    {
                        type: 'button',
                        key: 'files.saveRows',
                        props: {
                            label: 'Save rows',
                            action: {
                                method: 'action',
                                writing: true,
                                savesFormComponent: true,
                            },
                        },
                    },
                ],
            },
        ],
        () => assert.fail('No form method should be called'),
        (page) =>
            page.route('http://filament.test/', (route) =>
                upload.resolve(route),
            ),
    )
    const review = page.getByRole('button', { name: 'Review' })
    const save = page.getByRole('button', { name: 'Save rows' })
    const duplicate = page.getByRole('button', { name: /Clone item/ })
    await page
        .locator('input[name="rows.first.documents"]')
        .setInputFiles(text('draft.txt'))
    await expect(review).toBeDisabled()
    await expect(save).toBeDisabled()
    await duplicate.first().click()
    const dialog = page.getByRole('dialog')
    await expect(dialog).toBeVisible()
    await accept(await upload.promise, 'tmp:document')
    await expect(page.locator('[aria-label="Remove draft.txt"]')).toBeAttached()
    await dialog.getByRole('button', { name: 'Apply' }).click()
    await expect(
        dialog.getByRole('alert').filter({ hasText: /action changed/i }),
    ).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(review).toBeEnabled()
    await expect(save).toBeEnabled()
    await expect(duplicate.first()).toBeDisabled()
    await expect(duplicate.last()).toBeEnabled()
    await page.getByRole('button', { name: 'Remove draft.txt' }).click()
    await expect(duplicate.first()).toBeEnabled()
})

test('saving a renumbered repeater does not offer a failed file to the next item at the same key', async (context) => {
    const rows = (keys) => ({
        state: {
            rows: keys,
            ...Object.fromEntries(
                keys.map((key) => [`rows.${key}.cover`, null]),
            ),
        },
        schema: [
            {
                type: 'repeater',
                key: 'files.rows',
                props: { name: 'rows', label: 'Rows' },
                schema: keys.map((key) => ({
                    type: 'repeater-item',
                    key: `files.rows.${key}`,
                    props: { item: key },
                    schema: [
                        {
                            ...cover,
                            key: `files.rows.${key}.cover`,
                            props: {
                                ...cover.props,
                                name: `rows.${key}.cover`,
                                label: `Cover ${key}`,
                                acceptedFileTypes: ['text/plain'],
                            },
                        },
                    ],
                })),
            },
        ],
    })
    const { state, schema } = rows(['1', '2'])
    const page = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'files',
                props: { state, submitActionLabel: 'Save' },
                schema,
            },
        ],
        () => ({ result: null, submitted: rows(['0', '1']) }),
        (page) =>
            page.route('http://filament.test/', (route) =>
                route.fulfill({ status: 503 }),
            ),
    )
    await page
        .locator('input[name="rows.1.cover"]')
        .setInputFiles(text('draft'))
    const retry = page.getByRole('button', { name: 'Retry' })
    await expect(retry).toBeVisible()
    await page.getByRole('button', { name: 'Save' }).click()
    await expect(page.locator('input[name="rows.0.cover"]')).toHaveCount(1)
    await expect(page.locator('input[name="rows.1.cover"]')).toHaveCount(1)
    await expect(retry).toHaveCount(0)
})

async function paste(page, name, type = 'text/plain') {
    await page.evaluate(
        ({ name, type }) => {
            const clipboardData = new DataTransfer()
            clipboardData.items.add(new File([name], name, { type }))
            document.activeElement.dispatchEvent(
                new ClipboardEvent('paste', {
                    bubbles: true,
                    cancelable: true,
                    clipboardData,
                }),
            )
        },
        { name, type },
    )
}

test('file paste outside the picker respects text focus and selects only a single eligible or hovered field', async (context) => {
    const { page, next, submit } = await render(context)
    await page.getByLabel('Title').focus()
    await paste(page, 'editing')
    await page.getByRole('button', { name: 'Save' }).focus()
    await paste(page, 'document')
    assert.equal((await accept(await next(), 'tmp:document')).name, 'document')
    assert.equal((await submit()).cover, 'tmp:document')

    const fields = [cover, photos].map((field) => ({
        ...field,
        props: {
            ...field.props,
            maxFiles: 1,
            image: null,
            acceptedFileTypes: ['text/plain'],
        },
    }))
    const received = []
    const gallery = await schemaPage(
        context,
        [
            {
                type: 'form',
                key: 'files',
                props: {
                    state: { cover: null, photos: [] },
                    submitActionLabel: 'Save',
                },
                schema: fields,
            },
        ],
        undefined,
        (page) =>
            page.route('http://filament.test/', async (route) => {
                received.push((await accept(route, 'tmp:gallery')).name)
            }),
    )
    const save = gallery.getByRole('button', { name: 'Save' })
    await save.hover()
    await paste(gallery, 'ambiguous')
    await gallery.getByRole('button', { name: /Photos/ }).hover()
    await paste(gallery, 'hovered')
    await expect(
        gallery.getByRole('list', { name: 'Photos' }).getByText('hovered'),
    ).toBeVisible()
    await expect(save).toBeEnabled()
    await gallery.getByRole('button', { name: 'Remove hovered' }).focus()
    await paste(gallery, 'full')
    await expect(gallery.getByRole('list', { name: 'Cover' })).toHaveCount(0)
    assert.deepEqual(received, ['hovered'])
    await save.focus()
    await save.hover()
    await paste(gallery, 'only-eligible')
    await expect(
        gallery.getByRole('button', { name: 'Remove only-eligible' }),
    ).toBeVisible()
    assert.deepEqual(received, ['hovered', 'only-eligible'])
})

test('dropping and pasting files appends them in order and respects the paste setting', async (context) => {
    for (const pasteable of [true, false]) {
        const { page, next, requests, save, submit } = await render(
            context,
            { multiple: true, maxFiles: 2, pasteable },
            [],
        )
        const trigger = page.getByRole('button', { name: /Cover/ })
        const transfer = (name) =>
            page.evaluateHandle((name) => {
                const data = new DataTransfer()
                data.items.add(new File([name], name, { type: 'text/plain' }))
                return data
            }, name)
        await trigger.dispatchEvent('drop', {
            dataTransfer: await transfer('dropped'),
        })
        await accept(await next(), 'tmp:dropped')
        await expect(save).toBeEnabled()
        await trigger.focus()
        if (!pasteable) {
            await paste(page, 'invalid', 'application/pdf')
            await expect(
                page.getByRole('alert').filter({ hasText: /PLAIN/ }),
            ).toHaveCount(0)
        }
        await paste(page, 'pasted')
        if (pasteable) await accept(await next(), 'tmp:pasted')
        assert.deepEqual(
            (await submit()).cover,
            pasteable ? ['tmp:dropped', 'tmp:pasted'] : ['tmp:dropped'],
        )
        assert.equal(requests.length, 0)
    }
})

async function landscape(page, mimeType = 'image/png') {
    const encoded = await page.evaluate((mimeType) => {
        const canvas = document.createElement('canvas')
        canvas.width = 160
        canvas.height = 80
        const drawing = canvas.getContext('2d')
        drawing.fillStyle = 'blue'
        drawing.fillRect(0, 0, 160, 80)
        return canvas.toDataURL(mimeType).split(',')[1]
    }, mimeType)
    return {
        name: `lake.${mimeType.split('/')[1]}`,
        mimeType,
        buffer: Buffer.from(encoded, 'base64'),
    }
}

test('PDFs display supplied thumbnails without embedding the document or changing its links', async (context) => {
    const { page, pick, next, submit } = await render(context, {
        acceptedFileTypes: ['application/pdf'],
        openable: true,
        downloadable: true,
    })
    const image = await landscape(page)
    await page.route('**/page.png', (route) =>
        route.fulfill({ contentType: image.mimeType, body: image.buffer }),
    )
    const document = {
        name: 'report.pdf',
        mimeType: 'application/pdf',
        buffer: Buffer.from('%PDF-1.7'),
    }
    await pick(document)
    const metadata = {
        reference: 'tmp:report',
        size: document.buffer.length,
        mimeType: document.mimeType,
        thumbnailUrl: '/page.png',
        previewUrl: '/report.pdf',
        downloadUrl: '/download',
    }
    const row = page.getByRole('listitem')
    await (await next()).fulfill({ status: 201, json: metadata })
    await expect(row.locator('img')).toHaveJSProperty('naturalWidth', 160)
    await expect(row.locator('iframe, object, embed')).toHaveCount(0)
    await expect(row.getByRole('link', { name: 'Open' })).toHaveAttribute(
        'href',
        '/report.pdf',
    )
    await expect(row.getByRole('link', { name: 'Download' })).toHaveAttribute(
        'href',
        '/download',
    )
    await pick(document)
    await (
        await next()
    ).fulfill({
        status: 201,
        json: { ...metadata, reference: 'tmp:second', thumbnailUrl: undefined },
    })
    await expect(row.locator('img, iframe, object, embed')).toHaveCount(0)
    assert.equal((await submit()).cover, 'tmp:second')
})

test('SVG and HTML originals do not get an inline preview or an Open link', async (context) => {
    const types = ['image/svg+xml', 'text/html']
    const { page, next } = await render(
        context,
        {
            multiple: true,
            maxFiles: 2,
            acceptedFileTypes: types,
            openable: true,
            downloadable: true,
        },
        ['logo', 'page'],
    )
    for (const mimeType of types) {
        const lookup = await next()
        const { reference } = lookup.request().postDataJSON()
        await lookup.fulfill({
            json: {
                reference,
                mimeType,
                size: 64,
                previewUrl: '/original',
                openUrl: '/view',
                downloadUrl: '/attachment',
            },
        })
    }
    await expect(page.getByRole('link', { name: 'Download' })).toHaveCount(2)
    await expect(page.getByRole('link', { name: 'Open' })).toHaveCount(0)
    await expect(
        page.getByRole('listitem').locator('img, iframe, object, embed'),
    ).toHaveCount(0)
})

test('audio and video previews use native controls and the original media URL even with a thumbnail', async (context) => {
    const media = { audio: 'audio/mpeg', video: 'video/mp4' }
    const { page, next } = await render(
        context,
        {
            multiple: true,
            maxFiles: 2,
            acceptedFileTypes: Object.values(media),
        },
        Object.keys(media),
    )
    const pending = []
    await page.route('**/media/*', (route) => {
        pending.push(route)
    })
    for (const lookup of [await next(), await next()]) {
        const { reference } = lookup.request().postDataJSON()
        await lookup.fulfill({
            json: {
                reference,
                mimeType: media[reference],
                size: 128,
                thumbnailUrl: '/thumbnail.png',
                previewUrl: `/media/${reference}`,
            },
        })
    }
    for (const type of Object.keys(media)) {
        const row = page
            .getByRole('listitem')
            .filter({ has: page.locator(type) })
        const player = row.locator(type)
        await expect(player).toHaveJSProperty('controls', true)
        await expect(player).toHaveAttribute('src', `/media/${type}`)
        await row.getByRole('button', { name: 'Remove' }).click()
        await expect(player).toHaveCount(0)
    }
    for (const route of pending) await route.abort()
})

test('selected images preview while queued, uploading and failed, until cancelled or dismissed', async (context) => {
    const { page, pick, next, submit } = await render(
        context,
        {
            acceptedFileTypes: ['image/png'],
            multiple: true,
            maxFiles: 2,
            maxParallelUploads: 1,
        },
        [],
    )
    const image = await landscape(page)
    await pick(image, { ...image, name: 'second.png' })
    const pending = await next()
    const previews = page.getByRole('listitem').locator('img')
    for (const preview of [previews.first(), previews.nth(1)])
        await expect(preview).toHaveJSProperty('naturalWidth', 160)
    const cancel = page.getByRole('button', { name: 'Cancel' })
    await expect(cancel.first()).toHaveAccessibleDescription(image.name)
    await expect(cancel.last()).toHaveAccessibleDescription('second.png')
    await cancel.last().click()
    await pending.fulfill({ status: 503, json: {} })
    const retry = page.getByRole('button', { name: 'Retry' })
    await expect(retry).toBeVisible()
    await expect(retry).toHaveAccessibleDescription(image.name)
    await expect(previews).toHaveCount(1)
    await page.getByRole('button', { name: 'Dismiss' }).click()
    await expect(previews).toHaveCount(0)
    assert.deepEqual((await submit()).cover, [])
})

test('a failed avatar replacement shows the same photo the form will save', async (context) => {
    const { page, pick, next, submit } = await render(context, {
        avatar: true,
        acceptedFileTypes: ['image/png'],
    })
    const image = await landscape(page)
    await pick(image)
    const upload = await next()
    const preview = page.getByRole('listitem').locator('img')
    await expect(preview).toHaveJSProperty('naturalWidth', 160)
    const uploading = await preview.elementHandle()
    await accept(upload, 'tmp:saved')
    await expect(
        page.getByRole('button', { name: 'Remove lake.png' }),
    ).toBeVisible()
    assert.ok(await uploading.evaluate((image) => image.isConnected))
    await expect(preview).toHaveJSProperty('naturalWidth', 160)
    const saved = await preview.getAttribute('src')
    await pick({ ...image, name: 'new.png' })
    await (await next()).fulfill({ status: 422, json: {} })
    await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible()
    await expect(preview).toHaveCount(1)
    await expect(preview).toHaveAttribute('src', saved)
    assert.equal((await submit()).cover, 'tmp:saved')

    await page.getByRole('button', { name: 'Retry', exact: true }).click()
    const retry = await next()
    await expect(preview).toHaveCount(2)
    const replacement = await preview.last().elementHandle()
    const source = await replacement.getAttribute('src')
    await accept(retry, 'tmp:replacement')
    await expect(
        page.getByRole('button', { name: 'Remove new.png' }),
    ).toBeVisible()
    await expect(preview).toHaveCount(1)
    assert.ok(await replacement.evaluate((image) => image.isConnected))
    await expect(preview).toHaveAttribute('src', source)
    assert.equal((await submit()).cover, 'tmp:replacement')
})

test('an image ratio mismatch opens `FileUpload` editing before transfer and retries the applied crop unchanged', async (context) => {
    const { page, pick, next, requests, save, submit } = await render(context, {
        acceptedFileTypes: ['image/png'],
        image: {
            ...photos.props.image,
            automaticallyOpenImageEditorForAspectRatio: true,
            automaticallyResizeImagesToWidth: 40,
        },
    })
    await pick(await landscape(page))
    const dialog = page.getByRole('dialog')
    await expect(dialog).toBeVisible()
    await expect(save).toBeDisabled()
    await checkAccessibility(page)
    assert.equal(requests.length, 0)
    await dialog.getByRole('button', { name: 'Apply' }).click()
    const upload = await next()
    const bytes = Buffer.from(await (await readFile(upload)).arrayBuffer())
    assert.deepEqual([bytes.readUInt32BE(16), bytes.readUInt32BE(20)], [40, 40])
    await upload.fulfill({ status: 503, json: {} })
    await page.getByRole('button', { name: 'Retry' }).click()
    const retried = await accept(await next(), 'tmp:edited')
    assert.deepEqual(Buffer.from(await retried.arrayBuffer()), bytes)
    await page.getByRole('button', { name: 'Edit lake.png' }).click()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    assert.deepEqual((await submit()).cover, 'tmp:edited')
})

test('editing a gallery photo keeps one preview and replaces the reference only after acceptance', async (context) => {
    const { page, pick, next, requests, submit } = await render(
        context,
        {
            ...photos.props,
            name: 'cover',
            maxSize: 100,
            image: {
                ...photos.props.image,
                automaticallyOpenImageEditorForAspectRatio: true,
            },
        },
        [],
    )
    const image = await landscape(page)
    const dialog = page.getByRole('dialog')
    const apply = dialog.getByRole('button', { name: 'Apply' })
    const edit = page.getByRole('button', { name: 'Edit lake.png' })
    const gallery = page.getByRole('list', { includeHidden: true })
    const preview = gallery.locator('img')
    await pick(image)
    await apply.click()
    await accept(await next(), 'tmp:first')
    await expect(edit).toBeVisible()
    await expect(preview).toHaveJSProperty('naturalWidth', 80)
    const original = await preview.getAttribute('src')

    await edit.click()
    await expect(apply).toBeEnabled()
    await expect(preview).toHaveCount(1)
    await expect(gallery.getByText(image.name, { exact: true })).toHaveCount(1)
    await expect(preview).toHaveAttribute('src', original)
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    assert.equal(requests.length, 0)
    await expect(preview).toHaveAttribute('src', original)

    await edit.click()
    await apply.click()
    const replacement = await next()
    await expect(gallery.getByRole('progressbar')).toBeVisible()
    await expect(preview).toHaveCount(1)
    await replacement.fulfill({ status: 503, json: {} })
    await expect(gallery.getByRole('alert')).toBeVisible()
    await expect(preview).toHaveAttribute('src', original)
    assert.deepEqual((await submit()).cover, [
        { name: image.name, reference: 'tmp:first' },
    ])

    await gallery.getByRole('button', { name: 'Retry' }).click()
    await accept(await next(), 'tmp:second')
    await expect(preview).not.toHaveAttribute('src', original)
    await expect(preview).toHaveCount(1)
    assert.deepEqual((await submit()).cover, [
        { name: image.name, reference: 'tmp:second' },
    ])
})

test('an earlier image that loads late waits for the active crop', async (context) => {
    const existing = { reference: 'prior', name: 'forest.png' }
    const { page, pick, next, submit } = await render(
        context,
        {
            ...photos.props,
            name: 'cover',
            maxSize: 100,
            maxParallelUploads: 2,
            previewable: false,
            image: {
                ...photos.props.image,
                automaticallyOpenImageEditorForAspectRatio: true,
            },
        },
        [existing],
    )
    const image = await landscape(page)
    const preview = Promise.withResolvers()
    await page.route('**/forest.png', (route) => {
        preview.resolve(route)
    })
    const metadata = {
        reference: 'prior',
        size: image.buffer.length,
        mimeType: 'image/png',
        previewUrl: '/forest.png',
    }
    await (await next()).fulfill({ json: metadata })
    await expect(
        page.getByRole('button', { name: 'Edit forest.png' }),
    ).toBeVisible()
    await expect(page.getByRole('listitem').locator('img')).toHaveCount(0)
    await page.getByRole('button', { name: 'Edit forest.png' }).click()
    await (await next()).fulfill({ json: metadata })
    const download = await preview.promise
    await pick(image)
    const dialog = page.getByRole('dialog')
    const zoom = dialog.getByRole('slider', { name: 'Zoom' })
    await zoom.press('ArrowRight')
    const adjusted = await zoom.inputValue()
    await download.fulfill({ contentType: 'image/png', body: image.buffer })
    await expect(
        page
            .getByRole('status', { includeHidden: true })
            .filter({ hasText: /waiting to edit/i }),
    ).toHaveCount(1)
    await expect(zoom).toHaveValue(adjusted)
    await dialog.getByRole('button', { name: 'Apply' }).click()
    const uploaded = await accept(await next(), 'tmp:lake')
    assert.equal(uploaded.name, 'lake.png')
    await expect(dialog.getByRole('img', { name: 'forest.png' })).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    assert.deepEqual((await submit()).cover, [
        existing,
        { reference: 'tmp:lake', name: 'lake.png' },
    ])
})

test('SVG import asks before sending PNG bytes and saving the converted name', async (context) => {
    const vector = {
        name: 'logo.SVG',
        mimeType: 'image/svg+xml',
        buffer: Buffer.from(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 80 80"><circle cx="40" cy="40" r="32" fill="red"/></svg>',
        ),
    }
    const settings = {
        acceptedFileTypes: ['image/png'],
        withFileNames: true,
        image: photos.props.image,
    }
    const plain = await render(context, settings)
    await plain.pick(vector)
    await expect(
        plain.page.getByRole('alert').filter({ hasText: /PNG/ }),
    ).toBeVisible()
    assert.equal(plain.requests.length, 0)

    const { page, pick, next, requests, submit } = await render(context, {
        ...settings,
        image: {
            ...settings.image,
            editableSvgs: true,
            automaticallyResizeImagesToWidth: 40,
        },
    })
    await pick(vector)
    const dialog = page.getByRole('dialog')
    await expect(dialog).toHaveAccessibleDescription(/SVG.*PNG/)
    await expect(dialog.getByRole('button', { name: 'Apply' })).toBeEnabled()
    await expect(
        page.getByRole('listitem', { includeHidden: true }).locator('img'),
    ).toHaveCount(0)
    assert.equal(
        await dialog
            .getByRole('img')
            .evaluate(
                async (image) => (await (await fetch(image.src)).blob()).type,
            ),
        'image/png',
    )
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await expect(dialog).toHaveCount(0)
    assert.equal(requests.length, 0)
    await pick(vector)
    await dialog.getByRole('button', { name: 'Apply' }).click({ timeout: 6000 })
    const file = await accept(await next(), 'tmp:logo')
    assert.equal(file.type, 'image/png')
    assert.equal(file.name, 'logo.png')
    const bytes = Buffer.from(await file.arrayBuffer())
    assert.deepEqual([bytes.readUInt32BE(16), bytes.readUInt32BE(20)], [40, 40])
    assert.deepEqual((await submit()).cover, {
        name: 'logo.png',
        reference: 'tmp:logo',
    })
})

test('`orientImagesFromExif` controls the pixels used for automatic processing and editing', async (context) => {
    for (const orientImagesFromExif of [true, false]) {
        const { page, pick, next } = await render(context, {
            acceptedFileTypes: ['image/jpeg'],
            image: {
                ...photos.props.image,
                imageAspectRatio: null,
                orientImagesFromExif,
            },
        })
        const photo = await landscape(page, 'image/jpeg')
        // An APP1 segment containing just orientation 6 (90 degrees clockwise).
        photo.buffer = Buffer.concat([
            photo.buffer.subarray(0, 2),
            Buffer.from(
                'ffe100224578696600004d4d002a00000008000101120003000000010006000000000000',
                'hex',
            ),
            photo.buffer.subarray(2),
        ])
        await pick(photo)
        await accept(await next(), 'tmp:photo')
        const [width, height] = orientImagesFromExif ? [80, 160] : [160, 80]
        const preview = page.getByRole('listitem').locator('img')
        await expect(preview).toHaveJSProperty('naturalWidth', width)
        await expect(preview).toHaveJSProperty('naturalHeight', height)
        await page.getByRole('button', { name: 'Edit lake.jpeg' }).click()
        const original = page.getByRole('dialog').getByRole('img')
        await expect(original).toHaveJSProperty('naturalWidth', width)
        await expect(original).toHaveJSProperty('naturalHeight', height)
    }
})

test('without `image`, a mismatched image is sent untouched for server validation', async (context) => {
    const { page, pick, next, submit } = await render(context, {
        acceptedFileTypes: ['image/jpeg'],
        image: null,
    })
    const image = await landscape(page, 'image/jpeg')
    await pick(image)
    const received = await accept(await next(), 'tmp:original')
    assert.deepEqual(Buffer.from(await received.arrayBuffer()), image.buffer)
    await expect(page.getByRole('dialog')).toHaveCount(0)
    assert.equal((await submit()).cover, 'tmp:original')
})

test('an opted-in WebP stays WebP after cropping and resizing', async (context) => {
    const { page, pick, next } = await render(context, {
        acceptedFileTypes: ['image/webp'],
        image: {
            ...photos.props.image,
            automaticallyOpenImageEditorForAspectRatio: true,
            automaticallyResizeImagesToWidth: 40,
        },
    })
    await pick(await landscape(page, 'image/webp'))
    await page.getByRole('button', { name: 'Apply' }).click()
    const file = await accept(await next(), 'tmp:webp')
    assert.equal(file.type, 'image/webp')
    assert.equal(file.name, 'lake.webp')
    const bytes = Buffer.from(await file.arrayBuffer())
    assert.equal(bytes.toString('ascii', 8, 12), 'WEBP')
    const preview = page.getByRole('listitem').locator('img')
    await expect(preview).toHaveJSProperty('naturalWidth', 40)
    await expect(preview).toHaveJSProperty('naturalHeight', 40)
})

test('`FileUpload` crops and resizes before uploading without an editor', async (context) => {
    const { page, pick, next, submit } = await render(context, {
        acceptedFileTypes: ['image/png'],
        avatar: true,
        image: {
            ...photos.props.image,
            imageEditor: false,
            circleCropper: true,
            automaticallyCropImagesToAspectRatio: true,
            automaticallyResizeImagesToHeight: 32,
        },
    })
    await pick(await landscape(page))
    const file = await accept(await next(), 'tmp:avatar')
    const bytes = Buffer.from(await file.arrayBuffer())
    assert.deepEqual([bytes.readUInt32BE(16), bytes.readUInt32BE(20)], [32, 32])
    // The circle mask applies only in the editor.
    assert.deepEqual(
        await page.evaluate(async (bytes) => {
            const bitmap = await createImageBitmap(new Blob([bytes]))
            const drawing = new OffscreenCanvas(32, 32).getContext('2d')
            drawing.drawImage(bitmap, 0, 0)
            return [...drawing.getImageData(0, 0, 1, 1).data]
        }, new Uint8Array(bytes)),
        [0, 0, 255, 255],
    )
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Edit' })).toHaveCount(0)
    assert.deepEqual((await submit()).cover, 'tmp:avatar')
})

test('`FileUpload` checks the minimum in kilobytes and sends local files in one POST', async (context) => {
    const { page, requests, pick, next, submit } = await render(context, {
        minSize: 1,
    })
    const sized = (length) => ({
        ...text('notes.txt'),
        buffer: Buffer.alloc(length),
    })
    await pick(sized(1023))
    await expect(
        page.getByRole('alert').filter({ hasText: /at least 1/ }),
    ).toBeVisible()
    assert.equal(requests.length, 0)

    await pick(sized(1024))
    await accept(await next(), 'tmp:whole')
    assert.equal((await submit()).cover, 'tmp:whole')
    assert.equal(requests.length, 0)
})

async function multipartField(context) {
    const chunkSize = 5 * 1024
    const chunkBytes = chunkSize * 1024
    const size = chunkBytes + 1
    const { page, next, save, submit } = await render(
        context,
        {
            direct: true,
            chunkSize,
            maxSize: chunkSize + 1,
            fetchFileInformation: false,
        },
        'saved',
    )
    const drop = async (length = size) => {
        const dataTransfer = await page.evaluateHandle((length) => {
            const data = new DataTransfer()
            const bytes = new Uint8Array(length)
            bytes[length - 1] = 42
            data.items.add(
                new File([bytes], 'report.txt', { type: 'text/plain' }),
            )
            return data
        }, length)
        const trigger = page.getByRole('button', { name: /Cover/ })
        await expect(trigger).toBeEnabled()
        await trigger.dispatchEvent('drop', { dataTransfer })
        await dataTransfer.dispose()
    }
    const target = {
        component: 'files.cover',
        form: 'files',
        state: { title: 'Draft', cover: 'saved' },
    }
    const panel = async (operation, body) => {
        const route = await next()
        assert.equal(route.request().headers()['x-filament-upload'], operation)
        assert.deepEqual(route.request().postDataJSON(), { ...target, ...body })
        return route
    }
    const start = async (ticket) => {
        await (await panel('start', { size })).fulfill({ json: { ticket } })
        const parts = [await next(), await next()]
        parts.sort(
            (left, right) =>
                left.request().postDataJSON().partNumber -
                right.request().postDataJSON().partNumber,
        )
        for (const [index, part] of parts.entries()) {
            assert.equal(
                part.request().headers()['x-filament-upload'],
                'sign-part',
            )
            assert.deepEqual(part.request().postDataJSON(), {
                ...target,
                ticket,
                partNumber: index + 1,
            })
        }
        return parts
    }
    const put = async (sign, name) => {
        const url = `https://storage.test/${name}`
        const pending = Promise.withResolvers()
        await page.route(url, (route) => pending.resolve(route), { times: 1 })
        const destination = { url, headers: {} }
        await sign.fulfill({
            json:
                name === 'whole'
                    ? { ...destination, ticket: name }
                    : destination,
        })
        return pending.promise
    }
    const headers = { 'Access-Control-Allow-Origin': '*' }
    return {
        page,
        drop,
        panel,
        start,
        put,
        headers,
        save,
        submit,
        size,
        chunkBytes,
    }
}

test('`FileUpload` resumes a failed part after out-of-order PUTs and restarts an expired multipart upload', async (context) => {
    const {
        page,
        drop,
        panel,
        start,
        put,
        headers,
        save,
        submit,
        size,
        chunkBytes,
    } = await multipartField(context)
    const retry = page.getByRole('button', { name: 'Retry' })
    await drop()
    for (const ticket of ['expired', 'accepted']) {
        const [first, last] = await start(ticket)
        const tail = await put(last, 'tail')
        assert.deepEqual(tail.request().postDataBuffer(), Buffer.from([42]))
        await tail.fulfill({ headers })
        if (ticket === 'expired') {
            await first.fulfill({ status: 503 })
            await expect(save).toBeEnabled()
            await retry.click()
        }
        const sign =
            ticket === 'expired'
                ? await panel('sign-part', { ticket, partNumber: 1 })
                : first
        const head = await put(sign, 'head')
        assert.equal(head.request().postDataBuffer().length, chunkBytes)
        await head.fulfill({ headers })
        const complete = await panel('complete', { ticket })
        await expect(save).toBeDisabled()
        if (ticket === 'expired') {
            await complete.fulfill({ status: 404 })
            await retry.click()
        } else {
            await complete.fulfill({
                status: 201,
                json: { reference: 'tmp:joined', size, mimeType: 'text/plain' },
            })
        }
    }
    assert.equal((await submit()).cover, 'tmp:joined')
})

test('`FileUpload` aborts dismissed, replaced and cancelled sessions without accepting late results', async (context) => {
    const { page, drop, panel, start, put, headers, submit, size, chunkBytes } =
        await multipartField(context)
    const abort = async (ticket) =>
        (await panel('abort', { ticket })).fulfill({ status: 204 })
    await drop()
    for (const part of await start('invalid')) {
        await part.fulfill({
            json: { url: 'http://storage.test/unsafe', headers: {} },
        })
    }
    await page.getByRole('button', { name: 'Dismiss' }).click()
    await abort('invalid')

    await drop()
    const [signing, uploading] = await start('replaced')
    const pending = await put(uploading, 'replaced')
    await drop()
    await abort('replaced')
    await pending.fulfill({ headers })
    await signing.fulfill({ status: 403 })

    for (const part of await start('cancelled')) {
        await (await put(part, 'cancelled')).fulfill({ headers })
    }
    const complete = await panel('complete', { ticket: 'cancelled' })
    await page.getByRole('button', { name: 'Cancel' }).click()
    await abort('cancelled')
    await complete.fulfill({
        status: 201,
        json: { reference: 'tmp:late', size, mimeType: 'text/plain' },
    })
    assert.equal((await submit()).cover, 'saved')

    await drop(chunkBytes)
    const sign = await panel('sign', { size: chunkBytes })
    await (await put(sign, 'whole')).fulfill({ headers })
    const finish = await panel('finish', { ticket: 'whole' })
    await finish.fulfill({
        status: 201,
        json: {
            reference: 'tmp:whole',
            size: chunkBytes,
            mimeType: 'text/plain',
        },
    })
    assert.equal((await submit()).cover, 'tmp:whole')
})

test('dragging a gallery item reorders saved references without requesting disabled metadata', async (context) => {
    const { page, requests, submit } = await render(
        context,
        {
            panelLayout: 'grid',
            multiple: true,
            withFileNames: true,
            maxFiles: 3,
            fetchFileInformation: false,
            reorderable: true,
        },
        ['lake', 'hill', 'city'].map((name) => ({
            name,
            reference: `saved-${name}`,
        })),
    )
    const items = page.getByRole('listitem')
    const handle = page.getByRole('button', { name: 'Reorder lake' })
    await handle.dragTo(items.last(), { targetPosition: { x: 200, y: 35 } })
    await expect(items).toHaveText(['hill', 'city', 'lake'])
    await expect(page.getByRole('menu')).toHaveCount(0)
    await checkAccessibility(page)
    assert.deepEqual(
        (await submit()).cover.map((file) => file.reference),
        ['saved-hill', 'saved-city', 'saved-lake'],
    )
    assert.equal(requests.length, 0)
})

test('the file handle previews keyboard moves, cancels with Escape and commits on drop', async (context) => {
    const { page, submit } = await render(
        context,
        {
            multiple: true,
            maxFiles: 3,
            withFileNames: true,
            fetchFileInformation: false,
            reorderable: true,
        },
        ['a', 'b', 'c'].map((name) => ({ name, reference: `saved-${name}` })),
    )
    const handle = page.getByRole('button', { name: 'Reorder b', exact: true })
    const items = page.getByRole('listitem')
    await handle.press('Space')
    await page.keyboard.press('ArrowDown')
    await expect(items).toHaveText(['a', 'c', 'b'])
    await expect(handle).toBeFocused()
    await page.keyboard.press('Escape')
    await expect(items).toHaveText(['a', 'b', 'c'])
    await page.keyboard.press('Space')
    await page.keyboard.press('End')
    await expect(items).toHaveText(['a', 'c', 'b'])
    await items.first().click()
    await expect(items).toHaveText(['a', 'b', 'c'])
    await handle.press('Space')
    await page.keyboard.press('Home')
    await page.keyboard.press('Space')
    await expect(items).toHaveText(['b', 'a', 'c'])
    await expect(handle).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('menu')).toBeVisible()
    await checkAccessibility(page)
    await page.keyboard.press('Escape')
    await expect(handle).toBeFocused()
    assert.deepEqual(
        (await submit()).cover.map((file) => file.reference),
        ['saved-b', 'saved-a', 'saved-c'],
    )
})

test('an extension hint helps the picker but only the panel can approve the upload', async (context) => {
    const { page, pick, next, requests, submit } = await render(context, {
        mimeTypeMap: { log: 'text/plain' },
    })
    const file = { ...text('report'), mimeType: 'application/octet-stream' }
    await pick({ ...file, name: 'report.bin' })
    await expect(
        page.getByRole('alert').filter({ hasText: /PLAIN/ }),
    ).toBeVisible()
    assert.equal(requests.length, 0)
    await pick({ ...file, name: 'report.LOG' })
    const upload = await next()
    assert.equal((await readFile(upload)).type, 'text/plain')
    await upload.fulfill({ status: 422, json: {} })
    await expect(page.getByRole('listitem').getByRole('alert')).toBeVisible()
    assert.equal((await submit()).cover, null)
})

test('an editable image can refresh a broken original independently of its working thumbnail', async (context) => {
    const { page, next, submit } = await render(
        context,
        {
            openable: false,
            downloadable: false,
            acceptedFileTypes: ['image/png'],
            image: photos.props.image,
        },
        'cover-1',
    )
    const image = await landscape(page)
    await page.route('**/unavailable', (route) =>
        route.fulfill({ contentType: 'text/html', body: 'Sign in' }),
    )
    await page.route('**/*.png', (route) =>
        route.fulfill({ contentType: image.mimeType, body: image.buffer }),
    )
    const metadata = {
        reference: 'cover-1',
        size: image.buffer.length,
        mimeType: image.mimeType,
        thumbnailUrl: '/thumb.png',
    }
    await (
        await next()
    ).fulfill({ json: { ...metadata, previewUrl: '/unavailable' } })
    const edit = page.getByRole('button', { name: 'Edit Image' })
    const dialog = page.getByRole('dialog')
    const thumbnail = page.getByRole('listitem').locator('img')
    await expect(thumbnail).toHaveJSProperty('naturalWidth', 160)
    await edit.click()
    await (await next()).fulfill({ status: 503, json: {} })
    const retry = page.getByRole('button', { name: /Retry/ })
    await expect(retry).toHaveCount(1)
    await expect(thumbnail).toHaveAttribute('src', '/thumb.png')
    await retry.click()
    await (
        await next()
    ).fulfill({ json: { ...metadata, previewUrl: '/unavailable' } })
    await expect(dialog.getByRole('alert')).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    await edit.click()
    await (
        await next()
    ).fulfill({ json: { ...metadata, previewUrl: '/original.png' } })
    await expect(dialog.getByRole('button', { name: 'Apply' })).toBeEnabled()
    await dialog.getByRole('button', { name: 'Cancel' }).click()
    assert.equal((await submit()).cover, 'cover-1')
})

for (const cancel of [false, true]) {
    test(`a late metadata failure cannot replace links after ${cancel ? 'cancelling' : 'completing'} an edit lookup`, async (context) => {
        const { page, next } = await render(
            context,
            {
                openable: true,
                previewable: false,
                acceptedFileTypes: ['image/png'],
                image: photos.props.image,
            },
            'cover-1',
        )
        const image = await landscape(page)
        const metadata = {
            reference: 'cover-1',
            size: image.buffer.length,
            mimeType: image.mimeType,
        }
        await page.route('**/current.png', (route) =>
            route.fulfill({ contentType: image.mimeType, body: image.buffer }),
        )
        await (
            await next()
        ).fulfill({ json: { ...metadata, previewUrl: '/first.png' } })
        await page.getByRole('button', { name: 'Edit Image' }).click()
        await (await next()).fulfill({ status: 403, json: {} })
        await page
            .getByRole('alert')
            .getByRole('button', { name: 'Retry file details' })
            .click()
        const stale = await next()
        await page.getByRole('button', { name: 'Retry', exact: true }).click()
        if (cancel) {
            const pending = await next()
            await page.getByRole('button', { name: 'Cancel' }).click()
            await pending.fulfill({ status: 503, json: {} })
        }
        await (
            await next()
        ).fulfill({ json: { ...metadata, previewUrl: '/current.png' } })
        if (!cancel) {
            const dialog = page.getByRole('dialog')
            await expect(
                dialog.getByRole('button', { name: 'Apply' }),
            ).toBeEnabled()
            await dialog.getByRole('button', { name: 'Cancel' }).click()
        }
        await stale.fulfill({ status: 503, json: {} })
        await expect(page.getByRole('link', { name: 'Open' })).toHaveAttribute(
            'href',
            '/current.png',
        )
    })
}

test('a failed thumbnail refreshes once and editing uses the full image without changing form state', async (context) => {
    const { page, next, submit } = await render(
        context,
        {
            openable: true,
            acceptedFileTypes: ['image/png'],
            image: photos.props.image,
        },
        'cover-1',
    )
    const image = await landscape(page)
    await page.route('**/expired.png', (route) =>
        route.fulfill({ status: 403 }),
    )
    await page.route('**/thumbnail.png', (route) =>
        route.fulfill({ contentType: image.mimeType, body: image.buffer }),
    )
    const lookup = async (previewUrl, thumbnailUrl) => {
        const route = await next()
        assert.deepEqual(route.request().postDataJSON(), {
            component: 'files.cover',
            form: 'files',
            state: { title: 'Draft', cover: 'cover-1' },
            reference: 'cover-1',
        })
        await route.fulfill({
            json: {
                reference: 'cover-1',
                size: image.buffer.length,
                mimeType: image.mimeType,
                previewUrl,
                thumbnailUrl,
            },
        })
    }
    await lookup('/original.png', '/expired.png')
    await lookup('/original.png', '/expired.png')
    await page.getByRole('button', { name: 'Retry preview' }).click()
    await lookup('/fresh.png', '/thumbnail.png')
    await expect(page.getByRole('link', { name: 'Open' })).toHaveAttribute(
        'href',
        '/fresh.png',
    )
    await expect(page.getByRole('listitem').locator('img')).toHaveAttribute(
        'src',
        '/thumbnail.png',
    )
    await expect(page.getByRole('listitem').locator('img')).toHaveJSProperty(
        'naturalWidth',
        160,
    )
    await page.route('**/fresh.png', (route) => route.fulfill({ status: 403 }))
    await page.getByRole('button', { name: 'Edit' }).click()
    await lookup('/fresh.png', '/thumbnail.png')
    const opened = page.waitForEvent('popup')
    await page
        .context()
        .route('**/current.png', (route) =>
            route.fulfill({ contentType: 'image/png', body: image.buffer }),
        )
    await page.getByRole('link', { name: 'Open' }).click()
    await lookup('/current.png', '/thumbnail.png')
    const popup = await opened
    await expect(popup).toHaveURL(/\/current.png$/)
    await popup.close()
    await page.getByRole('button', { name: 'Retry', exact: true }).click()
    await page.route('**/edit.png', (route) =>
        route.fulfill({
            contentType: 'application/octet-stream',
            body: image.buffer,
        }),
    )
    await lookup('/edit.png')
    const editor = page.getByRole('dialog')
    await expect(editor.getByRole('button', { name: 'Apply' })).toBeEnabled()
    await editor.getByRole('button', { name: 'Cancel' }).click()
    await expect(page.getByRole('link', { name: 'Open' })).toHaveAttribute(
        'href',
        '/edit.png',
    )
    await page.getByRole('button', { name: 'Edit' }).click()
    await lookup('/edit.png')
    await expect(editor.getByRole('button', { name: 'Apply' })).toBeEnabled()
    await editor.getByRole('button', { name: 'Cancel' }).click()
    assert.equal((await submit()).cover, 'cover-1')
})
