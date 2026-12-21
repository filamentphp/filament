import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import { schemaPage, checkAccessibility } from './schema-page.mjs'

const defaults = {
    url: '/images/office.svg',
    alt: 'London office',
    imageWidth: null,
    imageHeight: '8rem',
    alignment: 'start',
    tooltip: null,
    circular: false,
}

function image(key, props = {}, expressions) {
    return {
        type: 'image',
        key,
        props: { ...defaults, ...props },
        ...(expressions && { expressions }),
    }
}

async function renderImages(context, schema) {
    return schemaPage(
        context,
        schema,
        () => ({ result: null }),
        async (page) => {
            await page.route('http://filament.test/images/**', (route) =>
                route.fulfill({
                    contentType: 'image/svg+xml',
                    body: '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="200" viewBox="0 0 400 200"><rect width="400" height="200" fill="#164e63"/><path d="M40 160V70h80v90m30 0V30h100v130m30 0V90h80v70" fill="#67e8f9"/></svg>',
                }),
            )
        },
    )
}

test('standalone images and custom aliases preserve proportions and protect their source and accessible semantics', async (context) => {
    const page = await renderImages(context, [
        image('ordinary', {
            extraAttributes: {
                'data-office': 'london',
                class: 'office',
                onerror: 'alert(1)',
                src: 'javascript:alert(1)',
                srcset: '/images/office.svg 1x, /images/office-2x.svg 2x',
                sizes: '256px',
                alt: 'Wrong name',
                'aria-label': 'Duplicate name',
                title: 'Duplicate name',
            },
        }),
        {
            ...image('proportional', {
                alt: 'Wide office',
                imageWidth: 300,
                imageHeight: 'auto',
            }),
            type: 'office-image',
        },
        image('left', {
            alt: 'Left office',
            imageWidth: 64,
            alignment: 'left',
        }),
        image('right', {
            alt: 'Right office',
            imageWidth: 64,
            alignment: 'right',
        }),
        image('avatar', {
            alt: 'Ada Lovelace',
            imageWidth: 64,
            imageHeight: 64,
            circular: true,
        }),
        image('decoration', {
            alt: '',
            tooltip: 'Do not announce',
            extraAttributes: {
                'aria-label': 'Do not announce',
                'aria-labelledby': 'other',
                'aria-describedby': 'other',
                role: 'img',
                tabindex: '0',
                title: 'Do not announce',
            },
        }),
        image('duplicate', { alt: 'Same text', tooltip: 'Same text' }),
        image('unsafe', { url: 'javascript:alert(1)', alt: 'Unavailable' }),
        image('markup', {
            url: 'data:text/html,<script>alert(1)</script>',
            alt: 'Markup',
        }),
        image('generated', {
            url: 'data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>',
            alt: 'Generated code',
        }),
        image('preview', {
            url: 'blob:http://filament.test/preview',
            alt: 'Local preview',
        }),
    ])
    const ordinary = page.getByRole('img', {
        name: 'London office',
        exact: true,
    })
    await expect(ordinary).toHaveAttribute('src', '/images/office.svg')
    await expect(ordinary).toHaveAttribute('data-office', 'london')
    assert.match(await ordinary.getAttribute('class'), /office/)
    for (const attribute of ['onerror', 'aria-label', 'title']) {
        assert.equal(await ordinary.getAttribute(attribute), null)
    }
    await expect(ordinary).toHaveAttribute(
        'srcset',
        '/images/office.svg 1x, /images/office-2x.svg 2x',
    )
    await expect(ordinary).toHaveAttribute('sizes', '256px')
    await expect
        .poll(async () => ordinary.evaluate((image) => image.naturalWidth))
        .toBe(400)
    assert.deepEqual(
        await ordinary.evaluate((image) => ({
            width: image.width,
            height: image.height,
            fit: getComputedStyle(image).objectFit,
        })),
        { width: 256, height: 128, fit: 'contain' },
    )
    const proportional = page.getByRole('img', { name: 'Wide office' })
    assert.deepEqual(
        await proportional.evaluate((image) => [image.width, image.height]),
        [300, 150],
    )
    const avatar = page.getByRole('img', { name: 'Ada Lovelace' })
    assert.deepEqual(
        await avatar.evaluate((image) => [
            image.width,
            image.height,
            getComputedStyle(image).objectFit,
        ]),
        [64, 64, 'cover'],
    )
    assert.ok(
        await avatar.evaluate(
            (image) => parseFloat(getComputedStyle(image).borderRadius) >= 32,
        ),
    )
    const decoration = page.locator('img[alt=""]')
    await expect(decoration).toHaveAttribute('aria-hidden', 'true')
    for (const attribute of [
        'aria-label',
        'aria-labelledby',
        'aria-describedby',
        'role',
        'tabindex',
        'title',
    ]) {
        assert.equal(await decoration.getAttribute(attribute), null)
    }
    await expect(
        page.getByRole('img', { name: 'Same text' }),
    ).not.toHaveAttribute('tabindex')
    await expect(
        page.getByRole('img', { name: 'Unavailable' }),
    ).not.toHaveAttribute('src')
    await expect(page.getByRole('img', { name: 'Markup' })).not.toHaveAttribute(
        'src',
    )
    await expect(
        page.getByRole('img', { name: 'Generated code' }),
    ).toHaveAttribute('src', /^data:image\/svg\+xml,/)
    await expect
        .poll(() =>
            page
                .getByRole('img', { name: 'Generated code' })
                .evaluate((image) => image.naturalWidth),
        )
        .toBe(10)
    await expect(
        page.getByRole('img', { name: 'Local preview' }),
    ).toHaveAttribute('src', 'blob:http://filament.test/preview')
    const offset = (name) =>
        page
            .getByRole('img', { name })
            .evaluate(
                (image) =>
                    image.getBoundingClientRect().x -
                    image.parentElement.getBoundingClientRect().x,
            )
    assert.ok((await offset('Right office')) > (await offset('Left office')))
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    assert.ok((await offset('Left office')) > (await offset('Right office')))
    await page.evaluate(() => (document.documentElement.dir = 'ltr'))
    await checkAccessibility(page)
})

test('image tooltips describe one image on keyboard focus and dismiss with Escape', async (context) => {
    const page = await renderImages(context, [
        {
            type: 'text',
            props: {
                content: 'Photographed in 2024',
                extraAttributes: { id: 'photo-help' },
            },
        },
        image('office', {
            tooltip: 'Open Monday to Friday',
            extraAttributes: { 'aria-describedby': 'photo-help' },
        }),
    ])
    const office = page.getByRole('img', { name: 'London office', exact: true })
    await expect(office).toHaveAttribute('aria-describedby', /photo-help/)
    await page.keyboard.press('Tab')
    await expect(office).toBeFocused()
    await expect(page.getByRole('tooltip')).toBeVisible()
    await expect(office).toHaveAccessibleName('London office')
    await expect(office).toHaveAccessibleDescription(
        'Photographed in 2024 Open Monday to Friday',
    )
    await page.keyboard.press('Escape')
    await expect(page.getByRole('tooltip')).toBeHidden()
    await expect(office).toBeFocused()
    await checkAccessibility(page)
})

test('browser expressions update image semantics, dimensions, visibility and RTL alignment', async (context) => {
    const changed = { eq: [{ state: 'mode' }, { value: 'avatar' }] }
    const choice = (yes, no) => ({
        if: [changed, { value: yes }, { value: no }],
    })
    const page = await renderImages(context, [
        {
            type: 'form',
            key: 'settings',
            props: { state: { mode: 'banner' }, submitActionLabel: 'Save' },
            schema: [
                {
                    type: 'text-input',
                    key: 'settings.mode',
                    props: { name: 'mode', label: 'Mode', type: 'text' },
                },
                image(
                    'settings.preview',
                    { alignment: 'end', tooltip: 'Office details' },
                    {
                        alt: choice('', 'London office'),
                        imageWidth: choice(72, 300),
                        imageHeight: choice(72, 'auto'),
                        circular: changed,
                    },
                ),
                { ...image('settings.hidden'), hiddenWhen: changed },
            ],
        },
    ])
    const preview = page.locator('img').first()
    await expect(preview).toHaveAttribute('tabindex', '0')
    await page.getByRole('textbox', { name: 'Mode' }).fill('avatar')
    await expect(preview).toHaveAttribute('alt', '')
    await expect(preview).toHaveAttribute('aria-hidden', 'true')
    await expect(preview).not.toHaveAttribute('tabindex')
    await expect(preview).not.toHaveAttribute('aria-describedby')
    await expect(page.locator('img')).toHaveCount(1)
    await expect(preview).toHaveCSS('width', '72px')
    await page.evaluate(() => (document.documentElement.dir = 'rtl'))
    const rightToLeft = await preview.evaluate(
        (image) =>
            image.getBoundingClientRect().x -
            image.parentElement.getBoundingClientRect().x,
    )
    await page.evaluate(() => (document.documentElement.dir = 'ltr'))
    const leftToRight = await preview.evaluate(
        (image) =>
            image.getBoundingClientRect().x -
            image.parentElement.getBoundingClientRect().x,
    )
    assert.ok(leftToRight > rightToLeft + 100)
    await page.getByRole('textbox', { name: 'Mode' }).fill('banner')
    await expect(preview).toHaveAttribute('alt', 'London office')
    await expect(preview).toHaveAttribute('tabindex', '0')
    await expect(page.locator('img')).toHaveCount(2)
    await checkAccessibility(page)
})
