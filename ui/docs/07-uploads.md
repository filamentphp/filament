---
title: Uploads
---

## Introduction

Use the built-in `FileUpload` field to choose, drop or paste files. Configure the field's upload policy in [Laravel PHP](../../laravel-php/docs/04-forms/file-upload), [Laravel Rust](../../laravel-rust/docs/04-forms/file-upload) or [Laravel Go](../../laravel-go/docs/04-forms/file-upload). Uploads accept JPEG and PNG by default. Specify other allowed MIME types on the server. The field receives them as `acceptedFileTypes`, with `minSize` and `maxSize` in kilobytes. Without `minSize`, any nonempty file passes. Browser checks provide feedback only.

## Reusing the file picker

For a custom field that sends the same props and enforces the same submission checks, render `FileUpload` inside the form. For example, you can change the layout without handling transfers yourself:

```tsx
import { canDuplicateFiles, type ComponentRenderer, FileUpload, type FileUploadFieldProps } from '@filament-hq/ui/react'

const gallery: ComponentRenderer<FileUploadFieldProps> = (props, _children, _schema, key) => (
    <FileUpload {...props} componentKey={key} panelLayout="grid" />
)
gallery.canDuplicateValue = canDuplicateFiles

export const components = { gallery }
```

A single field holds a reference or `null`. A multiple field holds an ordered array, even when transfers finish out of order. With `withFileNames`, each item is `{ reference, name }` instead of a string. Treat the name as untrusted display text. A replacement keeps the previous value until the server accepts the new one. Removing an item changes the form, not the stored file.

Use `canDuplicateFiles` with these value shapes to [disable repeater duplication](custom-components#controlling-repeater-duplication) while the field contains temporary references. Each temporary reference belongs to its original item.

If the browser doesn't recognize an extension, `mimeTypeMap` can supply a picker hint such as `{ "jfif": "image/jpeg" }`. The browser uses the mapping when its reported type isn't accepted. The panel still detects the type from the bytes and checks it against the upload's allowed types.

By default, the field shows one row per file with a small image preview, and adds new files at the end. Set `previewable` to `false` for text-only rows or `panelLayout` to `grid` for large previews. Set `avatar` for a single circular preview. With `reorderable`, users can drag files into place or use the handle's menu or keyboard controls. Set `deletable` to `false` to hide the remove button.

Set `fetchFileInformation` to `false` to skip existing file lookups. The field can still show a supplied name, but it won't have the size, preview or links for those files. The server still checks the references on submission.

### Providing previews and links

The field displays JPEG, PNG, GIF, WebP, AVIF, BMP and ICO images and uses native audio and video controls. Support depends on the server's type detector and the browser's decoders. To show a PDF or another document, generate a raster image such as a PNG of the first page and return its authorized `thumbnailUrl`. The field doesn't generate thumbnails or embed documents. Without a thumbnail, it shows a file icon.

Enable `openable` to open a file in a separate tab. The field uses the authorized `openUrl` when present and falls back to `previewUrl` otherwise. Supply `openUrl` alone if you want to offer Open without loading the original into the page. The field offers this action for the media types above, PDFs and plain text. It doesn't preview or open raw SVG or HTML originals. Serve untrusted originals from a separate origin without application cookies, with the correct `Content-Type` and `X-Content-Type-Options: nosniff`. File type detection alone doesn't make the content safe.

For `downloadable`, provide a `downloadUrl` that returns `Content-Disposition: attachment`. Browsers can ignore the `download` attribute on cross-origin links. The field opens inline responses in a separate tab so the user keeps their draft. When users click Open or Download, or start editing a remote image, the field requests fresh links from the panel. This doesn't extend a temporary reference's lifetime or revoke previously issued URLs. Protect the routes that serve the files even when you hide previews or actions.

For a saved image, supply an optional `thumbnailUrl` to display a smaller version. Editing always uses the full `previewUrl`, even when a thumbnail is available. If a remote preview fails to load, the field requests fresh metadata once before offering a manual retry. Allow CORS for cross-origin image editing and `blob:` in your `img-src` or `media-src` policy for local previews. Authorize each URL separately.

### Processing images

The browser processes images only when `image` is set. The server sets it when the field has an image editor, an automatic crop or resize, or opens the editor for an aspect ratio. Without it, the browser sends the original bytes and the server checks any required aspect ratio on submission, using the dimensions as stored. Checks on the submitted file also apply to existing references.

Processing re-encodes JPEG, PNG and explicitly allowed WebP images with their EXIF orientation. Set `orientImagesFromExif` to `false` to crop and edit the stored pixels without applying the camera rotation. Re-encoding removes metadata, flattens animation and can reduce quality. WebP processing requires a browser that can export WebP from a canvas.

With `automaticallyCropImagesToAspectRatio`, an image that doesn't match `imageAspectRatio` is cropped from the center. With `automaticallyOpenImageEditorForAspectRatio`, the user chooses the crop in a dialog instead. `imageAspectRatio` alone doesn't crop.

Images are resized to `automaticallyResizeImagesToWidth` and `automaticallyResizeImagesToHeight` after cropping. The `cover` mode is the default, and images smaller than the target are enlarged unless `automaticallyUpscaleImagesWhenResizing` is `false`.

`imageEditor` adds an Edit button with rotation, flipping and precise adjustments. Without it, the dialog opened for an aspect ratio only offers pan and zoom. The editor offers the `imageEditorAspectRatioOptions` ratios, where `null` is a free crop, or `imageAspectRatio` otherwise. `circleCropper` masks the editor's crop as a circle at 1:1. Automatic crops are never masked.

To import a local SVG, enable `editableSvgs` with the image editor and allow PNG on the panel. The browser rasterizes the SVG before displaying it in the editor. Only the resulting PNG is uploaded when the user selects **Apply**. After saving, the vector source is unavailable. SVG import doesn't authorize SVG files on the server.

## Uploading from your own control

Use `useUpload()` in a [custom field or editor](custom-components#writing-a-custom-field) to send one file at a time. Attach an upload policy to the server-side schema component in [Laravel PHP](../../laravel-php/docs/04-forms/uploads), [Laravel Rust](../../laravel-rust/docs/04-forms/uploads) or [Laravel Go](../../laravel-go/docs/04-forms/uploads). Pass the renderer's fourth argument, the absolute component key, to the hook.

Each request goes to the page's methods URL with the current form values so the server can resolve the component. Uploads aren't available in action modal schemas. A transfer doesn't submit the form or run field update hooks. Missing or hidden components and components without an upload policy can't receive uploads or resolve metadata. A visible disabled field can still display authorized files. Check the current user and record in your server-side scope. Neither the key nor editable form values prove access.

Keep only the returned `reference` in the form. On submission, the server must authorize it again and choose whether to store or process the file. A successful upload alone doesn't save a record. Never construct an upload URL from an editable field or turn a submitted value into a preview link.

For example, add the following `components` to your [page resolver](custom-components#introduction) for a backend field of type `receipt`. Key the React control by its state path so a dynamic schema that changes the binding cancels the previous transfer.

```tsx
import { canDuplicateFiles, type ComponentRenderer, type FieldProps, useField, useUpload } from '@filament-hq/ui/react'

const receipt: ComponentRenderer<FieldProps> = (props, _children, _schema, key) => (
    <ReceiptField key={props.name} {...props} componentKey={key} />
)
receipt.canDuplicateValue = canDuplicateFiles

export const components = { receipt }

function ReceiptField(props: FieldProps & { componentKey: string }) {
    const field = useField(props)
    const transfer = useUpload({
        componentKey: props.componentKey,
        disabled: props.disabled,
        onUploaded: (file) => field.commit(file.reference),
    })

    return (
        <div>
            <label htmlFor={field.id}>{props.label}</label>
            <input
                id={field.id}
                type="file"
                disabled={transfer.disabled}
                aria-required={props.required}
                aria-invalid={!!field.error}
                aria-describedby={`${field.descriptionId} ${field.errorId}`}
                onChange={(event) => {
                    const file = event.target.files?.[0]
                    if (file) void transfer.upload(file)
                    event.target.value = ''
                }}
            />
            <p id={field.descriptionId}>{props.helperText}</p>
            <p id={field.errorId}>{field.error}</p>
            <p role="status">
                {transfer.status === 'uploading' && `Sending: ${transfer.progress}%`}
                {transfer.status === 'uploaded' &&
                    typeof field.value === 'string' &&
                    field.value.startsWith('tmp:') && 'Ready to save.'}
                {transfer.status === 'cancelled' && 'Upload cancelled.'}
                {transfer.error && 'Could not upload the receipt.'}
            </p>
            {(transfer.status === 'uploading' || transfer.retry) && (
                <button type="button" onClick={transfer.cancel}>
                    {transfer.retry ? 'Dismiss' : 'Cancel'}
                </button>
            )}
            {transfer.retry && (
                <button type="button" disabled={transfer.disabled} onClick={transfer.retry}>Retry</button>
            )}
        </div>
    )
}
```

## Handling progress, cancellation and failure

Call `upload(file)` with a browser `File`, including one from a paste or drop. `progress` measures the percentage of the file transfer sent, from 0 to 100. At 100 the server may still be checking or storing the file. Apply the result synchronously in `onUploaded`, which runs only for the current successful upload. An editor should insert into its current draft rather than replacing it with the text from when the request started.

`status` describes the last transfer. Read the current reference from the field, since submitting the form can clear it or replace it with a permanent identifier.

Starting another upload replaces the previous request. Calling `cancel()`, disabling the hook, changing the page URL, `componentKey`, `chunkSize` or `direct`, or unmounting the component aborts the pending request. Key each upload owner by its stable identity so switching records unmounts the old owner even when both use the same URL. For concurrent uploads, render one keyed owner per file.

The enclosing Filament form blocks submission and actions that validate the parent form until all its uploads settle. It doesn't automatically submit afterwards. Outside a Filament form, manage submission in your application.

Neither failure nor cancellation commits a value. On failure, `error.status` gives the HTTP status, or zero when no response arrived. Handle access denials separately from validation failures and network problems. Call `retry()` to try the failed file again or `cancel()` to dismiss it. Cancellation or a lost response doesn't guarantee that the server stopped writing. Arrange cleanup of abandoned temporary files. Clearing a form value doesn't delete a stored file.

When the panel responds with `429`, use `error.retryAfter` to tell the user how many seconds to wait, if the server provides it. Filament doesn't retry automatically. Uploads and metadata lookups have separate limits.

## Uploading directly to S3

By default, the hook sends the file to your panel even if the temporary disk uses S3. To send the bytes straight to storage, enable direct uploads on the server and pass `direct: true` to `useUpload()`. Configure a private bucket with a separate HTTPS origin and CORS allowing your application origin, `PUT`, `Content-Type` and any signed request headers. Allow the storage origin in your application's `connect-src` policy if you use one.

For a whole file, the hook asks the panel for a short-lived upload ticket, sends the file to the signed URL without the panel's CSRF header or cookies, then returns the ticket to the panel. A successful `PUT` alone doesn't call `onUploaded`. The panel rechecks access, reads the staged file and validates its contents before returning a reference to a separate temporary copy. Retrying a whole file starts with a fresh ticket. Set lifecycle rules for abandoned staging objects as well as expired temporary files.

## Splitting a file into parts

Only direct S3 uploads support `chunkSize`. Choose a part size in kilobytes on the panel, from 5120 (5 MiB) through 5242880 (5 GiB), large enough for the largest allowed file to fit in 1,000 parts. `FileUpload` uses it automatically. For a custom control, pass `direct: true` and the same `chunkSize` to `useUpload()`. With no part size, or for a file no larger than one part, the browser sends one `PUT`. Uploads through the panel always send the whole file in one `POST`.

Larger files use S3 multipart upload. The browser sends up to three parts concurrently per file and reports progress across the whole file. Allow one panel request per part plus requests to start and complete the upload in your rate limits. Each signed URL lasts at most five minutes. The upload ticket lasts one hour.

If a part fails, `retry()` requests fresh URLs for unfinished parts and skips successful ones. Starting the upload, signing a part and sending a part each time out after a minute without progress. Completion can take longer while the panel checks the assembled file. If the final response is lost, retrying asks the panel to check the completed file again without resending the parts. After the ticket expires, retrying starts a new upload.

The browser keeps the ticket, initial form values and completed part numbers in memory for this selection only. Cancelling, dismissing a failure, replacing the file or unmounting the control asks the panel to abort the upload using the initial values, so it can still locate a removed row. The server checks access again. Closing the tab or losing connectivity can prevent cleanup. Configure S3 lifecycle rules to abort incomplete multipart uploads.

## Resolving authorized metadata

Pass `transfer.resolve` from `useUpload()` to your download control to look up an existing identifier or refresh an expiring URL. Filament denies existing identifiers by default. Configure a server callback to look up the file for the current user and record. Discard previous metadata when the reference or owner changes. Stop the request when you no longer need it, and handle denial without falling back to a client path.

```tsx
import type { UploadFile } from '@filament-hq/ui/react'
import { useEffect, useState } from 'react'

interface DownloadProps {
    resolve: (reference: string, signal: AbortSignal) => Promise<UploadFile>
    reference: string
}

export function Download({ resolve, reference }: DownloadProps) {
    const [result, setResult] = useState<{ file: UploadFile, owner: DownloadProps['resolve'] }>()
    const file = result?.owner === resolve && result.file.reference === reference ? result.file : undefined

    useEffect(() => {
        const controller = new AbortController()
        void resolve(reference, controller.signal).then(
            (file) => {
                if (!controller.signal.aborted) setResult({ file, owner: resolve })
            },
            () => {
                if (!controller.signal.aborted) setResult(undefined)
            },
        )
        return () => controller.abort()
    }, [resolve, reference])

    return file?.downloadUrl
        ? <a href={file.downloadUrl} download target="_blank" rel="noopener noreferrer">Download ({file.size} bytes)</a>
        : null
}
```

## Using the HTTP protocol

Send `POST` requests to the page's `methodsUrl`, preserving its query parameters. Include the session's CSRF header, `Accept: application/json` and `X-Filament-Upload` for the operation. Send the absolute `component` key, the owning `form` key and current `state` alongside the operation-specific properties below. Outside a form, omit `form` and send `{}` for `state`. For example, a lookup sends `{ "form": "order", "component": "order.receipt", "state": { "receipt": "receipt-42" }, "reference": "receipt-42" }`.

- For a standard upload, use `X-Filament-Upload: upload` and send `multipart/form-data` with `component`, `form` if applicable, a JSON string for `state` and a `file` part. Expect `201`.
- For a direct upload, send JSON `{ "size": 123 }` with `X-Filament-Upload: sign`. The `200` response contains `ticket`, `url` and `headers`. Send a raw `PUT` to that URL with those headers and the file as the body. After storage accepts it, send JSON `{ "ticket": "…" }` back to the panel with `X-Filament-Upload: finish` and expect `201`.
- For metadata, use `X-Filament-Upload: metadata` with `reference` and expect `200`.

For S3 multipart uploads, send JSON to the same panel endpoint with the following `X-Filament-Upload` values:

1. `start`: send the total byte count, for example `{ "size": 7340032 }`, and expect `200` with `{ "ticket": "…" }`.
2. `sign-part`: send `{ "ticket": "…", "partNumber": 1 }` for each part, numbered from 1 in file order. The `200` response contains `url` and `headers`. Send the raw slice to that URL with `PUT` and the supplied headers. Use exactly `chunkSize` kilobytes per part except for the final remainder.
3. `complete`: once storage has accepted every part, send `{ "ticket": "…" }` and expect `201`. The panel lists the parts in S3. You don't need to read or expose `ETag` headers in CORS.
4. To abandon an unfinished upload instead, use `abort` with `{ "ticket": "…" }` and expect `204`.

Completed uploads and metadata requests return `UploadFile` with `reference`, `size` in bytes, server-detected `mimeType` and optional `thumbnailUrl`, `previewUrl`, `openUrl` and `downloadUrl`. Treat `tmp:` references as opaque, short-lived values. Keep the original `File.name` separately if you need a display label. Never use it to choose a storage key or infer file type.
