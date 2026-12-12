import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

function entry(label, value, settings = {}) {
    return {
        type: 'entry',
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
    const page = await browser.newPage()
    await page.route('http://filament.test/', (route) =>
        route.request().method() === 'POST'
            ? route.fulfill({ json: { result: null } })
            : route.fulfill({
                  contentType: 'text/html',
                  body: '<!doctype html><html lang="en"><title>Entries</title><body><div id="root"></div></body></html>',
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

test('`Entry` preserves accessible labels, keyboard hints and link destinations without wrapping contextual schemas', async (context) => {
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
        entry('Empty', '', { url: '/empty', tooltip: 'No value' }),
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
    await page.getByRole('textbox', { name: 'Status' }).fill('approved')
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
