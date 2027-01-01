---
title: Testing tables
---

## Testing which records a table shows

Open the [page](overview) as the user you're testing. Pass models, `filament.Record` values or record keys to `AssertCanSeeTableRecords()` and `AssertCanNotSeeTableRecords()` to check the current page.

You can pass the records individually or as a slice. For example, if projects 11 and 13 belong to North and project 12 belongs to South:

```go
import (
	"testing"

	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/laraveltest"

	"app/models"
)

func checkProjects(t *testing.T, client *laraveltest.Client, member models.User) {
	filamenttest.Page(t, client.ActingAs(&member), "/workspace/north/projects").
		AssertOK().
		AssertCanSeeTableRecords([]int{11, 13}).
		AssertCanNotSeeTableRecords(12).
		AssertCountTableRecords(2)
}
```

`AssertCountTableRecords()` checks the total across all pages. You can only use it if the table returns a total.

## Changing pages

Use `GoToTablePage()` to open a numbered page. With simple or cursor pagination, use `NextTablePage()` and `PreviousTablePage()` instead:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkProjectPages(page *filamenttest.TestPage) {
	page.GoToTablePage(2).
		AssertCanSeeTableRecords(21).
		PreviousTablePage().
		AssertCanNotSeeTableRecords(21).
		NextTablePage().
		AssertCanSeeTableRecords(21)
}
```

## Testing columns

Use `AssertTableColumnStateSet()` and `AssertTableColumnStateNotSet()` to check the value the table displays after formatting. For a list, pass a slice of the displayed values in order. A [color column](../tables/color-column) keeps `nil` in place of each blank swatch, so pass an `[]any`.

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkProjectColumns(page *filamenttest.TestPage) {
	page.AssertTableColumnExists("name", func(props map[string]any) bool { return props["sortable"] == true }).
		AssertTableColumnVisible("status").
		AssertTableColumnStateSet("status", "Open", 11).
		AssertTableColumnStateNotSet("status", "Closed", 11).
		AssertTableColumnStateSet("tags", []string{"Design", "Review"}, 11).
		AssertTableColumnDoesNotExist("budget")
}
```

The table omits columns the user can't read. Use `AssertTableColumnDoesNotExist()` to check that a column is absent.

## Selecting a table

If the page has several tables, select one by its component key before using the table helpers:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkDashboard(page *filamenttest.TestPage) {
	page.Table("open").
		AssertCanSeeTableRecords(11).
		Table("closed").
		AssertCanNotSeeTableRecords(11)
}
```

## Testing sorting

Use `AssertCanSeeTableRecordsInOrder()` to check the relative order of records. This example assumes the two projects are named `Launch` and `Review`, respectively:

```go
import (
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"go.laravel.com/db"
)

func checkProjectOrder(page *filamenttest.TestPage) {
	page.SortTable("name").
		AssertCanSeeTableRecordsInOrder(11, 13).
		SortTable("name", db.Desc).
		AssertCanSeeTableRecordsInOrder(13, 11)
}
```

Pass a sortable column or a [named sort](../resources/overview#defining-a-named-sort) to `SortTable()`. Calling `SortTable("name")` repeatedly cycles through ascending, descending and the default order. Use `ResetTableSort()` to return to the default order directly.

## Testing searches

Use `SearchTable()` to search the table and `SearchTableColumns()` to search [individual columns](../tables/overview#searching-records). Here, the table search includes `name`, `status` has its own search field, and only the `Launch` project is open:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkProjectSearch(page *filamenttest.TestPage) {
	page.SearchTable("Launch").
		SearchTableColumns(map[string]string{"status": "open"}).
		AssertCanSeeTableRecords(11).
		SearchTableColumns(map[string]string{"status": "closed"}).
		AssertCountTableRecords(0).
		SearchTable("").
		AssertCanSeeTableRecords(13)
}
```

Use `SearchTable("")` to clear the table search. Each call to `SearchTableColumns()` replaces the column searches, so pass `nil` to clear them all.

## Testing filters

Pass the filter's name and value to `FilterTable()`. For a checkbox or toggle, you can omit the value to turn it on. For a filter with a form, pass a map of field values.

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkProjectStatus(page *filamenttest.TestPage) {
	page.AssertTableFilterExists("status").
		AssertTableFilterVisible("status").
		FilterTable("status", "open").
		AssertCanSeeTableRecords(11).
		AssertCanNotSeeTableRecords(13).
		RemoveTableFilter("status").
		AssertCanSeeTableRecords(11, 13)
}
```

Use `AssertTableFilterHidden()` to check a hidden filter. You can pass a callback to `AssertTableFilterExists()` to check the rendered properties:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func checkProjectFilters(page *filamenttest.TestPage) {
	page.AssertTableFilterExists("active", func(props map[string]any) bool { return props["label"] == "Active" }).
		FilterTable("active").
		FilterTable("cost", map[string]any{"from": 100, "until": 500}).
		RemoveTableFilter("cost", "from")
}
```

Use `RemoveTableFilters()` to clear both searches and all removable filters. Use `ResetTableFilters()` to restore the default filters without changing either search.

## Testing record actions

Pass a model, a `filament.Record` or its key to `Table()` on a [test action](testing-actions). The record must be on the current page:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func editProject(page *filamenttest.TestPage) {
	edit := filamenttest.NewTestAction("edit").
		Table(11)

	page.CallAction(edit, map[string]any{"name": "Launch"}).
		AssertActionOutcome("success").
		AssertTableColumnStateSet("name", "Launch", 11)
}
```

## Testing header and toolbar actions

Call `Table()` without a record to target a [header or toolbar action](../tables/actions#adding-actions-to-the-header), including actions in a [custom header or footer](../tables/overview#replacing-the-header-and-footer):

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func createProject(page *filamenttest.TestPage) {
	create := filamenttest.NewTestAction("create").
		Table()

	page.CallAction(create, map[string]any{"name": "Launch"}).
		AssertActionOutcome("success")
}
```

## Testing bulk actions

Use `SelectTableRecords()` to select records on the current page, then [call the action](testing-actions) with `Table().Bulk()`:

```go
import "github.com/filamentphp/filament-laravel-go/filamenttest"

func archiveProjects(page *filamenttest.TestPage) {
	archive := filamenttest.NewTestAction("archive").
		Table().
		Bulk()

	page.SelectTableRecords(11, 13).
		CallAction(archive).
		AssertActionOutcome("success")
}
```

If the table allows selection across pages, you can change pages and call `SelectTableRecords()` again to add records. Pass no arguments or an empty slice to clear the selection.
