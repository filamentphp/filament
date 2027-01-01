---
title: Image column
---

## Introduction

Tables can render images, based on the path in the state of the column:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar');
```

In this case, the `avatar` state could contain `users/avatars/4281246003439.jpg`, which is relative to the root directory of the storage disk. Alternatively, the state could contain an absolute `http` or `https` URL, or a `data:image/` URL.

A list of paths, such as `colleagues.avatar` on a has-many relationship, displays one image for each path. Images load as they scroll into view, so a long table only downloads the images it shows.

Each image's callbacks get its path as `$state`, the cell's other callbacks get the list of paths, and every callback can inject the `$record`.

Use `ImageColumn::fromAttribute(MemberAttribute::Avatar)` to build a column from a [record attribute](../resources/attributes#building-components-from-attributes).

## Setting the alt text

You should set descriptive alt text on your images so that screen reader users understand what each image shows. Use the `alt()` method:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar')
    ->alt('User avatar');
```

Without alt text, an image is named by its [tooltip](#adding-a-tooltip). An image without either is decorative, so assistive technology skips it. When the cell [opens a URL or runs an action](overview#making-cells-clickable), its images' alt text names it, or the column's label when no image has alt text or a tooltip, so always set meaningful alt text on those images.

<DynamicSetting language="php" methods="alt()" expressions="none" />

The callback's `$state` is the path of the current image, which is useful when the column displays several images. It's `null` for the [default image](#adding-a-default-image-url) of a cell without any images.

## Managing the image disk

By default, images are read from your application's default filesystem disk. You may pass a custom disk name to the `disk()` method:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('header_image')
    ->disk('s3');
```

<DynamicSetting language="php" methods="disk()" expressions="none" />

## Private images

Images are private unless the [disk](#managing-the-image-disk) is named `public`. Filament shows a private image through a temporary URL that expires at the end of the hour, at least 30 minutes after the page loads. If your images are publicly accessible, use `visibility('public')` to show permanent URLs instead. This doesn't change the disk or make private files public:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('header_image')
    ->visibility('public');
```

<DynamicSetting language="php" methods="visibility()" expressions="none" />

Filament signs every image the column reads from a record or a `state()` callback. [Restrict the table's records](../resources/overview#restricting-records) and [attribute access](../resources/attributes#restricting-access-to-an-attribute) to what the current user may view, because anyone with a temporary URL can open the file until it expires.

Each storage driver supports private images differently:

| Driver | Private images |
| --- | --- |
| `s3` | Temporary URLs |
| `local` | Temporary URLs, if the disk's configuration in `config/filesystems.php` sets `'serve' => true` |
| Others, such as `ftp` and `sftp` | Not supported |

When a disk can't create a temporary URL, the column shows its [default image](#adding-a-default-image-url) or [placeholder](#displaying-a-placeholder) instead of a permanent URL.

## Customizing the size

You may customize the image size by passing a `imageWidth()` and `imageHeight()`, or both with `imageSize()`. An integer is a number of pixels, and a string is any CSS length:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('header_image')
    ->imageWidth(200);

ImageColumn::make('header_image')
    ->imageHeight('3rem');

ImageColumn::make('avatar')
    ->imageSize(40);
```

<DynamicSetting language="php" methods="imageWidth() imageHeight() imageSize()" expressions="server" />

Images are `2.5rem` high by default, or `2rem` when [stacked](#stacking-images).

### Square images

You may display the image using a 1:1 aspect ratio:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar')
    ->imageHeight(40)
    ->square();
```

<DynamicSetting language="php" methods="square()" expressions="server" />

## Circular images

You may make the image fully rounded, which is useful for rendering avatars:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar')
    ->imageHeight(40)
    ->circular();
```

<DynamicSetting language="php" methods="circular()" expressions="server" />

## Adding a default image URL

You can display a placeholder image if one doesn't exist yet, by passing a URL to the `defaultImageUrl()` method:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar')
    ->defaultImageUrl(url('images/default-avatar.svg'));
```

The default image replaces an empty state, and each image whose file is missing or can't be signed. Without a default image, a missing image is left out, and a cell without any images shows the column's [placeholder](#displaying-a-placeholder).

<DynamicSetting language="php" methods="defaultImageUrl()" expressions="none" />

## Displaying a placeholder

Use `placeholder()` to display muted text in a cell without any images, and `emptyTooltip()` to explain the placeholder on hover and keyboard focus:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar')
    ->placeholder('No photo')
    ->emptyTooltip('Upload a photo on the profile page');
```

<DynamicSetting language="php" methods="placeholder() emptyTooltip()" expressions="server" />

## Adding a tooltip

You may show a tooltip when the user hovers over or focuses an image, using `tooltip()`:

```php
use Filament\Resources\Record;
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('avatar')
    ->tooltip(static fn (Record $record): string => $record->attributes['name']);
```

<DynamicSetting language="php" methods="tooltip()" expressions="server" />

## Stacking images

You may display multiple images as a stack of overlapping images by using `stacked()`:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('colleagues.avatar')
    ->imageHeight(40)
    ->circular()
    ->stacked();
```

<DynamicSetting language="php" methods="stacked()" expressions="server" />

Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls how far stacked images overlap and the width of the ring around each one.

## Setting a limit

You may limit the maximum number of images you want to display by passing `limit()`. Without an argument, it displays three:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('colleagues.avatar')
    ->imageHeight(40)
    ->circular()
    ->stacked()
    ->limit(3);
```

<DynamicSetting language="php" methods="limit()" expressions="none" />

Filament doesn't create URLs for images the limit hides.

### Showing the remaining images count

When you set a limit, you may also display the count of remaining images by passing `limitedRemainingText()`:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('colleagues.avatar')
    ->imageHeight(40)
    ->circular()
    ->stacked()
    ->limit(3)
    ->limitedRemainingText();
```

<DynamicSetting language="php" methods="limitedRemainingText()" expressions="none" />

Screen readers announce the count, such as “2 more images”. Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls its text size.

#### Adding a tooltip to the remaining images count

You can add a tooltip to the `+N` count using `limitedRemainingTextTooltip()`. This is separate from `tooltip()`, which applies to each visible image:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('colleagues.avatar')
    ->circular()
    ->stacked()
    ->limit(3)
    ->limitedRemainingText()
    ->limitedRemainingTextTooltip('More colleagues');
```

<DynamicSetting language="php" methods="limitedRemainingTextTooltip()" expressions="none" />

The callback's `$state` contains every image, including those hidden by the limit.

## Wrapping multiple images

Images stay on one line by default. Use `wrap()` to let them wrap onto a new line when they don't fit:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('colleagues.avatar')
    ->circular()
    ->stacked()
    ->wrap();
```

<DynamicSetting language="php" methods="wrap()" expressions="server" />

## Preventing file existence checks

Before showing a stored image, Filament checks that the file exists, so a missing file shows the [default image](#adding-a-default-image-url) instead of a broken one. With remote storage and many rows, this can be slow. You can use `checkFileExistence(false)` to skip the check:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('attachment')
    ->checkFileExistence(false);
```

<DynamicSetting language="php" methods="checkFileExistence()" expressions="none" />

## Adding extra HTML attributes to the image

You can pass extra HTML attributes to the `<img>` element via the `extraImgAttributes()` method. The attributes should be represented by an array, where the key is the attribute name and the value is the attribute value:

```php
use Filament\Tables\Columns\ImageColumn;

ImageColumn::make('logo')
    ->extraImgAttributes([
        'loading' => 'eager',
    ]);
```

Event handlers and the attributes the column sets itself, such as `src`, `alt` and `width`, are ignored. Pass `merge: true` to add to the attributes from earlier calls.

<DynamicSetting language="php" methods="extraImgAttributes()" expressions="none" />
