---
title: Image column
---

## Introduction

Tables can render images, based on the path in the state of the column:

```rust
use filament::tables::ImageColumn;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
}
```

In this case, the `avatar` state could contain `users/avatars/4281246003439.jpg`, which is relative to the root directory of the storage disk. Alternatively, the state could contain an absolute `http` or `https` URL, or a `data:image/` URL.

A list of paths, such as `colleagues.avatar` on a [`HasMany` relationship](overview#displaying-data-from-relationships) or a JSON list, displays one image for each path. Images load as they scroll into view, so a long table only downloads the images it shows.

Each image's callbacks read its path with `context.column_state()`, and every callback reads the row with `context.column_record()`. The row holds the table's visible columns and anything you load with [`requires()`](overview#loading-attributes-for-a-calculation).

Use `ImageColumn::from_attribute(MemberAttribute::Avatar)` to build a column from a [record attribute](../resources/attributes#building-components-from-attributes).

## Setting the alt text

You should set descriptive alt text on your images so that screen reader users understand what each image shows. Use the `alt()` method:

```rust
use filament::tables::ImageColumn;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .alt("User avatar")
}
```

Without alt text, an image is named by its [tooltip](#adding-a-tooltip). An image without either is decorative, so assistive technology skips it. When the cell [opens a URL or runs an action](overview#making-cells-clickable), its images' alt text names it, or the column's label when no image has alt text or a tooltip, so always set meaningful alt text on those images.

<DynamicSetting language="rust" methods="alt()" expressions="none" />

The callback's `context.column_state()` is the path of the current image, which is useful when the column displays several images. It's `null` for the [default image](#adding-a-default-image-url) of a cell without any images.

## Managing the image disk

By default, images are read from the `local` disk. You may pass a custom disk name to the `disk()` method:

```rust
use filament::tables::ImageColumn;

fn header_image<A>() -> ImageColumn<A> {
    ImageColumn::new("header_image")
        .disk("s3")
}
```

<DynamicSetting language="rust" methods="disk()" expressions="none" />

## Private images

Images are private unless the [disk](#managing-the-image-disk) is named `public`. Filament shows a private image through a temporary URL that expires at the end of the hour, at least 30 minutes after the page loads. If your images are publicly accessible, use `visibility(Visibility::Public)` to show permanent URLs instead. This doesn't change the disk or make private files public:

```rust
use filament::Visibility;
use filament::tables::ImageColumn;

fn header_image<A>() -> ImageColumn<A> {
    ImageColumn::new("header_image")
        .disk("s3")
        .visibility(Visibility::Public)
}
```

<DynamicSetting language="rust" methods="visibility()" expressions="none" />

Filament signs every image the column reads from a record or a `state()` callback. [Restrict the table's records](../resources/overview#restricting-records) and [attribute access](../resources/attributes#restricting-access-to-an-attribute) to what the current user may view, because anyone with a temporary URL can open the file until it expires.

Each storage driver supports private images differently:

| Driver | Private images |
| --- | --- |
| S3, with Filament's `s3` feature | Temporary URLs |
| Laravel Cloud | Temporary URLs |
| Local, with a `mount()` in `src/config/filesystems.rs` | Temporary URLs, signed with `APP_KEY` |
| Local, without a mount | Not supported |
| Read-through | Those of the disk that holds the file |

When a disk can't create a temporary URL, the column shows its [default image](#adding-a-default-image-url) or [placeholder](#displaying-a-placeholder) instead of a permanent URL.

## Customizing the size

You may customize the image size by passing a `image_width()` and `image_height()`, or both with `image_size()`. A number is a number of pixels, and text is any CSS length:

```rust
use filament::tables::ImageColumn;

fn header_image<A>() -> ImageColumn<A> {
    ImageColumn::new("header_image")
        .image_width(200)
}

fn banner<A>() -> ImageColumn<A> {
    ImageColumn::new("banner")
        .image_height("3rem")
}

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .image_size(40)
}
```

<DynamicSetting language="rust" methods="image_width() image_height() image_size()" expressions="server" />

Images are `2.5rem` high by default, or `2rem` when [stacked](#stacking-images).

### Square images

You may display the image using a 1:1 aspect ratio:

```rust
use filament::tables::ImageColumn;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .image_height(40)
        .square(true)
}
```

<DynamicSetting language="rust" methods="square()" expressions="server" />

## Circular images

You may make the image fully rounded, which is useful for rendering avatars:

```rust
use filament::tables::ImageColumn;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .image_height(40)
        .circular(true)
}
```

<DynamicSetting language="rust" methods="circular()" expressions="server" />

## Adding a default image URL

You can display a placeholder image if one doesn't exist yet, by passing a URL to the `default_image_url()` method:

```rust
use filament::tables::ImageColumn;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .default_image_url("/images/default-avatar.svg")
}
```

The default image replaces an empty state, and each image whose file is missing or can't be signed. Without a default image, a missing image is left out, and a cell without any images shows the column's [placeholder](#displaying-a-placeholder).

<DynamicSetting language="rust" methods="default_image_url()" expressions="none" />

## Displaying a placeholder

Use `placeholder()` to display muted text in a cell without any images, and `empty_tooltip()` to explain the placeholder on hover and keyboard focus:

```rust
use filament::tables::ImageColumn;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .placeholder("No photo")
        .empty_tooltip("Upload a photo on the profile page")
}
```

<DynamicSetting language="rust" methods="placeholder() empty_tooltip()" expressions="server" />

## Adding a tooltip

You may show a tooltip when the user hovers over or focuses an image, using `tooltip()`:

```rust
use filament::Context;
use filament::tables::ImageColumn;
use serde_json::Value;

fn avatar<A>() -> ImageColumn<A> {
    ImageColumn::new("avatar")
        .requires(["name"])
        .tooltip(|context: Context| async move {
            let name = context
                .column_record()
                .and_then(|record| record.attributes.get("name"))
                .and_then(Value::as_str)
                .unwrap_or_default();
            Ok(name.to_owned())
        })
}
```

<DynamicSetting language="rust" methods="tooltip()" expressions="server" />

## Stacking images

You may display multiple images as a stack of overlapping images by using `stacked()`:

```rust
use filament::tables::ImageColumn;

fn colleagues<A>() -> ImageColumn<A> {
    ImageColumn::new("colleagues.avatar")
        .image_height(40)
        .circular(true)
        .stacked(true)
}
```

<DynamicSetting language="rust" methods="stacked()" expressions="server" />

Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls how far stacked images overlap and the width of the ring around each one.

## Setting a limit

You may limit the maximum number of images you want to display by passing `limit()`:

```rust
use filament::tables::ImageColumn;

fn colleagues<A>() -> ImageColumn<A> {
    ImageColumn::new("colleagues.avatar")
        .image_height(40)
        .circular(true)
        .stacked(true)
        .limit(3)
}
```

<DynamicSetting language="rust" methods="limit()" expressions="none" />

Filament doesn't create URLs for images the limit hides.

### Showing the remaining images count

When you set a limit, you may also display the count of remaining images by passing `limited_remaining_text()`:

```rust
use filament::tables::ImageColumn;

fn colleagues<A>() -> ImageColumn<A> {
    ImageColumn::new("colleagues.avatar")
        .image_height(40)
        .circular(true)
        .stacked(true)
        .limit(3)
        .limited_remaining_text(true)
}
```

<DynamicSetting language="rust" methods="limited_remaining_text()" expressions="none" />

Screen readers announce the count, such as “2 more images”. Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls its text size.

#### Adding a tooltip to the remaining images count

You can add a tooltip to the `+N` count using `limited_remaining_text_tooltip()`. This is separate from `tooltip()`, which applies to each visible image:

```rust
use filament::tables::ImageColumn;

fn colleagues<A>() -> ImageColumn<A> {
    ImageColumn::new("colleagues.avatar")
        .circular(true)
        .stacked(true)
        .limit(3)
        .limited_remaining_text(true)
        .limited_remaining_text_tooltip("More colleagues")
}
```

<DynamicSetting language="rust" methods="limited_remaining_text_tooltip()" expressions="none" />

The callback's `context.column_state()` contains every image, including those hidden by the limit.

## Wrapping multiple images

Images stay on one line by default. Use `wrap(true)` to let them wrap onto a new line when they don't fit:

```rust
use filament::tables::ImageColumn;

fn colleagues<A>() -> ImageColumn<A> {
    ImageColumn::new("colleagues.avatar")
        .circular(true)
        .stacked(true)
        .wrap(true)
}
```

<DynamicSetting language="rust" methods="wrap()" expressions="server" />

## Preventing file existence checks

Before showing a stored image, Filament checks that the file exists, so a missing file shows the [default image](#adding-a-default-image-url) instead of a broken one. With remote storage and many rows, this can be slow. You can use `check_file_existence(false)` to skip the check:

```rust
use filament::tables::ImageColumn;

fn attachment<A>() -> ImageColumn<A> {
    ImageColumn::new("attachment")
        .check_file_existence(false)
}
```

<DynamicSetting language="rust" methods="check_file_existence()" expressions="none" />

## Adding extra HTML attributes to the image

You can pass extra HTML attributes to the `<img>` element via the `extra_img_attributes()` method, as pairs of attribute names and values:

```rust
use filament::tables::ImageColumn;

fn logo<A>() -> ImageColumn<A> {
    ImageColumn::new("logo")
        .extra_img_attributes([("loading", "eager")])
}
```

Event handlers and the attributes the column sets itself, such as `src`, `alt` and `width`, are ignored. Use `merge_extra_img_attributes()` to add to the attributes from earlier calls.

<DynamicSetting language="rust" methods="extra_img_attributes() merge_extra_img_attributes()" expressions="none" />
