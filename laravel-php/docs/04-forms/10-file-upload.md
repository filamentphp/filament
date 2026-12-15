---
title: File upload
---

## Introduction

The file upload field uploads each file as soon as it's chosen and submits its stored path:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment');
```

By default, only signed-in users can upload JPEG and PNG files of up to 12 MB. To authorize uploads differently, for example for a tenant or a record, pass an [upload policy](11-upload-policies.md) to `upload()`. Transfers inside modals and slide-overs aren't supported.

> [!CAUTION]
> Restrict [accepted file types](#file-type-validation) to what you need, and configure your web server so uploaded files can't execute as code. The browser submits an opaque reference, and Filament denies any existing file you haven't [authorized](#showing-existing-files).

## Configuring the storage disk and directory

By default, files are stored at the root of your application's default filesystem disk. To change the disk and directory for a specific field, and the visibility of files, use the `disk()`, `directory()` and `visibility()` methods. Files are private unless the disk is named `public`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->disk('s3')
    ->directory('form-attachments')
    ->visibility('public');
```

<DynamicSetting language="php" methods="disk() directory() visibility()" expressions="none" />

Filament never deletes stored files. Your application owns cleanup of files that are replaced or removed.

## Uploading multiple files

You may also upload multiple files. This submits an ordered list of stored paths:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple();
```

<DynamicSetting language="php" methods="multiple()" expressions="none" />

If you're saving the paths using Eloquent, add an `array` [cast](https://laravel.com/docs/eloquent-mutators#array-and-json-casting) to the model attribute.

### Controlling the maximum parallel uploads

You can control the maximum number of parallel uploads using the `maxParallelUploads()` method. It defaults to `2`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->maxParallelUploads(1);
```

<DynamicSetting language="php" methods="maxParallelUploads()" expressions="none" />

## Controlling file names

By default, a random file name is generated for each stored file, with an extension based on its detected type.

### Generating custom file names

You may customize how file names are generated using the `getUploadedFileNameForStorageUsing()` method. The callback can request the temporary `$reference`, the detected `$mimeType` and the `$size` in bytes:

```php
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Str;

FileUpload::make('attachment')
    ->getUploadedFileNameForStorageUsing(fn (): string => now()->format('Ymd') . '-' . Str::uuid());
```

Return 1 to 128 ASCII letters, digits, hyphens or underscores, without a path or extension. Filament appends the extension it detects from the file's contents.

### Keeping display names

You can keep each file's display name alongside its path using the `withFileNames()` method. Each file is then submitted as an array containing `reference` and `name`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->withFileNames();
```

Names come from the browser. Escape them when you display them, and never use them as storage paths.

## Showing existing files

Stored paths the form is filled with, from its record, `fillUsing()` or `default()`, are shown and submitted unchanged without a policy. Filament never trusts file values from the browser, so these callbacks must not copy them from the request. IDs returned by `saveUploadedFileUsing()` are also submitted unchanged, but like any other value, they only show once the policy's [`resolveExistingUsing()` method](11-upload-policies.md#resolving-existing-files) authorizes them.

## Avatar mode

You can enable avatar mode for your file upload field using the `avatar()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('avatar')
    ->avatar();
```

This only allows images to be uploaded, crops them to a square, resizes larger ones to 500 × 500 pixels and displays them in a compact circle.

This feature pairs well with the [circle cropper](#allowing-users-to-crop-images-as-a-circle).

## Image editor

You can enable an image editor for your file upload field using the `imageEditor()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->image()
    ->imageEditor();
```

You can open the editor once you upload an image by clicking the pencil icon. Image processing works with JPEG, PNG and WebP files.

<DynamicSetting language="php" methods="imageEditor()" expressions="none" />

### Allowing users to crop images to aspect ratios

You can allow users to crop images to a set of specific aspect ratios using the `imageEditorAspectRatioOptions()` method. Pass `null` as an option to allow free cropping:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->image()
    ->imageEditor()
    ->imageEditorAspectRatioOptions([
        null,
        '16:9',
        '4:3',
        '1:1',
    ]);
```

<DynamicSetting language="php" methods="imageEditorAspectRatioOptions()" expressions="none" />

### Customizing the image editor's empty fill color

By default, the image editor makes the empty space around the image transparent. You can customize this using the `imageEditorEmptyFillColor()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->image()
    ->imageEditor()
    ->imageEditorEmptyFillColor('#000000');
```

<DynamicSetting language="php" methods="imageEditorEmptyFillColor()" expressions="none" />

### Setting the image editor's viewport size

You can change the size of the image editor's viewport using the `imageEditorViewportWidth()` and `imageEditorViewportHeight()` methods. They default to 600 × 400 pixels:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->image()
    ->imageEditor()
    ->imageEditorViewportWidth(1920)
    ->imageEditorViewportHeight(1080);
```

<DynamicSetting language="php" methods="imageEditorViewportWidth() imageEditorViewportHeight()" expressions="none" />

### Allowing users to crop images as a circle

You can allow users to crop images as a circle using the `circleCropper()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->avatar()
    ->imageEditor()
    ->circleCropper();
```

<DynamicSetting language="php" methods="circleCropper()" expressions="none" />

### Allowing users to edit SVG files

You can allow users to import a local SVG file into the editor using the `editableSvgs()` method. The browser converts it to a PNG and uploads only the PNG, so the upload must accept `image/png`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('logo')
    ->image()
    ->imageEditor()
    ->editableSvgs();
```

<DynamicSetting language="php" methods="editableSvgs()" expressions="none" />

### Enforcing a specific aspect ratio

If you need all uploaded images to have a specific aspect ratio, combine the [`imageAspectRatio()` validation method](#image-aspect-ratio-validation) with `automaticallyOpenImageEditorForAspectRatio()`. This opens a simplified crop editor when an image doesn't match:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('banner')
    ->image()
    ->imageAspectRatio('16:9')
    ->automaticallyOpenImageEditorForAspectRatio();
```

With `imageEditor()` as well, users can also reopen the full editor on each uploaded image.

<DynamicSetting language="php" methods="automaticallyOpenImageEditorForAspectRatio()" expressions="none" />

### Cropping and resizing images without the editor

You can crop images to their aspect ratio using `automaticallyCropImagesToAspectRatio()`, and resize them using `automaticallyResizeImagesToWidth()` and `automaticallyResizeImagesToHeight()`. `automaticallyResizeImagesMode()` accepts `force`, `cover` (the default) or `contain`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->image()
    ->imageAspectRatio('16:9')
    ->automaticallyCropImagesToAspectRatio()
    ->automaticallyResizeImagesMode('cover')
    ->automaticallyResizeImagesToWidth(1920)
    ->automaticallyResizeImagesToHeight(1080);
```

Images are upscaled to fit by default. Use `automaticallyUpscaleImagesWhenResizing(false)` to keep smaller images at their original size.

<DynamicSetting language="php" methods="automaticallyCropImagesToAspectRatio() automaticallyResizeImagesMode() automaticallyResizeImagesToWidth() automaticallyResizeImagesToHeight() automaticallyUpscaleImagesWhenResizing()" expressions="none" />

> [!WARNING]
> Automatic cropping keeps the center of the image. If you want users to choose which part to keep, use [`automaticallyOpenImageEditorForAspectRatio()`](#enforcing-a-specific-aspect-ratio) instead.

## Altering the appearance of the file upload area

### Displaying files in a grid

You can display files in a grid with large previews by setting the `panelLayout()` to `grid`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->panelLayout('grid');
```

<DynamicSetting language="php" methods="panelLayout()" expressions="none" />

## Reordering files

You can allow users to reorder uploaded files using the `reorderable()` method. New files are always added to the end of the list:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->reorderable();
```

<DynamicSetting language="php" methods="reorderable()" expressions="browser" />

## Opening files in a new tab

You can add a button to open each file in a new tab with the `openable()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->openable();
```

<DynamicSetting language="php" methods="openable()" expressions="browser" />

### Customizing the URL used when opening a file

By default, the "open" button links to the file's preview URL. You can use a different URL with the `getOpenableFileUrlUsing()` method, which can request the stored `$file` path and its `$disk`:

```php
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\URL;

FileUpload::make('attachments')
    ->multiple()
    ->openable()
    ->getOpenableFileUrlUsing(fn (string $file): string => URL::temporarySignedRoute('attachments.show', now()->addMinutes(5), ['path' => $file]));
```

Returning `null` falls back to the preview URL. Protect the routes that serve your files.

## Downloading files

You can add a download button to each file with the `downloadable()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->downloadable();
```

<DynamicSetting language="php" methods="downloadable()" expressions="browser" />

### Customizing the URL used when downloading a file

The download button needs a URL. Supply it using the `getDownloadableFileUrlUsing()` method, which can request the stored `$file` path and its `$disk`:

```php
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\URL;

FileUpload::make('attachments')
    ->multiple()
    ->downloadable()
    ->getDownloadableFileUrlUsing(fn (string $file): string => URL::temporarySignedRoute('attachments.download', now()->addMinutes(5), ['path' => $file]));
```

## Previewing files

By default, images, audio and video are previewed using the policy's [preview URLs](11-upload-policies.md#providing-preview-and-thumbnail-urls). If you wish to disable the preview for all files, you can use the `previewable(false)` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->previewable(false);
```

<DynamicSetting language="php" methods="previewable()" expressions="browser" />

## Moving files instead of copying when the form is submitted

By default, files are uploaded to temporary storage and copied to their destination when the form is submitted. If you wish to delete the temporary file after copying it, you can use the `moveFiles()` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->moveFiles();
```

<DynamicSetting language="php" methods="moveFiles()" expressions="none" />

## Preventing files from being stored permanently

If you wish to prevent files from being stored permanently when the form is submitted, you can use the `storeFiles(false)` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->storeFiles(false);
```

When the form is submitted, the temporary reference is submitted instead of a stored path. You can then [process the temporary file](11-upload-policies.md#processing-temporary-files) yourself. This is perfect for temporary files like imported CSVs.

<DynamicSetting language="php" methods="storeFiles()" expressions="none" />

### Saving uploaded files with a callback

You may completely customize how new files are saved using the `saveUploadedFileUsing()` method. The callback receives each temporary `$reference` and returns a durable ID to submit instead:

```php
use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\DB;

FileUpload::make('attachment')
    ->saveUploadedFileUsing(fn (Context $context, string $reference): string => (string) DB::table('attachments')->insertGetId([
        'path' => $context->upload()->store($reference),
    ]));
```

Existing IDs are submitted unchanged.

### Storing files inside a repeater

Inside a [repeater](04-repeater.md), each item's files are stored through that item's field before the form handler runs, so `$data` contains stored paths. A temporary reference belongs to the item that uploaded it, so duplicating that item is disabled until the form is saved.

## Orienting images from their EXIF data

By default, images are oriented based on their EXIF data before they're processed. If you wish to disable this behavior, you can use the `orientImagesFromExif(false)` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->imageEditor()
    ->orientImagesFromExif(false);
```

<DynamicSetting language="php" methods="orientImagesFromExif()" expressions="none" />

## Hiding the remove file button

It is also possible to hide the remove uploaded file button by using `deletable(false)`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->deletable(false);
```

<DynamicSetting language="php" methods="deletable()" expressions="browser" />

`deletable()` and `reorderable()` only control the built-in buttons. Compare the submitted paths with the saved ones before saving if users mustn't change them.

## Preventing pasting files

You can disable the ability to paste files via the clipboard using the `pasteable(false)` method:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->pasteable(false);
```

<DynamicSetting language="php" methods="pasteable()" expressions="browser" />

## Preventing file information fetching

While the form is loaded, the browser fetches the size, type and links of each existing file. You can use the `fetchFileInformation(false)` method to skip these requests:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->fetchFileInformation(false);
```

<DynamicSetting language="php" methods="fetchFileInformation()" expressions="none" />

## Customizing the placeholder and messages

You may customize the text inviting users to choose a file using the `placeholder()` method, the message shown during a transfer using `uploadingMessage()`, and the message shown when a transfer fails using `uploadFailedMessage()`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->placeholder('Choose an attachment')
    ->uploadingMessage('Uploading attachment...')
    ->uploadFailedMessage('The attachment could not be uploaded.');
```

The placeholder defaults to "Choose file", or "Choose files" for a field that accepts multiple files. The messages default to "Uploading file..." and "Upload failed.". An empty value from the server uses the default, so a browser expression should return the text itself. Image editing errors and size limits keep their own messages.

<DynamicSetting language="php" methods="placeholder() uploadingMessage() uploadFailedMessage()" expressions="browser" />

## File upload validation

As well as all rules listed on the [forms](01-overview.md) page, there are additional rules that are specific to file uploads. Filament checks each new file's contents again when the form is submitted, and each existing file that `resolveExistingUsing()` authorizes. Stored paths the form fills are accepted without being read.

### File type validation

You may restrict the types of files that may be uploaded using the `acceptedFileTypes()` method, and passing an array of exact MIME types. Filament detects each type from the file's contents, not its name:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('document')
    ->acceptedFileTypes(['application/pdf']);
```

You may also use the `image()` method as shorthand to allow JPEG, PNG and WebP images:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('image')
    ->image();
```

#### Custom MIME type mapping

Some file formats may not be recognized correctly by the browser. You can define MIME types for specific file extensions using the `mimeTypeMap()` method. Each type must already be accepted:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('receipt')
    ->mimeTypeMap([
        'jfif' => 'image/jpeg',
    ]);
```

<DynamicSetting language="php" methods="mimeTypeMap()" expressions="none" />

### File size validation

You may also restrict the size of uploaded files in kilobytes:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachment')
    ->minSize(512)
    ->maxSize(1024);
```

The maximum defaults to 12 MB. Check your `upload_max_filesize`, `post_max_size` and proxy limits before raising it, or [upload directly to S3](11-upload-policies.md#uploading-directly-to-s3).

### Image dimension validation

You may restrict the dimensions of uploaded images using the `rules()` method with Laravel's `Rule::dimensions()`:

```php
use Filament\Forms\Components\FileUpload;
use Illuminate\Validation\Rule;

FileUpload::make('photo')
    ->image()
    ->rules([
        Rule::dimensions()->minWidth(800)->minHeight(600),
    ]);
```

Dimensions are checked in the stored pixel orientation, after any cropping or resizing in the browser.

### Image aspect ratio validation

You may restrict the aspect ratio of uploaded images using the `imageAspectRatio()` method. Pass an array to allow several ratios:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('banner')
    ->image()
    ->imageAspectRatio(['16:9', '4:3']);
```

<DynamicSetting language="php" methods="imageAspectRatio()" expressions="none" />

> [!TIP]
> To help users meet the ratio instead of rejecting their images, use [`automaticallyOpenImageEditorForAspectRatio()`](#enforcing-a-specific-aspect-ratio) or [`automaticallyCropImagesToAspectRatio()`](#cropping-and-resizing-images-without-the-editor).

### Number of files validation

You may customize the number of files that may be uploaded, using the `minFiles()` and `maxFiles()` methods. `maxFiles()` defaults to `30` with `multiple()`:

```php
use Filament\Forms\Components\FileUpload;

FileUpload::make('attachments')
    ->multiple()
    ->minFiles(2)
    ->maxFiles(5);
```

<DynamicSetting language="php" methods="minFiles() maxFiles()" expressions="none" />

You can customize the error messages with `validationMessages()`, using the `file`, `min`, `max` and `dimensions` keys.
