---
title: Import action
---

## Importing records

Use `actions.NewImportAction()` to let users upload a UTF-8 CSV file, match its headings to fields and import the rows in the background. Users can download an example CSV from the dialog.

Set up [action receipts](overview#retrying-an-action-safely) and [database notifications](../notifications/database-notifications) on an [authenticated panel](../panels/authentication) with `CanAccessPanel()`. Configure an asynchronous queue and run `go run . queue:work` with access to the same database and storage as the application.

Filament stores imports and failed rows on the default filesystem disk, falling back to `local` if the default is `public`. Keep this disk private.

The picker stores temporary uploads on the private `local` disk. Schedule [temporary file cleanup](../forms/upload-policies#cleaning-up-files) and set a retention policy for failed-row downloads.

## Creating an importer

Implement `imports.Importer` for your model and return one `ImportColumn` for each field users may import. By default, each row creates a record:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"

	"app/models"
)

type OrderImporter struct{}

var _ imports.Importer[models.Order] = OrderImporter{}

func (OrderImporter) Model() models.Order { return models.Order{} }

func (OrderImporter) Columns() []*imports.ImportColumn {
	return []*imports.ImportColumn{
		imports.NewImportColumn("reference").
			RequiredMapping(true).
			Guesses([]string{"Order number"}).
			Rules([]validation.Rule{rule.Required, rule.Max(255)}).
			Example("A-100"),
		imports.NewImportColumnFromAttribute(models.OrderStatus).
			RequiredMappingForNewRecordsOnly(true).
			Example("pending"),
	}
}
```

## Adding the action to a page

Pass your importer to `Importer()`. You don't need a resource or table:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/imports"

	"app/models"
)

func Orders(importer imports.Importer[models.Order]) *filament.Page {
	return filament.NewPage("orders").
		Content(filament.NewSchema(
			actions.NewImportAction().
				Importer(importer),
		))
}
```

Register `Orders(OrderImporter{})` on your panel. On a [resource](../resources/overview) page or table for the importer's model, the action inherits the resource's query and authorization rules.

To apply those rules on another page, register the action in `Actions()` and use `actions.Lookup()` to place it on the page:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/imports"

	"app/models"
)

func Orders(importer imports.Importer[models.Order]) (*filament.Resource[models.Order], *filament.Page, error) {
	orders := filament.NewResource[models.Order]().
		Actions(
			actions.NewImportAction().
				Importer(importer),
		)
	importOrders, err := actions.Lookup(orders, "import")
	if err != nil {
		return nil, nil, err
	}
	page := filament.NewPage("orders").
		Content(filament.NewSchema(importOrders))

	return orders, page, nil
}
```

Register the returned resource and page on the same panel. You can also pass `importOrders` to a table's `HeaderActions()`.

### Naming multiple import actions

The default action key is `import`. If you add multiple imports to the same page or resource, give each a unique key with `Key("importOrders")` and use that key in `actions.Lookup()`.

## Matching CSV headings

Filament matches headings by name, label and any additional `Guesses()`, ignoring case, spaces, hyphens and underscores. Users can change the matches before importing.

```go
import "github.com/filamentphp/filament-laravel-go/actions/imports"

imports.NewImportColumn("reference").
	Label("Reference").
	HelperText("Choose the external order number.").
	Guesses([]string{"Order number", "Order ID"}).
	RequiredMapping(true)
```

`RequiredMapping(true)` requires the user to select a heading. Use `rule.Required` to require a value in each row. Filament skips validation and filling for unmapped columns.

Use `RequiredMappingForNewRecordsOnly(true)` if users may update existing records without this column. A new record without the mapping fails individually.

<DynamicSetting language="go" methods="Label()" expressions="server" />

<DynamicSetting language="go" methods="HelperText() Guesses() RequiredMapping() RequiredMappingForNewRecordsOnly()" expressions="none" />

### Providing example CSV data

Use `ExampleHeader()` to replace the column name in the example file. Use `Example()` for one row or `Examples()` for several:

```go
import "github.com/filamentphp/filament-laravel-go/actions/imports"

imports.NewImportColumn("reference").
	ExampleHeader("Order number").
	Guesses([]string{"Order number"}).
	Examples([]string{"A-100", "B-101"})
```

<DynamicSetting language="go" methods="ExampleHeader() Example() Examples()" expressions="none" />

## Building a column from an attribute

Use `NewImportColumnFromAttribute()` to inherit an [attribute](../resources/attributes)'s label, type, rules and update authorization. Explicit casts take precedence and column rules apply in addition to attribute rules:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions/imports"

	"app/models"
)

imports.NewImportColumnFromAttribute(models.OrderStatus).
	RequiredMapping(true)
```

`NewImportColumn("status")` doesn't look up an attribute case. A registered resource's update restrictions still apply.

## Casting and validating values

Filament trims each cell and converts blank values to `nil`. Use `Boolean(true)`, `Integer(true)` or `Numeric(true)` to cast values before resolving the record:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

imports.NewImportColumn("price").
	Numeric(true).
	NumericDecimalPlaces(2).
	Rules([]validation.Rule{rule.Required, rule.Numeric, rule.Min(0.01)}).
	ValidationAttribute("unit price")
```

`Integer(true)` rounds to the nearest integer without converting large identifiers to floats. Use `Numeric(true)` for scientific notation.

Both casts accept amounts like `$1,234.50`. A malformed number like `12-34` fails the row before `ResolveRecord()` runs.

Use `IgnoreBlankState(true)` to keep an existing value when a cell is blank. The blank value still goes through validation.

<DynamicSetting language="go" methods="Boolean() Integer() Numeric() NumericDecimalPlaces() IgnoreBlankState() Rules() ValidationAttribute()" expressions="none" />

Use `CastStateUsing()` to change a value after the built-in cast:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/imports"
)

imports.NewImportColumn("stock").
	Integer(true).
	CastStateUsing(func(ctx *filament.Context, state any) (any, error) {
		if state == nil {
			return int64(0), nil
		}

		return state, nil
	})
```

### Validating an enum

`Enum()` accepts the option keys, not their labels. Fixed options also provide example values unless you set `Example()` or `Examples()`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"github.com/filamentphp/filament-laravel-go/forms"
)

imports.NewImportColumn("status").
	Enum([]forms.SelectOption{
		forms.NewSelectOption("pending", "Pending"),
		forms.NewSelectOption("paid", "Paid"),
	})
```

<DynamicSetting language="go" methods="Enum()" expressions="none" />

### Handling multiple values in a cell

`Multiple()` splits a cell on the given separator. Filament casts each item and removes blank items before applying `NestedRecursiveRules()` to each value:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

imports.NewImportColumn("tags").
	Multiple("|").
	NestedRecursiveRules([]validation.Rule{rule.Max(30)})
```

<DynamicSetting language="go" methods="Multiple() NestedRecursiveRules()" expressions="none" />

## Importing relationships

`Relationship()` matches a `belongs_to` record by its owner key. Use `RelationshipResolveUsing()` to match another column, any column in a `[]string`, or records returned by a `func(*filament.Context, any) (any, error)`:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions/imports"

	"app/models"
)

imports.NewImportColumn("sponsor").
	Relationship[models.Project, models.Organization]("sponsor").
	RelationshipResolveUsing("slug").
	IgnoreBlankState(true)
```

A blank cell clears a nullable foreign key unless you ignore blank values. For `belongs_to_many`, use `Multiple("|")` to append missing links without detaching existing records or replacing pivot data. Each match must be in scope.

## Updating existing records

Implement `ResolveRecord()` to return `imports.Update(record)`, `imports.Create[T]()` or `imports.Skip[T]()`. It runs after casting but before validation. Skipped rows aren't validated.

Use the supplied query to keep the current tenant and resource scopes. Check for a blank identifier before querying so it can't match another record with a blank identifier.

Add this method to the [order importer](#creating-an-importer) to skip existing orders unless the `updateExisting` [option](#passing-options-to-the-importer) is enabled:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/imports"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"app/models"
)

type OrderImporter struct{}

func (OrderImporter) ResolveRecord(ctx *filament.Context, query *model.Builder[models.Order]) (imports.Resolution[models.Order], error) {
	reference := ctx.ImportData()["reference"]
	if reference == nil {
		return imports.Skip[models.Order](), nil
	}

	order, err := query.WhereEq("reference", reference).First(ctx)
	if db.IsNotFound(err) {
		return imports.Create[models.Order](), nil
	}
	if err == nil && ctx.ImportOptions()["updateExisting"] != true {
		return imports.Skip[models.Order](), nil
	}

	return imports.Update(order), err
}
```

`ctx.ImportData()` contains the mapped, cast values keyed by importer column name. `ctx.OriginalImportData()` contains the raw cells keyed by CSV heading, including unmapped columns.

Filament reloads the selected record by key, so make changes in a fill or save hook instead of editing the returned record.

## Passing options to the importer

Return extra fields from `OptionsFormComponents()` on the importer. For example, include a checkbox to let users choose whether to update existing orders:

```go
import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

type OrderImporter struct{}

func (OrderImporter) OptionsFormComponents() []filament.Component {
	return []filament.Component{
		forms.NewCheckbox("updateExisting").
			Label("Update existing orders"),
	}
}
```

Read submitted values from `ctx.ImportOptions()`. Use `Options(map[string]any{"updateExisting": false})` on the action to set fixed values that take precedence over submitted options.

<DynamicSetting language="go" methods="Options()" expressions="none" />

## Customizing how a column fills a record

Use `FillRecordUsing()` to change the model before saving. Use `SaveRelationshipsUsing()` with the same signature to write links after saving:

```go
import (
	"strings"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions/imports"

	"app/models"
)

imports.NewImportColumn("reference").
	FillRecordUsing(func(ctx *filament.Context, state any) error {
		order, err := ctx.Subject[models.Order]()
		if err != nil {
			return err
		}
		if reference, ok := state.(string); ok {
			order.Reference = strings.ToUpper(reference)
		}

		return nil
	})
```

## Validating the file and limiting rows

Upload a UTF-8 `.csv` or `.txt` file with or without a byte order mark (BOM). Headings must be nonblank and unique, and each data row must have the same number of cells as the header.

The default upload limit is 12 MiB, with no row limit. Use `FileRules()` to add upload rules and `MaxRows()` to limit the number of data rows before dispatch. One queued job reads the file in chunks of 100 rows by default:

```go
import (
	"github.com/filamentphp/filament-laravel-go/actions"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

actions.NewImportAction().
	FileRules([]validation.Rule{rule.Max(2048)}).
	MaxRows(5000).
	ChunkSize(250)
```

<DynamicSetting language="go" methods="FileRules() MaxRows() ChunkSize()" expressions="none" />

### Choosing the delimiter and header row

Filament detects commas, semicolons, pipes and tabs. Use `CSVDelimiter()` to specify a single-byte separator and `HeaderOffset()` to skip records before the headings. The first record has offset `0`:

```go
import "github.com/filamentphp/filament-laravel-go/actions"

actions.NewImportAction().
	CSVDelimiter(";").
	HeaderOffset(2)
```

Filament adds the same number of records before the headings in the example CSV and the failed-rows CSV.

<DynamicSetting language="go" methods="CSVDelimiter() HeaderOffset()" expressions="none" />

## Running lifecycle hooks

Implement any of these methods on the importer with the signature `BeforeValidate(ctx *filament.Context) error`. Filament runs them in this order:

1. `BeforeValidate()`, `AfterValidate()`
2. `BeforeFill()`, `AfterFill()`
3. `BeforeSave()`, then `BeforeCreate()` or `BeforeUpdate()`
4. `AfterSave()`, then `AfterCreate()` or `AfterUpdate()`

Use `FillRecord()` or `SaveRecord()` with the same signature to replace the default operation. Keep the default `SaveRecord()` when creating records whose tenant relationship is attached after insertion.

`ValidationRules(*filament.Context) (map[string][]validation.Rule, error)` adds rules by column name. `ValidationMessages()` and `ValidationAttributes()` return `map[string]string` keyed by `column.rule` and `column` respectively.

## Reporting failures

The first response confirms acceptance. The database notification shows how many rows were imported, failed and skipped. Only the requester can download failed rows and their errors. Filament protects spreadsheet formulas in downloaded CSVs.

Return `imports.RowImportFailed("The order has already shipped.")` to give users a reason for rejecting a row. An error rolls back that row, including its relationship changes. Skipped rows count separately.

### Marking column data as sensitive

The failed-rows CSV includes unmapped columns. Use `Sensitive(true)` to exclude the mapped heading and any headings matching the column's name, label or guesses. Keep confidential values out of custom error messages and logs:

```go
import "github.com/filamentphp/filament-laravel-go/actions/imports"

imports.NewImportColumn("access_code").
	Sensitive(true)
```

<DynamicSetting language="go" methods="Sensitive()" expressions="none" />

## Customizing the completion notification

Implement `CompletedNotificationTitle() string` or `CompletedNotificationBody(rows, failed, skipped int) string` to replace the text. `ModifyCompletedNotification()` runs after Filament adds the download link:

```go
import "github.com/filamentphp/filament-laravel-go"

type OrderImporter struct{}

func (OrderImporter) ModifyCompletedNotification(notification *filament.Notification, rows, failed, skipped int) {
	if failed > 0 {
		notification.Title("Review the rejected orders")
	}
}
```

## Authorizing imports

Set `AuthorizeUsing()` on the action to restrict who may import. The worker reloads the user and rechecks panel, tenant, page and action access without running your HTTP middleware.

Implement `AuthorizeCreate(*filament.Context) error`, `AuthorizeView(*filament.Context, *models.Order) error` and `AuthorizeEdit(*filament.Context, *models.Order) error` on the importer to restrict individual operations. A registered action also checks the resource's scope, record permissions and attribute update permissions.

On a [tenant panel](../panels/tenancy#scoping-models-to-the-current-tenant), use `ScopeModelToTenant[models.Order]()` for each tenant-owned model that a resource doesn't already scope. Include models used in relationship lookups. Unscoped models are shared across tenants.
