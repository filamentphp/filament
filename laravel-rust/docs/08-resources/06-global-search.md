---
title: Global search
---

## Enabling global search

Use `globally_searchable(true)` on each [registered resource](overview#registering-a-resource-on-a-panel) you want signed-in users to search from the topbar. By default, Filament searches [attributes](attributes) marked `searchable(true)` and uses `record_title_attribute()` for each result's title, falling back to the record key:

```rust
use filament::infolists::TextEntry;
use filament::resources::pages::ViewRecord;
use filament::resources::{Attribute, Resource};

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .globally_searchable(true)
    .record_title_attribute(Project::name)
    .attributes([
        Attribute::new(Project::name)
            .searchable(true),
        Attribute::new(Project::status),
    ])
    .infolist([TextEntry::new(Project::name)])
    .pages([("view", ViewRecord::route("/{record}"))])
```

Filament checks the resource's scope, tenant and read permissions. It opens the record's [view page](viewing-records), then tries the [edit page](editing-records) if the user can edit the record. Without either page, it opens the record's view or edit [dialog on the list](listing-records#managing-records-in-dialogs) when the resource's table has that row action. Filament omits results without an accessible destination.

## Choosing which attributes to search

Use `globally_searchable_attributes()` to replace the default search fields. To search a related value, allow the relationship in both `relationships()` and `queryable_relationships()` and include its attribute using dot notation:

```rust
use filament::resources::{Attribute, Resource};

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .globally_searchable(true)
    .relationships([Project::organization])
    .queryable_relationships([Project::organization])
    .attributes([
        Attribute::new(Project::name),
        Attribute::new("organization.name"),
    ])
    .globally_searchable_attributes((Project::name, "organization.name"))
```

Only grant `queryable_relationships()` for relationships whose fields the user may query even when Serde hides them.

Filament searches a collection such as `tasks.title` without loading the tasks. Scope the relationship query to tasks the user may read. Result titles, details and `Record` callbacks receive only readable scalar and to-one attributes, not collections.

<DynamicSetting language="rust" methods="globally_searchable_attributes()" expressions="none" />

## Disabling search term splitting

Each word may match a different attribute. Users can quote a phrase to keep the words together. Use `split_global_search_terms(false)` to search the entire input as one phrase.

## Customizing result titles and details

Pass ordered pairs of labels and readable attributes to `global_search_result_details()`. Result callbacks receive the signed-in user and a `Record` containing only the attributes the user may view. A details callback returns labels and display values instead of attribute names:

```rust
use filament::resources::{Record, Resource};

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .global_search_result_title(|_: &User, record: &Record<u64>| format!("Project #{}", record.key))
    .global_search_result_details([("Status", Project::status)])
```

<DynamicSetting language="rust" methods="global_search_result_title() global_search_result_details()" expressions="none" />

Use `without_global_search_result_title()` to restore the record title or key.

## Customizing result URLs

Use `global_search_result_url()` to open another page. Return `None` to omit the result.

For a nested record, supply the parent in the URL. This example assumes the resource scope already checks access to the parent and destination:

```rust
use filament::resources::{Record, Resource};

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .global_search_result_url(|_: &User, record: &Record<u64>| {
        let organization = record.attributes.get("organization.id")?.as_u64()?;

        Some(format!("/organizations/{organization}/projects/{}", record.key))
    })
```

<DynamicSetting language="rust" methods="global_search_result_url()" expressions="none" />

This example requires `relationships([Project::organization])` and a readable `organization.id` attribute. Include it in any `only()` selection on the default list.

If your URL points to a registered panel page with a `{record}` segment, it must target the same resource and record as the result. Filament checks access to the destination page and checks edit permission for an `edit` page.

Use `without_global_search_result_url()` to restore the default destination.

## Limiting results

Filament fetches up to 50 matches per resource in ascending record key order before checking individual records. Use `global_search_results_limit()` to change the limit:

```rust
use filament::resources::Resource;

use crate::models::{Project, User};

Resource::<_, User>::new(Project::query)
    .global_search_results_limit(10)
```

## Ordering resource groups

Use `global_search_sort(-1)` to show a resource before those with the default order of zero. Resources with the same sort order appear in registration order.

Use `without_global_search_sort()` to restore the default sort order of zero.

## Configuring keyboard shortcuts

Use `global_search_key_bindings()` on the panel to focus search with a shortcut:

```rust
use filament::Panel;

Panel::new("admin")
    .global_search_key_bindings(["command+k", "ctrl+k"])
```

## Configuring the search delay

Filament waits 500 milliseconds after the user stops typing. Use `global_search_debounce(Duration::from_millis(250))` on the panel to reduce the delay to 250 milliseconds.

<DynamicSetting language="rust" methods="global_search_debounce()" expressions="none" />

Use `without_global_search_debounce()` to restore the default delay.

## Disabling global search

Use `globally_searchable(false)` on a resource or `global_search(false)` on the whole panel.
