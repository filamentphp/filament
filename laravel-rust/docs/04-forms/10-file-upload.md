---
title: File upload
---

## Introduction

Use `FileUpload` in a form in the page schema to upload files before submission. Transfers inside action modals aren't supported. The browser keeps an opaque reference, never a storage path. Pass an [upload policy](uploads) to authorize each operation and set the allowed MIME types, byte limit and storage destination.

```rust
use filament::forms::FileUpload;
use filament::Upload;

pub fn receipt_field(receipts: Upload) -> FileUpload {
    FileUpload::new("receipt")
        .upload(receipts)
        .required(true)
}
```

By default your form receives references. You can instead [submit stored paths](#submitting-stored-paths) or [return your own file IDs](#submitting-application-ids). **Existing files are denied by default in every mode**, even when the browser sends an actual storage path. Use [`resolve_existing_using()`](#showing-an-existing-file) to authorize each specific file.

## Configuring the policy and storing a file

After [installing Filament](../introduction/installation), configure `APP_KEY`, a shared private `local` disk and [temporary file cleanup](uploads#cleaning-up-files). This example assumes your application has a `User` model and authentication. It lets each signed-in user upload a receipt and keeps the resulting path in their session for the next step of a claim.

```rust
use filament::forms::{FileUpload, Form};
use filament::{Page, Panel, Upload};
use laravel::auth::Authenticate;
use laravel::OrAbort;
use serde::Deserialize;

use crate::models::User;

#[derive(Deserialize)]
struct Claim {
    receipt: String,
}

let receipts = Upload::new("receipts")
    .scope_using(|context| async move {
        let user = context.request().user::<User>().await?;

        Ok(user.map(|user| format!("user:{}", user.id)))
    })
    .max_bytes(2 * 1024 * 1024)
    .directory("claims/receipts");

let form = Form::new("claim")
    .schema([
        FileUpload::new("receipt")
            .upload(receipts)
            .required(true),
    ])
    .submit_using(|context, claim: Claim| async move {
        let user = context.request().user::<User>().await?.or_abort(403)?;
        let upload = context.upload("claim.receipt")?;
        let path = upload.store(&claim.receipt).await?;

        context.request().session()?.put(&format!("receipt.{}", user.id), path);
        Ok(())
    });

Panel::new("admin")
    .middleware(Authenticate)
    .pages([
        Page::new("claim")
            .schema([form]),
    ])
```

Register the panel as an [application provider](../panels/overview). For an optional file, use `Option<String>` and handle `None` instead of requiring a value. To keep the receipt beyond the session, authorize the write and save the returned path and owner in your database. Don't bind a temporary reference to a model column.

Use the field's **absolute component key** in `context.upload()`, including its form key and any other keyed ancestors. The policy name isn't a component key. You may reuse a policy with `.upload(receipts.clone())`, but a temporary reference belongs to the page and component that received it, including its repeater item key.

> [Authorize the target](uploads#authorizing-an-editable-field) in `scope_using()` on every request and include verified user, tenant, record and row IDs in the scope as applicable. The page resolves the field with protected form state and its bound subject, without running update hooks. A hidden field can't receive uploads or return metadata. A visible disabled field can return authorized metadata but can't accept uploads. These checks include ancestors. Neither the page query nor editable values prove access.

By default the policy accepts JPEG and PNG files from one byte to the configured maximum. Use `accepted_mime_types()` and `min_bytes()` to change these defaults. Check the [transport limits for callback schemas](uploads#sending-upload-requests) or enable [direct S3 transfers](uploads#uploading-directly-to-s3), including [native multipart uploads](uploads#uploading-in-parts) for larger files.

Submission rechecks each reference, including expiry, scope, size, detected type and any [custom acceptance check](uploads#checking-the-contents). Invalid or unavailable files cause a field error before the handler runs. `validated(false)` doesn't skip these checks on a submitted value, even a protected value submitted while disabled or hidden. Validation doesn't copy or delete files.

### Choosing whether to keep the temporary file

- `upload.store(&claim.receipt).await?` checks the file again and copies the checked bytes under a new server-generated name. The temporary source remains available until expiry. Retrying a successful copy creates a second file.
- `upload.r#move(&claim.receipt).await?` deletes the authorized temporary source after a successful copy. Rust requires `r#` because `move` is a keyword. A failed copy leaves the source available; a deletion failure leaves the permanent copy even though the operation returns an error. Both methods return an authorized existing file's path unchanged.
- `upload.temporary(&claim.receipt).await?` [hands a temporary file to your processor](uploads#processing-a-temporary-file-instead) instead. It rejects existing files. Process the file before expiry.

File writes aren't rolled back with database transactions. Schedule [cleanup](uploads#cleaning-up-files) for expired, abandoned and copied temporary files, including [incomplete S3 multipart uploads](uploads#configuring-s3-lifecycle-rules). Handle orphaned copies, replacements and deletions in your application after checking for other references. Removing a file from the field doesn't delete it from storage.

## Submitting stored paths

To receive paths instead of references, add `store_files(true)` to the field. In the claim example, save `claim.receipt` directly in the handler instead of calling `store()`. Filament calls `store()` for you, including any [custom file naming](uploads#naming-permanent-copies). An authorized existing ID becomes its trusted path without making another copy. Don't fill the field with that path later.

Storage requires a form submit handler or model persistence. It runs after the whole form validates and before the field's `submit_using()` transform and the form write. A form without a handler or persistence only validates. Live updates and actions that [validate their parent form](../actions/overview) don't store files either. Field `submit_using()` transforms can run during validation-only submissions, so keep them free of side effects. The browser still holds references.

Authorize storage in the policy before copying, not only in the form handler. If another item, the handler or a database write fails later, earlier copies remain. Keep the temporary source for retries and [clean up](uploads#cleaning-up-files) any unreferenced permanent copies, including duplicates after a retry.

### Storing a file in each repeater item

Temporary references belong to the item that uploaded them. The browser disables Duplicate for that item and its enclosing items until you remove or save those files. Filament rejects a temporary reference submitted under a different item key.

The form's submit handler receives [repeater](repeater) items as a list, not a map of browser keys. Don't build component keys from list positions. Field storage binds the policy to the current item, even after reordering:

```rust
use filament::forms::{FileUpload, Repeater};
use filament::Upload;

pub fn expenses(receipts: Upload) -> Repeater {
    Repeater::new("expenses")
        .schema([
            FileUpload::new("receipt")
                .upload(receipts)
                .store_files(true),
        ])
}
```

Your handler receives the stored path or `null` in each item's `receipt`. With multiple files, Filament keeps the list order. With `with_file_names(true)`, only `reference` changes, not `name`. Empty lists and `null` stay empty.

During submission `current_upload()` requires the same visible, enabled component and ancestors as `context.upload()`. Opting into submission while hidden or disabled still validates the protected reference but doesn't grant permission to store it.

## Submitting application IDs

Use `store_file_using()` instead of `store_files(true)` to process each new temporary reference yourself. Return a durable, nonblank `String` ID, not a `tmp:` reference or `stage:` ticket. Filament preserves authorized existing IDs and calls your callback only for new files, in order. The same timing, shape and cleanup rules apply. The last storage setter wins: `store_files(false)` clears either option and restores plain references.

For example, give each signed-in user one receipt gallery. With Laravel Rust's database support, create a `receipts` table with a unique string `id`, `user_id`, `path` and a nullable integer `position`. This field stores the new file and records it without a position until the [form saves the order](#saving-the-order-and-handling-removals):

```rust
use filament::forms::FileUpload;
use filament::Upload;
use laravel::db::{self, col, values};
use laravel::{OrAbort, str};

use crate::models::User;

pub fn gallery(receipts: Upload) -> FileUpload {
    let receipts = receipts
        .resolve_existing_using(|context, reference| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            Ok(db::table("receipts")
                .filter(col("user_id").eq(user.id))
                .filter(col("position").is_not_null())
                .filter(col("id").eq(reference))
                .value("path")
                .await?)
        });

    FileUpload::new("receipts")
        .upload(receipts)
        .multiple(true)
        .reorderable(true)
        .store_file_using(|context, reference| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            let path = context.current_upload()?.store(&reference).await?;
            let id = str::uuid().to_string();
            db::table("receipts")
                .insert(values! { id: &id, user_id: user.id, path: path })
                .await?;
            Ok(id)
        })
}
```

Pass the signed-in user's policy from the first example to `gallery()`. The callback owns storage: Filament doesn't also copy the file. To use another service, [read the checked bytes](uploads#processing-a-temporary-file-instead) with `context.current_upload()?.read(&reference).await?` and return the ID the service assigns.

## Showing an existing file

Fill the form with an application ID rather than a disk path. For example, to display the signed-in user's saved receipt, register the [existing receipt resolver](uploads#resolving-an-existing-file) on `receipts`. Then add this callback to the form before `schema()`:

```rust
use filament::forms::Form;
use laravel::OrAbort;
use serde_json::json;

use crate::models::User;

Form::new("claim")
    .fill_using(|context| async move {
        let user = context.request().user::<User>().await?.or_abort(403)?;
        let path = context.request().session()?.get::<String>(&format!("receipt.{}", user.id));

        Ok(json!({ "receipt": path.map(|_| "current-receipt") }))
    })
```

Without `resolve_existing_using()`, the upload rejects existing IDs. Resolve each ID against the current user's authorized files on the server. Never interpret the supplied value as a path. Keep the ID stable across requests and avoid whitespace that Laravel's input middleware may trim.

By default the browser fetches metadata for each existing reference. Use `fetch_file_information(false)` to skip those requests when you don't need sizes, previews or links. The field can still display a [supplied name](#keeping-display-names-separately). This fixed setting doesn't change authorization or validation on submission.

## Accepting multiple files

```rust
use filament::forms::{FileUpload, FileUploadLayout};
use filament::Upload;

pub fn receipt_gallery(receipts: Upload) -> FileUpload {
    FileUpload::new("receipts")
        .upload(receipts)
        .multiple(true)
        .min_files(1)
        .max_files(5)
        .max_parallel_uploads(2)
        .reorderable(true)
        .layout(FileUploadLayout::Grid)
}
```

Use `Vec<String>` in your handler. The field submits an ordered list of distinct references, empty by default. Call `store()` for each reference in order unless you enabled field storage. The minimum defaults to zero. The maximum must be positive and at least the minimum. It defaults to 30 for multiple files and must be one for a single file. `max_files(None)` restores the default. Use `max_files()`, not a repeater's `max_items()`.

The browser transfers up to two files in parallel by default. `max_parallel_uploads()` takes a positive number. Check your [server rate limits](uploads#limiting-requests) before raising the file count. Fields using the same upload share the intake, signing and metadata allowances.

### Keeping display names separately

`with_file_names(true)` replaces **each** string with an object containing only `reference` and `name`. Use the same shape when filling the form. For example:

```rust
use filament::forms::{FileUpload, Form};
use filament::Upload;
use laravel::OrAbort;
use serde::Deserialize;

use crate::models::User;

#[derive(Deserialize)]
struct Receipt {
    reference: String,
    name: String,
}

#[derive(Deserialize)]
struct Claim {
    receipts: Vec<Receipt>,
}

pub fn claim_form(receipts: Upload) -> Form {
    Form::new("claim")
        .schema([
            FileUpload::new("receipts")
                .upload(receipts)
                .multiple(true)
                .with_file_names(true),
        ])
        .submit_using(|context, claim: Claim| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            let upload = context.upload("claim.receipts")?;
            let mut files = Vec::new();

            for receipt in claim.receipts {
                let path = upload.store(&receipt.reference).await?;
                files.push((path, receipt.name));
            }

            context.request().session()?.put(&format!("receipts.{}", user.id), files);
            Ok(())
        })
}
```

The name is **untrusted display text**, not proof of the original filename or type. It must be nonblank, at most 255 UTF-8 bytes and contain no slash, backslash or ASCII control character. Never use it for a storage key or extension. Escape it when displaying it.

### Saving the order and handling removals

Use the form's `submit_using()` to reconcile the ordered IDs with the current user's authorized membership. For the [gallery field](#submitting-application-ids), add a `receipt_cleanup` table with a `receipt_id` column. A worker processes these deletion requests **only after the transaction commits**. Use `gallery_form(gallery(receipts))` in your page schema:

```rust
use filament::forms::{FileUpload, Form};
use laravel::db::{self, col, values};
use laravel::OrAbort;
use serde::Deserialize;
use serde_json::json;

use crate::models::User;

#[derive(Deserialize)]
struct Gallery {
    receipts: Vec<String>,
}

pub fn gallery_form(field: FileUpload) -> Form {
    Form::new("gallery")
        .fill_using(|context| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            let ids: Vec<String> = db::table("receipts")
                .filter(col("user_id").eq(user.id))
                .filter(col("position").is_not_null())
                .order_by("position")
                .pluck("id")
                .await?;
            Ok(json!({ "receipts": ids }))
        })
        .schema([field])
        .submit_using(|context, gallery: Gallery| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            db::transaction(async move |_| {
                let owned = || db::table("receipts").filter(col("user_id").eq(user.id));
                let previous: Vec<String> = owned()
                    .filter(col("position").is_not_null())
                    .pluck("id")
                    .await?;

                for (position, id) in gallery.receipts.iter().enumerate() {
                    owned()
                        .filter(col("id").eq(id))
                        .update(values! { position: position as i64 })
                        .await?;
                }

                for id in previous {
                    if !gallery.receipts.contains(&id) {
                        owned()
                            .filter(col("id").eq(&id))
                            .update(values! { position: None::<i64> })
                            .await?;
                        db::table("receipt_cleanup")
                            .insert(values! { receipt_id: id })
                            .await?;
                    }
                }
                Ok(())
            }).await
        })
}
```

This assumes the owner may reorder and remove any of their receipts. If concurrent edits are possible, serialize writes per gallery and reject stale versions. Before deleting, the worker must recheck that the file is still detached and unused elsewhere. Also sweep abandoned copies and unassigned rows left by failed submissions. Never delete during validation, in a field callback, or from a list of removed paths sent by the browser.

## Changing upload requirements together

Build the field and its policy together in a section's `schema()` callback. Here a badge must be a single square PNG; other attachments may include PDFs. Keeping `multiple(true)` in both branches preserves the list shape:

```rust
use filament::forms::{FileUpload, FileUploadImage, Form, Select};
use filament::schemas::{Component, Section};
use filament::{Context, Schema, Upload};

pub fn attachments(policy: Upload) -> Form {
    let files = Section::new("Attachments")
        .schema(move |context: Context| {
            let policy = policy.clone();
            async move {
                let badge = context.get("kind") == "badge";
                let upload = if badge {
                    policy
                        .accepted_mime_types(["image/png"])
                        .max_bytes(512 * 1024)
                } else {
                    policy
                        .accepted_mime_types(["image/png", "application/pdf"])
                        .max_bytes(2 * 1024 * 1024)
                };
                Ok(Schema::new([
                    FileUpload::new("files")
                        .upload(upload)
                        .multiple(true)
                        .min_files(1)
                        .max_files(if badge { 1 } else { 5 })
                        .image(badge.then(|| FileUploadImage::new().aspect_ratio(1.0))),
                ]))
            }
        });

    Form::new("attachments")
        .schema([
            Component::from(Select::new("kind")
                .options([("badge", "Badge"), ("documents", "Documents")])
                .required(true)
                .live(true)),
            files.into(),
        ])
}
```

Pass an authorized policy to `attachments()` and add your form handler. `live(true)` refreshes the displayed settings. The server resolves the policy again at intake and submission. Submission checks every current file against the current policy, count and image limits. Users can select either branch, so don't use `kind` as proof of permission. Check [request limits for callback schemas](uploads#sending-upload-requests).

## Configuring the controls

```rust
use filament::forms::FileUpload;
use filament::Upload;

pub fn receipts_field(receipts: Upload) -> FileUpload {
    FileUpload::new("receipts")
        .upload(receipts)
        .multiple(true)
        .append_files(false)
        .pasteable(false)
        .removable(false)
        .previewable(false)
        .openable(true)
        .downloadable(true)
        .placeholder("Choose receipt images")
        .uploading_message("Sending receipt…")
        .upload_failed_message("Couldn't upload the receipt.")
}
```

<DynamicSetting language="rust" methods="append_files() reorderable() removable() pasteable() previewable() openable() downloadable() placeholder() uploading_message() upload_failed_message()" expressions="browser" />

The default `FileUploadLayout::List` layout shows one row per file with a small image preview. Use `previewable(false)` for text-only rows or `layout(FileUploadLayout::Grid)` for large previews. `FileUploadLayout::Avatar` requires a maximum of one file and doesn't enable image processing by itself.

By default new files go last, pasting, removal and previews are enabled, and reordering, opening and downloading are off. The placeholder invites selection; the messages describe an active or failed transfer, not server validation. Empty text restores the browser defaults.

Set `thumbnail_url_using()` on the upload to supply a smaller image or a raster thumbnail you generate for a document, such as a PNG of a PDF's first page. Without a thumbnail, the field displays the full-size image or a document icon. It uses native players for audio and video. `open_url_using()` supplies a separate link for opening the file, falling back to `preview_url_using()`. Editing uses the full-size preview. Downloading uses `download_url_using()`.

The field offers Open for [supported media](../../../ui/docs/07-uploads.md#providing-previews-and-links), PDFs and plain text when the server can detect the type. It doesn't embed documents or open raw SVG or HTML. Serve untrusted files from a separate origin without application cookies and force downloads with `Content-Disposition: attachment`.

[Provide trusted links](uploads#resolving-an-existing-file) and authorize access when serving the files. These controls only affect the browser. Enforce any restrictions on removal or ordering in your handler against the original authorized record.

### Mapping extensions to MIME types

When a browser doesn't recognize an extension, give it a hint with `mime_type_map()`:

```rust
use filament::forms::FileUpload;
use filament::Upload;

pub fn receipt_field(receipts: Upload) -> FileUpload {
    FileUpload::new("receipt")
        .upload(receipts)
        .mime_type_map([("jfif", "image/jpeg")])
}
```

Use lowercase ASCII letters and digits without the leading dot. Each call replaces the fixed map. Every mapped MIME type must already be accepted by the upload. These hints don't change server-side detection or storage names.

## Editing and resizing images

Use `image()` with an upload limited to JPEG, PNG and WebP. JPEG and PNG are accepted by default. To also accept WebP, add `.accepted_mime_types(["image/jpeg", "image/png", "image/webp"])` to the policy. Transforming WebP requires a browser that can export WebP from a canvas. Processing an animated image flattens it to a single frame. To preserve the original, [validate without transforming it](#validating-images-without-transforming-them).

For a square avatar, give `avatars` its own authorization scope and use the `avatar()` preset:

```rust
use filament::forms::FileUpload;
use filament::Upload;

pub fn avatar_field(avatars: Upload) -> FileUpload {
    FileUpload::new("avatar")
        .upload(avatars)
        .avatar()
}
```

This sets single-file mode, a maximum of one file, the avatar layout and a square 500 × 500 `Cover` target without upscaling. It doesn't enable the editor or a circular crop. Call `image()` afterwards to replace the preset's image settings. `FileUploadImage::new()` leaves the aspect ratio free, with no editor, circular mask, resizing, upscaling or fill color. For example:

```rust
use filament::forms::{FileUpload, FileUploadImage, FileUploadResizeMode};
use filament::Upload;

pub fn avatar_field(avatars: Upload) -> FileUpload {
    FileUpload::new("avatar")
        .upload(avatars)
        .avatar()
        .image(
            FileUploadImage::new()
                .editor(true)
                .aspect_ratio(1.0)
                .circle(true)
                .resize_width(400)
                .resize_height(400)
                .resize_mode(FileUploadResizeMode::Contain)
                .fill_color("#ffffff"),
        )
}
```

Set `aspect_ratio()` to a positive, finite width divided by height. `circle(true)` requires `aspect_ratio(1.0)`. A required ratio takes precedence over conflicting resize targets. `viewport_width()` and `viewport_height()` set the editor area, 600 by 400 pixels by default, not the output size. All supplied dimensions must be positive.

To offer additional crops, enable the editor and set `aspect_ratio_options()` to a list of positive, finite ratios. The list is empty by default and can't be used with `circle(true)`. For example, accept square, 4:3 and 16:9 photos:

```rust
use filament::forms::FileUploadImage;

FileUploadImage::new()
    .editor(true)
    .aspect_ratio(1.0)
    .aspect_ratio_options([4.0 / 3.0, 16.0 / 9.0])
```

Pass these settings to `image()`. With `aspect_ratio()` set, the server accepts that ratio or any of the additional options. Omit `aspect_ratio()` or set it to `None` to allow free cropping alongside the presets.

By default, the browser transforms the file before transfer. `Contain` fits within the target, `Cover` fills it and `Force` can stretch to both dimensions. Use `upscale(true)` to allow enlarging small images. Each `image()` call replaces the previous options; `image(None)` disables image mode.

Browser processing and editing follow EXIF orientation by default. Set `orient_from_exif(false)` on `FileUploadImage` to work with the stored orientation instead. This doesn't change server dimension checks or the original bytes sent in validation-only mode.

### Checking image dimensions

Resize targets don't enforce a size on the server. Pass these settings to `image()` to require a width of 800 to 2400 pixels and a height of 600 to 1800 pixels:

```rust
use filament::forms::FileUploadImage;

FileUploadImage::new()
    .min_width(800)
    .max_width(2400)
    .min_height(600)
    .max_height(1800)
```

Each limit is optional, positive and inclusive. Pass `None` to clear it. A minimum can't exceed its maximum. These settings stay on the server and apply to both new and existing files on submission, whether or not the browser transforms the image.

The server reads the image header to check for positive dimensions, these limits and any required ratio, allowing ratio rounding to the nearest pixel. It uses the stored pixel orientation, not the rotation specified by EXIF. This isn't a full decode and doesn't verify browser transformations. To enforce limits at intake and on every read, use [Upload::accept_using()](uploads#checking-the-contents). Decode, scan or re-encode untrusted images as appropriate before publishing them.

### Validating images without transforming them

Use `validate_only(true)` to upload the original bytes and check dimensions and ratios on submission. For example, accept square or 4:3 images without cropping them:

```rust
use filament::forms::FileUploadImage;

FileUploadImage::new()
    .validate_only(true)
    .min_width(800)
    .aspect_ratio(1.0)
    .aspect_ratio_options([4.0 / 3.0])
```

Unmodified files retain EXIF metadata, which may include location data. In this mode, `aspect_ratio_options()` requires `aspect_ratio()`. Omit both to accept any ratio. You can't combine `validate_only(true)` with `editor(true)`, `crop_only(true)`, `circle(true)`, `import_svg(true)`, resize targets or a fill color.

### Prompting for a crop only when needed

By default, with the editor off, the browser centers the crop when a new image doesn't match the required ratio. To let users choose the crop instead, pass these settings to `image()`:

```rust
use filament::forms::FileUploadImage;

FileUploadImage::new()
    .aspect_ratio(16.0 / 9.0)
    .crop_only(true)
```

`crop_only(true)` requires a fixed `aspect_ratio()` and `editor(false)` (the default). The browser opens a simplified crop dialog only for images that don't match the ratio. Users can't edit the image again after upload.

### Importing SVG files as PNG images

To let users import a local SVG, enable `import_svg(true)` alongside `editor(true)`. The policy must accept `image/png`. Don't add `image/svg+xml` to the upload's allowed types.

```rust
use filament::forms::FileUploadImage;

FileUploadImage::new()
    .editor(true)
    .import_svg(true)
```

SVG import is off by default. When the user selects **Apply**, the browser converts the SVG to a PNG and uploads only the PNG. Canceling sends nothing. The server doesn't accept the original SVG, and the PNG doesn't preserve editable vector data.
