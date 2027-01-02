---
title: Checkbox list
---

## Introduction

A checkbox list lets the user choose several options from a list. Pass the values and their labels to `options()`:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
```

<DynamicSetting language="rust" methods="options()" expressions="browser" />

The form submits a list of the checked options' values, or an empty list when nothing is checked. Option values must be nonempty strings once converted to text, and checkbox list options cannot be grouped. You may also pass an [expression with `SelectOption` instances](select#changing-the-options-in-the-browser).

To check options by default, pass their values to `default()`, such as `.default(["tailwind", "laravel"])`.

If you save the values in a model, use a JSON column:

```rust
use laravel::db::Json;
use laravel::model::model;

#[model]
pub struct App {
    pub id: u64,
    pub technologies: Json<Vec<String>>,
}
```

## Using typed values

As with [select fields](select#using-typed-values), you may use a fixed list or a callback to submit numbers, booleans or an [enum's variants](#using-an-enum-for-the-options). Before submission, validation rules, callbacks and expressions read each value as text.

Options from expressions submit strings.

Checking **Normal** and **High** submits `[0, 1]`:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("priorities")
    .options([
        (0, "Normal"),
        (1, "High"),
        (2, "Urgent"),
    ])
```

## Setting option descriptions

Use `descriptions()` to show supporting text below each label. Use the same keys as in `options()`:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .descriptions([
        ("tailwind", "A utility-first CSS framework."),
        ("alpine", "A minimal framework for composing behavior in markup."),
        ("laravel", "A web application framework for PHP."),
        ("livewire", "A full-stack framework for Laravel."),
    ])
```

<DynamicSetting language="rust" methods="descriptions()" expressions="browser" />

Strings display as plain text. For formatted descriptions, pass an `HtmlString`, as for [option labels](#using-html-in-option-labels). Escape user input before including it in HTML.

A callback or expression returns a `BTreeMap<String, SelectOptionLabel>`. To read a description in a callback, use `checkbox_list.description("tailwind", &context).await?` or check for one with `checkbox_list.has_description("tailwind", &context).await?`.

## Using an enum for the options

To use an [enum's labels and descriptions](../resources/enums#using-an-enum-for-options) as options, pass its `VARIANTS` to `options()`. The form submits the checked variants:

```rust
use filament::HasLabel;
use filament::forms::CheckboxList;
use laravel::Enum;
use serde::{Deserialize, Serialize};

#[derive(Clone, Copy, Serialize, Deserialize, laravel::Enum)]
#[serde(rename_all = "snake_case")]
enum Status {
    Draft,
    Reviewing,
    Published,
}

impl HasLabel for Status {
    fn label(&self) -> String {
        match self {
            Self::Draft => "Draft",
            Self::Reviewing => "Reviewing",
            Self::Published => "Published",
        }
        .to_owned()
    }
}

CheckboxList::new("statuses").options(Status::VARIANTS)
```

To offer only some variants, pass just those, such as `.options([Status::Draft, Status::Reviewing])`. A nonempty `descriptions()` map replaces all the enum's descriptions.

When you build the field [from an attribute](../resources/attributes#building-components-from-attributes) with `CheckboxList::from_attribute()`, it uses the attribute's options. Settings on the component override them.

## Splitting options into columns

Use [`columns()`](../schemas/layouts#grid-system) with a fixed count or breakpoint pairs to arrange options in a responsive grid:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .columns(2)
```

### Setting the grid direction

By default, the options run down each column. Use `grid_direction(GridDirection::Row)` to list them across each row instead:

```rust
use filament::forms::CheckboxList;
use filament::schemas::Breakpoint;
use filament::GridDirection;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .columns([(Breakpoint::Md, 2), (Breakpoint::Xl, 4)])
    .grid_direction(GridDirection::Row)
```

<DynamicSetting language="rust" methods="grid_direction()" expressions="browser" />

Use `without_grid_direction()` to restore the default.

## Searching options

Use `searchable(true)` to show a search input above the options. The browser filters the options by their label and description, ignoring case and accents:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .searchable(true)
```

<DynamicSetting language="rust" methods="searchable()" expressions="browser" />

Checked options stay checked when the search hides them.

### Setting a custom search prompt

Use `search_prompt()` to change the search input's placeholder, which also labels it for screen readers:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .searchable(true)
    .search_prompt("Search for a technology")
```

<DynamicSetting language="rust" methods="search_prompt()" expressions="browser" />

Blank text restores the default.

### Setting a custom no search results message

Use `no_search_results_message()` to change the text shown when no option matches the search:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .searchable(true)
    .no_search_results_message("No technologies found.")
```

<DynamicSetting language="rust" methods="no_search_results_message()" expressions="browser" />

## Bulk toggling checkboxes

Use `bulk_toggleable(true)` to add **Select all** and **Deselect all** buttons:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .bulk_toggleable(true)
```

<DynamicSetting language="rust" methods="bulk_toggleable()" expressions="browser" />

The buttons change only the enabled options that the search shows, and each button hides when it would change nothing. Select all stops at [`max_items()`](#number-of-checked-items-validation).

### Customizing the bulk toggle buttons

Use `select_all_action()` or `deselect_all_action()` to customize a button. The closure receives the default `Action` and returns it:

```rust
use filament::actions::Action;
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .bulk_toggleable(true)
    .select_all_action(|action: Action| action.label("Select all technologies"))
```

To read the form, pass an async closure that also receives the `Context`, such as `|context: Context, action: Action| async move { Ok(action) }`. Calling a method again replaces its customization, and passing `true` restores the default button. The buttons check options in the browser without making a request, so they don't support confirmation modals.

## Disabling specific options

Use `disable_option_when()` to disable an option based on its value or plain-text label:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
    .options([
        ("tailwind", "Tailwind CSS"),
        ("alpine", "Alpine.js"),
        ("laravel", "Laravel"),
        ("livewire", "Laravel Livewire"),
    ])
    .disable_option_when(|_, value, _| async move { Ok(value == "livewire") })
```

<DynamicSetting language="rust" methods="disable_option_when() merge_disable_option_when()" expressions="none" />

Use `merge_disable_option_when()` to add another condition instead of replacing the previous one. Pass `true` to `disable_option_when()` to disable all options or `false` to clear the conditions. You may also disable an option with `SelectOption::new("livewire", "Laravel Livewire").disabled(true)`. When a condition disables options, Filament evaluates option expressions on the server. Make any fields the options depend on [live](live-updates).

Filament validates each submitted value against the currently enabled options. Inside a callback, use `enabled_options(&context).await?` to get their labels keyed by value:

```rust
use filament::Context;
use filament::forms::CheckboxList;

let technologies = CheckboxList::new("technologies")
    .options([("laravel", "Laravel"), ("livewire", "Laravel Livewire")]);

technologies.clone()
    .helper_text(move |context: Context| {
        let technologies = technologies.clone();

        async move {
            let count = technologies.enabled_options(&context).await?.len();

            Ok(format!("{count} technologies available."))
        }
    })
```

## Using HTML in option labels

Strings display as plain text. Pass an `HtmlString` to format an option:

```rust
use filament::forms::{CheckboxList, SelectOption};
use filament::HtmlString;

CheckboxList::new("technologies")
    .options([
        SelectOption::new("tailwind", HtmlString::new("<span class=\"text-blue-500\">Tailwind CSS</span>")),
        SelectOption::new("laravel", HtmlString::new("<strong>Laravel</strong>")),
    ])
```

Filament keeps inline formatting and CSS classes but removes links. Escape user input before including it in HTML. Search, screen readers and `disable_option_when()` use the text without markup.

## Integrating with a model relationship

Use `relationship()` to load and save the options of a `BelongsToMany` relationship on the form's [subject](subjects). Pass the relationship method and the column to use for option labels:

```rust
use crate::models::{Role, User};
use filament::forms::CheckboxList;

CheckboxList::new("roles")
    .relationship(User::roles, Role::name)
```

Users may choose any record in the relationship query unless you [restrict the options](#restricting-which-records-users-may-choose).

With [model persistence](persistence), Filament loads the checked records and saves the links when creating or updating the parent. Filament only changes links within the query that the user may manage, so links the user can't see stay unchanged. Use `submitted(false)` to leave the relationship unchanged.

The list shows up to 100 records. If the user may choose more, Filament disables the list and explains why. Saving other changes leaves all links and their pivot data untouched.

### Customizing the relationship query

Use `relationship_modify_query_using()` to filter or order the options. The closure receives the `Context`, which can read other fields, and the query:

```rust
use crate::models::{Role, User};
use filament::forms::CheckboxList;
use laravel::db::Builder;

CheckboxList::new("roles")
    .relationship(User::roles, Role::name)
    .relationship_modify_query_using(|_, query: Builder<Role>| async move {
        Ok(query.filter(Role::active.eq(true)))
    })
```

Options are ordered by the title column unless your query orders them.

### Restricting which records users may choose

Use `authorize_option_using()` to decide which related records each user may choose. Return `Ok(true)` or an allowed `Access` for the record. Filament lists only those records and checks the checked records again when saving:

```rust
use crate::models::{Role, User};
use filament::forms::CheckboxList;

CheckboxList::new("roles")
    .relationship(User::roles, Role::name)
    .authorize_option_using(|_, record: Role| async move { Ok(record.assignable) })
```

The callback's `Context` also gives you the form's subject, such as `context.subject::<User>()`. Use `without_authorize_option_using()` to remove the restriction.

### Customizing the relationship option labels

Use `get_option_label_from_record_using()` to build each label from the related record. `relationship_without_title()` requires this callback and orders the options by the related key:

```rust
use crate::models::{Role, User};
use filament::forms::CheckboxList;

CheckboxList::new("roles")
    .relationship_without_title(User::roles)
    .get_option_label_from_record_using(|_, record: Role| async move {
        Ok(record.name.to_uppercase())
    })
```

Use `without_get_option_label_from_record_using()` to restore the title column as the label.

### Customizing the relationship option descriptions

Use `get_option_description_from_record_using()` to show a description from each related record below its label:

```rust
use crate::models::{Role, User};
use filament::forms::CheckboxList;

CheckboxList::new("roles")
    .relationship(User::roles, Role::name)
    .get_option_description_from_record_using(|_, record: Role| async move { Ok(record.summary) })
```

Blank text shows no description. `descriptions()` overrides these descriptions, and `without_get_option_description_from_record_using()` removes them.

### Saving pivot data to the relationship

Use `pivot_data()` to set extra columns on new and retained links:

```rust
use crate::models::{Role, User};
use filament::forms::CheckboxList;
use serde_json::json;

CheckboxList::new("roles")
    .relationship(User::roles, Role::name)
    .pivot_data(json!({ "source": "admin" }))
```

<DynamicSetting language="rust" methods="pivot_data()" expressions="server" />

To store the checked values in one column of a link instead, build the field with [`from_pivot_attribute()`](../actions/relationships#creating-with-pivot-attributes) in a related create or edit action. Declare that column on the relationship's `#[join_row]` as `Option<Json<Vec<String>>>`, and define the attribute from that field, such as `Attribute::field("languages", |row: &Skills| &row.languages)`, so Filament accepts a list and stores it as JSON. An attribute defined from a name alone accepts a single value.

## Preventing duplicate choices in a repeater

Use [`disable_options_when_selected_in_sibling_repeater_items()`](repeater#disabling-options-when-they-are-already-selected-in-another-item) to disable options checked in other items. To clear the previous choice instead, use [`fix_indistinct_state(true)`](repeater#automatically-fixing-indistinct-state). Both methods enable `distinct()` and `live(true)`.

```rust
use filament::forms::{CheckboxList, Repeater};

Repeater::new("teams")
    .schema([CheckboxList::new("members")
        .options([("ada", "Ada"), ("grace", "Grace"), ("linus", "Linus")])
        .disable_options_when_selected_in_sibling_repeater_items()])
```

## Checkbox list validation

As well as all rules listed on the [forms](overview#validating-fields) page, there are additional rules that are specific to checkbox lists.

### Valid options validation

Filament always validates that each checked value is one of the enabled options, and rejects repeated values.

### Number of checked items validation

Use `min_items()` and `max_items()` to validate how many options the user checks:

```rust
use filament::forms::CheckboxList;

CheckboxList::new("technologies")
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

Once the user checks `max_items()` options, the others can't be checked.
