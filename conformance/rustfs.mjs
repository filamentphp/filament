// Run with `.agents/rustfs test` against a prepared demo and a private bucket.
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { chromium } from 'playwright'
import { openAsAdmin } from './browser/admin.mjs'

const [, , executablePath, fingerprint, origin, endpoint, demo] = process.argv
const browser = await chromium.launch({
    executablePath,
    args: [`--ignore-certificate-errors-spki-list=${fingerprint}`],
})

const partSize = 5 * 1024 ** 2
const buffer = Buffer.alloc(partSize + 32107, 32)
buffer.write('%PDF-1.4\n')
buffer.write('1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n', partSize)
const file = { name: 'overview.pdf', mimeType: 'application/pdf', buffer }

try {
    const page = await browser.newPage()
    page.setDefaultTimeout(60000)
    const input = page.locator('input[name=documents]')
    const button = (name) => page.getByRole('button', { name, exact: true })
    const operation = (response) =>
        response.request().headers()['x-filament-upload']
    const methodsUrl = `${origin}/admin/file-uploads`
    const operations = new Set()
    page.on('request', (request) => {
        const action = request.headers()['x-filament-upload']
        if (!action) return
        assert.equal(request.method(), 'POST')
        assert.equal(request.url(), methodsUrl)
        const { component, form, state } = request.postDataJSON()
        assert.equal(component, 'documents.documents')
        assert.equal(form, 'documents')
        assert.deepEqual(Object.keys(state), ['documents'])
        operations.add(action)
    })
    const storage = (url) => url.origin === endpoint
    page.on('response', (response) => {
        const url = new URL(response.url())
        if (storage(url) && response.request().method() === 'PUT') {
            console.log(
                'PUT',
                url.searchParams.get('partNumber') ?? 'single',
                response.status(),
            )
        } else if (operation(response)) {
            console.log(operation(response), response.status())
        }
    })
    await openAsAdmin(page, methodsUrl)

    // Hold one part so the user's cancellation always reaches an active session.
    const parts = []
    let held
    let interrupt = 'hold'
    await page.route(storage, (route) => {
        if (route.request().method() !== 'PUT') return route.continue()
        const { searchParams } = new URL(route.request().url())
        const number = searchParams.get('partNumber')
        if (number === '2' && interrupt === 'hold') {
            held = route
            return
        }
        parts.push({ number, id: searchParams.get('uploadId') })
        if (number === '2' && interrupt === 'fail') {
            interrupt = null
            return route.abort()
        }
        return route.continue()
    })
    const [uploaded] = await Promise.all([
        page.waitForResponse(
            (response) =>
                (storage(new URL(response.url())) &&
                    response.request().method() === 'PUT') ||
                (operation(response) && !response.ok()),
        ),
        input.setInputFiles(file),
    ])
    assert.ok(uploaded.ok())
    const [aborted] = await Promise.all([
        page.waitForResponse((response) => operation(response) === 'abort'),
        button('Cancel').click(),
    ])
    assert.equal(aborted.status(), 204)
    await held?.abort()
    assert.equal(parts.length, 1)
    parts.length = 0

    // Interrupt just the second part. Retry should reuse the successful first PUT.
    interrupt = 'fail'
    await input.setInputFiles(file)
    const retry = button('Retry')
    await retry.waitFor()

    // Lose the first successful completion response after S3 has consumed the ID.
    let completed
    await page.route(methodsUrl, async (route) => {
        if (operation(route) !== 'complete' || completed)
            return route.continue()
        completed = await route.fetch()
        await route.abort()
    })
    await retry.click()
    await retry.waitFor()
    assert.equal(completed?.status(), 201)
    const [recovered] = await Promise.all([
        page.waitForResponse((response) => operation(response) === 'complete'),
        retry.click(),
    ])
    assert.equal(recovered.status(), 201)
    await button('Remove overview.pdf').waitFor()
    assert.deepEqual(parts.map((part) => part.number).sort(), ['1', '2', '2'])
    assert.ok(parts[0].id && parts.every((part) => part.id === parts[0].id))

    const row = page.getByRole('listitem').filter({ hasText: 'overview.pdf' })
    const download = row.getByRole('link', { name: 'Download' })
    const expectedDigest = createHash('sha256').update(buffer).digest('hex')
    const checkDownload = async () => {
        const [saved] = await Promise.all([
            page.waitForEvent('download'),
            download.click(),
        ])
        const hash = createHash('sha256')
        for await (const bytes of await saved.createReadStream())
            hash.update(bytes)
        assert.equal(hash.digest('hex'), expectedDigest)
    }
    const preview = row.getByRole('link', { name: 'Open' })
    const digest = await preview.evaluate(async (anchor, expected) => {
        if (new URL(anchor.href).origin !== expected) throw Error('Wrong disk')
        const response = await fetch(anchor.href)
        if (!response.ok) throw Error(`Preview failed: ${response.status}`)
        if (response.headers.get('Content-Type') !== 'application/pdf') {
            throw Error('Expected a PDF preview')
        }
        const bytes = await response.arrayBuffer()
        return new Uint8Array(
            await crypto.subtle.digest('SHA-256', bytes),
        ).toHex()
    }, endpoint)
    assert.equal(digest, expectedDigest)
    if (demo === 'laravel-php') await checkDownload()
    else assert.equal(await download.count(), 0)
    await input.setInputFiles({
        ...file,
        name: 'short.pdf',
        buffer: buffer.subarray(0, 1024),
    })
    await button('Remove short.pdf').waitFor()
    assert.equal(parts.length, 4)
    assert.deepEqual(parts[3], { number: null, id: null })
    await button('Save documents').click()
    await page.waitForFunction((expected) => {
        const links = document.querySelectorAll('a[download]')
        return (
            links.length === 2 &&
            [...links].every((link) => new URL(link.href).origin === expected)
        )
    }, origin)
    await page.reload()
    await button('Remove short.pdf').waitFor()
    await checkDownload()
    assert.deepEqual(
        operations,
        new Set([
            'start',
            'sign-part',
            'abort',
            'complete',
            'sign',
            'finish',
            'metadata',
        ]),
    )
    console.log(
        'Verified cancellation, part retry, completion recovery, single PUT and saved bytes after reload.',
    )
} finally {
    await browser.close()
}
