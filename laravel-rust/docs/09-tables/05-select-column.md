---
title: Select column
---

## Introduction

A select column saves the chosen option as soon as you change it. Filament refreshes just that row, keeping your page, sort order and filters:

```rust
use filament::tables::{SelectColumn, Table, TextColumn};

use crate::models::Project;

fn projects<A>(table: Table<A>) -> Table<A> {
    table.columns((
        TextColumn::new(Project::name),
        SelectColumn::new(Project::status)
            .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")]),
    ))
}
```

Pass the model's typed column to save changes automatically. If you pass a string name instead, [provide a save callback](#customizing-how-the-value-is-saved).

Resource tables check the resource's edit permission for each record. On a [standalone query](overview#displaying-records-from-a-query), use `authorize()` to check who may update the model. The column accepts only an option the user may currently choose, including when the browser sends another value.

The column takes the same options as a [select field](../forms/select): a list, an enum's variants, `SelectOption` values or groups of options. Filament loads a closure's options once for the whole column, unless you [turn that off](#remembering-options).

<DynamicSetting language="rust" methods="options()" expressions="server" />

## Enabling the JavaScript select

The column uses the browser's native select. You may use the JavaScript select instead:

```rust
use filament::tables::SelectColumn;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .native(false)
}
```

<DynamicSetting language="rust" methods="native()" expressions="server" />

## Searching options

You may let users filter the options by typing, using `searchable_options()`:

```rust
use filament::Context;
use filament::forms::SelectOption;
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .label("Author")
        .options(|_: Context| async move {
            let users = User::query().get().await?;

            Ok(users
                .into_iter()
                .map(|user| SelectOption::new(user.id.to_string(), user.name))
                .collect())
        })
        .searchable_options(true)
}
```

Search matches option labels, ignoring case and accents. Use `search_option_values(true)` to match option values too, or `search_option_labels(false)` to match only values.

<DynamicSetting language="rust" methods="searchable_options() search_option_labels() search_option_values()" expressions="server" />

### Returning custom search results

To search a database instead of filtering options in the browser, pass `SelectOptions::remote()` to `options()`, and use `get_option_labels_using()` to look up the chosen options. Filament passes `None` when rendering the initial options and `Some(search)` with the user's text when searching:

```rust
use filament::forms::{SelectOption, SelectOptions};
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .searchable_options(true)
        .options(SelectOptions::remote(|_, search| async move {
            let mut query = User::query();
            if let Some(search) = search {
                query = query.filter(User::name.contains(&search));
            }

            let users = query.order_by(User::name.asc()).limit(50).get().await?;

            Ok(users
                .into_iter()
                .map(|user| SelectOption::new(user.id.to_string(), user.name))
                .collect())
        }))
        .get_option_labels_using(|_, values: Vec<String>| async move {
            let ids: Vec<u64> = values.iter().filter_map(|value| value.parse().ok()).collect();
            let users = User::query().filter(User::id.is_in(ids)).get().await?;

            Ok(users
                .into_iter()
                .map(|user| SelectOption::new(user.id.to_string(), user.name))
                .collect())
        })
}
```

Filament rejects a value whose option `get_option_labels_using()` doesn't return, so return only the options the user may choose. The callbacks can read the row being edited with `context.subject()`. [Paginating options](../forms/select#paginating-options) works as it does for the select field.

### Customizing the search messages

Use `no_options_message()`, `no_options_search_results_message()`, `options_search_prompt()` and `options_searching_message()` to change the messages the JavaScript select shows:

```rust
use filament::tables::SelectColumn;

use crate::models::Post;

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .no_options_search_results_message("No authors found.")
        .options_search_prompt("Search authors by name")
        .options_searching_message("Searching authors…")
}
```

<DynamicSetting language="rust" methods="no_options_message() no_options_search_results_message() options_search_prompt() options_searching_message()" expressions="server" />

### Tweaking the search debounce

Filament waits 1000 milliseconds after the user stops typing before it searches the server. You can change this using `options_search_debounce()`:

```rust
use std::time::Duration;

use filament::tables::SelectColumn;

use crate::models::Post;

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_search_debounce(Duration::from_millis(500))
}
```

## Integrating with a model relationship

Use `options_relationship()` to get options from a `BelongsTo` relationship on each record. Pass the relationship method and the column to use for option labels:

```rust
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_relationship(Post::author, User::name)
        .searchable_options(true)
}
```

Users may choose any record in the relationship query unless you [restrict the options](#restricting-which-records-users-may-choose). Filament loads the options a page at a time when the user opens the select, and looks up the chosen record again when saving. A cell holds one value, so a `BelongsToMany` relationship isn't supported.

### Restricting which records users may choose

Use `authorize_option_using()` to decide which related records each user may choose. Return `Ok(true)` or an allowed `Access` for the record. Filament leaves out other records when listing options and rejects them when saving:

```rust
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_relationship(Post::author, User::name)
        .authorize_option_using(|_, record: User| async move { Ok(record.editor) })
}
```

The callback's `Context` also gives you the row's record, such as `context.subject::<Post>()`. Use `without_authorize_option_using()` to remove the restriction.

### Searching relationship options across multiple columns

Pass column names or typed columns to `searchable_options()` to search them instead of the title column:

```rust
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_relationship(Post::author, User::name)
        .searchable_options([User::name, User::email])
}
```

Search ignores case by default. Use `force_options_search_case_insensitive(false)` to use your database's `LIKE` behavior.

### Preloading relationship options

A searchable relationship select waits for the user to type. Use `preload_options(true)` to show the first page of options as soon as the user opens it:

```rust
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_relationship(Post::author, User::name)
        .searchable_options(true)
        .preload_options(true)
}
```

<DynamicSetting language="rust" methods="preload_options() force_options_search_case_insensitive()" expressions="server" />

### Customizing the relationship query

Use `options_relationship_modify_query_using()` to filter or order the options. Its third argument contains the search term, or `None` outside a search:

```rust
use filament::tables::SelectColumn;
use laravel::db::Builder;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_relationship(Post::author, User::name)
        .options_relationship_modify_query_using(|_, query: Builder<User>, _| async move {
            Ok(query.filter(User::editor.eq(true)))
        })
}
```

### Customizing the relationship option labels

Use `get_option_label_from_record_using()` to build each option's label from its record. `options_relationship_without_title()` requires this callback and uses the related key for ordering and searching:

```rust
use filament::tables::SelectColumn;

use crate::models::{Post, User};

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_relationship_without_title(Post::author)
        .get_option_label_from_record_using(|_, record: User| async move {
            Ok(format!("{} ({})", record.name, record.email))
        })
        .searchable_options([User::name, User::email])
}
```

Use `without_get_option_label_from_record_using()` to restore the title column as the label.

## Remembering options

Filament loads a closure's options once for the whole column and reuses them for every row. A remote source loads its starting options once and runs again for each search. The rows' chosen labels load together, with one `get_option_labels_using()` call or relationship query for the page. If your closure reads the row's record or the cell's own value, use `remember_options(false)` to run it for each row. Use it too when the label closure, or a relationship's `authorize_option_using()`, `get_option_label_from_record_using()` or `options_relationship_modify_query_using()`, reads the row's record, so the labels load for each row:

```rust
use filament::Context;
use filament::forms::SelectOption;
use filament::tables::SelectColumn;
use laravel::OrAbort;

use crate::models::{Project, User};

fn owner<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::owner_id)
        .options(|context: Context| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            let members = User::query()
                .filter(User::organization_id.eq(project.organization_id))
                .get()
                .await?;

            Ok(members
                .into_iter()
                .map(|user| SelectOption::new(user.id.to_string(), user.name))
                .collect())
        })
        .remember_options(false)
}
```

<DynamicSetting language="rust" methods="remember_options()" expressions="server" />

## Disabling specific options

Use `disable_option_when()` to disable options. It receives the option's value and label. The column rejects a disabled option on save:

```rust
use filament::tables::SelectColumn;
use laravel::OrAbort;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .disable_option_when(|context, value, _| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;

            Ok(value == "closed" && project.needs_call)
        })
}
```

## Disabling placeholder selection

You can prevent users from returning the select to nothing chosen using `selectable_placeholder(false)`:

```rust
use filament::tables::SelectColumn;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .selectable_placeholder(false)
}
```

Use `placeholder()` to change the text shown when nothing is chosen.

<DynamicSetting language="rust" methods="selectable_placeholder() placeholder()" expressions="server" />

## Wrap or truncate option labels

In the JavaScript select, long option labels wrap by default. You may truncate them instead:

```rust
use filament::tables::SelectColumn;

use crate::models::Post;

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .wrap_option_labels(false)
}
```

## Limiting the number of options

The JavaScript select shows at most 50 matching options, or loads 50 per page. You can change this using `options_limit()`:

```rust
use filament::tables::SelectColumn;

use crate::models::Post;

fn author<A>() -> SelectColumn<A> {
    SelectColumn::new(Post::author_id)
        .options_limit(20)
}
```

## Authorizing updates

Use `authorize()` to require additional permission. Filament disables the select when access is denied and checks again before saving:

```rust
use filament::Context;
use filament::tables::SelectColumn;
use laravel::auth::Access;
use laravel::OrAbort;

use crate::models::{Project, User};

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .authorize(|context: Context| async move {
            let user = context.request().user::<User>().await?;

            Ok(Access::from(user.is_some_and(|user| user.editor)))
        })
        .disabled(|context: Context| async move {
            Ok(context.subject::<Project>()?.or_abort(404)?.status == "archived")
        })
}
```

You may also pass a fixed `bool` or `Access`. `without_authorize()` removes only the additional check.

<DynamicSetting language="rust" methods="disabled()" expressions="server" />

## Building a column from an attribute

Use `SelectColumn::from_attribute()` to retain an [attribute's](../resources/attributes) label, options, validation rules and view and update checks. Filament disables the select for records the user may not update. Calling `options()` on the column replaces the attribute's options:

```rust
use filament::tables::SelectColumn;
use filament::{Attribute, Attributes, Context};
use laravel::auth::Access;
use laravel::OrAbort;

use crate::models::Project;

#[derive(Clone, Copy, serde::Serialize, serde::Deserialize, laravel::Enum)]
enum ProjectAttribute {
    Status,
}

impl Attributes for ProjectAttribute {
    fn attribute(self) -> Attribute {
        Attribute::new(Project::status)
            .label("Project status")
            .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
            .authorize_update(|context: Context| async move {
                let project = context.subject::<Project>()?.or_abort(404)?;

                Ok(Access::from(project.status != "archived"))
            })
    }
}

fn status<A>() -> SelectColumn<A> {
    SelectColumn::from_attribute(ProjectAttribute::Status)
}
```

When the attribute's options depend on other fields with `depends_on()`, the column reads those fields from the record, so `context.state()` holds them. Options load once for each combination of those values.

## Validating changes

Each `rules()` call adds to the existing [validation rules](../forms/validation). If validation fails, the select returns to its previous value and shows the error:

```rust
use filament::tables::SelectColumn;
use laravel::validation::Rule;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .rules([Rule::required()])
        .validation_attribute("project status")
}
```

<DynamicSetting language="rust" methods="rules()" expressions="none" />

<DynamicSetting language="rust" methods="validation_attribute() validation_messages()" expressions="server" />

`without_validation_attribute()` restores the column label. Use `validation_messages()` for built-in checks and `Rule::message()` for rules you add.

## Customizing how the value is saved

Use `update_state_using()` to replace the default write. For a string name, calculated value, [custom records](overview#supplying-your-own-records) or a query on a different database connection, provide this callback to enable editing. It receives the chosen option's value, as the type you declare:

```rust
use filament::tables::SelectColumn;
use laravel::OrAbort;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .update_state_using(|context, state: String| async move {
            let mut project = (*context.subject::<Project>()?.or_abort(404)?).clone();
            project.update().status(state).await
        })
}
```

Declare an `Option` when the user can return the select to its placeholder. For custom records, use `context.subject::<Record<String>>()` to access the row. Save the change in your data source so the refreshed row shows it, or return a `laravel::validation::InvalidInput` error to reject the change with a message.

`without_update_state_using()` restores the default behavior.

## Running code before and after saving

`before_state_updated()` runs after validation. `after_state_updated()` runs only if the save succeeds. Both receive the chosen option's value:

```rust
use filament::tables::SelectColumn;
use laravel::OrAbort;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .before_state_updated(|context, state: String| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            println!("Changing {} from {} to {state}", project.name, project.status);

            Ok(())
        })
        .after_state_updated(|context, state: String| async move {
            let project = context.subject::<Project>()?.or_abort(404)?;
            println!("Saved {}: {state}", project.name);

            Ok(())
        })
}
```

Each hook replaces its previous callback. Use `without_before_state_updated()` or `without_after_state_updated()` to remove it.

## Adding a tooltip and HTML attributes

Use `tooltip()` to display a hint, `extra_attributes()` for the wrapper and `extra_input_attributes()` for the select itself:

```rust
use filament::tables::SelectColumn;

use crate::models::Project;

fn status<A>() -> SelectColumn<A> {
    SelectColumn::new(Project::status)
        .options([("open", "Open"), ("pending", "Pending"), ("closed", "Closed")])
        .tooltip("Change the project status")
        .extra_input_attributes([("data-control", "status")])
}
```

<DynamicSetting language="rust" methods="tooltip() extra_attributes() extra_input_attributes() merge_extra_attributes() merge_extra_input_attributes()" expressions="server" />

Use `without_tooltip()` to remove the hint. Use `merge_extra_attributes()` or `merge_extra_input_attributes()` to add to previously configured attributes instead of replacing them.
