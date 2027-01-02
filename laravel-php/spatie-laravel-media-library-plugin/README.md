# Filament Spatie Media Library Plugin

## Installation

Install the plugin with Composer:

```bash
composer require filament/laravel-spatie-media-library-plugin
```

If you haven't already done so, publish the migration that creates the media table, then run it:

```bash
php artisan vendor:publish --provider="Spatie\MediaLibrary\MediaLibraryServiceProvider" --tag="medialibrary-migrations"
php artisan migrate
```

You must also [prepare your Eloquent model](https://spatie.be/docs/laravel-medialibrary/basic-usage/preparing-your-model) for attaching media, by implementing Spatie's `HasMedia` interface and adding its `InteractsWithMedia` trait.

> For more information, check out [Spatie's documentation](https://spatie.be/docs/laravel-medialibrary).

## Form component

You may use the field in the same way as the [original file upload](../docs/04-forms/10-file-upload.md) field:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('avatar');
```

The field saves its files as the record's media, in the same transaction as the record, on a form with [model persistence](../docs/04-forms/08-persistence.md) or a resource's create and edit pages. New uploads become media once the record saves, so they also work when creating a record. Removing a file deletes its media only when the record saves and the save commits. If the save fails, the existing media stays and the files of new media are removed.

The media library file upload supports the customization options of the [original file upload component](../docs/04-forms/10-file-upload.md), except `directory()`, `storeFiles()` and `saveUploadedFileUsing()`, since Spatie stores each file.

### Passing a collection

Optionally, you may pass a [`collection()`](https://spatie.be/docs/laravel-medialibrary/working-with-media-collections/simple-media-collections) that allows you to group files into categories:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('avatar')
    ->collection('avatars');
```

The field only shows, keeps and deletes the record's own media in its collection. Without a collection, it uses the `default` collection.

### Configuring the storage disk

By default, files are stored on your application's default filesystem disk, unless you [define a disk for a registered collection](https://spatie.be/docs/laravel-medialibrary/working-with-media-collections/defining-media-collections#content-using-a-specific-disk). You can also set the disk with the `disk()` method:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachment')
    ->disk('s3');
```

The `visibility()` option controls how Filament generates preview URLs. By default, a disk named `public` uses public visibility, and other disks use private visibility. Filament shows private files through temporary URLs, and hides a file when its disk can't generate one.

If you have not explicitly set `disk()`, setting `visibility('private')` also changes a default or registered collection disk named `public` to `local`. Set `disk()` explicitly to keep using a particular disk.

> [!WARNING]
> Setting `visibility('private')` does not set the storage permissions of files uploaded through Media Library. Configure your disk or S3 bucket to prevent public access to private files.

### Reordering files

In addition to the behavior of the normal file upload, Spatie's Media Library also allows users to reorder files.

To enable this behavior, use the `reorderable()` method:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->reorderable();
```

You may now drag and drop files into order. Saving stores the order in Spatie's `order_column`, and new uploads are added in the order they appear in the field.

### Naming media

By default, each media item is named after its stored file name. If the field uses [`withFileNames()`](../docs/04-forms/10-file-upload.md#keeping-display-names), the name comes from the browser's file name, without its extension. You may pass a name to the `mediaName()` method instead:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Support\Str;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->mediaName(fn (): string => Str::random());
```

To control the stored file name, use [`getUploadedFileNameForStorageUsing()`](../docs/04-forms/10-file-upload.md#generating-custom-file-names).

### Adding custom properties

You may pass in [custom properties](https://spatie.be/docs/laravel-medialibrary/advanced-usage/using-custom-properties) when uploading files using the `customProperties()` method:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->customProperties(['zip_filename_prefix' => 'folder/subfolder/']);
```

You may use a function to set the properties for each uploaded file. The callback can request the temporary `$reference`, the detected `$mimeType`, the `$size` in bytes and the `$record`:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->customProperties(fn (string $mimeType, int $size): array => [
        'original_mime_type' => $mimeType,
        'original_size' => $size,
    ]);
```

To set [other attributes of the media model](https://spatie.be/docs/laravel-medialibrary/advanced-usage/using-your-own-model), such as a column you added, pass them to `properties()` in the same way.

### Adding custom headers

You may pass in custom headers when uploading files using the `customHeaders()` method. Filament always adds the file's detected `ContentType`:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->customHeaders(['CacheControl' => 'max-age=86400']);
```

### Generating responsive images

You may [generate responsive images](https://spatie.be/docs/laravel-medialibrary/responsive-images/getting-started-with-responsive-images) when the files are uploaded using the `responsiveImages()` method:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->responsiveImages();
```

### Using conversions

You may also specify a `conversion()` to show in the form's thumbnails, once it's generated:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->conversion('thumb');
```

#### Storing conversions on a separate disk

You can store your conversions and responsive images on a disk other than the one where you save the original file. Pass the name of the disk where you want conversions to be saved to the `conversionsDisk()` method:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->conversionsDisk('s3');
```

### Storing media-specific manipulations

You may pass in [manipulations](https://spatie.be/docs/laravel-medialibrary/advanced-usage/storing-media-specific-manipulations) that are run when files are uploaded using the `manipulations()` method:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;

SpatieMediaLibraryFileUpload::make('attachments')
    ->multiple()
    ->manipulations([
        'thumb' => ['blur' => [20]],
    ]);
```

### Filtering media

You may limit the field to a subset of the media in its collection using the `filterMediaUsing()` method. The callback receives the `$media` collection and returns the media to keep. You can use any [collection method](https://laravel.com/docs/collections#available-methods) to filter it.

For example, you could scope the field to only handle media that has certain custom properties:

```php
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Get;
use Illuminate\Support\Collection;

SpatieMediaLibraryFileUpload::make('images')
    ->multiple()
    ->customProperties(fn (Get $get): array => [
        'gallery_id' => $get('gallery_id'),
    ])
    ->filterMediaUsing(
        fn (Collection $media, Get $get): Collection => $media->where(
            'custom_properties.gallery_id',
            $get('gallery_id'),
        ),
    );
```

The field never shows, keeps or deletes media that the filter removes.

<DynamicSetting language="php" methods="collection() conversion() disk() conversionsDisk() responsiveImages() mediaName() customProperties() properties() customHeaders() manipulations() filterMediaUsing()" expressions="none" />

## Using media library for rich editor file attachments

You can store [rich editor](../docs/04-forms/16-rich-editor.md) images in the media library. Pass a `SpatieMediaLibraryFileAttachmentProvider` to the [shared rich content](../docs/04-forms/16-rich-editor.md#sharing-the-content-settings), and use the media library rich editor to edit it:

```php
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\SpatieMediaLibraryRichEditor;
use Filament\Infolists\Components\TextEntry;

$content = RichContent::make()
    ->upload(SpatieMediaLibraryFileAttachmentProvider::make());

SpatieMediaLibraryRichEditor::make('content')
    ->richContent($content);

TextEntry::make('content')
    ->richContent($content);
```

The editor stores each image's media UUID in the content. It supports the customization options of the [original rich editor](../docs/04-forms/16-rich-editor.md), except a custom `saveUploadedFileAttachmentUsing()` callback, since it stores each image as media.

Images can only be stored once the record exists. New images are stored as media after the record saves, and the record is then saved a second time with the content, in the same transaction, so its `saving`, `updating`, `updated` and `saved` [model events](https://laravel.com/docs/eloquent#events) run again. During the first save, the content still references new images by their temporary upload IDs, so listeners that copy the content elsewhere should run after the transaction commits.

A media collection with the same name as the field (`content` in this example) holds the images. If the field uses `attribute()`, pass the collection to `collection()` so the editor and entry share it. The collection must not contain any other media, since Filament deletes media missing from the content once the save commits. To customize the name of the collection, you can pass it to the `collection()` method of the provider:

```php
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;

SpatieMediaLibraryFileAttachmentProvider::make()
    ->collection('content-file-attachments');
```

Like the field, the provider shows images on a disk named `public` through permanent URLs, and other images through temporary URLs. New images are stored on the provider's `disk()`, then the disk the model registers for the collection, then your default disk. The provider supports the options of an [upload policy](../docs/04-forms/11-upload-policies.md), such as `visibility()`, `acceptedFileTypes()` and `maxSize()`, except `directory()`, `resolveExistingUsing()` and `previewUrlUsing()`, since it only shows the record's own media.

You can specify a [media conversion registered on your model](https://spatie.be/docs/laravel-medialibrary/v11/converting-images/defining-conversions) to use for images in the editor and rendered rich content using the `conversion()` method:

```php
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;

SpatieMediaLibraryFileAttachmentProvider::make()
    ->conversion('rich-editor-attachments');
```

If the conversion has not been generated for an image, for example while it is queued, the original file is used instead.

You can customize the [media name](https://spatie.be/docs/laravel-medialibrary/api/adding-files#content-usingname) using the `mediaName()` method, and pass in [custom properties](https://spatie.be/docs/laravel-medialibrary/advanced-usage/using-custom-properties) using the `customProperties()` method. Both callbacks can request the same parameters as the [field's](#adding-custom-properties):

```php
use Filament\Forms\Components\RichEditor\FileAttachmentProviders\SpatieMediaLibraryFileAttachmentProvider;
use Illuminate\Support\Str;

SpatieMediaLibraryFileAttachmentProvider::make()
    ->mediaName(fn (): string => Str::random())
    ->customProperties(['archived' => false]);
```

To control the stored file name, use the policy's `getUploadedFileNameForStorageUsing()`.

## Table column

To use the media library image column:

```php
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;

SpatieMediaLibraryImageColumn::make('avatar');
```

The column reads the record's `media` relationship. On a resource table, add `media` to the resource's [`relationships()`](../docs/09-tables/01-overview.md#displaying-data-from-relationships):

```php
use App\Models\Product;
use Filament\Resources\Resource;

Resource::make(Product::class)
    ->relationships(['media']);
```

If you set `attributes()` explicitly, also include the media attributes the column reads:

```php
use App\Models\Product;
use Filament\Resources\Attribute;
use Filament\Resources\Resource;
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;

Resource::make(Product::class)
    ->relationships(['media'])
    ->attributes([
        Attribute::make('name'),
        ...array_map(Attribute::make(...), SpatieMediaLibraryImageColumn::MEDIA_ATTRIBUTES),
    ]);
```

The media library image column supports the customization options of the [original image column](../docs/09-tables/11-image-column.md), except `disk()` and `checkFileExistence()`, since each media item has its own disk and files. Private images are shown through temporary URLs, and hidden when their disk can't generate one.

### Passing a collection

Optionally, you may pass a `collection()`:

```php
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;

SpatieMediaLibraryImageColumn::make('avatar')
    ->collection('avatars');
```

The [collection](https://spatie.be/docs/laravel-medialibrary/working-with-media-collections/simple-media-collections) allows you to group files into categories. Without an image, the column shows the collection's [fallback URL](https://spatie.be/docs/laravel-medialibrary/working-with-media-collections/defining-media-collections), unless you set `defaultImageUrl()`.

By default, only media without a collection (using the `default` collection) will be shown. If you want to show media from all collections, you can use the `allCollections()` method:

```php
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;

SpatieMediaLibraryImageColumn::make('avatar')
    ->allCollections();
```

### Using conversions

You may also specify a `conversion()` to show in the table, once it's generated:

```php
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;

SpatieMediaLibraryImageColumn::make('avatar')
    ->conversion('thumb');
```

### Filtering media

You may limit the column to a subset of the media in its collection using the `filterMediaUsing()` method. The callback receives the `$media` collection and returns the media to show:

```php
use Filament\Tables\Columns\SpatieMediaLibraryImageColumn;
use Illuminate\Support\Collection;

SpatieMediaLibraryImageColumn::make('images')
    ->filterMediaUsing(
        fn (Collection $media): Collection => $media->where(
            'custom_properties.gallery_id',
            12345,
        ),
    );
```

<DynamicSetting language="php" methods="collection() conversion() filterMediaUsing()" expressions="none" />

## Infolist entry

To use the media library image entry:

```php
use Filament\Infolists\Components\SpatieMediaLibraryImageEntry;

SpatieMediaLibraryImageEntry::make('avatar');
```

The entry reads the subject's `media` relationship. On a resource's view page, declare the relationship as for the [table column](#table-column). The media library image entry supports the customization options of the [original image entry](../docs/05-infolists/08-image-entry.md), except `disk()` and `checkFileExistence()`.

It accepts the same `collection()`, `allCollections()`, `conversion()` and `filterMediaUsing()` options as the [column](#table-column):

```php
use Filament\Infolists\Components\SpatieMediaLibraryImageEntry;

SpatieMediaLibraryImageEntry::make('images')
    ->collection('product-images')
    ->conversion('thumb');
```
