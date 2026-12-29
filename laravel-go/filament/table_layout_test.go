package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestTableLayoutSeparatesTableWideVisibilityFromEachRowsCells(t *testing.T) {
	var calls []any
	visible := func(ctx *filament.Context, record *filament.Record) (bool, error) {
		if table := ctx.Table(); table.GetKey() != "projects" || !table.HasColumnsLayout() {
			t.Error("missing table in layout callback")
		}
		loop := ctx.RowLoop()
		if record == nil {
			if loop != nil {
				t.Error("table-wide visibility used a previous row")
			}
			calls = append(calls, nil)

			return false, nil
		}
		calls = append(calls, record.Key)
		record.Attributes["status"] = "Changed in callback"

		return loop.Last && loop.Depth == 2 && loop.Parent.First && loop.Parent.Count == 2, nil
	}
	unexpected := func(*filament.Context) (bool, error) {
		t.Error("an explicit layout evaluated a plain-table setting")

		return true, nil
	}
	table := tables.NewTable().Key("projects").StackedOnMobile(unexpected).ColumnManager(unexpected).ReorderableColumns(unexpected).Columns(
		tables.NewTextColumn("name").Sortable(true).Toggleable(unexpected),
		tables.NewPanel(
			newStatusColumn("status").Sortable(true).Searchable(true).SearchableIsIndividual(true),
			tables.NewStack(tables.NewTextColumn("secret").Sortable(true)).Visible(false),
		).Visible(visible).Collapsible(true),
	).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{
			{Key: "a", Attributes: map[string]any{"name": "Oak", "status": "Open"}},
			{Key: "b", Attributes: map[string]any{"name": "Pine", "status": "Private"}},
		}, nil
	})
	client := newPage(t, table)
	read := func(arguments map[string]any) map[string]any { return call("projects", "getRecords", arguments, nil) }
	client.PostJSON(methodsURL, read(map[string]any{"sort": "name", "columnManager": false})).AssertOK().
		AssertJSONMissingPath("result.columnManager").AssertJSONMissingPath("result.stackedOnMobile").
		AssertJSONCount("result.columns", 2).AssertJSONPath("result.columns.1.sortable", false).
		AssertJSONMissingPath("result.columns.1.individuallySearchable").AssertJSONMissingPath("result.searchable").
		AssertJSONPath("result.records.0.cells.1.type", "status-column").AssertJSONPath("result.records.0.cells.1.props.state", "Open").
		AssertJSONPath("result.records.0.layout.1.collapsed", true).AssertJSONCount("result.records.1.layout", 1).
		AssertJSONPath("result.records.1.cells.1.hidden", true).AssertJSONMissingPath("result.records.1.cells.1.props.state")
	assertJSONEqual(t, calls, []any{nil, "a", "b"})
	client.PostJSON(methodsURL, read(map[string]any{"sort": "status"})).AssertUnprocessable().AssertInvalid("arguments.sort")
	client.PostJSON(methodsURL, read(map[string]any{"columnSearches": map[string]string{"status": "Open"}})).
		AssertUnprocessable().AssertInvalid("arguments.columnSearches.status")
}

func TestTableLayoutKeepsAHiddenDefaultSortMappingButRejectsTheSameUserSort(t *testing.T) {
	client := newPage(t, tables.NewTable().Query[project](model.Query[project]()).DefaultSort("status").Columns(
		tables.NewTextColumn("name"),
		tables.NewStack(tables.NewTextColumn("status").Sortable([]string{"status", "name"})).Hidden(true),
	))
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel"), inactiveProject(8, "Rent")); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONCount("result.columns", 1).AssertJSONPath("result.records.0.cells.0.props.state", "Rent").
		AssertJSONPath("result.records.1.cells.0.props.state", "Travel")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": "status"}, nil)).
		AssertUnprocessable().AssertInvalid("arguments.sort")
}

func TestTableLayoutReplacementRestoresThePlainColumnManagerAndMobileHeadings(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewPanel(tables.NewTextColumn("old"))).Columns(
		tables.NewTextColumn("name").VisibleFrom(func(ctx *filament.Context, record *filament.Record) (filament.Breakpoint, error) {
			if record == nil {
				if ctx.RowLoop() != nil {
					t.Error("a plain column heading used a row")
				}

				return filament.BreakpointSm, nil
			}
			if record.Key != "a" || !ctx.RowLoop().First {
				t.Error("resolved responsive bounds for a hidden cell")
			}

			return filament.BreakpointMd, nil
		}).HiddenFrom(filament.BreakpointXl).Hidden(func(_ *filament.Context, record *filament.Record) (bool, error) {
			return record != nil && record.Key == "b", nil
		}),
		tables.NewTextColumn("status").Toggleable(true).ToggledHiddenByDefault(true),
		tables.NewTextColumn("secret").Visible(func(_ *filament.Context, record *filament.Record) (bool, error) {
			return record != nil, nil
		}),
	).StackedOnMobile(func(ctx *filament.Context) (bool, error) {
		return !ctx.Table().HasColumnsLayout(), nil
	}).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{
			{Key: "a", Attributes: map[string]any{"name": "Oak", "status": "Open", "secret": "Private"}},
			{Key: "b", Attributes: map[string]any{"name": "Pine"}},
		}, nil
	})
	client := newPage(t, table)
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONMissingPath("result.hasColumnsLayout").AssertJSONPath("result.stackedOnMobile", true).
		AssertJSONCount("result.columns", 1).AssertJSONPath("result.columns.0.visibleFrom", "sm").
		AssertJSONCount("result.columnManager.columns", 2).AssertJSONCount("result.records.0.cells", 1).
		AssertJSONMissingPath("result.records.0.layout").AssertJSONMissingPath("result.records.1.columnVisibility").
		AssertJSONPath("result.records.0.columnVisibility.name", map[string]string{"visibleFrom": "md", "hiddenFrom": "xl"})
}

func TestTableLayoutChecksTheProjectedRecordBeforeEditingAndRefreshesTheDisclosure(t *testing.T) {
	panel := tables.NewPanel(tables.NewCheckboxColumn("active").Toggleable(true).ToggledHiddenByDefault(true)).
		Hidden(func(_ *filament.Context, record *filament.Record) (bool, error) {
			if record == nil {
				return true, nil
			}
			if _, leaked := record.Attributes["name"]; leaked {
				t.Error("a layout received a column's private input")
			}

			return record.Attributes["status"] == "closed", nil
		}).Collapsed(func(_ *filament.Context, record filament.Record) (bool, error) {
		return record.Attributes["active"] == true, nil
	})
	table := tables.NewTable().Query[project](model.Query[project]()).Columns(
		tables.NewTextColumn("summary").Requires("name").State(func(_ *filament.Context, record filament.Record) (any, error) {
			return record.Attributes["name"], nil
		}),
		tables.NewSplit(tables.NewTextColumn("status"), panel),
	)
	client := newPage(t, table)
	closed := inactiveProject(8, "Rent")
	closed["status"] = "closed"
	if err := db.Table("projects").Insert(client.Context(), inactiveProject(7, "Travel"), closed); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.layout.1.children.1.collapsed", false).AssertJSONPath("result.records.1.cells.2.hidden", true)
	save := func(key string) map[string]any {
		return call("table", "updateTableColumnState", map[string]any{"key": key, "column": "active", "input": true}, nil)
	}
	client.PostJSON(methodsURL, save("8")).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": 8, "active": false})
	client.PostJSON(methodsURL, save("7")).AssertOK().AssertJSONPath("result.columns", []string{"summary", "status", "active"}).
		AssertJSONPath("result.record.cells.0.props.state", "Travel").AssertJSONPath("result.record.cells.2.props.state", true).
		AssertJSONPath("result.record.layout.1.children.1.collapsed", true)
	client.AssertDatabaseHas("projects", db.Values{"id": 7, "active": true})
}

func TestTableLayoutVisibilityReadsHiddenBindingsButNotPrivateColumnInputs(t *testing.T) {
	locked := func(record *filament.Record) bool {
		if record == nil {
			return false
		}
		if _, leaked := record.Attributes["name"]; leaked {
			t.Error("visibility received a column's private input")
		}

		return record.Attributes["status"] == "locked"
	}
	status := tables.NewTextColumn("status").Toggleable(true).ToggledHiddenByDefault(true)
	client := newPage(t,
		tables.NewTable().Key("plain").Query[project](model.Query[project]()).Columns(
			status,
			tables.NewCheckboxColumn("active").Requires("name").Hidden(func(_ *filament.Context, record *filament.Record) (bool, error) {
				return locked(record), nil
			}),
		),
		tables.NewTable().Key("responsive").Query[project](model.Query[project]()).Columns(
			status,
			tables.NewTextColumn("active").Requires("name").HiddenFrom(func(_ *filament.Context, record *filament.Record) (filament.Breakpoint, error) {
				if locked(record) {
					return filament.BreakpointLg, nil
				}

				return "", nil
			}),
		),
		tables.NewTable().Key("explicit").Query[project](model.Query[project]()).Columns(
			tables.NewTextColumn("status").Hidden(true),
			tables.NewPanel(tables.NewTextColumn("active").Requires("name")).Collapsed(func(_ *filament.Context, record filament.Record) (bool, error) {
				return locked(&record), nil
			}),
		),
	)
	project := inactiveProject(8, "Rent")
	project["status"] = "locked"
	if err := db.Table("projects").Insert(client.Context(), project); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("plain", "getRecords", nil, nil)).AssertOK().
		AssertJSONCount("result.columns", 1).AssertJSONPath("result.records.0.cells.0.hidden", true)
	client.PostJSON(methodsURL, call("plain", "updateTableColumnState", map[string]any{"key": "8", "column": "active", "input": true}, nil)).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"id": 8, "active": false})
	client.PostJSON(methodsURL, call("responsive", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.columnVisibility.active.hiddenFrom", "lg")
	client.PostJSON(methodsURL, call("explicit", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.layout.0.collapsed", true)
}

func TestTableLayoutVisibleExportDefaultsIgnorePreferencesButNotTableWideVisibility(t *testing.T) {
	orders := filament.NewResource[exportOrder]().Table(tables.NewTable().Columns(
		tables.NewStack(tables.NewTextColumn("notes")).Hidden(func(_ *filament.Context, record *filament.Record) (bool, error) {
			return record == nil, nil
		}),
		tables.NewTextColumn("status").Toggleable(true).ToggledHiddenByDefault(true),
		tables.NewTextColumnFromAttribute(exportAttribute("number")),
	))
	columns := exportColumns{exports.NewExportColumn("number"), exports.NewExportColumn("status"), exports.NewExportColumn("notes")}
	fixture := newOrderExportFixture(t, orders, actions.NewExportAction().Exporter(columns).ColumnMapping(false).EnableVisibleTableColumnsByDefault(true))
	fixture.assertExport(t, [][]string{{"Status"}, {"sent"}, {"draft"}, {"sent"}})
}

func TestTableLayoutMergesPlacementAndReplacesOrRemovesSettings(t *testing.T) {
	columns := filament.Columns{"md": 2}
	grid := tables.NewGrid(columns).Columns(3).Columns(filament.Columns{"xl": 4}).WithoutColumns().
		Schema(tables.NewTextColumn("old")).Components(tables.NewTextColumn("name").ColumnSpan(2).ColumnSpanFull().Grow(false).WithoutGrow()).
		ExtraAttributes(map[string]string{"class": "replaced"}).ExtraAttributes(map[string]string{"class": "grid"}).
		MergeExtraAttributes(func(_ *filament.Context, record filament.Record) (map[string]string, error) {
			return map[string]string{"class": record.Key.(string), "data-ready": ""}, nil
		})
	columns["md"] = 9
	stack := tables.NewStack(grid).AlignEnd().WithoutAlignment().Space(1).WithoutSpace().
		VisibleFrom(filament.BreakpointSm).WithoutVisibleFrom().HiddenFrom(filament.BreakpointLg).WithoutHiddenFrom().
		Collapsed(false).Collapsible(false)
	split := tables.NewSplit(stack).From(filament.BreakpointSm).WithoutFrom().From(func(*filament.Context) (filament.Breakpoint, error) {
		return filament.BreakpointMd, nil
	})
	table := tables.NewTable().Columns(split).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "first", Attributes: map[string]any{"name": "Oak"}}}, nil
	})
	client := newPage(t, table)
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.records.0.layout", []map[string]any{{
		"type": "split", "from": "md", "children": []map[string]any{{
			"type": "stack", "children": []map[string]any{{
				"type": "grid", "columns": map[string]int{"md": 2, "xl": 4},
				"extraAttributes": map[string]any{"class": "grid first", "data-ready": true},
				"children":        []map[string]any{{"name": "name", "columnSpan": map[string]any{"default": "full", "lg": 2}}},
			}},
		}},
	}})
}

func TestTableLayoutRejectsDuplicateColumnNamesAcrossGroups(t *testing.T) {
	defer func() {
		if recover() == nil {
			t.Error("accepted duplicate column names")
		}
	}()
	tables.NewTable().Columns(tables.NewPanel(newStatusColumn("status")), tables.NewTextColumn("status"))
}
