---
title: Empty states
---

## Introduction

Use an empty state to explain why there's no content to show and what the user can do next. An empty state requires a heading and may have a description, an [icon](#adding-an-icon-to-the-empty-state) and a [footer](#inserting-actions-and-other-components-in-the-footer-of-an-empty-state):

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewEmptyState("No projects yet").
	Description("Create your first project to start organizing tasks.")
```

You can replace the heading using `Heading()`. The heading and description accept plain text or [filtered HTML](primes#rendering-html).

<DynamicSetting language="go" methods="NewEmptyState() Heading() Description()" expressions="browser" />

## Adding an icon to the empty state

Use `Icon()` to display an icon above the heading. The icon uses the primary color by default. You can change its color using `IconColor()` and set `IconSize()` to `filament.IconSizeSmall`, `filament.IconSizeMedium` or `filament.IconSizeLarge` (the default):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewEmptyState("No projects yet").
	Icon(filament.HeroiconOutlinedFolderOpen).
	IconColor(filament.ColorIndigo).
	IconSize(filament.IconSizeMedium)
```

<DynamicSetting language="go" methods="Icon() IconColor() IconSize()" expressions="browser" />

## Inserting actions and other components in the footer of an empty state

An empty state accepts child components only in its footer. Pass [actions](../actions/overview), text or other components to `Footer()`, or pass a `*filament.Schema` to control their layout:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewEmptyState("No projects yet").
	Footer([]filament.Component{
		actions.NewAction("createProject").
			Icon(filament.HeroiconPlus).
			URL("/admin/projects/create"),
	})
```

Actions in the footer use the same authorization checks as other actions. Use `WithoutFooter()` to remove the footer.

The footer adds a level to the keys and state paths of its fields, so a field named `note` has the state path `footer.note`. Give empty states distinct keys when they share a parent.

<DynamicSetting language="go" methods="Footer()" expressions="none" />

## Making the empty state compact

Use `Compact(true)` to reduce the padding and place the icon beside the text:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewEmptyState("No files attached").
	Icon(filament.HeroiconOutlinedPhoto).
	Compact(true)
```

<DynamicSetting language="go" methods="Compact()" expressions="browser" />

## Removing the empty state container

Use `Contained(false)` to remove the background, border and shadow, for example when the empty state is inside a section:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewEmptyState("No recent activity").
	Contained(false)
```

<DynamicSetting language="go" methods="Contained()" expressions="browser" />

## Changing the heading level

The heading inherits the [schema's heading level](layouts#setting-the-starting-heading-level). Use `HeadingLevel()` to override it without changing the appearance:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewEmptyState("No recent activity").
	HeadingLevel(schemas.HeadingLevelH3)
```

<DynamicSetting language="go" methods="HeadingLevel()" expressions="browser" />
