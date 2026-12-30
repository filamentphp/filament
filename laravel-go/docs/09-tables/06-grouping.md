---
title: Grouping rows
---

## Introduction

You may group records that share a value under a heading. Define the groupings on the resource's [list](../resources/overview#filtering-and-sorting-a-list) so the table, [API](../resources/api#grouping-records) and [data source](../resources/data-sources#grouping-a-list) use the same rules:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewResource[models.Order]().
	List(filament.NewRecordList().
		DefaultGroup("status"))
```

The caller must be able to read the attribute, but you don't need to display it as a column. Use numbered or simple pagination. Cursor pagination doesn't support grouping.

## Setting the default grouping direction

Groups appear in ascending order by default. To reverse them, call `DefaultGroupDirection(db.Desc)` after `DefaultGroup()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
)

filament.NewRecordList().
	DefaultGroup("status").
	DefaultGroupDirection(db.Desc)
```

## Allowing users to choose between groupings

Use `Groups()` to let users choose how to group records. Include the default in the choices to let users switch to another grouping or select **No grouping**:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewRecordList().
	Groups([]*filament.Group{
		filament.NewGroup("status").
			Collapsible(true),
		filament.NewGroup("customer.name"),
		filament.NewGroup("ordered_at").
			Date(true),
	}).
	DefaultGroup("status")
```

<DynamicSetting language="go" methods="Groups() DefaultGroup() DefaultGroupDirection()" expressions="none" />

For plain attributes, pass `Groups([]string{"status", "country"})`. Use `Groups([]string{})` to remove the choices and `WithoutDefaultGroup()` to clear an inherited default.

The `Groups()` callback receives copies of the inherited groups. For example, on a named list you may change a label without affecting the default list:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewRecordList().
	Groups(func(ctx context.Context, inherited []*filament.Group) ([]*filament.Group, error) {
		for _, group := range inherited {
			if group.GetID() == "status" {
				group.Label("Delivery status")
			}
		}

		return inherited, nil
	})
```

## Grouping records when paginating a resource

When calling `Paginate()` on a resource, pass `filament.ListOptions{Grouping: new("status"), GroupingDirection: "desc"}` to choose a grouping or `Grouping: new("")` to clear it. Each grouped `Record` includes a `Group` with an `ID`, nullable `Key`, `Title` and optional `Description`.

## Grouping by a relationship attribute

Use dot notation for a direct `belongs_to` or `has_one` relationship. On a [query table](overview#displaying-data-from-relationships), call `Relationships()` on the table. On a resource table, allow the relationship on the resource and include its attribute if you declare attributes:

```go
import "github.com/filamentphp/filament-laravel-go"

type Customer struct {
	ID   int64
	Name string
}

type Order struct {
	ID         int64
	Number     string
	CustomerID int64
	Customer   *Customer `model:"belongs_to"`
}

func Orders() *filament.Resource[Order] {
	return filament.NewResource[Order]().
		Relationships(filament.NewRelationship[Customer]("customer")).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("number"),
			filament.NewAttribute("customer.name"),
		}).
		List(filament.NewRecordList().
			Groups([]string{"customer.name"}))
}
```

## Setting a grouping label

Use `Label()` to replace the label Filament generates from the group ID. To use a different attribute, pass its name to `Column()`:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewGroup("delivery").
	Column("status").
	Label("Delivery status")
```

<DynamicSetting language="go" methods="Label()" expressions="none" />

## Setting a group title

By default, Filament prefixes the title with the grouping label, such as **Status: sent**. Use `TitlePrefixedWithLabel(false)` to hide the prefix and `GetTitleFromRecordUsing()` to format the title:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/str"
)

filament.NewGroup("status").
	TitlePrefixedWithLabel(false).
	GetTitleFromRecordUsing(func(ctx context.Context, record filament.Record) (string, error) {
		status, _ := record.Attributes["status"].(string)
		return str.UpperFirst(status), nil
	})
```

The callbacks receive a `Record` with the attributes the caller may read on that record. Check for a missing grouping value if access varies by record. Return the same plain text for every record in a group.

## Adding a group description

Use `GetDescriptionFromRecordUsing()` to show text below the title. Return an empty string to omit the description:

```go
import (
	"context"
	"github.com/filamentphp/filament-laravel-go"
)

filament.NewGroup("status").
	GetDescriptionFromRecordUsing(func(ctx context.Context, record filament.Record, title string) (string, error) {
		if title == "sent" {
			return "On the way to the customer", nil
		}
		return "", nil
	})
```

## Grouping by date

Use `Date(true)` to group timestamps by calendar day. The key is `YYYY-MM-DD`. Undated records share a `nil` key:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewGroup("ordered_at").
	Date(true)
```

## Setting a group key

Filament identifies a group by the grouping ID and the value's string key, independently of its title. Use `GetKeyFromRecordUsing()` to change the key, for example to group `gb` and `GB` together.

## Customizing the group order

If you combine values into one key, use `OrderQueryUsing()` to keep matching records together before pagination:

```go
import (
	"context"
	"strings"
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

filament.NewGroup("country").
	GetKeyFromRecordUsing(func(ctx context.Context, record filament.Record) (string, error) {
		country, _ := record.Attributes["country"].(string)
		return strings.ToLower(country), nil
	}).
	GetTitleFromRecordUsing(func(ctx context.Context, record filament.Record) (string, error) {
		country, _ := record.Attributes["country"].(string)
		return strings.ToUpper(country), nil
	}).
	OrderQueryUsing(func(ctx context.Context, query *model.Builder[models.Order], direction db.Direction) *model.Builder[models.Order] {
		return query.OrderByRaw("lower(country) " + direction.String())
	})
```

Only change the ordering. Within each group, Filament applies the list sort and breaks ties with the record key. A group that spans pages has a heading on each page.

In a custom sort, use `query.OrderBy(...)` to append to the group order. Filament rejects sorts that remove the group order with `Reorder()`.

## Summarizing groups

A grouped table shows each group's [summaries](summaries#summarizing-groups-of-records) after its records. You may [show them in the group heading](summaries#showing-group-summaries-in-the-group-heading) or [show only group summaries](summaries#showing-only-group-summaries). A group with a custom key needs [`GroupQueryUsing()`](summaries#summarizing-groups-with-a-custom-key) for summaries.

## Allowing users to collapse groups

Use `Collapsible(true)` to let users hide a group's rows:

```go
import "github.com/filamentphp/filament-laravel-go"

filament.NewGroup("status").
	Collapsible(true)
```

## Collapsing groups by default

To start with collapsible groups closed, use `CollapsedGroupsByDefault(true)` on the table:

```go
import "github.com/filamentphp/filament-laravel-go/tables"

tables.NewTable().
	CollapsedGroupsByDefault(true)
```

## Showing the grouping controls in a dropdown

On narrow screens, users open a dropdown to choose the grouping and direction. Use `GroupingSettingsInDropdownOnDesktop(true)` to show the dropdown on wider screens too.

## Customizing the dropdown trigger

Use `GroupRecordsTriggerAction()` to customize the action that opens the dropdown:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
)

tables.NewTable().
	GroupingSettingsInDropdownOnDesktop(true).
	GroupRecordsTriggerAction(func(action *filament.Action) *filament.Action {
		return action.
			Button().
			Label("Group orders")
	})
```

## Hiding the grouping controls

Use `GroupingDirectionSettingHidden(true)` to hide the direction alone, or `GroupingSettingsHidden(true)` to hide both controls.

<DynamicSetting language="go" methods="CollapsedGroupsByDefault() GroupingSettingsInDropdownOnDesktop() GroupingDirectionSettingHidden() GroupingSettingsHidden()" expressions="none" />

## Grouping a standalone table

Pass a list to `List()` on a standalone table. Settings you specify on the table, such as `Paginated()`, override the list defaults in either order:

```go
import (
	"app/models"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

tables.NewTable().
	Query[models.Order](model.Query[models.Order]()).
	List(filament.NewRecordList().
		Groups([]string{"status"})).
	Columns(tables.NewTextColumn("number"))
```

If you [supply your own records](overview#supplying-your-own-records), use `options.Grouping` and `options.GroupingDirection` in the callback. Offer only groupings your source can order before pagination, and return the grouping value with each record.
