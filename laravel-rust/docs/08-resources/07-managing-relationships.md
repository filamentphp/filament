---
title: Managing relationships
---

## Creating a relation manager

A relation manager displays a [table](../tables/overview) of related records below the content of a resource's [edit](editing-records) and [view](viewing-records) pages. The relationship must be a to-many relationship, such as `HasMany` or `BelongsToMany`, and both models must use the same database connection.

For example, if your `Project` model has a `tasks()` relationship, define a manager for its open tasks:

```rust
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{Project, Task, User};

RelationManager::<User>::new(Project::tasks)
    .table(|table| table
        .filter(Task::open.eq(true))
        .columns([TextColumn::new(Task::hours).sortable(true)]))
```

This example needs no task resource. A standalone manager shows all records in the relationship and applicable tenant scope unless you narrow its table with `filter()`.

## Registering a relation manager

Pass the managers to `relations()` on the owner resource. Filament displays multiple managers as tabs and uses their keys in the URL, such as `?relation=comments`:

```rust
use filament::resources::Resource;
use filament::resources::pages::ViewRecord;
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{Comment, Post, User};

Resource::<_, User>::new(Post::query)
    .record_title_attribute(Post::title)
    .relations([("comments", RelationManager::new(Post::comments)
        .table(|table| table.columns([TextColumn::new(Comment::body)])))])
    .pages([("view", ViewRecord::route("/{record}"))])
```

Use `relation_managers()` to replace the resource's managers on one page. Pass an empty list, such as `Vec::<(&str, RelationManager<User>)>::new()`, to show none, or use `without_relation_managers()` to restore the resource's managers.

Filament checks access to the owner on every request, including lazy loads and table actions.

## Reusing a resource's table

Pass the resource registered on the same panel to `related_resource()` to reuse its table, model labels, query and authorization. Use `filter()` to narrow the table further:

```rust
use filament::Panel;
use filament::resources::Resource;
use filament::resources::pages::ViewRecord;
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{Post, Tag, User};

let tags = Resource::<_, User>::new(Tag::query)
    .table(|table| table.columns([TextColumn::new(Tag::name)]));

let posts = Resource::<_, User>::new(Post::query)
    .relations([("tags", RelationManager::new(Post::tags)
        .related_resource(&tags)
        .table(|table| table.filter(Tag::active.eq(true))))])
    .pages([("view", ViewRecord::route("/{record}"))]);

Panel::new("admin")
    .resources([posts])
    .resources([tags])
```

Use `authorize_resource_using()` on the related resource to control access to the manager. The manager only lists records that belong to the owner and match the related resource's query and tenant scope.

Filament checks `authorize_record_using()` before opening a record or running an action on it. A record that fails this check still appears in the table and counts toward the total. To hide records, restrict the resource's query with `modify_query_using()` or the manager's table with `filter()`.

Use `without_related_resource()` on a manager or relation page to return to a standalone table without the resource's defaults or access rules.

## Accessing the owner record

Use `context.owner_record()` to access the verified owner in a callback. On a manager or relation page, use `table_using()` instead of `table()` when you need the owner to configure the table:

```rust
use filament::Context;
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{Project, Task, User};

RelationManager::<User>::new(Project::tasks)
    .visible(|context: Context| async move {
        Ok(context.owner_record::<Project>()?.active)
    })
    .table_using(|context, table| {
        let project = context.owner_record::<Project>()?;
        Ok(table
            .heading(format!("Tasks for {}", project.name))
            .columns([TextColumn::new(Task::hours)]))
    })
```

<DynamicSetting language="rust" methods="visible()" expressions="server" />

In a row action, `context.subject::<Task>()` returns the related task and `context.owner_record::<Project>()` returns the verified project.

## Grouping relation managers

Filament displays multiple managers in separate tabs. Use `RelationGroup::new()` to display several tables in one tab. A group with no visible managers is hidden:

```rust
use filament::Context;
use filament::resources::relation_managers::{RelationGroup, RelationManager};
use filament::tables::TextColumn;

use crate::models::{Comment, Post, PostNote, User};

RelationGroup::<User>::new("Discussion", [
    RelationManager::new(Post::comments)
        .table(|table| table.columns([TextColumn::new(Comment::body)])),
    RelationManager::new(Post::notes)
        .table(|table| table.columns([TextColumn::new(PostNote::body)])),
])
    .tab(|tab| tab
        .badge(|context: Context| async move {
            let post = context.owner_record::<Post>()?;
            let count = context.new_query::<Comment>()?
                .filter(Comment::post_id.eq(post.id))
                .count()
                .await?;

            Ok(count.into())
        })
        .badge_tooltip("Comments")
        .lazy_loaded_badge(true))
```

The second argument may also be a closure receiving `&Context` and returning the managers.

Use `tab()` on a manager or group to customize its [tab](../schemas/tabs), including its badge, color and tooltip. To defer a badge query, pass a closure to `badge()` and call `lazy_loaded_badge(true)` on the tab.

Use `title()` to set a manager's tab label and default table heading. An explicit `heading()` takes precedence, and a group uses its own tab label.

<DynamicSetting language="rust" methods="title()" expressions="server" />

## Combining tabs with the form or infolist

If only one manager or group is visible, Filament displays its tables without a tab bar unless you combine the tabs with the page content.

Use `combined_relation_manager_tabs_with_content(true)` to put the page content in the same tab bar. By default the content comes first. To show it last and customize its label:

```rust
use filament::resources::pages::{ContentTabPosition, ViewRecord};
use filament::schemas::Tab;

ViewRecord::route("/{record}")
    .combined_relation_manager_tabs_with_content(true)
    .content_tab(Tab::new("Details"))
    .content_tab_position(ContentTabPosition::After)
```

<DynamicSetting language="rust" methods="combined_relation_manager_tabs_with_content()" expressions="server" />

Use `tab_components()` to reorder, remove or add combined tabs, even when no managers are visible. Its closure receives `&Context` and a `Vec<(String, Tab)>` and returns the revised list.

The empty key represents the page content.

## Customizing the tab URL

By default, selecting a tab on an edit or view page updates `?relation=` without adding a browser history entry. Use `relation_manager_tabs_in_query_string()` to change the parameter and let users move between tabs with Back and Forward:

```rust
use filament::resources::pages::EditRecord;

EditRecord::route("/{record}/edit")
    .relation_manager_tabs_in_query_string("tab", true)
```

Pass `false` as the second argument to replace the current history entry. Use `without_relation_manager_tabs_in_query_string()` to keep the selected tab out of the URL.

## Disabling lazy loading

Filament only loads a manager's records when the table becomes visible. Use `lazy_loaded(false)` on a manager to load its records with the page.

<DynamicSetting language="rust" methods="lazy_loaded()" expressions="none" />

## Customizing the loading placeholder

Use `loading_placeholder()` to replace a relation manager's spinner with [decorative HTML](../schemas/overview#customizing-the-loading-placeholder). Use `without_loading_placeholder()` or return `None` from a callback to restore the default:

```rust
use filament::HtmlString;
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{Project, Task, User};

RelationManager::<User>::new(Project::tasks)
    .loading_placeholder(HtmlString::new("<div class=\"tasks-skeleton\"></div>"))
    .table(|table| table.columns([TextColumn::new(Task::hours)]))
```

<DynamicSetting language="rust" methods="loading_placeholder()" expressions="none" />

## Disabling read-only mode

On View pages, relation managers are read-only by default. Filament blocks reordering, editable cells and write actions, including custom actions that use `Method::write()`.

Use `read_only(false)` on a manager to allow authorized writes, or `read_only_relation_managers_on_resource_view_pages_by_default(false)` on the panel to change the default. Use `without_read_only()` to restore the page's default for that manager.

On a manager or relation page, inline `CreateAction`, `EditAction` and `DeleteAction` inherit the `HasMany` or `BelongsToMany` relationship and its owner unless you [configure the parent](../actions/relationships) on the action or related resource.

<DynamicSetting language="rust" methods="read_only() read_only_relation_managers_on_resource_view_pages_by_default()" expressions="server" />

## Remembering filters for each owner

Use `persist_filters_in_session(true)` on the table to remember applied filters. Filament keeps filters and column preferences separate for each owner and table.

<DynamicSetting language="rust" methods="persist_filters_in_session()" expressions="server" />

## Allowing duplicate records

For a many-to-many relationship, use `allow_duplicates(true)` to display a row for each link. The join table must have a unique numeric `id` column:

```rust
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{Post, Tag, User};

RelationManager::<User>::new(Post::tags)
    .table(|table| table
        .columns([TextColumn::new(Tag::name)])
        .allow_duplicates(true))
```

[Table summaries](../tables/summaries) count each link separately. Row actions still receive the related model. In `record_url()` and calculated column callbacks, `record.key` is the related record's key, not the link ID.

Record selection, bulk actions and reordering are unavailable when duplicate links are enabled.

<DynamicSetting language="rust" methods="allow_duplicates()" expressions="server" />

## Listing with pivot attributes

Use `from_pivot_attribute()` to show a value stored on the link to the owner, such as the [role attribute](../actions/relationships#attaching-with-pivot-attributes) of a project's member:

```rust
use filament::resources::relation_managers::RelationManager;
use filament::tables::TextColumn;

use crate::models::{MembershipAttribute, Project, User};

RelationManager::<User>::new(Project::members)
    .table(|table| table
        .columns((
            TextColumn::new(User::name),
            TextColumn::from_pivot_attribute(MembershipAttribute::Role)
                .sortable(true)
                .searchable(true),
        )))
```

If the caller can't view the role, the column is hidden for every row and the table can't be sorted or searched by it. To change it, use an [edit action](../actions/relationships#editing-with-pivot-attributes).

If the table [allows duplicate records](#allowing-duplicate-records), each row shows the value from its own link. When a user is linked to the project more than once, the table shows the first link's role if the `#[join_row]` declares the join table's `id`.

## Using a relation page

Register `ManageRelatedRecords` with a `{record}` route and link to it from a [header action](viewing-records). The page doesn't need a corresponding relation manager:

```rust
use filament::Context;
use filament::actions::Action;
use filament::resources::Resource;
use filament::resources::pages::{ManageRelatedRecords, ViewRecord};
use filament::tables::TextColumn;

use crate::models::{Comment, Post, User};

let comments = ManageRelatedRecords::<User>::route("/{record}/comments")
    .relationship(Post::comments)
    .table(|table| table.columns([TextColumn::new(Comment::body)]));

let link = Action::new("comments")
    .authorize(|context: Context| async move {
        let post = context.owner_record::<Post>()?;
        context.resource::<Post, User>("posts")?
            .can_access_record_page(&context, "comments", &post)
            .await
    })
    .url(|context: Context| async move {
        let post = context.owner_record::<Post>()?;
        context.resource::<Post, User>("posts")?
            .url()
            .context(&context)
            .page("comments")
            .record(post.as_ref())
            .build()
    });

Resource::<_, User>::new(Post::query)
    .record_title_attribute(Post::title)
    .pages([
        ("view", ViewRecord::route("/{record}").header_actions([link])),
        ("comments", comments.into()),
    ])
```

You may call `relationship()`, `related_resource()` and `table()` in any order. Changing the relationship preserves the resource and table settings.

Filament checks access to the owner and any related resource on every request. To add a [record page access check](custom-pages#authorizing-access), use `Page::from(comments).authorize_access(...)` instead of `comments.into()`.

The page doesn't inherit a manager's visibility, query restrictions or the View page's read-only mode. Apply `related_resource()` and `filter()` separately where needed, and authorize write actions independently.
