---
title: Grouping rows
---

## Introduction

You may group records that share a value under a heading. Define the groupings on the resource's [list](../resources/overview#filtering-and-sorting-a-list) so the table, [API](../resources/api#grouping-records) and [data source](../resources/data-sources) use the same rules:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;

RecordList::<User>::new()
    .default_group(Project::status)
```

The caller must be able to read the attribute, but you don't need to display it as a column. Use numbered or simple pagination. Cursor pagination doesn't support grouping.

## Setting the default grouping direction

Groups appear in ascending order by default. To reverse them, call `default_group_direction()` after `default_group()`:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::Direction;

RecordList::<User>::new()
    .default_group(Project::status)
    .default_group_direction(Direction::Desc)
```

## Allowing users to choose between groupings

Use `groups()` to let users choose how to group records. Include the default in the choices to let users switch to another grouping or select **No grouping**:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::Group;

RecordList::<User>::new()
    .groups([
        Group::new(Project::status)
            .collapsible(true),
        Group::new("organization.name"),
        Group::new(Project::created_at)
            .date(true),
    ])
    .default_group(Project::status)
```

<DynamicSetting language="rust" methods="groups() default_group() default_group_direction()" expressions="none" />

For simple choices, pass names such as `groups(["status", "organization.name"])` or a tuple of fields such as `groups((Project::status, Project::active))`. A `groups()` callback receives the caller and the inherited `Vec<Group<User>>`. Use `groups([])` to remove the choices and `without_default_group()` to clear an inherited default.

## Grouping records when paginating a resource

When calling `paginate()` on a resource, use `grouping(Project::status)` and `grouping_direction(Direction::Desc)` to choose a grouping. Pass `grouping("")` to clear it. Each grouped `Record` includes a `group` with `id`, `key`, `title` and an optional `description`.

## Grouping by a relationship attribute

Use dot notation for a direct `BelongsTo` or `HasOne` relationship. Allow the relationship on the resource and include its attribute if you declare attributes:

```rust
use crate::models::{Project, User};
use filament::resources::{Attribute, RecordList, Resource};

Resource::<Project, User>::new(Project::query)
    .relationships([Project::organization])
    .attributes([Attribute::new(Project::name), Attribute::new("organization.name")])
    .list(RecordList::new().groups(["organization.name"]))
```

## Setting a grouping label

Use `label()` to replace the label Filament generates from the group ID. To use a different attribute, pass its name to `column()`:

```rust
use crate::models::{Project, User};
use filament::tables::Group;

Group::<User>::new("stage")
    .column(Project::status)
    .label("Project stage")
```

<DynamicSetting language="rust" methods="label()" expressions="none" />

## Setting a group title

By default, Filament prefixes the title with the grouping label, such as **Status: open**. Use `title_prefixed_with_label(false)` to hide the prefix and `get_title_from_record_using()` to format the title:

```rust
use crate::models::{Project, User};
use filament::tables::Group;

Group::<User>::new(Project::status)
    .title_prefixed_with_label(false)
    .get_title_from_record_using(|_, record| {
        record.attributes.get("status").and_then(|value| value.as_str()).unwrap_or_default().to_uppercase()
    })
```

The callbacks receive the caller and a `Record<String>` with the attributes the caller may read on that record. Check for a missing grouping value if access varies by record. Return the same plain text for every record in a group.

## Adding a group description

Use `get_description_from_record_using()` to show text below the title. Return `None` to omit the description:

```rust
use crate::models::{Project, User};
use filament::tables::Group;

Group::<User>::new(Project::status)
    .get_description_from_record_using(|_, _, title| {
        (title == "open").then_some("Work in progress")
    })
```

## Grouping by date

Use `date(true)` to group timestamps by calendar day. The key is `YYYY-MM-DD`. Undated records share a `None` key:

```rust
use crate::models::{Project, User};
use filament::tables::Group;

Group::<User>::new(Project::created_at)
    .date(true)
```

## Setting a group key

Filament identifies a group by the grouping ID and the value's string key, independently of its title. Use `get_key_from_record_using()` to change the key, for example to group `open` and `OPEN` together.

## Customizing the group order

If you combine values into one key, use `order_query_using()` to keep matching records together before pagination:

```rust
use crate::models::{Project, User};
use filament::tables::Group;
use laravel::db::{self, Builder, Expr};

Group::<User>::new(Project::status)
    .get_key_from_record_using(|_, record| {
        record.attributes.get("status").and_then(|value| value.as_str()).unwrap_or_default().to_ascii_lowercase()
    })
    .get_title_from_record_using(|_, record| {
        record.attributes.get("status").and_then(|value| value.as_str()).unwrap_or_default().to_ascii_uppercase()
    })
    .order_query_using(|_, query: Builder<Project>, direction| {
        query.order_by(Expr::from(db::raw!("lower(status)")).order(direction))
    })
```

Only change the ordering. Within each group, Filament applies the list sort and breaks ties with the record key. A group that spans pages has a heading on each page.

In a custom sort, use `query.order_by(...)` to append to the group order. Filament rejects sorts that remove the group order with `unordered()`.

## Summarizing groups

A grouped table shows each group's [summaries](summaries#summarizing-groups-of-records) after its records. You may [show them in the group heading](summaries#showing-group-summaries-in-the-group-heading) or [show only group summaries](summaries#showing-only-group-summaries).

## Allowing users to collapse groups

Use `collapsible(true)` to let users hide a group's rows:

```rust
use crate::models::{Project, User};
use filament::tables::Group;

Group::<User>::new(Project::status)
    .collapsible(true)
```

## Collapsing groups by default

To start with collapsible groups closed, use `collapsed_groups_by_default()` on the table:

```rust
use filament::tables::Table;
use filament::Context;

Table::<Context>::new()
    .collapsed_groups_by_default(true)
```

## Showing the grouping controls in a dropdown

On narrow screens, users open a dropdown to choose the grouping and direction. Use `grouping_settings_in_dropdown_on_desktop(true)` to show the dropdown on wider screens too.

## Customizing the dropdown trigger

Use `group_records_trigger_action()` to customize the action that opens the dropdown:

```rust
use filament::tables::Table;
use filament::Context;

Table::<Context>::new()
    .grouping_settings_in_dropdown_on_desktop(true)
    .group_records_trigger_action(|action| {
        action
            .button()
            .label("Group projects")
    })
```

## Hiding the grouping controls

Use `grouping_direction_setting_hidden(true)` to hide the direction alone, or `grouping_settings_hidden(true)` to hide both controls.

<DynamicSetting language="rust" methods="collapsed_groups_by_default() grouping_settings_in_dropdown_on_desktop() grouping_direction_setting_hidden() grouping_settings_hidden()" expressions="none" />

## Grouping a standalone table

Pass a list to `list()` on a standalone table. To group by a related value, declare the [relationship](overview#displaying-data-from-relationships) on the query table:

```rust
use crate::models::Project;
use filament::resources::RecordList;
use filament::tables::{Table, TextColumn};
use filament::Context;

Table::<Context>::new()
    .query(Project::query())
    .relationships([Project::organization])
    .list(RecordList::new()
        .groups(["status", "organization.slug"]))
    .columns([TextColumn::new(Project::name)])
```

Settings you specify on the table, such as `paginated()`, override the list defaults in either order.

If you [supply your own records](overview#supplying-your-own-records), read `options.grouping` and `options.grouping_direction` in the callback. Offer only groupings your source can order before pagination, and return the grouping value with each record.
