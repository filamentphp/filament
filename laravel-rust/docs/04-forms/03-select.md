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

The form submits the chosen option's value, or `null` when nothing is chosen. Numbers submit numbers, and text submits text. See [using typed values](#using-typed-values).

## Enabling the JavaScript select

By default, a single select uses the browser's native control. Use `native(false)` to use the JavaScript select instead. Searching, pagination, multiple selection, HTML option labels and option descriptions enable it automatically.

```rust
use filament::forms::Select;

Select::new("status")
    .options([("draft", "Draft"), ("review", "In review")])
    .native(false)
```

<DynamicSetting language="rust" methods="native()" expressions="browser" />

### Customizing the loading placeholder

Use `loading_placeholder()` to show text in place of the chosen option or placeholder while the JavaScript select loads. Use `without_loading_placeholder()` to show the chosen option again. To change the message while searching for options, use [`searching_message()`](#setting-a-custom-searching-message).

```rust
use filament::forms::Select;

Select::new("author_id")
    .searchable(true)
    .loading_placeholder("Loading authors…")
```

<DynamicSetting language="rust" methods="loading_placeholder()" expressions="browser" />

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

To search a database instead of filtering options in the browser, use `searchable(true)` and pass `SelectOptions::remote()` to `options()`. Filament passes `None` when rendering the initial options and `Some(search)` with the user's text when searching.

Remote options require `get_option_labels_using()`. It receives the chosen values as a `Vec<String>` and returns their options, for a single select as well as a multiple one:

```rust
use filament::forms::{Select, SelectOption, SelectOptions};

use crate::models::User;

Select::new("author_id")
    .searchable(true)
    .options(SelectOptions::remote(|_, search| async move {
        let mut query = User::query();
        if let Some(search) = search {
            query = query.filter(User::email.contains(&search));
        }

        let users = query
            .order_by(User::id.desc())
            .limit(50)
            .get()
            .await?;

        Ok(users
            .into_iter()
            .map(|user| SelectOption::new(user.id.to_string(), user.email))
            .collect())
    }))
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

<DynamicSetting language="rust" methods="options() get_option_labels_using()" expressions="none" />

Filament rejects a submitted value whose option `get_option_labels_using()` doesn't return, so return only the options the user may choose. It may return options that are [disabled](#disabling-specific-options). Apply the same authorization to both queries. A select that searches the server accepts at most 100 values.

This example shows the newest users before the user types. To wait until the user searches before querying the database, return `Ok(Vec::new())` when `search` is `None`.

### Paginating options

Use `SelectOptions::paginated()` to load the first page when the list opens and more options as users scroll or move through the list with the arrow keys. The callback receives the context, the optional search text, the page number starting at `1`, and the [number of options per page](#limiting-the-number-of-options) (50 by default).

Pagination works without `searchable(true)`. Add it to let users search as well. The callback receives `None` while users browse without searching:

```rust
use filament::forms::{Select, SelectOption, SelectOptionPage, SelectOptions};

use crate::models::User;

Select::new("author_id")
    .searchable(true)
    .options_limit(25)
    .options(SelectOptions::paginated(|_, search, page, per_page| async move {
        let mut query = User::query().filter(User::editor.eq(true));
        if let Some(search) = search {
            query = query.filter(User::email.contains(&search));
        }

        let authors = query
            .order_by(User::email.asc())
            .order_by(User::id.asc())
            .simple_paginate(per_page)
            .page(page)
            .await?;

        let has_more = authors.has_more_pages();
        let options = authors.into_items().into_iter().map(|user| (user.id, user.email));

        Ok(SelectOptionPage::new(options, has_more))
    }))
    .get_option_labels_using(|_, values| async move {
        let ids: Vec<u64> = values.iter().filter_map(|value| value.parse().ok()).collect();
        let authors = User::query()
            .filter(User::editor.eq(true))
            .filter(User::id.is_in(ids))
            .get()
            .await?;

        Ok(authors
            .into_iter()
            .map(|user| SelectOption::new(user.id, user.email))
            .collect())
    })
```

<DynamicSetting language="rust" methods="options() get_option_labels_using()" expressions="none" />

Use a stable order, such as `email` followed by `id` when email addresses can repeat. Use `simple_paginate()` to avoid counting all matches.

Return at most `per_page` options. [Group headings](#grouping-options) don't count towards the limit, and a group may span pages.

`get_option_labels_using()` is still required. Look up all chosen values in one query with the same eligibility restrictions, regardless of the current search or page.

The last call to `options()` replaces the previous one. When switching back to local options, clear the label callback with `without_option_labels_using()`.

### Setting a custom no search results message

You may change the message shown when no options match the search, using the `no_search_results_message()` method:

```rust
use filament::forms::Select;

Select::new("author_id")
    .searchable(true)
    .no_search_results_message("No authors found.")
```

### Setting a custom no options message

Use `no_options_message()` to change the message shown when the JavaScript select has no options:

```rust
use filament::forms::Select;

Select::new("author_id")
    .native(false)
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

You may change the message shown while options load during browsing or searching, using the `searching_message()` method:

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

use filament::forms::{Select, SelectOptions};

Select::new("author_id")
    .searchable(true)
    .options(SelectOptions::remote(|_, _| async { Ok(Vec::new()) }))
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

The form submits a list of the chosen options' values, or an empty list when nothing is chosen.

A multi-select is searchable by default. Use `searchable(false)` to show the options without a search input. Selects with [remote options](#returning-custom-search-results) or [paginated options](#paginating-options) search only when you call `searchable(true)`.

## Using typed values

The browser holds each option's value as text. After validation, the form submits the chosen option's own value, such as a number, an enum's variant or a bool. Validation rules, and callbacks and expressions that read the field before submission, see the text, such as `"2"`.

This select submits the number `2` when **High** is chosen:

```rust
use filament::forms::Select;

Select::new("priority")
    .options([
        (1, "Low"),
        (2, "High"),
    ])
```

Pass an [enum's variants](#using-an-enum-for-the-options) to submit the chosen variant. `SelectOption::new()` accepts any value that serializes as text, a number or a bool, and the form submits it as it serializes:

```rust
use filament::forms::{Select, SelectOption};

Select::new("discount")
    .options([
        SelectOption::new(0.1, "10%"),
        SelectOption::new(0.25, "25%"),
    ])
```

A value that isn't one of the options fails validation. Options returned by [`get_option_labels_using()`](#returning-custom-search-results) submit their values the same way.

### Setting boolean options

Use `boolean()` for **Yes** and **No** options. The form submits `true`, `false`, or `null` when nothing is chosen. Use an `Option<bool>` in a [typed submit handler](overview#submitting-a-form) to distinguish `false` from `null`. When reading the field in a callback or expression before submission, use `"1"` for **Yes** and `"0"` for **No**.

```rust
use filament::forms::Select;

Select::new("is_public")
    .boolean()
```

You may customize either label with `boolean_true_label()` or `boolean_false_label()`:

```rust
use filament::forms::Select;

Select::new("is_public")
    .boolean()
    .boolean_true_label("Public")
    .boolean_false_label("Private")
```

Calling `options()` afterwards replaces the boolean options.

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

To use an [enum's labels and descriptions](../resources/enums#using-an-enum-for-options) as options, derive `laravel::Enum`, implement `filament::HasLabel`, and pass its `VARIANTS` to `options()`:

```rust
use filament::HasLabel;
use filament::forms::Select;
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

Select::new("status").options(Status::VARIANTS)
```

Each option's value is the variant as it serializes, such as `"reviewing"`, and the form submits the chosen variant, which deserializes into a `Status` field of a [typed submit handler](overview#submitting-a-form). To offer only some variants, pass just those, such as `.options([Status::Draft, Status::Reviewing])` or `.options(&Status::VARIANTS[..2])`.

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

## Integrating with a model relationship

Use `relationship()` to get options from a `BelongsTo` relationship on the form's [subject](subjects). Pass the relationship method and the column to use for option labels:

```rust
use crate::models::{Post, User};
use filament::forms::Select;

Select::new(Post::author_id)
    .relationship(Post::author, User::name)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
```

`authorize_option_using()` is required. Return `Ok(true)` or an allowed `Access` for each record the user may choose. Filament checks access when displaying choices and again when saving. Filament loads the options a page at a time as the user scrolls, using the JavaScript select. [`options_limit()`](#limiting-the-number-of-options) sets the page size.

With [model persistence](persistence), pass the typed foreign key to `Select::new()` or `attribute()`. The relationship must reference the related model's primary key. Use a nullable foreign key to allow clearing the selection without deleting the record.

If the current record is outside the options query or access is denied, the field appears empty and cannot clear or replace that link. Use `submitted(false)` to leave a relationship unchanged.

A `BelongsToMany` relationship makes the select multiple:

```rust
use crate::models::{Post, Tag};
use filament::forms::Select;

Select::new("tags")
    .relationship(Post::tags, Tag::name)
    .authorize_option_using(|_, record: Tag| async move { Ok(record.active) })
```

Filament only changes links within the query that the user may manage. To clear those links, submit `[]`. When editing an existing record, `null` leaves the links unchanged.

You can select up to 100 records, even when search is off. If the user can manage more than 100 existing links, Filament disables the select and explains why instead of sending the selected IDs to the browser. Saving other changes leaves all links and their pivot data untouched.

### Searching relationship options across multiple columns

Pass column names or typed columns to `searchable()` to search more than the title column:

```rust
use crate::models::{Post, User};
use filament::forms::Select;

Select::new(Post::author_id)
    .relationship(Post::author, User::name)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .searchable([User::name, User::email])
```

Multiple relationship selects are searchable by default. Use `searchable(false)` to browse every option instead. Filament looks up selected labels together, including records outside the search results.

Use `force_search_case_insensitive(false)` to use your database's `LIKE` behavior, which may still ignore case. Pass `true` to restore the default.

For relationship selects, Filament evaluates `searchable()` expressions on the server together with the options. Use `live(true)` on the field the expression reads to update the search mode when it changes.

### Preloading relationship options

A searchable relationship select starts without options. Use `preload(true)` to list them before the user searches and when they clear the search:

```rust
use crate::models::{Post, User};
use filament::forms::Select;

Select::new(Post::author_id)
    .relationship(Post::author, "name")
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .searchable(true)
    .preload(true)
```

<DynamicSetting language="rust" methods="preload() force_search_case_insensitive()" expressions="server" />

For [custom search results](#returning-custom-search-results), use `options()` to provide the starting list directly.

### Excluding the current record

Use `relationship_ignore_record(true)` on a self-referencing relationship to prevent a record from selecting itself.

### Customizing the relationship query

Use `relationship_modify_query_using()` to filter or order the options. Its third argument contains the search term, or `None` outside a search:

```rust
use crate::models::{Post, User};
use filament::forms::Select;
use laravel::db::Builder;

Select::new(Post::author_id)
    .relationship(Post::author, User::name)
    .relationship_modify_query_using(|_, query: Builder<User>, _| async move {
        Ok(query.order_by(User::name.desc()))
    })
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
```

If your query uses `offset()` or `limit()`, Filament pages and searches only within those rows, in the query's order. Use `options_limit()` instead to set the page size without restricting which records you can select.

### Customizing the relationship option labels

Use `get_option_label_from_record_using()` to build a label from the authorized record. `relationship_without_title()` requires this callback and uses the related key for ordering and searching:

```rust
use crate::models::{Post, User};
use filament::forms::Select;

Select::new(Post::author_id)
    .relationship_without_title(Post::author)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .get_option_label_from_record_using(|_, record: User| async move {
        Ok(format!("{} ({})", record.name, record.email))
    })
```

With `relationship()`, the title column can also be a callback, such as `|_: Context| async { Ok(User::name.into()) }`. Use `without_get_option_label_from_record_using()` to restore the title column as the label.

### Saving pivot data to the relationship

Use `pivot_data()` to set extra columns on new and retained links. Laravel manages `created_at` and `updated_at` if the relationship's join row defines them:

```rust
use crate::models::{Post, Tag};
use filament::forms::Select;
use serde_json::json;

Select::new("tags")
    .relationship(Post::tags, Tag::name)
    .authorize_option_using(|_, record: Tag| async move { Ok(record.active) })
    .pivot_data(json!({ "role": "editor" }))
```

<DynamicSetting language="rust" methods="pivot_data()" expressions="server" />

You can also [link existing records in a custom field](custom-fields#linking-existing-records).

## Selecting records from a table in a modal

Use `ModalTableSelect` when you need more than a label to choose a record. Pass a [table](../09-tables/01-overview) to `table_configuration()`:

```rust
use crate::models::{Post, User};
use filament::forms::ModalTableSelect;
use filament::tables::{Table, TextColumn};

fn users_table() -> Table {
    Table::new()
        .columns([
            TextColumn::new(User::name)
                .searchable(true)
                .sortable(true),
            TextColumn::new(User::email)
                .searchable(true),
        ])
        .paginated([10, 25])
}

ModalTableSelect::new(Post::author_id)
    .relationship(Post::author, User::name)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .table_configuration(users_table())
    .get_option_label_from_record_using(|_, record: User| async move {
        Ok(format!("{} ({})", record.name, record.email))
    })
```

The table uses the related model's primary key. Table restrictions only affect browsing. On save, Filament checks every submitted value against the field's [relationship query](#customizing-the-relationship-query) (`relationship_modify_query_using()`) and `authorize_option_using()`.

<DynamicSetting language="rust" methods="table_configuration()" expressions="none" />

Numbered pages require checking every matching record to count the choices. For large tables, use [simple pagination](../09-tables/01-overview#using-simple-pagination) to skip the count.

### Passing arguments to the table

You may pass values to the table with `table_arguments(json!({ "department": "Support" }))` and read them with `context.arguments()` in a table callback.

<DynamicSetting language="rust" methods="table_arguments()" expressions="server" />

### Reusing a resource table

You may pass a registered resource's table directly. The modal keeps the resource's query restrictions and displays a read-only table without record or bulk actions:

```rust
use crate::models::{Post, User};
use filament::forms::ModalTableSelect;
use filament::resources::Resource;
use filament::tables::TextColumn;

let users = Resource::<User, User>::new(User::query)
    .table(|table| table.columns([TextColumn::new(User::name), TextColumn::new(User::email)]));

ModalTableSelect::new(Post::author_id)
    .relationship(Post::author, User::name)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .table_configuration(users.get_table())
```

### Selecting multiple records

A `BelongsToMany` relationship allows multiple choices. Users can review and remove choices across pages, searches and filters before confirming. Canceling leaves the field unchanged.

```rust
use crate::models::{Post, Tag};
use filament::Color;
use filament::forms::ModalTableSelect;
use filament::tables::{Table, TextColumn};

ModalTableSelect::new("tags")
    .relationship(Post::tags, Tag::name)
    .authorize_option_using(|_, record: Tag| async move { Ok(record.active) })
    .table_configuration(Table::new().columns([TextColumn::new(Tag::name)]))
    .max_items(5)
    .badge_color(Color::Success)
```

By default, the field displays multiple choices as badges and a single choice as text. Use `badge(false)` for comma-separated labels or `badge(true)` for a single badge.

<DynamicSetting language="rust" methods="badge() badge_color()" expressions="browser" />

### Customizing the selection action

Use `select_action()` to change the button label or customize the modal:

```rust
use crate::models::{Post, User};
use filament::actions::Action;
use filament::forms::ModalTableSelect;
use filament::schemas::Modal;
use filament::tables::{Table, TextColumn};

ModalTableSelect::new(Post::author_id)
    .relationship(Post::author, User::name)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .table_configuration(Table::new().columns([TextColumn::new(User::name)]))
    .select_action(|action: Action| {
        action
            .label("Choose author")
            .modal(|modal: Modal| {
                modal
                    .heading("Choose the author of this post")
                    .slide_over(false)
            })
    })
```

## Creating a new option in a modal

Use `create_option_form()` to add a button beside the select that opens a modal. On a [relationship select](#integrating-with-a-model-relationship), Filament creates the related record and selects it without submitting the parent form. Use the related model's typed columns, just as you would for [model persistence](persistence):

```rust
use crate::models::{Post, Tag, User};
use filament::Context;
use filament::actions::Action;
use filament::forms::{Select, TextInput};

Select::new("tags")
    .relationship(Post::tags, Tag::name)
    .authorize_option_using(|_, record: Tag| async move { Ok(record.active) })
    .create_option_form([TextInput::new(Tag::name)
        .required(true)])
    .create_option_action(|action: Action| action
        .authorize(|context: Context| async move {
            Ok(context.request().user::<User>().await?.is_some_and(|user| user.editor))
        }))
```

[Authorize](../actions/overview#authorizing-and-controlling-execution) creation and updates on the actions separately from permission to select a record. Filament rolls back an automatic save if the record is no longer an eligible option in the scoped relationship or an edit changes its key.

For non-nullable columns omitted from the form, set a database default and mark the model field with `#[default]`. For example, new tags here need to be active by default.

### Customizing option creation

Use `create_option_using()` to override automatic creation or to create an option without a relationship. Return its key as a non-empty string or an integer.

This example stores draft categories in the user's session:

```rust
use std::collections::BTreeMap;

use filament::Context;
use filament::actions::Action;
use filament::forms::{Select, SelectOption, TextInput};
use serde::Deserialize;

use crate::models::User;

#[derive(Deserialize)]
struct Category {
    name: String,
}

Select::new("category_id")
    .options(|context: Context| async move {
        let categories: BTreeMap<String, String> = context.request().session()?.get("categories").unwrap_or_default();
        Ok(categories.into_iter().map(SelectOption::from).collect())
    })
    .create_option_form([TextInput::new("name")
        .required(true)])
    .create_option_action(|action: Action| action
        .authorize(|context: Context| async move {
            Ok(context.request().user::<User>().await?.is_some())
        })
        .label("Add category"))
    .create_option_using(|context, data: Category| async move {
        let session = context.request().session()?;
        let mut categories: BTreeMap<String, String> = session.get("categories").unwrap_or_default();
        let id = categories.len() + 1;
        categories.insert(id.to_string(), data.name);
        session.put("categories", categories);
        Ok(id)
    })
```

<DynamicSetting language="rust" methods="create_option_form() create_option_using()" expressions="none" />

Filament selects the new option or appends it to a multiple select. Return it from `options()` or `get_option_labels_using()` so Filament can display and validate it.

On a multiple select, **Create & create another** resets the modal for the next option.

## Editing the selected option in a modal

Use `edit_option_form()` on a single select. For a relationship, Filament fills the form from the selected record and updates that record when you save. Use `manage_option_form()` to set both the create and edit forms at once:

```rust
use crate::models::{Post, User};
use filament::Context;
use filament::actions::Action;
use filament::forms::{Select, TextInput};

Select::new(Post::author_id)
    .relationship(Post::author, User::name)
    .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
    .edit_option_form([TextInput::new(User::name)
        .required(true)])
    .edit_option_action(|context: Context, action: Action, value: String| async move {
        let user = context.request().user::<User>().await?;

        Ok(action.authorize(user.is_some_and(|user| user.id.to_string() == value)))
    })
```

### Customizing option editing

Use `fill_edit_option_action_form_using()` to override the initial values and `update_option_using()` to override saving. Without a relationship, supply the update callback yourself.

```rust
use std::collections::BTreeMap;

use filament::Context;
use filament::actions::Action;
use filament::forms::{Select, SelectOption, TextInput};
use filament::schemas::Modal;
use serde::Deserialize;
use serde_json::json;

use crate::models::User;

#[derive(Deserialize)]
struct Category {
    name: String,
}

fn categories(context: &Context) -> laravel::Result<BTreeMap<String, String>> {
    Ok(context.request().session()?.get("categories").unwrap_or_default())
}

Select::new("category_id")
    .options(|context: Context| async move {
        Ok(categories(&context)?.into_iter().map(SelectOption::from).collect())
    })
    .edit_option_form([TextInput::new("name")
        .required(true)])
    .edit_option_action(|context: Context, action: Action, value: String| async move {
        let user = context.request().user::<User>().await?;
        Ok(action
            .authorize(user.is_some() && categories(&context)?.contains_key(&value))
            .label("Rename category")
            .modal(|modal: Modal| modal.submit_action_label("Rename")))
    })
    .fill_edit_option_action_form_using(|context, value| async move {
        Ok(json!({"name": categories(&context)?[&value]}))
    })
    .update_option_using(|context, value, data: Category| async move {
        let mut categories = categories(&context)?;
        categories.insert(value, data.name);
        context.request().session()?.put("categories", categories);
        Ok(())
    })
```

<DynamicSetting language="rust" methods="edit_option_form() fill_edit_option_action_form_using() update_option_using()" expressions="none" />

Only enabled choices returned by `options()` or `get_option_labels_using()` can be edited. Restrict those queries to records the user may see. Filament checks authorization for the selected record again when the user saves.

An edit form, or a create form on a multiple select, makes the field [live](live-updates) even if you call `live(false)`. Filament also sends pending changes to refresh the buttons when a browser expression switches between single and multiple selection, changes the item limit on a multiple select, or enables or disables the selected option on a single select.

Use `without_create_option_form()` or `without_edit_option_form()` to remove one button, or `without_manage_option_form()` to remove both. To clear a fill or save callback, use `without_fill_edit_option_action_form_using()`, `without_create_option_using()` or `without_update_option_using()`.

### Customizing the select action objects

Customize each button and its modal in the same callback that authorizes the action, as shown above. Calling `create_option_action()` or `edit_option_action()` again replaces that method's previous callback.

On a select with option forms, `manage_option_actions()` runs before each action's own callback:

```rust
use filament::Color;
use filament::actions::Action;
use filament::forms::Select;

fn customize_category_select(select: Select) -> Select {
    select
        .create_option_modal_heading("Add category")
        .edit_option_modal_heading("Rename category")
        .manage_option_actions(|action: Action| action.color(Color::Primary))
}
```

<DynamicSetting language="rust" methods="create_option_modal_heading() edit_option_modal_heading()" expressions="server" />
<DynamicSetting language="rust" methods="manage_option_form() manage_option_actions() create_option_action() edit_option_action()" expressions="none" />

Use `without_manage_option_actions()`, `without_create_option_action()` or `without_edit_option_action()` to clear the corresponding callback. Use `without_create_option_modal_heading()` or `without_edit_option_modal_heading()` to restore **Create** or **Edit**.

## Using HTML in option labels

Strings display as plain text. Pass an `HtmlString` to format an option, including in custom search results and selected labels:

```rust
use filament::HtmlString;
use filament::forms::{Select, SelectOption};

Select::new("author_id")
    .options([
        SelectOption::new("1", HtmlString::new("<strong>Ada</strong> · Owner")),
        SelectOption::new("2", "Grace"),
    ])
```

Filament keeps inline formatting and CSS classes but removes links. Escape user input before including it in HTML. Local search, screen readers, `SelectOption::label()` and `disable_option_when()` use the text without markup.

## Wrap or truncate option labels

In the JavaScript select, long option labels wrap by default. You may truncate them instead:

```rust
use filament::forms::Select;

Select::new("truncate")
    .native(false)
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

You can limit the number of options that are displayed in a searchable select or multi-select using the `options_limit()` method. The default is 50. For [paginated options](#paginating-options) and relationships, this limit applies to each page:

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
