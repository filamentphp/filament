---
title: File upload
---

## Introduction

Use `FileUpload` to attach files to a form in a page schema. Transfers inside modals and slide-overs aren't supported. The browser uploads each file separately and puts an opaque reference in form state. **Existing files are denied by default**, including real paths on your disk. To edit saved files, fill the field with IDs and [authorize each file](#showing-existing-files-and-links).

After [installing Filament](../01-introduction/02-installation.md), pass an [upload policy](08-uploads.md) directly to the field with `upload()`. This example lets signed-in members add receipts to their own account. It assumes a working login, a private Laravel `local` disk and a `receipts` table with `user_id` and `path` columns:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Page;
use Filament\Panel;
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$receipts = Upload::make(
    'receipts',
    maxBytes: 2 * 1024 * 1024,
    scopeUsing: static function (Request $request): ?string {
        $owner = $request->user()?->getAuthIdentifier();

        return $owner === null ? null : "member:{$owner}";
    },
)
    ->storage(directory: 'receipts');

$form = Form::make('claim')
    ->schema([
        FileUpload::make('receipt')
            ->upload($receipts)
            ->storeFiles()
            ->required(),
    ])
    ->submitUsing(static function (Request $request, array $data): void {
        DB::table('receipts')->insert([
            'user_id' => $request->user()->getAuthIdentifier(),
            'path' => $data['receipt'],
        ]);
    });

Panel::make('admin')
    ->middleware(['auth'])
    ->pages([
        Page::make('add-receipt')
            ->schema([$form]),
    ])
    ->register();
```

The example assumes every member may add a receipt. `scopeUsing` must authorize **every operation**. For a tenant or record, recheck the user's permission to edit it, include its verified ID in the scope and authorize any database changes separately. Neither the page query nor form state proves access. See [authorizing uploads for a record](08-uploads.md#authorizing-an-upload-and-saving-a-receipt).

The page handles uploads without a separate route. Hiding the field or an ancestor blocks all upload operations. Disabling either blocks writes but permits authorized metadata lookups for visible fields. You can reuse a policy on multiple fields without sharing temporary references or S3 tickets between them.

The upload accepts JPEG and PNG by default, from one byte through `maxBytes`. Set `acceptedMimeTypes`, `minBytes` and [direct uploads to private S3](08-uploads.md#uploading-directly-to-s3) on the upload, not the field. Only direct S3 uploads support [multipart transfers](08-uploads.md#uploading-in-chunks). Filament checks the actual bytes, not the filename or browser's claimed type. Type detection does not establish that content is safe. Configure [storage and cleanup](08-uploads.md#choosing-disks-and-cleaning-up) before accepting files.

## Keeping or processing a file

By default, a single field submits a reference string or `null`. Filament checks the reference, current access and contents again before calling your handler, including for submitted protected values. An unavailable file produces a field error. `validated(false)` cannot bypass these checks on submitted references.

Use `storeFiles()` as above to receive permanent paths instead. It copies each new file using the policy's [storage and naming settings](08-uploads.md#naming-permanent-copies). An existing ID becomes the trusted path returned by `resolveExistingUsing()` without a copy. Never fill a field with those paths. For [Eloquent persistence](07-persistence.md), map stored paths back to authorized IDs on fill.

Alternatively, use `storeFileUsing()` to process each new temporary `$reference` and return a durable, nonblank string ID. Existing authorized IDs pass through unchanged. Don't return a `tmp:` reference or `stage:` ticket. See [saving ordered IDs](#saving-order-and-removing-files).

These settings replace one another. `storeFiles(false)` or `storeFileUsing(null)` restores the default. Both preserve `null`, list order and [display names](#accepting-multiple-files-and-keeping-display-names). Only the submitted copy changes, not the browser draft.

Storage runs after all fields validate, before field transforms and the form handler or persistence. It never runs for omitted fields, live updates, a form without a submit handler or persistence, or an action's `validateParentForm()`. Parent validation still runs ordinary field `submitUsing()` transforms with references, so keep those transforms free of side effects.

### Processing references manually

Leave both storage settings off to make your own decision in the form's `submitUsing()` callback. Request `Context $context` from `Filament\Context` and use the field's absolute component key, not its state path. For the example above, set `$reference = $data['receipt']` and choose one operation:

- `$context->upload('claim.receipt')->store($reference)` copies the checked bytes to a permanent path and leaves the temporary file available until expiry.
- `$context->upload('claim.receipt')->move($reference)` makes the same copy, then deletes the authorized temporary source. The temporary reference stops working. Moving is not atomic: if deletion fails, the permanent copy may already exist.
- `$context->upload('claim.receipt')->temporaryFile($reference)` [hands off a temporary file](08-uploads.md#processing-temporary-files-instead) for your own processing without making a permanent copy.

Both `store()` and `move()` return the server-side path. For an authorized existing reference, they return its path without copying or deleting anything. The temporary handoff rejects existing references. Don't save temporary references as permanent model attributes.

Repeating a copy can create another file. Database rollback cannot undo a file operation. Plan for failures partway through a batch, and clean up expired uploads, abandoned copies and replaced files. Removing a file from the field does not delete it from storage.

### Saving files inside a repeater

Temporary references belong to the item that uploaded them. The browser disables Duplicate for that item and its enclosing items until you remove or save those files. Filament rejects a temporary reference submitted under a different item key.

The form's submit handler receives an ordered list without browser item keys. Don't reconstruct component keys from list positions. Instead, use `storeFiles()` on the file field to store each receipt through the upload bound to its current item. For example, pass the receipt policy above to this [repeater](04-repeater.md) in your form schema:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Upload;

function expenseLines(Upload $receipts): Repeater
{
    return Repeater::make('lines')
        ->schema([
            FileUpload::make('receipt')
                ->upload($receipts)
                ->storeFiles(),
        ]);
}
```

After all fields validate, Filament transforms each submitted receipt **before** converting the repeater to a list and running the form handler or persistence. Each `receipt` in `$data['lines']` is now a permanent path or `null`. When filling the form again, supply authorized file IDs, not these paths.

Authorize the operation in the policy, not only in the later form handler. If another transform, the handler or a database write fails, the copied file remains. Arrange cleanup of orphaned copies as well as expired temporary files.

## Mapping file extensions to MIME types

Use `mimeTypeMap()` to give the browser an extension hint when it doesn't recognize a file type. For example, let the receipt picker recognize `.jfif` files as JPEGs:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Upload;

function receiptPicker(Upload $receipts): FileUpload
{
    return FileUpload::make('receipt')
        ->upload($receipts)
        ->mimeTypeMap(['jfif' => 'image/jpeg']);
}
```

Use string keys containing only lowercase ASCII letters and digits, without the dot. PHP converts integer-like keys to integers, which aren't supported. Each MIME type must already be accepted by the selected upload. Pass a fixed array; each call replaces the whole map and `[]` clears it. These hints don't change server-side content checks or storage names.

## Accepting multiple files and keeping display names

`multiple()` submits an ordered list of distinct references, empty by default. When no value is loaded and you haven't set a default, the field's `fillUsing()` callback receives `[]` as [`$state`](01-overview.md#field-callbacks). A loaded `null` or an explicit `default(null)` still passes `null` to the callback.

`withFileNames()` replaces **each** reference, including on a single field, with an array containing exactly `reference` and `name`. `storeFiles()` puts the permanent path in `reference`; `storeFileUsing()` puts the durable ID there. To keep names separately, add a `display_name` column and use this form with the panel above:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

function receiptBatch(Upload $receipts): Form
{
    return Form::make('batch')
        ->schema([
            FileUpload::make('attachments')
                ->upload($receipts)
                ->storeFiles()
                ->multiple()
                ->withFileNames()
                ->minFiles(1)
                ->maxFiles(5)
                ->maxParallelUploads(2)
                ->reorderable()
                ->layout('grid'),
        ])
        ->submitUsing(static function (Request $request, array $data): void {
            foreach ($data['attachments'] as $attachment) {
                DB::table('receipts')->insert([
                    'user_id' => $request->user()->getAuthIdentifier(),
                    'path' => $attachment['reference'],
                    'display_name' => $attachment['name'],
                ]);
            }
        });
}
```

Names are untrusted display text, not verified original filenames. They must be nonblank, at most 255 UTF-8 bytes and contain no slash, backslash or ASCII control character. Escape them when displaying them. Never use them as storage keys or to decide the content type.

`minFiles()` defaults to zero. `maxFiles()` defaults to one for a single file and 30 for multiple files. The minimum must be between zero and the positive maximum. A single field must keep a maximum of one. `required()` also rejects an empty selection. Use `validationMessages()` with `file`, `min_files`, `max_files` or `dimensions` to customize the corresponding field error.

The browser's `maxParallelUploads()` defaults to two and must be positive. Check your [server rate limits](08-uploads.md#limiting-requests-per-minute) before raising the file count. Fields using the same upload share those limits.

## Changing upload rules with form state

Build the field and its policy together in a section's `schema()` callback. For example, pass the same authorization callback you use for `scopeUsing` to `attachmentFields()` and use the returned fields in your form:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\FileUploadImage;
use Filament\Forms\Get;
use Filament\Schemas\Components\Section;
use Filament\Upload;

function attachmentFields(Closure $scopeUsing): array
{
    return [
        Select::make('kind')
            ->options(['documents' => 'Documents', 'portrait' => 'Portrait'])
            ->default('documents')
            ->required()
            ->live(),
        Section::make('Attachments')
            ->schema(static function (Get $get) use ($scopeUsing): array {
                $portrait = $get('kind') === 'portrait';

                return [
                    FileUpload::make('files')
                        ->upload(Upload::make(
                            'attachments',
                            maxBytes: $portrait ? 512 * 1024 : 2 * 1024 * 1024,
                            scopeUsing: $scopeUsing,
                            acceptedMimeTypes: $portrait ? ['image/png'] : ['image/png', 'application/pdf'],
                        ))
                        ->multiple()
                        ->maxFiles($portrait ? 1 : 3)
                        ->image($portrait ? FileUploadImage::make(aspectRatio: 1) : null),
                ];
            }),
    ];
}
```

`live()` refreshes the picker when the selection changes. Keeping `multiple()` in both branches preserves the list shape. Filament checks type and bytes on upload, then rechecks them alongside the current count and image requirements on submission. Previously selected files may no longer qualify. Never use the selected branch as proof of permission.

## Showing existing files and links

Fill the field with authorized application IDs in the same shape it submits. For example, a named multiple field can hold `[['reference' => 'receipt-42', 'name' => 'Taxi.png']]`. Configure [existing-file resolution](08-uploads.md#resolving-existing-files-and-links) with `resolveExistingUsing()` on the upload. Check the current owner and record before returning a path. Without a resolver, existing references are denied.

By default the browser requests metadata for each existing file when the field loads. Use `fetchFileInformation(false)` to skip these requests if you don't need file sizes, previews or links for saved files. Keep display names with `withFileNames()`. This fixed setting doesn't disable temporary upload metadata, metadata requests to the page or server checks on submission.

```php
use Filament\Forms\Components\FileUpload;
use Filament\Upload;

function linkedReceipt(Upload $receipts): FileUpload
{
    return FileUpload::make('receipt')
        ->upload($receipts)
        ->openable()
        ->downloadable()
        ->placeholder('Choose a receipt')
        ->uploadingMessage('Sending receipt…')
        ->uploadFailedMessage('Could not upload this receipt.');
}
```

`openable()` uses the link from `openUrlUsing()`, falling back to `previewUrlUsing()` if no open URL is available. `downloadable()` uses `downloadUrlUsing()`. Neither action is enabled by default. Supply trusted URLs and protect the routes that serve them. The links are unavailable without URLs.

By default, `FileUpload` shows one row per file with a small image preview. Use `previewable(false)` for text-only rows or `layout('grid')` for large previews. Hiding previews doesn't revoke access to a URL.

Set `thumbnailUrlUsing()` on the [upload policy](08-uploads.md#resolving-existing-files-and-links) to supply a smaller image or a raster thumbnail you generate for a document, such as a PNG of a PDF's first page. Without a thumbnail, the field displays the full-size image or a document icon. It uses native players for audio and video. Editing uses the full-size preview, never the thumbnail or open URL.

The field offers Open for [supported media](../../../ui/docs/07-uploads.md#providing-previews-and-links), PDFs and plain text. It doesn't embed documents or open raw SVG or HTML. Serve untrusted files from a separate origin without application cookies and force downloads with `Content-Disposition: attachment`.

`layout('avatar')` requires a maximum of one file, including when you use `multiple()`. The layout alone doesn't enable image processing. `appendFiles(false)` puts new files first. `reorderable()` enables reordering. `removable(false)` hides removal controls and `pasteable(false)` disables pasting. These are browser controls, not authorization or checks on the submitted order or membership.

`placeholder()` sets the picker prompt. `uploadingMessage()` appears during transfer and `uploadFailedMessage()` on transfer failure, not during form validation.

<DynamicSetting language="php" methods="appendFiles() reorderable() removable() pasteable() previewable() openable() downloadable() placeholder() uploadingMessage() uploadFailedMessage()" expressions="browser" />

## Saving order and removing files

Use one form `submitUsing()` callback to save the ordered IDs and compare them with the user's previous membership. Don't delete files when a selection changes or during validation. This example assumes each signed-in member owns one gallery and can edit all its photos. The `photos` table has a UUID `id`, `user_id`, `path` and nullable `position`. A `null` position means the photo isn't attached. Pass a member-scoped upload policy and a callback that queues cleanup for a member and a list of photo IDs:

```php
use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function editGallery(Upload $photos, Closure $queueCleanup): Form
{
    $owned = static fn (Request $request) => DB::table('photos')
        ->useWritePdo()
        ->where('user_id', $request->user()->getAuthIdentifier());

    $photos->resolveExistingUsing(static fn (Request $request, string $reference): ?string =>
        Str::isUuid($reference) && strtolower($reference) === $reference
            ? $owned($request)->whereNotNull('position')->where('id', $reference)->value('path')
            : null
    );

    return Form::make('gallery')
        ->fillUsing(static fn (Request $request): array => [
            'photos' => $owned($request)->whereNotNull('position')->orderBy('position')->pluck('id')->all(),
        ])
        ->schema([
            FileUpload::make('photos')
                ->upload($photos)
                ->multiple()
                ->reorderable()
                ->storeFileUsing(static function (Context $context, string $reference): string {
                    $id = (string) Str::uuid();
                    DB::table('photos')->insert([
                        'id' => $id,
                        'user_id' => $context->request->user()->getAuthIdentifier(),
                        'path' => $context->upload()->store($reference),
                    ]);

                    return $id;
                }),
        ])
        ->submitUsing(static function (Request $request, array $data) use ($owned, $queueCleanup): void {
            DB::transaction(static function () use ($request, $data, $owned, $queueCleanup): void {
                $member = $request->user()->getAuthIdentifier();
                DB::table('users')->where('id', $member)->lockForUpdate()->firstOrFail();
                $previous = $owned($request)->whereNotNull('position')->pluck('id')->all();
                $ordered = $data['photos'];
                $removed = array_values(array_diff($previous, $ordered));

                abort_unless($owned($request)->whereIn('id', $ordered)->count() === count($ordered), 403);

                foreach ($ordered as $position => $id) {
                    $owned($request)->where('id', $id)->update(['position' => $position]);
                }

                if ($removed !== []) {
                    $owned($request)->whereIn('id', $removed)->update(['position' => null]);
                    DB::afterCommit(static fn () => $queueCleanup($member, $removed));
                }
            });
        });
}
```

Use the same locking convention in every writer and cleanup worker. Before deleting anything, recheck ownership and that the file is still detached and unused elsewhere. Look up paths from trusted records, not the request. This example replaces the whole gallery; add a version check if concurrent edits must not overwrite each other. Clean up abandoned copies and unattached records separately: `storeFileUsing()` runs before the transaction and a later failure won't undo it.

## Cropping and resizing images

Use `image()` or `avatar()` with an upload limited to JPEG, PNG and WebP, or a subset of those formats. JPEG and PNG are the defaults. To also accept WebP, pass `acceptedMimeTypes: ['image/jpeg', 'image/png', 'image/webp']` to `Upload::make()`.

The browser needs WebP canvas export support to transform WebP files. Processing an animated image flattens it to a single frame. To preserve the original bytes, [validate without processing](#validating-image-dimensions).

By default the browser follows EXIF orientation when processing an image. Pass `orientFromExif: false` to `FileUploadImage::make()` to ignore that orientation before cropping, editing or resizing. This doesn't change server dimension checks or strip metadata when `validateOnly: true` preserves the original bytes.

For a single portrait, `avatar()` sets the avatar layout, a maximum of one file, a square crop and a 500 × 500 pixel `cover` resize without upscaling:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Upload;

function portrait(Upload $portraits): FileUpload
{
    return FileUpload::make('portrait')
        ->upload($portraits)
        ->avatar();
}
```

The shortcut doesn't choose an upload or enable editing. Call `image()` afterwards to replace all image settings. For example, enable the editor with a circular mask and use a smaller size:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\FileUploadImage;
use Filament\Upload;

function editablePortrait(Upload $portraits): FileUpload
{
    return FileUpload::make('portrait')
        ->upload($portraits)
        ->avatar()
        ->image(FileUploadImage::make(
            editor: true,
            circle: true,
            aspectRatio: 1,
            resizeWidth: 256,
            resizeHeight: 256,
            fillColor: '#ffffff',
        ));
}
```

`image(null)` turns off image processing. `FileUploadImage::make()` leaves the crop free and resizing off. Set `aspectRatio` to a positive width divided by height. `circle: true` requires `aspectRatio: 1`. Set `editor: true` to enable editing; `viewportWidth` and `viewportHeight` default to 600 and 400 pixels. `fillColor` sets a background behind transparent areas.

Use `aspectRatioOptions` to offer extra crops in the editor. For example, allow square, 4:3 and 16:9 images:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\FileUploadImage;
use Filament\Upload;

function gallery(Upload $photos): FileUpload
{
    return FileUpload::make('gallery')
        ->upload($photos)
        ->multiple()
        ->image(FileUploadImage::make(
            editor: true,
            aspectRatio: 1,
            aspectRatioOptions: [4 / 3, 16 / 9],
        ));
}
```

Options default to an empty list. Each must be a positive finite number. To offer crop presets, enable the editor and leave `circle` off. With `aspectRatio` set, submission accepts that ratio or any option. Leave `aspectRatio` at `null` to allow a free crop alongside the presets in the editor.

Set `resizeWidth` or `resizeHeight` in pixels. With both dimensions, `resizeMode: 'contain'` fits inside the box, `'cover'` scales to cover it and `'force'` scales each axis independently. Upscaling is off unless you set `upscale: true`. Avoid forcing a size that conflicts with your aspect ratio.

### Validating image dimensions

The browser normally processes images before transfer. Set `validateOnly: true` to upload the original bytes instead. For example, accept square or 4:3 photos without cropping them:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\FileUploadImage;
use Filament\Upload;

function originalPhoto(Upload $photos): FileUpload
{
    return FileUpload::make('photo')
        ->upload($photos)
        ->image(FileUploadImage::make(
            validateOnly: true,
            aspectRatio: 1,
            aspectRatioOptions: [4 / 3],
            minWidth: 800,
            minHeight: 600,
            maxWidth: 4096,
            maxHeight: 4096,
        ));
}
```

Unmodified files retain EXIF metadata, which can include location data. With `validateOnly`, you can use `aspectRatioOptions` only if you set `aspectRatio`. You can't enable `editor`, `cropOnly`, `circle` or `importSvg`, or set `resizeWidth`, `resizeHeight` or `fillColor`.

In either mode, `minWidth`, `maxWidth`, `minHeight` and `maxHeight` are optional, inclusive, server-only pixel limits. Use positive integers and keep each minimum at or below its maximum. They apply to the submitted file, **after** any browser transforms.

On submission, Filament uses PHP's `getimagesize()` to check the headers of both new and existing files. It checks for positive dimensions, your limits and any required ratio, allowing pixel rounding for the ratio. Dimensions use the stored pixel orientation, not rotation from EXIF. Filament doesn't verify a mask, enforce resize settings or fully decode the file. Use [an upload acceptance check](08-uploads.md#understanding-request-and-validation-limits) to enforce limits before temporary storage and on each read. Apply stricter decoding or scanning as needed.

### Prompting for a crop only when needed

Set `cropOnly: true` with a fixed `aspectRatio` and leave `editor` off. For example, prompt for a crop only when a new cover image doesn't match 16:9:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\FileUploadImage;
use Filament\Upload;

function coverImage(Upload $photos): FileUpload
{
    return FileUpload::make('cover')
        ->upload($photos)
        ->image(FileUploadImage::make(aspectRatio: 16 / 9, cropOnly: true));
}
```

The simplified dialog lets users choose which part of the image to keep. Matching images skip the dialog. Users can't reopen it to edit uploaded images. `cropOnly` is off by default.

### Importing local SVG files as PNGs

Set `importSvg: true` to let users import a local SVG into the editor. This option is off by default and requires `editor: true` and an upload policy that accepts `image/png`:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Forms\FileUploadImage;
use Filament\Upload;

function logo(Upload $photos): FileUpload
{
    return FileUpload::make('logo')
        ->upload($photos)
        ->image(FileUploadImage::make(editor: true, importSvg: true));
}
```

When the user selects **Apply**, the browser converts the SVG to a PNG and uploads only the PNG. The SVG stays on the user's device. Don't add `image/svg+xml` to `acceptedMimeTypes`: the server still accepts only the configured JPEG, PNG or WebP types for this field.
