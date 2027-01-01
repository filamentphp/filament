import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { schemaPage, checkAccessibility } from './schema-page.mjs'

const defaults = {
    state: null,
    placeholder: null,
    hiddenLabel: false,
    inlineLabel: false,
    alignment: 'start',
    tooltip: null,
    url: null,
    openUrlInNewTab: false,
    imageWidth: null,
    imageHeight: null,
    circular: false,
    square: false,
    stacked: false,
    wrap: true,
}

const person = (name) => ({
    src: `/images/${name.toLowerCase()}.svg`,
    alt: name,
    tooltip: null,
    url: null,
})

function imageEntry(key, label, props = {}) {
    return {
        type: 'image-entry',
        key,
        props: { ...defaults, label, items: [], ...props },
    }
}

async function renderImageEntries(context, schema, localization) {
    return schemaPage(
        context,
        schema,
        () => ({ result: null }),
        async (page) => {
            if (localization) {
                await page.addInitScript((localization) => {
                    window.exampleLocalization = localization
                    document.documentElement.dir = localization.direction
                }, localization)
            }
            await page.route('http://filament.test/images/**', (route) =>
                route.fulfill({
                    contentType: 'image/svg+xml',
                    body: '<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="#0e7490"/></svg>',
                }),
            )
        },
    )
}

const team = [
    {
        ...person('Ada'),
        tooltip: 'Ada Brooks',
        extraImgAttributes: {
            'data-person': 'ada',
            loading: 'lazy',
            onerror: 'alert(1)',
            src: 'javascript:alert(1)',
            alt: 'Wrong name',
        },
    },
    { ...person('Ben'), tooltip: 'Ben', url: '/people/ben' },
    { ...person('Cy'), alt: '', url: '/people/cy' },
    { ...person('Dee'), tooltip: 'Dee' },
    { ...person('Eve'), alt: '', tooltip: 'Eve Park' },
]

test('image entries keep each image safe and named, and name the remaining count', async (context) => {
    const page = await renderImageEntries(context, [
        imageEntry('team', 'Team', {
            items: team,
            circular: true,
            stacked: true,
            limitedRemainingCount: 2,
            limitedRemainingTextTooltip: 'Dee and Eli',
        }),
        imageEntry('banner', 'Banner', {
            placeholder: 'No banner',
            emptyTooltip: 'Upload a banner',
        }),
    ])
    const ada = page.getByRole('img', { name: 'Ada', exact: true })

    await expect(ada).toHaveAttribute('src', '/images/ada.svg')
    await expect(ada).toHaveAttribute('data-person', 'ada')
    await expect(ada).toHaveAttribute('loading', 'lazy')
    await expect(ada).not.toHaveAttribute('onerror')
    await expect(page.getByRole('link', { name: 'Ben' })).toHaveAttribute(
        'href',
        '/people/ben',
    )
    // A tooltip that repeats a link's alt text names the link, rather than describing it again. An unlinked image
    // has no role that can take a name, so its tooltip stays a description.
    await expect(
        page.getByRole('link', { name: 'Ben' }),
    ).toHaveAccessibleDescription('')
    await expect(
        page.locator('.fi-in-image span:has(> img[alt="Dee"])'),
    ).not.toHaveAttribute('aria-labelledby')
    // An image without alt text is named by its tooltip.
    await expect(
        page.getByRole('img', { name: 'Eve Park', exact: true }),
    ).toBeVisible()
    // A linked image without alt text is named after the entry.
    await expect(page.getByRole('link', { name: 'Team' })).toHaveAttribute(
        'href',
        '/people/cy',
    )

    await page.keyboard.press('Tab')
    await expect(page.getByRole('tooltip')).toHaveText('Ada Brooks')

    const remaining = page.getByRole('img', { name: '2 more images' })
    await expect(remaining).toHaveText('+2')
    await remaining.focus()
    await expect(page.getByRole('tooltip')).toHaveText('Dee and Eli')

    // Each image after the first overlaps the one before it by the theme's overlap, with or without a tooltip.
    const [first, second] = await page
        .locator('.fi-in-image img')
        .evaluateAll((items) =>
            items.slice(0, 2).map((item) => item.getBoundingClientRect()),
        )
    assert.equal(Math.round(first.right - second.left), 8)
    await expect(page.getByText('No banner')).toBeVisible()

    await checkAccessibility(page)
})

test('image stacks overlap towards the start in right-to-left layouts and translate the remaining count', async (context) => {
    const page = await renderImageEntries(
        context,
        [
            imageEntry('team', 'الفريق', {
                items: team.slice(0, 2),
                circular: true,
                stacked: true,
                limitedRemainingCount: 3,
            }),
        ],
        {
            locale: 'ar',
            direction: 'rtl',
            translations: {
                'filament-infolists::components.entries.image.remaining_images':
                    '{1} صورة أخرى|{2} صورتان أخريان|[3,10] :count صور أخرى|[11,*] :count صورة أخرى',
            },
        },
    )

    const remaining = page.getByRole('img', { name: '3 صور أخرى' })
    await expect(remaining).toHaveText('+3')
    const [first, second] = await page
        .locator('.fi-in-image img')
        .evaluateAll((items) =>
            items.slice(0, 2).map((item) => item.getBoundingClientRect()),
        )
    assert.equal(Math.round(second.right - first.left), 8)
})
