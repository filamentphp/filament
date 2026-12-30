---
title: Callouts
---

## Introduction

Use a callout to draw attention to instructions or feedback next to the content they concern:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Scheduled maintenance").
	Description("Save your work before the update starts at 10 PM.").
	Info()
```

The heading and description accept plain text or [filtered HTML](primes#rendering-html). You can replace the heading using `Heading()`, or leave it out with `schemas.NewCallout("")`.

<DynamicSetting language="go" methods="NewCallout() Heading() Description()" expressions="browser" />

## Using status variants

Use `Danger()`, `Info()`, `Success()` or `Warning()` to set the icon, icon color, background color and screen reader label for that status:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Payment successful").
	Description("Your order has been confirmed and is being processed.").
	Success()
```

You can also pass the status name to `Status()`. A status without a built-in variant sets only the colors.

<DynamicSetting language="go" methods="Status()" expressions="browser" />

## Removing the background color

Status callouts have a colored background. Use `WithoutColor()` to remove it while keeping the status icon and icon color:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Storage almost full").
	Description("You have 2 GB remaining on your plan.").
	Warning().
	WithoutColor()
```

## Adding a custom icon

Use `Icon()` to add an icon or replace the status icon:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Pro tip").
	Description("Press ? to see all keyboard shortcuts.").
	Icon(filament.HeroiconOutlinedLightBulb)
```

<DynamicSetting language="go" methods="Icon()" expressions="browser" />

### Changing the icon color

The icon uses the status color or, without a status, the callout color. Use `IconColor()` to change it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Pro tip").
	Description("Press ? to see all keyboard shortcuts.").
	Icon(filament.HeroiconOutlinedLightBulb).
	IconColor(filament.ColorPrimary)
```

<DynamicSetting language="go" methods="IconColor()" expressions="browser" />

### Changing the icon size

The icon is large by default. Use `IconSize()` to set it to `filament.IconSizeSmall` or `filament.IconSizeMedium`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Quick note").
	Description("This callout has a smaller icon.").
	Info().
	IconSize(filament.IconSizeSmall)
```

<DynamicSetting language="go" methods="IconSize()" expressions="browser" />

## Using a custom background color

Use `Color()` to set the background color:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Pro tip").
	Description("Press ? to see all keyboard shortcuts.").
	Color(filament.ColorPrimary).
	Icon(filament.HeroiconOutlinedLightBulb)
```

<DynamicSetting language="go" methods="Color()" expressions="browser" />

## Adding actions to the callout footer

Use `Actions()` to add [actions](../actions/overview) below the text. They default to small links, and each call adds to the actions already registered:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Your trial ends in 3 days").
	Description("Upgrade now to keep access to all premium features.").
	Warning().
	Actions([]filament.ActionGroupItem{
		actions.NewAction("upgrade").
			Label("Upgrade to Pro").
			Button().
			URL("/admin/billing"),
		actions.NewAction("comparePlans").
			URL("/admin/plans"),
	})
```

Actions in a callout use the same authorization checks as other actions. `FooterActions()` is an alias of `Actions()`.

You can pass a function that returns the actions for the current request.

<DynamicSetting language="go" methods="Actions() FooterActions()" expressions="none" />

### Changing the footer actions alignment

Footer actions are aligned to the start. Use `FooterActionsAlignment()` to set `filament.AlignmentCenter`, `filament.AlignmentEnd` or `filament.AlignmentBetween`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Updates available").
	Description("New features and improvements are ready to install.").
	Info().
	Actions([]filament.ActionGroupItem{
		actions.NewAction("install").
			URL("/admin/updates"),
	}).
	FooterActionsAlignment(filament.AlignmentEnd)
```

<DynamicSetting language="go" methods="FooterActionsAlignment()" expressions="server" />

## Adding custom footer content

Use `Footer()` to replace the footer actions with text, components or a `*filament.Schema` with its own alignment:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Backup complete").
	Description("Your data has been backed up to the cloud.").
	Success().
	Footer(filament.Between([]filament.Component{
		schemas.NewText("Last backup: 5 minutes ago"),
		actions.NewAction("viewBackups").
			URL("/admin/backups"),
	}))
```

The footer adds a level to the keys and state paths of its fields, so a field named `note` has the state path `footer.note`. Give sibling callouts distinct keys. Use `WithoutFooter()` to remove the footer, including its actions.

<DynamicSetting language="go" methods="Footer()" expressions="none" />

## Adding custom control content

Use `Controls()` to put text, components or a `*filament.Schema` in the top corner, replacing any control actions:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Storage almost full").
	Warning().
	Controls("2 GB left")
```

Like the footer, the controls add `controls` to the keys and state paths of their fields. Use `WithoutControls()` to remove them, including their actions.

<DynamicSetting language="go" methods="Controls()" expressions="none" />

## Adding control actions to the callout

Use `ControlActions()` to add actions to the top corner. They default to small buttons, and each call adds to the actions already registered:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewCallout("Your trial ends tomorrow").
	Warning().
	ControlActions([]filament.ActionGroupItem{
		actions.NewAction("help").
			Icon(filament.HeroiconQuestionMarkCircle).
			IconButton().
			URL("/help/billing"),
	})
```

You can pass a function that returns the actions for the current request.

<DynamicSetting language="go" methods="ControlActions()" expressions="none" />

## Changing the heading level

The heading inherits the [schema's heading level](layouts#setting-the-starting-heading-level). Use `HeadingLevel()` to override it without changing the appearance:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Billing details are missing").
	Warning().
	HeadingLevel(schemas.HeadingLevelH3)
```

<DynamicSetting language="go" methods="HeadingLevel()" expressions="browser" />

## Announcing dynamically revealed callouts

Status variants don't make a callout a live region. When an action reveals a callout, use `role="status"` to announce it politely, or `role="alert"` for an urgent message:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewCallout("Changes saved").
	Success().
	ExtraAttributes(map[string]string{"role": "status"})
```
