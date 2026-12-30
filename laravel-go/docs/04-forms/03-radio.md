---
title: Radio
---

## Introduction

A radio group lets the user choose one option from a list. Pass the values and their labels to `Options()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	})
```

<DynamicSetting language="go" methods="Options()" expressions="browser" />

The form submits `nil` when nothing is selected. Use `Required(true)` to require a choice.

You may also pass `[]forms.SelectOption` to use [HTML labels](select#using-html-in-option-labels) or [expressions](select#changing-the-options-in-the-browser). Radio options cannot be grouped. Option values must be nonempty strings once converted to text.

## Using typed values

As with [select fields](select#using-typed-values), use `forms.NewSelectOption()` in a fixed list or callback to submit integers, booleans or values of named types. Before submission, validation rules, callbacks and expressions read the value as text.

String pairs and options from expressions submit strings.

Choosing **Normal** submits the integer `0`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("priority").
	Options([]forms.SelectOption{
		forms.NewSelectOption(0, "Normal"),
		forms.NewSelectOption(1, "High"),
	})
```

To select **Normal** by default, use `Default("0")`. A default of `false` selects the option with value `"false"`, or `"0"` when using the [`Boolean()` shortcut](#setting-boolean-options).

## Setting option descriptions

An [enum](../resources/enums#using-an-enum-for-options) can supply both labels and descriptions. A nonempty `Descriptions()` map replaces the enum's descriptions.

Use `Descriptions()` to show supporting text below each label. Use the option values as keys:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"scheduled", "Scheduled"},
		{"published", "Published"},
	}).
	Descriptions(map[string]string{
		"draft":     "Only visible to editors.",
		"scheduled": "Visible from the publication date.",
		"published": "Visible to everyone.",
	})
```

<DynamicSetting language="go" methods="Descriptions()" expressions="browser" />

Inside a callback, use `radio.Description(ctx, "draft")` to read an option's description or `radio.HasDescription(ctx, "draft")` to check for one. Both methods return the result and an error. The description is a `string`, a `filament.HTMLString` or `nil` if absent.

### Using HTML in option descriptions

To format descriptions, pass a `map[string]filament.HTMLString`. Escape user input before including it in HTML.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRadio("status").
	Options([][2]string{{"draft", "Draft"}, {"published", "Published"}}).
	Descriptions(map[string]filament.HTMLString{
		"draft": "Only visible to <strong>editors</strong>.",
	})
```

## Displaying options as cards

Use `Cards(true)` to give each option its own selectable card:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("changes").
	Options([][2]string{{"mine", "Keep my changes"}, {"saved", "Use the saved version"}}).
	Cards(true)
```

<DynamicSetting language="go" methods="Cards()" expressions="browser" />

## Positioning the options inline with each other

Use `Inline(true)` to display the options side by side:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("feedback").
	Label("Like this post?").
	Boolean().
	Inline(true)
```

<DynamicSetting language="go" methods="Inline()" expressions="browser" />

## Arranging options in columns

Use [`Columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint map to arrange options in a responsive grid. By default, the options run down each column. Use `GridDirection(filament.GridDirectionRow)` to list them across each row instead:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRadio("delivery").
	Options([][2]string{
		{"pickup", "Pickup"},
		{"standard", "Standard"},
		{"express", "Express"},
		{"overnight", "Overnight"},
	}).
	Columns(filament.Columns{"md": 2, "xl": 4}).
	GridDirection(filament.GridDirectionRow)
```

<DynamicSetting language="go" methods="GridDirection()" expressions="browser" />

Use `WithoutGridDirection()` to restore the default. `Inline(true)` takes precedence over the grid.

## Disabling specific options

Use `DisableOptionWhen()` to disable an option based on its `value` or plain-text `label`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRadio("status").
	Options([][2]string{{"draft", "Draft"}, {"published", "Published"}}).
	DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		return value == "published", nil
	})
```

<DynamicSetting language="go" methods="DisableOptionWhen() MergeDisableOptionWhen()" expressions="none" />

Use `MergeDisableOptionWhen()` to add another condition instead of replacing the previous one. Pass `true` to `DisableOptionWhen()` to disable all options or `false` to clear the conditions.

When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates the submitted value against the currently enabled options. Inside a callback, use `EnabledOptions(ctx)` to get their labels keyed by value:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

var delivery = forms.NewRadio("delivery").
	Options([][2]string{{"pickup", "Pickup"}, {"standard", "Standard"}})

delivery.HelperText(func(ctx *filament.Context) (string, error) {
	options, err := delivery.EnabledOptions(ctx)
	if err != nil {
		return "", err
	}

	return fmt.Sprintf("%d delivery methods available.", len(options)), nil
})
```

## Setting boolean options

Use `Boolean()` for **Yes** and **No** options. The form submits `true`, `false` or `nil` if neither option is selected. Use a `*bool` in a typed submit handler to distinguish `false` from `nil`.

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("notify").
	Boolean()
```

When reading the field in a callback or expression before submission, use `"1"` for **Yes** and `"0"` for **No**. You may customize either label with `BooleanTrueLabel()` or `BooleanFalseLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewRadio("notify").
	Boolean().
	BooleanTrueLabel("Send a notification").
	BooleanFalseLabel("Skip notification")
```

## Preventing duplicate choices in a repeater

Use [`DisableOptionsWhenSelectedInSiblingRepeaterItems()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options chosen in other items. To clear the previous choice instead, use [`FixIndistinctState(true)`](repeater#automatically-fixing-indistinct-state). Both methods enable `Distinct()` and `Live(true)`.

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewRepeater("members").
	Schema([]filament.Component{
		forms.NewRadio("role").
			Options([][2]string{{"owner", "Owner"}, {"billing", "Billing contact"}}).
			DisableOptionsWhenSelectedInSiblingRepeaterItems(),
	})
```

<DynamicSetting language="go" methods="FixIndistinctState()" expressions="none" />
