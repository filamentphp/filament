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

The `options()` method also takes a closure, which loads the options each time the form renders, such as the cities of the chosen country, or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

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

Make each field a closure reads [`live()`](live-updates), so the options follow it as the user changes it. A condition needs no live field, but sends every list it chooses from with the page. When the new options don't include a chosen value, the select drops it.

> [!WARNING]
> After the page loads, the values the closure reads come from the browser unvalidated, so authorize the user with `context.request()` before querying with them.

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

A multiple select that searches the server accepts at most 100 values, the most it labels when it renders, since each label may query the database.

> [!WARNING]
> The search and the form's state come from the browser unvalidated, so authorize the user with `context.request()` before querying with them.

## Choosing several options

You may let the user choose several options using the `multiple()` method. The value becomes a list:

```rust
use filament::forms::Select;

Select::new("tags")
    .multiple(true)
    .options([("news", "News"), ("guides", "Guides"), ("releases", "Releases")])
```

A multiple select that is filled with `null` holds no options, and submits an empty list.

The `multiple()` and `searchable()` methods also take a closure, such as to decide from the user's permissions, or a [condition](../schemas/overview#working-out-settings-from-the-forms-state).

## Setting the default value

You may set the value the select starts with when the form has none using the `default()` method. A multiple select can't have one:

```rust
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("published", "Published")])
    .default("draft")
```

The `default()` method also takes a closure, or a condition, which the server works out when the field needs a value.

## Setting a placeholder

You may set the text shown when nothing is chosen using the `placeholder()` method, which also takes a closure or a [condition](../schemas/overview#working-out-settings-from-the-forms-state):

```rust
use filament::forms::Select;

Select::new("country")
    .placeholder("Select a country")
```

## Filling a select with numbers

A filled number or boolean becomes the text the select submits for it, so a record's integer ID fills the select and finds its option's label.
