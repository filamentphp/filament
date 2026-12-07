---
title: Select
---

## Introduction

The select allows the user to choose from a list of options:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("status").
	WithOptions(
		filament.NewSelectOption("draft", "Draft"),
		filament.NewSelectOption("reviewing", "Reviewing"),
		filament.NewSelectOption("published", "Published"),
	)
```

Each option is a value the form submits and a label the user sees. A submitted value must be one of the enabled options. An empty select submits `null`.

## Disabling an option

You may show an option without letting the user choose it by setting its `Disabled` field. The form rejects it too:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("status").
	WithOptions(
		filament.NewSelectOption("draft", "Draft"),
		filament.SelectOption{Value: "published", Label: "Published", Disabled: true},
	)
```

## Working out the options from the form's state

As well as fixed options, the `WithOptions()` method has a `WithOptionsUsing()` twin, which takes a callback to load the options each time the form renders, such as the cities of the chosen country:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("city").
	WithOptionsUsing(func(ctx *filament.Context) ([]filament.SelectOption, error) {
		cities := map[string][]string{
			"gb": {"Edinburgh", "London", "Manchester"},
			"fr": {"Lyon", "Marseille", "Paris"},
		}[ctx.String("country")]

		options := make([]filament.SelectOption, 0, len(cities))
		for _, city := range cities {
			options = append(options, filament.NewSelectOption(city, city))
		}

		return options, nil
	})
```

Make each field it reads [`Live()`](live-updates), so the options follow it as the user changes it. When the new options don't include a chosen value, the select drops it.

> [!WARNING]
> After the page loads, the values the callback reads come from the browser unvalidated, so authorize the user from the request in `ctx` before querying with them.

## Searching the options

You may let the user filter the options by typing using the `Searchable()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("country").
	WithOptions(filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")).
	Searchable()
```

### Searching the server

When there are too many options to send with the page, such as the records of a large table, you may search the server as the user types using the `WithSearchUsing()` method. You must also use `WithOptionLabelUsing()`, which finds the label of a chosen value, such as the saved one:

```go
import (
	"strings"

	"github.com/filamentphp/filament-go"
)

var people = []filament.SelectOption{
	filament.NewSelectOption("1", "Ada Lovelace"),
	filament.NewSelectOption("2", "Alan Turing"),
}

filament.NewSelect("owner").
	WithSearchUsing(func(_ *filament.Context, search string) ([]filament.SelectOption, error) {
		var matches []filament.SelectOption
		for _, person := range people {
			if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
				matches = append(matches, person)
			}
		}

		return matches, nil
	}).
	WithOptionLabelUsing(func(_ *filament.Context, id string) (string, bool, error) {
		for _, person := range people {
			if person.Value == id {
				return person.Label, true, nil
			}
		}

		return "", false, nil
	})
```

`WithOptionLabelUsing()` returning `false` means the value is invalid, so this callback is the select's validation: it must only accept the values that `WithSearchUsing()` can return to this user. Without it, the panel reports the select when the app starts.

A multiple select that searches the server accepts at most 100 values, the most it labels when it renders, since each label may query the database.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user from the request in `ctx` before querying with them.

## Choosing several options

You may let the user choose several options using the `Multiple()` method. The value becomes a list:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("tags").
	Multiple().
	WithOptions(
		filament.NewSelectOption("news", "News"),
		filament.NewSelectOption("guides", "Guides"),
		filament.NewSelectOption("releases", "Releases"),
	)
```

A multiple select that is filled with `nil` holds no options, and submits an empty list.

As well as a fixed value, the `Multiple()` method has a `WithMultipleUsing()` twin, and the `Searchable()` method a `WithSearchableUsing()` twin, which take a callback to work out the value each time the form renders, such as from the user's permissions.

## Setting the default value

You may set the value the select starts with when the form has none using the `WithDefault()` method. A multiple select can't have one:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("status").
	WithOptions(filament.NewSelectOption("draft", "Draft"), filament.NewSelectOption("published", "Published")).
	WithDefault("draft")
```

As well as a fixed value, the `WithDefault()` method has a `WithDefaultUsing()` twin, which takes a callback to work out the value when the field needs one.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `WithPlaceholder()` method, with its `WithPlaceholderUsing()` twin:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("country").
	WithPlaceholder("Select a country")
```

## Filling a select with numbers

A filled number or boolean becomes the text the select submits for it, so a record's integer ID fills the select and finds its option's label.
