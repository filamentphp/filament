import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { on, once } from 'node:events'
import { createServer } from 'node:http'
import { resolve } from 'node:path'
import { buffer } from 'node:stream/consumers'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

const draft = { title: 'Draft', receipt: 'original', invoice: null }
const invoiceTarget = {
    form: 'project',
    component: 'project.invoice',
    state: draft,
}
const receiptTarget = {
    form: 'project',
    component: 'project.receipt',
    state: draft,
}

// Use a real socket so Chromium reports upload progress and the server observes aborts.
async function render(context) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/uploads.tsx'],
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            '@filament-hq/ui/react': resolve('ui/react/index.ts'),
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const server = createServer((request, response) => {
        // Chromium can replay a disconnected POST on a reused connection.
        response.setHeader('Connection', 'close')
        if (request.method === 'POST') return
        response.setHeader('Set-Cookie', 'XSRF-TOKEN=test%3D; Path=/')
        response.setHeader('Content-Type', 'text/html')
        response.end(
            '<!doctype html><html lang="en"><title>Documents</title><div id="root"></div></html>',
        )
    })
    server.listen(0, '127.0.0.1')
    await once(server, 'listening')
    context.after(async () => {
        const closed = once(server, 'close')
        server.close()
        server.closeAllConnections()
        await closed
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage()
    await page.goto(`http://127.0.0.1:${server.address().port}/`)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    const requests = on(server, 'request', { close: ['close'] })

    async function nextRequest(url = '/admin/edit?project=7') {
        let request, response
        do {
            ;[request, response] = (await requests.next()).value
        } while (request.method !== 'POST')
        assert.equal(request.url, url)
        assert.equal(request.headers['x-xsrf-token'], 'test=')
        assert.equal(request.headers.accept, 'application/json')
        return { request, response }
    }

    async function next(url) {
        const { request, response } = await nextRequest(url)
        const body = new Response(await buffer(request), {
            headers: request.headers,
        })
        return {
            body,
            closed: once(response, 'close'),
            disconnect: () => response.destroy(),
            reply(status, data, headers) {
                response.writeHead(status, {
                    'Content-Type': 'application/json',
                    ...headers,
                })
                response.end(JSON.stringify(data))
            },
        }
    }

    const attachment = (name) => {
        const group = page.getByRole('group', { name })
        return {
            group,
            endpoint: group.getByLabel('Upload URL'),
            reference: group.getByLabel('Reference'),
            status: group.getByLabel('Transfer'),
            async send(contents, url) {
                await group.getByLabel('Attachment').setInputFiles({
                    name: 'document.txt',
                    mimeType: 'text/plain',
                    buffer: Buffer.from(contents),
                })
                const request = await next(url)
                const data = await request.body.formData()
                assert.equal(
                    request.body.headers.get('X-Filament-Upload'),
                    'upload',
                )
                assert.deepEqual(
                    [...data.keys()],
                    ['component', 'form', 'state', 'file'],
                )
                assert.equal(data.get('form'), 'project')
                assert.equal(data.get('component'), `project.${name}`)
                assert.equal(
                    JSON.parse(data.get('state')).title,
                    await page.getByLabel('Title').inputValue(),
                )
                assert.equal(await data.get('file').text(), contents)
                return request
            },
        }
    }

    return {
        page,
        next,
        nextRequest,
        finishPaste: page.getByRole('button', { name: /Finish paste/ }),
        title: page.getByLabel('Title'),
        save: page.getByRole('button', { name: 'Save' }),
        receipt: attachment('receipt'),
        invoice: attachment('invoice'),
    }
}

test(
    '`useUpload()` preserves edits on denial and failure, retries and commits only authorized references',
    { timeout: 30000 },
    async (context) => {
        const { next, title, save, receipt } = await render(context)
        const preview = receipt.group.getByRole('button', { name: 'Preview' })
        await preview.click()
        const lookup = await next()
        assert.equal(lookup.body.headers.get('X-Filament-Upload'), 'metadata')
        assert.deepEqual(await lookup.body.json(), {
            ...receiptTarget,
            reference: 'original',
        })
        lookup.reply(404, {})
        await expect(receipt.group.getByLabel('Preview result')).toHaveText(
            '404',
        )

        const denied = await receipt.send('one')
        await expect(receipt.group.getByRole('progressbar')).toHaveAttribute(
            'value',
            '100',
        )
        await expect(save).toBeDisabled()
        await title.fill('Revised')
        await title.press('Enter')
        denied.reply(403, {})
        await expect(receipt.status).toHaveText('failed 403')
        await expect(save).toBeEnabled()
        await expect(receipt.reference).toHaveText('original')

        const failed = await receipt.send('two')
        failed.reply(503, {})
        await expect(receipt.status).toHaveText('failed 503')
        await receipt.group.getByRole('button', { name: 'Retry' }).click()
        const retry = await next()
        const retried = await retry.body.formData()
        assert.equal(await retried.get('file').text(), 'two')
        assert.deepEqual(JSON.parse(retried.get('state')), {
            ...draft,
            title: 'Revised',
        })
        const file = {
            reference: 'tmp:receipt',
            size: 3,
            mimeType: 'text/plain',
        }
        retry.reply(201, file)
        await expect(receipt.reference).toHaveText(file.reference)
        await preview.click()
        const metadata = await next()
        assert.deepEqual(await metadata.body.json(), {
            ...receiptTarget,
            state: { ...draft, title: 'Revised', receipt: file.reference },
            reference: file.reference,
        })
        metadata.reply(200, { ...file, previewUrl: '/preview/7' })
        await expect(receipt.group.getByLabel('Preview result')).toHaveText(
            '/preview/7',
        )

        await save.click()
        const submit = await next('/admin/edit?project=7')
        assert.equal(submit.body.headers.has('X-Filament-Upload'), false)
        const submission = await submit.body.json()
        assert.equal(submission.method, 'submit')
        assert.deepEqual(submission.state, {
            title: 'Revised',
            receipt: 'tmp:receipt',
            invoice: null,
        })
        submit.reply(200, {
            result: null,
            submitted: {
                state: { receipt: 'saved-42' },
                schema: [
                    {
                        type: 'attachment',
                        key: 'project.receipt',
                        props: { name: 'receipt' },
                    },
                ],
            },
        })
        await expect(receipt.reference).toHaveText('saved-42')
        await expect(receipt.group.getByLabel('Preview result')).toBeEmpty()
        await expect(save).toBeEnabled()
    },
)

test(
    'direct uploads retry with fresh tickets and wait for the panel to accept the staged bytes',
    { timeout: 30000 },
    async (context) => {
        const { page, next, receipt, save } = await render(context)
        const retry = receipt.group.getByRole('button', { name: 'Retry' })
        const destination = 'https://storage.test/staging/'
        const puts = []
        await page.route(`${destination}**`, async (route) => {
            puts.push(route.request())
            await route.fulfill({
                status: puts.length === 1 ? 503 : 200,
                headers: { 'Access-Control-Allow-Origin': '*' },
            })
        })
        await receipt.group.getByLabel('Direct upload').check()
        await receipt.group.getByLabel('Attachment').setInputFiles({
            name: 'scan.txt',
            mimeType: 'text/plain',
            buffer: Buffer.from('scan'),
        })
        const sign = async () => {
            const request = await next()
            assert.equal(request.body.headers.get('X-Filament-Upload'), 'sign')
            assert.deepEqual(await request.body.json(), {
                ...receiptTarget,
                size: 4,
            })
            return request
        }
        const limited = await sign()
        limited.reply(429, {}, { 'Retry-After': '17' })
        await expect(receipt.status).toHaveText('failed 429 retry in 17')
        await expect(save).toBeEnabled()

        for (const ticket of ['failed', 'denied', 'accepted']) {
            await retry.click()
            const signed = await sign()
            const url = `${destination}${ticket}?signature=example`
            signed.reply(200, {
                ticket,
                url,
                headers: { 'x-amz-meta-test': 'signed' },
            })
            if (ticket === 'failed') {
                await expect(receipt.status).toHaveText('failed 503')
                await expect(save).toBeEnabled()
                continue
            }

            const finish = await next()
            assert.equal(finish.body.headers.get('X-Filament-Upload'), 'finish')
            assert.deepEqual(await finish.body.json(), {
                ...receiptTarget,
                ticket,
            })
            const put = puts.at(-1)
            assert.equal(put.method(), 'PUT')
            assert.equal(put.url(), url)
            assert.equal(put.postDataBuffer().toString(), 'scan')
            const headers = await put.allHeaders()
            assert.equal(headers['x-amz-meta-test'], 'signed')
            assert.equal(headers['x-xsrf-token'], undefined)
            assert.equal(headers.cookie, undefined)
            await expect(save).toBeDisabled()
            await expect(receipt.reference).toHaveText('original')
            if (ticket === 'denied') {
                finish.reply(403, {})
                await expect(receipt.status).toHaveText('failed 403')
                await expect(save).toBeEnabled()
            } else {
                finish.reply(201, {
                    reference: 'tmp:checked',
                    size: 4,
                    mimeType: 'text/plain',
                })
            }
        }
        await expect(receipt.reference).toHaveText('tmp:checked')
        await expect(save).toBeEnabled()
        assert.equal(puts.length, 3)
    },
)

test(
    'direct uploads reject invalid destinations and cancel during signing, transfer and finalization',
    { timeout: 30000 },
    async (context) => {
        const { page, receipt, next, save } = await render(context)
        const direct = receipt.group.getByLabel('Direct upload')
        const cancel = receipt.group.getByRole('button', { name: 'Cancel' })
        const start = async () => {
            await receipt.group.getByLabel('Attachment').setInputFiles({
                name: 'scan.txt',
                mimeType: 'text/plain',
                buffer: Buffer.from('scan'),
            })
            const sign = await next()
            assert.equal(sign.body.headers.get('X-Filament-Upload'), 'sign')
            return sign
        }
        const pending = Promise.withResolvers()
        const ticket = {
            ticket: 'pending',
            url: 'https://storage.test/object',
            headers: {},
        }
        await page.route(ticket.url, (route) => pending.resolve(route), {
            times: 1,
        })
        await direct.check()
        for (const invalid of [
            { url: 'http://storage.test/object' },
            { url: page.url() },
            { headers: { 'X-XSRF-TOKEN': 'invalid' } },
            { ticket: '' },
        ]) {
            const sign = await start()
            sign.reply(200, { ...ticket, ...invalid })
            await expect(receipt.status).toHaveText('failed 200')
        }

        const signing = await start()
        await cancel.click()
        await signing.closed
        await expect(receipt.status).toHaveText('cancelled')
        const uploading = await start()
        uploading.reply(200, ticket)
        const put = await pending.promise
        await expect(save).toBeDisabled()
        await direct.uncheck()
        await expect(receipt.status).toHaveText('idle')
        await put.fulfill({
            status: 200,
            headers: { 'Access-Control-Allow-Origin': '*' },
        })

        await page.route(ticket.url, (route) =>
            route.fulfill({
                status: 200,
                headers: { 'Access-Control-Allow-Origin': '*' },
            }),
        )
        await direct.check()
        const signingAgain = await start()
        signingAgain.reply(200, ticket)
        const finishing = await next()
        assert.equal(finishing.body.headers.get('X-Filament-Upload'), 'finish')
        await cancel.click()
        await finishing.closed
        await expect(receipt.status).toHaveText('cancelled')
        await expect(receipt.reference).toHaveText('original')
        await expect(save).toBeEnabled()
    },
)

test(
    '`useUpload()` rejects other origins and protocols before sending a request',
    { timeout: 30000 },
    async (context) => {
        const { page, receipt, save } = await render(context)
        const original = new URL(
            await receipt.endpoint.inputValue(),
            page.url(),
        )
        const requests = []
        page.on('request', (request) => {
            if (request.method() === 'POST') requests.push(request.url())
        })
        await page.route('**/admin/edit?project=7', (route) =>
            route.request().url() === original.href
                ? route.continue()
                : route.abort(),
        )

        const otherHost = new URL(original)
        otherHost.hostname = 'localhost'
        const otherPort = new URL(original)
        otherPort.port = ''
        const otherProtocol = new URL(original)
        otherProtocol.protocol = 'https:'
        // A `blob:` URL can share the page's origin but not its protocol.
        for (const url of [
            otherHost.href,
            otherPort.href,
            otherProtocol.href,
            `blob:${original.href}`,
        ]) {
            await receipt.endpoint.fill(url)
            await expect(receipt.status).toHaveText('idle')
            await receipt.group.getByLabel('Attachment').setInputFiles({
                name: 'receipt.txt',
                mimeType: 'text/plain',
                buffer: Buffer.from('one'),
            })
            await expect(receipt.status).toHaveText('failed 0')
            await expect(receipt.reference).toHaveText('original')
            await expect(save).toBeEnabled()
        }

        await receipt.endpoint.fill(original.href)
        const upload = await receipt.send('one')
        upload.reply(201, {
            reference: 'tmp:receipt',
            size: 3,
            mimeType: 'text/plain',
        })
        await expect(receipt.reference).toHaveText('tmp:receipt')
        assert.deepEqual(requests, [original.href])
    },
)

test(
    'upload helpers reject mismatched statuses, metadata and unsafe links without replacing the file',
    { timeout: 30000 },
    async (context) => {
        const { next, receipt, save } = await render(context)
        const file = {
            reference: 'tmp:receipt',
            size: 3,
            mimeType: 'text/plain',
            previewUrl: '/preview/7',
            downloadUrl: 'https://files.example.com/7',
        }
        const preview = receipt.group.getByRole('button', { name: 'Preview' })
        const result = receipt.group.getByLabel('Preview result')
        await preview.click()
        const lookup = await next()
        assert.deepEqual(await lookup.body.json(), {
            ...receiptTarget,
            reference: 'original',
        })
        lookup.reply(200, file)
        await expect(result).toHaveText('200')

        for (const { status, response } of [
            { status: 200, response: file },
            { status: 201, response: { ...file, size: 4 } },
            {
                status: 201,
                response: { ...file, thumbnailUrl: 'javascript:void(0)' },
            },
            {
                status: 201,
                response: { ...file, previewUrl: 'javascript:void(0)' },
            },
            {
                status: 201,
                response: { ...file, downloadUrl: 'javascript:void(0)' },
            },
        ]) {
            const upload = await receipt.send('one')
            await expect(save).toBeDisabled()
            upload.reply(status, response)
            await expect(receipt.status).toHaveText(`failed ${status}`)
            await expect(receipt.reference).toHaveText('original')
            await expect(save).toBeEnabled()
        }

        const valid = await receipt.send('one')
        valid.reply(201, file)
        await expect(receipt.reference).toHaveText(file.reference)
        await preview.click()
        const metadata = await next()
        assert.deepEqual(await metadata.body.json(), {
            ...receiptTarget,
            state: { ...draft, receipt: file.reference },
            reference: file.reference,
        })
        metadata.reply(201, file)
        await expect(result).toHaveText('201')
    },
)

test(
    '`useUpload()` retries the same file after losing the response and submits the latest edits',
    { timeout: 30000 },
    async (context) => {
        const { next, receipt, save, title } = await render(context)
        const lost = await receipt.send('scan')
        await title.fill('Revised')
        await expect(save).toBeDisabled()
        lost.disconnect()
        await expect(receipt.status).toHaveText('failed 0')
        await expect(receipt.reference).toHaveText('original')
        await expect(title).toHaveValue('Revised')
        await expect(save).toBeEnabled()

        const retry = receipt.group.getByRole('button', { name: 'Retry' })
        await retry.click()
        const retried = await next()
        const file = (await retried.body.formData()).get('file')
        assert.equal(file.name, 'document.txt')
        assert.equal(await file.text(), 'scan')
        await expect(save).toBeDisabled()
        await expect(receipt.reference).toHaveText('original')
        await title.fill('Final')
        retried.reply(201, {
            reference: 'tmp:retried',
            mimeType: 'text/plain',
            size: 4,
        })
        await expect(receipt.reference).toHaveText('tmp:retried')
        await expect(retry).toHaveCount(0)
        await expect(save).toBeEnabled()

        await save.click()
        const submit = await next('/admin/edit?project=7')
        assert.deepEqual((await submit.body.json()).state, {
            title: 'Final',
            receipt: 'tmp:retried',
            invoice: null,
        })
        submit.reply(200, { result: null, outcome: 'halt' })
        await expect(save).toBeEnabled()
    },
)

async function multipartUpload(context) {
    const { page, next, invoice, title, save } = await render(context)
    const { group } = invoice
    await group.getByLabel('Direct upload').check()
    await group.getByLabel('Chunked upload').check()
    const size = 16 * 1024 * 1024
    const start = async (ticket) => {
        await group.getByRole('button', { name: 'Paste large file' }).click()
        const request = await next()
        assert.equal(request.body.headers.get('X-Filament-Upload'), 'start')
        assert.deepEqual(await request.body.json(), { ...invoiceTarget, size })
        request.reply(200, { ticket })
        const signing = new Map()
        for (let index = 0; index < 3; index++) {
            const part = await next()
            assert.equal(
                part.body.headers.get('X-Filament-Upload'),
                'sign-part',
            )
            const body = await part.body.json()
            assert.equal(body.ticket, ticket)
            signing.set(body.partNumber, part)
        }
        assert.deepEqual(new Set(signing.keys()), new Set([1, 2, 3]))
        return signing
    }
    return { page, next, invoice, title, save, start, size }
}

test(
    '`useUpload()` aggregates out-of-order parts, retries only the failed PUT and recovers a lost completion response',
    { timeout: 60000 },
    async (context) => {
        const { page, next, invoice, save, start, size } =
            await multipartUpload(context)
        await page.clock.install()
        const ticket = 'session'
        const signing = await start(ticket)
        const progress = invoice.group.getByRole('progressbar')
        const put = async (request, number, status = 200) => {
            const url = `https://storage.test/${number}?signature=${status}`
            const pending = Promise.withResolvers()
            await page.route(url, (route) => pending.resolve(route), {
                times: 1,
            })
            request.reply(200, {
                url,
                headers: { 'x-amz-meta-test': 'signed' },
            })
            const route = await pending.promise
            const upload = route.request()
            assert.equal(upload.method(), 'PUT')
            assert.equal(
                upload.postDataBuffer().length,
                (number === 4 ? 1 : 5) * 1024 * 1024,
            )
            const headers = await upload.allHeaders()
            assert.equal(headers['x-amz-meta-test'], 'signed')
            assert.equal(headers['x-xsrf-token'], undefined)
            assert.equal(headers.cookie, undefined)
            await route.fulfill({
                status,
                headers: { 'Access-Control-Allow-Origin': '*' },
            })
        }
        await put(signing.get(2), 2)
        const last = await next()
        assert.deepEqual(await last.body.json(), {
            ...invoiceTarget,
            ticket,
            partNumber: 4,
        })
        await expect(progress).toHaveAttribute('value', '31')
        await put(last, 4)
        await expect(progress).toHaveAttribute('value', '37')
        await put(signing.get(1), 1, 503)
        await expect(save).toBeDisabled()
        await put(signing.get(3), 3)
        await expect(invoice.status).toHaveText('failed 503')
        await expect(save).toBeEnabled()

        await invoice.group.getByRole('button', { name: 'Retry' }).click()
        const retry = await next()
        assert.equal(retry.body.headers.get('X-Filament-Upload'), 'sign-part')
        assert.deepEqual(await retry.body.json(), {
            ...invoiceTarget,
            ticket,
            partNumber: 1,
        })
        await expect(progress).toHaveAttribute('value', '68')
        await put(retry, 1)
        const complete = await next()
        assert.equal(complete.body.headers.get('X-Filament-Upload'), 'complete')
        assert.deepEqual(await complete.body.json(), {
            ...invoiceTarget,
            ticket,
        })
        await expect(progress).toHaveAttribute('value', '100')
        await expect(save).toBeDisabled()
        await expect(invoice.reference).toBeEmpty()
        complete.disconnect()
        await expect(invoice.status).toHaveText('failed 0')
        await invoice.group.getByRole('button', { name: 'Retry' }).click()
        const recovery = await next()
        assert.equal(recovery.body.headers.get('X-Filament-Upload'), 'complete')
        assert.deepEqual(await recovery.body.json(), {
            ...invoiceTarget,
            ticket,
        })
        await page.clock.fastForward(120_000)
        recovery.reply(201, {
            reference: 'tmp:joined',
            mimeType: 'text/plain',
            size,
        })
        await expect(invoice.reference).toHaveText('tmp:joined')
        await expect(save).toBeEnabled()
    },
)

test(
    '`useUpload()` releases a failed multipart transfer when other signatures and PUTs stall',
    { timeout: 60000 },
    async (context) => {
        const { page, next, invoice, save, start } =
            await multipartUpload(context)
        await page.clock.install()
        const ticket = 'stalled'
        const url = 'https://storage.test/first'
        const stalled = Promise.withResolvers()
        await page.route(url, (route) =>
            route.fulfill({ headers: { 'Access-Control-Allow-Origin': '*' } }),
        )
        await page.route('https://storage.test/last', (route) =>
            stalled.resolve(route),
        )

        const signing = await start(ticket)
        signing.get(1).reply(200, { url, headers: {} })
        const last = await next()
        assert.deepEqual(await last.body.json(), {
            ...invoiceTarget,
            ticket,
            partNumber: 4,
        })
        // Let Chromium receive the failure before advancing the other workers' timers.
        const failed = page.waitForResponse(
            (response) => response.status() === 503,
        )
        signing.get(2).reply(503, {})
        await (await failed).finished()
        last.reply(200, { url: 'https://storage.test/last', headers: {} })
        const upload = await stalled.promise
        await expect(save).toBeDisabled()
        await page.clock.fastForward(61_000)
        await expect(invoice.status).toHaveText('failed 503')
        await signing.get(3).closed
        await expect(save).toBeEnabled()

        await invoice.group.getByRole('button', { name: 'Retry' }).click()
        const resumed = new Set()
        for (let index = 0; index < 3; index++) {
            const request = await next()
            const body = await request.body.json()
            assert.equal(body.ticket, ticket)
            resumed.add(body.partNumber)
        }
        assert.deepEqual(resumed, new Set([2, 3, 4]))
        await expect(invoice.group.getByRole('progressbar')).toHaveAttribute(
            'value',
            '31',
        )
        await upload.fulfill({
            headers: { 'Access-Control-Allow-Origin': '*' },
        })
        await invoice.group.getByRole('button', { name: 'Cancel' }).click()
        const abort = await next()
        assert.equal(abort.body.headers.get('X-Filament-Upload'), 'abort')
        abort.reply(204)
    },
)

test(
    '`useUpload()` aborts failed multipart sessions on dismissal and unmount and cancels pending signatures',
    { timeout: 30000 },
    async (context) => {
        const { next, invoice, title, save, start } =
            await multipartUpload(context)
        for (const ticket of ['Cancel', 'Dismiss', 'Unmount']) {
            const signing = await start(ticket)
            if (ticket !== 'Cancel') {
                for (const request of signing.values()) {
                    request.reply(429, {}, { 'Retry-After': '17' })
                }
                await expect(invoice.status).toHaveText(
                    'failed 429 retry in 17',
                )
            }
            if (ticket === 'Unmount') await title.fill('Private')
            else
                await invoice.group
                    .getByRole('button', { name: ticket })
                    .click()
            const abort = await next()
            assert.equal(abort.body.headers.get('X-Filament-Upload'), 'abort')
            assert.deepEqual(await abort.body.json(), {
                ...invoiceTarget,
                ticket,
            })
            await Promise.all(
                [...signing.values()].map((request) => request.closed),
            )
            await expect(save).toBeEnabled()
            abort.reply(503, {})
            if (ticket !== 'Unmount')
                await expect(invoice.status).toHaveText('cancelled')
        }
    },
)

test(
    '`useUpload()` reports partial progress and cancels before the server receives the whole file',
    { timeout: 30000 },
    async (context) => {
        const { nextRequest, next, receipt, save, title } =
            await render(context)
        await receipt.group
            .getByRole('button', { name: 'Paste large file' })
            .click()
        const { request, response } = await nextRequest()
        const closed = once(response, 'close')

        // Stop reading after a prefix so the socket backs up while Chromium is sending.
        let received = 0
        for await (const chunk of request.iterator({
            destroyOnReturn: false,
        })) {
            received += chunk.length
            if (received >= 1024 * 1024) break
        }
        const progress = receipt.group.getByRole('progressbar')
        await expect(progress).toHaveAttribute('value', /^[1-9]\d?$/)
        await expect(save).toBeDisabled()
        await title.fill('Keep this edit')
        // Exercise the form's own guard independently of the disabled button.
        await title.evaluate((input) => input.form.requestSubmit())
        await receipt.group.getByRole('button', { name: 'Cancel' }).click()

        // Drain bytes already in transit so Node observes the client disconnect.
        request.resume()
        await closed
        assert.equal(request.complete, false)
        await expect(receipt.status).toHaveText('cancelled')
        await expect(progress).toHaveCount(0)
        await expect(
            receipt.group.getByRole('button', { name: 'Retry' }),
        ).toHaveCount(0)
        await expect(receipt.reference).toHaveText('original')
        await expect(title).toHaveValue('Keep this edit')
        await expect(save).toBeEnabled()

        await save.click()
        const submit = await next('/admin/edit?project=7')
        assert.deepEqual((await submit.body.json()).state, {
            title: 'Keep this edit',
            receipt: 'original',
            invoice: null,
        })
        submit.reply(200, { result: null, outcome: 'halt' })
        await expect(save).toBeEnabled()
    },
)

test(
    '`useUpload()` aborts in-flight requests when disabled or moved to a different URL',
    { timeout: 30000 },
    async (context) => {
        const { receipt, title, save } = await render(context)
        const toggle = receipt.group.getByRole('button', {
            name: 'Toggle editing',
        })
        const input = receipt.group.getByLabel('Attachment')
        const first = await receipt.send('one')
        await expect(save).toBeDisabled()
        await title.fill('Revised')
        await toggle.click()
        await first.closed
        await expect(receipt.status).toHaveText('idle')
        await expect(input).toBeDisabled()
        await expect(receipt.reference).toHaveText('original')
        await expect(title).toHaveValue('Revised')
        await expect(save).toBeEnabled()

        await toggle.click()
        await expect(input).toBeEnabled()
        const second = await receipt.send('two')
        await expect(save).toBeDisabled()
        const nextItem = '/admin/edit?project=7&item=8'
        await receipt.endpoint.fill(nextItem)
        await second.closed
        await expect(receipt.status).toHaveText('idle')
        await expect(receipt.reference).toHaveText('original')
        await expect(title).toHaveValue('Revised')
        await expect(save).toBeEnabled()

        const current = await receipt.send('three', nextItem)
        await expect(save).toBeDisabled()
        current.reply(201, {
            reference: 'tmp:current',
            mimeType: 'text/plain',
            size: 5,
        })
        await expect(receipt.reference).toHaveText('tmp:current')
        await expect(save).toBeEnabled()
    },
)

test(
    '`useUpload()` ignores late paste callbacks for inactive fields and submitting forms',
    { timeout: 30000 },
    async (context) => {
        const { invoice, title, finishPaste, save, next } =
            await render(context)
        const prepare = invoice.group.getByRole('button', {
            name: 'Prepare paste',
        })
        const toggle = invoice.group.getByRole('button', {
            name: 'Toggle editing',
        })
        await prepare.click()
        await toggle.click()
        await toggle.click()
        await finishPaste.click()
        await expect(finishPaste).toHaveText('Finish paste (1)')

        await prepare.click()
        await invoice.endpoint.fill('/admin/edit?project=7&item=8')
        await finishPaste.click()
        await expect(finishPaste).toHaveText('Finish paste (2)')

        await prepare.click()
        await save.click()
        const submit = await next('/admin/edit?project=7')
        await finishPaste.click()
        await expect(finishPaste).toHaveText('Finish paste (3)')
        submit.reply(200, { result: null, outcome: 'halt' })
        await expect(save).toBeEnabled()
        await prepare.click()
        await title.fill('Private')
        await expect(invoice.group).toHaveCount(0)
        await finishPaste.click()
        await expect(finishPaste).toHaveText('Finish paste (4)')
        await expect(save).toBeEnabled()
    },
)

for (const action of ['cancel', 'retry']) {
    test(
        `\`useUpload()\` ignores retained \`${action}()\` while a replacement is pending and after it succeeds`,
        { timeout: 30000 },
        async (context) => {
            const { next, receipt, save } = await render(context)
            const first = await receipt.send('one')
            if (action === 'retry') {
                first.reply(503, {})
                await expect(receipt.status).toHaveText('failed 503')
            } else {
                await expect(receipt.status).toHaveText('uploading')
            }
            await receipt.group
                .getByRole('button', { name: 'Retain controls' })
                .click()
            const retained = receipt.group.getByRole('button', {
                name: `Retained ${action}`,
            })

            const replacement = await receipt.send('two')
            await first.closed
            await retained.click()
            await expect(receipt.status).toHaveText('uploading')
            await expect(save).toBeDisabled()
            replacement.reply(201, {
                reference: 'tmp:replacement',
                mimeType: 'text/plain',
                size: 3,
            })
            await expect(receipt.reference).toHaveText('tmp:replacement')

            await retained.click()
            await expect(receipt.status).toHaveText('uploaded')
            await expect(save).toBeEnabled()
            await save.click()
            const submit = await next('/admin/edit?project=7')
            assert.equal(
                (await submit.body.json()).state.receipt,
                'tmp:replacement',
            )
            submit.reply(200, { result: null, outcome: 'halt' })
        },
    )
}

test(
    '`useUpload()` aborts replaced, cancelled and unmounted transfers without releasing other uploads',
    { timeout: 30000 },
    async (context) => {
        const { receipt, invoice, title, save } = await render(context)
        const first = await receipt.send('one')
        const second = await receipt.send('two')
        await first.closed
        const other = await invoice.send('three')
        await receipt.group.getByRole('button', { name: 'Cancel' }).click()
        await second.closed
        await expect(receipt.status).toHaveText('cancelled')
        await expect(receipt.reference).toHaveText('original')
        await expect(save).toBeDisabled()
        await title.fill('Private')
        await other.closed
        await expect(save).toBeEnabled()

        const invalid = await receipt.send('four')
        invalid.reply(201, {
            reference: 'unverified',
            mimeType: 'text/plain',
            size: 4,
        })
        await expect(receipt.status).toHaveText('failed 201')
        await expect(receipt.reference).toHaveText('original')
        const recovered = await receipt.send('five')
        recovered.reply(201, {
            reference: 'tmp:new',
            mimeType: 'text/plain',
            size: 4,
        })
        await expect(receipt.reference).toHaveText('tmp:new')
        await expect(save).toBeEnabled()
    },
)
