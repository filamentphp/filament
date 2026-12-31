---
title: Data sources
---

## Enabling a data source

A data source lets views built in the browser read a resource's records. The browser asks for the values it needs, and the resource decides which records and values it may receive. Call `dataSource()` on a [resource](overview) to register `POST /admin/_data/projects` for the `projects` resource on the `admin` panel:

```php
use App\Enums\ProjectAttribute;
use App\Models\Project;
use Filament\Resources\Resource;

Resource::make(Project::class)
    ->attributes(ProjectAttribute::class)
    ->recordTitleAttribute('name')
    ->dataSource();
```

A data source is off by default. It requires a signed-in user who can access the panel and resource, and it reads through the [restricted resource query](overview#restricting-records). On a [tenant panel](../panels/tenancy), the URL includes the tenant the same way page URLs do. Give the browser the route's path, named `filament.{panel}.data.{slug}`, such as `route('filament.admin.data.projects', absolute: false)`.

`attributes()` names the [attribute enum](attributes) whose cases the source may return. On a model-backed resource with a manual list, only attributes built with [`fromAttribute()`](attributes#using-attributes-on-a-resource) supply default values. Without cases or related values, a model-backed resource returns record keys only. `recordTitleAttribute()` labels options by that attribute, falling back to the record key.

A caller receives only the attributes they [may view](attributes#restricting-access-to-an-attribute) and the resource [lets them read](overview#restricting-attributes). A value they may not view for one record is left out of that record, and asking a list for, or sorting by, an attribute they may not view without a record returns 422.

## Choosing values and lists

Override `configureDataSource()` and call `enabled()` to configure every registration. After [defining the `briefed` list](overview#defining-named-lists), publish it and limit every read to three values:

```php
use Filament\Resources\DataSource;

public function configureDataSource(DataSource $source): DataSource
{
    return $source
        ->enabled()
        ->lists(['briefed'])
        ->only(['name', 'created_at', 'brief.summary']);
}
```

A related value such as `brief.summary` names one attribute of a relationship you allow with `relationships()`. Add the path to `only()`, or to `recordOnly()` for a single record if `only()` isn't set. If you declare resource attributes manually, include the path there too.

`record()`, `recordOnly()`, `defaultList()`, `lists()`, `modifyListUsing()` and `only()` narrow reads as they do for the [resource API](api#choosing-attributes-and-lists). Unlike the API, a data source keeps the list's table defaults for filters, ordering and pagination.

Enabling one interface doesn't publish the other. Pass a callback to `dataSource()` to adjust the settings for one panel, or `false` to disable it.

## Registering a standalone data source

Register a named source that isn't backed by a model with `DataSource::make()` in a service provider's `boot()` method. A standalone source's `attributes()` accepts only an enum class.

This registers `POST /_data/countries`, named `filament.data.countries`, with the `web` middleware. Add your own middleware to restrict access:

```php
use App\Enums\CountryAttribute;
use Filament\Resources\DataSource;
use Filament\Resources\Filters\SelectFilter;
use Filament\Resources\RecordList;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(static function (): void {
    $countries = [
        'fr' => ['name' => 'France', 'region' => 'europe'],
        'jp' => ['name' => 'Japan', 'region' => 'asia'],
    ];

    DataSource::make('countries')
        ->attributes(CountryAttribute::class)
        ->recordTitleAttribute('name')
        ->list(RecordList::make()
            ->filters([SelectFilter::make('region')->options(['europe' => 'Europe', 'asia' => 'Asia'])])
            ->sort('region_then_name')
            ->defaultSort('name'))
        ->records(static fn (array $filters, ?string $sortColumn, string $sortDirection, ?string $search, ?array $keys): array => collect($countries)
            ->filter(static fn (array $country, string $key): bool => (($filters['region'] ?? $country['region']) === $country['region'])
                && (($search === null) || str_contains(mb_strtolower($country['name']), mb_strtolower($search)))
                && (($keys === null) || in_array($key, $keys, true)))
            ->sortBy($sortColumn === 'region_then_name'
                ? [['region', $sortDirection], ['name', $sortDirection]]
                : ($sortColumn ?? 'name'), descending: $sortDirection === 'desc')
            ->all())
        ->register();
});
```

`records()` returns attribute arrays indexed by record key. It may request `$filters`, `$sortColumn`, `$sortDirection`, `$search`, `$keys`, `$page` and `$recordsPerPage`. Filament has already validated each input against the list. `$keys` lists the records a lookup needs.

By default, return every matching record or a `LengthAwarePaginator` for the requested page. If you set a [pagination mode](overview#choosing-a-pagination-mode) on the source's list, return the [matching paginator](../tables/overview#supplying-your-own-records) for list requests.

Request `PaginationMode $paginationMode` to distinguish a cursor list from a select's first page. Options and key lookups use `PaginationMode::Simple` and accept a numbered paginator or all matching records.

For a named sort, pass the name to `sort()` without a query. Your callback receives the name in `$sortColumn` and applies the ordering before pagination.

An attribute's `authorizeView()` callback receives each row as an array `$record`, or `null` before the read. Type it `array | Country | null` when the same enum also describes a `Country` model.

## Using a source as a resource

Pass a named source to `Resource::fromSource()` instead of registering a standalone route. The resource uses `records()` for both `find()` and `paginate()`:

```php
use App\Enums\CountryAttribute;
use Filament\Resources\DataSource;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\RecordList;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Http;

$source = DataSource::make('countries')
    ->attributes(CountryAttribute::class)
    ->recordTitleAttribute('name')
    ->list(RecordList::make()
        ->searchable(['name'])
        ->paginated([10, 25]))
    ->records(static fn (?array $keys, ?string $listSearch, ?string $search): array => Http::get('https://example.com/countries', [
        'codes' => $keys,
        'name' => $listSearch ?? $search,
    ])->throw()->json());

Resource::fromSource($source)
    ->table(Table::make()
        ->columns([TextColumn::make('name'), TextColumn::make('region')])
        ->poll('10s'))
    ->pages(['index' => ListRecords::route('/')]);
```

This service returns all matching countries keyed by code. `poll('10s')` checks the current page for changes every ten seconds. Enable `dataSource()` or the [API](api) separately to publish reads outside the table.

### Restricting source attributes

If the source declares an attribute enum, the resource may select a subset by name. The source's attribute permissions still apply, including when an action submits a field built with `make()`. Attribute callbacks receive the original row as an array, or `null` on create.

Without an enum, declare the resource's attributes by name. Use `only()` to limit the values you publish. Eloquent query callbacks, relationship columns, reordering and bulk actions require a model-backed resource.

### Restricting list capabilities

Use `$list` to distinguish [named lists](overview#defining-named-lists) in `records()`. Set `record(false)` on the source for a list without lookups, or `defaultList(false)` for lookups without a default list.

Declare the supported filters, sorts, searches, groupings and [pagination mode](overview#choosing-a-pagination-mode) on the source's list. Resource lists, tables and the API may narrow those choices. Adding an unsupported choice raises a configuration error, as does adding a [summary](../tables/summaries). Use `paginationMode(PaginationMode::Simple)` and return a `Paginator` if the service doesn't count records.

### Restricting access to source records

Use `authorizeResourceUsing()` to check access before loading records. `authorizeRecordUsing()` receives a `Filament\Resources\Record` with `key` and `attributes`. A Laravel policy for `Record` applies to every source, so use resource callbacks for restrictions specific to one resource.

Filament removes denied records from an array before counting and paging. If you return a paginator, restrict the records to the caller before counting or paging them yourself.

### Scoping a source to a tenant

On a [tenant panel](../panels/tenancy), request `$tenant` in each read and write callback and scope the service request to it. Use `scopeToTenant(false)` only for records shared by all tenants. A standalone route doesn't inherit the resource's access checks.

### Nesting a source under a parent

A source resource nested under a [parent resource](nesting#nesting-a-data-source-resource) must request `$parentRecord` in each read and write callback and scope the service request to it.

## Writing through a source

Define only the operations the service supports. `createUsing()` and `updateUsing()` return the saved `Record`. `deleteUsing()` returns nothing:

```php
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\DataSource;
use Filament\Resources\Record;
use Illuminate\Support\Facades\Http;

$source = DataSource::make('countries')
    ->records(static fn (?array $keys): array => Http::get('https://example.com/countries', [
        'codes' => $keys,
    ])->throw()->json())
    ->updateUsing(static function (Record $record, array $data): Record {
        $url = 'https://example.com/countries/' . rawurlencode((string) $record->key);
        $response = Http::patch($url, $data)->throw();

        return new Record($record->key, $response->json());
    });

$editCountry = EditAction::make()
    ->source($source)
    ->schema([TextInput::make('name')->required()]);
```

On a resource page or table, omit `source()` on the action to inherit the resource's source, form and permissions. To share the action with the [API](api#creating-updating-and-deleting-records), register it in `actions()`. The API runs the same action hooks, validating the attributes' rules, options and update permissions instead of submitting the form.

Create and update callbacks may request the validated `$data`. Update and delete callbacks receive the freshly loaded `$record` and require record lookups.

Use [`readIdentifierUsing()`](api#rejecting-stale-records) with `requiresReadIdentifier()` on the action to reject a stale read. Compare the version in the service's write itself. Filament doesn't lock remote records. Approvals and retryable actions require a model-backed resource.

## Running an action without a resource

Run the action above as an authenticated user with `$editCountry->run('fr', ['name' => 'France'])`. A standalone action uses its own schema and authorization. It doesn't inherit policies from a resource that uses the same source.

## Searching a list

Configure [searchable attributes](api#choosing-which-attributes-to-search) on the list. Send `search` for a general search and `columnSearches` for individual searches, even when you don't request those values in `attributes`:

```json
{ "search": "London", "columnSearches": { "number": "123" } }
```

For a standalone source, apply the searches in `records()` before counting or paging. Request `$listSearch` and `$columnSearches` for the trimmed inputs, `$searchColumns` for the allowed general search attributes, and `$searchWords` and `$columnSearchWords` for the split terms. Individual inputs and terms are keyed by attribute name.

An option request uses `options.search` to match the title instead. It supplies `$search` without list search terms.

## Grouping a list

Call `groups()` on the list to offer a choice of groupings. Use `defaultGroup()` to group records when the request omits `grouping`:

```php
use Filament\Resources\RecordList;

RecordList::make()
    ->groups(['status'])
    ->defaultGroup('status', direction: 'desc');
```

The data source may narrow the list's groupings by ID, including a fixed default set with `defaultGroup()` alone. It can't add a grouping or replace a source definition.

With numbered or simple pagination, send the group ID in `grouping` and `asc` or `desc` in `groupingDirection`:

```json
{ "grouping": "status", "groupingDirection": "asc", "attributes": ["name"] }
```

When grouping is active, the response includes `grouping` and `groupingDirection` alongside `records`, even on an empty page.

Each grouped record includes `group` alongside `attributes`, even when you don't request the grouping attribute. Use `id` and the nullable `key` to identify the group, and `title` and the optional `description` to display it.

Send `{"grouping": ""}` to clear a selectable default and receive records without `group`.

For a standalone source, request `?string $grouping` and `string $groupingDirection` in `records()`. `$grouping` is `null` for ungrouped lists, options and key lookups.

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
