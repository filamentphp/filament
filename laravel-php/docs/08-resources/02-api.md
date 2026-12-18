---
title: Read-only API
---

## Enabling the API

Call `api()` on a [resource](overview) to expose individual records and the default list, if it has one. The API requires an authenticated user. You don't need a table or a page.

The API is off by default. When enabled, the API and its OpenAPI document use the [resource table's defaults](../tables/overview#inferring-resource-attributes-and-lists) unless you override them. Publish each named list explicitly.

For example, register an API-only panel using the `ProjectResource` from the overview and your application's `api` guard:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Panel;

Panel::make('staff')
    ->pages([])
    ->apiMiddleware(['auth:api'])
    ->resources([ProjectResource::make()->api()])
    ->register();
```

This registers `GET /api/staff/projects/{key}` and `GET /api/staff/projects`. The URL uses the panel ID regardless of the panel's browser path. On a panel with [tenancy](../panels/tenancy), the URL includes the tenant the same way page URLs do, such as `GET /api/staff/{tenant}/projects`. An unknown tenant, or one the user can't access, returns 404. Use letters `a` to `z` or `A` to `Z`, digits, hyphens and underscores in IDs, resource slugs and exposed list names.

Configure your guard in the `api` middleware group or `apiMiddleware()`. Filament requires an authenticated user before running the panel's shared `middleware()`. The panel's access and email verification requirements still apply. [Restrict the resource query](overview#restricting-records) to the user's verified organization before Filament counts or retrieves records.

If you use custom API authentication middleware alongside shared `auth` middleware, implement `Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests` on your middleware so Laravel runs it before `auth`.

## Choosing attributes and lists

To configure every registration of `ProjectResource`, override `configureApi()` and call `enabled()`. After [defining the `active` list](overview#defining-named-lists), publish it alongside the default routes and keep `budget` out of the API even for staff who can see it in the panel:

```php
use Filament\Resources\Api;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->lists(['active'])
        ->only(['name', 'status']);
}
```

By default, new readable attributes appear automatically, subject to each list's selection. `only()` narrows the result, sorts and filter targets, including aliases. If it removes the list's default sort, the API orders by ascending primary key. Use `only([])` for keys alone or `only(null)` to remove the API restriction.

Only named lists you pass to `lists()` get routes. Use `record(false)` to disable lookups and `defaultList(false)` to disable the default list independently.

To adjust the settings for one panel, pass a callback to `api()` before adding the resource to `resources()`:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Resources\Api;

ProjectResource::make()
    ->api(static fn (Api $api) => $api
        ->record(false)
        ->defaultList(false)
        ->lists(['active']));
```

`api()` and the callback form enable the current settings. Pass `Api::make()` with new settings to replace them or `false` to disable all routes. The panel keeps the settings it received at registration.

## Customizing individual routes

Use `recordOnly()` to select attributes for individual lookups and `defaultList()` to customize the collection. For example, if the resource includes `budget`, return it on the detail route and omit it from both lists:

```php
use Filament\Resources\Api;
use Filament\Resources\RecordList;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->recordOnly(['name', 'status', 'budget'])
        ->defaultList(static fn (RecordList $list) => $list
            ->only(['name', 'status'])
            ->paginated([25, 50])
            ->defaultPaginationPageOption(25))
        ->lists(['active'])
        ->modifyListUsing('active', static fn (RecordList $list) => $list
            ->only(['name']));
}
```

`modifyListUsing()` changes a named route without publishing it. Each route starts from the resource's own list, so changing the default API list leaves named lists, tables and direct calls to `paginate()` unchanged.

You may replace settings inferred from the table. The resource's access rules, explicit list restrictions and API-wide `only()` still apply. If you remove a configured default page size, choose another with `defaultPaginationPageOption()`.

Modify the supplied `RecordList` in each callback. You may request the current `$user` and container services. Use `recordOnly(null)`, `defaultList(true)` or `modifyListUsing('active', null)` to restore the corresponding defaults.

## Generating an OpenAPI document

Add `openApi()` to the `staff` panel to register `GET /api/staff/openapi.json`. Fetch the [OpenAPI 3.1](https://spec.openapis.org/oas/v3.1.0.html) document as `application/json` with the same credentials you use for the API:

```php
use App\Filament\Resources\Projects\ProjectResource;
use Filament\Panel;

Panel::make('staff')
    ->pages([])
    ->apiMiddleware(['auth:api'])
    ->resources([ProjectResource::make()->api()])
    ->openApi()
    ->register();
```

On a panel with tenancy, fetch the document from the tenant's URL, such as `GET /api/staff/{tenant}/openapi.json`. The document describes the caller's available routes, attributes, filters, sorts and page sizes. Enabling the document doesn't enable any reads.

Filament checks resource access and resolves settings, including select filter options, without running the resource query. Your callbacks may still query the database.

### Generating TypeScript types

Save the document as `openapi.json` using an account with the same permissions as your client. Keep the file private to that audience. For example, use [openapi-typescript](https://openapi-ts.dev/) to generate types for the available requests and responses:

```bash
npx openapi-typescript openapi.json -o api.d.ts
```

### Describing an attribute

Filament infers types from simple Eloquent casts where possible and leaves unknown types unrestricted. Use `attributeSchema()` to supply a Laravel JSON schema for an attribute, including one inferred from a table:

```php
use Filament\Resources\Api;
use Illuminate\JsonSchema\JsonSchema;

public function configureApi(Api $api): Api
{
    return $api
        ->enabled()
        ->lists(['active'])
        ->only(['name', 'status'])
        ->attributeSchema('status', JsonSchema::string()
            ->enum(['open', 'closed'])
            ->description('The project status.'));
}
```

This only describes the response. It doesn't expose the attribute or validate its values. Use `attributeSchema('status', null)` to restore type inference.

### Documenting authentication

Filament can't infer a security scheme from middleware. Add `modifyOpenApiUsing()` to the panel above to describe your existing guard or change the API version:

```php
use Filament\Panel;

Panel::make('staff')
    ->openApi()
    ->modifyOpenApiUsing(static function (array $document): array {
        $document['info']['version'] = '2.0.0';
        $document['components']['securitySchemes']['token'] = ['type' => 'http', 'scheme' => 'bearer'];
        $document['security'] = [['token' => []]];

        return $document;
    });
```

Use `modifyOpenApiUsing(null)` to remove the callback.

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
