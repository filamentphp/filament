---
title: Global search
---

## Enabling global search

Use `GloballySearchable(true)` on each resource you want users to search from the topbar. By default, Filament searches [attributes](attributes) marked `Searchable(true)` and uses `RecordTitleAttribute()` for each result's title, falling back to the record key:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	GloballySearchable(true).
	RecordTitleAttribute("name").
	Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name").
			Searchable(true),
		filament.NewAttribute("status"),
	}).
	Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
```

Filament checks the resource's scope, tenant and read permissions. It opens the record's [view page](viewing-records), then tries the [edit page](editing-records) if the user can edit the record. Without either page, it opens the record's view or edit [dialog on the list](listing-records#managing-records-in-dialogs) when the resource's table has that row action. Filament omits results without an accessible destination.

If the model's `RouteKeyName()` uses a column other than its primary key, include that column as a readable resource attribute.

## Choosing which attributes to search

Use `GloballySearchableAttributes()` to replace the default search fields. To search a related value, allow the relationship and include its attribute using dot notation:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	GloballySearchable(true).
	Relationships(filament.NewRelationship[models.Organization]("organization")).
	Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"),
		filament.NewAttribute("organization.slug"),
	}).
	GloballySearchableAttributes("name", "organization.slug")
```

<DynamicSetting language="go" methods="GloballySearchableAttributes()" expressions="none" />

Filament searches a collection such as `tasks.title` without loading the tasks. Scope the relationship query to tasks the user may read. Only scalar attributes and to-one relationships are available to result titles, details and URL callbacks.

## Disabling search term splitting

Each word may match a different attribute. Users can quote a phrase to keep the words together. Use `SplitGlobalSearchTerms(false)` to search the entire input as one phrase.

## Customizing result titles and details

Pass ordered pairs of labels and readable attribute names to `GlobalSearchResultDetails()`. Result callbacks receive a `*filament.Record` containing only the attributes the user may view. A details callback returns labels and display values instead of attribute names:

```go
import (
	"context"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	GlobalSearchResultTitle(func(ctx context.Context, record *filament.Record) (string, error) {
		return fmt.Sprint("Project #", record.Key), nil
	}).
	GlobalSearchResultDetails([][2]string{{"Status", "status"}})
```

<DynamicSetting language="go" methods="GlobalSearchResultTitle() GlobalSearchResultDetails()" expressions="none" />

## Customizing result URLs

Use `GlobalSearchResultURL()` to open another page. A link to a registered panel record page must point to the matching record on the same resource.

For a nested record, supply the parent in the URL and return an empty string to omit the result when the parent is unavailable. This example assumes the resource scope authorizes access to the parent and destination, and that `organization.id` is readable and included in any `Only()` selection on the default list:

```go
import (
	"context"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	GlobalSearchResultURL(func(ctx context.Context, record *filament.Record) (string, error) {
		organization := record.Attributes["organization.id"]
		if organization == nil {
			return "", nil
		}

		return fmt.Sprintf("/organizations/%v/projects/%v", organization, record.Key), nil
	})
```

<DynamicSetting language="go" methods="GlobalSearchResultURL()" expressions="none" />

## Limiting results

Filament fetches up to 50 matches per resource in ascending record key order before checking individual records. Use `GlobalSearchResultsLimit()` to change the limit:

```go
import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

filament.NewResource[models.Project]().
	GlobalSearchResultsLimit(10)
```

## Ordering resource groups

Use `GlobalSearchSort(-1)` to show a resource before those with the default order of zero. Resources with the same sort order appear in registration order.

## Configuring keyboard shortcuts

Use `GlobalSearchKeyBindings()` on the panel to focus search with a shortcut:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewPanel("admin").
	GlobalSearchKeyBindings("command+k", "ctrl+k")
```

## Configuring the search delay

Filament waits 500 milliseconds after the user stops typing. Use `GlobalSearchDebounce(250 * time.Millisecond)` on the panel to reduce the delay to 250 milliseconds.

<DynamicSetting language="go" methods="GlobalSearchDebounce()" expressions="none" />

## Disabling global search

Use `GloballySearchable(false)` on a resource or `GlobalSearch(false)` on the whole panel.
