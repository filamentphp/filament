import axe from 'axe-core'
import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

function entry(label, value, settings = {}) {
    return {
        type: 'text-entry',
        props: {
            label,
            value,
            placeholder: 'Unknown',
            hiddenLabel: false,
            inlineLabel: false,
            alignment: 'start',
            tooltip: null,
            url: null,
            openUrlInNewTab: false,
            ...settings,
        },
    }
}

async function renderEntries(context, schema) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/entry.tsx'],
        bundle: true,
        write: false,
        jsx: 'automatic',
        nodePaths: [dependencies],
        alias: {
            react: resolve(dependencies, 'react'),
            'react-dom': resolve(dependencies, 'react-dom'),
        },
        define: { 'process.env.NODE_ENV': '"development"' },
    })
    const browser = await chromium.launch()
    context.after(() => browser.close())
    const page = await browser.newPage({ reducedMotion: 'reduce' })
    await page.route('http://filament.test/', (route) =>
        route.request().method() === 'POST'
            ? route.fulfill({ json: { result: null } })
            : route.fulfill({
                  contentType: 'text/html',
                  body: '<!doctype html><html lang="en"><title>Entries</title><body><header><h1>Entries</h1></header><div id="root"></div></body></html>',
              }),
    )
    await page.goto('http://filament.test/')
    await page.evaluate((schema) => {
        window.exampleSchema = schema
    }, schema)
    await page.addStyleTag({
        content: readFileSync(
            resolve(dependencies, '@filament-hq/ui/core/theme.css'),
            'utf8',
        ),
    })
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    return page
}

test('`TextEntry` preserves accessible labels, keyboard hints and link destinations without wrapping contextual schemas', async (context) => {
    const page = await renderEntries(context, [
        {
            ...entry('Customer', 'Ada', {
                inlineLabel: true,
                alignment: 'end',
                url: '/customers/42',
                openUrlInNewTab: true,
                tooltip: 'View profile',
            }),
            schema: [
                {
                    type: 'slot',
                    props: { slot: 'afterContent' },
                    schema: [entry('Team', 'Writers', { url: '/teams/1' })],
                },
            ],
        },
        entry('Invoices', 0, { hiddenLabel: true, tooltip: 'Unpaid invoices' }),
        entry('Active', false),
        entry('Notes', '<button>Draft</button>', {
            url: 'data:text/plain,notes',
        }),
        entry('Empty', null, {
            placeholder: null,
            url: '/empty',
            tooltip: 'No value',
        }),
    ])
    const customer = page.getByRole('group', { name: 'Customer' })
    const profile = customer.getByRole('link', { name: 'Ada' })
    await expect(profile).toHaveAttribute('href', '/customers/42')
    await expect(profile).toHaveAttribute('target', '_blank')
    await expect(profile).toHaveAttribute('rel', /noopener/)
    await expect(profile).toHaveAccessibleDescription('View profile')
    await expect(
        customer.getByRole('link', { name: 'Writers' }),
    ).toHaveAttribute('href', '/teams/1')
    await expect(page.getByRole('link')).toHaveCount(2)
    await expect(page.getByRole('button')).toHaveCount(0)
    await expect(page.getByText('<button>Draft</button>')).toBeVisible()
    await expect(page.getByText('false', { exact: true })).toBeVisible()
    await expect(page.getByText('Unknown')).toHaveCount(0)
    const invoices = page.getByRole('group', { name: 'Invoices' })
    await expect(invoices.getByText('Invoices', { exact: true })).toHaveCount(0)
    const count = invoices.getByText('0', { exact: true })
    await count.hover()
    await expect(page.getByRole('tooltip')).toHaveText('Unpaid invoices')
    await page.mouse.move(0, 0)
    await page.keyboard.press('Tab')
    await expect(profile).toBeFocused()
    await expect(page.getByRole('tooltip')).toHaveText('View profile')
    await page.keyboard.press('Escape')
    await expect(page.getByRole('tooltip')).toHaveCount(0)
    await expect(profile).toBeFocused()
    await page.keyboard.press('Tab')
    await page.keyboard.press('Tab')
    await expect(count).toBeFocused()
    await expect(count).toHaveAccessibleDescription('Unpaid invoices')
})

test('entries keep all eight slots in reading order and an accessible placeholder link in RTL', async (context) => {
    const slots = [
        'aboveLabel',
        'beforeLabel',
        'afterLabel',
        'belowLabel',
        'aboveContent',
        'beforeContent',
        'afterContent',
        'belowContent',
    ]
    const text = (content) => ({ type: 'text', props: { content } })
    const page = await renderEntries(context, [
        {
            ...entry('Manager', null, {
                placeholder: 'Assign',
                inlineLabel: true,
                url: '/assign',
                alignment: 'end',
                tooltip: 'Choose a manager',
            }),
            schema: [
                text('Details'),
                ...slots.toReversed().map((slot) => ({
                    type: 'slot',
                    props: { slot },
                    schema: [text(slot)],
                })),
            ],
        },
        entry('Account', 'Acme', { hiddenLabel: true }),
        entry('Phone', null),
    ])
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    const manager = page.getByRole('group', { name: 'Manager' })
    const link = manager.getByRole('link', { name: 'Assign' })
    const label = manager.getByText('Manager', { exact: true })
    await expect(manager.getByRole('paragraph').or(label).or(link)).toHaveText([
        'aboveLabel',
        'beforeLabel',
        'Manager',
        'afterLabel',
        'belowLabel',
        'aboveContent',
        'beforeContent',
        'Assign',
        'afterContent',
        'belowContent',
        'Details',
    ])
    assert.ok((await label.boundingBox()).x > (await link.boundingBox()).x)
    await page.keyboard.press('Tab')
    await expect(link).toBeFocused()
    await expect(link).toHaveAccessibleDescription('Choose a manager')
    await expect(page.getByRole('tooltip')).toBeVisible()
    await page.addScriptTag({ content: axe.source })
    for (const dark of [false, true]) {
        await page.evaluate((dark) => {
            document.documentElement.classList.toggle('dark', dark)
        }, dark)
        const violations = await page.evaluate(async () =>
            (await window.axe.run()).violations.map(({ id, nodes }) => ({
                id,
                failures: nodes.map((node) => node.failureSummary),
            })),
        )
        assert.deepEqual(violations, [])
    }
    await page.route('http://filament.test/assign', (route) =>
        route.fulfill({ body: 'Choose a manager' }),
    )
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL('http://filament.test/assign')
})

test('entries preview the current field without a request or a second submitted value', async (context) => {
    const rating = { state: 'review.rating' }
    const page = await renderEntries(context, [
        {
            type: 'form',
            key: 'edit',
            props: {
                state: { 'review.rating': '3' },
                submitActionLabel: 'Save',
            },
            schema: [
                {
                    type: 'text-input',
                    key: 'edit.rating',
                    props: {
                        name: 'review.rating',
                        label: 'Rating',
                        type: 'text',
                        live: null,
                    },
                },
                entry('Original', '3'),
                {
                    ...entry('Preview', '3'),
                    expressions: {
                        value: { entryValue: [rating, { value: null }] },
                    },
                },
                {
                    ...entry('Score', '3', { maximum: 5 }),
                    type: 'score',
                    expressions: {
                        value: { entryValue: [rating, { value: 0 }] },
                    },
                },
                {
                    ...entry('Verdict', 'Review'),
                    expressions: {
                        value: {
                            entryValue: [
                                {
                                    if: [
                                        { gt: [rating, { value: 3 }] },
                                        { value: 'Approved' },
                                        { value: null },
                                    ],
                                },
                                {
                                    if: [
                                        { filled: rating },
                                        { value: 'Review' },
                                        { value: null },
                                    ],
                                },
                            ],
                        },
                    },
                },
            ],
        },
    ])
    const requests = []
    page.on('request', (request) => requests.push(request))
    const input = page.getByRole('textbox', { name: 'Rating' })
    const preview = page.getByRole('group', { name: 'Preview' })
    const score = page.getByRole('group', { name: 'Score' })
    const verdict = page.getByRole('group', { name: 'Verdict' })
    await expect(verdict).toContainText('Review')
    await input.fill('   ')
    await expect(preview).toContainText('Unknown')
    await expect(score).toContainText('0 / 5')
    await expect(verdict).toContainText('Unknown')
    await input.fill('2')
    await expect(verdict).toContainText('Review')
    await input.fill('4')
    await expect(preview).toContainText('4')
    await expect(score).toContainText('4 / 5')
    await expect(verdict).toContainText('Approved')
    await expect(page.getByRole('group', { name: 'Original' })).toContainText(
        '3',
    )
    await expect(input).toBeFocused()
    assert.equal(requests.length, 0)
    const submission = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual((await submission).postDataJSON().state, {
        'review.rating': '4',
    })
})

test('live and custom entry updates keep focus and unsent edits in the entry body', async (context) => {
    const summary = (value) => ({
        ...entry('Location', value),
        type: 'summary',
        key: 'edit.summary',
        schema: [
            {
                type: 'text-input',
                key: 'edit.summary.note',
                props: {
                    name: 'note',
                    label: 'Note',
                    type: 'text',
                    live: null,
                },
            },
        ],
    })
    const page = await renderEntries(context, [
        {
            type: 'form',
            key: 'edit',
            props: {
                state: { city: 'Bath', note: '' },
                submitActionLabel: 'Save',
            },
            schema: [
                {
                    type: 'text-input',
                    key: 'edit.city',
                    props: {
                        name: 'city',
                        label: 'City',
                        type: 'text',
                        live: { onBlur: true, debounce: null },
                    },
                },
                summary('Bath'),
            ],
        },
    ])
    const release = Promise.withResolvers()
    await page.route('http://filament.test/', async (route) => {
        await release.promise
        await route.fulfill({
            json: { result: null, nodes: { 'edit.summary': summary('York') } },
        })
    })
    const update = page.waitForRequest((request) => request.method() === 'POST')
    await page.getByRole('textbox', { name: 'City' }).fill('York')
    await page.keyboard.press('Tab')
    const note = page.getByRole('textbox', { name: 'Note' })
    await expect(note).toBeFocused()
    const request = (await update).postDataJSON()
    assert.equal(request.method, 'afterStateUpdated')
    assert.deepEqual(request.state, { city: 'York', note: '' })
    await note.fill('Draft')
    release.resolve()
    const location = page.getByRole('group', { name: 'Location' })
    await expect(location.getByText('York')).toBeVisible()
    await expect(note).toBeFocused()
    await expect(note).toHaveValue('Draft')
    await page.route('http://filament.test/', (route) =>
        route.fulfill({
            json: {
                result: null,
                nodes: { 'edit.summary': summary('York: Draft') },
            },
        }),
    )
    const write = page.waitForRequest((request) => request.method() === 'POST')
    const refresh = location.getByRole('button', { name: 'Refresh' })
    await refresh.click()
    const body = (await write).postDataJSON()
    assert.equal(body.component, 'edit.summary')
    assert.equal(body.method, 'refresh')
    assert.deepEqual(body.state, { city: 'York', note: 'Draft' })
    assert.deepEqual(body.updated, ['note'])
    await expect(location.getByText('York: Draft')).toBeVisible()
    await expect(refresh).toBeFocused()
})

test('custom entries share slots and placeholders, follow form expressions and submit no value', async (context) => {
    const approved = { eq: [{ state: 'status' }, { value: 'approved' }] }
    const page = await renderEntries(context, [
        {
            type: 'form',
            key: 'edit',
            props: { state: { status: 'draft' }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'text-input',
                    key: 'edit.status',
                    props: {
                        name: 'status',
                        label: 'Status',
                        type: 'text',
                        live: null,
                    },
                },
                {
                    ...entry('Rating', 4, { maximum: 5 }),
                    type: 'score',
                    expressions: {
                        openUrlInNewTab: {
                            eq: [{ state: 'status' }, { value: 'review' }],
                        },
                        label: {
                            if: [
                                approved,
                                { value: 'Final rating' },
                                { value: 'Rating' },
                            ],
                        },
                        url: {
                            if: [
                                approved,
                                { value: 'javascript:void(0)' },
                                { value: '/review' },
                            ],
                        },
                    },
                    schema: [
                        {
                            type: 'slot',
                            props: { slot: 'belowLabel' },
                            schema: [entry('Reviewer', 'Ada')],
                        },
                        {
                            ...entry('Second rating', null, { maximum: 10 }),
                            type: 'score',
                            hiddenWhen: approved,
                        },
                    ],
                },
            ],
        },
    ])
    const rating = page.getByRole('group', { name: 'Rating', exact: true })
    await expect(rating.getByRole('link')).toHaveText('4 / 5')
    await expect(rating.getByText('Ada')).toBeVisible()
    await expect(rating.getByText('Unknown', { exact: true })).toBeVisible()
    const status = page.getByRole('textbox', { name: 'Status' })
    await expect(rating.getByRole('link')).not.toHaveAttribute('target')
    await status.fill('review')
    await expect(rating.getByRole('link')).toHaveAttribute('target', '_blank')
    await page
        .context()
        .route('http://filament.test/review', (route) =>
            route.fulfill({
                contentType: 'text/html',
                body: '<title>Review</title>',
            }),
        )
    const popup = page.waitForEvent('popup')
    await rating.getByRole('link').click()
    const review = await popup
    await expect(review).toHaveURL('http://filament.test/review')
    assert.equal(await review.evaluate(() => window.opener), null)
    await review.close()
    await status.fill('approved')
    await expect(
        page.getByRole('group', { name: 'Final rating' }),
    ).toContainText('4 / 5')
    await expect(page.getByRole('link')).toHaveCount(0)
    await expect(page.getByText('Unknown')).toHaveCount(0)
    const submission = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual((await submission).postDataJSON().state, {
        status: 'approved',
    })
})
