---
title: File upload
---

## Introduction

The file upload field uploads each file as soon as it's chosen and submits its stored path:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
```

By default, only signed-in users can upload JPEG and PNG files of up to 12 MB. To authorize uploads differently, for example for a tenant or a record, pass an [upload policy](upload-policies) to `upload()`. Transfers inside modals and slide-overs aren't supported.

> [!CAUTION]
> Restrict [accepted file types](#file-type-validation) to what you need, and configure your web server so uploaded files can't execute as code. The browser submits an opaque reference, and Filament denies any existing file you haven't [authorized](#showing-existing-files).

## Configuring the storage disk and directory

By default, files are stored at the root of the `local` disk. To change the disk and directory for a specific field, use the `disk()` and `directory()` methods. Laravel Rust has no `visibility()` method: the disk's configuration controls whether its files are public:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .disk("s3")
    .directory("form-attachments")
```

<DynamicSetting language="rust" methods="disk() directory()" expressions="none" />

Filament never deletes stored files. Your application owns cleanup of files that are replaced or removed.

## Uploading multiple files

You may also upload multiple files. This submits an ordered list of stored paths. In Rust, flags such as `multiple()` take a `bool`:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
```

<DynamicSetting language="rust" methods="multiple()" expressions="none" />

If you're saving the paths on a model, store them in a `laravel::db::Json<Vec<String>>` attribute.

### Controlling the maximum parallel uploads

You can control the maximum number of parallel uploads using the `max_parallel_uploads()` method. It defaults to `2`:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .max_parallel_uploads(1)
```

<DynamicSetting language="rust" methods="max_parallel_uploads()" expressions="none" />

## Controlling file names

By default, a random file name is generated for each stored file, with an extension based on its detected type.

### Generating custom file names

You may customize how file names are generated using the `get_uploaded_file_name_for_storage_using()` method. The callback receives `Context` and the temporary `UploadFile`, with its `reference`, detected `mime_type` and `size` in bytes:

```rust
use filament::forms::FileUpload;
use laravel::str;

FileUpload::new("attachment")
    .get_uploaded_file_name_for_storage_using(|_, _| async move {
        Ok(format!("{}-{}", laravel::now().strftime("%Y%m%d"), str::uuid()))
    })
```

Return 1 to 128 ASCII letters, digits, hyphens or underscores, without a path or extension. Filament appends the extension it detects from the file's contents.

### Keeping display names

You can keep each file's display name alongside its path using the `with_file_names()` method. Each file is then submitted as an object containing `reference` and `name`:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .with_file_names(true)
```

Names come from the browser. Escape them when you display them, and never use them as storage paths.

## Showing existing files

Stored paths the form is filled with, from its record, `fill_using()` or `default()`, are shown and submitted unchanged without a policy. Filament never trusts file values from the browser, so these callbacks must not copy them from the request. IDs returned by `save_uploaded_file_using()` are also submitted unchanged, but like any other value, they only show once the policy's [`resolve_existing_using()` method](upload-policies#resolving-existing-files) authorizes them.

## Avatar mode

You can enable avatar mode for your file upload field using the `avatar()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("avatar")
    .avatar()
```

This only allows images to be uploaded, crops them to a square, resizes larger ones to 500 × 500 pixels and displays them in a compact circle.

This feature pairs well with the [circle cropper](#allowing-users-to-crop-images-as-a-circle).

## Image editor

You can enable an image editor for your file upload field using the `image_editor()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .image()
    .image_editor(true)
```

You can open the editor once you upload an image by clicking the pencil icon. Image processing works with JPEG, PNG and WebP files.

<DynamicSetting language="rust" methods="image_editor()" expressions="none" />

### Allowing users to crop images to aspect ratios

You can allow users to crop images to a set of specific aspect ratios using the `image_editor_aspect_ratio_options()` method. Use `image_editor_free_aspect_ratio()` to also allow free cropping, which is listed first:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .image()
    .image_editor(true)
    .image_editor_aspect_ratio_options(["16:9", "4:3", "1:1"])
    .image_editor_free_aspect_ratio(true)
```

<DynamicSetting language="rust" methods="image_editor_aspect_ratio_options() image_editor_free_aspect_ratio()" expressions="none" />

### Customizing the image editor's empty fill color

By default, the image editor makes the empty space around the image transparent. You can customize this using the `image_editor_empty_fill_color()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .image()
    .image_editor(true)
    .image_editor_empty_fill_color("#000000")
```

<DynamicSetting language="rust" methods="image_editor_empty_fill_color()" expressions="none" />

### Setting the image editor's viewport size

You can change the size of the image editor's viewport using the `image_editor_viewport_width()` and `image_editor_viewport_height()` methods. They default to 600 × 400 pixels:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .image()
    .image_editor(true)
    .image_editor_viewport_width(1920)
    .image_editor_viewport_height(1080)
```

<DynamicSetting language="rust" methods="image_editor_viewport_width() image_editor_viewport_height()" expressions="none" />

### Allowing users to crop images as a circle

You can allow users to crop images as a circle using the `circle_cropper()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .avatar()
    .image_editor(true)
    .circle_cropper(true)
```

<DynamicSetting language="rust" methods="circle_cropper()" expressions="none" />

### Allowing users to edit SVG files

You can allow users to import a local SVG file into the editor using the `editable_svgs()` method. The browser converts it to a PNG and uploads only the PNG, so the upload must accept `image/png`:

```rust
use filament::forms::FileUpload;

FileUpload::new("logo")
    .image()
    .image_editor(true)
    .editable_svgs(true)
```

<DynamicSetting language="rust" methods="editable_svgs()" expressions="none" />

### Enforcing a specific aspect ratio

If you need all uploaded images to have a specific aspect ratio, combine the [`image_aspect_ratio()` validation method](#image-aspect-ratio-validation) with `automatically_open_image_editor_for_aspect_ratio()`. This opens a simplified crop editor when an image doesn't match:

```rust
use filament::forms::FileUpload;

FileUpload::new("banner")
    .image()
    .image_aspect_ratio("16:9")
    .automatically_open_image_editor_for_aspect_ratio(true)
```

With `image_editor(true)` as well, users can also reopen the full editor on each uploaded image.

<DynamicSetting language="rust" methods="automatically_open_image_editor_for_aspect_ratio()" expressions="none" />

### Cropping and resizing images without the editor

You can crop images to their aspect ratio using `automatically_crop_images_to_aspect_ratio()`, and resize them using `automatically_resize_images_to_width()` and `automatically_resize_images_to_height()`. `automatically_resize_images_mode()` accepts `FileUploadResizeMode::Force`, `Cover` (the default) or `Contain`:

```rust
use filament::forms::{FileUpload, FileUploadResizeMode};

FileUpload::new("image")
    .image()
    .image_aspect_ratio("16:9")
    .automatically_crop_images_to_aspect_ratio(true)
    .automatically_resize_images_mode(FileUploadResizeMode::Cover)
    .automatically_resize_images_to_width(1920)
    .automatically_resize_images_to_height(1080)
```

Images are upscaled to fit by default. Use `automatically_upscale_images_when_resizing(false)` to keep smaller images at their original size.

<DynamicSetting language="rust" methods="automatically_crop_images_to_aspect_ratio() automatically_resize_images_mode() automatically_resize_images_to_width() automatically_resize_images_to_height() automatically_upscale_images_when_resizing()" expressions="none" />

> [!WARNING]
> Automatic cropping keeps the center of the image. If you want users to choose which part to keep, use [`automatically_open_image_editor_for_aspect_ratio()`](#enforcing-a-specific-aspect-ratio) instead.

## Altering the appearance of the file upload area

### Displaying files in a grid

You can display files in a grid with large previews by setting the `panel_layout()` to `FileUploadPanelLayout::Grid`:

```rust
use filament::forms::{FileUpload, FileUploadPanelLayout};

FileUpload::new("attachments")
    .multiple(true)
    .panel_layout(FileUploadPanelLayout::Grid)
```

<DynamicSetting language="rust" methods="panel_layout()" expressions="none" />

## Reordering files

You can allow users to reorder uploaded files using the `reorderable()` method. New files are always added to the end of the list:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .reorderable(true)
```

<DynamicSetting language="rust" methods="reorderable()" expressions="browser" />

## Opening files in a new tab

You can add a button to open each file in a new tab with the `openable()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .openable(true)
```

<DynamicSetting language="rust" methods="openable()" expressions="browser" />

### Customizing the URL used when opening a file

By default, the "open" button links to the file's preview URL. You can use a different URL with the `get_openable_file_url_using()` method, which receives `Context` and an `UploadFile` with the stored file's `path` and its `disk`:

```rust
use filament::forms::FileUpload;
use laravel::storage;
use laravel::time::ToSpan;

FileUpload::new("attachments")
    .multiple(true)
    .openable(true)
    .get_openable_file_url_using(|_, file| async move {
        let url = storage::disk(&file.disk)?
            .temporary_url(&file.path, 5.minutes())
            .await?;

        Ok(Some(url))
    })
```

Returning `None` falls back to the preview URL. Protect the routes that serve your files.

## Downloading files

You can add a download button to each file with the `downloadable()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .downloadable(true)
```

<DynamicSetting language="rust" methods="downloadable()" expressions="browser" />

### Customizing the URL used when downloading a file

The download button needs a URL. Supply it using the `get_downloadable_file_url_using()` method, which receives `Context` and an `UploadFile` with the stored file's `path` and its `disk`:

```rust
use filament::forms::FileUpload;
use laravel::storage;
use laravel::time::ToSpan;

FileUpload::new("attachments")
    .multiple(true)
    .downloadable(true)
    .get_downloadable_file_url_using(|_, file| async move {
        let url = storage::disk(&file.disk)?
            .temporary_url(&file.path, 5.minutes())
            .await?;

        Ok(Some(url))
    })
```

## Previewing files

By default, images, audio and video are previewed using the policy's [preview URLs](upload-policies#providing-preview-and-thumbnail-urls). If you wish to disable the preview for all files, you can use the `previewable(false)` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .previewable(false)
```

<DynamicSetting language="rust" methods="previewable()" expressions="browser" />

## Moving files instead of copying when the form is submitted

By default, files are uploaded to temporary storage and copied to their destination when the form is submitted. If you wish to delete the temporary file after copying it, you can use the `move_files()` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .move_files(true)
```

<DynamicSetting language="rust" methods="move_files()" expressions="none" />

## Preventing files from being stored permanently

If you wish to prevent files from being stored permanently when the form is submitted, you can use the `store_files(false)` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .store_files(false)
```

When the form is submitted, the temporary reference is submitted instead of a stored path. You can then [process the temporary file](upload-policies#processing-temporary-files) yourself. This is perfect for temporary files like imported spreadsheets.

<DynamicSetting language="rust" methods="store_files()" expressions="none" />

### Saving uploaded files with a callback

You may completely customize how new files are saved using the `save_uploaded_file_using()` method. The callback receives `Context` and each temporary reference, and returns a durable ID to submit instead:

```rust
use filament::forms::FileUpload;
use laravel::db::{self, values};

FileUpload::new("attachment")
    .save_uploaded_file_using(|context, reference| async move {
        let path = context.current_upload()?.store(&reference).await?;
        let id = db::table("attachments")
            .insert_get_id(values! { path: path }, "id")
            .await?;

        Ok(id.to_string())
    })
```

Existing IDs are submitted unchanged.

### Storing files inside a repeater

Inside a [repeater](repeater), each item's files are stored through that item's field before the form handler runs, so the handler receives stored paths. A temporary reference belongs to the item that uploaded it, so duplicating that item is disabled until the form is saved.

## Orienting images from their EXIF data

By default, images are oriented based on their EXIF data before they're processed. If you wish to disable this behavior, you can use the `orient_images_from_exif(false)` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .image_editor(true)
    .orient_images_from_exif(false)
```

<DynamicSetting language="rust" methods="orient_images_from_exif()" expressions="none" />

## Hiding the remove file button

It is also possible to hide the remove uploaded file button by using `deletable(false)`:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .deletable(false)
```

<DynamicSetting language="rust" methods="deletable()" expressions="browser" />

`deletable()` and `reorderable()` only control the built-in buttons. Compare the submitted paths with the saved ones before saving if users mustn't change them.

## Preventing pasting files

You can disable the ability to paste files via the clipboard using the `pasteable(false)` method:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .pasteable(false)
```

<DynamicSetting language="rust" methods="pasteable()" expressions="browser" />

## Preventing file information fetching

While the form is loaded, the browser fetches the size, type and links of each existing file. You can use the `fetch_file_information(false)` method to skip these requests:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .fetch_file_information(false)
```

<DynamicSetting language="rust" methods="fetch_file_information()" expressions="none" />

## Customizing the placeholder and messages

You may customize the text inviting users to choose a file using the `placeholder()` method, the message shown during a transfer using `uploading_message()`, and the message shown when a transfer fails using `upload_failed_message()`:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .placeholder("Choose an attachment")
    .uploading_message("Uploading attachment...")
    .upload_failed_message("The attachment could not be uploaded.")
```

The placeholder defaults to "Choose file", or "Choose files" for a field that accepts multiple files. The messages default to "Uploading file..." and "Upload failed.". An empty value from the server uses the default, so a browser expression should return the text itself. Image editing errors and size limits keep their own messages.

<DynamicSetting language="rust" methods="placeholder() uploading_message() upload_failed_message()" expressions="browser" />

## File upload validation

As well as all rules listed on the [forms](overview) page, there are additional rules that are specific to file uploads. Filament checks each new file's contents again when the form is submitted, and each existing file that `resolve_existing_using()` authorizes. Stored paths the form fills are accepted without being read.

### File type validation

You may restrict the types of files that may be uploaded using the `accepted_file_types()` method, and passing an array of exact MIME types. Filament detects each type from the file's contents, not its name, using the `infer` crate, which doesn't recognize plain text:

```rust
use filament::forms::FileUpload;

FileUpload::new("document")
    .accepted_file_types(["application/pdf"])
```

You may also use the `image()` method as shorthand to allow JPEG, PNG and WebP images:

```rust
use filament::forms::FileUpload;

FileUpload::new("image")
    .image()
```

#### Custom MIME type mapping

Some file formats may not be recognized correctly by the browser. You can define MIME types for specific file extensions using the `mime_type_map()` method. Each type must already be accepted:

```rust
use filament::forms::FileUpload;

FileUpload::new("receipt")
    .mime_type_map([
        ("jfif", "image/jpeg"),
    ])
```

<DynamicSetting language="rust" methods="mime_type_map()" expressions="none" />

### File size validation

You may also restrict the size of uploaded files in kilobytes:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachment")
    .min_size(512)
    .max_size(1024)
```

The maximum defaults to 12 MB. Check your proxy limits before raising it, or [upload directly to S3](upload-policies#uploading-directly-to-s3).

### Image dimension validation

You may restrict the dimensions of uploaded images using the `rules()` method with `Dimensions`:

```rust
use filament::forms::{Dimensions, FileUpload};

FileUpload::new("photo")
    .image()
    .rules([
        Dimensions::new().min_width(800).min_height(600),
    ])
```

Dimensions are checked in the stored pixel orientation, after any cropping or resizing in the browser.

### Image aspect ratio validation

You may restrict the aspect ratio of uploaded images using the `image_aspect_ratio()` method. Pass an array to allow several ratios:

```rust
use filament::forms::FileUpload;

FileUpload::new("banner")
    .image()
    .image_aspect_ratio(["16:9", "4:3"])
```

<DynamicSetting language="rust" methods="image_aspect_ratio()" expressions="none" />

> [!TIP]
> To help users meet the ratio instead of rejecting their images, use [`automatically_open_image_editor_for_aspect_ratio()`](#enforcing-a-specific-aspect-ratio) or [`automatically_crop_images_to_aspect_ratio()`](#cropping-and-resizing-images-without-the-editor).

### Number of files validation

You may customize the number of files that may be uploaded, using the `min_files()` and `max_files()` methods. `max_files()` defaults to `30` with `multiple(true)`:

```rust
use filament::forms::FileUpload;

FileUpload::new("attachments")
    .multiple(true)
    .min_files(2)
    .max_files(5)
```

<DynamicSetting language="rust" methods="min_files() max_files()" expressions="none" />

You can customize the error messages with `validation_messages()`, using the `file`, `min`, `max` and `dimensions` keys.
