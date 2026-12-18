---
title: Read-only API
---

## Enabling the API

Call `api(true)` on a [resource](overview) to expose individual records and the default list, if it has one. The API requires an authenticated user. You don't need a table or a page.

The API is off by default. When enabled, the API and its OpenAPI document use the [resource table's defaults](../tables/overview#inferring-resource-attributes-and-lists) unless you override them. Publish each named list explicitly.

For example, register `staff_panel::<ApiTokens>(projects())` as a service provider, using the resource from the overview and your application's `RequestGuard`. Register `ApiTokens` in Laravel's service container:

```rust
use filament::Panel;
use filament::resources::Resource;
use laravel::auth::{Authenticate, RequestGuard};

use crate::models::{Project, User};

fn staff_panel<ApiTokens: RequestGuard<User = User>>(projects: Resource<Project, User>) -> Panel {
    Panel::new("staff")
        .pages([])
        .api_middleware(Authenticate::via::<ApiTokens>())
        .resources([projects.api(true)])
}
```

This registers `GET /api/staff/projects/{key}` and `GET /api/staff/projects`. The URL uses the panel ID regardless of the panel's browser path. On a panel with [tenancy](../panels/tenancy), the URL includes the tenant the same way page URLs do, such as `GET /api/staff/{tenant}/projects`. An unknown tenant, or one the user can't access, returns 404. Use letters `a` to `z` or `A` to `Z`, digits, hyphens and underscores in IDs, resource slugs and exposed list names.

Configure your guard in `api_middleware()` for JSON:API authentication errors. Laravel's global and API group middleware run first and format their own errors.

Filament requires an authenticated user before running the panel's shared `middleware()`. The panel's access and email verification requirements still apply.

For a [resource scoped to a verified membership](overview#reading-records-with-a-verified-membership), use `api_from_extension(true)` instead. Middleware must verify the authenticated user's membership and insert it into the request extensions. A missing membership returns `403`, including for the whole OpenAPI document.

## Choosing attributes and lists

Pass a closure to `api()` to enable the API and adjust its settings. After [defining the `active` list](overview#defining-named-lists), publish it alongside the default routes and keep `budget` out of the API even for staff who can see it in the panel:

```rust
use filament::resources::{Api, Resource};

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(|api: Api<User>| {
        api.lists(["active"])
            .only([Project::name, Project::status])
    })
}
```

By default, new readable attributes appear automatically, subject to each list's selection. `only()` narrows the result, sorts and filter targets, including aliases. If it removes the list's default sort, the API orders by ascending primary key. Use `only([])` for keys alone or `without_only()` to remove the API restriction.

Only named lists you pass to `lists()` get routes. Use `record(false)` to disable lookups and `default_list(false)` to disable the default list independently. Pass `Api::new()` with new settings to replace the current ones or `false` to disable all routes.

## Customizing individual routes

Use `record_only()` to select attributes for individual lookups and `default_list()` to customize the collection. For example, if the resource includes `budget`, return it on the detail route and omit it from both lists:

```rust
use filament::resources::{Api, RecordList, Resource};

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(
        Api::new()
            .record_only((Project::name, Project::status, Project::budget))
            .default_list(
                RecordList::new()
                    .only([Project::name, Project::status])
                    .paginated([25, 50])
                    .default_pagination_page_option(25),
            )
            .lists(["active"])
            .modify_list_using("active", |_, list| list.only([Project::name])),
    )
}
```

`modify_list_using()` changes a named route without publishing it. Each route starts from the resource's own list, so changing the default API list leaves named lists, tables and direct calls to `paginate()` unchanged.

You may replace settings inferred from the table. The resource's access rules, explicit list restrictions and API-wide `only()` still apply. If you remove a configured default page size, choose another with `default_pagination_page_option()`.

For caller-specific settings, `default_list()` and `modify_list_using()` accept callbacks receiving the caller and a fresh `RecordList`. Filament runs the callback when it reads that list over HTTP or describes it in OpenAPI:

```rust
use filament::resources::{Api, RecordList};

use crate::models::{Project, User};

Api::new()
    .default_list(|user: &User, list: RecordList<User>| {
        if user.editor {
            list.only([Project::name, Project::status])
        } else {
            list.only([Project::name])
        }
    })
```

Use `without_record_only()`, `default_list(true)` or `without_modify_list_using("active")` to restore the corresponding defaults.

## Generating an OpenAPI document

Add `open_api(true)` to the `staff` panel to register `GET /api/staff/openapi.json`. Fetch the [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0.html) document as `application/json` with the same credentials you use for the API:

```rust
use filament::Panel;
use filament::resources::Resource;
use laravel::auth::{Authenticate, RequestGuard};

use crate::models::{Project, User};

fn staff_panel<ApiTokens: RequestGuard<User = User>>(projects: Resource<Project, User>) -> Panel {
    Panel::new("staff")
        .pages([])
        .api_middleware(Authenticate::via::<ApiTokens>())
        .resources([projects.api(true)])
        .open_api(true)
}
```

Pass `staff_projects(projects)` to `staff_panel()` to use the API restrictions above. On a panel with tenancy, fetch the document from the tenant's URL, such as `GET /api/staff/{tenant}/openapi.json`. The document describes the caller's available routes, attributes, filters, sorts and page sizes. Enabling the document doesn't enable any reads.

Filament checks resource access and resolves settings, including select filter options, without running the resource query. Your callbacks may still query the database.

### Generating TypeScript types

Save the document as `openapi.json` using an account with the same permissions as your client. Keep the file private to that audience. For example, use [openapi-typescript](https://openapi-ts.dev/) to generate types for the available requests and responses:

```bash
npx openapi-typescript openapi.json -o api.d.ts
```

### Describing an attribute

Filament infers simple types from typed model columns and leaves unknown types unrestricted. Use `attribute_schema()` to supply a JSON Schema for an attribute, including one inferred from a table:

```rust
use filament::resources::{Api, Resource};
use serde_json::json;

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(|api: Api<User>| {
        api.lists(["active"])
            .only([Project::name, Project::status])
            .attribute_schema(Project::status, json!({
                "type": "string",
                "enum": ["open", "closed"],
                "description": "The project status."
            }))
    })
}
```

You may also pass the Rust field name, such as `"status"`. Use `without_attribute_schema(Project::status)` to restore the inferred schema.

This only describes the response. It doesn't expose the attribute or validate its values. Use `readable()` to restrict access, since Filament can't inspect Serde exclusions without a record.

### Documenting authentication

Filament can't infer a security scheme from middleware. Add `modify_open_api_using()` to the panel above to describe your existing guard or change the API version:

```rust
use filament::Panel;
use serde_json::json;

Panel::new("staff")
    .open_api(true)
    .modify_open_api_using(|_request, mut document| {
        document["info"]["version"] = json!("2.0.0");
        document["components"]["securitySchemes"]["token"] = json!({
            "type": "http",
            "scheme": "bearer"
        });
        document["security"] = json!([{"token": []}]);

        document
    })
```

The callback runs synchronously. For caller-specific changes, have middleware insert the verified membership into the request and read it with `request.extension::<Membership>()`.

Use `without_modify_open_api_using()` to remove the callback.

## Reading a record

Send `Accept: application/vnd.api+json` and the credentials your guard expects. For example, `GET /api/staff/projects/3` returns this [JSON:API 1.1](https://jsonapi.org/format/1.1/) document:

```json
{
    "data": {
        "type": "projects",
        "id": "3",
        "attributes": { "name": "Elm", "status": "open" }
    }
}
```

JSON:API reserves `type` for the resource slug and `id` for the record key as a string. API slugs must start and end with a letter or digit. Filament omits columns named `type` or `id` and attributes with invalid [member names](https://jsonapi.org/format/1.1/#document-member-names) from `attributes`. You may still sort or filter by them when the list allows it and the query name is valid.

## Selecting fields

Use `fields[projects]=name,status` on a lookup or list to request specific attributes. Filament ignores unknown field names and returns only attributes you can read. Invalid names and fieldsets for other resource types return `400`. Use `fields[projects]=` for an empty `attributes` object.

Selecting fields doesn't change the available filters, sorts or pagination. With the [status filter](overview#filtering-and-sorting-a-list), `GET /api/staff/projects?filter[status]=open&fields[projects]=name` filters by status without returning it.

## Reading a list

This example assumes the `active` route exposes `name` and `status`, allows sorting by name and filtering by status, and uses `paginated([2, 5])`. With those settings, `GET /api/staff/projects/lists/active?filter[status]=open&sort=name&page[number]=2&page[size]=2` returns:

```json
{
    "data": [
        { "type": "projects", "id": "5", "attributes": { "name": "Oak", "status": "open" } },
        { "type": "projects", "id": "8", "attributes": { "name": "Oak", "status": "open" } }
    ],
    "meta": { "page": 2, "perPage": 2, "total": 4 }
}
```

Pass each parameter once. Use `sort=name` for ascending order or `sort=-name` for descending order. You may sort by one attribute. Pages start at 1.

## Handling errors

Missing authentication returns `401`. A panel or list denial normally returns `403`, unless the policy specifies a different status. Unpublished routes, missing records and denied lookups return `404`.

An incompatible `Accept` header returns `406`. Unsupported JSON:API parameters or extensions in `Content-Type` return `415`.

Invalid or unsupported query parameters, including `include`, return `400`. For example, requesting `sort=budget` when the API excludes it returns:

```json
{
    "errors": [
        {
            "status": "400",
            "title": "Invalid selection.",
            "source": { "parameter": "sort" }
        }
    ]
}
```
