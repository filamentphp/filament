---
title: Select
---

## Introduction

The select allows the user to choose from a list of options:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("status").
	Options([]filamentlaravel.SelectOption{
		filamentlaravel.NewSelectOption("draft", "Draft"),
		filamentlaravel.NewSelectOption("reviewing", "Reviewing"),
		filamentlaravel.NewSelectOption("published", "Published"),
	})
```

Each option is a value the form submits and a label the user sees. A submitted value must be one of the enabled options. An empty select submits `null`.

## Disabling an option

You may show an option without letting the user choose it by setting its `Disabled` field. The form rejects it too:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("status").
	Options([]filamentlaravel.SelectOption{
		filamentlaravel.NewSelectOption("draft", "Draft"),
		{Value: "published", Label: "Published", Disabled: true},
	})
```

## Working out the options from the form's state

The `Options()` method also takes a callback, which loads the options each time the form renders, such as the cities of the chosen country:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("city").
	Options(func(ctx *filamentlaravel.Context) ([]filamentlaravel.SelectOption, error) {
		cities := map[string][]string{
			"gb": {"Edinburgh", "London", "Manchester"},
			"fr": {"Lyon", "Marseille", "Paris"},
		}[ctx.String("country")]

		options := make([]filamentlaravel.SelectOption, 0, len(cities))
		for _, city := range cities {
			options = append(options, filamentlaravel.NewSelectOption(city, city))
		}

		return options, nil
	})
```

Make each field it reads [`Live()`](live-updates), so the options follow it as the user changes it. When the new options don't include a chosen value, the select drops it.

> [!WARNING]
> After the page loads, the values the callback reads come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.

When there are a few fixed lists to choose from, you may pass an [expression](../schemas/expressions) instead, which the browser follows as the user types, without the field it reads being live. The page holds every list the expression can return:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("city").
	Options(filamentlaravel.Switch(filamentlaravel.State("country"), []filamentlaravel.SelectOption{},
		filamentlaravel.Case("gb", []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("london", "London")}),
		filamentlaravel.Case("fr", []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("paris", "Paris")}),
	))
```

## Searching the options

You may let the user filter the options by typing using the `Searchable()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("country").
	Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("fr", "France"), filamentlaravel.NewSelectOption("gb", "United Kingdom")}).
	Searchable(true)
```

### Searching the server

When there are too many options to send with the page, such as the records of a large table, you may search the server as the user types using the `SearchUsing()` method. You must also use `OptionLabelUsing()`, which finds the label of a chosen value, such as the saved one:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
)

var people = []filamentlaravel.SelectOption{
	filamentlaravel.NewSelectOption("1", "Ada Lovelace"),
	filamentlaravel.NewSelectOption("2", "Alan Turing"),
}

filamentlaravel.NewSelect("owner").
	SearchUsing(func(_ *filamentlaravel.Context, search string) ([]filamentlaravel.SelectOption, error) {
		var matches []filamentlaravel.SelectOption
		for _, person := range people {
			if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
				matches = append(matches, person)
			}
		}

		return matches, nil
	}).
	OptionLabelUsing(func(_ *filamentlaravel.Context, id string) (string, bool, error) {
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
> The search and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them.

## Choosing several options

You may let the user choose several options using the `Multiple()` method. The value becomes a list:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("tags").
	Multiple(true).
	Options([]filamentlaravel.SelectOption{
		filamentlaravel.NewSelectOption("news", "News"),
		filamentlaravel.NewSelectOption("guides", "Guides"),
		filamentlaravel.NewSelectOption("releases", "Releases"),
	})
```

A multiple select that is filled with `nil` holds no options, and submits an empty list.

The `Multiple()` and `Searchable()` methods also take a callback, which works out the value each time the form renders, such as from the user's permissions, or an [expression](../schemas/expressions).

## Setting the default value

You may set the value the select starts with when the form has none using the `Default()` method. A multiple select can't have one:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("status").
	Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("draft", "Draft"), filamentlaravel.NewSelectOption("published", "Published")}).
	Default("draft")
```

The `Default()` method also takes a callback, which works out the value when the field needs one, or an [expression](../schemas/expressions), which the server evaluates then.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `Placeholder()` method, which also takes a callback or an [expression](../schemas/expressions):

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("country").
	Placeholder("Select a country")
```

## Clearing the value

The user can clear a single select back to nothing chosen with the button beside its value. You may remove the button using the `Clearable()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("status").
	Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("draft", "Draft"), filamentlaravel.NewSelectOption("published", "Published")}).
	Clearable(false)
```

Clearing is separate from [`Required()`](overview#validating-fields): a required select that the user clears fails validation when the form submits. A multiple select ignores `Clearable()`, since each chosen option has its own remove button. The `Clearable()` method also takes a callback or an [expression](../schemas/expressions).

## Customizing the messages

You may replace the select's messages, such as to translate them, using these methods:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("status").
	NoOptionsMessage("No statuses yet.").
	NoSearchResultsMessage("No matching statuses.").
	SearchPrompt("Start typing a status.").
	SearchingMessage("Looking for statuses…").
	SearchFailedMessage("The statuses didn't load.").
	SearchPlaceholder("Find a status")
```

`NoOptionsMessage()` shows when the select has no options, and `NoSearchResultsMessage()` when none match the search. The search prompt, searching and failed messages belong to a select that [searches the server](#searching-the-server).

You may also replace the accessible labels of the search field, of the button that removes a chosen option from a multiple select, and of the clear button. `:label` is the field's label, or the option's in `RemoveOptionLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("status").
	Searchable(true).
	SearchLabel("Find :label").
	ClearLabel("Empty :label")
```

The search field's placeholder and label belong to a single select; a multiple select searches in its own input, where the user types beside the chosen options:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("tags").
	Multiple(true).
	RemoveOptionLabel("Drop :label")
```

### Counting search results

A select that searches the server announces how many results it found. The `SearchResultsMessage()` method takes a form for each plural category the language uses (`zero`, `one`, `two`, `few`, `many` and `other`), with `:count` as the number. The browser picks the form for the page's language, then `other`, which every message needs:

```go
import "github.com/filamentphp/filament-laravel-go"

filamentlaravel.NewSelect("owner").
	SearchResultsMessage(map[string]string{"one": ":count wynik", "few": ":count wyniki", "other": ":count wyników"})
```

The panel rejects a fixed map with an unknown category, or a nonempty map without `other`, when the app starts. Maps returned by callbacks or expressions should also include `other`; if neither the chosen category nor `other` is available, the browser uses the English fallback.

Each message and label also takes a callback, such as one that translates it for the user's locale, or an [expression](../schemas/expressions). An empty text, or an empty map, keeps the English one.
