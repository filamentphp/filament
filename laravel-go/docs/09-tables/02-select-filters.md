---
title: Select filters
---

## Introduction

Use `NewSelectFilter()` to filter a table by a set of options. By default, it matches the attribute with the same name:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewSelectFilter("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	})
```

You may also pass a `[]forms.SelectOption`, an [enum's options](../resources/enums#using-an-enum-for-options) or a callback to `Options()`. Filament rejects a value that isn't one of the options, in the table, `Paginate()` and the [API](../resources/api).

## Customizing the attribute used by a select filter

Use `Attribute()` to match a different attribute:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewSelectFilter("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	}).
	Attribute("status_id")
```

## Multi-select filters

Use `Multiple(true)` to let users choose several options. A record matches if it matches any chosen option:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewSelectFilter("status").
	Multiple(true).
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	})
```

Pass several values to the API by repeating the parameter, as in `?filter[status][]=draft&filter[status][]=reviewing`. When you [supply your own records](overview#supplying-your-own-records), `options.Filters["status"]` holds a `[]any` of the chosen values.

<DynamicSetting language="go" methods="Multiple()" expressions="none" />

## Relationship select filters

Use `Relationship()` to load the options from a `belongs_to` or `belongs_to_many` relationship of the table's model. Pass the model and related model types, the relationship field name and the column that labels each option. `AuthorizeOptionUsing()` is required: return `nil` for each related `record` the user may choose, or an `auth.Denial` to omit it:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/auth"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(ctx *filament.Context, record *models.User) error {
		return auth.Allow(record.EmailVerifiedAt != nil)
	})
```

Filament checks each option when listing it and checks every chosen record again before filtering. A relationship filter isn't one attribute, so register it only for users who may filter by the relationship. Filament loads the options a page at a time as the user scrolls.

### Searching select filter options

Use `Searchable(true)` to let users search the options. To search other columns of the related model, pass their names:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil }).
	Searchable([]string{"name", "email"})
```

A multiple relationship filter is searchable unless you call `Searchable(false)`. Filament labels chosen records even when they're outside the current results.

### Preloading the select filter relationship options

A searchable relationship filter starts without options. Use `Preload(true)` to list them before the user searches:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil }).
	Searchable(true).
	Preload(true)
```

<DynamicSetting language="go" methods="Searchable() Preload()" expressions="none" />

### Filtering empty relationships

By default, a chosen option only matches records with a related record. Use `EmptyRelationshipOption(true)` to add a "None" option that matches records without one:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil }).
	EmptyRelationshipOption(true)
```

Use `EmptyRelationshipOptionLabel()` to rename the option:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil }).
	EmptyRelationshipOption(true).
	EmptyRelationshipOptionLabel("No author")
```

The empty option has the value `__empty`, as in `?filter[author]=__empty`.

<DynamicSetting language="go" methods="EmptyRelationshipOptionLabel()" expressions="none" />

### Customizing relationship option labels

Use `RelationshipWithoutTitle()` and `GetOptionLabelFromRecordUsing()` to label each option from its related record. The filter indicator uses the same labels:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewSelectFilter("author").
	RelationshipWithoutTitle[models.Post, models.User]("Author").
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil }).
	GetOptionLabelFromRecordUsing(func(ctx *filament.Context, record *models.User) (string, error) {
		return record.Name + " (" + record.Email + ")", nil
	})
```

### Customizing the select filter relationship query

Use `RelationshipModifyQueryUsing()` to modify the query that retrieves the options. Filament only accepts chosen records that this query returns:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"go.laravel.com/model"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	RelationshipModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[models.User], search *string) *model.Builder[models.User] {
		return query.WhereNotNull("email_verified_at")
	}).
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil })
```

## Disabling placeholder selection

Use `SelectablePlaceholder(false)` to stop users from choosing the placeholder to clear the filter. Users can still clear it by removing its indicator or choosing **Reset**:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewSelectFilter("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	}).
	Default("draft").
	SelectablePlaceholder(false)
```

## Using the JavaScript select

A single select filter with fixed options uses the browser's native control unless it's searchable. Use `Native(false)` to use the JavaScript select instead:

```go
import "github.com/filamentphp/filament-laravel-go/filters"

filters.NewSelectFilter("status").
	Options([][2]string{
		{"draft", "Draft"},
		{"reviewing", "Reviewing"},
		{"published", "Published"},
	}).
	Native(false)
```

<DynamicSetting language="go" methods="Native()" expressions="none" />

## Limiting the number of options

Use `OptionsLimit()` to change how many options a searchable filter displays, or how many options a relationship filter loads at a time. The default is 50:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"

	"app/models"
)

filters.NewSelectFilter("author").
	Relationship[models.Post, models.User]("Author", "name").
	AuthorizeOptionUsing(func(*filament.Context, *models.User) error { return nil }).
	Searchable(true).
	OptionsLimit(20)
```

<DynamicSetting language="go" methods="SelectablePlaceholder() OptionsLimit()" expressions="none" />
