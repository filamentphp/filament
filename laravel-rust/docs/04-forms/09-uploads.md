---
title: Uploads
---

## Introduction

Attach an `Upload` policy to a [file upload field](file-upload), [custom field](custom-fields) or editor in the page schema to receive files without submitting the form. Uploads in action modals aren't supported. The browser keeps an opaque reference. Handle references in your form's submit handler or [opt into field storage](file-upload#submitting-stored-paths).

**Existing files are denied by default**, even if the browser supplies a real path on the configured disk. To accept them, [authorize each file](#resolving-an-existing-file) with `resolve_existing_using()`.

## Attaching an upload policy

After [installing Filament](../introduction/installation), configure Laravel Rust's `APP_KEY` and private `local` disk on every server that handles these requests. This example lets signed-in users upload receipts for themselves. It assumes your application has a `User` model and a login flow.

```rust
use filament::forms::FileUpload;
use filament::Upload;

use crate::models::User;

let receipts = Upload::new("receipts")
    .scope_using(|context| async move {
        let user = context.request().user::<User>().await?;

        Ok(user.map(|user| format!("user:{}", user.id)))
    })
    .max_bytes(2 * 1024 * 1024);

FileUpload::new("receipt")
    .upload(receipts)
```

Pass `receipts.clone()` to reuse the same policy on another component. The name identifies the policy for rate limits and temporary storage. Start with an ASCII letter or digit and use up to 128 ASCII letters, digits, hyphens or underscores. Each call to `upload()` replaces the component's policy. You don't need a separate route or panel registration.

`scope_using()` must authorize **every operation**: intake, metadata lookup, temporary handoff and storage. Return `Ok(None)` to deny access, or a stable, nonempty scope identifying the owner. The example only fits a field that's always editable for the signed-in user. For conditional fields, tenants, records or repeater rows, [check the current editing permissions](#authorizing-an-editable-field) and include the verified IDs in the scope.

Each `Upload` callback receives an isolated `Context` for the component, including its [bound subject](subjects), protected form state and, in a repeater, `item_key()` and `item_index()`. Relative reads such as `context.get("title")` start in the component's container. Changes you make in one callback don't affect other callbacks or the form. On submission the policy sees the original component state used for validation, before submission transforms.

`max_bytes()` is required. `min_bytes()` defaults to one byte and must be positive and no larger than `max_bytes()`. Both limits apply to the complete file at intake and on every read, including existing files and submission. Set a conservative limit and apply storage quotas.

Uploads accept `image/jpeg` and `image/png` by default. To replace both defaults, add `.accepted_mime_types(["application/pdf"])` for PDFs, for example. Use a nonempty list of exact MIME types supported by Laravel Rust's `infer` detector. Filament checks the actual size and file signature, not the browser's type or extension. Plain text and other unrecognized formats aren't supported. A signature isn't proof of a valid image, safe content or absence of malware. Decode, scan or re-encode files as your use case requires before publishing them.

### Limiting requests

Each upload allows 60 intake requests per minute per client. Whole-file uploads through the panel, `finish`, `complete` and `abort` share that allowance. Signing has a separate allowance of the same size, shared by `sign`, `start` and `sign-part`. For example, `.rate_limit(30)` allows 30 intake requests plus 30 signing requests. An [eight-part transfer](#uploading-in-parts) needs nine signing requests and one intake request. Metadata requests have their own limit of 60 per minute. Set `.metadata_rate_limit(30)` to change it. Both limits must be positive.

Laravel Rust's `Throttle` middleware counts requests by authenticated user or, for guests, by IP address. Each panel and upload name has separate counts, regardless of query parameters. Use a shared default cache store across servers. Exceeding a limit returns `429` with a `Retry-After` header.

### Authorizing an editable field

Filament resolves the page and form for every upload operation without running update hooks or submitting the form. Missing or hidden components and components without a policy return `404`. Disabled components return `403` for writes but can display authorized metadata. These checks include the component's ancestors. Recheck permissions in `scope_using()` even if metadata lookup already succeeded. Never rely on posted form state, a browser item key or a previous permission check.

For example, suppose post owners may attach an image only to a comment with a nonblank saved body. Use `?post=42&comment=7` as selectors, not proof of access. With your application's `Post`, `Comment` and `User` models, define this policy for the field:

```rust
use filament::Upload;

use crate::models::{Comment, Post, User};

#[laravel::query]
struct Selection {
    post: u64,
    comment: u64,
}

Upload::new("comment-image")
    .scope_using(|context| async move {
        let request = context.request();
        let Some(user) = request.user::<User>().await? else {
            return Ok(None);
        };
        let selected = request.query::<Selection>().await?;
        let Some(post) = Post::query()
            .filter(Post::user_id.eq(user.id))
            .find(selected.post)
            .await? else {
            return Ok(None);
        };
        let Some(comment) = Comment::query()
            .filter(Comment::post_id.eq(post.id))
            .find(selected.comment)
            .await? else {
            return Ok(None);
        };

        Ok((!comment.body.trim().is_empty()).then(|| {
            format!("user:{}:post:{}:comment:{}:image", user.id, post.id, comment.id)
        }))
    })
    .max_bytes(2 * 1024 * 1024)
```

Use the same authorized target for the actual form write. If you can't verify a row or the field's current editability on the server, deny the operation. For unsaved rows, you can instead issue a server-owned draft ID and look it up on every request.

### Checking the contents

If you only need to check image dimensions on submission, set [image limits on the field](file-upload#checking-image-dimensions) instead of checking each upload and read.

Add `accept_using()` to apply your own checks after the size and MIME limits. For example, allow smaller JPEGs than PNGs:

```rust
use filament::Upload;

pub fn limit_jpegs(receipts: Upload) -> Upload {
    receipts.accept_using(|_, bytes, mime_type| async move {
        Ok(mime_type != "image/jpeg" || bytes.len() <= 512 * 1024)
    })
}
```

Pass `limit_jpegs(receipts)` to `upload()`. The callback receives `Context`, the full `laravel::storage::Bytes` and the detected MIME type as a `String`. It buffers the incoming file in memory. Returning `Ok(false)` rejects intake with `422` before issuing a reference. For direct uploads the bytes are already in the private bucket. Filament repeats the check on every read of a temporary or existing file, including `resolve()`, `temporary()` and `store()`. Rejection then returns `404`, before generating links or copying the file. This check can't enable a type the detector doesn't recognize.

## Enabling uploads on a custom component

Give a [custom component](../schemas/custom-components) a key and pass its policy to `upload()`:

```rust
use filament::schemas::CustomComponent;
use filament::Upload;

pub fn editor(attachments: Upload) -> CustomComponent {
    CustomComponent::new("editor", ())
        .key("body")
        .upload(attachments)
}
```

For a [custom field](custom-fields), store the `Upload` on your field and implement `Field::upload_policy(&self) -> Option<&Upload>` by returning `Some(&self.attachments)`. In `props()` or `validate_state()`, `context.current_upload()?` gives you the operations bound to that field. Read `byte_minimum()`, `byte_limit()`, `chunk_size()`, `mime_types()` and `is_direct()` on its `definition()` to configure your renderer.

Follow the [UI uploads guide](../../../ui/docs/07-uploads.md) to register the React renderer and pass the renderer's absolute component key to `useUpload()`. Commit only `file.reference`. Keep `File.name` separately in the browser if you need a display label.

## Sending upload requests

When writing your own client, `POST` to `page.methodsUrl`, preserving the query string. Send `Accept: application/json`, the CSRF token and `X-Filament-Upload` with the operation name, without `X-Inertia`. The page's middleware applies. Send the absolute `component` key, its owning `form` key and the current form `state` in the body of **every** request. Omit `form` for page components. [Component method routing](../panels/overview#calling-component-methods) applies, including when dotted keys overlap. Omitted `state` defaults to an empty object.

- `upload`: use `multipart/form-data` with one `file` part, `form` such as `claim`, `component` such as `claim.receipt` and `state` encoded as a JSON object string. Success returns `201` and a new `tmp:` reference.
- `metadata`: send JSON such as `{ "form": "claim", "component": "claim.receipt", "state": {}, "reference": "current-receipt" }` with a temporary reference or application ID. Success returns `200` and the same reference.

Both return `reference`, `size` in bytes and `mimeType`, with optional `previewUrl`, `openUrl`, `thumbnailUrl` and `downloadUrl`. A denied scope returns `403`. Invalid, expired, unavailable or unauthorized references return `404`; missing or blank references and missing or invalid files return `422`. Inertia visits return `400`, and other media types return `415`.

JSON bodies and multipart text fields are limited to 512 KiB. The [component method limits](../panels/overview#calling-component-methods) on nesting and input count also apply. Allow up to 64 KiB for operation data outside `state`. Laravel Rust must cap multipart requests before resolving the component. The page allows the largest fixed policy's `max_bytes()` plus 512 KiB for text and 64 KiB for framing. For callback schemas the page reserves at least 16 MiB for files, not the maximum returned by the callback. Use a fixed schema or direct S3 uploads for larger files. Each resolved policy still enforces its own size limits. Requests exceeding transport limits can fail with `413` before Filament runs.

## Using private S3 storage

Temporary files use the private `local` disk by default. To use S3 instead, add `s3` to the `features` of your application's `filament-laravel` dependency in `Cargo.toml`. This also enables Laravel Rust's `s3` feature. For the `s3` disk, set `AWS_BUCKET` and `AWS_DEFAULT_REGION`. Set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` and, for temporary credentials, `AWS_SESSION_TOKEN`, or use the AWS SDK's default credential chain. For an S3-compatible service, configure `AWS_ENDPOINT` and, if required, `AWS_USE_PATH_STYLE_ENDPOINT=true`.

Use a private bucket. Don't configure `AWS_URL` or a disk `public_url`. Filament rejects disks with a public URL, but **only your bucket policy can enforce privacy**. Laravel Rust sends no per-object ACL. Block public access, grant the application read and write access to `filament-uploads/` and keep other writers out. Configure [cleanup](#cleaning-up-files) before accepting uploads.

Add `.temporary_disk("s3")` to `receipts` to keep whole-file uploads going through the panel but store the temporary files on S3. This doesn't change the permanent `disk()`.

### Uploading directly to S3

To let the browser send the bytes directly to storage, enable `direct(true)` on an upload with a private S3 temporary disk:

```rust
use filament::Upload;

pub fn direct_receipts(receipts: Upload) -> Upload {
    receipts
        .temporary_disk("s3")
        .direct(true)
}
```

Pass `direct_receipts(receipts)` to `upload()`. `FileUpload` follows this setting automatically. In a custom renderer, enable `direct: true` in [`useUpload()`](../../../ui/docs/07-uploads.md#uploading-directly-to-s3). Use a separate HTTPS origin for the bucket, reachable by both the application and browser. Configure its CORS rules to allow your application origin, `PUT`, `Content-Type` and any headers required by the signature. Whole-file uploads through the panel and metadata lookups remain available.

**A signed PUT may let the bucket accept more than `max_bytes()`.** Filament checks the declaration before signing and the actual bytes before issuing a reference, not at storage ingress. Set storage quotas and monitor usage. Leave `direct()` off if you need to enforce the limit before bytes reach the bucket.

The hook uses the page's `methodsUrl` and query string for both JSON requests. Include `form`, `component` and `state` alongside the properties shown below:

1. `POST` with `X-Filament-Upload: sign` and `{ "size": 1234 }`. Filament checks `scope_using()` and the positive integer byte count. It returns `200` with an opaque `ticket`, a signed `url` and a `headers` object, which may be empty. The signature and ticket expire after five minutes.
2. `PUT` the file to the signed URL with the returned headers, without the panel's cookies or CSRF token. Keep the URL private: anyone with it can replace the staging object until expiry.
3. `POST` with `X-Filament-Upload: finish` and `{ "ticket": "…" }`. Filament rechecks the scope and verifies the ticket for this panel, page, owning form, absolute component key, policy, temporary disk and declared size. It reads up to `max_bytes()` into memory, checks the size, signature and `accept_using()`, then writes the checked bytes to a **new** temporary key. Only this step returns `201` with the usual `tmp:` reference and metadata. Never submit a ticket or staging path as a file reference.

Both panel requests return `404` when direct uploads are disabled. A denied scope returns `403`; invalid or expired tickets and missing staging objects return `404`. Exceeding `max_bytes()` or requesting a single PUT over 5 GiB returns `413`. With `direct(true)`, setting `max_bytes()` above 5 GiB requires [multipart uploads](#uploading-in-parts). Invalid input, mismatched sizes and rejected contents return `422`.

## Uploading in parts

For native S3 multipart uploads, enable Filament's `s3` Cargo feature and [configure direct uploads](#uploading-directly-to-s3) to a private S3 temporary disk. Grant the application permission to list parts and abort multipart uploads in addition to reading and writing objects. Configure [incomplete upload cleanup](#cleaning-up-files). Local disks and uploads through the panel don't support `chunk_bytes()`.

For example, to accept PDFs from 1 KiB to 8 MiB in 5 MiB parts, pass this policy to `upload()`:

```rust
use filament::Upload;

use crate::models::User;

Upload::new("documents")
    .scope_using(|context| async move {
        let user = context.request().user::<User>().await?;

        Ok(user.map(|user| format!("user:{}:documents", user.id)))
    })
    .accepted_mime_types(["application/pdf"])
    .min_bytes(1024)
    .max_bytes(8 * 1024 * 1024)
    .temporary_disk("s3")
    .direct(true)
    .chunk_bytes(5 * 1024 * 1024)
```

Choose a part size from 5 MiB to 5 GiB, strictly below `max_bytes()`. The largest allowed file must fit into at most 1,000 parts, counting the last partial part. `FileUpload` uses a single signed PUT for files up to the part size and splits larger files. In a custom control, pass `direct: true` and the same `chunkBytes` to [`useUpload()`](../../../ui/docs/07-uploads.md). `chunk_bytes(None)` disables multipart transfers, the default.

Multipart completion, `resolve()`, `temporary()` and ordinary field validation stream the entire file to count its bytes and use the first 8 KiB to detect its type. `store()` and `r#move()` stream those checked bytes to the destination. Budget for repeated reads, request timeouts and storage buffers. **Single-PUT completion, `accept_using()`, explicit `read()` calls and image dimension checks can each buffer the full file.** Set `max_bytes()` with concurrent requests in mind.

Send each panel operation as a JSON `POST` to `page.methodsUrl`, setting `X-Filament-Upload` to the operation name. Include `form`, `component` and `state` alongside the properties shown below:

1. `start` with `{ "size": 6291456 }` declares the total bytes, which must exceed `chunk_bytes()` and meet the upload's size limits. Filament initiates the multipart upload and returns `200` with `{ "ticket": "…" }`.
2. `sign-part` with `{ "ticket": "…", "partNumber": 1 }` returns `200` with `url` and `headers`. Number parts from 1. `PUT` the corresponding bytes to that URL with the returned headers, without panel cookies or CSRF tokens. Each signature lasts at most five minutes. Repeat for each part. Each part must be exactly `chunk_bytes()` except the last, which must contain the exact remainder.
3. `complete` with `{ "ticket": "…" }` lists the parts on S3, verifies their count, order, sizes and ETags, and completes the upload with those ETags. Filament checks the private object's actual byte count, signature and `accept_using()` before returning `201` with the usual temporary reference and metadata. Never submit the ticket as a reference.

If the response is lost, retry `complete` with the same unexpired ticket. When S3 reports `NoSuchUpload`, Filament checks the finished object again. The reference lifetime starts at the object's `Last-Modified` time, not at the retry. Missing or aborted uploads return `404`, invalid files return `422` and storage failures return `5xx`.

On AWS, S3 reports a missing object as `404` only if the application has `s3:ListBucket` permission. Otherwise S3 can return `403`, which Filament treats as a storage failure. The browser then keeps the session for retry instead of starting a new upload.

To cancel an incomplete transfer, send `abort` with `{ "ticket": "…" }`. Success returns `204`. The encrypted ticket expires after one hour and binds the panel, page, owning form, absolute component key, policy, scope, temporary disk, bucket, object key, S3 upload ID, total size and part size. Filament rechecks authorization on each panel request. Unknown or disabled operations return `404`. A signed URL may still let the bucket accept excess bytes before completion. Keep URLs private and monitor storage usage.

## Storing a file on submission

Use `store()` in your form's submit handler, not when rendering or in state hooks. Have your custom field [validate](custom-fields#validating-the-value) that the value is a nonempty string. This example accepts a custom field named `receipt` and keeps the resulting path in the signed-in user's session for the next step of a claim:

```rust
use filament::forms::Form;
use filament::schemas::Component;
use laravel::OrAbort;
use serde::Deserialize;

use crate::models::User;

#[derive(Deserialize)]
struct Claim {
    receipt: String,
}

pub fn claim_form(receipt: Component) -> Form {
    Form::new("claim")
        .schema([receipt])
        .submit_using(|context, claim: Claim| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            let upload = context.upload("claim.receipt")?;
            let path = upload.store(&claim.receipt).await?;

            context.request().session()?.put(&format!("receipt.{}", user.id), path);
            Ok(())
        })
}
```

Pass your field to `claim_form()` with `.into()` and add the form to a panel page. `context.upload()` takes the **absolute component key**, not a policy name or state path. Include any keyed ancestors and the actual item key in a repeater, for example `claim.items.k3f9.receipt`. Only visible, enabled components with a policy in the submitted form are available. A temporary reference issued for another field or row won't work, even if the policy and scope match.

The form handler receives repeaters as lists. Don't guess a component key from a list position. Instead, [configure storage on the field](file-upload#storing-a-file-in-each-repeater-item) while it's still bound to its item. Don't store files in a field's `submit_using()` transform: it can also run when an action only validates its parent form.

For a durable claim, authorize the write and save the path and owner in your database instead. Don't persist the temporary token. File writes aren't rolled back with database transactions.

`store()` leaves the temporary file available for retry. Use `upload.r#move(&claim.receipt).await?` instead to delete the authorized temporary source only after a successful copy. Rust requires the `r#` prefix because `move` is a keyword. Both methods return an authorized existing file's path without copying or deleting it. A move isn't atomic: a deletion error fails the operation but leaves the permanent copy. After a successful move, the temporary reference no longer works.

Even within one S3 bucket, `r#move()` writes the checked bytes through your server under a new name. Budget for a full read and write. General purpose S3 buckets don't support an atomic rename, and copying by key alone could copy a different version from the one you validated.

`store()` checks the scope and contents again. It writes the exact bytes it checked to `uploads/` on `local` by default. To change the destination, add `.disk("local").directory("claims/receipts").name_prefix("receipt-")` to the upload. Each directory segment and nonempty prefix follows the upload name rules. Keep the directory outside `filament-uploads/`. Never use a client filename or extension.

If the permanent destination is S3, Laravel Rust's streaming writer supports up to 10,000 × 8 MiB per file. Keep `max_bytes()` within that ceiling even if your browser's multipart settings allow larger files. Configure incomplete multipart cleanup on that destination too.

<DynamicSetting language="rust" methods="disk() directory() name_prefix()" expressions="none" />

For example, group new receipts by the authenticated user's ID:

```rust
use filament::{Context, Upload};
use laravel::OrAbort;

use crate::models::User;

pub fn group_receipts(receipts: Upload) -> Upload {
    receipts
        .directory(|context: Context| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;

            Ok(format!("claims/{}/receipts", user.id))
        })
        .name_prefix("receipt-")
}
```

Use trusted server data for these settings. Filament checks fixed values at startup and callback results when needed. Invalid callback results fail the operation with `500`. The directory and prefix apply only to new copies. `disk()` also selects where to read existing references. `store()` returns a path, not the disk name, so keep the disk selection stable for each owner or track it in your application. Changing disks doesn't migrate files.

Laravel Rust sets visibility on the **disk**, not per file. Use a private disk for sensitive material. The default `public` disk makes files publicly accessible; bucket policies determine remote visibility. Configure the native disk and any required Laravel Rust features first. Keep disk roots separate, outside public web roots and away from other writers. Don't expose a private directory through another mount.

### Naming permanent copies

By default Filament generates a random name. Use `file_name_using()` to supply the **stem** of each new permanent copy instead. The callback receives the component's `Context` and the checked temporary `UploadFile`, without links. It doesn't run at intake, on metadata lookup or for existing files.

```rust
use filament::Upload;
use laravel::{OrAbort, str};

use crate::models::User;

pub fn name_receipts(receipts: Upload) -> Upload {
    receipts
        .name_prefix("receipt-")
        .file_name_using(|context, file| async move {
            let user = context.request().user::<User>().await?.or_abort(403)?;
            Ok(format!("{}-{}-{}", user.id, file.size, str::uuid()))
        })
}
```

Return 1 to 128 ASCII letters, digits, hyphens or underscores, starting with a letter or digit. Don't include a directory, dot or extension. Filament prepends `name_prefix()` and appends only the extension for the server-detected type. Invalid stems and existing destinations fail the operation. **The existence check and write aren't atomic.** Generate unique names even for concurrent requests, and keep other writers out of the directory.

Laravel Rust infers storage content types from extensions. Whole-file temporary uploads and new permanent copies use `image/png` → `.png`, `image/jpeg` → `.jpg`, `image/gif` → `.gif`, `image/webp` → `.webp` and `application/pdf` → `.pdf`. The mapping also reserves `.txt` for `text/plain`, which the current detector doesn't recognize. Other accepted types stay extensionless. S3 multipart temporary objects also stay extensionless: S3 sets metadata at initiation, so Filament supplies a storage content type only when the upload accepts a single MIME type. Existing files aren't renamed.

## Resolving an existing file

Fill your field with an application identifier that doesn't start with `tmp:` or `stage:`, never a path. Use a canonical ID such as a UUID or base64url string. Filament preserves the top-level `reference` and `ticket` exactly. Form state on both upload transports follows Laravel Rust's input middleware just like a component method, so strings inside `state` can lose surrounding whitespace or become `null` when empty.

Without `resolve_existing_using()`, Filament rejects every existing identifier and path. `scope_using()` alone doesn't grant access. For metadata, reads, validation and storage, the resolver must authorize this specific file for the current user and target, then return a trusted disk-relative path on the selected permanent disk or `None`. Never return a path just because the browser sent it or it exists. If that disk reads through to a fallback, configure `ReadThroughDisk::without_promotion()` on every read-through disk in the chain. Otherwise Filament rejects the disk at startup or when the callback selects it: a metadata lookup could copy a file to the primary disk before checking its contents.

For the session example, add these callbacks to the policy:

```rust
use filament::Upload;
use laravel::OrAbort;

use crate::models::User;

pub fn existing_receipt(receipts: Upload) -> Upload {
    receipts
        .resolve_existing_using(|context, reference| async move {
            if reference != "current-receipt" {
                return Ok(None);
            }

            let user = context.request().user::<User>().await?.or_abort(403)?;
            Ok(context.request().session()?.get::<String>(&format!("receipt.{}", user.id)))
        })
        .preview_url_using(|_, file| async move {
            Ok((!file.is_temporary()).then(|| "/claims/current/receipt/preview".to_owned()))
        })
        .open_url_using(|_, file| async move {
            Ok((!file.is_temporary()).then(|| "/claims/current/receipt/view".to_owned()))
        })
        .thumbnail_url_using(|_, file| async move {
            Ok((!file.is_temporary()).then(|| "/claims/current/receipt/thumbnail".to_owned()))
        })
        .download_url_using(|_, file| async move {
            Ok((!file.is_temporary()).then(|| "/claims/current/receipt".to_owned()))
        })
}
```

Pass `existing_receipt(receipts)` to `upload()`. Implement the example routes yourself and authorize the user again when serving each file. Avoid serving untrusted active content inline.

Each URL callback receives `Context` and `UploadFile` only after authorization and file checks. Return a trusted URL or `None` to omit the link. Filament also omits blank URLs. No link is generated by default, even on a public disk.

Use `preview_url_using()` for the full-size file and `thumbnail_url_using()` for a raster image you generate for display. Without a thumbnail link, the field displays the original image or a document icon. Opening uses `open_url_using()` when available, otherwise the full-size preview. Editing always uses the full-size preview, never the open link or thumbnail. `download_url_using()` provides a separate download link.

For cross-origin downloads, serve `Content-Disposition: attachment`. Laravel Rust's `temporary_url()` doesn't let you set this header on the S3 response. Use a protected download route or sign a `GetObject` request with `response_content_disposition()` using the AWS SDK.

`context.upload("claim.receipt")?.resolve(reference).await?` returns `UploadFile` for either kind of reference, including your links. Its `disk` and `path` are server-only and aren't serialized. On submission `store()` runs the existing-file resolver again and returns the authorized path without copying that file.

## Processing a temporary file instead

To process the checked bytes directly for either kind of reference, use `let (file, bytes) = upload.read(reference).await?;`. You get the authorized metadata without generated links and the same bytes that passed the upload's checks.

Call `temporary()` instead of `store()` in the submit handler to hand the authorized temporary file to your own processor. Existing references aren't accepted:

```rust
use filament::Context;
use laravel::storage::{self, ReadFile};

pub async fn open_receipt(context: Context, reference: &str) -> laravel::Result<ReadFile> {
    let upload = context.upload("claim.receipt")?;
    let file = upload.temporary(reference).await?;

    storage::disk(&file.disk)?.read_stream(&file.path).await
}
```

Process it before expiry. Opening the path reads the file again, not a snapshot of the checked bytes. Keep other writers out of temporary storage and check the bytes you process if they could change. Don't pass disk paths to the browser or use a saved temporary path as authorization for another request.

## Cleaning up files

Temporary files live under `filament-uploads/` on a private local or S3 disk selected with `temporary_disk()`. Read-through disks aren't supported for temporary storage. Multiple servers must share the disk and encryption keys. The encrypted reference binds the panel, page, owning form, absolute component key, policy, owner scope, disk, file key, size and expiry. Direct and multipart tickets also bind the resolved form, even when two forms share a component key. A temporary reference expires after one hour by default; change that with `expires_after(std::time::Duration::from_secs(900))` for 15 minutes.

Expiring a ticket or reference doesn't delete a file. On S3, expire objects under `filament-uploads/`, including rejected objects and `filament-uploads/staging/` after successful single PUTs. Allow at least five minutes for single PUT staging and completion even if you shorten the reference lifetime. Include noncurrent versions if versioning is enabled.

Schedule your application to delete files under `filament-uploads/` older than the longest configured lifetime plus a margin for in-flight work. Include abandoned, cancelled and successfully copied files. A failed copy leaves the temporary file available for retry until the reference expires. Repeating a successful copy creates another permanent file. Filament never deletes permanent files: handle replacements, removals and failed database writes yourself after checking for other references.

### Configuring S3 lifecycle rules

In the S3 console, open the temporary bucket and choose **Management → Create lifecycle rule**. Add these rules alongside any existing rules. For both, limit the scope by prefix to `filament-uploads/`, including any disk root before it (for example, `app/filament-uploads/`). Check the matching keys before enabling the rules. S3 applies them to existing objects too, so keep permanent files outside this prefix.

1. Expire current versions of objects after two days. If the bucket uses versioning, also permanently delete noncurrent versions after two days. Expiring a current version alone leaves the bytes in the bucket.
2. Delete incomplete multipart uploads (`AbortIncompleteMultipartUpload`) one day after initiation. This releases abandoned parts even when the browser couldn't cancel the transfer.

These intervals suit the default one-hour lifetime. Increase them for longer lifetimes or slow transfers. S3 runs cleanup asynchronously. Filament checks expiry on access without waiting for deletion.
