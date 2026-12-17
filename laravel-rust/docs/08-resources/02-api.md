---
title: Read-only API
---

## Enabling the API

Call `api(true)` on a [resource](overview) to expose individual records and the default list, if it has one. The API requires an authenticated user. You don't need a table or a page.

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

This registers `GET /api/staff/projects/{key}` and `GET /api/staff/projects`. The URL uses the panel ID regardless of the panel's browser path. Use letters `a` to `z` or `A` to `Z`, digits, hyphens and underscores in IDs, resource slugs and exposed list names.

Configure your guard in `api_middleware()` for JSON:API authentication errors. Laravel's global and API group middleware run first and format their own errors.

Filament requires an authenticated user before running the panel's shared `middleware()`. The panel's access and email verification requirements still apply.

For a [resource scoped to a verified membership](overview#reading-records-with-a-verified-membership), use `api_from_extension(true)` instead. Middleware must verify the authenticated user's membership and insert it into the request extensions. A missing membership returns `403`.

## Choosing attributes and lists

Pass a closure to `api()` to enable the API and adjust its settings. For example, publish the resource's `active` list alongside the default routes and keep `budget` out of the API even for staff who can see it in the panel:

```rust
use filament::resources::{Api, Resource};

use crate::models::{Project, User};

fn staff_projects(projects: Resource<Project, User>) -> Resource<Project, User> {
    projects.api(|api: Api| {
        api.lists(["active"])
            .only([Project::name, Project::status])
    })
}
```

By default, new readable attributes appear automatically, subject to each list's selection. `only()` narrows the result, sorts and filter targets, including aliases. If it removes the list's default sort, the API orders by ascending primary key. Use `only([])` for keys alone or `without_only()` to remove the API restriction.

Only named lists you pass to `lists()` get routes. Use `record(false)` to disable lookups and `default_list(false)` to disable the default list independently. Pass `Api::new()` with new settings to replace the current ones or `false` to disable all routes.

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

Use `fields[projects]=name,status` on a lookup or list to request specific attributes. Filament returns only the requested attributes you can read. Unknown fields are ignored. `fields[projects]=` returns an empty `attributes` object.

Selecting fields doesn't change the available filters, sorts or pagination. For example, `GET /api/staff/projects?filter[status]=open&fields[projects]=name` filters by status without returning it.

## Reading a list

Use the list's filters, sortable attributes and page sizes. For an `active` list with `paginated([2, 5])`, `GET /api/staff/projects/lists/active?filter[status]=open&sort=name&page[number]=2&page[size]=2` returns:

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
