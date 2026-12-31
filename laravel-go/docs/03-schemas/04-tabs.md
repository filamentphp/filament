---
title: Tabs
---

## Introduction

You may split a schema into tabs to show one group of components at a time:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewTabs("Settings").
	Tabs([]*schemas.Tab{
		schemas.NewTab("Profile").
			Schema([]filament.Component{
				forms.NewTextInput("name"),
			}),
		schemas.NewTab("Billing").
			Schema([]filament.Component{
				forms.NewTextInput("billing_email").
					Email(),
			}),
	})
```

Switching tabs keeps field values and validation messages. Filament opens the tab containing the first error it reveals. Disabling the fields in a tab leaves its header usable.

Filament uses the group's label to name the tab list for screen readers. Use `HiddenLabel(true)` on an individual tab to hide its label visually. For a dynamic label, use `Label()` on `schemas.NewTabs()` or `schemas.NewTab()`.

Filament derives keys from fixed plain-text labels, such as `billing::tab` for `Billing`. Set a unique `Key()` when Filament can't derive one or when keys repeat within a group.

<DynamicSetting language="go" methods="Tabs()" expressions="none" />

<DynamicSetting language="go" methods="Label() HiddenLabel()" expressions="browser" />

Use tabs for panels on the same page. Use links for navigation to other pages and list tabs for filtering records.

## Navigating tabs using the keyboard

Use the arrow keys to move between tabs, then Enter or Space to open one. Home and End move to the first and last tabs. To open a tab as soon as it receives focus, use `ActivateTabOnFocus()`:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	ActivateTabOnFocus(true)
```

<DynamicSetting language="go" methods="ActivateTabOnFocus()" expressions="browser" />

## Setting the default active tab

The first tab opens by default. Pass the position of another tab to `ActiveTab()`, counting from 1:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	ActiveTab(2)
```

<DynamicSetting language="go" methods="ActiveTab()" expressions="browser" />

## Setting a tab icon

Use `Icon()` to put an icon before the label. To put it after the label instead, use `IconPosition()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewTab("Billing").
	Icon(filament.HeroiconCreditCard).
	IconPosition(filament.IconPositionAfter)
```

<DynamicSetting language="go" methods="Icon() IconPosition()" expressions="browser" />

## Setting a tab badge

Use `Badge()` to show text or a number beside the label. The badge uses the primary color by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewTab("Invoices").
	Badge(3).
	BadgeColor(filament.ColorWarning).
	BadgeTooltip("Overdue invoices")
```

Use `BadgeIcon()` and `BadgeIconPosition()` to add an icon to the badge. The badge's color, icon, icon position and tooltip callbacks can take the resolved value after `ctx` as `badge string` or `badge *string` for a nullable badge.

<DynamicSetting language="go" methods="Badge() BadgeColor() BadgeIcon() BadgeIconPosition() BadgeTooltip()" expressions="browser" />

### Lazy loading tab badges

Use `LazyLoadedBadge()` to calculate a badge in a separate request when the tab bar enters the viewport. Put the expensive work inside the callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"

	"app/models"
)

schemas.NewTab("Projects").
	Badge(func(ctx *filament.Context) (int, error) {
		query, err := ctx.NewQuery[models.Project]()
		if err != nil {
			return 0, err
		}

		return query.
			WhereEq("needs_call", true).
			Count(ctx)
	}).
	LazyLoadedBadge(true)
```

<DynamicSetting language="go" methods="LazyLoadedBadge()" expressions="none" />

## Lazy loading tab content

Pass a `Schema` with `LazyLoaded()` to defer a tab's content until it opens and comes into view. Fields still participate in validation and submission before the tab opens:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewTab("Billing").
	Schema(filament.NewSchema(
		forms.NewTextInput("billing_email").
			Required(true),
	).
		LazyLoaded(true))
```

Forms using `SubmitDirectly(true)` don't support [lazy loading](overview#lazy-loading-a-child-schema).

## Using grid columns within a tab

Use `Columns()` on the tab to arrange its content in a [grid](layouts):

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

schemas.NewTab("Profile").
	Schema([]filament.Component{
		forms.NewTextInput("first_name"),
		forms.NewTextInput("last_name"),
	}).
	Columns(2)
```

## Disabling scrollable tabs

Horizontal tabs scroll when they don't fit. Use `Scrollable(false)` to move the extra tabs into a menu and keep the selected tab visible:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	Scrollable(false)
```

<DynamicSetting language="go" methods="Scrollable()" expressions="browser" />

Use Tab to reach the **More tabs** menu. The arrow keys move between the tabs outside the menu.

## Using vertical tabs

Use `Vertical()` to place the tabs beside the content:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	Vertical(true)
```

<DynamicSetting language="go" methods="Vertical()" expressions="browser" />

## Removing the styled container

Use `Contained(false)` to remove the card around the tabs:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	Contained(false)
```

<DynamicSetting language="go" methods="Contained()" expressions="browser" />

## Persisting the current tab in the browser

Use `PersistTab()` with a unique `ID()` to remember the selected tab in local storage:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	ID("account-settings").
	PersistTab(true)
```

<DynamicSetting language="go" methods="PersistTab()" expressions="browser" />

## Persisting the current tab in the URL's query string

Use `PersistTabInQueryString()` to store the selected tab's key in the `tab` query parameter. Use `PersistTabInQueryStringKey()` to choose a different parameter name if the page has more than one group:

```go
import "github.com/filamentphp/filament-laravel-go/schemas"

schemas.NewTabs("Settings").
	Tabs([]*schemas.Tab{
		schemas.NewTab("Profile").
			Key("profile"),
		schemas.NewTab("Billing").
			Key("billing"),
	}).
	PersistTabInQueryStringKey("settings")
```

Opening `?settings=billing` selects Billing even if the browser remembers a different tab. Use `WithoutTabInQueryString()` to disable query string persistence.

By default, selecting a tab replaces the current browser history entry. Call `PersistTabInQueryStringHistory(true)` after `PersistTabInQueryString()` or `PersistTabInQueryStringKey()` to let users move between tabs with Back and Forward.

<DynamicSetting language="go" methods="PersistTabInQueryStringKey()" expressions="browser" />
