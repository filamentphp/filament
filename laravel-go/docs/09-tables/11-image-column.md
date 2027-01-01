---
title: Image column
---

## Introduction

Tables can render images, based on the path in the state of the column:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("avatar")
```

In this case, the `avatar` state could contain `users/avatars/4281246003439.jpg`, which is relative to the root directory of the storage disk. Alternatively, the state could contain an absolute `http` or `https` URL, or a `data:image/` URL.

A slice of paths, such as `colleagues.avatar` on a [`has_many` relationship](overview#displaying-data-from-relationships), displays one image for each path. Images load as they scroll into view, so a long table only downloads the images it shows. A `*string` field that is `nil` is empty.

Each image's callbacks read its path with `ctx.ColumnState()`, and every callback reads the row with `ctx.ColumnRecord()`, which holds other attributes once you load them with [`Requires()`](overview#loading-attributes-for-a-calculation).

Use `tables.NewImageColumnFromAttribute(models.MemberAvatar)` to build a column from a [record attribute](../resources/attributes#building-components-from-attributes).

## Setting the alt text

You should set descriptive alt text on your images so that screen reader users understand what each image shows. Use the `Alt()` method:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("avatar").
	Alt("User avatar")
```

Without alt text, an image is named by its [tooltip](#adding-a-tooltip). An image without either is decorative, so assistive technology skips it. When the cell [opens a URL or runs an action](overview#making-cells-clickable), its images' alt text names it, or the column's label when no image has alt text or a tooltip, so always set meaningful alt text on those images.

<DynamicSetting language="go" methods="Alt()" expressions="none" />

The callback's `ctx.ColumnState()` is the path of the current image, which is useful when the column displays several images. It's `nil` for the [default image](#adding-a-default-image-url) of a cell without any images:

```go
import (
	"path"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewImageColumn("colleagues.avatar").
	Alt(func(ctx *filament.Context) (string, error) {
		image, _ := ctx.ColumnState().(string)
		name := strings.TrimSuffix(path.Base(image), path.Ext(image))

		return "Photo of " + name, nil
	})
```

## Managing the image disk

By default, images are read from the `local` disk, like [file uploads](../forms/file-upload). You may pass a custom disk name to the `Disk()` method:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("header_image").
	Disk("s3")
```

<DynamicSetting language="go" methods="Disk()" expressions="none" />

## Private images

Images are private unless the [disk](#managing-the-image-disk) is named `public`. Filament shows a private image through a temporary URL that expires at the end of the hour, at least 30 minutes after the page loads. If your images are publicly accessible, use `Visibility(filament.VisibilityPublic)` to show permanent URLs instead. This doesn't change the disk or make private files public:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewImageColumn("header_image").
	Disk("s3").
	Visibility(filament.VisibilityPublic)
```

<DynamicSetting language="go" methods="Visibility()" expressions="none" />

Filament signs every image the column reads from a record or a `State()` callback. [Restrict the table's records](../resources/overview#restricting-records) and [attribute access](../resources/attributes#restricting-access-to-an-attribute) to what the current user may view, because anyone with a temporary URL can open the file until it expires.

Each kind of [disk](https://laravel.com/go/docs/filesystem) supports private images differently:

| Disk | Private images |
| --- | --- |
| `config.LocalDisk` | Temporary URLs, if the disk sets a `Mount` |
| `config.S3Disk` | Temporary URLs |
| `config.CloudDisk` | Temporary URLs |
| `config.ReadThroughDisk` | Those of the disk that holds the file |

When a disk can't create a temporary URL, the column shows its [default image](#adding-a-default-image-url) or [placeholder](#displaying-a-placeholder) instead of a permanent URL. Public images need a disk with permanent URLs, such as a local disk with a `Mount` and `Public: true`, a public Laravel Cloud bucket or an S3 disk.

## Customizing the size

You may customize the image size by passing a `ImageWidth()` and `ImageHeight()`, or both with `ImageSize()`. An integer is a number of pixels, and a string is any CSS length:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("header_image").
	ImageWidth(200)

tables.NewImageColumn("header_image").
	ImageHeight("3rem")

tables.NewImageColumn("avatar").
	ImageSize(40)
```

<DynamicSetting language="go" methods="ImageWidth() ImageHeight() ImageSize()" expressions="server" />

Images are `2.5rem` high by default, or `2rem` when [stacked](#stacking-images). A callback that returns an empty string restores the default.

### Square images

You may display the image using a 1:1 aspect ratio:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("avatar").
	ImageHeight(40).
	Square(true)
```

<DynamicSetting language="go" methods="Square()" expressions="server" />

## Circular images

You may make the image fully rounded, which is useful for rendering avatars:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("avatar").
	ImageHeight(40).
	Circular(true)
```

<DynamicSetting language="go" methods="Circular()" expressions="server" />

## Adding a default image URL

You can display a placeholder image if one doesn't exist yet, by passing a URL to the `DefaultImageURL()` method:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("avatar").
	DefaultImageURL("/images/default-avatar.svg")
```

The default image replaces an empty state, and each image whose file is missing or can't be signed. Without a default image, a missing image is left out, and a cell without any images shows the column's [placeholder](#displaying-a-placeholder).

<DynamicSetting language="go" methods="DefaultImageURL()" expressions="none" />

## Displaying a placeholder

Use `Placeholder()` to display muted text in a cell without any images, and `EmptyTooltip()` to explain the placeholder on hover and keyboard focus:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("avatar").
	Placeholder("No photo").
	EmptyTooltip("Upload a photo on the profile page")
```

<DynamicSetting language="go" methods="Placeholder() EmptyTooltip()" expressions="server" />

## Adding a tooltip

You may show a tooltip when the user hovers over or focuses an image, using `Tooltip()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewImageColumn("avatar").
	Requires("name").
	Tooltip(func(ctx *filament.Context) (string, error) {
		name, _ := ctx.ColumnRecord().Attributes["name"].(string)

		return name, nil
	})
```

<DynamicSetting language="go" methods="Tooltip()" expressions="server" />

## Stacking images

You may display multiple images as a stack of overlapping images by using `Stacked(true)`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("colleagues.avatar").
	ImageHeight(40).
	Circular(true).
	Stacked(true)
```

<DynamicSetting language="go" methods="Stacked()" expressions="server" />

Your [theme](../../../ui/docs/08-themes.md#styling-image-stacks) controls how far stacked images overlap and the width of the ring around each one.

## Setting a limit

You may limit the maximum number of images you want to display by passing `Limit()`:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("colleagues.avatar").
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
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("colleagues.avatar").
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
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("colleagues.avatar").
	Circular(true).
	Stacked(true).
	Limit(3).
	LimitedRemainingText(true).
	LimitedRemainingTextTooltip("More colleagues")
```

<DynamicSetting language="go" methods="LimitedRemainingTextTooltip()" expressions="none" />

The callback's `ctx.ColumnState()` is a `[]string` of every image, including those hidden by the limit.

## Wrapping multiple images

Images stay on one line by default. Use `Wrap(true)` to let them wrap onto a new line when they don't fit:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("colleagues.avatar").
	Circular(true).
	Stacked(true).
	Wrap(true)
```

<DynamicSetting language="go" methods="Wrap()" expressions="server" />

## Preventing file existence checks

Before showing a stored image, Filament checks that the file exists, so a missing file shows the [default image](#adding-a-default-image-url) instead of a broken one. With remote storage and many rows, this can be slow. You can use `CheckFileExistence(false)` to skip the check:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("attachment").
	CheckFileExistence(false)
```

<DynamicSetting language="go" methods="CheckFileExistence()" expressions="none" />

## Adding extra HTML attributes to the image

You can pass extra HTML attributes to the `<img>` element via the `ExtraImgAttributes()` method. The attributes should be represented by a map, where the key is the attribute name and the value is the attribute value:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewImageColumn("logo").
	ExtraImgAttributes(map[string]string{
		"loading": "eager",
	})
```

Event handlers and the attributes the column sets itself, such as `src`, `alt` and `width`, are ignored. Use `MergeExtraImgAttributes()` to add to the attributes from earlier calls.

<DynamicSetting language="go" methods="ExtraImgAttributes() MergeExtraImgAttributes()" expressions="none" />
