---
title: File upload
---

## Introduction

The file upload field uploads each file as soon as it's chosen and submits its stored path:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment")
```

By default, only signed-in users can upload JPEG and PNG files of up to 12 MB. To authorize uploads differently, for example for a tenant or a record, pass an [upload policy](upload-policies) to `Upload()`. Transfers inside modals and slide-overs aren't supported.

> [!CAUTION]
> Restrict [accepted file types](#file-type-validation) to what you need, and configure your web server so uploaded files can't execute as code. The browser submits an opaque reference, and Filament denies any existing file you haven't [authorized](#showing-existing-files).

## Configuring the storage disk and directory

By default, files are stored at the root of the `local` disk. To change the disk and directory for a specific field, use the `Disk()` and `Directory()` methods. Laravel Go has no `Visibility()` method: the disk's configuration controls whether its files are public:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	Disk("s3").
	Directory("form-attachments")
```

<DynamicSetting language="go" methods="Disk() Directory()" expressions="none" />

Filament never deletes stored files. Your application owns cleanup of files that are replaced or removed.

## Uploading multiple files

You may also upload multiple files. This submits an ordered list of stored paths. In Go, flags such as `Multiple()` take a `bool`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true)
```

<DynamicSetting language="go" methods="Multiple()" expressions="none" />

If you're decoding the submitted values into a struct, use a `[]string` for the field.

### Controlling the maximum parallel uploads

You can control the maximum number of parallel uploads using the `MaxParallelUploads()` method. It defaults to `2`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	MaxParallelUploads(1)
```

<DynamicSetting language="go" methods="MaxParallelUploads()" expressions="none" />

## Controlling file names

By default, a random file name is generated for each stored file, with an extension based on its detected type.

### Generating custom file names

You may customize how file names are generated using the `GetUploadedFileNameForStorageUsing()` method. The callback receives a `filament.UploadFile` with the temporary `Reference`, the detected `MIMEType` and the `Size` in bytes:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/date"
	"go.laravel.com/str"
)

forms.NewFileUpload("attachment").
	GetUploadedFileNameForStorageUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
		return date.Now(ctx).Format("20060102") + "-" + str.UUID(), nil
	})
```

Return 1 to 128 ASCII letters, digits, hyphens or underscores, without a path or extension. Filament appends the extension it detects from the file's contents.

### Keeping display names

You can keep each file's display name alongside its path using the `WithFileNames(true)` method. Each file is then submitted as an object containing `reference` and `name`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	WithFileNames(true)
```

Names come from the browser. Escape them when you display them, and never use them as storage paths.

## Showing existing files

Stored paths the form is filled with, from its record, `FillUsing()` or `Default()`, are shown and submitted unchanged without a policy. Filament never trusts file values from the browser, so these callbacks must not copy them from the request. IDs returned by `SaveUploadedFileUsing()` are also submitted unchanged, but like any other value, they only show once the policy's [`ResolveExistingUsing()` method](upload-policies#resolving-existing-files) authorizes them.

## Avatar mode

You can enable avatar mode for your file upload field using the `Avatar()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("avatar").
	Avatar()
```

This only allows images to be uploaded, crops them to a square, resizes larger ones to 500 × 500 pixels and displays them in a compact circle.

This feature pairs well with the [circle cropper](#allowing-users-to-crop-images-as-a-circle).

## Image editor

You can enable an image editor for your file upload field using the `ImageEditor()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Image().
	ImageEditor(true)
```

You can open the editor once you upload an image by clicking the pencil icon. Image processing works with JPEG, PNG and WebP files.

<DynamicSetting language="go" methods="ImageEditor()" expressions="none" />

### Allowing users to crop images to aspect ratios

You can allow users to crop images to a set of specific aspect ratios using the `ImageEditorAspectRatioOptions()` method. Use `ImageEditorFreeAspectRatio()` to also allow free cropping, which is listed first:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Image().
	ImageEditor(true).
	ImageEditorAspectRatioOptions([]string{"16:9", "4:3", "1:1"}).
	ImageEditorFreeAspectRatio(true)
```

<DynamicSetting language="go" methods="ImageEditorAspectRatioOptions() ImageEditorFreeAspectRatio()" expressions="none" />

### Customizing the image editor's empty fill color

By default, the image editor makes the empty space around the image transparent. You can customize this using the `ImageEditorEmptyFillColor()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Image().
	ImageEditor(true).
	ImageEditorEmptyFillColor("#000000")
```

<DynamicSetting language="go" methods="ImageEditorEmptyFillColor()" expressions="none" />

### Setting the image editor's viewport size

You can change the size of the image editor's viewport using the `ImageEditorViewportWidth()` and `ImageEditorViewportHeight()` methods. They default to 600 × 400 pixels:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Image().
	ImageEditor(true).
	ImageEditorViewportWidth(1920).
	ImageEditorViewportHeight(1080)
```

<DynamicSetting language="go" methods="ImageEditorViewportWidth() ImageEditorViewportHeight()" expressions="none" />

### Allowing users to crop images as a circle

You can allow users to crop images as a circle using the `CircleCropper()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Avatar().
	ImageEditor(true).
	CircleCropper(true)
```

<DynamicSetting language="go" methods="CircleCropper()" expressions="none" />

### Allowing users to edit SVG files

You can allow users to import a local SVG file into the editor using the `EditableSVGs()` method. The browser converts it to a PNG and uploads only the PNG, so the upload must accept `image/png`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("logo").
	Image().
	ImageEditor(true).
	EditableSVGs(true)
```

<DynamicSetting language="go" methods="EditableSVGs()" expressions="none" />

### Enforcing a specific aspect ratio

If you need all uploaded images to have a specific aspect ratio, combine the [`ImageAspectRatio()` validation method](#image-aspect-ratio-validation) with `AutomaticallyOpenImageEditorForAspectRatio()`. This opens a simplified crop editor when an image doesn't match:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("banner").
	Image().
	ImageAspectRatio("16:9").
	AutomaticallyOpenImageEditorForAspectRatio(true)
```

With `ImageEditor(true)` as well, users can also reopen the full editor on each uploaded image.

<DynamicSetting language="go" methods="AutomaticallyOpenImageEditorForAspectRatio()" expressions="none" />

### Cropping and resizing images without the editor

You can crop images to their aspect ratio using `AutomaticallyCropImagesToAspectRatio()`, and resize them using `AutomaticallyResizeImagesToWidth()` and `AutomaticallyResizeImagesToHeight()`. `AutomaticallyResizeImagesMode()` accepts `force`, `cover` (the default) or `contain`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Image().
	ImageAspectRatio("16:9").
	AutomaticallyCropImagesToAspectRatio(true).
	AutomaticallyResizeImagesMode("cover").
	AutomaticallyResizeImagesToWidth(1920).
	AutomaticallyResizeImagesToHeight(1080)
```

Images are upscaled to fit by default. Use `AutomaticallyUpscaleImagesWhenResizing(false)` to keep smaller images at their original size.

<DynamicSetting language="go" methods="AutomaticallyCropImagesToAspectRatio() AutomaticallyResizeImagesMode() AutomaticallyResizeImagesToWidth() AutomaticallyResizeImagesToHeight() AutomaticallyUpscaleImagesWhenResizing()" expressions="none" />

> [!WARNING]
> Automatic cropping keeps the center of the image. If you want users to choose which part to keep, use [`AutomaticallyOpenImageEditorForAspectRatio()`](#enforcing-a-specific-aspect-ratio) instead.

## Altering the appearance of the file upload area

### Displaying files in a grid

You can display files in a grid with large previews by setting the `PanelLayout()` to `grid`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	PanelLayout("grid")
```

<DynamicSetting language="go" methods="PanelLayout()" expressions="none" />

## Reordering files

You can allow users to reorder uploaded files using the `Reorderable()` method. New files are always added to the end of the list:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	Reorderable(true)
```

<DynamicSetting language="go" methods="Reorderable()" expressions="browser" />

## Opening files in a new tab

You can add a button to open each file in a new tab with the `Openable()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	Openable(true)
```

<DynamicSetting language="go" methods="Openable()" expressions="browser" />

### Customizing the URL used when opening a file

By default, the "open" button links to the file's preview URL. You can use a different URL with the `GetOpenableFileURLUsing()` method, which receives a `filament.UploadFile` with the stored file's `Path` and its `Disk`:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/urls"
)

forms.NewFileUpload("attachments").
	Multiple(true).
	Openable(true).
	GetOpenableFileURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
		return urls.TemporarySignedRoute(ctx, "attachments.show", 5*time.Minute, "path", file.Path)
	})
```

Returning `""` falls back to the preview URL. Protect the routes that serve your files.

## Downloading files

You can add a download button to each file with the `Downloadable()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	Downloadable(true)
```

<DynamicSetting language="go" methods="Downloadable()" expressions="browser" />

### Customizing the URL used when downloading a file

The download button needs a URL. Supply it using the `GetDownloadableFileURLUsing()` method, which receives a `filament.UploadFile` with the stored file's `Path` and its `Disk`:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/urls"
)

forms.NewFileUpload("attachments").
	Multiple(true).
	Downloadable(true).
	GetDownloadableFileURLUsing(func(ctx *filament.Context, file filament.UploadFile) (string, error) {
		return urls.TemporarySignedRoute(ctx, "attachments.download", 5*time.Minute, "path", file.Path)
	})
```

## Previewing files

By default, images, audio and video are previewed using the policy's [preview URLs](upload-policies#providing-preview-and-thumbnail-urls). If you wish to disable the preview for all files, you can use the `Previewable(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	Previewable(false)
```

<DynamicSetting language="go" methods="Previewable()" expressions="browser" />

## Moving files instead of copying when the form is submitted

By default, files are uploaded to temporary storage and copied to their destination when the form is submitted. If you wish to delete the temporary file after copying it, you can use the `MoveFiles()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	MoveFiles(true)
```

<DynamicSetting language="go" methods="MoveFiles()" expressions="none" />

## Preventing files from being stored permanently

If you wish to prevent files from being stored permanently when the form is submitted, you can use the `StoreFiles(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	StoreFiles(false)
```

When the form is submitted, the temporary reference is submitted instead of a stored path. You can then [process the temporary file](upload-policies#processing-temporary-files) yourself. This is perfect for temporary files like imported CSVs.

<DynamicSetting language="go" methods="StoreFiles()" expressions="none" />

### Saving uploaded files with a callback

You may completely customize how new files are saved using the `SaveUploadedFileUsing()` method. The callback receives each temporary `reference` and returns a durable ID to submit instead:

```go
import (
	"strconv"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/db"
)

forms.NewFileUpload("attachment").
	SaveUploadedFileUsing(func(ctx *filament.Context, reference string) (string, error) {
		path, err := ctx.CurrentUpload().Store(reference)
		if err != nil {
			return "", err
		}

		id, err := db.Table("attachments").InsertGetID(ctx, db.Values{"path": path})

		return strconv.FormatInt(id, 10), err
	})
```

Existing IDs are submitted unchanged.

### Storing files inside a repeater

Inside a [repeater](repeater), each item's files are stored through that item's field before the form handler runs, so its values contain stored paths. A temporary reference belongs to the item that uploaded it, so duplicating that item is disabled until the form is saved.

## Orienting images from their EXIF data

By default, images are oriented based on their EXIF data before they're processed. If you wish to disable this behavior, you can use the `OrientImagesFromExif(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	ImageEditor(true).
	OrientImagesFromExif(false)
```

<DynamicSetting language="go" methods="OrientImagesFromExif()" expressions="none" />

## Hiding the remove file button

It is also possible to hide the remove uploaded file button by using `Deletable(false)`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	Deletable(false)
```

<DynamicSetting language="go" methods="Deletable()" expressions="browser" />

`Deletable()` and `Reorderable()` only control the built-in buttons. Compare the submitted paths with the saved ones before saving if users mustn't change them.

## Preventing pasting files

You can disable the ability to paste files via the clipboard using the `Pasteable(false)` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	Pasteable(false)
```

<DynamicSetting language="go" methods="Pasteable()" expressions="browser" />

## Preventing file information fetching

While the form is loaded, the browser fetches the size, type and links of each existing file. You can use the `FetchFileInformation(false)` method to skip these requests:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	FetchFileInformation(false)
```

<DynamicSetting language="go" methods="FetchFileInformation()" expressions="none" />

## Customizing the placeholder and messages

You may customize the text inviting users to choose a file using the `Placeholder()` method, the message shown during a transfer using `UploadingMessage()`, and the message shown when a transfer fails using `UploadFailedMessage()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	Placeholder("Choose an attachment").
	UploadingMessage("Uploading attachment...").
	UploadFailedMessage("The attachment could not be uploaded.")
```

The placeholder defaults to "Choose file", or "Choose files" for a field that accepts multiple files. The messages default to "Uploading file..." and "Upload failed.". An empty value from the server uses the default, so a browser expression should return the text itself. Image editing errors and size limits keep their own messages.

<DynamicSetting language="go" methods="Placeholder() UploadingMessage() UploadFailedMessage()" expressions="browser" />

## File upload validation

As well as all rules listed on the [forms](overview) page, there are additional rules that are specific to file uploads. Filament checks each new file's contents again when the form is submitted, and each existing file that `ResolveExistingUsing()` authorizes. Stored paths the form fills are accepted without being read.

### File type validation

You may restrict the types of files that may be uploaded using the `AcceptedFileTypes()` method, and passing exact MIME types. Filament detects each type from the file's contents, not its name:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("document").
	AcceptedFileTypes("application/pdf")
```

You may also use the `Image()` method as shorthand to allow JPEG, PNG and WebP images:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("image").
	Image()
```

#### Custom MIME type mapping

Some file formats may not be recognized correctly by the browser. You can define MIME types for specific file extensions using the `MIMETypeMap()` method. Each type must already be accepted:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("receipt").
	MIMETypeMap(map[string]string{
		"jfif": "image/jpeg",
	})
```

<DynamicSetting language="go" methods="MIMETypeMap()" expressions="none" />

### File size validation

You may also restrict the size of uploaded files in kilobytes:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachment").
	MinSize(512).
	MaxSize(1024)
```

The maximum defaults to 12 MB. Check your proxy limits before raising it, or [upload directly to S3](upload-policies#uploading-directly-to-s3).

### Image dimension validation

You may restrict the dimensions of uploaded images using the `Rules()` method with `forms.NewDimensions()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/validation"
)

forms.NewFileUpload("photo").
	Image().
	Rules([]validation.Rule{
		forms.NewDimensions().MinWidth(800).MinHeight(600),
	})
```

Dimensions are checked in the stored pixel orientation, after any cropping or resizing in the browser.

### Image aspect ratio validation

You may restrict the aspect ratio of uploaded images using the `ImageAspectRatio()` method. Pass a list to allow several ratios:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("banner").
	Image().
	ImageAspectRatio([]string{"16:9", "4:3"})
```

<DynamicSetting language="go" methods="ImageAspectRatio()" expressions="none" />

> [!TIP]
> To help users meet the ratio instead of rejecting their images, use [`AutomaticallyOpenImageEditorForAspectRatio()`](#enforcing-a-specific-aspect-ratio) or [`AutomaticallyCropImagesToAspectRatio()`](#cropping-and-resizing-images-without-the-editor).

### Number of files validation

You may customize the number of files that may be uploaded, using the `MinFiles()` and `MaxFiles()` methods. `MaxFiles()` defaults to `30` with `Multiple(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewFileUpload("attachments").
	Multiple(true).
	MinFiles(2).
	MaxFiles(5)
```

<DynamicSetting language="go" methods="MinFiles() MaxFiles()" expressions="none" />

You can customize the error messages with `ValidationMessages()`, using the `file`, `min`, `max` and `dimensions` keys.
