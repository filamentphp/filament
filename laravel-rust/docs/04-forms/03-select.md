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

Select::new("status").options([
    SelectOption::new("draft", "Draft"),
    SelectOption::new("published", "Published"),
])
```

A submitted value must be one of the enabled options. An empty select submits `null`.

## Disabling an option

You may show an option without letting the user choose it using its `disabled()` method. The form rejects it too:

```rust
use filament::forms::{Select, SelectOption};

Select::new("status").options([
    SelectOption::new("draft", "Draft"),
    SelectOption::new("published", "Published").disabled(true),
])
```

## Working out the options from the form's state

<DynamicSetting language="rust" methods="options()" expressions="browser" />

Use a closure to load options each time the form renders, such as the cities of the chosen country:

```rust
use filament::Context;
use filament::forms::{Select, SelectOption};

Select::new("city").options(|context: Context| async move {
    let cities: &[&str] = match context.get_string("country").as_deref() {
        Some("gb") => &["Edinburgh", "London", "Manchester"],
        Some("fr") => &["Lyon", "Marseille", "Paris"],
        _ => &[],
    };

    Ok(cities.iter().map(|city| SelectOption::new(*city, *city)).collect())
})
```

Make each field it reads [`live()`](live-updates), so the options follow it as the user changes it. When the new options don't include a chosen value, the select drops it.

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

### Searching the server

When there are too many options to send with the page, such as the records of a large table, you may search the server as the user types using the `search_using()` method. You must also use `option_label_using()`, which finds the label of a chosen value, such as the saved one:

```rust
use filament::forms::{Select, SelectOption};

const PEOPLE: [(&str, &str); 2] = [("1", "Ada Lovelace"), ("2", "Alan Turing")];

Select::new("owner")
    .search_using(|_, search: String| async move {
        let search = search.to_lowercase();

        Ok(PEOPLE
            .iter()
            .filter(|(_, name)| name.to_lowercase().contains(&search))
            .map(|(id, name)| SelectOption::new(*id, *name))
            .collect())
    })
    .option_label_using(|_, id: String| async move {
        Ok(PEOPLE.iter().find(|(key, _)| *key == id).map(|(_, name)| (*name).to_owned()))
    })
```

`option_label_using()` returning `None` means the value is invalid, so this callback is the select's validation: it must only accept the values that `search_using()` can return to this user. Without it, the panel reports the select when the app starts.

<DynamicSetting language="rust" methods="search_using() option_label_using()" expressions="none" />

A multiple select that searches the server accepts at most 100 values, the most it labels when it renders, since each label may query the database.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user from the request before querying with them.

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

## Setting the default value

You may set the value the select starts with when the form has none using the `default()` method. A multiple select can't have one:

```rust
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .default("draft")
```

<DynamicSetting language="rust" methods="default()" expressions="server" />

Multiple selects start empty and ignore default closures and expressions. Fill the form to supply initial multiple values.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `placeholder()` method:

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

```rust
use filament::forms::Select;

Select::new("country")
    .placeholder("Select a country")
```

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

You may replace the select's messages, such as to translate them, using these methods:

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

`no_options_message()` shows when the select has no options, and `no_search_results_message()` when none match the search. The search prompt, searching and failed messages belong to a select that [searches the server](#searching-the-server).

<DynamicSetting language="rust" methods="no_options_message() no_search_results_message() search_prompt() searching_message() search_failed_message() search_placeholder()" expressions="browser" />

You may also replace the accessible labels of the search field, of the button that removes a chosen option from a multiple select, and of the clear button. `:label` is the field's label, or the option's in `remove_option_label()`:

```rust
use filament::forms::Select;

Select::new("status")
    .searchable(true)
    .search_label("Find :label")
    .clear_label("Empty :label")
```

The search field's placeholder and label belong to a single select; a multiple select searches in its own input, where the user types beside the chosen options:

```rust
use filament::forms::Select;

Select::new("tags")
    .multiple(true)
    .remove_option_label("Drop :label")
```

<DynamicSetting language="rust" methods="search_label() clear_label() remove_option_label()" expressions="browser" />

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

The browser selects a form using [`Intl.PluralRules`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/PluralRules) and formats `:count` with `Intl.NumberFormat`. The category names describe grammar, not exact values: French puts 0 in `one`, while Chinese uses only `other`. Empty searches show `no_search_results_message()`, not the `zero` form.

Filament does not load translation catalogs or require a translation library. Supply strings and maps from your application's chosen translator, retaining `locale` when a map comes from a fallback language. Laravel for Rust currently has no first-party catalog translator; you can supply the text directly or use an application or community translator. Pipe-separated plural strings and interval rules are not converted to category maps.

The panel rejects a fixed map with an unknown key, or a nonempty map without `other`, when the app starts. Maps returned by closures or expressions should also include `other`; if neither the chosen category nor `other` is available, the browser uses the English fallback with English number formatting and plural rules.

Empty scalar text or an empty map keeps the English fallback. A selected plural form set to `""` stays empty; it does not fall through to `other` or English.
