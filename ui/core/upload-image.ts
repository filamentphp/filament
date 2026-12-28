import { cropImage, type ImageCrop } from '@ui-sdk/core/image'

import type { FileUploadImage } from './contract'
import type { Translate } from './translations'

export class ImageExportError extends Error {}

export async function checkImageType(
    file: File,
    editableSvgs: boolean,
    t: Translate,
) {
    if (editableSvgs && file.type === 'image/svg+xml') return

    if (file.type === 'image/webp') {
        const header = new DataView(await file.slice(0, 12).arrayBuffer())
        // A WebP container starts with `RIFF`, the payload length and `WEBP`.
        if (
            header.byteLength === 12 &&
            header.getUint32(0) === 0x52494646 &&
            header.getUint32(8) === 0x57454250
        )
            return
    }

    const signature =
        file.type === 'image/png'
            ? [137, 80, 78, 71, 13, 10, 26, 10]
            : file.type === 'image/jpeg'
              ? [255, 216, 255]
              : null

    if (signature) {
        const header = new Uint8Array(
            await file.slice(0, signature.length).arrayBuffer(),
        )
        if (signature.every((byte, index) => header[index] === byte)) return
    }

    throw new Error(
        t('filament-forms::components.file_upload.editor.errors.invalid'),
    )
}

// Browsers can apply orientation even with `createImageBitmap`'s `none` option.
// Skip the EXIF segment before either the automatic crop or the editor decodes it.
export async function withoutExif(file: File): Promise<File> {
    if (file.type === 'image/svg+xml') return file

    const bytes = new DataView(await file.arrayBuffer())
    const jpeg = file.type === 'image/jpeg'
    const webp = file.type === 'image/webp'
    let offset = jpeg ? 2 : webp ? 12 : 8
    while (offset + 8 <= bytes.byteLength) {
        let end: number
        let exif: boolean
        if (jpeg) {
            const marker = bytes.getUint16(offset)
            if (marker === 0xffda || marker === 0xffd9) break
            end = offset + 2 + bytes.getUint16(offset + 2)
            exif =
                marker === 0xffe1 && bytes.getUint32(offset + 4) === 0x45786966
        } else if (webp) {
            const length = bytes.getUint32(offset + 4, true)
            end = offset + 8 + length + (length % 2)
            exif = bytes.getUint32(offset) === 0x45584946 // `EXIF`
        } else {
            end = offset + 12 + bytes.getUint32(offset)
            exif = bytes.getUint32(offset + 4) === 0x65584966 // `eXIf`
        }

        if (end > bytes.byteLength) break
        if (exif) {
            const parts: BlobPart[] = [file.slice(0, offset), file.slice(end)]
            if (webp) {
                bytes.setUint32(4, file.size - 8 - (end - offset), true)
                if (offset >= 30 && bytes.getUint32(12) === 0x56503858) {
                    // Clear the `VP8X` EXIF flag.
                    bytes.setUint8(20, bytes.getUint8(20) & ~8)
                }
                parts[0] = new Uint8Array(bytes.buffer, 0, offset)
            }
            return new File(parts, file.name, { type: file.type })
        }
        offset = end
    }
    return file
}

/** The ratios the editor offers. `null` is a free crop. */
export function cropRatios(image: FileUploadImage) {
    if (image.circleCropper) return [1]
    return image.imageEditorAspectRatioOptions.length
        ? [...new Set(image.imageEditorAspectRatioOptions)]
        : [image.imageAspectRatio]
}

/** The ratio processing crops to before upload, without opening the editor. */
function automaticRatio(image: FileUploadImage) {
    return image.automaticallyCropImagesToAspectRatio ||
        image.automaticallyOpenImageEditorForAspectRatio
        ? image.imageAspectRatio
        : null
}

function matchesRatio(width: number, height: number, ratio: number) {
    // The server allows half a pixel on the short edge, plus floating-point error.
    return (
        Math.abs(
            ratio >= 1 ? height - width / ratio : width - height * ratio,
        ) <= 0.500001
    )
}

export function initialRatio(
    image: FileUploadImage,
    width: number,
    height: number,
) {
    const ratios = cropRatios(image)
    return (
        ratios.find(
            (ratio) => ratio !== null && matchesRatio(width, height, ratio),
        ) ?? ratios[0]
    )
}

function centerCrop(crop: ImageCrop, ratio: number) {
    const width = Math.min(crop.width, crop.height * ratio)
    const height = Math.min(crop.height, crop.width / ratio)

    return {
        ...crop,
        x: crop.x + (crop.width - width) / 2,
        y: crop.y + (crop.height - height) / 2,
        width,
        height,
    }
}

export async function rasterizeImage(
    source: HTMLImageElement,
    degrees: number,
    fill: string | null,
    signal: AbortSignal,
    t: Translate,
) {
    const radians = (degrees * Math.PI) / 180
    const cosine = Math.abs(Math.cos(radians))
    const sine = Math.abs(Math.sin(radians))
    const { naturalWidth: width, naturalHeight: height } = source
    const canvas = new OffscreenCanvas(
        Math.ceil(width * cosine + height * sine - 1e-6),
        Math.ceil(width * sine + height * cosine - 1e-6),
    )
    const context = canvas.getContext('2d')
    if (!context)
        throw new Error(
            t('filament-forms::components.file_upload.editor.errors.draw'),
        )

    if (fill) {
        context.fillStyle = fill
        context.fillRect(0, 0, canvas.width, canvas.height)
    }
    context.translate(canvas.width / 2, canvas.height / 2)
    context.rotate(radians)
    context.drawImage(source, -width / 2, -height / 2)

    try {
        const blob = await canvas.convertToBlob()
        signal.throwIfAborted()
        return blob
    } finally {
        canvas.width = canvas.height = 0
    }
}

export function outputSize(
    crop: ImageCrop,
    image: FileUploadImage,
    ratio: number | null,
) {
    const {
        automaticallyResizeImagesToWidth: resizeWidth,
        automaticallyResizeImagesToHeight: resizeHeight,
        automaticallyResizeImagesMode: resizeMode,
        automaticallyUpscaleImagesWhenResizing: upscale,
    } = image
    const pixels = (value: number) => Math.max(1, Math.round(value))

    // A required ratio takes precedence over a conflicting resize target.
    if (!ratio && resizeMode === 'force' && resizeWidth && resizeHeight) {
        return {
            width: upscale
                ? resizeWidth
                : Math.min(resizeWidth, pixels(crop.width)),
            height: upscale
                ? resizeHeight
                : Math.min(resizeHeight, pixels(crop.height)),
        }
    }

    const widthScale = resizeWidth && resizeWidth / crop.width
    const heightScale = resizeHeight && resizeHeight / crop.height
    const fit = resizeMode === 'cover' ? Math.max : Math.min
    const target =
        widthScale && heightScale
            ? fit(widthScale, heightScale)
            : (widthScale ?? heightScale ?? 1)
    const scale = upscale ? target : Math.min(1, target)
    const width = pixels(crop.width * scale)
    const height = pixels(crop.height * scale)

    // Round one edge first so the output still matches the ratio to the nearest pixel.
    if (!ratio) return { width, height }
    return ratio >= 1
        ? { width, height: pixels(width / ratio) }
        : { width: pixels(height * ratio), height }
}

export async function applyImageCrop(
    file: File,
    image: FileUploadImage,
    source: ImageBitmap | HTMLImageElement,
    crop: ImageCrop,
    ratio: number | null,
    circle: boolean,
    signal: AbortSignal,
    t: Translate,
): Promise<File> {
    signal.throwIfAborted()
    const { width, height } = outputSize(crop, image, ratio)
    const vector = file.type === 'image/svg+xml'
    const type = vector ? 'image/png' : file.type
    const name = vector ? `${file.name.replace(/\.svg$/i, '')}.png` : file.name
    const fill =
        type !== 'image/jpeg'
            ? image.imageEditorEmptyFillColor
            : circle
              ? (image.imageEditorEmptyFillColor ?? 'white')
              : null

    // Keep the mask transparent until its background is drawn. JPEG would flatten it to black.
    const result = await cropImage(source, crop, {
        width,
        height,
        type: fill ? 'image/png' : type,
        name,
        shape: circle ? 'circle' : 'rectangle',
    })
    signal.throwIfAborted()
    if (!fill) {
        if (result.type !== type) throw new ImageExportError()
        return result
    }

    const canvas = new OffscreenCanvas(width, height)
    const bitmap = await createImageBitmap(result)
    try {
        signal.throwIfAborted()
        const context = canvas.getContext('2d')
        if (!context)
            throw new Error(
                t('filament-forms::components.file_upload.editor.errors.draw'),
            )

        context.fillStyle = fill
        context.fillRect(0, 0, width, height)
        context.drawImage(bitmap, 0, 0)
    } finally {
        bitmap.close()
    }

    const blob = await canvas.convertToBlob({ type })
    signal.throwIfAborted()
    if (blob.type !== type) throw new ImageExportError()
    return new File([blob], name, { type: blob.type })
}

/** Returns `null` when the user needs to choose the crop before upload. */
export async function prepareImage(
    file: File,
    image: FileUploadImage,
    signal: AbortSignal,
    t: Translate,
): Promise<File | null> {
    signal.throwIfAborted()
    await checkImageType(file, image.editableSvgs, t)
    signal.throwIfAborted()
    if (file.type === 'image/svg+xml') return null

    const source = await createImageBitmap(file, {
        imageOrientation: 'from-image',
    })
    try {
        signal.throwIfAborted()
        const { width, height } = source
        const ratio = automaticRatio(image)
        let crop = { x: 0, y: 0, width, height }

        if (ratio && !matchesRatio(width, height, ratio)) {
            if (image.automaticallyOpenImageEditorForAspectRatio) return null
            crop = centerCrop(crop, ratio)
        }

        return await applyImageCrop(
            file,
            image,
            source,
            crop,
            ratio,
            false,
            signal,
            t,
        )
    } finally {
        source.close()
    }
}
