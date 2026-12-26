---
title: Callouts
---

## Introduction

Use a callout to highlight information next to the content it concerns:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Scheduled maintenance").
	Description("Save your work before the update starts at 10 PM.").
	Info()
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). You can replace the heading with `Heading()` or omit it with `schemas.NewCallout("")`.

<DynamicSetting language="go" methods="NewCallout() Heading() Description()" expressions="browser" />

## Using status variants

Use `Info()`, `Success()`, `Warning()` or `Danger()` to set a default color, icon and screen reader label. You can also pass the status name to `Status()`.

To keep the status but remove the background tint, use `WithoutColor()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Storage almost full").
	Warning().
	WithoutColor()
```

<DynamicSetting language="go" methods="Status()" expressions="browser" />

## Customizing the color and icon

Use `Color()` to set the background and `Icon()` to replace the default icon. The icon uses the status color or, without a status, the callout color. You can override it with `IconColor()` and set `IconSize()` to `filament.IconSizeSmall`, `filament.IconSizeMedium` or `filament.IconSizeLarge` (the default):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Press ? to see all keyboard shortcuts").
	Color(filament.ColorIndigo).
	Icon(filament.HeroiconOutlinedLightBulb).
	IconColor(filament.ColorPrimary).
	IconSize(filament.IconSizeMedium)
```

<DynamicSetting language="go" methods="Color() Icon() IconColor() IconSize()" expressions="browser" />

## Adding footer and control actions

Use `Actions()` or `FooterActions()` to add [actions](../actions/overview) below the text. Use `ControlActions()` to add actions in the top corner. Each call appends actions to the ones already registered:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Your trial ends tomorrow").
	Warning().
	Actions([]filament.ActionGroupItem{
		actions.NewAction("comparePlans").
			URL("/plans"),
	}).
	FooterActionsAlignment(filament.AlignmentEnd).
	ControlActions([]filament.ActionGroupItem{
		actions.NewAction("help").
			Icon(filament.HeroiconQuestionMarkCircle).
			IconButton().
			URL("/help/billing"),
	})
```

Footer actions default to small links aligned to the start. Control actions default to small buttons. Both use the same authorization checks as any other action.

<DynamicSetting language="go" methods="Actions() FooterActions() ControlActions()" expressions="none" />
<DynamicSetting language="go" methods="FooterActionsAlignment()" expressions="server" />

## Adding custom footer and control content

Use `Footer()` or `Controls()` to replace the corresponding actions with text, components or a `*filament.Schema` with its own alignment:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Backup complete").
	Success().
	Footer(filament.Between([]filament.Component{
		schemas.NewText("Saved at 10:30 AM"),
		actions.NewAction("viewBackups").
			URL("/admin/backups"),
	})).
	Controls("2 GB")
```

Each slot adds `footer` or `controls` to child keys and state paths. Give sibling callouts with slots distinct keys. Use `WithoutFooter()` or `WithoutControls()` to remove a slot.

<DynamicSetting language="go" methods="Footer() Controls()" expressions="none" />

## Announcing dynamically revealed callouts

Status variants don't make static instructions a live region. When an action reveals feedback, use `role="status"` to announce it politely, or `role="alert"` for an urgent message:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Changes saved").
	Success().
	ExtraAttributes(map[string]string{"role": "status"})
```
