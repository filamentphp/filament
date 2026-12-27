---
title: Upload policies
---

## Introduction

Without a policy, only signed-in users can upload to a [file upload field](file-upload). An upload policy changes how every file a component receives is authorized, and holds settings that several fields can share:

```rust
use filament::forms::FileUpload;
use filament::Upload;

FileUpload::new("receipt")
    .upload(Upload::new("receipts"))
```

Each upload returns a reference, and Filament checks the reference, the user's access and the file's contents again when the form is submitted. Transfers inside modals and slide-overs aren't supported.

Settings that a `FileUpload` sets itself, such as `disk()` or `max_size()`, replace its policy's for that field. You can reuse one policy on several fields without sharing temporary references between them.

## Authorizing uploads

Use `scope_using()` to authorize each operation and return a stable string that identifies who may access the files, or `None` to deny it. Include the user and any tenant or record:

```rust
use filament::Upload;
use laravel::db::{self, col};

use crate::models::User;

pub fn receipts() -> Upload {
    #[laravel::query]
    struct Selection {
        expense: Option<u64>,
    }

    Upload::new("receipts")
        .scope_using(|context| async move {
            let request = context.request();
            let user = request.user::<User>().await?;
            let selection = request.query::<Selection>().await?;
            let (Some(user), Some(expense)) = (user, selection.expense) else {
                return Ok(None);
            };

            let allowed = db::table("expenses")
                .filter(col("id").eq(expense))
                .filter(col("user_id").eq(user.id))
                .filter(col("approved_at").is_null())
                .exists()
                .await?;

            Ok(allowed.then(|| format!("user:{}:expense:{expense}", user.id)))
        })
}
```

By default, the scope is `user:` followed by the signed-in user's ID, and guests are denied. Filament checks the scope for every upload, lookup and store. Never trust query parameters or form state as proof of access.

On [tenant pages](../panels/tenancy), temporary files and upload tickets also require the same signed-in user and verified tenant, even with a custom scope.

A disabled component blocks uploads but still shows its existing files. Inside a repeater, callbacks can read `context.item_key()` and `context.item_index()` for the nearest item, but neither proves ownership.

## Enabling uploads on a custom field

To let a [custom field](custom-fields) receive files, give it an `upload()` method that keeps a policy, and return the policy from `upload_policy()`. Configure accepted types, sizes and storage on the policy:

```rust
use filament::forms::{BoxFuture, Field, FieldBase, FieldName, ResolvedField};
use filament::props::Props;
use filament::{Context, Upload};

#[derive(Clone, Debug)]
pub struct Receipt {
    field: FieldBase,
    upload: Option<Upload>,
}

impl Receipt {
    pub fn new(name: impl Into<FieldName>) -> Self {
        Self {
            field: FieldBase::new("receipt", name),
            upload: None,
        }
    }

    #[must_use]
    pub fn upload(mut self, policy: Upload) -> Self {
        self.upload = Some(policy);
        self
    }
}

impl Field for Receipt {
    fn base(&self) -> &FieldBase {
        &self.field
    }

    fn base_mut(&mut self) -> &mut FieldBase {
        &mut self.field
    }

    fn props<'a>(&'a self, _: &'a Context, _: &'a ResolvedField) -> BoxFuture<'a, Props> {
        Box::pin(async { Ok(Props::new()) })
    }

    fn upload_policy(&self) -> Option<&Upload> {
        self.upload.as_ref()
    }
}

filament::field_builders!(Receipt);

Receipt::new("receipt")
    .upload(
        Upload::new("receipts")
            .accepted_file_types(["application/pdf"])
            .max_size(2048)
            .directory("receipts"),
    )
```

The [React upload hook](../../../ui/docs/07-uploads.md) sends files using the component's absolute key. Store them in your form's submit handler with `context.upload("expense.receipt")?.store(&reference).await?`, using the absolute component key, not the state path.

## Resolving existing files

Stored paths the form fills are shown without a policy. Use `resolve_existing_using()` to authorize other values, such as the IDs returned by `save_uploaded_file_using()`, by returning their stored path after checking that the current user may access them. Return `None` to deny a value:

```rust
use filament::Upload;
use laravel::db::{self, col};

use crate::models::User;

Upload::new("receipts")
    .resolve_existing_using(|context, reference| async move {
        let Some(user) = context.request().user::<User>().await? else {
            return Ok(None);
        };

        db::table("receipts")
            .filter(col("path").eq(reference))
            .filter(col("user_id").eq(user.id))
            .value("path")
            .await
    })
```

Existing values are submitted unchanged. The callback can read the scope with `context.upload_scope()`. Reserve references starting with `tmp:` and `stage:` for Filament.

## Providing preview and thumbnail URLs

Use `preview_url_using()` to supply the full-size URL that previews and the image editor load, and `thumbnail_url_using()` to supply a smaller image for display. The callbacks receive `Context` and an `UploadFile` with the file's `reference`, `disk`, `path`, `size` and `mime_type`:

```rust
use filament::Upload;
use laravel::storage;
use laravel::time::ToSpan;

Upload::new("photos")
    .preview_url_using(|_, file| async move {
        let url = storage::disk(&file.disk)?
            .temporary_url(&file.path, 5.minutes())
            .await?;

        Ok(Some(url))
    })
```

Return `None` to omit the URL, and the file shows an icon instead. Serve untrusted files from a separate origin, or force downloads.

## Processing temporary files

To process a file without storing it, use `context.upload("import.file")?.read(&reference).await?` in your submit handler. It returns the file and the bytes Filament checked. Laravel Rust detects types with the `infer` crate, which doesn't recognize plain text or CSV files:

```rust
use filament::forms::{FileUpload, Form};
use serde::Deserialize;

pub fn import_form() -> Form {
    #[derive(Deserialize)]
    struct Import {
        file: String,
    }

    Form::new("import")
        .schema([
            FileUpload::new("file")
                .required(true)
                .accepted_file_types(["application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"])
                .store_files(false),
        ])
        .submit_using(|context, import: Import| async move {
            let (_, bytes) = context.upload("import.file")?.read(&import.file).await?;

            // ...

            Ok(())
        })
}
```

For large files, `temporary(&reference)` returns the temporary file's `disk`, `path`, `size` and `mime_type` instead, and rejects existing IDs. `store(&reference)` and `r#move(&reference)` copy a temporary file to permanent storage, and `r#move()` also deletes the temporary file. Rust requires the `r#` prefix because `move` is a keyword.

## Configuring temporary storage

Temporary files are private, stored under `filament-uploads/` on the `local` disk, and expire after one hour. Use `temporary_disk()` and `expires_after()` to change them:

```rust
use std::time::Duration;

use filament::Upload;

Upload::new("receipts")
    .temporary_disk("s3")
    .expires_after(Duration::from_secs(7200))
```

The temporary disk must be private, outside your web server's document root and shared by every server. A read-through disk can't hold temporary files, and one you resolve existing files from must use `ReadThroughDisk::without_promotion()`.

### Cleaning up files

Schedule cleanup of `filament-uploads/` by age, allowing for the longest lifetime and in-flight requests. Your application is responsible for removing unused stored files, including any copies left behind if a request is interrupted or cleanup fails.

### Configuring S3 lifecycle rules

On S3, add two lifecycle rules limited to the `filament-uploads/` prefix: expire objects after two days, including noncurrent versions, and delete incomplete multipart uploads after one day. Keep permanent files outside this prefix.

If your disk has a prefix such as `staging`, apply both rules to `staging/filament-uploads/` instead.

## Uploading directly to S3

To let the browser upload directly to a private S3 disk, use `temporary_disk()` with an S3 disk and `direct(true)`:

```rust
use filament::Upload;

Upload::new("documents")
    .temporary_disk("s3")
    .direct(true)
```

Add `s3` to the `features` of your `filament-laravel` dependency, block public access to the bucket and configure CORS for your application's origin and `PUT`. Laravel Rust sends no per-object ACL, so the bucket's settings alone control access. Filament still reads each file to check it.

Direct uploads, including chunks, use the temporary disk's server-side encryption and storage class. Allow `x-amz-server-side-encryption*` and `x-amz-storage-class` in your CORS policy if you configure these settings. If you use AWS KMS, grant the application `kms:GenerateDataKey` and `kms:Decrypt` on the key.

## Uploading in chunks

Use `chunk_size()` with direct S3 uploads to send larger files in parts. It's in kilobytes, from 5120 to 5242880, below `max_size()` and with at most 1,000 parts:

```rust
use filament::Upload;

Upload::new("documents")
    .temporary_disk("s3")
    .direct(true)
    .max_size(100 * 1024)
    .chunk_size(5 * 1024)
```

Grant your application `s3:ListMultipartUploadParts` and `s3:AbortMultipartUpload`. Direct uploads above 5 GB require chunks.

## Checking file contents

Use `accept_using()` to add a check after the size and type are detected. It runs before issuing a reference and again on each read. It receives `Context`, the file's `Bytes` and its detected MIME type, and returns `true` to accept the file:

```rust
use filament::Upload;

Upload::new("photos")
    .accept_using(|_, bytes, mime_type| async move {
        Ok(mime_type != "image/jpeg" || bytes.len() <= 512 * 1024)
    })
```

The callback loads the whole file into memory. Type detection doesn't establish that a file is safe, so scan files before publishing them.

## Limiting requests per minute

Each user can make 60 uploads and 60 metadata lookups per minute for each policy by default. Use `rate_limit()` and `metadata_rate_limit()` to change them:

```rust
use filament::Upload;

Upload::new("receipts")
    .rate_limit(10)
    .metadata_rate_limit(30)
```

Excess requests return `429`. Configure a shared cache across servers.

## Understanding request and validation limits

Uploads are `POST` requests to the page's URL with an `X-Filament-Upload` header. Filament sizes the page's request body limit for its largest `max_size()`, or 16 MB inside schemas built by a callback, so configure any proxy limits above it.

Denied scopes return `403`, and hidden components and unavailable references return `404`. Requests declaring more than `max_size()` return `413`, and invalid files, including files outside the size limits, return `422`.
