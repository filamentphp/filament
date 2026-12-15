import { build } from 'esbuild'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'
import { test } from 'node:test'
import { chromium } from 'playwright'
import { expect } from 'playwright/test'

async function renderSections(context) {
    const dependencies = resolve('laravel-go/demo/node_modules')
    const require = createRequire(resolve('laravel-go/demo/package.json'))
    const { compile } = await import(require.resolve('@tailwindcss/node'))
    const compiler = await compile(readFileSync('ui/core/theme.css', 'utf8'), {
        base: resolve('ui/core'),
        onDependency() {},
        customCssResolver: async (id) =>
            id.startsWith('.') ? undefined : require.resolve(id),
    })
    const bundle = await build({
        entryPoints: ['ui/tests/browser/fixtures/section.tsx'],
        outfile: 'section.js',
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
        viewport: { width: 1280, height: 900 },
    })
    await page.setContent(
        '<!doctype html><html lang="en"><title>Sections</title><body><div id="root"></div></body></html>',
    )
    await page.addStyleTag({ content: compiler.build([]) })
    await page.addScriptTag({
        content: bundle.outputFiles.find((file) => file.path.endsWith('.js'))
            .text,
    })
    return page
}

test('`Section` renders semantic headings, description-only and headerless cards with unique accessible associations', async (context) => {
    const page = await renderSections(context)
    await expect(
        page.getByRole('heading', { name: 'General', level: 2 }),
    ).toBeVisible()
    await expect(
        page.getByRole('heading', { name: 'Nested details', level: 3 }),
    ).toBeVisible()
    await expect(
        page.getByRole('region', { name: 'General', exact: true }),
    ).toHaveAccessibleDescription('Your workspace details.')
    await expect(page.getByTestId('headerless').locator('header')).toHaveCount(
        0,
    )
    await expect(
        page.getByTestId('description-only').locator('header'),
    ).toHaveText('Optional delivery notes.')
    await expect(
        page.getByTestId('description-only').getByRole('heading'),
    ).toHaveCount(0)
    await expect(page.getByLabel('Reference', { exact: true })).toBeVisible()
    const slotOnly = page.getByTestId('slot-only-header')
    await expect(slotOnly.getByRole('heading')).toHaveCount(0)
    await expect(slotOnly.getByLabel('Header without heading')).toBeVisible()
    await expect(slotOnly.getByText('Prices exclude tax.')).toBeVisible()

    const associations = await page.locator('section').evaluateAll((sections) =>
        sections.flatMap((section) =>
            ['aria-labelledby', 'aria-describedby'].flatMap((attribute) => {
                const id = section.getAttribute(attribute)
                return id
                    ? [
                          {
                              id,
                              matches: document.querySelectorAll(`[id="${id}"]`)
                                  .length,
                          },
                      ]
                    : []
            }),
        ),
    )
    assert.equal(
        new Set(associations.map(({ id }) => id)).size,
        associations.length,
    )
    assert.ok(associations.every(({ matches }) => matches === 1))
})

test('`Section` expressions preserve child values and focus through aside, headerless and heading-level changes without requests', async (context) => {
    const page = await renderSections(context)
    const requests = []
    const errors = []
    page.on('request', (request) => requests.push(request.url()))
    page.on('pageerror', (error) => errors.push(error.message))
    const presentation = page.getByLabel('Presentation', { exact: true })
    const email = page.getByLabel('Billing email', { exact: true })
    const footer = page.getByLabel('Footer reference', { exact: true })
    await email.fill('edited@example.com')
    await footer.fill('Finance')

    for (const value of [
        'aside',
        'headerless',
        'invalid',
        'invalid-array',
        'card',
    ]) {
        await presentation.fill(value)
        await expect(presentation).toBeFocused()
        await expect(email).toHaveValue('edited@example.com')
        await expect(footer).toHaveValue('Finance')
        if (value === 'headerless') {
            await expect(
                page.getByRole('heading', { name: 'Billing settings' }),
            ).toHaveCount(0)
            await expect(
                presentation.locator('xpath=ancestor::section'),
            ).not.toHaveAttribute('aria-labelledby')
            await expect(
                presentation.locator('xpath=ancestor::section'),
            ).not.toHaveAttribute('aria-describedby')
        } else {
            await expect(
                page.getByRole('heading', {
                    name: 'Billing settings',
                    level: value.startsWith('invalid') ? 2 : 3,
                }),
            ).toBeVisible()
        }
    }
    assert.deepEqual(requests, [])
    assert.deepEqual(errors, [])
})

test('`Section` aside presentation follows its own width and RTL without changing reading order', async (context) => {
    const page = await renderSections(context)
    const section = page.getByRole('region', {
        name: 'Notifications',
        exact: true,
    })
    const heading = section.getByRole('heading')
    const control = section.getByLabel('Notification email')
    const summary = section.getByLabel('Notification summary')
    const footer = section.getByLabel('Notification footer')
    await summary.fill('Billing alerts')
    await footer.fill('Contact your administrator.')
    const headingBox = await heading.boundingBox()
    const controlBox = await control.boundingBox()
    assert.ok(headingBox.x < controlBox.x)

    await page.locator('html').evaluate((element) => (element.dir = 'rtl'))
    assert.ok((await heading.boundingBox()).x > (await control.boundingBox()).x)

    await control.fill('edited@example.com')
    for (const direction of ['ltr', 'rtl']) {
        await page.locator('html').evaluate((element, direction) => {
            element.dir = direction
        }, direction)
        for (const width of [480, 1023, 1024]) {
            await page.getByTestId('aside-width').evaluate((element, width) => {
                element.style.width = `${width}px`
            }, width)
            await expect
                .poll(async () => {
                    const headerBox = await section
                        .locator('header')
                        .boundingBox()
                    const contentBox = await section
                        .locator('.fi-section-content')
                        .boundingBox()

                    return width < 1024
                        ? contentBox.y >= headerBox.y + headerBox.height
                        : direction === 'ltr'
                          ? contentBox.x >= headerBox.x + headerBox.width
                          : headerBox.x >= contentBox.x + contentBox.width
                })
                .toBe(true)
            await expect(control).toHaveValue('edited@example.com')
            await expect(control).toBeFocused()
            await expect(summary).toHaveValue('Billing alerts')
            await expect(footer).toHaveValue('Contact your administrator.')
            const contentBox = await section
                .locator('.fi-section-content')
                .boundingBox()
            const footerBox = await footer.boundingBox()
            assert.ok(footerBox.y >= contentBox.y + contentBox.height)
            assert.ok(
                footerBox.x >= contentBox.x &&
                    footerBox.x + footerBox.width <=
                        contentBox.x + contentBox.width,
            )
        }
    }

    const nestedSection = page.getByRole('region', {
        name: 'Nested details',
        exact: true,
    })
    const nestedHeaderBox = await nestedSection.locator('header').boundingBox()
    const nestedContentBox = await nestedSection
        .locator('.fi-section-content')
        .boundingBox()
    assert.ok(nestedContentBox.y >= nestedHeaderBox.y + nestedHeaderBox.height)

    await page.getByTestId('aside-width').evaluate((element) => {
        element.style.width = ''
    })
    await page.setViewportSize({ width: 390, height: 844 })
    for (const direction of ['ltr', 'rtl']) {
        await page.locator('html').evaluate((element, direction) => {
            element.dir = direction
        }, direction)
        await expect
            .poll(async () => {
                const headerBox = await section.locator('header').boundingBox()
                const contentBox = await section
                    .locator('.fi-section-content')
                    .boundingBox()

                return contentBox.y >= headerBox.y + headerBox.height
            })
            .toBe(true)
    }
    assert.ok(
        await heading.evaluate((element) =>
            Boolean(
                element.compareDocumentPosition(
                    element.closest('section').querySelector('input'),
                ) & Node.DOCUMENT_POSITION_FOLLOWING,
            ),
        ),
    )
    assert.ok(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    )
})

test('`Section` renders Classic presentation settings, label and content positions, and extra attributes', async (context) => {
    const page = await renderSections(context)
    const wrapper = page.getByTestId('presentation')
    const section = wrapper.getByRole('region', { name: 'Shipping address' })

    await expect(section).toHaveClass(
        'fi-section fi-section-not-contained fi-section-has-header fi-aside fi-compact fi-divided fi-secondary custom-section',
    )
    await expect(section).toHaveAttribute('data-extra', 'kept')
    // An aside section never collapses.
    await expect(section.getByRole('button')).toHaveCount(0)
    await expect(section.locator('.fi-section-header-icon')).toHaveClass(
        'fi-section-header-icon fi-size-md fi-color',
    )
    await expect(wrapper.locator('.fi-sc-section-label-ctn')).toHaveText(
        'Before labelShipping addressAfter label',
    )

    const order = await wrapper.evaluate((element) =>
        [...element.querySelector('.fi-sc-section').childNodes].map((child) =>
            child.nodeName === 'SECTION' ? 'section' : child.textContent,
        ),
    )
    assert.deepEqual(order, [
        'Before labelShipping addressAfter label',
        'Above content',
        'section',
        'Below content',
    ])

    // A transparent, uncontained card leaves the page's surface in place.
    await section.evaluate((element) =>
        element.classList.remove('fi-secondary'),
    )
    const surface = await section
        .locator('.fi-section-content-ctn')
        .evaluate((element) =>
            getComputedStyle(element).getPropertyValue('--fi-color-surface'),
        )
    const pageSurface = await page.evaluate(() =>
        getComputedStyle(document.body).getPropertyValue('--fi-color-surface'),
    )
    assert.equal(surface, pageSurface)

    await expect(
        page
            .getByTestId('label-slots-only')
            .locator('.fi-sc-section-label-ctn'),
    ).toHaveCount(0)
    await expect(page.getByText('Orphan label slot')).toHaveCount(0)
})
