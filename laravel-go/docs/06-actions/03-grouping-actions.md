---
title: Grouping actions
---

## Introduction

You may group actions into a dropdown or a row of adjacent buttons:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewActionGroup("tools").
	Actions([]filament.Component{
		actions.NewAction("help").
			URL("/help"),
	})
```

## Grouping and styling actions

Give each group a local key. Its `Actions()` accepts only actions and other action groups. The following dropdown contains `tools.help` and `tools.home`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
)

actions.NewActionGroup("tools").
	Label("Team tools").
	Actions([]filament.Component{
		actions.NewAction("help").
			Icon(filament.HeroiconArrowRight).
			URL("/help"),
		actions.NewAction("home").
			URL("/"),
	})
```

Set `ButtonGroup(true)` to show adjacent buttons instead.

The trigger objects from the `schemas` package hold the settings that only change how an action is drawn. `schemas.NewButton()` takes `Size()`, `Outlined()`, `HiddenLabel()`, `IconSize()`, `IconPosition()`, `LabeledFrom()`, `Tooltip()`, `Badge()` and `BadgeColor()`. `NewLink()` takes the same except `Outlined()` and `LabeledFrom()`. `NewIconButton()` takes `Size()`, `IconSize()`, `Tooltip()`, `Badge()` and `BadgeColor()`, `NewBadge()` takes `Size()`, `IconSize()`, `IconPosition()` and `Tooltip()`, and `NewDropdownItem()` takes `IconSize()`, `Tooltip()`, `Badge()` and `BadgeColor()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewActionGroup("tools").
	ButtonGroup(true).
	Actions([]filament.Component{
		actions.NewAction("help").
			Icon(filament.HeroiconArrowRight).
			Trigger(schemas.NewButton().
				Outlined(true).
				Size(filament.SizeSmall).
				IconPosition(filament.IconPositionAfter).
				LabeledFrom("md").
				Badge("New").
				BadgeColor(filament.ColorSuccess).
				Tooltip("View team help")).
			URL("/help").
			OpenURLInNewTab(true),
		actions.NewAction("home").
			URL("/"),
	})
```

Actions in a group's dropdown are always drawn as dropdown items. `Button()` or `Link()` on such an action has no effect, and a `Trigger()` callback receives its `*schemas.DropdownItem`. In a `ButtonGroup(true)` or a top-level group with `WithoutDropdown()`, actions keep their own triggers:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewActionGroup("more").
	Actions([]filament.Component{
		actions.NewAction("invite").
			Icon(filament.HeroiconPlus).
			Trigger(func(item *schemas.DropdownItem) *schemas.DropdownItem {
				return item.Badge("New").Tooltip("Invite a member")
			}).
			URL("/invite"),
	})
```

A group's own trigger is an icon button with a vertical ellipsis by default. `Button()`, `Link()` or `Trigger()` change it the same way as an action's. Groups also take `Label()`, `Icon()`, `Color()`, `Hidden()` and `Disabled()`.

Configure the dropdown with `schemas.NewDropdown()`, or a callback that customizes a copy of the current one. Place it with `Placement()`, using a side and optional alignment such as `"top-start"` or `"bottom-end"`, or let it choose the side with more room with `AutoPlacement()`. `Width()` takes a `filament.Width`, `Offset()` the gap from the trigger in pixels and `MaxHeight()` one CSS length such as `"20rem"`. `ExtraAttributes()` replaces the menu's attributes and `MergeExtraAttributes()` adds to them.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

actions.NewActionGroup("more").
	Trigger(schemas.NewIconButton().Tooltip("More actions")).
	Dropdown(func(dropdown *schemas.Dropdown) *schemas.Dropdown {
		return dropdown.Placement("bottom-end").Width(filament.WidthExtraSmall)
	}).
	Actions([]filament.Component{
		actions.NewAction("edit").
			URL("/edit"),
		actions.NewActionGroup("share").
			WithoutDropdown().
			Actions([]filament.Component{
				actions.NewAction("copy").
					URL("/copy"),
				actions.NewAction("email").
					URL("/email"),
			}),
	})
```

A nested group with `WithoutDropdown()` shows its actions in the parent menu as a section between dividers, instead of a submenu.

<DynamicSetting language="go" methods="Label() Placement() Width() Icon() Color() Size() Outlined() HiddenLabel() IconSize() IconPosition() LabeledFrom() Tooltip() Badge() BadgeColor() Hidden() Disabled()" expressions="browser" />
