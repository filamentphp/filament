---
title: Grouping actions
---

## Introduction

Use `ActionGroup` to display several actions in a dropdown. Give the group a unique key and pass its actions to `Actions()`:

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

You may nest groups inside other groups. The group key prefixes each action's key, such as `tools.help`.

Actions and groups read the surrounding form state. Configure columns, spacing, slots, state paths, relationships and state update hooks on the surrounding layout. Use `Subject()` on the group to share a [subject](../forms/subjects) with its actions.

## Displaying a group of buttons

Use `ButtonGroup(true)` to display adjacent buttons instead of a dropdown. Each action keeps its own trigger:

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

## Customizing the group trigger style

By default, the dropdown opens from an icon button with a vertical ellipsis. Use `Button()`, `Link()` or `Trigger()` to [change the trigger](overview#choosing-a-trigger-style).

Actions inside a dropdown always use `DropdownItem`. To customize an item, pass a callback to the action's `TriggerUsing()` method:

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
			TriggerUsing(func(item *schemas.DropdownItem) *schemas.DropdownItem {
				return item.Badge("New").Tooltip("Invite a member")
			}).
			URL("/invite"),
	})
```

### Choosing trigger settings

| Trigger | Settings |
| --- | --- |
| `Button` | `Size()`, `Outlined()`, `HiddenLabel()`, `IconSize()`, `IconPosition()`, `LabeledFrom()`, `Tooltip()`, `Badge()`, `BadgeColor()` |
| `Link` | `Size()`, `HiddenLabel()`, `IconSize()`, `IconPosition()`, `Tooltip()`, `Badge()`, `BadgeColor()` |
| `IconButton` | `Size()`, `IconSize()`, `Tooltip()`, `Badge()`, `BadgeColor()` |
| `Badge` | `Size()`, `IconSize()`, `IconPosition()`, `Tooltip()` |
| `DropdownItem` | `IconSize()`, `Tooltip()`, `Badge()`, `BadgeColor()` |

Use `LabeledFrom("md")` to show the label from the medium breakpoint, or `HiddenLabel(true)` to hide it at every width. The label remains the button's accessible name.

`Badge()` on an action selects the badge trigger. On a button, `Badge("New")` adds a badge beside the label. Use `BadgeColor()` to set its color.

## Setting the placement of the dropdown

Pass a `Dropdown` to `Dropdown()` or use a callback to customize the current dropdown. Use `Placement()` to choose a side and alignment, or `AutoPlacement()` to choose the side with more room:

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

## Adding dividers between actions

Use `WithoutDropdown()` on a nested group to display its actions between dividers instead of in a submenu.

## Setting the width of the dropdown

Pass a `filament.Width` to `Width()` on the dropdown. `Offset()` sets the gap from the trigger in pixels, and `MaxHeight()` accepts a CSS length such as `20rem`.

Use `ExtraAttributes()` on the group to add HTML attributes to the trigger or on the dropdown to add them to the menu. These settings also apply to nested dropdowns. Use `MergeExtraAttributes()` to keep existing attributes.

<DynamicSetting language="go" methods="Label() Placement() Width() Icon() Color() Size() Outlined() HiddenLabel() IconSize() IconPosition() LabeledFrom() Tooltip() Badge() BadgeColor() Hidden() Disabled()" expressions="browser" />
