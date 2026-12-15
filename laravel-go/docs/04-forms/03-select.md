---
title: Select
---

## Introduction

The select allows the user to choose from a list of options:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([]forms.SelectOption{
		forms.NewSelectOption("draft", "Draft"),
		forms.NewSelectOption("reviewing", "Reviewing"),
		forms.NewSelectOption("published", "Published"),
	})
```

Each option is a value the form submits and a label the user sees. A submitted value must be one of the enabled options. An empty select submits `null`.

## Disabling an option

You may show an option without letting the user choose it by setting its `Disabled` field. The form rejects it too:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([]forms.SelectOption{
		forms.NewSelectOption("draft", "Draft"),
		{Value: "published", Label: "Published", Disabled: true},
	})
```

To apply one rule across the list, use `DisableOptionWhen()`. The callback receives scoped context and the option's exact string value and label:

<DynamicSetting language="go" methods="DisableOptionWhen()" expressions="none" />

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("status").
	Options([]forms.SelectOption{
		forms.NewSelectOption("draft", "Draft"),
		forms.NewSelectOption("published", "Published"),
	}).
	DisableOptionWhen(func(ctx *filament.Context, value, label string) (bool, error) {
		return value == "published" && ctx.String("reviewed") != "yes", nil
	})
```

The callback cannot re-enable an option with `Disabled: true`; those options skip the callback. It applies to local options, server search results and resolved selections. Each call receives isolated state, and errors fail the request. Calling `DisableOptionWhen()` again replaces the callback; pass `nil` to remove it.

Make each field it reads `Live(true)`. While a predicate is configured, an options expression resolves only on the server, so its dependencies also need live requests. The server checks eligibility again on submission with the current scope. A selected option that becomes disabled keeps its label and value so the user can clear or remove it, but cannot be submitted. Another editable field is not an authorization boundary; use the request's authenticated user and authorized records for access decisions.

Keep database queries outside this per-option callback. It does not reduce how many options Filament loads or sends to the browser.

## Working out the options from the form's state

<DynamicSetting language="go" methods="Options()" expressions="browser" />

Use a callback to load options each time the form renders, such as the cities of the chosen country:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("city").
	Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
		cities := map[string][]string{
			"gb": {"Edinburgh", "London", "Manchester"},
			"fr": {"Lyon", "Marseille", "Paris"},
		}[ctx.String("country")]

		options := make([]forms.SelectOption, 0, len(cities))

		for _, city := range cities {
			options = append(options, forms.NewSelectOption(city, city))
		}

		return options, nil
	})
```

Make each field it reads [live](live-updates) with `Live(true)` so the options update when it changes. An editable local select drops choices missing from the new options. A disabled select keeps its value. A [server search](#searching-the-server) also keeps choices outside the initial options, since that list is only a starting point.

> [!WARNING]
> After the page loads, the values the callback reads come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.

When there are a few fixed lists to choose from, you may pass an [expression](../schemas/expressions) instead, which the browser follows as the user types, without the field it reads being live. The page holds every list the expression can return:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("city").
	Options(filament.Switch(filament.State("country"), []forms.SelectOption{},
		filament.Case("gb", []forms.SelectOption{forms.NewSelectOption("london", "London")}),
		filament.Case("fr", []forms.SelectOption{forms.NewSelectOption("paris", "Paris")}),
	))
```

## Searching the options

You may let the user filter the options by typing using the `Searchable()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("country").
	Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("gb", "United Kingdom")}).
	Searchable(true)
```

By default, matching follows the user's language, ignoring case and accents that the language treats as equivalent. Use `CaseSensitiveSearch()` when case distinguishes options, such as codes:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("currency").
	Options([]forms.SelectOption{forms.NewSelectOption("usd", "USD"), forms.NewSelectOption("usd-legacy", "usd")}).
	Searchable(true).
	CaseSensitiveSearch(true)
```

<DynamicSetting language="go" methods="CaseSensitiveSearch()" expressions="browser" />

It applies to options the browser filters. A [server search](#searching-the-server) matches in its own callback, so make that query case-sensitive or not yourself.

### Limiting the shown options

`OptionsLimit()` shows at most that many matching options while the user can filter the list, as a searchable or multiple select. It narrows the list as the user types, so long lists stay quick to scan:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("country").
	Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("gb", "United Kingdom")}).
	Searchable(true).
	OptionsLimit(20)
```

<DynamicSetting language="go" methods="OptionsLimit()" expressions="browser" />

The limit only changes what the list shows. Every option still reaches the browser, chosen values keep their labels when they fall outside the limit, and submission accepts any enabled option. It does not limit what a search callback returns: bound that query yourself. `0`, the default, shows every match. A fixed negative limit is reported when the panel starts.

### Searching the server

When there are too many options to send with the page, use `SearchOptionsUsing()` to search as the user types. You may use `Options()` to show a few initial choices before they type. You must also use `ResolveOptionsUsing()` to return canonical options for chosen IDs, including values loaded by the form:

```go
import (
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

var people = []forms.SelectOption{
	forms.NewSelectOption("1", "Ada Lovelace"),
	forms.NewSelectOption("2", "Alan Turing"),
}

forms.NewSelect("owner").
	Options(people[:1]).
	SearchOptionsUsing(func(_ *filament.Context, search string) ([]forms.SelectOption, error) {
		var matches []forms.SelectOption

		for _, person := range people {
			if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
				matches = append(matches, person)
			}
		}

		return matches, nil
	}).
	ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
		var matches []forms.SelectOption

		for _, person := range people {
			if slices.Contains(values, person.Value) {
				matches = append(matches, person)
			}
		}

		return matches, nil
	})
```

The resolver receives exact string IDs as a slice, even for a single select. Return canonical options using the same authorization scope as the search. Include explicit disabled flags where applicable, and omit unknown or unauthorized IDs. The resolver runs once per nonempty batch, allowing one scoped database query. An empty selection needs no lookup. It runs again on submission; Filament does not reuse an earlier search or render result for validation. Both callbacks must be configured together.

<DynamicSetting language="go" methods="SearchOptionsUsing() ResolveOptionsUsing()" expressions="none" />

Return options in any order; Filament preserves selected order and matches exact IDs, so `"01"` differs from `"1"`. Unrequested options are ignored, identical duplicates are merged, and conflicting results for one ID fail the request. Missing options display their raw ID, and disabled options keep their label, but neither can be submitted. Callback errors fail the request rather than treating an option as missing.

Remote selects always allow searching. They resolve at most 100 unique chosen IDs per render. Submission rejects wrong shapes, repeated IDs and more than 100 remote values before calling the resolver. Neither initial options nor search results determine which values are valid: the resolver must return canonical eligibility, or use `DisableOptionWhen()` for the shared rule.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them. Bound search queries in your application; Filament does not add a result limit.

#### Showing initial options

In the example above, `Options(people[:1])` shows the first person while the search is empty. You may also use a callback or an expression, just as for local options. Keep the list small and use the same authorization scope as the search and resolver.

Typing replaces the initial options with the results from `SearchOptionsUsing()`. Rendering the select and clearing the search don't call the search callback. If you omit `Options()`, the select shows the search prompt until the user types.

#### Changing the search debounce

A select that searches the server waits until typing pauses for 300 milliseconds before it sends a search. Use `SearchDebounce()` to set a delay of zero or at least one millisecond:

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go/forms"
)

forms.NewSelect("owner").
	SearchDebounce(500 * time.Millisecond)
```

<DynamicSetting language="go" methods="SearchDebounce()" expressions="none" />

A longer delay sends fewer requests; a shorter one shows results sooner. `0` searches after every keystroke. The browser reads the delay when the select first renders, so a callback's later results apply only after the page loads again. Each new search cancels the one still loading, and the list keeps only the latest results. A failed search shows [`SearchFailedMessage()`](#customizing-the-messages).

## Choosing several options

You may let the user choose several options using the `Multiple()` method. The value becomes a list:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("tags").
	Multiple(true).
	Options([]forms.SelectOption{
		forms.NewSelectOption("news", "News"),
		forms.NewSelectOption("guides", "Guides"),
		forms.NewSelectOption("releases", "Releases"),
	})
```

A multiple select that is filled with `nil` holds no options, and submits an empty list.

<DynamicSetting language="go" methods="Multiple() Searchable()" expressions="browser" />

### Limiting how many options are chosen

You may require a multiple select to hold at least or at most a number of options using the `MinItems()` and `MaxItems()` methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("tags").
	Multiple(true).
	Options([]forms.SelectOption{
		forms.NewSelectOption("news", "News"),
		forms.NewSelectOption("guides", "Guides"),
		forms.NewSelectOption("releases", "Releases"),
	}).
	MinItems(1).
	MaxItems(2)
```

<DynamicSetting language="go" methods="MinItems() MaxItems()" expressions="browser" />

Once the user chooses `MaxItems()` options, the others can't be chosen until they remove one, and the list shows "Only :count can be selected." You may change that text using the `MaxItemsMessage()` method, in which `:count` is the maximum. The server checks both limits on submit whatever the browser sends. An empty selection fails `MinItems()` even when the field isn't [required](overview#validating-fields). `0` sets no limit, and a fixed negative limit or a fixed minimum above a fixed maximum is reported when the panel starts. A single select ignores both limits.

<DynamicSetting language="go" methods="MaxItemsMessage()" expressions="browser" />

The failures use the `min_items` and `max_items` messages, which you may replace using [`ValidationMessages()`](overview#changing-built-in-validation-messages), with `:min` and `:max` for the limits.

These limits validate the user's choice. They aren't the [`MaxItemsForProcessing()`](repeater#limiting-processed-items) a field with items has, which bounds the work a request may cause, and they don't raise the 100 values a [select that searches the server](#searching-the-server) accepts.

## Setting the default value

Use `Default("draft")` for one choice:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("published", "Published")}).
	Default("draft")
```

For a multiple select, pass an ordered slice of option values:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("tags").
	Multiple(true).
	Options([]forms.SelectOption{
		forms.NewSelectOption("news", "News"),
		forms.NewSelectOption("guides", "Guides"),
	}).
	Default([]string{"guides", "news"})
```

<DynamicSetting language="go" methods="Default()" expressions="server" />

A callback can return `([]string, error)`. Filament applies defaults only to missing values, including in new repeater items and fields added by a schema callback. Fill with `nil` or an empty slice to start empty.

A single select takes the first choice. A multiple select wraps a single value in a list and keeps the first occurrence of each choice. Re-rendering or switching modes won't restore choices the user removed.

An empty string default selects nothing. `FillUsing()` receives the raw default or loaded value, including `""` or `nil`. With neither, a multiple select passes an empty list.

Submitted defaults must match enabled options, including those returned by `ResolveOptionsUsing()`.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `Placeholder()` method:

<DynamicSetting language="go" methods="Placeholder()" expressions="browser" />

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("country").
	Placeholder("Select a country")
```

For a single select, this text appears in the select button. For a multiple select, it appears in the inline input only while no options are chosen and the input is empty. Empty text removes it. It does not set the placeholder of a single select's separate search input; use [`SearchPlaceholder()`](#customizing-the-messages) for that.

## Clearing the value

The user can clear a single select back to nothing chosen with the button beside its value. You may remove the button using the `Clearable()` method:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("published", "Published")}).
	Clearable(false)
```

Clearing is separate from [`Required()`](overview#validating-fields): a required select that the user clears fails validation when the form submits. A multiple select ignores `Clearable()`, since each chosen option has its own remove button.

<DynamicSetting language="go" methods="Clearable()" expressions="browser" />

## Customizing the messages

You may replace the select's messages and search input placeholder, such as to translate them, using these methods:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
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
| `SearchPrompt()` | A remote select has an empty search input and no initial options. | `Start typing to search.` |
| `SearchingMessage()` | A server search is loading. | `Searching…` |
| `SearchFailedMessage()` | A server search failed. | `The search failed. Try again.` |
| `SearchResultsMessage()` | A server search has results; the status announces their count. See [counting search results](#counting-search-results). | `1 result` or `:count results` |

Clearing the search restores the initial options or, if there are none, the search prompt. It makes no new request and keeps the chosen values in both single and multiple selects.

`SearchPlaceholder()` instead sets the hint inside a single select's empty search input, which appears in its open panel when local or server search is enabled. It defaults to `Search…` and disappears as the user types. A remote single select can show this placeholder and the search prompt at the same time. A local select does not use `SearchPrompt()`.

<DynamicSetting language="go" methods="NoOptionsMessage() NoSearchResultsMessage() SearchPrompt() SearchingMessage() SearchFailedMessage() SearchPlaceholder()" expressions="browser" />

You may also replace the accessible labels of the search field, of the button that removes a chosen option from a multiple select, and of the clear button. `:label` is the field's label, or the option's in `RemoveOptionActionLabel()`:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("status").
	Searchable(true).
	SearchInputLabel("Find :label").
	ClearActionLabel("Empty :label")
```

`SearchPlaceholder()` and `SearchInputLabel()` apply only to a single select. A multiple select searches in its inline input beside the chosen options, uses the field's label as its accessible name, and uses [`Placeholder()`](#setting-a-placeholder) when no options are chosen. It ignores `SearchPlaceholder()` and `SearchInputLabel()`. Use `RemoveOptionActionLabel()` to label its remove buttons:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("tags").
	Multiple(true).
	RemoveOptionActionLabel("Drop :label")
```

<DynamicSetting language="go" methods="SearchInputLabel() ClearActionLabel() RemoveOptionActionLabel()" expressions="browser" />

Empty text restores the English fallback for messages, the search placeholder and accessible labels. This differs from `Placeholder()`, where empty text removes the hint.

### Counting search results

A select that searches the server announces a positive result count. The `SearchResultsMessage()` method takes translated forms for the language's Unicode cardinal plural categories (`zero`, `one`, `two`, `few`, `many` and `other`), with `:count` as the localized number. Include `other` in every nonempty map:

```go
import "github.com/filamentphp/filament-laravel-go/forms"

forms.NewSelect("owner").
	SearchResultsMessage(map[string]string{
		"locale": "pl",
		"one":    ":count wynik",
		"few":    ":count wyniki",
		"many":   ":count wyników",
		"other":  ":count wyniku",
	})
```

The optional `locale` entry names the language of these forms, including when your translator falls back to another language. Without it, or when it is empty, the browser uses `<html lang>`, then `en` if the page has no language. Use tags such as `en-GB`; underscore-separated tags such as `en_GB` are also accepted. Invalid or unsupported locales use `other` and unformatted digits rather than the browser's default language.

<DynamicSetting language="go" methods="SearchResultsMessage()" expressions="browser" />

The browser selects a form using [`Intl.PluralRules`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/PluralRules) and formats `:count` with `Intl.NumberFormat`. The category names describe grammar, not exact values: French puts 0 in `one`, while Chinese uses only `other`. Searches with no matching options show `NoSearchResultsMessage()`, not the `zero` form.

Supply text directly or through your application's translator; Filament does not load translation catalogs. Keep `locale` when forms come from a fallback language. Pipe-separated plural strings and interval rules are not converted to category maps.

The panel rejects a fixed map with an unknown key, or a nonempty map without `other`, when the app starts. Maps returned by callbacks or expressions should also include `other`; if neither the chosen category nor `other` is available, the browser uses the English fallback with English number formatting and plural rules.

Empty scalar text or an empty map keeps the English fallback. A selected plural form set to `""` stays empty; it does not fall through to `other` or English.
