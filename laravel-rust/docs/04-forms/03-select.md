---
title: Select
---

## Introduction

The select allows the user to choose from a list of options:

```rust
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("reviewing", "Reviewing"), ("published", "Published")])
```

Each option is a value the form submits and a label the user sees. You may pass them as tuples, or as `SelectOption`s:

```rust
use filament::forms::{Select, SelectOption};

Select::new("status")
    .options([
        SelectOption::new("draft", "Draft"),
        SelectOption::new("published", "Published"),
    ])
```

A submitted value must be one of the enabled options. An empty select submits `null`.

## Disabling an option

You may show an option without letting the user choose it using its `disabled()` method. The form rejects it too:

```rust
use filament::forms::{Select, SelectOption};

Select::new("status")
    .options([
        SelectOption::new("draft", "Draft"),
        SelectOption::new("published", "Published")
            .disabled(true),
    ])
```

To apply one rule across the list, use `disable_option_when()`. The closure receives scoped context and the option's exact string value and label:

<DynamicSetting language="rust" methods="disable_option_when()" expressions="none" />

```rust
use filament::Context;
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .disable_option_when(|context: Context, value: String, _: String| async move {
        Ok(value == "published" && context.get_string("reviewed").as_deref() != Some("yes"))
    })
```

The predicate applies to local options, server search results and resolved selections. It cannot re-enable an explicitly disabled option. Calling `disable_option_when()` again replaces it. Keep it read-only; changes to its context do not reach other options or the form, and errors fail the request.

Make each field it reads `live(true)`. While a predicate is configured, an options expression resolves only on the server, so its dependencies also need live requests. The server checks eligibility again on submission with the current scope. A selected option that becomes disabled keeps its label and value so the user can clear or remove it, but cannot be submitted. Another editable field is not an authorization boundary; use the request's authenticated user and authorized records for access decisions.

Keep expensive queries outside the predicate, since it runs for each eligible option. Disabling options does not reduce the list sent to the browser.

## Working out the options from the form's state

<DynamicSetting language="rust" methods="options()" expressions="browser" />

Use a closure to load options each time the form renders, such as the cities of the chosen country:

```rust
use filament::Context;
use filament::forms::{Select, SelectOption};

Select::new("city")
    .options(|context: Context| async move {
        let cities: &[&str] = match context.get_string("country").as_deref() {
            Some("gb") => &["Edinburgh", "London", "Manchester"],
            Some("fr") => &["Lyon", "Marseille", "Paris"],
            _ => &[],
        };

        Ok(cities
            .iter()
            .map(|city| SelectOption::new(*city, *city))
            .collect())
    })
```

Make each field it reads [live](live-updates) with `live(true)` so the options update when it changes. An editable local select drops choices missing from the new options. A disabled select keeps its value. A [server search](#searching-the-server) also keeps choices outside the initial options, since that list is only a starting point.

> [!WARNING]
> After the page loads, the values the closure reads come from the browser unvalidated, so authorize the user from the request before querying with them, as [authorizing users](../security/authorizing-users) explains.

When there are a few fixed lists to choose from, you may pass an [expression](../schemas/expressions) instead, which the browser follows as the user types, without the field it reads being live. The page holds every list the expression can return:

```rust
use filament::expression::{case, state, switch};
use filament::forms::{Select, SelectOption};

Select::new("city")
    .options(switch(state("country"), Vec::new(), [
        case("gb", vec![SelectOption::new("london", "London")]),
        case("fr", vec![SelectOption::new("paris", "Paris")]),
    ]))
```

## Searching the options

You may let the user filter the options by typing using the `searchable()` method:

```rust
use filament::forms::Select;

Select::new("country")
    .options([("fr", "France"), ("gb", "United Kingdom"), ("us", "United States")])
    .searchable(true)
```

By default, matching follows the user's language, ignoring case and accents that the language treats as equivalent. Use `case_sensitive_search()` when case distinguishes options, such as codes:

```rust
use filament::forms::Select;

Select::new("currency")
    .options([("usd", "USD"), ("usd-legacy", "usd")])
    .searchable(true)
    .case_sensitive_search(true)
```

<DynamicSetting language="rust" methods="case_sensitive_search()" expressions="browser" />

It applies to options the browser filters. A [server search](#searching-the-server) matches in its own callback, so make that query case-sensitive or not yourself.

### Limiting the shown options

`options_limit()` shows at most that many matching options while the user can filter the list, as a searchable or multiple select. It narrows the list as the user types, so long lists stay quick to scan:

```rust
use filament::forms::Select;

Select::new("country")
    .options([("fr", "France"), ("gb", "United Kingdom"), ("us", "United States")])
    .searchable(true)
    .options_limit(20)
```

<DynamicSetting language="rust" methods="options_limit()" expressions="browser" />

The limit only changes what the list shows. Every option still reaches the browser, chosen values keep their labels when they fall outside the limit, and submission accepts any enabled option. It does not limit what a search callback returns: bound that query yourself. `None` shows every match, and a closure or expression that returns `Some(0)` or `0` does the same. A fixed `0` is reported when the panel starts.

### Searching the server

When there are too many options to send with the page, use `search_options_using()` to search as the user types. You must also use `resolve_options_using()` to return canonical options for chosen IDs, including values loaded by the form:

```rust
use filament::forms::{Select, SelectOption};

const PEOPLE: [(&str, &str); 2] = [("1", "Ada Lovelace"), ("2", "Alan Turing")];

Select::new("owner")
    .search_options_using(|_, search: String| async move {
        let search = search.to_lowercase();

        Ok(PEOPLE
            .iter()
            .filter(|(_, name)| name.to_lowercase().contains(&search))
            .map(|(id, name)| SelectOption::new(*id, *name))
            .collect())
    })
    .resolve_options_using(|_, values: Vec<String>| async move {
        Ok(PEOPLE
            .iter()
            .filter(|(id, _)| values.iter().any(|value| value == id))
            .map(|(id, name)| SelectOption::new(*id, *name))
            .collect())
    })
```

The resolver receives exact string IDs as a vector, even for a single select. Return canonical options using the same authorization scope as the search. Include explicit disabled flags where applicable, and omit unknown or unauthorized IDs. The resolver runs once per nonempty batch, allowing one scoped database query. An empty selection needs no lookup. It runs again on submission; Filament does not reuse an earlier search or render result for validation. Both callbacks must be configured together.

<DynamicSetting language="rust" methods="search_options_using() resolve_options_using()" expressions="none" />

Return options in any order: Filament matches exact IDs and preserves selected order. `"01"` is distinct from `"1"`. Unrequested results are ignored; conflicting results for the same ID fail the request. Missing results display the raw ID, while disabled results keep their labels. Neither can be submitted. Callback errors fail the request rather than behaving as missing results. Keep both callbacks read-only.

Remote selects always allow searching. They resolve at most 100 unique chosen IDs per render. Submission rejects wrong shapes, repeated IDs and more than 100 remote values before calling the resolver. Flags on initial options or search results alone cannot validate a forged submission: the resolver must return canonical eligibility, or use `disable_option_when()` for the shared rule.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them. Bound search queries in your application; Filament does not add a result limit.

#### Showing initial options

To suggest choices before the user types, add `.options([("1", "Ada Lovelace")])` to the example above. You can also pass a closure or an expression, just as for a local select. Keep the list small and use the same authorization scope as the search.

Filament doesn't run `search_options_using()` to load initial options. As the user types, search results replace the initial list. `resolve_options_using()` still supplies selected labels and validates submitted values, even for IDs in the initial list.

#### Changing the search debounce

A select that searches the server waits until typing pauses for 300 milliseconds before it sends a search. Use `search_debounce()` to set a delay of zero or at least one millisecond:

```rust
use std::time::Duration;

use filament::forms::Select;

Select::new("owner")
    .search_debounce(Duration::from_millis(500))
```

<DynamicSetting language="rust" methods="search_debounce()" expressions="none" />

A longer delay sends fewer requests; a shorter one shows results sooner. `Duration::ZERO` searches after every keystroke. The browser reads the delay when the select first renders, so a closure's later results apply only after the page loads again. Each new search cancels the one still loading, and the list keeps only the latest results. A failed search shows [`search_failed_message()`](#customizing-the-messages).

## Choosing several options

You may let the user choose several options using the `multiple()` method. The value becomes a list:

```rust
use filament::forms::Select;

Select::new("tags")
    .multiple(true)
    .options([("news", "News"), ("guides", "Guides"), ("releases", "Releases")])
```

A multiple select that is filled with `null` holds no options, and submits an empty list.

<DynamicSetting language="rust" methods="multiple() searchable()" expressions="browser" />

### Limiting how many options are chosen

You may require a multiple select to hold at least or at most a number of options using the `min_items()` and `max_items()` methods:

```rust
use filament::forms::Select;

Select::new("tags")
    .multiple(true)
    .options([("news", "News"), ("guides", "Guides"), ("releases", "Releases")])
    .min_items(1)
    .max_items(2)
```

<DynamicSetting language="rust" methods="min_items() max_items()" expressions="browser" />

Once the user chooses `max_items()` options, the others can't be chosen until they remove one, and the list shows "Only :count can be selected." You may change that text using the `max_items_message()` method, in which `:count` is the maximum. The server checks both limits on submit whatever the browser sends. An empty selection fails `min_items()` even when the field isn't [required](overview#validating-fields). `None` sets no limit, and a fixed `max_items(0)` or a fixed minimum above a fixed maximum is reported when the panel starts. A single select ignores both limits.

<DynamicSetting language="rust" methods="max_items_message()" expressions="browser" />

The failures use the `min_items` and `max_items` messages, which you may replace using [`validation_messages()`](overview#changing-built-in-validation-messages), with `:min` and `:max` for the limits.

These limits validate the user's choice. They aren't the [`max_items_for_processing()`](repeater#limiting-processed-items) a field with items has, which bounds the work a request may cause, and they don't raise the 100 values a [select that searches the server](#searching-the-server) accepts.

## Setting the default value

Use `default("draft")` for one choice:

```rust
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .default("draft")
```

For a multiple select, pass an ordered list of option values:

```rust
use filament::forms::Select;

Select::new("tags")
    .multiple(true)
    .options([("news", "News"), ("guides", "Guides")])
    .default(["guides", "news"])
```

<DynamicSetting language="rust" methods="default()" expressions="server" />

Use `String` or `&str` values. A closure can return `Ok(vec!["guides", "news"])` for several choices. For one, return `Ok("draft")` or `Ok("draft".to_owned())`. Rust can't infer the type of `Ok("draft".into())` from `default()` alone.

Fixed arrays can be any length. For more than 32 choices in a closure, `Prop` or expression, use a `Vec`.

Filament applies defaults only to missing values, including in new repeater items and fields added by a schema callback. Fill with `null` or an empty list to start empty.

A single select takes the first choice. A multiple select wraps a single value in a list and keeps the first occurrence of each choice. Re-rendering or switching modes won't restore choices the user removed.

An empty string default selects nothing. `fill_using()` receives the raw default or loaded value, including `""` or `null`. With neither, a multiple select passes an empty list.

Submitted defaults must match enabled options, including those returned by `resolve_options_using()`.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `placeholder()` method:

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

```rust
use filament::forms::Select;

Select::new("country")
    .placeholder("Select a country")
```

For a single select, this text appears in the select button. For a multiple select, it appears in the inline input only while no options are chosen and the input is empty. Empty text removes it. It does not set the placeholder of a single select's separate search input; use [`search_placeholder()`](#customizing-the-messages) for that.

## Clearing the value

The user can clear a single select back to nothing chosen with the button beside its value. You may remove the button using the `clearable()` method:

```rust
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .clearable(false)
```

Clearing is separate from [`required()`](overview#validating-fields): a required select that the user clears fails validation when the form submits. A multiple select ignores `clearable()`, since each chosen option has its own remove button.

<DynamicSetting language="rust" methods="clearable()" expressions="browser" />

## Customizing the messages

You may replace the select's messages and search input placeholder, such as to translate them, using these methods:

```rust
use filament::forms::Select;

Select::new("status")
    .no_options_message("No statuses yet.")
    .no_search_results_message("No matching statuses.")
    .search_prompt("Start typing a status.")
    .searching_message("Looking for statuses…")
    .search_failed_message("The statuses didn't load.")
    .search_placeholder("Find a status")
```

Messages appear in the open options panel, outside the input. Each setting describes a different state:

| Method | When the text appears | Default |
| --- | --- | --- |
| `no_options_message()` | A local select has no options and no search text. | `No options available.` |
| `no_search_results_message()` | A nonempty search has no matching options, for either local or server search. | `No options match your search.` |
| `search_prompt()` | A remote select has an empty search input and no initial options. | `Start typing to search.` |
| `searching_message()` | A server search is loading. | `Searching…` |
| `search_failed_message()` | A server search failed. | `The search failed. Try again.` |
| `search_results_message()` | A server search has results; the status announces their count. See [counting search results](#counting-search-results). | `1 result` or `:count results` |

Clearing the search restores the initial options or, if there are none, the search prompt. It makes no new request and keeps the chosen values in both single and multiple selects.

`search_placeholder()` instead sets the hint inside a single select's empty search input, which appears in its open panel when local or server search is enabled. It defaults to `Search…` and disappears as the user types. A remote single select can show this placeholder and the search prompt at the same time. A local select does not use `search_prompt()`.

<DynamicSetting language="rust" methods="no_options_message() no_search_results_message() search_prompt() searching_message() search_failed_message() search_placeholder()" expressions="browser" />

You may also replace the accessible labels of the search field, of the button that removes a chosen option from a multiple select, and of the clear button. `:label` is the field's label, or the option's in `remove_option_action_label()`:

```rust
use filament::forms::Select;

Select::new("status")
    .searchable(true)
    .search_input_label("Find :label")
    .clear_action_label("Empty :label")
```

`search_placeholder()` and `search_input_label()` apply only to a single select. A multiple select searches in its inline input beside the chosen options, uses the field's label as its accessible name, and uses [`placeholder()`](#setting-a-placeholder) when no options are chosen. It ignores `search_placeholder()` and `search_input_label()`. Use `remove_option_action_label()` to label its remove buttons:

```rust
use filament::forms::Select;

Select::new("tags")
    .multiple(true)
    .remove_option_action_label("Drop :label")
```

<DynamicSetting language="rust" methods="search_input_label() clear_action_label() remove_option_action_label()" expressions="browser" />

Empty text restores the English fallback for messages, the search placeholder and accessible labels. This differs from `placeholder()`, where empty text removes the hint.

### Counting search results

A select that searches the server announces a positive result count. The `search_results_message()` method takes translated forms for the language's Unicode cardinal plural categories (`zero`, `one`, `two`, `few`, `many` and `other`), with `:count` as the localized number. Include `other` in every nonempty map:

```rust
use filament::forms::Select;

Select::new("owner")
    .search_results_message([
        ("locale", "pl"),
        ("one", ":count wynik"),
        ("few", ":count wyniki"),
        ("many", ":count wyników"),
        ("other", ":count wyniku"),
    ])
```

The optional `locale` entry names the language of these forms, including when your translator falls back to another language. Without it, or when it is empty, the browser uses `<html lang>`, then `en` if the page has no language. Use tags such as `en-GB`; underscore-separated tags such as `en_GB` are also accepted. Invalid or unsupported locales use `other` and unformatted digits rather than the browser's default language.

<DynamicSetting language="rust" methods="search_results_message()" expressions="browser" />

The browser selects a form using [`Intl.PluralRules`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/PluralRules) and formats `:count` with `Intl.NumberFormat`. The category names describe grammar, not exact values: French puts 0 in `one`, while Chinese uses only `other`. Searches with no matching options show `no_search_results_message()`, not the `zero` form.

Supply strings and maps directly or from your application's translator, retaining `locale` for a fallback language. Filament does not load translation catalogs or convert pipe-separated plural strings and interval rules to category maps.

The panel rejects a fixed map with an unknown key, or a nonempty map without `other`, when the app starts. Maps returned by closures or expressions should also include `other`; if neither the chosen category nor `other` is available, the browser uses the English fallback with English number formatting and plural rules.

Empty scalar text or an empty map keeps the English fallback. A selected plural form set to `""` stays empty; it does not fall through to `other` or English.
