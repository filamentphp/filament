---
title: Image entry
---

## Introduction

An image entry displays images, based on the path in the state of the entry:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('header_image');
```

In this case, the `header_image` state could contain `posts/header-images/4281246003439.jpg`, which is relative to the root directory of the storage disk. Alternatively, the state could contain an absolute `http` or `https` URL, or a `data:image/` URL.

A list of paths, such as `colleagues.avatar` on a has-many relationship, displays one image for each path. The server works out each image's URL, so an entry that [previews form state](overview#previewing-the-forms-state) or uses an expression only shows a new image, tooltip or link after a [live field](overview#updating-an-entry-from-a-live-field) sends the form.

Use `ImageEntry::fromAttribute(PostAttribute::HeaderImage)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Setting the alt text

You should set descriptive alt text on your images so that screen reader users understand what each image shows. Use the `alt()` method:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('header_image')
    ->alt('Article header image');
```

Without alt text, an image is named by its [tooltip](overview#presenting-the-value). An image without either is decorative, so assistive technology skips it, unless it links to a URL, when it's named after the entry's label.

<DynamicSetting language="php" methods="alt()" expressions="none" />

The callback's `$state` is the path of the current image, which is useful when the entry displays several images.

## Managing the image disk

By default, images are read from your application's default filesystem disk. You may pass a custom disk name to the `disk()` method:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('header_image')
    ->disk('s3');
```

<DynamicSetting language="php" methods="disk()" expressions="none" />

## Private images

Images are private unless the [disk](#managing-the-image-disk) is named `public`. Filament shows a private image through a temporary URL that expires at the end of the hour, at least 30 minutes after the page loads. If your images are publicly accessible, use `visibility('public')` to show permanent URLs instead. This doesn't change the disk or make private files public:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('header_image')
    ->visibility('public');
```

<DynamicSetting language="php" methods="visibility()" expressions="none" />

Filament only creates a temporary URL for a path it read itself, such as from the record. An entry that [previews form state](overview#previewing-the-forms-state) only signs the path the form was filled with in that field, never a path submitted from the browser. A `state()` or `default()` callback is trusted like the record, so it must not return a path it read from the form with `$context->get()`. Check that the current user may view the record, because anyone with a temporary URL can open the file until it expires. A form in an action's modal can be filled from the browser's input, so an entry that previews its state never shows a private image.

Each storage driver supports private images differently:

| Driver | Private images |
| --- | --- |
| `s3` | Temporary URLs |
| `local` | Temporary URLs, if the disk's configuration in `config/filesystems.php` sets `'serve' => true` |
| Others, such as `ftp` and `sftp` | Not supported |

When a disk can't create a temporary URL, the entry shows its [default image](#adding-a-default-image-url) or [placeholder](overview#setting-defaults-and-placeholders) instead of a permanent URL.

## Customizing the size

You may customize the image size by passing a `imageWidth()` and `imageHeight()`, or both with `imageSize()`. An integer is a number of pixels, and a string is any CSS length:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('header_image')
    ->imageWidth(200);

ImageEntry::make('header_image')
    ->imageHeight('3rem');

ImageEntry::make('author.avatar')
    ->imageSize(40);
```

<DynamicSetting language="php" methods="imageWidth() imageHeight() imageSize()" expressions="browser" />

Images are `8rem` high by default, or `2.5rem` when [stacked](#stacking-images).

### Square images

You may display the image using a 1:1 aspect ratio:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('author.avatar')
    ->imageHeight(40)
    ->square();
```

<DynamicSetting language="php" methods="square()" expressions="browser" />

## Circular images

You may make the image fully rounded, which is useful for rendering avatars:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('author.avatar')
    ->imageHeight(40)
    ->circular();
```

<DynamicSetting language="php" methods="circular()" expressions="browser" />

## Adding a default image URL

You can display a placeholder image if one doesn't exist yet, by passing a URL to the `defaultImageUrl()` method:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('header_image')
    ->defaultImageUrl(url('images/default-header.jpg'));
```

The default image replaces an empty state, and each image whose file is missing or can't be signed. Without a default image, a missing image is left out, and an entry without any images shows its [placeholder](overview#setting-defaults-and-placeholders).

<DynamicSetting language="php" methods="defaultImageUrl()" expressions="none" />

## Stacking images

You may display multiple images as a stack of overlapping images by using `stacked()`:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('colleagues.avatar')
    ->imageHeight(40)
    ->circular()
    ->stacked();
```

<DynamicSetting language="php" methods="stacked()" expressions="browser" />

Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls how far stacked images overlap and the width of the ring around each one.

## Wrapping images

Images wrap onto a new line when they don't fit. Use `wrap(false)` to keep them on one line:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('gallery')
    ->wrap(false);
```

<DynamicSetting language="php" methods="wrap()" expressions="browser" />

## Setting a limit

You may limit the maximum number of images you want to display by passing `limit()`. Without an argument, it displays three:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('colleagues.avatar')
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
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('colleagues.avatar')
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
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('colleagues.avatar')
    ->circular()
    ->stacked()
    ->limit(3)
    ->limitedRemainingText()
    ->limitedRemainingTextTooltip('More colleagues');
```

<DynamicSetting language="php" methods="limitedRemainingTextTooltip()" expressions="none" />

The callback's `$state` contains every image, including those hidden by the limit.

## Preventing file existence checks

Before showing a stored image, Filament checks that the file exists, so a missing file shows the [default image](#adding-a-default-image-url) instead of a broken one. With remote storage and many images, this can be slow. You can use `checkFileExistence(false)` to skip the check:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('attachment')
    ->checkFileExistence(false);
```

<DynamicSetting language="php" methods="checkFileExistence()" expressions="none" />

## Adding extra HTML attributes to the image

You can pass extra HTML attributes to the `<img>` element via the `extraImgAttributes()` method. The attributes should be represented by an array, where the key is the attribute name and the value is the attribute value:

```php
use Filament\Infolists\Components\ImageEntry;

ImageEntry::make('logo')
    ->extraImgAttributes([
        'loading' => 'lazy',
    ]);
```

Event handlers and the attributes the entry sets itself, such as `src`, `alt` and `width`, are ignored. Pass `merge: true` to add to the attributes from earlier calls.

<DynamicSetting language="php" methods="extraImgAttributes()" expressions="none" />
