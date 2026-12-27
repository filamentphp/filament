---
title: Upload policies
---

## Introduction

Without a policy, only signed-in users can upload to a [file upload field](file-upload). An upload policy changes how every file a component receives is authorized, and holds settings that several fields can share:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewFileUpload("receipt").
	Upload(filament.NewUpload("receipts"))
```

Each upload returns a reference, and Filament checks the reference, the user's access and the file's contents again when the form is submitted. Transfers inside modals and slide-overs aren't supported.

Settings that a `FileUpload` sets itself, such as `Disk()` or `MaxSize()`, replace its policy's for that field. You can reuse one policy on several fields without sharing temporary references between them.

## Authorizing uploads

On [tenant pages](../panels/tenancy), temporary upload references and staging tickets are bound to the verified tenant and signed-in user, even with a custom scope.

Use `ScopeUsing()` to authorize each operation and return a stable string that identifies who may access the files, or `""` to deny it. Include the user and any additional restrictions, such as the record:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

filament.NewUpload("receipts").
	ScopeUsing(func(ctx *filament.Context) (string, error) {
		user := auth.ID(ctx)
		expense := ctx.Request().URL.Query().Get("expense")
		if user == "" || expense == "" {
			return "", nil
		}

		allowed, err := db.Table("expenses").
			Where("id", "=", expense).
			Where("user_id", "=", user).
			WhereNull("approved_at").
			Exists(ctx)
		if err != nil || !allowed {
			return "", err
		}

		return "user:" + user + ":expense:" + expense, nil
	})
```

By default, the scope is `user:` followed by the signed-in user's ID, and guests are denied. Filament checks the scope for every upload, lookup and store. Never trust query parameters or form state as proof of access.

A disabled component blocks uploads but still shows its existing files. Inside a repeater, callbacks can call `ctx.ItemKey()` and `ctx.ItemIndex()` for the nearest item, but neither proves ownership.

## Enabling uploads on a custom field

To let a [custom field](custom-fields) receive files, implement `filament.UploadComponent` by returning a policy from its `UploadPolicy()` method. Configure accepted types, sizes and storage on the policy:

```go
import "github.com/filamentphp/filament-laravel-go"

type Receipt struct {
	filament.FieldBase[*Receipt]

	upload *filament.Upload
}

var (
	_ filament.Field           = (*Receipt)(nil)
	_ filament.UploadComponent = (*Receipt)(nil)
)

func NewReceipt(name string) *Receipt {
	field := &Receipt{}
	field.FieldBase = filament.NewFieldBase(field, "receipt", name)

	return field
}

func (r *Receipt) Upload(upload *filament.Upload) *Receipt {
	r.upload = upload

	return r
}

func (r *Receipt) UploadPolicy() *filament.Upload {
	return r.upload
}

func (r *Receipt) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}
```

```go
import "github.com/filamentphp/filament-laravel-go"

NewReceipt("receipt").
	Upload(
		filament.NewUpload("receipts").
			AcceptedFileTypes("application/pdf").
			MaxSize(2048).
			Directory("receipts"),
	)
```

The [React upload hook](../../../ui/docs/07-uploads.md) sends files using the component's absolute key. Store them in your form's submit handler with `ctx.Upload("expense.receipt").Store(reference)`, using the absolute component key, not the state path.

## Resolving existing files

Stored paths the form fills are shown without a policy. Use `ResolveExistingUsing()` to authorize other values, such as the IDs returned by `SaveUploadedFileUsing()`, by returning their stored path after checking that the current user may access them. Return `""` to deny a value:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

filament.NewUpload("receipts").
	ResolveExistingUsing(func(ctx *filament.Context, reference string) (string, error) {
		path, err := db.Table("receipts").
			Where("path", "=", reference).
			Where("user_id", "=", auth.ID(ctx)).
			Value[string](ctx, "path")
		if db.IsNotFound(err) {
			return "", nil
		}

		return path, err
	})
```

Existing values are submitted unchanged. The callback can read the scope with `ctx.UploadScope()`. Reserve references starting with `tmp:` and `stage:` for Filament.

## Providing preview and thumbnail URLs

Use `PreviewURLUsing()` to supply the full-size URL that previews and the image editor load, and `ThumbnailURLUsing()` to supply a smaller image for display. The callbacks receive a `filament.UploadFile` with its `Reference`, `Disk`, `Path`, `Size` and `MIMEType`:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/urls"
)

filament.NewUpload("photos").
	PreviewURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
		return urls.TemporarySignedRoute(ctx, "photos.show", 5*time.Minute, "path", file.Path)
	})
```

Return `""` to omit the URL, and the file shows an icon instead. Serve untrusted files from a separate origin, or force downloads.

## Processing temporary files

To process a file without storing it, use `ctx.Upload("import.file").Inspect(reference, true)` in your submit handler. It returns the bytes Filament checked:

```go
import (
	"bytes"
	"encoding/csv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func ImportForm(importRows func(ctx *filament.Context, rows [][]string) error) *forms.Form {
	return forms.NewForm("import").
		Schema([]filament.Component{
			forms.NewFileUpload("file").
				Required(true).
				AcceptedFileTypes("text/plain").
				StoreFiles(false),
		}).
		SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
			_, contents, err := ctx.Upload("import.file").Inspect(values["file"], true)
			if err != nil {
				return err
			}

			rows, err := csv.NewReader(bytes.NewReader(contents)).ReadAll()
			if err != nil {
				return err
			}

			return importRows(ctx, rows)
		})
}
```

For large files, `Temporary(reference)` returns the temporary file's `Disk`, `Path`, `Size` and `MIMEType` instead, and rejects existing IDs. `Store(reference)` and `Move(reference)` copy a temporary file to permanent storage, and `Move()` also deletes the temporary file.

## Configuring temporary storage

Temporary files are private, stored under `filament-uploads/` on the `local` disk, and expire after one hour. Use `TemporaryDisk()` and `ExpiresAfter()` to change them:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
)

filament.NewUpload("receipts").
	TemporaryDisk("s3").
	ExpiresAfter(2 * time.Hour)
```

The temporary disk must be private, outside your web server's document root and shared by every server. For a read-through disk, set `Promotion: config.PromoteNever`.

### Cleaning up files

Schedule cleanup of `filament-uploads/` by age, allowing for the longest lifetime and in-flight requests. Your application is responsible for removing unused stored files, including any copies left behind if a request is interrupted or cleanup fails.

### Configuring S3 lifecycle rules

On S3, add two lifecycle rules limited to the `filament-uploads/` prefix: expire objects after two days, including noncurrent versions, and delete incomplete multipart uploads after one day. Keep permanent files outside this prefix.

## Uploading directly to S3

To let the browser upload directly to a private S3 disk, use `TemporaryDisk()` with an S3 disk and `Direct(true)`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewUpload("documents").
	TemporaryDisk("s3").
	Direct(true)
```

Leave the disk's `URL` empty, block public access to the bucket and configure CORS for your application's origin and `PUT`. Filament still reads each file to check it.

Direct uploads, including chunks, use the temporary disk's server-side encryption and storage class. Allow `x-amz-server-side-encryption*` and `x-amz-storage-class` in your CORS policy if you configure these settings. If you use AWS KMS, grant the application `kms:GenerateDataKey` and `kms:Decrypt` on the key.

## Uploading in chunks

Use `ChunkSize()` with direct S3 uploads to send larger files in parts. It's in kilobytes, from 5120 to 5242880, below `MaxSize()` and with at most 1,000 parts:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewUpload("documents").
	TemporaryDisk("s3").
	Direct(true).
	MaxSize(100 * 1024).
	ChunkSize(5 * 1024)
```

Grant your application `s3:ListMultipartUploadParts` and `s3:AbortMultipartUpload`. Direct uploads above 5 GB require chunks.

## Checking file contents

Use `AcceptUsing()` to add a check after the size and type are detected. It runs before issuing a reference and again on each read. It receives the `contents` and `mimeType`, and returns `true` to accept the file:

```go
import (
	"bytes"
	"image"
	_ "image/jpeg"
	_ "image/png"

	"github.com/filamentphp/filament-laravel-go"
)

filament.NewUpload("photos").
	AcceptUsing(func(ctx *filament.Context, contents []byte, mimeType string) (bool, error) {
		configuration, _, err := image.DecodeConfig(bytes.NewReader(contents))

		return err == nil && max(configuration.Width, configuration.Height) <= 4096, nil
	})
```

The check loads the whole file into memory. Type detection doesn't establish that a file is safe, so scan files before publishing them.

## Limiting requests per minute

Each user can make 60 uploads and 60 metadata lookups per minute for each policy by default. Use `RateLimit()` and `MetadataRateLimit()` to change them:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewUpload("receipts").
	RateLimit(10).
	MetadataRateLimit(30)
```

Excess requests return `429`. Configure a shared cache across servers.

## Understanding request and validation limits

Uploads are `POST` requests to the page's URL with an `X-Filament-Upload` header. Filament raises the page's request limit to fit `MaxSize()`, so configure any proxy limits above it.

Denied scopes return `403`, and hidden components and unavailable references return `404`. Requests declaring more than `MaxSize()` return `413`, and invalid files, including files outside the size limits, return `422`.
