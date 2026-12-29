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
		DefaultSort("name")).
	Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
		var matches []filament.Record
		for _, country := range countries {
			name := country.Attributes["name"].(string)
			region, filtered := options.Filters["region"]
			if filtered && region != country.Attributes["region"] ||
				options.Search != nil && !strings.Contains(strings.ToLower(name), strings.ToLower(*options.Search)) ||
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
