import assert from 'node:assert/strict'
import { test } from 'node:test'
import { expect } from 'playwright/test'

import fixture from '../../../conformance/cases/uploads/field.json' with { type: 'json' }
import { checkAccessibility, schemaPage } from './schema-page.mjs'

const photos = fixture.steps[0].response.json.props.page.schema[0].schema[1]

async function uploadImage(context, width, height, options = {}, limits = {}) {
    const requests = []
    const image = {
        ...photos.props.image,
        imageEditorAspectRatioOptions: [1, 4 / 3, 16 / 9],
        automaticallyResizeImagesToWidth: 480,
        ...options,
    }
    const page = await schemaPage(context, [
        {
            type: 'form',
            key: 'files',
            props: { state: { photos: [] }, submitActionLabel: 'Save' },
            schema: [
                {
                    ...photos,
                    props: {
                        ...photos.props,
                        maxSize: 1000,
                        ...limits,
                        image,
                    },
                },
            ],
        },
    ])
    await page.route('http://filament.test/', (route) => {
        if (!route.request().headers()['x-filament-upload'])
            return route.fallback()
        requests.push(route)
    })
    const encoded = await page.evaluate(
        ({ width, height }) => {
            const canvas = document.createElement('canvas')
            canvas.width = width
            canvas.height = height
            const drawing = canvas.getContext('2d')
            drawing.fillStyle = 'red'
            drawing.fillRect(0, 0, width / 2, height)
            drawing.fillStyle = 'blue'
            drawing.fillRect(width / 2, 0, width / 2, height)
            return canvas.toDataURL().split(',')[1]
        },
        { width, height },
    )
    const chooser = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: /Photos|Choose/ }).click()
    await (
        await chooser
    ).setFiles({
        name: 'sunset.png',
        mimeType: 'image/png',
        buffer: Buffer.from(encoded, 'base64'),
    })

    async function uploaded() {
        await expect.poll(() => requests.length).toBe(1)
        const route = requests.shift()
        const request = route.request()
        const data = await new Response(request.postDataBuffer(), {
            headers: request.headers(),
        }).formData()
        assert.equal(data.get('component'), 'files.photos')
        const file = data.get('file')
        await route.fulfill({
            status: 201,
            json: {
                reference: 'tmp:sunset',
                mimeType: file.type,
                size: file.size,
            },
        })
        return page.evaluate(
            async (bytes) => {
                const bitmap = await createImageBitmap(new Blob([bytes]))
                const { width, height } = bitmap
                const drawing = new OffscreenCanvas(width, height).getContext(
                    '2d',
                )
                drawing.drawImage(bitmap, 0, 0)
                bitmap.close()
                const pixel = (x, y) => [
                    ...drawing.getImageData(x, y, 1, 1).data,
                ]
                return {
                    width,
                    height,
                    topLeft: pixel(0, 0),
                    bottomRight: pixel(width - 1, height - 1),
                }
            },
            new Uint8Array(await file.arrayBuffer()),
        )
    }

    const dialog = page.getByRole('dialog')
    const button = (name) => dialog.getByRole('button', { name, exact: true })
    const option = (name) => dialog.getByRole('radio', { name, exact: true })
    return { page, dialog, button, option, uploaded }
}

test('`cover` scales the whole image when the crop ratio is free', async (context) => {
    const { uploaded } = await uploadImage(context, 1200, 600, {
        imageAspectRatio: null,
        automaticallyResizeImagesMode: 'cover',
        automaticallyResizeImagesToHeight: 360,
    })
    assert.deepEqual(await uploaded(), {
        width: 720,
        height: 360,
        topLeft: [255, 0, 0, 255],
        bottomRight: [0, 0, 255, 255],
    })
})

test('crop-only fields allow zoom but prevent rotation and later editing', async (context) => {
    const { page, dialog, button, uploaded } = await uploadImage(
        context,
        160,
        80,
        {
            imageEditor: false,
            automaticallyOpenImageEditorForAspectRatio: true,
            imageEditorAspectRatioOptions: [],
            automaticallyResizeImagesToWidth: null,
        },
    )
    await expect(
        dialog.locator('.fi-fo-file-upload-editor-crop-only'),
    ).toBeVisible()
    await expect(dialog.getByRole('heading')).toHaveText('Crop image')
    await expect(dialog.getByRole('radio')).toHaveCount(0)
    const selection = dialog.getByRole('slider', { name: 'Crop selection' })
    await button('Zoom in').click()
    await expect(dialog.getByRole('slider', { name: 'Zoom' })).toHaveAttribute(
        'aria-valuetext',
        '110%',
    )
    await button('Reset').click()
    await expect(
        dialog.getByRole('button', { name: /Precision|Rotate/ }),
    ).toHaveCount(0)
    await selection.press('r')
    await selection.press('r')
    await button('Apply').click()
    assert.deepEqual(await uploaded(), {
        width: 80,
        height: 80,
        topLeft: [255, 0, 0, 255],
        bottomRight: [0, 0, 255, 255],
    })
    await expect(page.getByRole('button', { name: /Remove/ })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Edit' })).toHaveCount(0)
})

test('an existing alternative ratio survives resizing and reopens selected in the editor', async (context) => {
    const { page, option, uploaded } = await uploadImage(context, 801, 601)
    const { width, height } = await uploaded()
    assert.deepEqual([width, height], [480, 360])
    await page.getByRole('button', { name: 'Edit sunset.png' }).click()
    await expect(option('4:3')).toBeChecked()
})

test('the image editor resets pan, zoom and crop mode, applies transformations and reopens the original image', async (context) => {
    const { page, dialog, button, option, uploaded } = await uploadImage(
        context,
        2400,
        1200,
        { automaticallyOpenImageEditorForAspectRatio: true },
    )
    const zoom = dialog.getByRole('slider', { name: 'Zoom' })
    const selection = dialog.getByRole('slider', { name: 'Crop selection' })
    await expect(zoom).toHaveValue('1')
    const initial = await selection.getAttribute('aria-valuetext')
    await button('Move left').click()
    await expect(selection).not.toHaveAttribute('aria-valuetext', initial)
    await button('Zoom in').click()
    await expect(zoom).toHaveAttribute('aria-valuetext', '110%')
    await button('Zoom out').click()
    await expect(zoom).toHaveValue('1')
    await option('Crop box').click()
    await option('4:3').click()
    await button('Rotate left').click()
    await button('Flip vertically').click()
    await button('Reset').click()
    await expect(option('Pan image')).toBeChecked()
    await expect(option('1:1')).toBeChecked()
    await expect(selection).toHaveAttribute('aria-valuetext', initial)

    await option('16:9').click()
    const widescreen = await selection.getAttribute('aria-valuetext')
    const viewport = dialog.locator('.fi-fo-file-upload-editor-image')
    await page.setViewportSize({ width: 480, height: 844 })
    const wider = await viewport.boundingBox()
    await page.setViewportSize({ width: 390, height: 844 })
    const narrow = await viewport.boundingBox()
    assert.ok(narrow.width < wider.width && narrow.height < wider.height)
    await expect(selection).toBeInViewport({ ratio: 1 })
    await expect(selection).toHaveAttribute('aria-valuetext', widescreen)
    await button('Rotate right').click()
    await button('Flip vertically').click()
    await button('Apply').click()
    assert.deepEqual(await uploaded(), {
        width: 480,
        height: 270,
        topLeft: [0, 0, 255, 255],
        bottomRight: [255, 0, 0, 255],
    })

    await page.getByRole('button', { name: 'Edit sunset.png' }).click()
    await expect(selection).toHaveAttribute('aria-valuetext', initial)
    await button('Apply').click()
    assert.deepEqual(await uploaded(), {
        width: 480,
        height: 480,
        topLeft: [255, 0, 0, 255],
        bottomRight: [0, 0, 255, 255],
    })
})

test('an oversized image and an undersized crop can be corrected from the original before uploading', async (context) => {
    const { page, dialog, button, uploaded } = await uploadImage(
        context,
        1000,
        1000,
        { automaticallyResizeImagesToWidth: null },
        { minSize: 1, maxSize: 8 },
    )

    const item = page.getByRole('listitem')
    for (const width of ['100', '400']) {
        await expect(item.getByRole('alert')).toBeVisible()
        await item.getByRole('button', { name: 'Edit again' }).click()
        await button('Precision').click()
        const input = dialog.getByLabel('Width')
        await expect(input).toHaveValue('1000')
        await input.fill(width)
        await input.press('Tab')
        await expect(input).toHaveValue(width)
        await button('Apply').click()
    }

    const { width, height } = await uploaded()
    assert.deepEqual([width, height], [400, 400])
})

test('a free crop can be resized by keyboard after switching out of a fixed ratio', async (context) => {
    const { page, dialog, button, option, uploaded } = await uploadImage(
        context,
        800,
        400,
        {
            imageAspectRatio: null,
            imageEditorAspectRatioOptions: [null, 4 / 3, 16 / 9],
            automaticallyResizeImagesToWidth: null,
        },
    )
    await uploaded()
    await page.getByRole('button', { name: 'Edit sunset.png' }).click()
    await expect(option('Free')).toBeChecked()
    await option('4:3').click()
    await option('Free').click()
    await checkAccessibility(page)
    const selection = dialog.getByRole('slider', { name: 'Crop selection' })
    const initial = await selection.getAttribute('aria-valuetext')
    await dialog
        .getByRole('slider', { name: 'Left edge' })
        .press('Shift+ArrowRight')
    await expect(selection).not.toHaveAttribute('aria-valuetext', initial)
    await button('Flip horizontally').click()
    await button('Apply').click()
    const { width, height, topLeft } = await uploaded()
    assert.ok(width < (height * 4) / 3 - 1)
    assert.deepEqual(topLeft, [0, 0, 255, 255])
})

test('precision coordinates crop the same rotated pixels shown in the preview', async (context) => {
    const { page, dialog, button, uploaded } = await uploadImage(
        context,
        800,
        400,
        {
            imageAspectRatio: null,
            imageEditorAspectRatioOptions: [null, 4 / 3, 16 / 9],
            automaticallyResizeImagesToWidth: null,
            imageEditorEmptyFillColor: '#00ff00',
        },
    )
    await uploaded()
    await page.getByRole('button', { name: 'Edit sunset.png' }).click()
    await button('Precision').click()
    const input = (name) => dialog.getByLabel(name)
    await input('Rotation').fill('45')
    await input('Rotation').press('Enter')
    await expect
        .poll(() =>
            dialog.getByRole('img').evaluate((image) => image.naturalWidth),
        )
        .toBe(849)
    await expect(input('Rotation')).toHaveValue('45')

    for (const [name, value] of [
        ['Width', '300'],
        ['Height', '200'],
        ['X px', '0'],
        ['Y px', '0'],
    ]) {
        await input(name).fill(value)
        await input(name).press('Tab')
        await expect(input(name)).toHaveValue(value)
    }
    await checkAccessibility(page)
    await button('Apply').click()
    assert.deepEqual(await uploaded(), {
        width: 300,
        height: 200,
        topLeft: [0, 255, 0, 255],
        bottomRight: [255, 0, 0, 255],
    })
})

test('`imageAspectRatio` alone uploads a mismatched image without cropping or opening the editor', async (context) => {
    const { dialog, uploaded } = await uploadImage(context, 160, 80, {
        automaticallyResizeImagesToWidth: null,
    })
    assert.deepEqual(await uploaded(), {
        width: 160,
        height: 80,
        topLeft: [255, 0, 0, 255],
        bottomRight: [0, 0, 255, 255],
    })
    await expect(dialog).toHaveCount(0)
})

test('`automaticallyCropImagesToAspectRatio` crops from the center without a circle mask', async (context) => {
    const { dialog, uploaded } = await uploadImage(context, 160, 80, {
        imageEditor: false,
        circleCropper: true,
        automaticallyCropImagesToAspectRatio: true,
        automaticallyResizeImagesToWidth: null,
    })
    assert.deepEqual(await uploaded(), {
        width: 80,
        height: 80,
        topLeft: [255, 0, 0, 255],
        bottomRight: [0, 0, 255, 255],
    })
    await expect(dialog).toHaveCount(0)
})

test('`circleCropper` masks the editor crop as a 1:1 circle', async (context) => {
    const { dialog, button, uploaded } = await uploadImage(context, 160, 80, {
        circleCropper: true,
        automaticallyOpenImageEditorForAspectRatio: true,
        automaticallyResizeImagesToWidth: null,
    })
    await expect(
        dialog.locator('.fi-fo-file-upload-editor-circle-cropper'),
    ).toBeVisible()
    await expect(dialog.getByRole('heading')).toHaveText('Edit image')
    await expect(dialog.getByRole('radio', { name: '4:3' })).toHaveCount(0)
    await button('Apply').click()
    const { width, height, topLeft } = await uploaded()
    assert.deepEqual([width, height], [80, 80])
    assert.equal(topLeft[3], 0)
})
