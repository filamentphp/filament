---
title: Export action
---

## Exporting records

Use `actions.NewExportAction()` to export model records to CSV or XLSX. Users choose the format, select columns and edit the headings before starting the export.

Set up [action receipts](overview#retrying-an-action-safely) and [database notifications](../notifications/database-notifications) on an authenticated panel. Configure an asynchronous queue and run `go run . queue:work`.

Configure [panel authentication](../panels/authentication) with `CanAccessPanel()`. The worker reloads the requesting user and checks panel access and any required email verification, but doesn't run HTTP middleware, including panel and tenant middleware.

The first response confirms that Filament accepted the request. When the file is ready, the user can download it from the notification bell.

You may add the action directly to a page without a table or resource. Set `Model()` to choose the records to export:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"

	"app/models"
)

func Reports(exporter exports.Exporter) *filament.Page {
	return filament.NewPage("reports").
		Content(filament.NewSchema(
			actions.NewExportAction().
				Model[models.Order]().
				Exporter(exporter),
		))
}
```

Without a table or resource, Filament starts with all records of that model. Use `AuthorizeUsing()` to restrict the action, `ModifyQueryUsing()` to limit the records, and [`ScopeModelToTenant()`](../panels/tenancy#scoping-models-to-the-current-tenant) for tenant-owned models.

## Defining export columns

Implement `exports.Exporter` and return the columns in the order they should appear in the file:

```go
import (
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/exports"

	"app/models"
)

type OrderExporter struct{}

var _ exports.Exporter = OrderExporter{}

func (OrderExporter) Columns() []*exports.ExportColumn {
	return []*exports.ExportColumn{
		exports.NewExportColumn("id").
			Label("Order"),
		exports.NewExportColumnFromAttribute(models.OrderStatus),
		exports.NewExportColumn("total").
			FormatStateUsing(func(_ *filament.Context, state any) (string, error) {
				return fmt.Sprintf("%.2f", float64(state.(int64))/100), nil
			}),
	}
}
```

`NewExportColumnFromAttribute()` inherits the [attribute](../resources/attributes)'s label, option or enum labels, `Readable()` setting and view rules. `NewExportColumn("status")` uses the stored value without looking up an attribute case.

<DynamicSetting language="go" methods="Label()" expressions="server" />

Filament omits inaccessible columns and rechecks panel, tenant, page, resource and record access in the worker. A value hidden for an individual record leaves an empty cell. Only calculate values from data the user may read.

## Adding the actions to a table

On a [query table](../tables/overview#displaying-records-from-a-query) or [resource table](../tables/overview#displaying-a-resource-table), Filament uses the table's model and exports all pages of its filtered query in the current sort order. Add `actions.NewExportBulkAction()` to offer **Export selected** when the user [selects records](../tables/actions):

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"

	"app/models"
)

func OrdersTable(exporter exports.Exporter) *tables.Table {
	return tables.NewTable().
		Query[models.Order](model.Query[models.Order]()).
		Columns(tables.NewTextColumn("id")).
		ToolbarActions(
			actions.NewExportAction().
				Exporter(exporter),
			actions.NewExportBulkAction().
				Exporter(exporter),
		)
}
```

### Reusing registered export actions

To reuse the actions across resource tables, register them on the resource with `Actions()` and place them in `ToolbarActions()` using `actions.Lookup()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/tables"

	"app/models"
)

func Orders(exporter exports.Exporter) (*filament.Resource[models.Order], *filament.Page, error) {
	orders := filament.NewResource[models.Order]().
		Actions(
			actions.NewExportAction().
				Exporter(exporter),
			actions.NewExportBulkAction().
				Exporter(exporter),
		).
		Table(tables.NewTable().
			Columns(
				tables.NewTextColumn("id").
					Sortable(true),
				tables.NewTextColumnFromAttribute(models.OrderStatus),
			))
	export, err := actions.Lookup(orders, "export")
	if err != nil {
		return nil, nil, err
	}
	selected, err := actions.Lookup(orders, "exportSelected")
	if err != nil {
		return nil, nil, err
	}
	table := orders.GetTable().
		ToolbarActions(export, selected)
	page := filament.NewPage("orders").
		Content(filament.NewSchema(table))

	return orders, page, nil
}
```

Call `Orders(OrderExporter{})` and register the returned resource and page on the same panel. Set `Exporter()` and any other options, such as [`Modal()`](modals), before registering each action on the resource.

## Exporting selected records

**Export** saves the applied filters and searches, ignoring the selection. The worker runs the query again, so the file may include new matches.

**Export selected** saves the selected keys across pages, excluding deselected records and new matches. Each action queues one job that reads the current record values.

## Choosing the default columns

Use `EnabledByDefault(false)` to leave a column unchecked. Use `Hidden(true)` or `Visible(false)` to remove it from the available columns:

```go
import "github.com/filamentphp/filament-laravel-go/actions/exports"

exports.NewExportColumn("notes").
	EnabledByDefault(false)
```

<DynamicSetting language="go" methods="EnabledByDefault() Hidden() Visible()" expressions="none" />

Use `EnableVisibleTableColumnsByDefault(true)` to preselect only visible table columns that are enabled by default. Use `ColumnMappingColumns()` to arrange the choices in two columns instead of one on large screens:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewExportAction().
	EnableVisibleTableColumnsByDefault(true).
	ColumnMappingColumns(2)
```

<DynamicSetting language="go" methods="EnableVisibleTableColumnsByDefault() ColumnMappingColumns()" expressions="none" />

### Disabling column selection

Use `ColumnMapping(false)` to skip the picker and export all available columns, even those with `EnabledByDefault(false)`. If you also use `EnableVisibleTableColumnsByDefault(true)`, Filament exports only the columns it would preselect:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewExportAction().
	ColumnMapping(false)
```

<DynamicSetting language="go" methods="ColumnMapping()" expressions="none" />

## Calculating and formatting values

Use `State()` to calculate a value and `FormatStateUsing()` to change its presentation. Use `Default()` for blank values:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/exports"

	"app/models"
)

exports.NewExportColumn("destination").
	State(func(ctx *filament.Context) (any, error) {
		order, err := ctx.Subject[models.Order]()
		if err != nil {
			return nil, err
		}

		return strings.Join([]string{order.City, order.Country}, ", "), nil
	})
```

`State()` and `Default()` accept callbacks returning `(any, error)` or expressions of type `filament.Expression[any]`.

<DynamicSetting language="go" methods="State() Default()" expressions="server" />

Filament writes booleans as `1` or `0`, except in [JSON lists](#exporting-lists).

### Limiting text and adding a prefix or suffix

Use `Limit()` to shorten text by character count or `Words()` to limit the number of words. Filament applies limits after formatting, then adds `Prefix()` and `Suffix()` to nonblank values:

```go
import "github.com/filamentphp/filament-laravel-go/actions/exports"

exports.NewExportColumn("notes").
	Limit(100)

exports.NewExportColumn("instructions").
	Words(10)

exports.NewExportColumn("domain").
	Prefix("https://").
	Suffix("/orders")
```

<DynamicSetting language="go" methods="Limit() Words() Prefix() Suffix()" expressions="none" />

## Exporting lists

Filament formats each item separately and joins them with a comma and a space. Use `Separator()` to split a string into items, `DistinctList(true)` to remove duplicates or `ListAsJSON(true)` to write a JSON array in one cell:

```go
import "github.com/filamentphp/filament-laravel-go/actions/exports"

exports.NewExportColumn("tags").
	Separator("|").
	DistinctList(true).
	ListAsJSON(true)
```

<DynamicSetting language="go" methods="Separator() DistinctList()" expressions="none" />

## Exporting related data

Allow the [relationships](../tables/overview#displaying-data-from-relationships) on the query table or resource with `Relationships()`, for example `Relationships(filament.NewRelationship[models.OrderProduct]("order_products"))`. Scope each relationship to records the user may read, since Filament doesn't apply another resource's view policy.

Use dot notation for a single value such as `exports.NewExportColumn("customer.name")`, or for a [list](#exporting-lists) such as `exports.NewExportColumn("order_products.quantity")`.

### Aggregating relationships

Use `Counts()` to count order lines or `Exists()` to check for any lines. To summarize their quantities, pass the relationship and field to `Sum()`, `Avg()`, `Min()` or `Max()`:

```go
import "github.com/filamentphp/filament-laravel-go/actions/exports"

exports.NewExportColumn("lines_count").
	Counts("order_products")

exports.NewExportColumn("has_lines").
	Exists("order_products")

exports.NewExportColumn("total_quantity").
	Sum("order_products", "quantity")

exports.NewExportColumn("average_quantity").
	Avg("order_products", "quantity")

exports.NewExportColumn("smallest_quantity").
	Min("order_products", "quantity")

exports.NewExportColumn("largest_quantity").
	Max("order_products", "quantity")
```

If the resource declares readable attributes, include the related paths and aggregate names you want to export. If the table uses an aggregate, define it on the export column too, or Filament omits the column rather than reading a stored field with the same name.

If you also declare the source path, such as `order_products.quantity`, the same [access restrictions](../tables/overview#aggregating-relationships) apply as in the table.

<DynamicSetting language="go" methods="Counts() Exists() Sum() Avg() Min() Max()" expressions="none" />

To [restrict an aggregate](../tables/overview#counting-relationships), pass a query callback as the last argument to `CountsWhere()`, `ExistsWhere()`, `SumWhere()`, `AvgWhere()`, `MinWhere()` or `MaxWhere()`. Use the same model type as in `NewRelationship()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"go.laravel.com/model"

	"app/models"
)

exports.NewExportColumn("bulk_quantity").
	SumWhere("order_products", "quantity", func(ctx *filament.Context, query *model.Builder[models.OrderProduct]) *model.Builder[models.OrderProduct] {
		return query.Where("quantity", ">", 1)
	})
```

## Choosing the file formats

By default, users choose between CSV and XLSX, with CSV preselected. Pass `Formats()` the allowed formats in a slice, with the default first:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
)

actions.NewExportAction().
	Formats([]exports.ExportFormat{exports.XLSX, exports.CSV})
```

<DynamicSetting language="go" methods="Formats()" expressions="none" />

## Configuring the file

Filament uses the default filesystem disk, falling back to `local` if the default is `public`. Use `FileDisk()` to choose a private disk accessible to both the worker and the web application.

The default file name is the model's table name with underscores replaced by hyphens. Pass `FileName()` a relative name without the extension and `CSVDelimiter()` a single-byte string instead of the default comma:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewExportAction().
	FileDisk("reports").
	FileName("order-report").
	CSVDelimiter(";")
```

<DynamicSetting language="go" methods="FileDisk() FileName() CSVDelimiter()" expressions="none" />

Only the user who requested the file may download it through Filament. Keep the disk private and set a retention policy for completed files.

## Preserving exact values in CSV files

Filament prefixes formula-like CSV headings and values with an apostrophe. For machine imports, you may disable this protection for a column's values:

```go
import "github.com/filamentphp/filament-laravel-go/actions/exports"

exports.NewExportColumn("phone").
	PreventFormulaInjection(false)
```

Never open unprotected, untrusted CSV values in a spreadsheet. Headings stay protected, and XLSX always stores literal text.

In a callback, use `ctx.Subject[models.Order]()` to access the current record. Pass `true` to restore protection.

<DynamicSetting language="go" methods="PreventFormulaInjection()" expressions="none" />

## Limiting the number of rows

Use `MaxRows()` to reject an export if its query matches too many records, before Filament excludes individual records the user cannot view. Use `ChunkSize()` to change how many records Filament reads at a time, from the default of 100:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewExportAction().
	MaxRows(5000).
	ChunkSize(250)
```

<DynamicSetting language="go" methods="MaxRows() ChunkSize()" expressions="none" />

## Restricting the query

Use `ModifyQueryUsing()` to narrow the records further and return the modified query. The worker restores the original page's query string for `ctx.Request().URL.Query()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/model"

	"app/models"
)

actions.NewExportAction().
	ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[models.Order]) *model.Builder[models.Order] {
		return query.WhereEq("status", "paid")
	})
```

## Setting defaults on the exporter

Implement `Formats()` to offer only CSV by default for every action using this exporter. Filament calls the exporter's `ModifyQuery()` before the action's `ModifyQueryUsing()` callback:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"go.laravel.com/model"

	"app/models"
)

type PaidOrderExporter struct{}

var _ exports.Exporter = PaidOrderExporter{}

func (PaidOrderExporter) Columns() []*exports.ExportColumn {
	return []*exports.ExportColumn{exports.NewExportColumn("id"), exports.NewExportColumn("total")}
}

func (PaidOrderExporter) Formats() []exports.ExportFormat {
	return []exports.ExportFormat{exports.CSV}
}

func (PaidOrderExporter) ModifyQuery(_ *filament.Context, query *model.Builder[models.Order]) *model.Builder[models.Order] {
	return query.WhereEq("status", "paid")
}
```

You may also implement `FileDiskName() string`, `FileName() string` and `CSVDelimiter() string`. File settings and formats on an action take precedence over the exporter's defaults.

Filament checks optional method signatures when registering the action. Use the resource's model type in `ModifyQuery()` and pass a pointer to `Exporter()` if your methods have pointer receivers.

## Passing options to the exporter

Return extra fields from `OptionsFormComponents() []filament.Component` on the exporter. Use `Options()` on the action for JSON-serializable values that take precedence over submitted options.

Read the options with `ctx.ExportOptions()` in `ModifyQueryUsing()` or a column formatter. Both the request and the worker return numbers as `json.Number`, including integers passed to `Options()`:

```go
import (
	"encoding/json"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
)

actions.NewExportAction().
	Options(map[string]any{"length": 100})

exports.NewExportColumn("notes").
	Limit(func(ctx *filament.Context) (int, error) {
		option, ok := ctx.ExportOptions()["length"].(json.Number)
		if !ok {
			return 50, nil
		}
		length, err := option.Int64()

		return int(length), err
	})
```

<DynamicSetting language="go" methods="Options()" expressions="none" />

## Customizing the completion notification

Implement `CompletedNotificationTitle() string` or `CompletedNotificationBody(rows int) string` on your exporter to change the notification text. Filament passes the number of exported records to the body method and appends the download link.
