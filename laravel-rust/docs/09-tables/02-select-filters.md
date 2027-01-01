---
title: Select filters
---

## Introduction

Use `SelectFilter` to filter a table by a set of options. By default, it matches the attribute with the same name:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

Table::new()
    .filters([SelectFilter::new("status")
        .options([
            ("draft", "Draft"),
            ("reviewing", "Reviewing"),
            ("published", "Published"),
        ])])
```

You may also pass [an enum's variants](../resources/enums#using-an-enum-for-options) or a callback receiving the caller to `options()`. Filament rejects a value that isn't one of the options, in the table, `paginate()` and the [API](../resources/api).

## Customizing the attribute used by a select filter

Use `attribute()` to match a different attribute:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::Project;

Table::new()
    .filters([SelectFilter::new("state")
        .options([("open", "Open"), ("closed", "Closed")])
        .attribute(Project::status)])
```

## Multi-select filters

Use `multiple()` to let users choose several options. A record matches if it matches any chosen option:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

Table::new()
    .filters([SelectFilter::new("status")
        .multiple(true)
        .options([
            ("draft", "Draft"),
            ("reviewing", "Reviewing"),
            ("published", "Published"),
        ])])
```

Pass several values to the API by repeating the parameter, as in `?filter[status][]=draft&filter[status][]=reviewing`. When you [supply your own records](overview#supplying-your-own-records), `options.filters["status"]` holds the array of chosen values.

<DynamicSetting language="rust" methods="multiple()" expressions="none" />

## Relationship select filters

Use `relationship()` to load the options from a belongs-to or belongs-to-many relationship of the table's model. The second argument is the column that labels each option. `authorize_option_using()` is required: return `Ok(true)` or an allowed `Access` for each related record the user may choose:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })])
```

Filament checks each option when listing it and checks every chosen record again before filtering. A relationship filter isn't one attribute, so register it only for users who may filter by the relationship. Filament loads the options a page at a time as the user scrolls.

### Searching select filter options

Use `searchable()` to let users search the options. To search other columns of the related model, pass them:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
        .searchable([User::name, User::email])])
```

A multiple relationship filter is searchable unless you call `searchable(false)`. Filament labels chosen records even when they're outside the current results.

### Preloading the select filter relationship options

A searchable relationship filter starts without options. Use `preload()` to list them before the user searches:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
        .searchable(true)
        .preload(true)])
```

<DynamicSetting language="rust" methods="searchable() preload()" expressions="none" />

### Filtering empty relationships

By default, a chosen option only matches records with a related record. Use `empty_relationship_option(true)` to add a "None" option that matches records without one:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
        .empty_relationship_option(true)])
```

Use `empty_relationship_option_label()` to rename the option:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
        .empty_relationship_option(true)
        .empty_relationship_option_label("No author")])
```

The empty option has the value `__empty`, as in `?filter[author]=__empty`.

<DynamicSetting language="rust" methods="empty_relationship_option_label()" expressions="none" />

### Customizing relationship option labels

Use `get_option_label_from_record_using()` to label each option from its related record. The filter indicator uses the same labels. To order and search by the related key instead of a title column, use `relationship_without_title()`:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship_without_title(Post::author)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
        .get_option_label_from_record_using(|_, record: User| async move {
            Ok(format!("{} ({})", record.name, record.email))
        })])
```

### Customizing the select filter relationship query

Use `relationship_modify_query_using()` to modify the query that retrieves the options. Its third argument contains the search term, or `None` outside a search. Filament only accepts chosen records that this query returns:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;
use laravel::db::Builder;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .relationship_modify_query_using(|_, query: Builder<User>, _| async move {
            Ok(query.filter(User::editor.eq(true)))
        })
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })])
```

Call it after `relationship()`, which replaces an earlier query modifier.

## Disabling placeholder selection

Use `selectable_placeholder(false)` to stop users from choosing the placeholder to clear the filter. Users can still clear it by removing its indicator or choosing **Reset**:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

Table::new()
    .filters([SelectFilter::new("status")
        .options([
            ("draft", "Draft"),
            ("reviewing", "Reviewing"),
            ("published", "Published"),
        ])
        .default("draft")
        .selectable_placeholder(false)])
```

## Using the JavaScript select

A single select filter with fixed options uses the browser's native control unless it's searchable. Use `native(false)` to use the JavaScript select instead:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

Table::new()
    .filters([SelectFilter::new("status")
        .options([
            ("draft", "Draft"),
            ("reviewing", "Reviewing"),
            ("published", "Published"),
        ])
        .native(false)])
```

<DynamicSetting language="rust" methods="native()" expressions="none" />

## Limiting the number of options

Use `options_limit()` to change how many options a searchable filter displays, or how many options a relationship filter loads at a time. The default is 50:

```rust
use filament::resources::filters::SelectFilter;
use filament::tables::Table;

use crate::models::{Post, User};

Table::new()
    .filters([SelectFilter::new("author")
        .relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
        .searchable(true)
        .options_limit(20)])
```

<DynamicSetting language="rust" methods="selectable_placeholder() options_limit()" expressions="none" />
