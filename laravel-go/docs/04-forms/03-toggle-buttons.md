---
title: Toggle buttons
---

## Introduction

Toggle buttons let the user choose one option, or several, from a group of buttons. Pass the values and their labels to `Options()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	})
```

<DynamicSetting language="go" methods="Options()" expressions="browser" />

By default, the field stores one selected option. Pressing that option again clears the field to `nil`.

With `Required(true)`, a single choice works like a radio group. Once the user selects an option, they can replace it with another but not clear it, and the arrow keys move between options.

Use [`Multiple(true)`](#selecting-multiple-buttons) to store more than one option. A required multiple choice can still be emptied while editing, but it fails validation on submit.

You may also pass `[]forms.SelectOption` to use [HTML labels](select#using-html-in-option-labels) or [expressions](select#changing-the-options-in-the-browser). Options cannot be grouped. Option values must be nonempty strings once converted to text.

## Using typed values

As with [select fields](select#using-typed-values), use `forms.NewSelectOption()` in a fixed list or callback to submit integers, booleans or values of named types. Before submission, validation rules, callbacks and expressions read the value as text.

String pairs and options from expressions submit strings.

Choosing **Normal** submits the integer `0`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("priority").
	Options([]forms.SelectOption{
		forms.NewSelectOption(0, "Normal"),
		forms.NewSelectOption(1, "High"),
	})
```

## Using an enum for the options

Pass a named type's constants to `forms.SelectOptions()` to submit the chosen constant. Each button uses its [enum](../resources/enums#using-an-enum-for-options) label, and its color and icon when the type implements `filament.HasColor` or `filament.HasIcon`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type ShippingStatus string

const (
	AwaitingPickup ShippingStatus = "awaiting_pickup"
	Shipped        ShippingStatus = "sent"
)

func (s ShippingStatus) Label() string {
	if s == Shipped {
		return "Shipped"
	}

	return "Awaiting pickup"
}

func (s ShippingStatus) Color() filament.Color {
	if s == Shipped {
		return filament.ColorSuccess
	}

	return filament.ColorWarning
}

forms.NewToggleButtons("status").
	Options(forms.SelectOptions(AwaitingPickup, Shipped))
```

When you build the field with `forms.NewToggleButtonsFromAttribute()` [from an attribute](../resources/attributes#building-components-from-attributes), it uses the attribute's options or infers them from the bound subject's type. Settings on the component override them.

## Changing the color of option buttons

Use `Colors()` to set the [color](../schemas/primes#coloring-text) of each button. Use the option values as keys:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggleButtons("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	}).
	Colors(map[string]filament.Color{
		"draft":     filament.ColorInfo,
		"scheduled": filament.ColorWarning,
		"published": filament.ColorSuccess,
	})
```

<DynamicSetting language="go" methods="Colors()" expressions="none" />

A selected button uses its color, or `primary` if it has none. Unselected buttons are gray. A nonempty `Colors()` map replaces an enum's colors.

## Adding icons to option buttons

Use `Icons()` to show an [icon](../../../ui/docs/10-icons.md) in each button. Use the option values as keys:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggleButtons("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	}).
	Icons(map[string]string{
		"draft":     filament.HeroiconOutlinedPencil,
		"scheduled": filament.HeroiconOutlinedClock,
		"published": filament.HeroiconOutlinedCheckCircle,
	})
```

<DynamicSetting language="go" methods="Icons()" expressions="none" />

A nonempty `Icons()` map replaces an enum's icons.

To show only the icons, use `HiddenButtonLabels(true)`. Screen readers still read each option's label:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggleButtons("alignment").
	Options([][2]string{
		{"start", "Align start"},
		{"center", "Align center"},
		{"end", "Align end"},
	}).
	Icons(map[string]string{
		"start":  filament.HeroiconOutlinedBars3BottomLeft,
		"center": filament.HeroiconOutlinedBars3,
		"end":    filament.HeroiconOutlinedBars3BottomRight,
	}).
	HiddenButtonLabels(true)
```

<DynamicSetting language="go" methods="HiddenButtonLabels()" expressions="browser" />

## Adding tooltips to option buttons

Use `Tooltips()` to show a plain text tooltip on each button. Use the option values as keys:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	}).
	Tooltips(map[string]string{
		"draft":     "Set as a draft before publishing.",
		"scheduled": "Schedule publishing on a specific date.",
		"published": "Publish now.",
	})
```

<DynamicSetting language="go" methods="Tooltips()" expressions="none" />

A [disabled option](#disabling-specific-options) with a tooltip can still be focused, so the user can read why it's unavailable.

## Changing the button size

Use `Size()` to change the size of every button. The default is `filament.SizeMedium`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggleButtons("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	}).
	Size(filament.SizeSmall)
```

<DynamicSetting language="go" methods="Size()" expressions="browser" />

## Setting boolean options

Use `Boolean()` for **Yes** and **No** options in green and red, with check and cross icons. The form submits `true`, `false` or `nil` if neither option is selected. Use a `*bool` in a typed submit handler to distinguish `false` from `nil`. When reading the field in a callback or expression before submission, use `"1"` for **Yes** and `"0"` for **No**.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("feedback").
	Label("Like this post?").
	Boolean()
```

Call `Colors()` or `Icons()` after `Boolean()` to replace its colors or icons. You may customize either label with `BooleanTrueLabel()` or `BooleanFalseLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("feedback").
	Label("Like this post?").
	Boolean().
	BooleanTrueLabel("Absolutely!").
	BooleanFalseLabel("Not at all!")
```

## Positioning the options inline with each other

Use `Inline(true)` to display the buttons side by side:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("feedback").
	Label("Like this post?").
	Boolean().
	Inline(true)
```

<DynamicSetting language="go" methods="Inline()" expressions="browser" />

## Grouping option buttons

Use `Grouped(true)` to join the buttons into one compact row:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("feedback").
	Label("Like this post?").
	Boolean().
	Grouped(true)
```

<DynamicSetting language="go" methods="Grouped()" expressions="browser" />

## Filling the container's width

By default, each button is only as wide as it needs to be. Use `FullWidth(true)` to stretch the buttons across the field, whether they're stacked, inline or grouped:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("feedback").
	Label("Like this post?").
	Boolean().
	Inline(true).
	FullWidth(true)
```

<DynamicSetting language="go" methods="FullWidth()" expressions="browser" />

## Selecting multiple buttons

Use `Multiple(true)` to let the user select several options. The form submits a list of the selected values:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewToggleButtons("technologies").
	Multiple(true).
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	})
```

<DynamicSetting language="go" methods="Multiple()" expressions="none" />

To select options by default, pass a list to `Default()`, such as `Default([]string{"laravel"})`.

## Arranging options in columns

Use [`Columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint map to arrange the buttons in a responsive grid. By default, the buttons run down each column. Use `GridDirection(filament.GridDirectionRow)` to list them across each row instead:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggleButtons("technologies").
	Multiple(true).
	Options([][2]string{
		{"tailwind", "Tailwind CSS"},
		{"alpine", "Alpine.js"},
		{"laravel", "Laravel"},
		{"livewire", "Laravel Livewire"},
	}).
	Columns(filament.Columns{"md": 2}).
	GridDirection(filament.GridDirectionRow)
```

<DynamicSetting language="go" methods="GridDirection()" expressions="browser" />

Use `WithoutGridDirection()` to restore the default. Inline and grouped buttons don't use columns.

## Disabling specific options

Use `DisableOptionWhen()` to disable an option based on its `value` or plain-text `label`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewToggleButtons("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	}).
	DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		return value == "published", nil
	})
```

<DynamicSetting language="go" methods="DisableOptionWhen() MergeDisableOptionWhen()" expressions="none" />

Use `MergeDisableOptionWhen()` to add another condition instead of replacing the previous one. Pass `true` to `DisableOptionWhen()` to disable all options or `false` to clear the conditions. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates the submitted value against the currently enabled options, whatever the buttons show. Inside a callback, use `EnabledOptions(ctx)` to get their labels keyed by value, as for [radio groups](radio#disabling-specific-options).

## Preventing duplicate choices in a repeater

Use [`DisableOptionsWhenSelectedInSiblingRepeaterItems()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options chosen in other items. To clear the previous choice instead, use [`FixIndistinctState(true)`](repeater#automatically-fixing-indistinct-state). Both methods enable `Distinct()` and `Live(true)`.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewToggleButtons("role").
			Options([][2]string{{"owner", "Owner"}, {"billing", "Billing contact"}}).
			DisableOptionsWhenSelectedInSiblingRepeaterItems(),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />
