---
title: Data sources
---

## Enabling a data source

A data source lets views built in the browser read a resource's records. The browser asks for the values it needs, and the resource decides which records and values it may receive. Call `data_source(true)` on a [resource](overview) to register `POST /admin/_data/projects` for the `projects` resource on the `admin` panel:

```rust
use filament::resources::Resource;
use laravel::Enum;

use crate::models::{Project, ProjectAttribute, User};

Resource::<_, User>::new(Project::query)
    .attributes(ProjectAttribute::VARIANTS)
    .record_title_attribute(Project::name)
    .data_source(true)
```

A data source is off by default. It requires a signed-in user who can access the panel and resource, and it reads through the [restricted resource query](overview#restricting-records). On a [tenant panel](../panels/tenancy), the URL includes the tenant the same way page URLs do. Give the browser the source's path, `/{panel}/_data/{slug}`, such as `/admin/_data/projects`.

Pass the [attribute enum's variants](attributes) to `attributes()` on the resource. On a model resource, if you [declare attributes manually or with a callback](overview#restricting-attributes), the source uses only those built with `Attribute::from_attribute()`, not `Attribute::new()` or table columns. A resource backed by a data source also accepts attributes declared by name.

A caller receives only the attributes they [may view](attributes#restricting-access-to-an-attribute) and the resource lets them read. A value they may not view for one record is left out of that record, and asking a list for, or sorting by, an attribute they may not view without a record returns 422.

Without variants or related values, a source returns record keys only. `record_title_attribute()` labels options by that field, falling back to the record key. It accepts a field name or a model column.

## Choosing values and lists

Pass a closure to `data_source()` to enable the source and adjust its settings. After [defining the `briefed` list](overview#defining-named-lists), publish it and limit every read to three values:

```rust
use filament::resources::{DataSource, Resource};

use crate::models::{Project, User};

fn browser_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.data_source(|source: DataSource<User>| {
        source
            .lists(["briefed"])
            .only((Project::name, Project::created_at, "brief.summary"))
    })
}
```

To offer a related value, name it in the source's `only()` and allow its relationship with `relationships()` on the resource. If you declare attributes manually or with a callback, also include the readable path, such as `Attribute::new("brief.summary")`, in that declaration.

For lookups alone, you may name the path in `record_only()` instead. If you set both `only()` and `record_only()`, a lookup can return only values named in both.

`record()`, `record_only()`, `default_list()`, `lists()`, `modify_list_using()` and `only()` narrow reads as they do for the [resource API](api#choosing-attributes-and-lists). Unlike the API, a data source keeps the list's table defaults for filters, ordering and pagination.

Enabling one interface doesn't publish the other. Pass a callback to `data_source()` on the resource you add to one panel to adjust the settings for that panel, or `false` to disable it.

## Registering a standalone data source

Register a named source that isn't backed by a model by calling `register()` on `DataSource::new()` in your application's web routes. A standalone source's `attributes()` accepts only enum variants.

This registers `POST /_data/countries`, the path to give the browser. Add your own middleware to restrict access:

```rust
use filament::resources::filters::SelectFilter;
use filament::resources::{DataSource, DataSourceOptions, Record, RecordList};
use filament::tables::Direction;
use laravel::{Application, Enum};
use laravel::auth::Authenticate;
use serde_json::json;

use crate::models::CountryAttribute;

fn countries(options: &DataSourceOptions) -> Vec<Record<String>> {
    let mut countries: Vec<_> = [("fr", "France", "europe"), ("jp", "Japan", "asia")]
        .into_iter()
        .filter(|(key, name, region)| {
            options.list.filters.get("region").is_none_or(|filter| *filter == *region)
                && options.search.as_ref().is_none_or(|search| {
                    name.to_lowercase().contains(&search.to_lowercase())
                })
                && options.keys.as_ref().is_none_or(|keys| keys.iter().any(|item| item == key))
        })
        .collect();
    if options.list.sort.as_deref() == Some("region_then_name") {
        countries.sort_by_key(|(_, name, region)| (*region, *name));
    } else {
        countries.sort_by_key(|(_, name, _)| *name);
    }
    if options.list.direction == Direction::Desc {
        countries.reverse();
    }
    countries
        .into_iter()
        .map(|(key, name, region)| {
            Record::new(key.to_owned(), [("name", json!(name)), ("region", json!(region))])
        })
        .collect()
}

Application::configure()
    .with_routing(|routing, _| {
        routing.web(|route| {
            route.middleware(Authenticate).group(|route| {
                DataSource::new("countries")
                    .attributes(CountryAttribute::VARIANTS)
                    .record_title_attribute("name")
                    .list(RecordList::new()
                        .filters([SelectFilter::new("region")
                            .options([("europe", "Europe"), ("asia", "Asia")])])
                        .sort("region_then_name")
                        .default_sort("name"))
                    .records(|_, options: DataSourceOptions| async move { Ok(countries(&options)) })
                    .register(route);
            });
        });
    })
```

`records()` receives the `Context` and `DataSourceOptions`. `options.list` holds the validated searches, filters, sort, page, cursor and page size. `options.search` holds an option search and `options.keys` lists the records a lookup needs.

By default, return every matching record as a `Vec` or a `Paginator` for the requested page. If you set a [pagination mode](overview#choosing-a-pagination-mode) on the source's list, return the [matching paginator](../tables/overview#supplying-your-own-records) for list requests.

Use `options.list.pagination_mode` to distinguish a cursor list from a select's first page. Options and key lookups use `PaginationMode::Simple` and accept a numbered paginator or all matching records.

For a named sort, pass the name to `sort()`. Your callback receives the name in `options.list.sort` and applies the ordering before pagination.

An attribute's `authorize_view()` callback receives each row as a `filament::resources::Record<String>` from `context.subject()`, or `None` before the read. When the same enum also describes a `Country` model, check `context.subject::<Country>()` as well.

## Using a source as a resource

Pass a named `DataSource` to `Resource::from_source()` instead of a model query. The resource inherits its slug, attributes, record title and list from the source:

```rust
use std::time::Duration;

use filament::resources::pages::ListRecords;
use filament::resources::{DataSource, Record, RecordList, Resource};
use filament::tables::{Direction, TextColumn};
use laravel::Enum;
use serde_json::json;

use crate::models::CountryAttribute;

let countries = DataSource::new("countries")
    .attributes(CountryAttribute::VARIANTS)
    .record_title_attribute("name")
    .list(RecordList::new()
        .searchable(["name"])
        .split_search_terms(false)
        .paginated([5]))
    .records(|_, options| async move {
        let mut rows: Vec<_> = [("fr", "France"), ("jp", "Japan")]
            .into_iter()
            .filter(|(key, name)| {
                options.keys.as_ref().is_none_or(|keys| keys.iter().any(|item| item == key))
                    && options.list.search.as_ref().or(options.search.as_ref()).is_none_or(|term| {
                        name.to_lowercase().contains(&term.to_lowercase())
                    })
            })
            .map(|(key, name)| Record::new(key.to_owned(), [("name", json!(name))]))
            .collect();
        if options.list.direction == Direction::Desc {
            rows.reverse();
        }
        Ok(rows)
    });

Resource::from_source(countries)
    .table(|table| table
        .columns([TextColumn::new("name")])
        .poll(Duration::from_secs(10)))
    .pages([("index", ListRecords::route("/"))])
```

Use unique, nonempty string keys. `find(&context, key)` and `paginate(&context)` return the attributes the caller may view.

`poll(Duration::from_secs(10))` checks the current page for changes every ten seconds. Call `data_source(true)` or `api(true)` on the resource to publish reads outside the table.

### Restricting source attributes

If the source declares attribute variants, use `attributes()` on the resource to select a subset by name. The source's access checks, rules and choices still apply. Without variants, declare attributes by name with `Attribute::new()`.

### Restricting list capabilities

Declare filters, sorts, searches, groups, page sizes and [pagination mode](overview#choosing-a-pagination-mode) on the source's `RecordList`. The resource, its named lists, tables, [API](api) and browser data requests may narrow these choices. Adding an unsupported choice raises a configuration error.

Apply the validated `options.list` settings in `records()`. Use `options.list_name` to distinguish named lists. Set `record(false)` on the source to disable lookups, editing and deletion.

Relationship columns, bulk actions and reordering require a model-backed table.

### Restricting access to source records

Source policies receive `&Context` in `authorize_resource_using()` and `&Context` and `&Record<String>` in `authorize_record_using()`. Use `context.request().user::<User>().await?` to retrieve the signed-in user.

Filament checks record access before paging a vector of results. If you return a paginator, restrict the records to the caller before counting or paging them yourself.

### Scoping a source to a tenant

On a [tenant panel](../panels/tenancy), use `context.tenant::<Organization>()?` in every read and write callback to restrict records to the verified tenant. A standalone route doesn't inherit the resource's access checks.

### Nesting a source under a parent

A source resource nested under a [parent resource](nesting#nesting-a-data-source-resource) must use `context.parent_record::<Course>()?` in each read and write callback and scope the service request to it.

## Writing through a source

Define `create_using()`, `update_using()` and `delete_using()` independently. Remove a callback with `without_create_using()`, `without_update_using()` or `without_delete_using()`.

Source actions require a signed-in user. Return the complete saved `Record<String>` after creating or updating, keeping its key on update. Return `Ok(())` after deleting.

For example, use `update_using()` to save changes in a shared collection. The provider returns an integer `version` with each record and increments it on each write. You don't need to expose `version` as a readable or writable attribute:

```rust
use std::collections::BTreeMap;
use std::sync::{Arc, Mutex};

use filament::resources::{DataSource, Record};
use laravel::OrAbort;
use serde_json::json;

fn allow_updates(
    source: DataSource,
    countries: Arc<Mutex<BTreeMap<String, Record<String>>>>,
) -> DataSource {
    source.update_using(move |_, record, data| {
        let countries = Arc::clone(&countries);
        async move {
            let mut countries = countries.lock().map_err(|_| laravel::abort(500))?;
            let current = countries.get_mut(&record.key).or_abort(404)?;
            let version = current.attributes["version"].as_u64().or_abort(500)?;
            if record.attributes["version"] != version {
                return Err(laravel::abort(409));
            }
            current.attributes.extend(data);
            current.attributes.insert("version".to_owned(), json!(version + 1));
            Ok(current.clone())
        }
    })
}
```

### Adding actions to a source table

Pass actions directly to the table to inherit the resource's source, form and policies. The table supplies the current `Record<String>` to edit and delete actions:

```rust
use filament::actions::{CreateAction, DeleteAction, EditAction};
use filament::forms::TextInput;
use filament::resources::{DataSource, Record, Resource};
use filament::tables::TextColumn;
use filament::Context;

fn country_table(source: DataSource) -> Resource<Record<String>, Context> {
    Resource::from_source(source)
        .form([TextInput::new("name").required(true)])
        .table(|table| table
            .columns([TextColumn::new("name")])
            .header_actions([CreateAction::<Record<String>>::new()])
            .record_actions([EditAction::<Record<String>>::new()])
            .push_record_actions([DeleteAction::<Record<String>, Context>::new()]))
}
```

You may also pass the create action to `header_actions()` on the resource's [list page](listing-records). Use `schema()` on a create or edit action to replace the resource form for that action.

After a create or edit, `success_redirect_url()` and `success_notification_title()` callbacks can read the record returned by the source with `context.subject::<Record<String>>()?`.

### Enabling source writes on the API

Placing actions on a page or table doesn't publish them on the [resource API](api). Register each action in `actions()` and enable the corresponding API operation. This example takes a source that implements all three operations and returns `version` on reads and writes:

```rust
use filament::actions::{CreateAction, DeleteAction, EditAction};
use filament::resources::{Api, DataSource, Record, Resource};
use filament::Context;

fn country_resource(source: DataSource) -> Resource<Record<String>, Context> {
    Resource::from_source(source)
        .read_identifier_using(|record| record.attributes["version"].clone())
        .actions([
            &CreateAction::new(),
            &EditAction::new().requires_read_identifier(true),
            &DeleteAction::new().requires_read_identifier(true),
        ])
        .api(Api::new()
            .create(true)
            .update(true)
            .delete(true))
}
```

Edit and delete actions retrieve the record again before checking permission and comparing its read identifier. Check the revision in the provider when saving too: Filament can't lock a remote record or roll back a remote write.

## Running an action without a resource

Pass the source directly to `source()` on `CreateAction`, `EditAction` or `DeleteAction`. Use `Arc` to share the same source between actions:

```rust
use std::sync::Arc;

use filament::actions::{CreateAction, EditAction};
use filament::forms::TextInput;
use filament::resources::{DataSource, Record};
use filament::Context;
use serde_json::{Map, Value};

async fn save_country(
    context: &Context,
    source: Arc<DataSource>,
    key: Option<&str>,
    data: Map<String, Value>,
) -> laravel::Result<Record<String>> {
    let schema = [TextInput::new("name").required(true)];
    match key {
        Some(key) => EditAction::new()
            .source(source)
            .schema(schema)
            .run(context, key, data)
            .await,
        None => CreateAction::new()
            .source(source)
            .schema(schema)
            .run(context, data)
            .await,
    }
}
```

A directly bound action checks authentication but has no resource policy. Use `authorize()` on the action and scope the provider's lookups and writes yourself.

## Searching a list

Configure [searchable attributes](api#choosing-which-attributes-to-search) on the list. Send `search` for a general search and `columnSearches` for individual searches, even when you don't request those values in `attributes`:

```json
{ "search": "London", "columnSearches": { "number": "123" } }
```

For a standalone source, apply the searches in `records()` before counting or paging. `options.list.search` and `options.list.column_searches` hold the trimmed inputs. Use `options.list.search_columns` for the allowed general search attributes, and `options.list.search_words` and `options.list.column_search_words` for the split terms. Individual inputs and terms are keyed by attribute name.

An option request uses `options.search` to match the title instead. It supplies `DataSourceOptions::search` without list search terms.

## Grouping a list

Call `groups()` on the list to offer a choice of [groupings](../tables/grouping). Use `default_group()` to group records when the request omits `grouping`:

```rust
use crate::models::{Project, User};
use filament::resources::RecordList;
use filament::tables::Direction;

RecordList::<User>::new()
    .groups([Project::status])
    .default_group(Project::status)
    .default_group_direction(Direction::Desc)
```

The data source may narrow the list's groupings by ID, including a fixed default set with `default_group()` alone. It can't add a grouping or replace a source definition.

With numbered or simple pagination, send the group ID in `grouping` and `asc` or `desc` in `groupingDirection`:

```json
{ "grouping": "status", "groupingDirection": "asc", "attributes": ["name"] }
```

When grouping is active, the response includes `grouping` and `groupingDirection` alongside `records`, even on an empty page.

Each grouped record includes `group` alongside `attributes`, even when you don't request the grouping attribute. Use `id` and the nullable `key` to identify the group, and `title` and the optional `description` to display it.

Send `{"grouping": ""}` to clear a selectable default and receive records without `group`.

For a standalone source, read `options.list.grouping` and `options.list.grouping_direction` in `records()`. The grouping is `None` for ungrouped lists, options and key lookups.

Order by the selected group first, then apply the list sort before paginating. Return the grouping attribute with each row so Filament can describe the group.

## Sending a data request

Send a JSON object with `Content-Type: application/json`. Use the [React data helpers](../../../ui/docs/02-pages-and-schemas.md#building-a-schema-in-the-browser) rather than calling the route yourself. Each request reads one thing:

| Request | Response |
| --- | --- |
| `{"key": "3", "attributes": ["name"]}` | `{"record": {"key": "3", "attributes": {"name": "Elm"}}}` |
| `{"list": "briefed", "attributes": ["name"], "filters": {"status": "open"}, "sort": "name", "direction": "desc", "page": 2, "perPage": 10}` | `{"records": [...], "page": 2, "perPage": 10, "total": 14}` |
| `{"list": "briefed", "options": {"search": "oak", "page": 1}}` | `{"options": [{"value": "3", "label": "Oak"}], "hasMore": false}` |
| `{"optionLabels": ["3", "8"]}` | `{"optionLabels": {"3": "Oak"}}` |

Send `{}` for the first page of the default list. Leave out `attributes` to receive every value the source offers. Options are labelled by the record title, and `options.search` matches it.

Simple pagination returns `hasMore` instead of `total`. Cursor pagination returns `previousCursor` and `nextCursor` instead of `page` and `total`. Send a non-null cursor as `cursor` with the same list, `search`, `columnSearches`, filters, sort and page size.

An unknown input, or a value the list doesn't offer, returns 422 with `{"message": "Invalid data request.", "parameter": "sort"}`. A guest receives 401. A user who can't access the resource receives 403 for a list, and 404 for a record, as does an unknown list or record.
