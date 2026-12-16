---
title: Select
---

## Introduction

The select component allows you to select from a list of predefined options:

```rust
use filament::forms::Select;

Select::new("status")
    .options([
        ("draft", "Draft"),
        ("reviewing", "Reviewing"),
        ("published", "Published"),
    ])
```

<DynamicSetting language="rust" methods="options()" expressions="browser" />

The form submits the chosen value as a string, or `null` when nothing is chosen.

## Searching options

You may enable a search input to allow easier access to many options, using the `searchable()` method:

```rust
use filament::Context;
use filament::forms::{Select, SelectOption};

use crate::models::User;

Select::new("author_id")
    .label("Author")
    .options(|_: Context| async move {
        let users = User::query().get().await?;

        Ok(users
            .into_iter()
            .map(|user| SelectOption::new(user.id.to_string(), user.email))
            .collect())
    })
    .searchable(true)
```

<DynamicSetting language="rust" methods="searchable()" expressions="browser" />

By default, search matches option labels, ignoring case and accents. Use `search_values(true)` to match option values too, or `search_labels(false)` to match only values:

```rust
use filament::forms::Select;

Select::new("currency")
    .options([("usd", "US dollar"), ("eur", "Euro")])
    .searchable(true)
    .search_values(true)
```

<DynamicSetting language="rust" methods="search_labels() search_values()" expressions="browser" />

### Returning custom search results

If you have lots of options and want to populate them from a database search, use `get_search_results_using()` and `get_option_labels_using()` instead of `options()`. Both are required, and together they make the select searchable.

`get_search_results_using()` receives the user's search and returns matching options. `get_option_labels_using()` receives the chosen values as a `Vec<String>` and returns their options, for a single select as well as a multiple one:

```rust
use filament::forms::{Select, SelectOption};

use crate::models::User;

Select::new("author_id")
    .get_search_results_using(|_, search: String| async move {
        let users = User::query()
            .filter(User::email.contains(&search))
            .limit(50)
            .get()
            .await?;

        Ok(users
            .into_iter()
            .map(|user| SelectOption::new(user.id.to_string(), user.email))
            .collect())
    })
    .get_option_labels_using(|_, values: Vec<String>| async move {
        let ids: Vec<u64> = values.iter().filter_map(|value| value.parse().ok()).collect();
        let users = User::query()
            .filter(User::id.is_in(ids))
            .get()
            .await?;

        Ok(users
            .into_iter()
            .map(|user| SelectOption::new(user.id.to_string(), user.email))
            .collect())
    })
```

<DynamicSetting language="rust" methods="get_search_results_using() get_option_labels_using()" expressions="none" />

Filament rejects a submitted value whose option `get_option_labels_using()` doesn't return, so return only the options the user may choose. It may return options that are [disabled](#disabling-specific-options). Apply the same authorization to both queries. A select that searches the server accepts at most 100 values.

To show a list before the user types, such as the newest records, also pass `options()`. Search results replace it while the search input has text.

### Setting a custom no search results message

You may change the message shown when no options match the search, using the `no_search_results_message()` method:

```rust
use filament::forms::Select;

Select::new("author_id")
    .searchable(true)
    .no_search_results_message("No authors found.")
```

### Setting a custom no options message

You may change the message shown when the select has no options, using the `no_options_message()` method:

```rust
use filament::forms::Select;

Select::new("author_id")
    .no_options_message("No authors available.")
```

### Setting a custom search prompt

You may change the message shown before the user types into a select that searches the server and has no initial options, using the `search_prompt()` method:

```rust
use filament::forms::Select;

Select::new("author_id")
    .search_prompt("Search authors by their email")
```

### Setting a custom searching message

You may change the message shown while search results load, using the `searching_message()` method:

```rust
use filament::forms::Select;

Select::new("author_id")
    .searching_message("Searching authors...")
```

<DynamicSetting language="rust" methods="no_search_results_message() no_options_message() search_prompt() searching_message()" expressions="browser" />

### Tweaking the search debounce

By default, Filament waits 1000 milliseconds (1 second) after the user stops typing before it searches the server. You can change this using the `search_debounce()` method:

```rust
use std::time::Duration;

use filament::forms::Select;

Select::new("author_id")
    .get_search_results_using(|_, _: String| async move { Ok(Vec::new()) })
    .get_option_labels_using(|_, _: Vec<String>| async move { Ok(Vec::new()) })
    .search_debounce(Duration::from_millis(500))
```

<DynamicSetting language="rust" methods="search_debounce()" expressions="none" />

## Multi-select

The `multiple()` method on the `Select` component allows you to select multiple values from the list of options:

```rust
use filament::forms::Select;

Select::new("technologies")
    .multiple(true)
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
```

<DynamicSetting language="rust" methods="multiple()" expressions="browser" />

The form submits the chosen values as a list of strings, or an empty list when nothing is chosen.

## Grouping options

You can group options together under a label, to organize them better. To do this, pass groups to `options()` using `SelectOption::group()`, which takes the group's label and the options in that group:

```rust
use filament::forms::{Select, SelectOption};

Select::new("status")
    .searchable(true)
    .options([
        SelectOption::group("In Process", [
            ("draft", "Draft"),
            ("reviewing", "Reviewing"),
        ]),
        SelectOption::group("Reviewed", [
            ("published", "Published"),
            ("rejected", "Rejected"),
        ]),
    ])
```

A group may also contain `SelectOption` instances, such as in an [expression](#changing-the-options-in-the-browser):

```rust
use filament::forms::{Select, SelectOption};

Select::new("status")
    .options([SelectOption::group("In Process", [
        SelectOption::new("draft", "Draft"),
        SelectOption::new("reviewing", "Reviewing"),
    ])])
```

## Using an enum for the options

You may pass a list of enum variants to `options()` once the enum converts into a `SelectOption`. Each variant becomes an option with the value and label it converts to:

```rust
use filament::forms::{Select, SelectOption};

#[derive(Clone, Copy)]
enum Status {
    Draft,
    Reviewing,
    Published,
}

impl Status {
    const ALL: [Self; 3] = [Self::Draft, Self::Reviewing, Self::Published];
}

impl From<Status> for SelectOption {
    fn from(status: Status) -> Self {
        match status {
            Status::Draft => SelectOption::new("draft", "Draft"),
            Status::Reviewing => SelectOption::new("reviewing", "Reviewing"),
            Status::Published => SelectOption::new("published", "Published"),
        }
    }
}

Select::new("status").options(Status::ALL)
```

The form submits the variant's value as a string, and rejects any value that isn't one of the options. To offer only some variants, pass just those, such as `.options([Status::Draft, Status::Reviewing])`.

## Changing the options based on other fields

Use `context.get_string()` in an `options()` closure to read another field, and make that field [live](live-updates):

```rust
use filament::Context;
use filament::forms::{Select, SelectOption};

Select::new("city")
    .options(|context: Context| async move {
        Ok(match context.get_string("country").as_deref() {
            Some("fr") => vec![
                SelectOption::new("paris", "Paris"),
                SelectOption::new("lyon", "Lyon"),
            ],
            Some("gb") => vec![
                SelectOption::new("london", "London"),
                SelectOption::new("edinburgh", "Edinburgh"),
            ],
            _ => Vec::new(),
        })
    })
```

When the options change, the select drops chosen values that aren't among them.

### Changing the options in the browser

An [expression](../schemas/expressions) changes the options without a request. Its branches are lists of `SelectOption` instances:

```rust
use filament::expression::{state, when};
use filament::forms::{Select, SelectOption};

Select::new("city")
    .options(when(
        state("country").is("fr"),
        vec![SelectOption::new("paris", "Paris")],
        vec![SelectOption::new("london", "London")],
    ))
```

Every branch reaches the browser, so don't put options the user mustn't see in an expression.

## Wrap or truncate option labels

Labels that exceed the width of the select wrap onto multiple lines by default. Alternatively, you may choose to truncate overflowing labels:

```rust
use filament::forms::Select;

Select::new("truncate")
    .wrap_option_labels(false)
```

<DynamicSetting language="rust" methods="wrap_option_labels()" expressions="browser" />

## Disable placeholder selection

You can prevent the user from clearing a single select back to nothing chosen using the `selectable_placeholder(false)` method:

```rust
use filament::forms::Select;

Select::new("status")
    .options([
        ("draft", "Draft"),
        ("reviewing", "Reviewing"),
        ("published", "Published"),
    ])
    .default("draft")
    .selectable_placeholder(false)
```

<DynamicSetting language="rust" methods="selectable_placeholder()" expressions="browser" />

## Setting a placeholder

By default, a select shows "Select an option" when nothing is chosen. You may change this text using the `placeholder()` method:

```rust
use filament::forms::Select;

Select::new("status")
    .placeholder("Choose a status")
```

<DynamicSetting language="rust" methods="placeholder()" expressions="browser" />

## Disabling specific options

You can disable specific options using the `disable_option_when()` method. It accepts a closure, in which you can check if the option with a specific value should be disabled:

```rust
use filament::forms::Select;

Select::new("status")
    .options([
        ("draft", "Draft"),
        ("reviewing", "Reviewing"),
        ("published", "Published"),
    ])
    .default("draft")
    .disable_option_when(|_, value: String, _: String| async move {
        Ok(value == "published")
    })
```

<DynamicSetting language="rust" methods="disable_option_when()" expressions="none" />

The closure also receives the option's label. A disabled option shows but can't be chosen, and the form rejects it. You may also disable an option with `SelectOption::new("published", "Published").disabled(true)`.

## Adding affix text aside the field

You may place text before and after the select using the `prefix()` and `suffix()` methods:

```rust
use filament::forms::Select;

Select::new("domain")
    .options([
        ("example", "example"),
        ("filamentphp", "filamentphp"),
    ])
    .prefix("https://")
    .suffix(".com")
```

<DynamicSetting language="rust" methods="prefix() suffix()" expressions="browser" />

Use `inline_prefix(true)` and `inline_suffix(true)` to show an affix inside the select without a divider.

### Using icons as affixes

You may place an icon before and after the select using the `prefix_icon()` and `suffix_icon()` methods:

```rust
use filament::Heroicon;
use filament::forms::Select;

Select::new("domain")
    .options([
        ("example.com", "example.com"),
        ("filamentphp.com", "filamentphp.com"),
    ])
    .suffix_icon(Heroicon::GlobeAlt)
```

<DynamicSetting language="rust" methods="prefix_icon() suffix_icon()" expressions="browser" />

Affix icons use the input's icon size and are decorative. If the icon conveys information, include it in the label, helper text or visible affix text.

#### Setting the affix icon's color

Affix icons are gray by default, but you may set a different color using the `prefix_icon_color()` and `suffix_icon_color()` methods:

```rust
use filament::forms::Select;
use filament::{Color, Heroicon};

Select::new("domain")
    .options([
        ("example.com", "example.com"),
        ("filamentphp.com", "filamentphp.com"),
    ])
    .suffix_icon(Heroicon::CheckCircle)
    .suffix_icon_color(Color::Success)
```

<DynamicSetting language="rust" methods="prefix_icon_color() suffix_icon_color()" expressions="browser" />

### Using actions as affixes

Prefix and suffix actions default to small icon buttons. Give each action an icon or choose another trigger. Pass an `ActionGroup` to show several actions in a menu.

Use `prefix_action()` or `suffix_action()` to place an [action](../actions/overview) before or after the select. Each call adds another action. Use `prefix_actions()` or `suffix_actions()` to add several at once:

```rust
use filament::actions::Action;
use filament::forms::Select;
use filament::Heroicon;

Select::new("category_id")
    .suffix_action(
        Action::new("createCategory")
            .icon(Heroicon::Plus)
            .url("/admin/categories/create"),
    )
```

<DynamicSetting language="rust" methods="prefix_action() suffix_action() prefix_actions() suffix_actions()" expressions="none" />

## Limiting the number of options

You can limit the number of options that are displayed in a searchable select or multi-select using the `options_limit()` method. The default is 50:

```rust
use filament::forms::Select;

Select::new("author_id")
    .searchable(true)
    .options_limit(20)
```

<DynamicSetting language="rust" methods="options_limit()" expressions="browser" />

## Select validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to selects.

### Valid options validation

Filament always validates that the chosen value is one of the enabled options. For a select that [searches the server](#returning-custom-search-results), it asks `get_option_labels_using()` for the chosen values again on submission.

### Number of selected items validation

You can validate the minimum and maximum number of items that you can select in a [multi-select](#multi-select) by setting the `min_items()` and `max_items()` methods:

```rust
use filament::forms::Select;

Select::new("technologies")
    .multiple(true)
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .min_items(1)
    .max_items(3)
```

<DynamicSetting language="rust" methods="min_items() max_items()" expressions="browser" />

Once the user chooses `max_items()` options, the others can't be chosen, and the list shows "Only :count can be selected." You may change that text using `max_items_message()`, in which `:count` is the maximum.

<DynamicSetting language="rust" methods="max_items_message()" expressions="browser" />
