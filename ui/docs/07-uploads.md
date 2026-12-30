---
title: Uploads
---

## Introduction

The built-in `FileUpload` field is configured on the backend, in [Laravel PHP](../../laravel-php/docs/04-forms/10-file-upload.md), [Laravel Rust](../../laravel-rust/docs/04-forms/10-file-upload.md) or [Laravel Go](../../laravel-go/docs/04-forms/10-file-upload.md). This page covers reusing its picker in your own field and uploading files from your own control with `useUpload()`.

## Reusing the file picker

For a field that sends `FileUploadFieldProps`, use `builtInRenderers['file-upload']` to keep the picker, parallel upload queue, retries, image editor and [cloning rule](custom-fields#controlling-repeater-cloning). To change the presentation, [wrap the renderer](custom-components#reusing-a-built-in-renderer):

```tsx
import { builtInRenderers, type ComponentRenderer, type FileUploadFieldProps } from '@filament-hq/ui/react'

const upload = builtInRenderers['file-upload']
const gallery: ComponentRenderer<FileUploadFieldProps> = (props, context) =>
    upload({ ...props, panelLayout: 'grid' }, context)

export const components = { gallery: Object.assign(gallery, upload) }
```

The queue belongs to the picker. `useUpload()` doesn't expose that queue or the image editor. For your own renderer, `canCloneFiles` disables repeater cloning while the field holds a temporary upload, since that upload belongs to its original item.

When wrapping the picker in an import modal, keep the `uploadTarget` and `exampleCsv` props from the server. The picker sends uploads to the page action named by `uploadTarget` without sending the modal's form state. It offers `exampleCsv` as a download without changing the CSV text. A modal picker without an explicit upload target stays disabled.

## Uploading from your own control

`useUpload()` sends one file at a time to the component's upload policy, configured in [Laravel PHP](../../laravel-php/docs/04-forms/11-upload-policies.md#enabling-uploads-on-a-custom-field), [Laravel Rust](../../laravel-rust/docs/04-forms/11-upload-policies.md#enabling-uploads-on-a-custom-field) or [Laravel Go](../../laravel-go/docs/04-forms/11-upload-policies.md#enabling-uploads-on-a-custom-field). Pass it the renderer's `key`, and commit the returned `reference` to the field in `onUploaded`:

```tsx
import { canCloneFiles, type ComponentRenderer, type FieldProps, useField, useUpload } from '@filament-hq/ui/react'

const receipt: ComponentRenderer<FieldProps> = (props, { key }) => (
    <ReceiptField key={props.name} {...props} componentKey={key} />
)
receipt.canCloneValue = canCloneFiles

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

Key the control by its state path, as above, so a schema change that rebinds the field cancels its transfer. The server authorizes the reference again on submit, and an upload alone saves nothing. Never build a file URL from a field's value; [resolve it](#resolving-file-information) instead.

## Handling progress, cancellation and failure

`upload(file)` takes a browser `File`, including one from a paste or drop. `status` describes the last transfer, and `progress` the percentage sent, from 0 to 100.

Starting another upload, calling `cancel()`, disabling the hook or unmounting the component aborts the pending request. For several files at once, render one keyed control per file.

On failure, `error.status` is the HTTP status, or `0` when no response arrived, and `error.retryAfter` is the number of seconds to wait after a `429`. Call `retry()` to send the file again. Filament doesn't retry on its own.

When `error.csrfTokenMismatch` is `true`, ask the user to refresh the page before retrying. Laravel Rust and Laravel Go report these failures as `403`; Laravel PHP uses `419`.

The enclosing form blocks submission until every upload settles.

## Uploading directly to S3

Pass `direct: true` to send the file straight to S3 when the backend enables [direct uploads](../../laravel-php/docs/04-forms/11-upload-policies.md#uploading-directly-to-s3). Pass the same `chunkSize` as the backend, in kilobytes, to split large files into parts. `FileUpload` does both automatically.

Your bucket's CORS rules must allow your app's origin, `PUT` and `Content-Type`. If your app sets a `connect-src` policy, allow the bucket's origin.

## Resolving file information

`transfer.resolve(reference, signal)` looks up an existing file's size and URLs through the backend's resolve callback. Use it to show a download link:

```tsx
import type { UploadFile } from '@filament-hq/ui/react'
import { useEffect, useState } from 'react'

interface DownloadProps {
    resolve: (reference: string, signal: AbortSignal) => Promise<UploadFile>
    reference: string
}

export function Download({ resolve, reference }: DownloadProps) {
    const [file, setFile] = useState<UploadFile>()

    useEffect(() => {
        const controller = new AbortController()
        setFile(undefined)
        resolve(reference, controller.signal).then(setFile, () => {})
        return () => controller.abort()
    }, [resolve, reference])

    return file?.downloadUrl
        ? <a href={file.downloadUrl} download target="_blank" rel="noopener noreferrer">Download ({file.size} bytes)</a>
        : null
}
```

Browsers ignore `download` on cross-origin links, so serve the file with `Content-Disposition: attachment` and open the link in a new tab, which keeps the user's unsaved edits.

`UploadFile` holds the `reference`, `size` in bytes, the server-detected `mimeType`, and optional `thumbnailUrl`, `previewUrl`, `openUrl` and `downloadUrl`.
