---
title: Image entry
---

## Introduction

An image entry displays images, based on the path in the state of the entry:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("header_image")
```

In this case, the `header_image` state could contain `posts/header-images/4281246003439.jpg`, which is relative to the root directory of the storage disk. Alternatively, the state could contain an absolute `http` or `https` URL, or a `data:image/` URL.

A JSON list of paths displays one image for each path. The server works out each image's URL, so an entry that [previews form state](overview#previewing-the-forms-state) or uses an expression only shows a new image, tooltip or link after a [live field](overview#updating-an-entry-from-a-live-field) sends the form.

Use `ImageEntry::from_attribute(PostAttribute::HeaderImage)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Setting the alt text

You should set descriptive alt text on your images so that screen reader users understand what each image shows. Use the `alt()` method:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("header_image")
    .alt("Article header image")
```

Without alt text, an image is named by its [tooltip](overview#presenting-the-value). An image without either is decorative, so assistive technology skips it, unless it links to a URL, when it's named after the entry's label.

<DynamicSetting language="rust" methods="alt()" expressions="none" />

The callback's `context.entry_state()` is the path of the current image, which is useful when the entry displays several images.

## Managing the image disk

By default, images are read from the `local` disk. You may pass a custom disk name to the `disk()` method:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("header_image")
    .disk("s3")
```

<DynamicSetting language="rust" methods="disk()" expressions="none" />

## Private images

Images are private unless the [disk](#managing-the-image-disk) is named `public`. Filament shows a private image through a temporary URL that expires at the end of the hour, at least 30 minutes after the page loads. If your images are publicly accessible, use `visibility(Visibility::Public)` to show permanent URLs instead. This doesn't change the disk or make private files public:

```rust
use filament::Visibility;
use filament::infolists::ImageEntry;

ImageEntry::new("header_image")
    .disk("s3")
    .visibility(Visibility::Public)
```

<DynamicSetting language="rust" methods="visibility()" expressions="none" />

Filament only creates a temporary URL for a path it read itself, such as from the subject. An entry that [previews form state](overview#previewing-the-forms-state) only signs the path the form was filled with in that field, never a path submitted from the browser. A `state()` or `default()` callback is trusted like the subject, so it must not return a path it read from the form with `context.get()`. Check that the current user may view the record, because anyone with a temporary URL can open the file until it expires. A form in an action's modal can be filled from the browser's input, so an entry that previews its state never shows a private image.

Each storage driver supports private images differently:

| Driver | Private images |
| --- | --- |
| S3, with Filament's `s3` feature | Temporary URLs |
| Laravel Cloud | Temporary URLs |
| Local, with a `mount()` in `src/config/filesystems.rs` | Temporary URLs, signed with `APP_KEY` |
| Local, without a mount | Not supported |
| Read-through | Those of the disk that holds the file |

When a disk can't create a temporary URL, the entry shows its [default image](#adding-a-default-image-url) or [placeholder](overview#setting-defaults-and-placeholders) instead of a permanent URL. Public images need a disk with permanent URLs, such as the `public` disk, a local disk with a `mount()` and `public()`, a public Laravel Cloud bucket or an S3 disk.

## Customizing the size

You may customize the image size by passing a `image_width()` and `image_height()`, or both with `image_size()`. A number is a number of pixels, and text is any CSS length:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("header_image")
    .image_width(200);

ImageEntry::new("header_image")
    .image_height("3rem");

ImageEntry::new("author.avatar")
    .image_size(40)
```

<DynamicSetting language="rust" methods="image_width() image_height() image_size()" expressions="browser" />

Images are `8rem` high by default, or `2.5rem` when [stacked](#stacking-images).

### Square images

You may display the image using a 1:1 aspect ratio:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("author.avatar")
    .image_height(40)
    .square(true)
```

<DynamicSetting language="rust" methods="square()" expressions="browser" />

## Circular images

You may make the image fully rounded, which is useful for rendering avatars:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("author.avatar")
    .image_height(40)
    .circular(true)
```

<DynamicSetting language="rust" methods="circular()" expressions="browser" />

## Adding a default image URL

You can display a placeholder image if one doesn't exist yet, by passing a URL to the `default_image_url()` method:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("header_image")
    .default_image_url("/images/default-header.jpg")
```

The default image replaces an empty state, and each image whose file is missing or can't be signed. Without a default image, a missing image is left out, and an entry without any images shows its [placeholder](overview#setting-defaults-and-placeholders).

<DynamicSetting language="rust" methods="default_image_url()" expressions="none" />

## Stacking images

You may display multiple images as a stack of overlapping images by using `stacked()`:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("colleagues")
    .image_height(40)
    .circular(true)
    .stacked(true)
```

<DynamicSetting language="rust" methods="stacked()" expressions="browser" />

Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls how far stacked images overlap and the width of the ring around each one.

## Wrapping images

Images wrap onto a new line when they don't fit. Use `wrap(false)` to keep them on one line:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("gallery")
    .wrap(false)
```

<DynamicSetting language="rust" methods="wrap()" expressions="browser" />

## Setting a limit

You may limit the maximum number of images you want to display by passing `limit()`:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("colleagues")
    .image_height(40)
    .circular(true)
    .stacked(true)
    .limit(3)
```

<DynamicSetting language="rust" methods="limit()" expressions="none" />

Filament doesn't create URLs for images the limit hides.

### Showing the remaining images count

When you set a limit, you may also display the count of remaining images by passing `limited_remaining_text()`:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("colleagues")
    .image_height(40)
    .circular(true)
    .stacked(true)
    .limit(3)
    .limited_remaining_text(true)
```

<DynamicSetting language="rust" methods="limited_remaining_text()" expressions="none" />

Screen readers announce the count, such as “2 more images”. Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls its text size.

#### Adding a tooltip to the remaining images count

You can add a tooltip to the `+N` count using `limited_remaining_text_tooltip()`. This is separate from `tooltip()`, which applies to each visible image:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("colleagues")
    .circular(true)
    .stacked(true)
    .limit(3)
    .limited_remaining_text(true)
    .limited_remaining_text_tooltip("More colleagues")
```

<DynamicSetting language="rust" methods="limited_remaining_text_tooltip()" expressions="none" />

The callback's `context.entry_state()` contains every image, including those hidden by the limit.

## Preventing file existence checks

Before showing a stored image, Filament checks that the file exists, so a missing file shows the [default image](#adding-a-default-image-url) instead of a broken one. With remote storage and many images, this can be slow. You can use `check_file_existence(false)` to skip the check:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("attachment")
    .check_file_existence(false)
```

<DynamicSetting language="rust" methods="check_file_existence()" expressions="none" />

## Adding extra HTML attributes to the image

You can pass extra HTML attributes to the `<img>` element via the `extra_img_attributes()` method, as pairs of attribute names and values:

```rust
use filament::infolists::ImageEntry;

ImageEntry::new("logo")
    .extra_img_attributes([("loading", "lazy")])
```

Event handlers and the attributes the entry sets itself, such as `src`, `alt` and `width`, are ignored. Use `merge_extra_img_attributes()` to add to the attributes from earlier calls.

<DynamicSetting language="rust" methods="extra_img_attributes() merge_extra_img_attributes()" expressions="none" />
