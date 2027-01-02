---
title: Upload policies
---

## Introduction

Without a policy, only signed-in users can upload to a [file upload field](file-upload). An upload policy changes how every file a component receives is authorized, and holds settings that several fields can share:

```php
use Filament\Forms\Components\FileUpload;
use Filament\Upload;

FileUpload::make('receipt')
    ->upload(Upload::make('receipts'));
```

Each upload returns a reference, and Filament checks the reference, the user's access and the file's contents again when the form is submitted. Transfers inside modals and slide-overs aren't supported.

Settings that a `FileUpload` sets itself, such as `disk()` or `maxSize()`, replace its policy's for that field. You can reuse one policy on several fields without sharing temporary references between them.

## Authorizing uploads

Use `scopeUsing()` to authorize each operation and return a stable string that identifies who may access the files, or `null` to deny it. Include the user and any tenant or record:

```php
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

Upload::make('receipts')
    ->scopeUsing(function (Request $request): ?string {
        $user = $request->user()?->getAuthIdentifier();
        $expense = $request->query('expense');

        $allowed = $user !== null && is_string($expense) && DB::table('expenses')
            ->where('id', $expense)
            ->where('user_id', $user)
            ->whereNull('approved_at')
            ->exists();

        return $allowed ? "user:{$user}:expense:{$expense}" : null;
    });
```

By default, the scope is `user:` followed by the signed-in user's ID, and guests are denied. Filament checks the scope for every upload, lookup and store. Never trust query parameters or form state as proof of access.

On [tenant pages](../panels/tenancy), temporary files and upload tickets also require the same signed-in user and verified tenant, even with a custom scope.

A disabled component blocks uploads but still shows its existing files. Inside a repeater, callbacks can request `$context->getItemKey()` and `$context->getItemIndex()` for the nearest item, but neither proves ownership.

## Enabling uploads on a custom field

To let a [custom field](custom-fields) receive files, pass a policy to its `upload()` method. Configure accepted types, sizes and storage on the policy:

```php
namespace App\Filament\Forms;

use Filament\Forms\Components\Field;

class Receipt extends Field
{
    public function getType(): string
    {
        return 'receipt';
    }
}
```

```php
use App\Filament\Forms\Receipt;
use Filament\Upload;

Receipt::make('receipt')
    ->upload(
        Upload::make('receipts')
            ->acceptedFileTypes(['application/pdf'])
            ->maxSize(2048)
            ->directory('receipts'),
    );
```

The [React upload hook](../../../ui/docs/07-uploads.md) sends files using the component's absolute key. Store them in your form's submit handler with `$context->upload('expense.receipt')->store($reference)`, using the absolute component key, not the state path.

## Resolving existing files

Stored paths the form fills are shown without a policy. Use `resolveExistingUsing()` to authorize other values, such as the IDs returned by `saveUploadedFileUsing()`, by returning their stored path after checking that the current user may access them. Return `null` to deny a value:

```php
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

Upload::make('receipts')
    ->resolveExistingUsing(fn (Request $request, string $reference): ?string => DB::table('receipts')
        ->where('path', $reference)
        ->where('user_id', $request->user()?->getAuthIdentifier())
        ->value('path'));
```

Existing values are submitted unchanged. The callback can also request `$scope`. Reserve references starting with `tmp:` and `stage:` for Filament.

The returned path may use any file name your disk allows, but it can't leave the disk's root or point into Filament's temporary upload directory. If existing files are stored on different disks, a `disk()` callback can request the `$reference` it's reading. Declare it as `?string $reference = null`, since the callback receives none when storing a new file.

## Providing preview and thumbnail URLs

Use `previewUrlUsing()` to supply the full-size URL that previews and the image editor load, and `thumbnailUrlUsing()` to supply a smaller image for display. The callbacks can request `$reference`, `$disk`, `$file`, `$size` and `$mimeType`:

```php
use Filament\Upload;
use Illuminate\Support\Facades\URL;

Upload::make('photos')
    ->previewUrlUsing(fn (string $file): string => URL::temporarySignedRoute('photos.show', now()->addMinutes(5), ['path' => $file]));
```

Return `null` to omit the URL, and the file shows an icon instead. Serve untrusted files from a separate origin, or force downloads.

## Processing temporary files

To process a file without storing it, use `$context->upload('import.file')->contents($reference)` in your submit handler. It returns the bytes Filament checked:

```php
use Filament\Context;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Form;

Form::make('import')
    ->schema([
        FileUpload::make('file')
            ->required()
            ->acceptedFileTypes(['text/plain'])
            ->storeFiles(false),
    ])
    ->submitUsing(function (Context $context, array $data): void {
        $rows = array_map(str_getcsv(...), explode("\n", $context->upload('import.file')->contents($data['file'])));

        // ...
    });
```

For large files, `temporaryFile($reference)` returns the temporary file's `disk`, `path`, `size` and `mimeType` instead, and rejects existing IDs. `store($reference)` and `move($reference)` copy a temporary file to permanent storage, and `move()` also deletes the temporary file.

## Configuring temporary storage

Temporary files are private, stored under `filament-uploads/` on the `local` disk, and expire after one hour. Use `temporaryDisk()` and `expiresAfter()` to change them:

```php
use Filament\Upload;

Upload::make('receipts')
    ->temporaryDisk('s3')
    ->expiresAfter(7200);
```

The temporary disk must be private, outside your web server's document root and shared by every server. For a `read-through` disk, set `'copy' => false`.

### Cleaning up files

Schedule cleanup of `filament-uploads/` by age, allowing for the longest lifetime and in-flight requests. Your application is responsible for removing unused stored files, including any copies left behind if a request is interrupted or cleanup fails.

### Configuring S3 lifecycle rules

On S3, add two lifecycle rules limited to the `filament-uploads/` prefix: expire objects after two days, including noncurrent versions, and delete incomplete multipart uploads after one day. Keep permanent files outside this prefix.

## Uploading directly to S3

To let the browser upload directly to a private S3 disk, use `temporaryDisk()` with an S3 disk and `direct()`:

```php
use Filament\Upload;

Upload::make('documents')
    ->temporaryDisk('s3')
    ->direct();
```

Install `league/flysystem-aws-s3-v3`, block public access to the bucket and configure CORS for your application's origin and `PUT`. If the bucket enforces object ownership, set `'options' => ['ACL' => 'bucket-owner-full-control']` on the disk. Filament still reads each file to check it.

## Uploading in chunks

Use `chunkSize()` with direct S3 uploads to send larger files in parts. It's in kilobytes, from 5120 to 5242880, below `maxSize()` and with at most 1,000 parts:

```php
use Filament\Upload;

Upload::make('documents')
    ->temporaryDisk('s3')
    ->direct()
    ->maxSize(100 * 1024)
    ->chunkSize(5 * 1024);
```

Grant your application `s3:ListMultipartUploadParts` and `s3:AbortMultipartUpload`. Direct uploads above 5 GB require chunks.

## Checking file contents

Use `acceptUsing()` to add a check after the size and type are detected. It runs before issuing a reference and again on each read. It can request `$contents` and `$mimeType`, and returns `true` to accept the file:

```php
use Filament\Upload;

Upload::make('photos')
    ->acceptUsing(function (string $contents): bool {
        $dimensions = @getimagesizefromstring($contents);

        return $dimensions !== false && max($dimensions[0], $dimensions[1]) <= 4096;
    });
```

Requesting `$contents` loads the whole file into memory. Type detection doesn't establish that a file is safe, so scan files before publishing them.

## Limiting requests per minute

Each user can make 60 uploads and 60 metadata lookups per minute for each policy by default. Use `rateLimit()` and `metadataRateLimit()` to change them:

```php
use Filament\Upload;

Upload::make('receipts')
    ->rateLimit(10)
    ->metadataRateLimit(30);
```

Excess requests return `429`. Configure a shared cache across servers.

## Understanding request and validation limits

Uploads are `POST` requests to the page's URL with an `X-Filament-Upload` header. Configure PHP's `upload_max_filesize` and `post_max_size`, and any proxy limits, above `maxSize()`.

Denied scopes return `403`, and hidden components and unavailable references return `404`. Requests declaring more than `maxSize()` return `413`, and invalid files, including files outside the size limits, return `422`.
