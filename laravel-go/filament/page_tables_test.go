package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"maps"
	"os"
	"slices"
	"strings"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

var pageTablesMigration = db.Migration{Name: "2026_12_31_000001_create_page_table_orders", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "orders", func(table *schema.Blueprint) {
		table.ID()
		table.String("number")
		table.String("status")
		table.Integer("total")
		table.Boolean("hidden")
	})
}}

type pageOrder struct {
	ID     int64
	Number string
	Status string
	Total  int
	Hidden bool
}

func (pageOrder) TableName() string { return "orders" }

// pageTableCases is the shared page table fixture.
type pageTableCases struct {
	Orders    []db.Values
	Table     string
	Stats     []string
	Unrelated string
	Initial   struct {
		Values    []string
		PageState []string
	}
	Cases []struct {
		Name       string
		Table      any
		Values     []string
		Status     int
		ErrorField string
	}
}

func loadPageTableCases(t *testing.T) pageTableCases {
	t.Helper()

	var fixture pageTableCases
	data, err := os.ReadFile("../../conformance/page-tables.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}

	return fixture
}

// pageTableOrders lists the orders that aren't hidden, one per page, filtered by a choice of status and searched by number.
func pageTableOrders() *filament.Resource[pageOrder] {
	return filament.NewResource[pageOrder]().Slug("orders").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("number"), filament.NewAttribute("status"), filament.NewAttribute("total")}).
		List(filament.NewRecordList().
			ModifyQueryUsing(func(_ context.Context, query *model.Builder[pageOrder]) *model.Builder[pageOrder] {
				return query.WhereEq("hidden", false)
			}).
			Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options([][2]string{{"shipped", "Shipped"}, {"new", "New"}})}).
			Paginated(1)).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("number").Searchable(true).SearchableIsIndividual(true),
			tables.NewTextColumn("status"),
			tables.NewTextColumn("total").Sortable(true),
		))
}

func countPageTableOrders(table string) func(ctx *filament.Context) (int, error) {
	return func(ctx *filament.Context) (int, error) {
		query, err := ctx.PageTableQuery[pageOrder]()
		if table != "" {
			query, err = ctx.PageTableQueryFor[pageOrder](table)
		}
		if err != nil {
			return 0, err
		}

		return query.Count(ctx)
	}
}

// newPageTableClient serves the orders list page, and the page that overview
// returns, unless it's nil.
func newPageTableClient(t *testing.T, fixture pageTableCases, overview func(orders *filament.Resource[pageOrder]) *filament.Page) *laraveltest.Client {
	t.Helper()

	orders := pageTableOrders()
	index := filament.NewListRecords("/").Tabs(
		filament.NewListTab("all"),
		filament.NewListTab("large").ModifyQueryUsing(func(_ context.Context, query *model.Builder[pageOrder]) *model.Builder[pageOrder] {
			return query.WhereGe("total", 100)
		}),
	)
	index.Content(filament.NewSchema(
		schemas.NewStat("Orders", countPageTableOrders("")),
		schemas.NewStat("Revenue", func(ctx *filament.Context) (int, error) {
			query, err := ctx.PageTableQuery[pageOrder]()
			if err != nil {
				return 0, err
			}

			return query.Sum[int](ctx, "total")
		}),
		schemas.NewStat("Everyone", func(ctx *filament.Context) (int, error) {
			query, err := ctx.NewQuery[pageOrder]()
			if err != nil {
				return 0, err
			}

			return query.Count(ctx)
		}),
		index.GetTable(orders),
	))
	orders.Pages(map[string]*filament.Page{"index": index})
	panel := filament.NewPanel("admin").Resources(orders)
	if overview != nil {
		panel.Pages(overview(orders))
	}
	client := newClient(t, panel)
	if err := db.Table("orders").Insert(client.Context(), fixture.Orders...); err != nil {
		t.Fatal(err)
	}

	return client
}

func TestPageTableStatsShowTheTableQueryOnTheFirstRender(t *testing.T) {
	fixture := loadPageTableCases(t)
	client := newPageTableClient(t, fixture, nil)

	schema := client.Get("/admin/orders").AssertOK().Prop[[]map[string]any]("page.schema")
	var values []string
	for _, node := range schema[:3] {
		values = append(values, node["props"].(map[string]any)["value"].(string))
	}
	assertJSONEqual(t, values, fixture.Initial.Values)
	assertJSONEqual(t, schema[0]["pageState"], fixture.Initial.PageState)
	assertJSONEqual(t, schema[1]["pageState"], fixture.Initial.PageState)
	if _, marked := schema[2]["pageState"]; marked {
		t.Fatalf("got pageState on a stat that reads no page table: %v", schema[2])
	}
}

func TestPageTableStatsRefreshWithTheStateTheTableSends(t *testing.T) {
	fixture := loadPageTableCases(t)
	client := newPageTableClient(t, fixture, nil)

	for _, test := range fixture.Cases {
		t.Run(test.Name, func(t *testing.T) {
			stats := make([]any, len(fixture.Stats))
			for index, key := range fixture.Stats {
				stats[index] = key
			}
			body := call(fixture.Stats[0], "filament:refresh", map[string]any{"components": stats}, nil)
			body["pageTables"] = map[string]any{fixture.Table: test.Table}
			results := client.PostJSON("/admin/orders", body).AssertOK().JSON[map[string]any]()["result"].([]any)

			var got []any
			for _, result := range results {
				result := result.(map[string]any)
				if test.Status != 0 {
					got = append(got, result["status"])
				} else {
					got = append(got, result["result"].(map[string]any)["props"].(map[string]any)["value"])
				}
			}
			if test.Status == 0 {
				assertJSONEqual(t, got, test.Values)

				return
			}
			assertJSONEqual(t, got, []int{test.Status, test.Status})
			if test.ErrorField != "" {
				// Batched results carry no error fields, so refresh one stat on its own.
				single := call(fixture.Stats[0], "filament:refresh", nil, nil)
				single["pageTables"] = map[string]any{fixture.Table: test.Table}
				failures, _ := client.PostJSON("/admin/orders", single).AssertUnprocessable().JSON[map[string]any]()["errors"].(map[string]any)
				assertJSONEqual(t, slices.Sorted(maps.Keys(failures)), []string{test.ErrorField})
			}
		})
	}
}

func TestPageTableRefreshRefusesAComponentThatNeitherReadsPageStateNorPolls(t *testing.T) {
	fixture := loadPageTableCases(t)
	client := newPageTableClient(t, fixture, nil)

	body := call(fixture.Unrelated, "filament:refresh", nil, nil)
	body["pageTables"] = map[string]any{fixture.Table: map[string]any{}}
	client.PostJSON("/admin/orders", body).AssertNotFound()
}

// severalTables returns a page with two tables of orders and a stat that counts table's.
func severalTables(table string) func(orders *filament.Resource[pageOrder]) *filament.Page {
	return func(orders *filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			schemas.NewStat("Orders", countPageTableOrders(table)),
			orders.GetTable().Key("first"),
			orders.GetTable().Key("second"),
		))
	}
}

func TestPageTableQueryRequiresTheKeyOfTheTableToReadWhenThePageHasSeveral(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), severalTables(""))

	client.Get("/admin/overview").AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "filament: the page has several tables; pass the key of the table to read")
	})
}

func TestPageTableQueryForReadsANamedTableWhenThePageHasSeveral(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), severalTables("second"))

	body := call("orders::stat", "filament:refresh", nil, nil)
	body["pageTables"] = map[string]any{"first": map[string]any{"search": "A-"}, "second": map[string]any{"filters": map[string]any{"status": "new"}}}
	client.PostJSON("/admin/overview", body).AssertOK().
		AssertJSONPath("result.props.value", "1").
		AssertJSONPath("result.pageState", []any{"pageTables.second"})
}

func TestPageTableQueryReadsTheFiltersTheTableRestoresFromTheSessionOnTheFirstRender(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), func(orders *filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			schemas.NewStat("Orders", countPageTableOrders("")),
			orders.GetTable().PersistFiltersInSession(true),
		))
	})

	client.PostJSON("/admin/overview", call("orders", "getRecords", map[string]any{"filters": map[string]any{"status": "new"}, "page": 1, "perPage": 1}, nil)).AssertOK()
	client.Get("/admin/overview").AssertOK().AssertProp("page.schema.0.props.value", "1")
}

func TestPageTableQueryRefusesAReaderInsideAForm(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), func(orders *filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			forms.NewForm("settings").Schema([]filament.Component{schemas.NewStat("Orders", countPageTableOrders(""))}),
			orders.GetTable(),
		))
	})

	client.Get("/admin/overview").AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "filament: only components outside forms and modals can read the page table")
	})
}

func TestPageTableQueryRefusesAReaderThatContainsTheTable(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), func(orders *filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			schemas.NewSection("Orders").
				Key("summary").
				Description(func(ctx *filament.Context) (string, error) {
					count, err := countPageTableOrders("")(ctx)

					return fmt.Sprintf("%d orders", count), err
				}).
				Schema([]filament.Component{orders.GetTable()}),
		))
	})

	client.Get("/admin/overview").AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "filament: the page table can't be read by the table or a component that contains it")
	})
}

func TestPageTableQueryRefusesVisibilityCallbacks(t *testing.T) {
	for _, setting := range []string{"visible", "hidden"} {
		t.Run(setting, func(t *testing.T) {
			client := newPageTableClient(t, loadPageTableCases(t), func(orders *filament.Resource[pageOrder]) *filament.Page {
				stat := schemas.NewStat("Orders", 1).Key("summary")
				if setting == "visible" {
					stat.Visible(func(ctx *filament.Context) (bool, error) {
						count, err := countPageTableOrders("")(ctx)

						return count > 0, err
					})
				} else {
					stat.Hidden(func(ctx *filament.Context) (bool, error) {
						count, err := countPageTableOrders("")(ctx)

						return count == 0, err
					})
				}

				return filament.NewPage("overview").Content(filament.NewSchema(stat, orders.GetTable()))
			})

			client.Get("/admin/overview").AssertInternalServerError().AssertErrorWhere(func(err error) bool {
				return strings.Contains(err.Error(), "filament: read the page table in a stat's value, description or chart, not in visibility or schema callbacks")
			})
		})
	}
}

func TestPageTableQueryReturnsNotFoundForAHiddenTable(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), func(orders *filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			schemas.NewStat("Orders", countPageTableOrders("")),
			orders.GetTable().Hidden(true),
		))
	})

	client.Get("/admin/overview").AssertNotFound()
	body := call("orders::stat", "filament:refresh", nil, nil)
	body["pageTables"] = map[string]any{"orders": map[string]any{}}
	client.PostJSON("/admin/overview", body).AssertNotFound()
}

func TestPageTableQueryReportsFilterFormErrorsUnderThePageTableState(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), func(*filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			schemas.NewStat("Orders", countPageTableOrders("")),
			tables.NewTable().
				Key("orders").
				Query[pageOrder](model.Query[pageOrder]()).
				Columns(tables.NewTextColumn("number")).
				Filters([]filament.ListFilter{filters.NewFilter("total").Form([]filament.Component{
					forms.NewTextInput("from").Integer(),
				})}),
		))
	})

	body := call("orders::stat", "filament:refresh", nil, nil)
	body["pageTables"] = map[string]any{"orders": map[string]any{"filters": map[string]any{"total": map[string]any{"from": "many"}}}}
	failures, _ := client.PostJSON("/admin/overview", body).AssertUnprocessable().JSON[map[string]any]()["errors"].(map[string]any)
	assertJSONEqual(t, slices.Sorted(maps.Keys(failures)), []string{"pageTables.orders.filters.total.from"})
}

func TestPageTableQueryRefusesAReaderWithoutAKey(t *testing.T) {
	client := newPageTableClient(t, loadPageTableCases(t), func(orders *filament.Resource[pageOrder]) *filament.Page {
		return filament.NewPage("overview").Content(filament.NewSchema(
			schemas.NewSection("Orders").
				Key("summary").
				Schema([]filament.Component{
					schemas.NewStat(func(*filament.Context) (string, error) { return "Orders", nil }, countPageTableOrders("")),
					orders.GetTable(),
				}),
		))
	})

	client.Get("/admin/overview").AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "filament: a component that reads the page table needs a key")
	})
}
