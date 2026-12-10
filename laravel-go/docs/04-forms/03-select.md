---
title: Select
---

## Introduction

The select allows the user to choose from a list of options:

```go
import "github.com/filamentphp/filament-laravel-go"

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
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("status").
	Options([]filament.SelectOption{
		filament.NewSelectOption("draft", "Draft"),
		{Value: "published", Label: "Published", Disabled: true},
	})
```

## Working out the options from the form's state

<DynamicSetting language="go" methods="Options()" expressions="browser" />

Use a callback to load options each time the form renders, such as the cities of the chosen country:

```go
import "github.com/filamentphp/filament-laravel-go"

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
> After the page loads, the values the callback reads come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.

When there are a few fixed lists to choose from, you may pass an [expression](../schemas/expressions) instead, which the browser follows as the user types, without the field it reads being live. The page holds every list the expression can return:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("city").
	Options(filament.Switch(filament.State("country"), []filament.SelectOption{},
		filament.Case("gb", []filament.SelectOption{filament.NewSelectOption("london", "London")}),
		filament.Case("fr", []filament.SelectOption{filament.NewSelectOption("paris", "Paris")}),
	))
```

## Searching the options

You may let the user filter the options by typing using the `Searchable()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("country").
	Options([]filament.SelectOption{filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")}).
	Searchable(true)
```

### Searching the server

When there are too many options to send with the page, such as the records of a large table, you may search the server as the user types using the `SearchUsing()` method. You must also use `OptionLabelUsing()`, which finds the label of a chosen value, such as the saved one:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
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

<DynamicSetting language="go" methods="SearchUsing() OptionLabelUsing()" expressions="none" />

A multiple select that searches the server accepts at most 100 values, the most it labels when it renders, since each label may query the database.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them.

## Choosing several options

You may let the user choose several options using the `Multiple()` method. The value becomes a list:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("tags").
	Multiple(true).
	Options([]filament.SelectOption{
		filament.NewSelectOption("news", "News"),
		filament.NewSelectOption("guides", "Guides"),
		filament.NewSelectOption("releases", "Releases"),
	})
```

A multiple select that is filled with `nil` holds no options, and submits an empty list.

<DynamicSetting language="go" methods="Multiple() Searchable()" expressions="browser" />

## Setting the default value

You may set the value the select starts with when the form has none using the `Default()` method. A multiple select can't have one:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("status").
	Options([]filament.SelectOption{filament.NewSelectOption("draft", "Draft"), filament.NewSelectOption("published", "Published")}).
	Default("draft")
```

<DynamicSetting language="go" methods="Default()" expressions="server" />

Multiple selects start empty and ignore default callbacks and expressions. Fill the form to supply initial multiple values.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `Placeholder()` method:

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("country").
	Placeholder("Select a country")
```

For a single select, this text appears in the select button. For a multiple select, it appears in the inline input only while no options are chosen and the input is empty. Empty text removes it. It does not set the placeholder of a single select's separate search input; use [`SearchPlaceholder()`](#customizing-the-messages) for that.

## Clearing the value

The user can clear a single select back to nothing chosen with the button beside its value. You may remove the button using the `Clearable()` method:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("status").
	Options([]filament.SelectOption{filament.NewSelectOption("draft", "Draft"), filament.NewSelectOption("published", "Published")}).
	Clearable(false)
```

Clearing is separate from [`Required()`](overview#validating-fields): a required select that the user clears fails validation when the form submits. A multiple select ignores `Clearable()`, since each chosen option has its own remove button.

<DynamicSetting language="go" methods="Clearable()" expressions="browser" />

## Customizing the messages

You may replace the select's messages and search input placeholder, such as to translate them, using these methods:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("status").
	NoOptionsMessage("No statuses yet.").
	NoSearchResultsMessage("No matching statuses.").
	SearchPrompt("Start typing a status.").
	SearchingMessage("Looking for statuses…").
	SearchFailedMessage("The statuses didn't load.").
	SearchPlaceholder("Find a status")
```

Messages appear in the open options panel, outside the input. Each setting describes a different state:

| Method | When the text appears | Default |
| --- | --- | --- |
| `NoOptionsMessage()` | A local select has no options and no search text. | `No options available.` |
| `NoSearchResultsMessage()` | A nonempty search has no matching options, for either local or server search. | `No options match your search.` |
| `SearchPrompt()` | A select that searches the server has an empty search input, both before typing and after clearing the search. | `Start typing to search.` |
| `SearchingMessage()` | A server search is loading. | `Searching…` |
| `SearchFailedMessage()` | A server search failed. | `The search failed. Try again.` |
| `SearchResultsMessage()` | A server search has results; the status announces their count. See [counting search results](#counting-search-results). | `1 result` or `:count results` |

The search prompt is a panel message for both single and multiple selects. It is independent of whether an option is chosen. An empty search does not call the server; clearing the search removes the previous results and restores the prompt without clearing the chosen value.

`SearchPlaceholder()` instead sets the hint inside a single select's empty search input, which appears in its open panel when local or server search is enabled. It defaults to `Search…` and disappears as the user types. A remote single select can show this placeholder and the search prompt at the same time. A local select does not use `SearchPrompt()`.

<DynamicSetting language="go" methods="NoOptionsMessage() NoSearchResultsMessage() SearchPrompt() SearchingMessage() SearchFailedMessage() SearchPlaceholder()" expressions="browser" />

You may also replace the accessible labels of the search field, of the button that removes a chosen option from a multiple select, and of the clear button. `:label` is the field's label, or the option's in `RemoveOptionActionLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("status").
	Searchable(true).
	SearchInputLabel("Find :label").
	ClearActionLabel("Empty :label")
```

`SearchPlaceholder()` and `SearchInputLabel()` apply only to a single select. A multiple select searches in its inline input beside the chosen options, uses the field's label as its accessible name, and uses [`Placeholder()`](#setting-a-placeholder) when no options are chosen. It ignores `SearchPlaceholder()` and `SearchInputLabel()`. Use `RemoveOptionActionLabel()` to label its remove buttons:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("tags").
	Multiple(true).
	RemoveOptionActionLabel("Drop :label")
```

<DynamicSetting language="go" methods="SearchInputLabel() ClearActionLabel() RemoveOptionActionLabel()" expressions="browser" />

Empty text restores the English fallback for messages, the search placeholder and accessible labels. This differs from `Placeholder()`, where empty text removes the hint.

### Counting search results

A select that searches the server announces a positive result count. The `SearchResultsMessage()` method takes translated forms for the language's Unicode cardinal plural categories (`zero`, `one`, `two`, `few`, `many` and `other`), with `:count` as the localized number. Include `other` in every nonempty map:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewSelect("owner").
	SearchResultsMessage(map[string]string{
		"locale": "pl",
		"one": ":count wynik",
		"few": ":count wyniki",
		"many": ":count wyników",
		"other": ":count wyniku",
	})
```

The optional `locale` entry names the language of these forms, including when your translator falls back to another language. Without it, or when it is empty, the browser uses `<html lang>`, then `en` if the page has no language. Use tags such as `en-GB`; underscore-separated tags such as `en_GB` are also accepted. Invalid or unsupported locales use `other` and unformatted digits rather than the browser's default language.

<DynamicSetting language="go" methods="SearchResultsMessage()" expressions="browser" />

The browser selects a form using [`Intl.PluralRules`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/PluralRules) and formats `:count` with `Intl.NumberFormat`. The category names describe grammar, not exact values: French puts 0 in `one`, while Chinese uses only `other`. Empty searches show `NoSearchResultsMessage()`, not the `zero` form.

Filament does not load translation catalogs or require a translation library. Supply strings and maps from your application's chosen translator, retaining `locale` when a map comes from a fallback language. Laravel for Go currently has no first-party catalog translator; you can supply the text directly or use an application or community translator. Pipe-separated plural strings and interval rules are not converted to category maps.

The panel rejects a fixed map with an unknown key, or a nonempty map without `other`, when the app starts. Maps returned by callbacks or expressions should also include `other`; if neither the chosen category nor `other` is available, the browser uses the English fallback with English number formatting and plural rules.

Empty scalar text or an empty map keeps the English fallback. A selected plural form set to `""` stays empty; it does not fall through to `other` or English.
