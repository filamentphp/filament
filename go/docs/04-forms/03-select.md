---
title: Select
---

## Introduction

The select allows the user to choose from a list of options:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("status").
	Options([]filament.SelectOption{
		filament.NewSelectOption("draft", "Draft"),
		filament.NewSelectOption("reviewing", "Reviewing"),
		filament.NewSelectOption("published", "Published"),
	})
```

Each option is a value the form submits and a label the user sees. A submitted value must be one of the enabled options. An empty select submits `null`.

## Disabling an option

You may show an option without letting the user choose it by setting its `Disabled` field. The form rejects it too:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("status").
	Options([]filament.SelectOption{
		filament.NewSelectOption("draft", "Draft"),
		{Value: "published", Label: "Published", Disabled: true},
	})
```

## Working out the options from the form's state

The `Options()` method also takes a callback, which loads the options each time the form renders, such as the cities of the chosen country:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("city").
	Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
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

When there are a few fixed lists to choose from, you may pass a [condition](../schemas/overview#working-out-settings-from-the-forms-state) instead, which the browser follows as the user types, without the field it reads being live. The page holds every list the condition can return:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("city").
	Options(filament.Switch(filament.State("country"), []filament.SelectOption{},
		filament.Case("gb", []filament.SelectOption{filament.NewSelectOption("london", "London")}),
		filament.Case("fr", []filament.SelectOption{filament.NewSelectOption("paris", "Paris")}),
	))
```

## Searching the options

You may let the user filter the options by typing using the `Searchable()` method:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("country").
	Options([]filament.SelectOption{filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")}).
	Searchable(true)
```

### Searching the server

When there are too many options to send with the page, such as the records of a large table, you may search the server as the user types using the `SearchUsing()` method. You must also use `OptionLabelUsing()`, which finds the label of a chosen value, such as the saved one:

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
	SearchUsing(func(_ *filament.Context, search string) ([]filament.SelectOption, error) {
		var matches []filament.SelectOption
		for _, person := range people {
			if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
				matches = append(matches, person)
			}
		}

		return matches, nil
	}).
	OptionLabelUsing(func(_ *filament.Context, id string) (string, bool, error) {
		for _, person := range people {
			if person.Value == id {
				return person.Label, true, nil
			}
		}

		return "", false, nil
	})
```

`OptionLabelUsing()` returning `false` means the value is invalid, so this callback is the select's validation: it must only accept the values that `SearchUsing()` can return to this user. Without it, the panel reports the select when the app starts.

A multiple select that searches the server accepts at most 100 values, the most it labels when it renders, since each label may query the database.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user from the request in `ctx` before querying with them.

## Choosing several options

You may let the user choose several options using the `Multiple()` method. The value becomes a list:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("tags").
	Multiple(true).
	Options([]filament.SelectOption{
		filament.NewSelectOption("news", "News"),
		filament.NewSelectOption("guides", "Guides"),
		filament.NewSelectOption("releases", "Releases"),
	})
```

A multiple select that is filled with `nil` holds no options, and submits an empty list.

The `Multiple()` and `Searchable()` methods also take a callback, which works out the value each time the form renders, such as from the user's permissions, or a [condition](../schemas/overview#working-out-settings-from-the-forms-state).

## Setting the default value

You may set the value the select starts with when the form has none using the `Default()` method. A multiple select can't have one:

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("status").
	Options([]filament.SelectOption{filament.NewSelectOption("draft", "Draft"), filament.NewSelectOption("published", "Published")}).
	Default("draft")
```

The `Default()` method also takes a callback, which works out the value when the field needs one, or a [condition](../schemas/overview#working-out-settings-from-the-forms-state), which the server evaluates then.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `Placeholder()` method, which also takes a callback or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

```go
import "github.com/filamentphp/filament-go"

filament.NewSelect("country").
	Placeholder("Select a country")
```

## Filling a select with numbers

A filled number or boolean becomes the text the select submits for it, so a record's integer ID fills the select and finds its option's label.
