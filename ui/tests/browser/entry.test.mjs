import axe from 'axe-core'
import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

import { addTheme } from './fixtures/accessibility.mjs'
import { heroiconPath } from './fixtures/icon.mjs'

function entry(label, state, settings = {}) {
    return {
        type: 'text-entry',
        props: {
            label,
            state,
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

async function renderEntries(context, schema, { secure = false } = {}) {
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
    const page = await browser.newPage({
        reducedMotion: 'reduce',
        permissions: secure ? ['clipboard-read', 'clipboard-write'] : [],
    })
    const url = `${secure ? 'https' : 'http'}://filament.test/`
    await page.route(url, (route) =>
        route.request().method() === 'POST'
            ? route.fulfill({ json: { result: null } })
            : route.fulfill({
                  contentType: 'text/html',
                  body: '<!doctype html><html lang="en"><title>Entries</title><body><header><h1>Entries</h1></header><div id="root"></div></body></html>',
              }),
    )
    await page.goto(url)
    await page.evaluate((schema) => {
        window.exampleSchema = schema
    }, schema)
    await addTheme(page)
    await page.addScriptTag({ content: bundle.outputFiles[0].text })
    return page
}

function color(label, state, settings) {
    return { ...entry(label, state, settings), type: 'color-entry' }
}

test('`ColorEntry` paints literal colors and names swatches without exposing unsafe CSS', async (context) => {
    const page = await renderEntries(context, [
        color('Palette', null, {
            items: [
                { state: '#036' },
                { state: 'hsl(120 100% 50%)', tooltip: 'Grass' },
                { state: 'var(--fi-primary)', tooltip: 'Primary' },
                { state: 'rgb(1, 2, 3)' },
                { state: 'rgba(4, 5, 6, 0.5)' },
                { state: null, copyable: true },
                { state: ' ', copyable: true },
            ],
        }),
        color('Unsafe', null, {
            items: [
                'red;position:fixed',
                'url(/asset)',
                'var(--fi-primary)',
                'rgb(var(--channel) 0 0)',
            ].map((state) => ({ state })),
        }),
        color('Empty', null, {
            emptyTooltip: 'Not configured',
            copyable: true,
        }),
    ])
    for (const [name, background] of [
        ['#036', 'rgb(0, 51, 102)'],
        ['hsl(120 100% 50%)', 'rgb(0, 255, 0)'],
        ['rgb(1, 2, 3)', 'rgb(1, 2, 3)'],
        ['rgba(4, 5, 6, 0.5)', 'rgba(4, 5, 6, 0.5)'],
    ]) {
        await expect(page.getByRole('img', { name })).toHaveCSS(
            'background-color',
            background,
        )
    }
    const unsafe = page.getByRole('group', { name: 'Unsafe' })
    await expect(unsafe.locator('.fi-in-color-item')).toHaveCount(4)
    await expect(unsafe.locator('[style], [role="img"]')).toHaveCount(0)
    await expect(page.getByRole('button')).toHaveCount(0)
    // The tooltip describes a painted swatch, and names one it can't paint.
    await expect(page.getByRole('img', { name: 'Grass' })).toHaveCount(0)
    await expect(
        page.getByRole('img', { name: 'Primary' }),
    ).not.toHaveAttribute('style')
    await page.keyboard.press('Tab')
    await expect(page.getByRole('tooltip')).toHaveText('Grass')
    await expect(
        page.getByRole('img', { name: 'hsl(120 100% 50%)' }),
    ).toHaveAccessibleDescription('Grass')
    await page.keyboard.press('Tab')
    await expect(page.getByRole('tooltip')).toHaveText('Primary')
    await page.keyboard.press('Tab')
    await expect(page.getByRole('tooltip')).toHaveText('Not configured')
})

test('`ColorEntry` copies each value with keyboard feedback and keeps linked swatches inside one control', async (context) => {
    const page = await renderEntries(
        context,
        [
            color('Palette', null, {
                items: [
                    {
                        state: '#abc',
                        copyable: true,
                        copyableState: 'Sky',
                        copyMessage: 'Sky copied',
                        tooltip: 'Sky blue',
                    },
                    { state: '#def', copyable: true },
                ],
            }),
            color('Website', 'red;position:fixed', {
                copyable: true,
                tooltip: 'Website color',
                url: '#site',
            }),
            color('Contact', 'var(--brand)', {
                copyable: true,
                url: 'mailto:help@example.org',
            }),
            color('Invalid URL', '#111', { url: 'javascript:alert(1)' }),
        ],
        { secure: true },
    )
    const clipboard = () => page.evaluate(() => navigator.clipboard.readText())
    const first = page.getByRole('button', { name: 'Copy #abc' })
    await first.press('Enter')
    await expect.poll(clipboard).toBe('Sky')
    await expect(page.getByRole('tooltip')).toHaveText('Sky copied')
    await expect(page.getByRole('status').first()).toHaveText('Sky copied')
    await expect(page.getByRole('status').first()).toBeEmpty()
    await page.getByRole('button', { name: 'Copy #def' }).press('Space')
    await expect.poll(clipboard).toBe('#def')
    const link = page.getByRole('link', { name: 'Website', exact: true })
    await expect(link.getByRole('button')).toHaveCount(0)
    await link.locator('.fi-in-color-item').click()
    await expect.poll(clipboard).toBe('red;position:fixed')
    await expect(page).toHaveURL(/#site$/)
    await expect(page.getByRole('link', { name: 'Contact' })).toHaveAttribute(
        'href',
        'mailto:help@example.org',
    )
    await expect(page.getByRole('link')).toHaveCount(2)
})

test('`ColorEntry` clears copy errors when the preview changes', async (context) => {
    const page = await renderEntries(context, [
        {
            type: 'form',
            key: 'edit',
            props: { state: { accent: '#123456' }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'text-input',
                    key: 'edit.accent',
                    props: { name: 'accent', label: 'Accent', type: 'text' },
                },
                {
                    ...color('Brand', '#123456', { copyable: true }),
                    expressions: {
                        state: {
                            entryState: [{ state: 'accent' }, { value: null }],
                        },
                    },
                },
            ],
        },
    ])
    const feedback = page
        .getByRole('group', { name: 'Brand' })
        .getByRole('status')
    await page.getByRole('button', { name: 'Copy #123456' }).click()
    await expect(page.getByRole('tooltip')).toContainText('Could not copy')
    await expect(feedback).toContainText('Could not copy')
    await page.getByRole('textbox', { name: 'Accent' }).fill('#def')
    await expect(page.getByRole('button', { name: 'Copy #def' })).toBeVisible()
    await expect(feedback).toBeEmpty()
})

test('`ColorEntry` fits the palette on one line when wrapping is off', async (context) => {
    const items = Array.from({ length: 10 }, () => ({ state: '#036' }))
    const page = await renderEntries(context, [
        color('Wrapped', null, { items }),
        color('Single row', null, { items, wrap: false }),
    ])
    await page.setViewportSize({ width: 220, height: 500 })
    const rows = page.getByRole('group', { name: 'Wrapped' }).getByRole('img')
    const row = page.getByRole('group', { name: 'Single row' }).getByRole('img')
    const first = await row.first().boundingBox()
    const last = await row.last().boundingBox()
    assert.equal(first.y, last.y)
    assert.ok(last.x + last.width <= 220)
    assert.ok(
        (await rows.last().boundingBox()).y >
            (await rows.first().boundingBox()).y,
    )
})

test('`IconEntry` names each status and keeps false and hidden icons distinct from an empty value', async (context) => {
    const icon = (label, state, settings) => ({
        ...entry(label, state, settings),
        type: 'icon-entry',
    })
    const page = await renderEntries(context, [
        icon('Checks', null, {
            listWithLineBreaks: true,
            items: [
                { state: true, boolean: true },
                { state: '0', boolean: true },
                { state: false, boolean: true, falseIcon: false },
                { state: 'Scheduled', icon: 'heroicon-clock' },
            ],
        }),
        icon('Blank fallback', true, { boolean: true, trueIcon: ' ' }),
        icon('Paid', false, {
            boolean: true,
            falseColor: 'warning',
            falseIcon: 'heroicon-clock',
            tooltip: 'Awaiting payment',
            url: '/payment',
            size: 'sm',
        }),
        icon('Delivered', null, { boolean: true }),
        icon('Hidden', false, { boolean: false }),
    ])
    const checks = page.getByRole('group', { name: 'Checks' })
    await expect(checks.getByRole('img')).toHaveCount(3)
    const yes = checks.getByRole('img', { name: 'Yes' })
    const no = checks.getByRole('img', { name: 'No' })
    await expect(yes.locator('path')).toHaveAttribute(
        'd',
        heroiconPath('24/outline/check-circle'),
    )
    await expect(no.locator('path')).toHaveAttribute(
        'd',
        heroiconPath('24/outline/x-circle'),
    )
    await expect(yes.locator('svg')).toHaveCSS('width', '24px')
    await expect(yes).toHaveClass(/fi-color-success/)
    await expect(no).toHaveClass(/fi-color-danger/)
    await expect(checks.getByRole('img', { name: 'Scheduled' })).toHaveClass(
        /fi-color-gray/,
    )
    await expect(
        page
            .getByRole('group', { name: 'Blank fallback' })
            .getByRole('img', { name: 'Yes' })
            .locator('path'),
    ).toHaveAttribute('d', heroiconPath('24/outline/check-circle'))
    await expect(checks.locator('.fi-in-icon')).toHaveCSS(
        'flex-direction',
        'column',
    )
    await expect(page.getByText('Unknown')).toHaveCount(1)
    await expect(page.getByRole('group', { name: 'Delivered' })).toContainText(
        'Unknown',
    )
    await expect(page.locator('button, input, [tabindex="0"]')).toHaveCount(0)
    const link = page.getByRole('link', { name: 'Awaiting payment' })
    await expect(link).toHaveAttribute('href', '/payment')
    await expect(link.getByRole('img')).toHaveCount(0)
    await expect(link.locator('.fi-sc-icon')).toHaveClass(/fi-color-warning/)
    await expect(link.locator('svg')).toHaveCSS('width', '16px')
    await page.keyboard.press('Tab')
    await expect(link).toBeFocused()
    await expect(page.getByRole('tooltip')).toHaveText('Awaiting payment')
    await expect(link).toHaveAccessibleDescription('')
})

test('`IconEntry` aligns wrapped rows and different-sized stacked icons in both directions', async (context) => {
    const alignments = ['start', 'center', 'end', 'left', 'right']
    const items = ['lg', 'lg', 'sm'].map((size) => ({
        state: true,
        boolean: true,
        size,
    }))
    const page = await renderEntries(
        context,
        alignments.flatMap((alignment) =>
            [false, true].map((listWithLineBreaks) => ({
                ...entry(alignment, null, {
                    alignment,
                    listWithLineBreaks,
                    items,
                }),
                type: 'icon-entry',
            })),
        ),
    )
    // Only the first two icons fit on the first row.
    await page.addStyleTag({ content: '.fi-in-entry { width: 4rem }' })
    const groups = page.getByRole('group')
    await expect(groups).toHaveCount(alignments.length * 2)
    for (const direction of ['ltr', 'rtl']) {
        await page.evaluate(
            (dir) => (document.documentElement.dir = dir),
            direction,
        )
        const start = direction === 'ltr' ? 0 : 1
        const positions = {
            start,
            center: 0.5,
            end: 1 - start,
            left: 0,
            right: 1,
        }
        for (const group of await groups.all()) {
            const alignment = await group.getAttribute('aria-label')
            const icons = group.getByRole('img')
            const bounds = await group.boundingBox()
            const first = await icons.first().boundingBox()
            const last = await icons.last().boundingBox()
            assert.ok(last.y > first.y)
            assert.equal(
                last.x - bounds.x,
                (bounds.width - last.width) * positions[alignment],
                `${direction} ${alignment}`,
            )
        }
    }
})

test('entry views keep their styling, while stored HTML and Markdown cannot supply it', async (context) => {
    const html = `<div class="paid"><strong>Paid</strong><img src="/receipt.png" alt="Receipt" onerror="alert(1)"></div>
        <a href="tel:123">Call</a><a href="javascript:alert(1)">Unsafe</a><script>ignored()</script>`
    const page = await renderEntries(context, [
        entry('View', null, { items: [{ text: { html, plain: 'Paid' } }] }),
        entry('Stored', html, { html: true }),
        entry('Formatted string', null, {
            richContent: true,
            items: [{ text: html }],
        }),
        entry('Citation', null, {
            richContent: true,
            items: [
                {
                    text: {
                        html: '<cite class="reference" data-ref="ABC/123&quot; onmouseover=&quot;attack()">Source</cite>',
                        plain: 'Source',
                    },
                },
            ],
        }),
        entry(
            'Steps',
            '4. Prepare\n5. Publish\n\n- [x] Reviewed\n- [ ] Approved\n\n![Map of exits](/exits.png)\n\n<span class="paid">Note</span>',
            { markdown: true },
        ),
        entry('Contact', 'Email', { url: 'mailto:help@example.org' }),
    ])
    const view = page.getByRole('group', { name: 'View' })
    await expect(view.locator('.paid strong')).toHaveText('Paid')
    await expect(view.getByRole('img', { name: 'Receipt' })).toHaveAttribute(
        'src',
        '/receipt.png',
    )
    await expect(
        page.locator(
            '.fi-in-text-html [onerror], .fi-in-text-html script, a[href^="javascript:"]',
        ),
    ).toHaveCount(0)
    await expect(page.locator('.paid')).toHaveCount(1)
    await expect(page.locator('.fi-in-text-html img')).toHaveCount(1)
    const reference = page.locator('cite.reference')
    await expect(reference).toHaveAttribute(
        'data-ref',
        'ABC/123" onmouseover="attack()',
    )
    await expect(reference).not.toHaveAttribute('onmouseover')
    await expect(view.getByRole('link', { name: 'Call' })).toHaveAttribute(
        'href',
        'tel:123',
    )
    await expect(page.getByRole('link', { name: 'Email' })).toHaveAttribute(
        'href',
        'mailto:help@example.org',
    )
    const steps = page.getByRole('group', { name: 'Steps' })
    await expect(steps.locator('ol')).toHaveAttribute('start', '4')
    await expect(steps.locator('ul li')).toHaveText([
        '[x] Reviewed',
        '[ ] Approved',
    ])
    await expect(steps).toContainText('Map of exits')
    await expect(steps.locator('input')).toHaveCount(0)
})

test('`TextEntry` only keeps editor formatting for rich content and discards unrelated styles', async (context) => {
    const markup = `
        <div class="grid-layout" data-cols="3" data-from-breakpoint="default" style="position:fixed">
            <div class="grid-layout-col" data-col-span="2"><p style="text-align: center; opacity: 0">
                <span class="color" data-color="ocean" style="--color:#0369a1;--dark-color:#7dd3fc;display:none">News</span>
                <span class="color" data-color="fake" style="--color:var(--secret);--dark-color:red">Today</span>
            </p></div>
            <div class="grid-layout-col" data-col-span="1"><details><summary>More</summary><p><mark>Extra</mark></p></details></div>
        </div>
        <aside class="notice" data-kind="tip">Press <kbd>Enter</kbd></aside>
        <p>See <a href="/coast"><img src="/preview?id=7" alt="Coast" width="321" srcset="/other" onerror="alert(1)"></a>.</p>
        <img src="data:image/png;base64,AA==" alt="Missing">
        <table><tr><td colspan="2" data-colwidth="120,80">Total</td></tr></table>
        <a href="/schedule" target="_blank">Schedule</a><a href="javascript:alert(1)">Unsafe</a>`
    const page = await renderEntries(context, [
        entry('Divider', '<hr>', { richContent: true }),
        entry('Decoration', '<img src="/background" alt="">', {
            richContent: true,
        }),
        entry('Post', markup, { richContent: true }),
        entry(
            'Topics',
            '<span class="color" data-color="ocean" style="--color:#0369a1;--dark-color:#7dd3fc">Travel</span>',
            { richContent: true, bulleted: true },
        ),
        entry('Caption', markup, { html: true, prose: true }),
    ])
    await expect(page.getByRole('separator')).toBeVisible()
    await expect(page.getByRole('listitem').getByText('Travel')).toHaveCSS(
        'color',
        'rgb(3, 105, 161)',
    )
    const post = page
        .locator('.fi-in-text-html')
        .filter({ has: page.locator('aside') })
    const caption = page.locator('.fi-in-text-html').last()
    await expect(page.locator('img[alt=""]')).toHaveAttribute(
        'src',
        '/background',
    )
    await expect(post.locator('img')).toHaveCount(1)
    await expect(post.getByRole('link', { name: 'Coast' })).toHaveAttribute(
        'href',
        '/coast',
    )
    const image = post.getByRole('img', { name: 'Coast' })
    await expect(image).toHaveAttribute('src', '/preview?id=7')
    await expect(image).toHaveAttribute('width', '321')
    await expect(image).not.toHaveAttribute('srcset')
    await expect(image).not.toHaveAttribute('onerror')
    await expect(post).toContainText('Missing')
    await expect(caption.locator('img')).toHaveCount(0)
    await expect(post.locator('aside kbd')).toHaveText('Enter')
    await expect(post.locator('aside')).not.toHaveAttribute('data-kind')
    await expect(post.locator('aside')).not.toHaveAttribute('class')
    await expect(post.locator('.grid-layout')).toHaveCSS('display', 'grid')
    await expect(post.locator('p').first()).toHaveCSS('text-align', 'center')
    await expect(post.getByText('News')).toHaveCSS('color', 'rgb(3, 105, 161)')
    await expect(post.getByText('Today')).not.toHaveAttribute('style')
    await expect(
        post.locator('[style*=opacity], [style*=position], [style*=display]'),
    ).toHaveCount(0)
    await expect(post.getByRole('link', { name: 'Schedule' })).toHaveAttribute(
        'rel',
        'noopener noreferrer',
    )
    await expect(post.locator('td')).toHaveAttribute('colspan', '2')
    await expect(post.locator('td')).toHaveAttribute('style', /width: 200px/)
    await post.locator('summary').click()
    await expect(post.locator('mark')).toBeVisible()
    await expect(
        caption.locator('[class], [style], [target], [colspan], details, mark'),
    ).toHaveCount(0)
    await expect(caption).toContainText('Extra')
})

test('`TextEntry` names and copies the displayed plain value, including formatted custom entries', async (context) => {
    const page = await renderEntries(
        context,
        [
            entry('Title', '**A & B** [guide](/guide)', {
                copyable: true,
                markdown: true,
            }),
            entry('Author', null, {
                copyable: true,
                markdown: true,
                items: [
                    {
                        prefix: 'By ',
                        text: {
                            html: '<strong>**Ada**</strong><br>Lee',
                            plain: 'Unused',
                        },
                        suffix: '!',
                        copyableState: 'ID:42',
                    },
                ],
            }),
            entry('Summary', '<p>One</p><p>Two</p>', {
                html: true,
                copyable: true,
            }),
            entry('Website', '<a href="/nested">Read</a>', {
                html: true,
                url: '/outer',
            }),
            entry('Links', '[Guide](/guide)', { markdown: true }),
            entry('Empty', '<p><br></p>', { html: true, copyable: true }),
            entry('Limited', null, {
                html: true,
                items: [{ text: '<br>' }],
                moreListItemsCount: 1,
            }),
            entry('Labels', null, {
                html: true,
                items: [
                    { text: '<b>A</b>' },
                    { text: '<br>' },
                    { text: '<b>B</b>' },
                ],
            }),
            entry('Products', null, {
                html: true,
                bulleted: true,
                limitList: 2,
                items: [{ text: 'A' }, { text: '<br>' }, { text: 'B' }],
            }),
            {
                ...entry('Total', null, {
                    copyable: true,
                    items: [
                        {
                            text: '1234.500',
                            numberLocale: 'de-DE',
                            currency: 'EUR',
                        },
                        { text: '9007199254740993', numberLocale: 'en-IN' },
                        {
                            text: '0.00',
                            numberLocale: 'bad_locale',
                            currency: 'USD',
                        },
                    ],
                }),
                type: 'summary',
                key: 'total',
            },
        ],
        { secure: true },
    )

    await expect(page.getByRole('link')).toHaveCount(2)
    await expect(
        page.getByRole('group', { name: 'Empty' }).getByRole('button'),
    ).toHaveCount(0)
    await expect(page.getByRole('group', { name: 'Empty' })).toContainText(
        'Unknown',
    )
    await expect(
        page
            .getByRole('group', { name: 'Limited' })
            .locator('.fi-in-entry-content'),
    ).toHaveText('1 more')
    await expect(page.getByRole('group', { name: 'Labels' })).toContainText(
        'A, B',
    )
    const products = page.getByRole('group', { name: 'Products' })
    await expect(products.getByRole('listitem')).toHaveText(['A', 'B'])
    await expect(products.getByRole('button')).toHaveCount(0)
    await expect(page.getByRole('link', { name: 'Read' })).toHaveAttribute(
        'href',
        '/outer',
    )
    await expect(page.getByRole('link', { name: 'Guide' })).toHaveAttribute(
        'href',
        '/guide',
    )
    for (const [label, copied] of [
        ['A & B guide', 'A & B guide'],
        ['By **Ada** Lee!', 'ID:42'],
        ['One Two', 'One Two'],
        ['1.234,500 €', '1.234,500\u00a0€'],
        ['9,00,71,99,25,47,40,993', '9,00,71,99,25,47,40,993'],
        ['USD 0.00', 'USD 0.00'],
    ]) {
        const button = page.getByRole('button', {
            name: `Copy ${label}`,
            exact: true,
        })
        await button.press('Enter')
        await expect
            .poll(() => page.evaluate(() => navigator.clipboard.readText()))
            .toBe(copied)
        await expect(button).toBeFocused()
    }
})

test('`TextEntry` clamps long values without clipping the copy confirmation or name', async (context) => {
    const items = Array.from({ length: 12 }, (_, index) => ({
        text: `Product ${index}`,
    }))
    const description =
        'A long product description with several lines of text. '
            .repeat(10)
            .trim()
    const page = await renderEntries(
        context,
        [
            entry('Title', 'Running shoes'),
            entry('Description', description, { lineClamp: 2, copyable: true }),
            entry('Notes', description, { wrap: false, tooltip: description }),
            entry('Details', description, { lineClamp: 3 }),
            entry('Orders', null, { items, lineClamp: 1, copyable: true }),
            entry('Returns', null, { items, wrap: false }),
        ],
        { secure: true },
    )
    await page.setViewportSize({ width: 390, height: 640 })
    const button = page.getByRole('button', { name: `Copy ${description}` })
    await button.press('Enter')
    await expect
        .poll(() => page.evaluate(() => navigator.clipboard.readText()))
        .toBe(description)
    const lines = (label) =>
        page
            .getByRole('group', { name: label })
            .locator('.fi-in-text')
            .evaluate(
                (element) =>
                    element.offsetHeight /
                    parseFloat(getComputedStyle(element).lineHeight),
            )
    expect(await lines('Description')).toBe(2)
    await expect(page.getByRole('tooltip')).toBeInViewport({ ratio: 1 })
    expect(await lines('Notes')).toBe(1)
    expect(await lines('Details')).toBe(3)
    expect(await lines('Orders')).toBe(1)
    expect(await lines('Returns')).toBe(1)
    await page.keyboard.press('Tab')
    await expect(
        page.getByRole('tooltip').filter({ hasText: description }),
    ).toBeVisible()
    await page.getByRole('button', { name: 'Copy Product 11' }).press('Enter')
    await expect(
        page.getByRole('tooltip').filter({ hasText: 'Copied' }).last(),
    ).toBeInViewport({ ratio: 1 })
})

test('`TextEntry` anchors copy feedback above the value', async (context) => {
    const page = await renderEntries(context, [
        entry('Customer', 'Ada Lovelace'),
        entry('Reference', 'INV-123', { copyable: true }),
    ])
    const button = page.getByRole('button', { name: 'Copy INV-123' })
    await button.click()
    // The HTTP fixture has no clipboard access.
    const feedback = page.getByRole('tooltip')
    await expect(feedback).toContainText('Could not copy')
    for (const direction of ['ltr', 'rtl']) {
        await page.evaluate(
            (direction) => (document.documentElement.dir = direction),
            direction,
        )
        await expect(feedback).toBeInViewport({ ratio: 1 })
        const box = await feedback.boundingBox()
        expect(box.y + box.height).toBeLessThanOrEqual(
            (await button.boundingBox()).y,
        )
    }
    // The failure message never clears by itself, so it must still close like any tooltip.
    await button.press('Escape')
    await expect(feedback).toBeHidden()
    await button.click()
    await expect(feedback).toContainText('Could not copy')
    await button.blur()
    await page.mouse.move(0, 0)
    await expect(feedback).toBeHidden()
})

test('`TextEntry` keeps physical alignment in RTL for text and badge lists', async (context) => {
    const page = await renderEntries(
        context,
        ['left', 'right'].map((alignment) =>
            entry(alignment, null, {
                alignment,
                badge: true,
                items: [{ text: 'First' }, { text: 'Second' }],
            }),
        ),
    )
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    for (const side of ['left', 'right']) {
        const list = page.getByRole('group', { name: side }).getByRole('list')
        await expect(list).toHaveCSS('text-align', side)
        await expect(list).toHaveCSS('justify-content', side)
    }
})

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
    // The value isolates its text direction, so focus lands on its wrapper.
    const focusable = invoices.locator('[tabindex="0"]', { hasText: /^0$/ })
    await expect(focusable).toBeFocused()
    await expect(focusable).toHaveAccessibleDescription('Unpaid invoices')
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
                emptyTooltip: 'Choose a manager',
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
                    ...entry('Passed', false, { boolean: true }),
                    type: 'icon-entry',
                    expressions: {
                        state: {
                            entryState: [
                                { gt: [rating, { value: 3 }] },
                                { value: null },
                            ],
                        },
                    },
                },
                {
                    ...entry('Preview', '3'),
                    expressions: {
                        state: { entryState: [rating, { value: null }] },
                    },
                },
                {
                    ...entry('Score', '3', { maximum: 5 }),
                    type: 'score',
                    expressions: {
                        state: { entryState: [rating, { value: 0 }] },
                    },
                },
                {
                    ...entry('Verdict', 'Review'),
                    expressions: {
                        state: {
                            entryState: [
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
    const passed = page.getByRole('group', { name: 'Passed' }).getByRole('img')
    await expect(passed).toHaveAccessibleName('No')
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
    await expect(passed).toHaveAccessibleName('Yes')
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

function repeatable(label, schema, settings = {}) {
    return {
        type: 'repeatable-entry',
        props: {
            label,
            hiddenLabel: false,
            inlineLabel: false,
            contained: true,
            placeholder: 'None',
            table: null,
            ...settings,
        },
        schema,
    }
}

function item(key, ...schema) {
    return { type: 'repeatable-item', key, props: {}, schema }
}

test('`RepeatableEntry` lays out nested lists independently, keeping empty hints and named slots outside the items', async (context) => {
    const page = await renderEntries(context, [
        {
            ...repeatable(
                'Teams',
                [
                    {
                        type: 'slot',
                        props: { slot: 'aboveContent' },
                        schema: [entry('Office', 'Bath')],
                    },
                    {
                        ...item(
                            'design',
                            entry('Team', 'Design'),
                            repeatable(
                                'Members',
                                [
                                    item('hidden', {
                                        type: 'text-entry',
                                        hidden: true,
                                        props: {},
                                    }),
                                    item('ada', entry('Member', 'Ada')),
                                    item('grace', entry('Member', 'Grace')),
                                ],
                                { contained: false },
                            ),
                        ),
                        schemaLayout: { columns: { md: 2 } },
                    },
                    item(
                        'sales',
                        entry('Team', 'Sales'),
                        repeatable('Members', []),
                    ),
                ],
                { hiddenLabel: true },
            ),
            schemaLayout: { columns: { lg: 2 } },
        },
    ])
    const teams = page.getByRole('group', { name: 'Teams' })
    await expect(teams.getByText('Teams', { exact: true })).toHaveCount(0)
    await expect(teams.getByText('Bath')).toBeVisible()
    await expect(teams.getByRole('list')).toHaveCount(2)
    await expect(teams.getByRole('listitem')).toHaveCount(4)
    await expect(teams.getByText('None')).toHaveCount(1)
    const design = teams.getByText('Design')
    const sales = teams.getByText('Sales')
    const ada = teams.getByText('Ada')
    await expect(ada).toBeVisible()
    assert.equal((await design.boundingBox()).y, (await sales.boundingBox()).y)
    assert.ok((await ada.boundingBox()).x > (await design.boundingBox()).x)
    await page.setViewportSize({ width: 800, height: 720 })
    assert.ok((await design.boundingBox()).y < (await sales.boundingBox()).y)
    assert.ok((await ada.boundingBox()).x > (await design.boundingBox()).x)
    await page.setViewportSize({ width: 360, height: 720 })
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    assert.ok((await ada.boundingBox()).y > (await design.boundingBox()).y)
    assert.equal(
        await page.evaluate(() => document.documentElement.scrollWidth),
        360,
    )
})

test('repeatable table cells stay under their headers as visibility and unsaved values change', async (context) => {
    const column = (label, settings = {}) => ({
        label,
        alignment: 'start',
        hiddenHeaderLabel: false,
        wrapHeader: false,
        width: null,
        ...settings,
    })
    const draft = { state: 'city' }
    const page = await renderEntries(context, [
        {
            type: 'form',
            key: 'edit',
            props: { state: { city: 'Bath' }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'text-input',
                    key: 'edit.city',
                    props: {
                        name: 'city',
                        label: 'City',
                        type: 'text',
                        live: null,
                    },
                },
                repeatable(
                    'Offices',
                    [
                        item(
                            'hidden',
                            ...Array.from({ length: 3 }, () => ({
                                type: 'text-entry',
                                hidden: true,
                                props: {},
                            })),
                        ),
                        item(
                            'west',
                            { type: 'text-entry', hidden: true, props: {} },
                            {
                                ...entry('Town', 'Bath', { hiddenLabel: true }),
                                expressions: {
                                    state: {
                                        entryState: [draft, { value: null }],
                                    },
                                },
                            },
                            {
                                ...entry('Capacity', 0, { hiddenLabel: true }),
                                hiddenWhen: { eq: [draft, { value: 'York' }] },
                            },
                        ),
                        {
                            type: 'office',
                            key: 'north',
                            props: { region: 'Northern offices' },
                            schema: [
                                entry('Office', 'HQ', { inlineLabel: true }),
                                entry('Town', 'Leeds', { hiddenLabel: true }),
                                { type: 'text', props: { content: '12' } },
                            ],
                        },
                    ],
                    {
                        table: [
                            column('Branch', { hiddenHeaderLabel: true }),
                            column('Town', { wrapHeader: true }),
                            column('Seats', {
                                alignment: 'end',
                                width: '6rem',
                            }),
                        ],
                    },
                ),
                repeatable('Remote', [], {
                    table: [column('Town')],
                    placeholder: 'No remote offices',
                }),
            ],
        },
    ])
    const table = page.getByRole('table', { name: 'Offices' })
    await expect(page.getByRole('table')).toHaveCount(1)
    await expect(
        table.getByRole('row', { name: 'Northern offices' }),
    ).toContainText('Leeds')
    await expect(page.getByText('No remote offices')).toBeVisible()
    await expect(
        table.getByRole('columnheader', { name: 'Branch' }),
    ).toHaveCount(1)
    const cells = table.getByRole('cell')
    await expect(cells).toHaveText(['', 'Bath', '0', 'HQ', 'Leeds', '12'], {
        useInnerText: true,
    })
    await page.addScriptTag({ content: axe.source })
    for (const dark of [false, true]) {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            dark,
        )
        assert.deepEqual(
            await page.evaluate(async () =>
                (await window.axe.run()).violations.map(({ id }) => id),
            ),
            [],
        )
    }
    const input = page.getByRole('textbox', { name: 'City' })
    await input.fill('York')
    await expect(cells).toHaveText(['', 'York', '', 'HQ', 'Leeds', '12'], {
        useInnerText: true,
    })
    await page.locator('#root').evaluate((root) => (root.style.width = '575px'))
    await expect(table.getByRole('columnheader')).toHaveCount(3)
    await expect(cells).toHaveCount(6)
    await expect(cells.nth(4).getByText('Town')).toBeVisible()
    await expect(cells.nth(5).getByText('Seats')).toBeVisible()
    await expect(table.getByText('Office', { exact: true })).toBeVisible()
    await page.locator('#root').evaluate((root) => (root.style.width = '576px'))
    await expect(table.getByRole('columnheader')).toHaveCount(3)
    await expect(cells.nth(5).getByText('Seats')).toBeHidden()
    await expect(table.getByText('Office', { exact: true })).toBeHidden()
    await input.fill('')
    await expect(cells).toHaveText(['', 'Unknown', '0', 'HQ', 'Leeds', '12'], {
        useInnerText: true,
    })
    const submission = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await page.getByRole('button', { name: 'Save' }).click()
    assert.deepEqual((await submission).postDataJSON().state, { city: '' })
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
    await page.context().route('http://filament.test/review', (route) =>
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

test('bullets follow local edits in both directions without overriding explicit line breaks', async (context) => {
    const authors = (label, listWithLineBreaks) => ({
        ...entry(label, null, {
            items: [{ text: 'Ada' }, { text: 'Grace' }, { text: 'Lin' }],
            listWithLineBreaks,
            limitList: 2,
        }),
        expressions: {
            bulleted: { eq: [{ state: 'layout' }, { value: 'list' }] },
        },
    })
    const page = await renderEntries(context, [
        {
            type: 'form',
            key: 'edit',
            props: { state: { layout: 'inline' }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'text-input',
                    key: 'edit.layout',
                    props: {
                        name: 'layout',
                        label: 'Layout',
                        type: 'text',
                        live: null,
                    },
                },
                authors('Authors', false),
                authors('Reviewers', true),
            ],
        },
    ])
    const layout = page.getByRole('textbox', { name: 'Layout' })
    const inline = page.getByRole('group', { name: 'Authors' })
    const lines = page.getByRole('group', { name: 'Reviewers' })
    await expect(inline).toContainText('Ada, Grace')
    await layout.fill('list')
    await expect(inline.getByRole('listitem')).toHaveCount(2)
    await expect(inline.getByRole('list')).toHaveCSS('list-style-type', 'disc')
    await inline.getByRole('button', { name: 'Show 1 more' }).click()
    await expect(inline.getByRole('listitem')).toHaveCount(3)
    await layout.fill('inline')
    await expect(inline.getByRole('list')).toHaveCount(0)
    await expect(inline).toContainText('Ada, Grace')
    await expect(inline).toContainText('and 1 more')
    await expect(inline.getByText('Lin')).toHaveCount(0)
    await expect(lines.getByRole('listitem')).toHaveCount(2)
    await expect(lines.getByRole('list')).not.toHaveCSS(
        'list-style-type',
        'disc',
    )
})

test('entries show hints, helper text and an empty tooltip, and an action runs from the value', async (context) => {
    const button = (key, label) => ({
        type: 'button',
        key,
        props: {
            label,
            disabled: false,
            trigger: 'button',
            url: null,
            action: { method: 'action', writing: false },
        },
    })
    const page = await renderEntries(context, [
        {
            ...entry('Customer', '<a href="/nested">Ada</a>', {
                html: true,
                hint: 'Public',
                hintIcon: 'heroicon-o-information-circle',
                hintIconTooltip: 'Shown to customers',
                hintColor: 'success',
                helperText: 'Primary contact',
                extraAttributes: { 'data-value': 'customer' },
                extraEntryWrapperAttributes: { 'data-entry': 'customer' },
            }),
            schema: [
                {
                    type: 'slot',
                    key: 'customer.@hintActions',
                    props: { slot: 'hintActions' },
                    schema: [button('customer.@hintActions.copy', 'Copy')],
                },
                {
                    type: 'slot',
                    key: 'customer.@action',
                    props: { slot: 'action' },
                    schema: [button('customer.@action.edit', 'Edit')],
                },
            ],
        },
        {
            ...entry('Profile', null, {
                items: [{ text: 'Grace' }, { text: 'Lin', url: '/people/8' }],
            }),
            schema: [
                {
                    type: 'slot',
                    key: 'profile.@action',
                    props: { slot: 'action' },
                    schema: [
                        {
                            ...button('profile.@action.view', 'View'),
                            props: {
                                ...button('profile.@action.view', 'View').props,
                                url: '/people/7',
                                action: null,
                            },
                        },
                    ],
                },
            ],
        },
        {
            ...entry('Editors', null, {
                items: [
                    { text: 'Jo' },
                    { text: 'Max', url: '/people/9' },
                    { text: 'Sam' },
                ],
                bulleted: true,
            }),
            schema: [
                {
                    type: 'slot',
                    key: 'editors.@action',
                    props: { slot: 'action' },
                    schema: [button('editors.@action.edit', 'Edit')],
                },
            ],
        },
        {
            ...entry('Summary', '## Launch\n\n- Ship\n- Review', {
                markdown: true,
                tooltip: 'Edit the summary',
            }),
            schema: [
                {
                    type: 'slot',
                    key: 'summary.@action',
                    props: { slot: 'action' },
                    schema: [button('summary.@action.edit', 'Edit')],
                },
            ],
        },
        entry('Agenda', '## Kickoff\n\n- Plan', {
            markdown: true,
            copyable: true,
        }),
        entry('Brief', '## Brief\n\n- One', {
            markdown: true,
            url: '/brief',
            wrap: false,
        }),
        entry('Nickname', null, {
            placeholder: 'None',
            tooltip: 'Not shown',
            emptyTooltip: 'No nickname yet',
        }),
        entry('Middle name', null, {
            placeholder: 'None',
            tooltip: 'Not shown',
        }),
    ])
    const customer = page.getByRole('group', { name: 'Customer' })
    await expect(customer).toHaveAttribute('data-entry', 'customer')
    await expect(customer.getByText('Public')).toBeVisible()
    await expect(customer.getByText('Primary contact')).toBeVisible()
    await expect(customer.locator('[data-value="customer"]')).toHaveText('Ada')
    await expect(customer.getByRole('button', { name: 'Copy' })).toBeVisible()
    await expect(customer.getByRole('link')).toHaveCount(0)

    // The value is the action's button, named by the value it shows.
    const value = customer.getByRole('button', { name: 'Ada' })
    const run = page.waitForRequest((request) => request.method() === 'POST')
    await value.click()
    assert.deepEqual(
        (await run).postDataJSON().component,
        'customer.@action.edit',
    )
    await expect(customer.getByRole('button', { name: 'Edit' })).toHaveCount(0)

    // An action that opens a URL links the value instead of showing its own button.
    const profile = page.getByRole('group', { name: 'Profile' })
    await expect(profile.getByRole('link', { name: 'Grace' })).toHaveAttribute(
        'href',
        '/people/7',
    )
    await expect(profile.getByText('View')).toHaveCount(0)
    await expect(profile.getByRole('link', { name: 'Lin' })).toHaveAttribute(
        'href',
        '/people/8',
    )
    const editors = page.getByRole('group', { name: 'Editors' })
    await expect(editors.getByRole('button')).toHaveText(['Jo', 'Sam'])
    await expect(editors.getByRole('link', { name: 'Max' })).toHaveAttribute(
        'href',
        '/people/9',
    )
    const edit = page.waitForRequest((request) => request.method() === 'POST')
    await editors.getByRole('button', { name: 'Sam' }).click()
    assert.equal((await edit).postDataJSON().component, 'editors.@action.edit')

    // A button covers rich content instead of wrapping it, so its heading and list stay readable.
    const summary = page.getByRole('group', { name: 'Summary' })
    const summaryButton = summary.getByRole('button', {
        name: 'Launch Ship Review',
    })
    await expect(summaryButton.locator('h2, ul')).toHaveCount(0)
    await expect(summary.getByRole('heading', { name: 'Launch' })).toBeVisible()
    await expect(summary.getByRole('listitem')).toHaveText(['Ship', 'Review'])
    await expect(summary.getByRole('list')).toHaveCSS('list-style-type', 'disc')
    await summaryButton.focus()
    await expect(summaryButton).toHaveAccessibleDescription('Edit the summary')
    const summaryRun = page.waitForRequest(
        (request) => request.method() === 'POST',
    )
    await summaryButton.click()
    assert.equal(
        (await summaryRun).postDataJSON().component,
        'summary.@action.edit',
    )
    const agenda = page.getByRole('group', { name: 'Agenda' })
    await expect(
        agenda.getByRole('button', { name: 'Copy Kickoff Plan' }).locator('h2'),
    ).toHaveCount(0)
    await expect(agenda.getByRole('heading', { name: 'Kickoff' })).toBeVisible()
    // Truncated content clips itself, so the covering link's focus ring stays visible.
    const brief = page.getByRole('group', { name: 'Brief' })
    await expect(brief.getByRole('link', { name: 'Brief One' })).toBeVisible()
    assert.equal(
        await brief
            .locator('.fi-in-entry-value-ctn')
            .evaluate((element) => getComputedStyle(element).overflow),
        'visible',
    )
    assert.equal(
        await brief
            .locator('.fi-in-entry-value')
            .evaluate((element) => getComputedStyle(element).overflow),
        'hidden',
    )

    const nickname = page
        .getByRole('group', { name: 'Nickname' })
        .getByText('None')
    await nickname.hover()
    await expect(page.getByRole('tooltip')).toHaveText('No nickname yet')

    // As in Classic, an empty entry shows only its empty tooltip, never its `tooltip()`.
    const middleName = page
        .getByRole('group', { name: 'Middle name' })
        .getByText('None')
    await middleName.hover()
    await expect(page.getByRole('tooltip')).toHaveCount(0)
})

test('`KeyValueEntry` pairs each value with its key as plain text, keeping zero and false', async (context) => {
    const keyValue = (label, rows, settings = {}) => ({
        type: 'key-value-entry',
        props: {
            ...entry(label, null).props,
            keyLabel: 'Key',
            valueLabel: 'Value',
            placeholder: 'No entries',
            rows,
            ...settings,
        },
    })
    const page = await renderEntries(context, [
        keyValue('Metadata', [
            { key: '2', value: '<b>bold</b>' },
            { key: '<i>1</i>', value: 0 },
            { key: 'archived', value: false },
            { key: 'notes', value: null },
        ]),
        keyValue('Settings', [{ key: 'theme', value: 'dark' }], {
            keyLabel: 'Setting',
            url: '/settings',
            tooltip: 'Open settings',
            inlineLabel: true,
        }),
        {
            ...keyValue('Options', [{ key: 'size', value: 'large' }], {
                tooltip: 'Edit options',
            }),
            schema: [
                {
                    type: 'slot',
                    key: 'options.@action',
                    props: { slot: 'action' },
                    schema: [
                        {
                            type: 'button',
                            key: 'options.@action.edit',
                            props: {
                                label: 'Edit',
                                disabled: false,
                                trigger: 'button',
                                url: null,
                                action: { method: 'action', writing: false },
                            },
                        },
                    ],
                },
            ],
        },
        keyValue('Notes', [{ key: 'status', value: 'pinned' }], {
            tooltip: 'Saved by editors',
        }),
        keyValue('Empty', []),
    ])
    const metadata = page.getByRole('table', { name: 'Metadata' })
    await expect(metadata.getByRole('columnheader')).toHaveText([
        'Key',
        'Value',
    ])
    await expect(metadata.getByRole('rowheader')).toHaveText([
        '2',
        '<i>1</i>',
        'archived',
        'notes',
    ])
    await expect(metadata.getByRole('cell')).toHaveText([
        '<b>bold</b>',
        '0',
        'false',
        '',
    ])
    await expect(metadata.locator('b, i')).toHaveCount(0)
    // The link and the action cover the table instead of wrapping it, so the table keeps its rows and headers.
    const settings = page.getByRole('link', { name: 'Settings' })
    await expect(settings).toHaveAttribute('href', '/settings')
    await expect(settings.locator('table')).toHaveCount(0)
    await settings.focus()
    await expect(settings).toHaveAccessibleDescription('Open settings')
    const settingsTable = page.getByRole('table', { name: 'Settings' })
    await expect(
        settingsTable.getByRole('columnheader', { name: 'Setting' }),
    ).toBeVisible()
    assert.deepEqual(
        await settings.boundingBox(),
        await settingsTable.boundingBox(),
    )
    const options = page.getByRole('button', { name: 'Options' })
    await expect(options.locator('table')).toHaveCount(0)
    await expect(
        page.getByRole('table', { name: 'Options' }).getByRole('rowheader'),
    ).toHaveText(['size'])
    // The entry's tooltip describes the action's own button, which covers the whole table.
    await options.focus()
    await expect(options).toHaveAccessibleDescription('Edit options')
    await options.hover()
    const optionsBox = await page
        .getByRole('table', { name: 'Options' })
        .boundingBox()
    const optionsTooltip = await page
        .getByRole('tooltip', { name: 'Edit options' })
        .boundingBox()
    assert.ok(
        optionsTooltip.y + optionsTooltip.height <= optionsBox.y ||
            optionsTooltip.y >= optionsBox.y + optionsBox.height,
    )
    await page.mouse.move(0, 0)
    await page.route('http://filament.test/', (route) =>
        route.fulfill({
            json: { result: null, outcome: 'failure', message: 'Not saved' },
        }),
    )
    const run = page.waitForRequest((request) => request.method() === 'POST')
    await options.click()
    assert.equal((await run).postDataJSON().component, 'options.@action.edit')
    // A failed action's message stays below the table instead of covering it.
    const optionsTable = await page
        .getByRole('table', { name: 'Options' })
        .boundingBox()
    const failure = await page.getByRole('alert').boundingBox()
    assert.ok(failure.y >= optionsTable.y + optionsTable.height)
    assert.deepEqual(await options.boundingBox(), optionsTable)

    // A tooltip alone describes the table itself, so its text stays selectable.
    const notes = page.getByRole('group', { name: 'Notes' })
    await expect(notes.getByRole('table', { name: 'Notes' })).toBeVisible()
    await expect(notes.getByRole('link')).toHaveCount(0)
    await expect(notes.getByRole('button')).toHaveCount(0)
    await notes.getByRole('cell', { name: 'pinned' }).click({ timeout: 2000 })

    // Like a field's, an inline label stacks above the table on narrow screens.
    const settingsLabel = page
        .getByRole('group', { name: 'Settings' })
        .locator('.fi-in-entry-label')
    const labelBox = await settingsLabel.boundingBox()
    const tableBox = await settingsTable.boundingBox()
    assert.ok(labelBox.x + labelBox.width <= tableBox.x)
    assert.equal(labelBox.y, tableBox.y)
    await page.setViewportSize({ width: 390, height: 720 })
    const narrowLabelBox = await settingsLabel.boundingBox()
    const narrowTableBox = await settingsTable.boundingBox()
    assert.ok(narrowLabelBox.y + narrowLabelBox.height <= narrowTableBox.y)
    assert.equal(narrowLabelBox.x, narrowTableBox.x)
    await expect(
        page.getByRole('group', { name: 'Empty' }).getByText('No entries'),
    ).toBeVisible()
    await page.addScriptTag({ content: axe.source })
    for (const dark of [false, true]) {
        await page.evaluate(
            (dark) => document.documentElement.classList.toggle('dark', dark),
            dark,
        )
        assert.deepEqual(
            await page.evaluate(async () =>
                (await window.axe.run()).violations.map(({ id }) => id),
            ),
            [],
        )
    }
})
