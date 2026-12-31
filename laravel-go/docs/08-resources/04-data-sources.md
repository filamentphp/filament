---
title: Data sources
---

## Enabling a data source

A data source lets views built in the browser read a resource's records. The browser asks for the values it needs, and the resource decides which records and values it may receive. Call `DataSource(true)` on a [resource](overview) to register `POST /admin/_data/projects` for the `projects` resource on the `admin` panel:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	Attributes(models.ProjectAttributes).
	RecordTitleAttribute("name").
	DataSource(true)
```

A data source is off by default. It requires a signed-in user who can access the panel and resource, and it reads through the [restricted resource query](overview#restricting-records). On a [tenant panel](../panels/tenancy), the URL includes the tenant the same way page URLs do. Give the browser the path of the route named `filament.{panel}.data.{slug}`: `urls.Route(ctx, "filament.admin.data.projects")` returns an absolute URL, so pass its `RequestURI()` after `url.Parse()`.

Declare a `[]filament.HasAttribute` slice of [attribute cases](attributes) on the resource with `Attributes()`. A data source uses those cases, not table columns. If you mix cases with manual attributes, only the ones built with `NewAttributeFromAttribute()` supply model columns to the data source. Plain `NewAttribute()` declarations can still expose those columns through the [resource API](api).

A caller receives only the attributes they [may view](attributes#restricting-access-to-an-attribute) and the resource [lets them read](overview#restricting-attributes). A value they may not view for one record is left out of that record, and asking a list for, or sorting by, an attribute they may not view without a record returns 422. Without cases or related values, a source returns record keys only. `RecordTitleAttribute()` labels options by that attribute, falling back to the record key.

## Choosing values and lists

Pass a callback to `DataSource()` to enable it and adjust its settings. This example publishes a [named list](overview#defining-named-lists) of projects with briefs and limits every read to three values:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/model"

	"app/models"
)

filament.NewResource[models.Project]().
	Attributes(models.ProjectAttributes).
	Relationships(filament.NewRelationship[models.ProjectBrief]("brief")).
	RecordTitleAttribute("name").
	Lists(map[string]*filament.RecordList{
		"briefed": filament.NewRecordList().ModifyQueryUsing(func(_ context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
			return query.Has("brief")
		}),
	}).
	DataSource(func(source *filament.DataSource) *filament.DataSource {
		return source.
			Lists("briefed").
			Only("name", "created_at", "brief.summary")
	})
```

A related value such as `brief.summary` names one attribute of a relationship you allow with `Relationships()`. Add the path to `Only()`, or to `RecordOnly()` for a single record if `Only()` isn't set. If you declare resource attributes manually, include the path there too.

`Record()`, `RecordOnly()`, `DefaultList()`, `Lists()`, `ModifyListUsing()` and `Only()` narrow reads as they do for the [resource API](api#choosing-attributes-and-lists). Unlike the API, a data source keeps the list's table defaults for filters, ordering and pagination.

Enabling one interface doesn't publish the other. Pass a callback to `DataSource()` to adjust the settings for one panel, or `false` to disable it.

## Registering a standalone data source

On a standalone source, pass the `[]filament.HasAttribute` slice directly to `Attributes()`. It doesn't accept manual attributes or a callback. A resource's source takes its attributes, title and list from the resource instead.

Register a named source that isn't backed by a model with `filament.NewDataSource()`, `Name()` and `Register()` in your application's web routes. This registers `POST /_data/countries`, named `filament.data.countries`. Pass a router with the middleware you need. This example uses the application's session guard to require sign-in:

```go
import (
	"cmp"
	"slices"
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/routing"

	"app/models"
)

var countries = []filament.Record{
	{Key: "fr", Attributes: map[string]any{"name": "France", "region": "europe"}},
	{Key: "jp", Attributes: map[string]any{"name": "Japan", "region": "asia"}},
}

var countrySource = filament.NewDataSource().
	Name("countries").
	Attributes(models.CountryAttributes).
	RecordTitleAttribute("name").
	List(filament.NewRecordList().
		Filters([]filament.ListFilter{
			filters.NewSelectFilter("region").Options([][2]string{{"europe", "Europe"}, {"asia", "Asia"}}),
		}).
		Sort("region_then_name").
		Searchable("name").
		SplitSearchTerms(false).
		Paginated(5).
		DefaultSort("name")).
	Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
		search := cmp.Or(options.ListOptions.Search, options.Search)
		var matches []filament.Record
		for _, country := range countries {
			name := country.Attributes["name"].(string)
			region, filtered := options.Filters["region"]
			if filtered && region != country.Attributes["region"] ||
				search != nil && !strings.Contains(strings.ToLower(name), strings.ToLower(*search)) ||
				options.Keys != nil && !slices.Contains(options.Keys, country.Key.(string)) {
				continue
			}
			matches = append(matches, country)
		}
		slices.SortFunc(matches, func(left, right filament.Record) int {
			order := cmp.Compare(left.Attributes["name"].(string), right.Attributes["name"].(string))
			if options.Sort == "region_then_name" {
				order = cmp.Or(cmp.Compare(left.Attributes["region"].(string), right.Attributes["region"].(string)), order)
			}
			if options.Direction == "desc" {
				return -order
			}

			return order
		})

		return matches, nil
	})

laravel.Options{
	Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
		countrySource.Register(route.Middleware(auth.Authenticate{}))
	}},
}
```

`Records()` returns each record with its key and attributes. Its `options` hold `Filters`, `Sort`, `Direction`, `Page`, `Cursor`, `PerPage`, `Search` and `Keys`. Filament has already validated each input against the list. `Keys` lists the records a lookup needs.

By default, return every matching record as a `[]filament.Record` or a `*pagination.Paginator[filament.Record]` for the requested page. If you set a [pagination mode](overview#choosing-a-pagination-mode) on the source's list, return the [matching paginator](../tables/overview#supplying-your-own-records) for list requests.

Use `options.PaginationMode` to distinguish a cursor list from a select's first page. Options and key lookups use `filament.PaginationModeSimple` and accept a numbered paginator or all matching records. To return different paginator types, use `filament.RecordPaginator` as the callback's return type.

Cursor callbacks receive the validated native cursor in `options.Cursor`; parse it with `pagination.ParseCursor()` when nonempty.

For a named sort, pass the name to `Sort()`. Your callback receives the name in `options.Sort` and applies the ordering before pagination.

An attribute's `AuthorizeView()` callback receives each row's attributes as its record, so read them with `ctx.Subject[map[string]any]()`, which returns nil before the read. When the same attribute also describes a `Country` model, check `ctx.SubjectType()` before calling `Subject()`, since asking for another type returns an error.

## Using a source as a resource

Pass a named source like `countrySource` above to `NewResourceFromSource()` instead of supplying a model. You don't need to register the standalone route. This resource uses the same records, attributes and list for its [table](../tables/overview), browser data and [API](api):

```go
import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func Countries(source *filament.DataSource) *filament.Resource[filament.Record] {
	return filament.NewResourceFromSource(source).
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name"), tables.NewTextColumn("region")).
			Poll(10 * time.Second)).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")}).
		DataSource(true).
		API(true)
}
```

Register the resource on the panel with `Resources()`. `Find()` passes the requested key in `options.Keys`. Keep string keys such as `"007"` intact. Set `Record(false)` on the source for a list without lookups, or `DefaultList(false)` for lookups without any lists, including named lists.

### Restricting source attributes

When the source declares attribute cases, the resource's `Attributes()` can select a subset by name. The source's access checks, rules and choices still apply. If the source declares no cases, you can use `NewAttribute()` on the resource instead, including for browser data.

### Restricting list capabilities

Declare supported filters, sorts, searches, groups and pagination on the source's `List()`. A `DefaultList()` override on the source further limits every resource list.

The resource, its [named lists](overview#defining-named-lists), table, browser data and API can restrict these choices. For example, a list can offer just `Paginated(5)` when the provider supports `Paginated(5, 10)`. Adding an unsupported choice raises a configuration error.

Use `options.List` to distinguish named lists in `Records()`. Query callbacks, relationship columns, reordering, inline editing and bulk actions require a model.

### Restricting access to source records

Use `AuthorizeResourceUsing()` to check access before loading records. `AuthorizeRecordUsing()` receives a `*filament.Record`.

Filament removes denied records from a slice before counting and paging. If you return a paginator, restrict the records to the caller before counting or paging them yourself.

### Scoping a source to a tenant

On a [tenant panel](../panels/tenancy), use `filament.Tenant[Team](ctx)` in every read and write callback to restrict the provider to the verified team. A scoped resource won't call the provider without its tenant. Use `ScopeToTenant(false)` only for records shared by all tenants. A standalone route doesn't inherit the resource's policies or tenant checks.

### Nesting a source under a parent

A source resource nested under a [parent resource](nesting#nesting-a-data-source-resource) must call `filament.ParentRecord[models.Course](ctx)` in each read and write callback and scope the service request to it.

## Writing through a source

Enable each operation separately. `CreateUsing()` and `UpdateUsing()` return the saved record, including its key. `DeleteUsing()` returns an error if deletion fails. Edit and delete require `Records()` and enabled record lookups. To remove an operation, use `WithoutCreateUsing()`, `WithoutUpdateUsing()` or `WithoutDeleteUsing()`.

Configure writes on the source, not with the action's `Using()` method. Actions on the resource's table inherit its source, form and access checks. To share an action with the API, register it on the resource:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func EditableCountries(source *filament.DataSource, update func(*filament.Context, *filament.Record, map[string]any) (filament.Record, error)) *filament.Resource[filament.Record] {
	return filament.NewResourceFromSource(source.UpdateUsing(update)).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Actions(actions.NewEditAction()).
		API(filament.NewAPI().Update(true).UpdateOnly("name"))
}
```

An edit checks the current record and `AuthorizeEditUsing()` before updating it. Use `ReadIdentifierUsing()` with `RequiresReadIdentifier(true)` on the action to reject a stale read. The provider must enforce any atomic version check itself. Filament doesn't start a database transaction or retry a source write. If `After()` fails after the provider saves a change, the outcome is `unknown`. Check the provider before trying again.

The form validates submitted fields and maps them to attribute names before `MutateDataUsing()`. The API validates the attributes' rules, options and update permissions instead of submitting the form. Both run the same action hooks. An attribute's `AuthorizeUpdate()` receives the original attributes as its subject, or no subject for a create.

## Running an action without a resource

To run an action as an authenticated user without registering a resource or a panel, call `Source()` and supply the action's own schema and authorization. For example, pass a source with `CreateUsing()` to this function:

```go
import (
	"context"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func CreateCountry(ctx context.Context, source *filament.DataSource, name string) (*filament.Record, error) {
	return actions.NewCreateAction().Source(source).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		RunSourceCreate(ctx, map[string]any{"name": name})
}
```

Use `RunSourceEdit(ctx, key, data)` or `RunSourceDelete(ctx, key)` for an existing record. Standalone actions use the active panel tenant when called on a tenant panel. They don't apply policies from a resource that happens to use the same source.

## Searching a list

Configure [searchable attributes](api#choosing-which-attributes-to-search) on the list. Send `search` for a general search and `columnSearches` for individual searches, even when you don't request those values in `attributes`:

```json
{ "search": "London", "columnSearches": { "number": "123" } }
```

For a standalone source, apply the searches in `Records()` before counting or paging. Use `options.ListOptions.Search` and `options.ColumnSearches` for the trimmed inputs, `options.SearchColumns` for the allowed general search attributes, and `options.SearchWords` and `options.ColumnSearchWords` for the split terms. Individual inputs and terms are keyed by attribute name.

`options.Search` is only for matching option titles and is `nil` for list requests. An option request sends `options.search` and leaves `options.ListOptions.Search` unset.

## Grouping a list

Call `Groups()` on the list to offer a choice of groupings. Use `DefaultGroup()` to group records when the request omits `grouping`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
)

filament.NewRecordList().
	Groups([]string{"status"}).
	DefaultGroup("status").
	DefaultGroupDirection(db.Desc)
```

The data source may narrow the list's groupings by ID, including a fixed default set with `DefaultGroup()` alone. It can't add a grouping or replace a source definition.

With numbered or simple pagination, send the group ID in `grouping` and `asc` or `desc` in `groupingDirection`:

```json
{ "grouping": "status", "groupingDirection": "asc", "attributes": ["name"] }
```

When grouping is active, the response includes `grouping` and `groupingDirection` alongside `records`, even on an empty page.

Each grouped record includes `group` alongside `attributes`, even when you don't request the grouping attribute. Use `id` and the nullable `key` to identify the group, and `title` and the optional `description` to display it.

Send `{"grouping": ""}` to clear a selectable default and receive records without `group`.

For a standalone source, use `options.Grouping` and `options.GroupingDirection` in `Records()`. `options.Grouping` is `nil` for ungrouped lists, options and key lookups.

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

Simple pagination returns `hasMore` instead of `total`. Cursor pagination returns `previousCursor` and `nextCursor` instead of `page` and `total`. Send a non-null cursor as `cursor` with the same list, filters, `search`, `columnSearches`, sort and page size.

An unknown input, or a value the list doesn't offer, returns 422 with `{"message": "Invalid data request.", "parameter": "sort"}`. A guest receives 401. A user who can't access the resource receives 403 for a list, and 404 for a record, as does an unknown list or record.
