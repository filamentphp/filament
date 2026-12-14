---
title: File upload
---

## Introduction

Use `forms.NewFileUpload()` to pick a file. Pass a reusable [upload policy](uploads) to `Upload()`. The browser uploads the file through the current page and puts only a reference in the form. File transfers are supported in the page schema, not in action modals.

After [installing Filament](../introduction/installation), configure Laravel Go authentication and a private `local` disk. For example, let each signed-in member upload an account photo. Pass your application's `savePhoto` function to `PhotoPanel()` and register the returned panel in `laravel.Options.Packages`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
)

func PhotoPanel(savePhoto func(ctx *filament.Context, owner, path string) error) *filament.Panel {
	upload := filament.NewUpload("photos").
		ScopeUsing(func(ctx *filament.Context) (string, error) {
			return auth.ID(ctx), nil
		}).
		MaxBytes(2 << 20).
		Directory("photos")

	form := forms.NewForm("profile").
		Schema([]filament.Component{
			forms.NewFileUpload("photo").
				Upload(upload).
				StoreFiles(true).
				Required(true),
		}).
		SubmitUsing(func(ctx *filament.Context, values map[string]string) error {
			return savePhoto(ctx, auth.ID(ctx), values["photo"])
		})

	return filament.NewPanel("admin").
		Middleware(auth.Authenticate{}).
		Pages(filament.NewPage("profile").
			Schema([]filament.Component{form}))
}
```

`StoreFiles(true)` copies the checked file and passes its permanent disk-relative path to `savePhoto`. It does **not** allow the browser to submit existing paths. [Existing files require explicit authorization](uploads#resolving-existing-files), even on a private disk.

This example assumes every member can change their own photo. For restricted records, [authorize every operation](uploads#authorizing-every-operation) in `ScopeUsing()` using trusted server data. Include the user, tenant, record and row in the scope as appropriate. Return `""` to deny access. Check write permission before copying: the form handler and model persistence run **after** automatic storage. A failed save doesn't undo storage writes. Hidden fields cannot receive uploads or return metadata. Disabled fields can return authorized metadata but cannot receive uploads. These restrictions also apply when an ancestor hides or disables the field.

The field uses the panel's path and preserves the page query string. Treat query values as untrusted selectors. The upload accepts JPEG and PNG files from one byte through `MaxBytes()` by default. Configure [`MinBytes()` and `AcceptedMIMETypes()`](uploads#checking-file-contents-and-limits), rate limits, storage, [direct S3 transfers](uploads#uploading-directly-to-s3) and [native S3 multipart uploads](uploads#uploading-in-chunks) on the upload, not the field. MIME detection alone doesn't establish that a file is safe. Keep temporary storage private and [schedule cleanup](uploads#cleaning-up-files).

## Storing or processing files

By default, an optional single file submits a reference string or `null`. Use `*string` for an optional value. To show an existing file, use `FillUsing()` to load your application's opaque ID and configure [`ResolveExistingUsing()`](uploads#resolving-existing-files) to authorize that file and return its trusted path. Never trust a submitted path or URL. Filling the field doesn't grant access.

Filament checks every submitted reference against the upload's current scope, type, size and acceptance checks, including protected values you opt into submitting. `Validated(false)` doesn't bypass those checks. Missing, expired or denied references produce a field error. Temporary references belong to one panel, page and absolute component key, even when fields share a policy.

Choose how the field prepares each reference for the form's submit handler or model persistence:

- `StoreFiles(true)` calls `Store()` for each reference. New files are copied. Existing files stay in place and submit the path authorized by your resolver.
- `StoreFileUsing()` calls your function once per new temporary reference, in order. Return a nonblank permanent ID without a `tmp:` or `stage:` prefix, or an error to stop submission. Authorized existing IDs pass through unchanged. See [syncing files](#syncing-file-order-and-removals).
- `StoreFiles(false)` or `StoreFileUsing(nil)` restores the default: submit references unchanged. The last call to either setting wins.

Both storage options preserve `null`, list order and [display names](#keeping-display-names), replacing only the reference. Storage runs after all fields and rules pass, before the field's `SubmitUsing()` transform. Validation alone, including an action's `ValidateParentForm(true)`, keeps the references without storing files. Keep field transforms free of side effects: they also run when an action requests validated parent data.

To control storage yourself, leave both options off. Use `ctx.Upload("profile.photo")` with the field's absolute key to get its `filament.BoundUpload` in the **form** submit handler:

- `Store(reference)` copies the checked bytes to a new permanent file and returns its disk-relative path. You can reuse the temporary reference until expiry. Another copy creates another file.
- `Move(reference)` deletes the authorized temporary source only after a successful copy. If deletion fails, you get the new path and an error. Both `Store()` and `Move()` return the authorized path of an existing file without changing it.
- [`Temporary(reference)`](uploads#processing-a-temporary-file) gives you an authorized temporary file to process before expiry without a permanent copy. It doesn't accept existing files.

These operations reauthorize the file. Storage writes don't roll back with database changes. Handle partial failures and orphaned copies, and prefer `Store()` if a failed save should be retryable. Removing a file in the form doesn't delete it from storage. Authorize replacements and permanent deletion separately. Don't persist temporary references as permanent file identifiers.

`SubmittedWhenHidden(true)` lets the field validate a restored reference and pass it to the form. It doesn't expose the hidden field's metadata or allow uploads, storage or handoff. `SubmittedWhenDisabled(true)` also rechecks the reference without enabling writes.

### Storing a file in each repeater item

Temporary references belong to the item that uploaded them. The browser disables Duplicate for that item and its enclosing items until you remove or save those files. Filament rejects a temporary reference submitted under a different item key.

Set `StoreFiles(true)` on the field in the item schema. The [repeater](repeater) submits a list, and its positions aren't the item keys in the upload references. Don't build component keys from list positions.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func ExpenseForm(upload *filament.Upload, save func(ctx *filament.Context, lines []map[string]string) error) *forms.Form {
	return forms.NewForm("expenses").
		Schema([]filament.Component{
			forms.NewRepeater("lines").
				Schema([]filament.Component{
					forms.NewFileUpload("receipt").
						Upload(upload).
						StoreFiles(true).
						Required(true),
				}),
		}).
		SubmitUsing(func(ctx *filament.Context, values map[string][]map[string]string) error {
			return save(ctx, values["lines"])
		})
}
```

The handler receives the stored path in each `receipt`. For custom storage, `ctx.Upload("")` inside `StoreFileUsing()` selects that item's field.

Authorize the write before the copy, including [checking the row in `ScopeUsing()`](uploads#authorizing-every-operation). A permission check in the form handler alone runs too late. If another callback or the save fails, earlier copies remain. Track new copies for [cleanup](uploads#cleaning-up-files) without deleting existing files. `Store()` leaves the temporary file available for a retry, which can create a second copy.

## Accepting multiple files

`Multiple(true)` submits an ordered list of distinct references (`[]string`), empty when no files are selected. Set `MinFiles()` and `MaxFiles()` to limit the number submitted. The minimum defaults to zero, the maximum to one for a single file or 30 for multiple files. The maximum must be positive and the minimum can't exceed it. Use a low limit: validating a list can read every file. `MaxParallelUploads()` limits simultaneous browser transfers to a positive number, two by default.

Check your [server rate limits](uploads#limiting-requests) before raising the file count. By default, the browser requests metadata for each existing file when the field loads. Fields using the same upload share that allowance.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func GalleryField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("gallery").
		Upload(upload).
		Multiple(true).
		MinFiles(2).
		MaxFiles(8).
		MaxParallelUploads(1).
		Layout("grid").
		Reorderable(true).
		AppendFiles(false)
}
```

New files go last unless you set `AppendFiles(false)`. `Reorderable(true)` lets the user change their order.

The default `list` layout shows one row per file with a small image preview. Use `Previewable(false)` for text-only rows or `Layout("grid")` for large previews. `Layout("avatar")` requires a maximum of one file. Layout alone doesn't enable image processing or change the submitted value.

<DynamicSetting language="go" methods="Reorderable() AppendFiles()" expressions="browser" />

### Syncing file order and removals

Use the form's `SubmitUsing()` to save the ordered list of IDs and schedule deletion only after that save succeeds. For example, supply a policy scoped to the signed-in member's gallery with `ResolveExistingUsing()` restricted to its attachments. `loadAuthorized` checks edit access and loads the current ordered IDs from storage, not from the browser. `register` creates a new attachment ID for a copied file under that same owner, without changing the gallery yet:

```go
import (
	"slices"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func EditGallery(
	upload *filament.Upload,
	loadAuthorized func(*filament.Context) ([]string, error),
	register func(ctx *filament.Context, path string) (string, error),
	save func(ctx *filament.Context, previous, ordered []string) error,
	scheduleDeletion func(ctx *filament.Context, removed []string) error,
) *forms.Form {
	return forms.NewForm("gallery").
		FillUsing(func(ctx *filament.Context) (any, error) {
			photos, err := loadAuthorized(ctx)
			return map[string][]string{"photos": photos}, err
		}).
		Schema([]filament.Component{
			forms.NewFileUpload("photos").
				Upload(upload).
				Multiple(true).
				Reorderable(true).
				StoreFileUsing(func(ctx *filament.Context, reference string) (string, error) {
					path, err := ctx.Upload("").Store(reference)
					if err != nil {
						return "", err
					}

					return register(ctx, path)
				}),
		}).
		SubmitUsing(func(ctx *filament.Context, values map[string][]string) error {
			previous, err := loadAuthorized(ctx)
			if err != nil {
				return err
			}
			ordered := values["photos"]
			if err := save(ctx, previous, ordered); err != nil {
				return err
			}

			var removed []string
			for _, id := range previous {
				if !slices.Contains(ordered, id) {
					removed = append(removed, id)
				}
			}
			if len(removed) == 0 {
				return nil
			}

			return scheduleDeletion(ctx, removed)
		})
}
```

In `save`, recheck permission and membership, reject concurrent changes and commit the ordered IDs together. A reorder alone removes nothing. Make scheduling retryable independently of the save: a queue failure doesn't undo the commit. Before deleting, recheck authorization and confirm no records still reference the file. Clean up unattached copies if a later step fails. Never delete from a change hook, validation callback or storage callback.

## Changing file requirements together

Use a section's `Schema()` callback to build a fresh field and policy from the current state. For example, accept several attachments but require exactly one image of a minimum height for a portrait:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
)

forms.NewForm("attachments").
	Schema([]filament.Component{
		forms.NewSelect("kind").
			Options([]forms.SelectOption{
				forms.NewSelectOption("documents", "Documents"),
				forms.NewSelectOption("portrait", "Portrait"),
			}).
			Required(true).
			Live(true),
		schemas.NewSection("Files").
			Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				upload := filament.NewUpload("attachments").
					ScopeUsing(func(ctx *filament.Context) (string, error) {
						return auth.ID(ctx), nil
					}).
					AcceptedMIMETypes("image/png", "application/pdf").
					MaxBytes(4 << 20)
				field := forms.NewFileUpload("files").
					Upload(upload).
					Multiple(true).
					MaxFiles(3)
				if ctx.String("kind") == "portrait" {
					upload.AcceptedMIMETypes("image/png").
						MinBytes(1024).
						MaxBytes(1 << 20)
					field.MinFiles(1).
						MaxFiles(1).
						Image(&forms.FileUploadImage{ValidateOnly: true, MinHeight: 480})
				}

				return []filament.Component{field}, nil
			}),
	})
```

`Live(true)` refreshes the picker when the selection changes. Each transfer checks the current byte and MIME limits. Submission checks them again for every reference, along with the current file count and image dimensions. Changing the selection can invalidate earlier uploads. Keep the value shape stable and don't use a browser selection to authorize more access. For limits based on permissions, use trusted account or record data.

## Mapping file extensions to MIME types

Use `MIMETypeMap()` if the browser doesn't recognize a file extension. For example, let the browser treat `.jfif` files as JPEGs when its reported type isn't accepted:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func PhotoField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("photo").
		Upload(upload).
		MIMETypeMap(map[string]string{"jfif": "image/jpeg"})
}
```

Use only lowercase ASCII letters and digits without a leading dot. Each type must already be accepted by the upload. This fixed map replaces any previous hints. Pass `nil` to clear it. Filament still detects the type from the bytes and never uses these hints to name a stored file.

## Keeping display names

`WithFileNames(true)` replaces each string, including a single file, with an object containing exactly `reference` and `name`. Use the same shape when filling existing files. For example, save a gallery's names separately from the generated storage paths:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type GalleryPhoto struct {
	Reference string `json:"reference"`
	Name      string `json:"name"`
}

func GalleryForm(upload *filament.Upload, save func(ctx *filament.Context, path, name string) error) *forms.Form {
	return forms.NewForm("gallery").
		Schema([]filament.Component{
			forms.NewFileUpload("photos").
				Upload(upload).
				Multiple(true).
				MaxFiles(8).
				WithFileNames(true),
		}).
		SubmitUsing(func(ctx *filament.Context, values map[string][]GalleryPhoto) error {
			for _, photo := range values["photos"] {
				path, err := ctx.Upload("gallery.photos").Store(photo.Reference)
				if err != nil {
					return err
				}
				if err := save(ctx, path, photo.Name); err != nil {
					return err
				}
			}

			return nil
		})
}
```

Pass the configured `photos` policy. The name must be nonblank, at most 255 UTF-8 bytes and contain no slashes, backslashes or ASCII control characters. Laravel Go's default middleware trims strings before validation. A name is still untrusted display text: escape it for its output context and never use it as a path, extension or proof of type.

## Editing images

Use `Image()` and `Avatar()` only with an upload restricted to JPEG, PNG or WebP. JPEG and PNG are accepted by default. To also accept WebP, set `AcceptedMIMETypes("image/jpeg", "image/png", "image/webp")` on the upload. Transforming WebP requires a browser that can export WebP from a canvas. Browser processing flattens animated images to a single frame.

For a single square photo, use `Avatar()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func PhotoField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("photo").
		Upload(upload).
		Avatar()
}
```

`Avatar()` sets `Multiple(false)`, `MaxFiles(1)` and `Layout("avatar")`. It replaces the image settings with a square crop and a 500 by 500 pixel `cover` resize without upscaling. The editor and circular crop are off. To customize the image settings, call `Image()` afterwards:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func PhotoField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("photo").
		Upload(upload).
		Avatar().
		Image(&forms.FileUploadImage{
			Editor: true, Circle: true, AspectRatio: 1,
			ResizeWidth: 512, ResizeHeight: 512, ResizeMode: "cover",
			FillColor: "#ffffff",
		})
}
```

Each `Image()` call replaces all options. `Image(nil)` turns image mode off. With `&forms.FileUploadImage{}`, `ValidateOnly`, `Editor`, `ImportSVG`, `CropOnly`, `Circle` and `Upscale` are off. `AspectRatio` is width divided by height, or zero for a free crop. `Circle` requires `AspectRatio: 1`. `ViewportWidth` and `ViewportHeight` default to 600 and 400. Leave `FillColor` empty for no custom fill. Set positive resize dimensions in pixels; zero leaves a dimension unset. `ResizeMode` accepts `contain` (the default), `cover` or `force`.

The browser follows EXIF orientation by default when processing images before transfer. Set `IgnoreExifOrientation: true` in `FileUploadImage` to process the stored pixel orientation instead. This doesn't change the original bytes in `ValidateOnly` mode.

On submission Filament reads the header of each new or existing image and checks for positive dimensions and the configured ratio, allowing whole-pixel rounding. It uses the stored pixel orientation, not EXIF rotation. It doesn't decode the whole image or enforce the browser's resize targets, circular crop or other edits. Decode and re-encode on the server when you need to guarantee the output.

### Checking dimensions without changing the image

Set `ValidateOnly: true` to upload the original bytes without cropping, resizing or re-encoding. Unmodified files retain EXIF metadata, which may include location information. For example, accept square or 4:3 photos within these pixel limits:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func PhotoField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("photo").
		Upload(upload).
		Image(&forms.FileUploadImage{
			ValidateOnly: true, AspectRatio: 1, AspectRatioOptions: []float64{4.0 / 3},
			MinWidth: 640, MaxWidth: 4096, MinHeight: 480, MaxHeight: 4096,
		})
}
```

`ValidateOnly` can't be combined with `Editor`, `CropOnly`, `Circle`, `ImportSVG`, `ResizeWidth`, `ResizeHeight` or `FillColor`. In this mode `AspectRatioOptions` requires a positive `AspectRatio`. Leave both unset to accept any ratio.

`MinWidth`, `MaxWidth`, `MinHeight` and `MaxHeight` apply with or without browser processing. Each limit is inclusive, in pixels. Zero leaves that limit unset. Negative limits and minimums above a configured maximum are invalid. Only the server checks these limits, at form submission. To reject files at upload time and on every read, use [`AcceptUsing()`](uploads#checking-file-contents-and-limits) on the upload instead.

### Cropping only when the aspect ratio doesn't match

Set `CropOnly: true` with a fixed, positive `AspectRatio` and leave `Editor` off. The browser opens a simplified crop dialog only when a selected image doesn't match the ratio. The user can't reopen the crop dialog after upload.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func CoverField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("cover").
		Upload(upload).
		Image(&forms.FileUploadImage{CropOnly: true, AspectRatio: 16.0 / 9})
}
```

### Offering additional crop ratios

Set `AspectRatioOptions` to offer extra choices in the editor. For example, start with a square crop and also accept 4:3 and 16:9:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func CoverField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("cover").
		Upload(upload).
		Image(&forms.FileUploadImage{
			Editor: true, AspectRatio: 1,
			AspectRatioOptions: []float64{4.0 / 3, 16.0 / 9},
		})
}
```

The list defaults to empty. Extra ratios must be positive and finite. For cropping, they require `Editor: true` and can't be combined with `Circle`. If `AspectRatio` is set, the server accepts that ratio or any option. Leave it at zero to offer presets in the editor without restricting a free crop.

### Importing SVGs as PNGs

Set `ImportSVG: true` with `Editor: true` to let users explicitly import a local SVG into the editor. The upload policy must accept `image/png`. Don't add `image/svg+xml` to `AcceptedMIMETypes()`.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func LogoField(upload *filament.Upload) *forms.FileUpload {
	return forms.NewFileUpload("logo").
		Upload(upload).
		Image(&forms.FileUploadImage{Editor: true, ImportSVG: true})
}
```

When the user selects **Apply**, the browser converts the SVG to a PNG and uploads only that PNG. The original SVG stays on the user's device. The server still rejects SVG files.

## Configuring actions and messages

`Removable()`, `Pasteable()` and `Previewable()` default to `true`. Enable `Openable(true)` to open a file using `OpenURLUsing()` or, if absent, the full-size preview link. Use `Downloadable(true)` to offer a download. [Provide protected links](uploads#providing-preview-and-download-links). These controls affect the browser only. They don't protect a link, prevent a different submission or grant access to storage.

Set `ThumbnailURLUsing()` on the upload to supply a smaller image or a raster thumbnail you generate for a document, such as a PNG of a PDF's first page. Without a thumbnail, the field displays the full-size image or a document icon. It uses native players for audio and video.

The field offers Open for [supported media](../../../ui/docs/07-uploads.md#providing-previews-and-links), PDFs and plain text. It doesn't embed documents or open raw SVG or HTML. Serve untrusted files from a separate origin without application cookies and force downloads with `Content-Disposition: attachment`.

<DynamicSetting language="go" methods="Removable() Pasteable() Previewable() Openable() Downloadable()" expressions="browser" />

Set `FetchFileInformation(false)` to skip browser metadata requests for existing files. This fixed setting defaults to `true`. Without metadata the field can't show sizes, previews or actions that depend on fetched links. The upload still authorizes metadata requests and validates submitted references, including their size and type.

Use `Placeholder()` for the picker hint, `UploadingMessage()` during a transfer and `UploadFailedMessage()` when a transfer fails. For server-side submission errors, use [`ValidationMessages()`](overview#changing-built-in-validation-messages) with `required`, `file` (invalid or unavailable file), `dimensions`, `min_files` (`:min`) or `max_files` (`:max`).

<DynamicSetting language="go" methods="Placeholder() UploadingMessage() UploadFailedMessage()" expressions="browser" />
