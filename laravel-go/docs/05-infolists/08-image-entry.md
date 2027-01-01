---
title: Image entry
---

## Introduction

An image entry displays images, based on the path in the state of the entry:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("header_image")
```

In this case, the `header_image` state could contain `posts/header-images/4281246003439.jpg`, which is relative to the root directory of the storage disk. Alternatively, the state could contain an absolute `http` or `https` URL, or a `data:image/` URL.

A slice of paths displays one image for each path. The server works out each image's URL, so an entry that [previews form state](overview#previewing-the-forms-state) or uses an expression only shows a new image, tooltip or link after a [live field](overview#updating-an-entry-from-a-live-field) sends the form. A `*string` field that is `nil` is empty.

Use `infolists.NewImageEntryFromAttribute(models.PostHeaderImage)` to build an entry from a [record attribute](../resources/attributes#building-components-from-attributes).

## Setting the alt text

You should set descriptive alt text on your images so that screen reader users understand what each image shows. Use the `Alt()` method:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("header_image").
	Alt("Article header image")
```

Without alt text, an image is named by its [tooltip](overview#presenting-the-value). An image without either is decorative, so assistive technology skips it, unless it links to a URL, when it's named after the entry's label.

<DynamicSetting language="go" methods="Alt()" expressions="none" />

The callback's `ctx.EntryState()` is the path of the current image, which is useful when the entry displays several images:

```go
import (
	"path"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewImageEntry("gallery").
	Alt(func(ctx *filament.Context) (string, error) {
		image, _ := ctx.EntryState().(string)
		name := strings.TrimSuffix(path.Base(image), path.Ext(image))

		return "Photo of " + name, nil
	})
```

## Managing the image disk

By default, images are read from the `local` disk, like [file uploads](../forms/file-upload). You may pass a custom disk name to the `Disk()` method:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("header_image").
	Disk("s3")
```

<DynamicSetting language="go" methods="Disk()" expressions="none" />

## Private images

Images are private unless the [disk](#managing-the-image-disk) is named `public`. Filament shows a private image through a temporary URL that expires at the end of the hour, at least 30 minutes after the page loads. If your images are publicly accessible, use `Visibility(filament.VisibilityPublic)` to show permanent URLs instead. This doesn't change the disk or make private files public:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/infolists"
)

infolists.NewImageEntry("header_image").
	Disk("s3").
	Visibility(filament.VisibilityPublic)
```

<DynamicSetting language="go" methods="Visibility()" expressions="none" />

Filament only creates a temporary URL for a path it read itself, such as from the record. An entry that [previews form state](overview#previewing-the-forms-state) only signs the path the form was filled with in that field, never a path submitted from the browser. A `State()` or `Default()` callback is trusted like the record, so it must not return a path it read from the form with `ctx.Get()`. Check that the current user may view the record, because anyone with a temporary URL can open the file until it expires. A form in an action's modal can be filled from the browser's input, so an entry that previews its state never shows a private image.

Each kind of [disk](https://laravel.com/go/docs/filesystem) supports private images differently:

| Disk | Private images |
| --- | --- |
| `config.LocalDisk` | Temporary URLs, if the disk sets a `Mount` |
| `config.S3Disk` | Temporary URLs |
| `config.CloudDisk` | Temporary URLs |
| `config.ReadThroughDisk` | Those of the disk that holds the file |

When a disk can't create a temporary URL, the entry shows its [default image](#adding-a-default-image-url) or [placeholder](overview#setting-defaults-and-placeholders) instead of a permanent URL. Public images need a disk with permanent URLs, such as a local disk with a `Mount` and `Public: true`, a public Laravel Cloud bucket or an S3 disk.

## Customizing the size

You may customize the image size by passing a `ImageWidth()` and `ImageHeight()`, or both with `ImageSize()`. An integer is a number of pixels, and a string is any CSS length:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("header_image").
	ImageWidth(200)

infolists.NewImageEntry("header_image").
	ImageHeight("3rem")

infolists.NewImageEntry("author.avatar").
	ImageSize(40)
```

<DynamicSetting language="go" methods="ImageWidth() ImageHeight() ImageSize()" expressions="browser" />

Images are `8rem` high by default, or `2.5rem` when [stacked](#stacking-images). A callback that returns an empty string restores the default.

### Square images

You may display the image using a 1:1 aspect ratio:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("author.avatar").
	ImageHeight(40).
	Square(true)
```

<DynamicSetting language="go" methods="Square()" expressions="browser" />

## Circular images

You may make the image fully rounded, which is useful for rendering avatars:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("author.avatar").
	ImageHeight(40).
	Circular(true)
```

<DynamicSetting language="go" methods="Circular()" expressions="browser" />

## Adding a default image URL

You can display a placeholder image if one doesn't exist yet, by passing a URL to the `DefaultImageURL()` method:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("header_image").
	DefaultImageURL("/images/default-header.jpg")
```

The default image replaces an empty state, and each image whose file is missing or can't be signed. Without a default image, a missing image is left out, and an entry without any images shows its [placeholder](overview#setting-defaults-and-placeholders).

<DynamicSetting language="go" methods="DefaultImageURL()" expressions="none" />

## Stacking images

You may display multiple images as a stack of overlapping images by using `Stacked(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("colleague_avatars").
	ImageHeight(40).
	Circular(true).
	Stacked(true)
```

<DynamicSetting language="go" methods="Stacked()" expressions="browser" />

Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls how far stacked images overlap and the width of the ring around each one.

## Wrapping images

Images wrap onto a new line when they don't fit. Use `Wrap(false)` to keep them on one line:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("gallery").
	Wrap(false)
```

<DynamicSetting language="go" methods="Wrap()" expressions="browser" />

## Setting a limit

You may limit the maximum number of images you want to display by passing `Limit()`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("colleague_avatars").
	ImageHeight(40).
	Circular(true).
	Stacked(true).
	Limit(3)
```

<DynamicSetting language="go" methods="Limit()" expressions="none" />

Filament doesn't create URLs for images the limit hides.

### Showing the remaining images count

When you set a limit, you may also display the count of remaining images by passing `LimitedRemainingText(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("colleague_avatars").
	ImageHeight(40).
	Circular(true).
	Stacked(true).
	Limit(3).
	LimitedRemainingText(true)
```

<DynamicSetting language="go" methods="LimitedRemainingText()" expressions="none" />

Screen readers announce the count, such as “2 more images”. Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls its text size.

#### Adding a tooltip to the remaining images count

You can add a tooltip to the `+N` count using `LimitedRemainingTextTooltip()`. This is separate from `Tooltip()`, which applies to each visible image:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("colleague_avatars").
	Circular(true).
	Stacked(true).
	Limit(3).
	LimitedRemainingText(true).
	LimitedRemainingTextTooltip("More colleagues")
```

<DynamicSetting language="go" methods="LimitedRemainingTextTooltip()" expressions="none" />

The callback's `ctx.EntryState()` is a `[]string` of every image, including those hidden by the limit.

## Preventing file existence checks

Before showing a stored image, Filament checks that the file exists, so a missing file shows the [default image](#adding-a-default-image-url) instead of a broken one. With remote storage and many images, this can be slow. You can use `CheckFileExistence(false)` to skip the check:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("attachment").
	CheckFileExistence(false)
```

<DynamicSetting language="go" methods="CheckFileExistence()" expressions="none" />

## Adding extra HTML attributes to the image

You can pass extra HTML attributes to the `<img>` element via the `ExtraImgAttributes()` method. The attributes should be represented by a map, where the key is the attribute name and the value is the attribute value:

```go
import "github.com/filamentphp/filament-laravel-go/infolists"

infolists.NewImageEntry("logo").
	ExtraImgAttributes(map[string]string{
		"loading": "lazy",
	})
```

Event handlers and the attributes the entry sets itself, such as `src`, `alt` and `width`, are ignored. Use `MergeExtraImgAttributes()` to add to the attributes from earlier calls.

<DynamicSetting language="go" methods="ExtraImgAttributes() MergeExtraImgAttributes()" expressions="none" />
