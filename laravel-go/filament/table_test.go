package filament_test

import (
	"context"
	"errors"
	"fmt"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"
)

func TestTableBindingsSupplyResourceDefaultsWithoutRenderingDirectReads(t *testing.T) {
	ctx := newClient(t).Context()
	for _, row := range []project{{ID: 1, Name: "Oak", Status: "open"}, {ID: 2, Name: "Ash", Status: "closed"}} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	projects := filament.NewResource[project]().
		List(filament.NewRecordList().DefaultPaginationPageOption(1)).
		Lists(map[string]*filament.RecordList{
			"active": filament.NewRecordList().Where("status", "open"),
			"plain":  filament.NewRecordList().WithoutDefaultSort().Sorts().Filters([]filament.ListFilter{}),
		}).Table(tables.NewTable().Columns(
		tables.NewTextColumn("name").Sortable(true).FormatStateUsing(func(*filament.Context, any) (any, error) {
			return nil, errors.New("rendering a direct read")
		}),
		newStatusColumn("status"),
		tables.NewTextColumn("budget").State(func(*filament.Context, filament.Record) (any, error) {
			return nil, errors.New("rendering a computed column")
		}),
	).Filters([]filament.ListFilter{filters.NewFilter("status")}).DefaultSort("name").Paginated(5, 1))
	want := filament.Record{Key: int64(1), Attributes: map[string]any{"name": "Oak", "status": "open"}}
	record, err := projects.Find(ctx, 1)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, record, want)
	page, err := projects.Paginate(ctx)
	if err != nil || page.PerPage() != 1 || page.Items()[0].Key != int64(2) {
		t.Fatalf("got %+v, %v, want Ash and the explicit page size", page, err)
	}
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "active", Sort: "name", Filters: map[string]any{"status": "open"}})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items(), []filament.Record{want})
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "plain"})
	if err != nil || page.Items()[0].Key != int64(1) {
		t.Fatalf("got %+v, %v, want the first key", page, err)
	}
	for _, test := range []struct {
		options filament.ListOptions
		field   filament.InvalidSelection
	}{
		{filament.ListOptions{Page: -1}, "page"},
		{filament.ListOptions{PerPage: 10}, "perPage"},
		{filament.ListOptions{Direction: "random"}, "direction"},
		{filament.ListOptions{List: "plain", Sort: "name"}, "sort"},
		{filament.ListOptions{List: "plain", Filters: map[string]any{"status": "open"}}, "filters.status"},
		{filament.ListOptions{Filters: map[string]any{"status": nil}}, "filters.status"},
	} {
		if _, err := projects.Paginate(ctx, test.options); !errors.Is(err, test.field) {
			t.Fatalf("got %v, want %v", err, test.field)
		}
	}
	projects.WithoutList()
	if _, err := projects.Paginate(ctx); err == nil {
		t.Fatal("table recreated a removed default list")
	}
	page, err = projects.Paginate(ctx, filament.ListOptions{List: "active"})
	if err != nil || page.PerPage() != 10 {
		t.Fatalf("got %+v, %v, want no inherited page size", page, err)
	}
	projects.Attributes([]filament.ResourceAttribute{})
	record, err = projects.Find(ctx, 1)
	if err != nil || len(record.Attributes) != 0 {
		t.Fatalf("got %+v, %v, want only the key", record, err)
	}
}

func TestAResourceTableInASharedActionModalUsesThePanelAndCurrentCaller(t *testing.T) {
	sync := actions.NewAction("sync").
		Modal(schemas.NewModal().Schema(filament.NewSchema(tables.NewTable().Resource("projects")))).
		ContextHandler(func(context.Context) (bool, error) { return true, nil })
	projects := scopedProjects().Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
	panel := filament.NewPanel("admin").Resources(projects).Actions(sync)
	placement, err := actions.Lookup(panel, "sync")
	if err != nil {
		t.Fatal(err)
	}
	client := newClient(t, panel.Pages(filament.NewPage("edit").Content(filament.NewSchema(placement))))
	if err := model.Create(client.Context(), &project{ID: 99, OrganizationID: 7, Name: "Oak"}); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&projectUser{ID: 10, OrganizationID: 7})
	member.PostJSON(methodsURL, call("sync", "prepareSurface", map[string]any{"surface": "modal"}, nil)).
		AssertOK().AssertJSONPath("result.schema.0.props.records.0.cells.0.props.state", "Oak")
	refresh := call("sync", "readSurface", map[string]any{
		"surface": "modal", "key": "modal", "request": call("projects", "getRecords", map[string]any{}, map[string]any{}),
	}, nil)
	member.PostJSON(methodsURL, refresh).AssertOK().AssertJSONPath("result.result.total", 1).
		AssertJSONMissingPath("result.result.emptyState")
	client.ActingAs(&projectUser{ID: 11, OrganizationID: 8}).PostJSON(methodsURL, refresh).
		AssertOK().AssertJSONPath("result.result.total", 0).
		AssertJSONPath("result.result.emptyState.0.key", "projects.emptyState")
}

func TestTableControlsAndRowsShareAnAuthorizedListResolutionEvenOnEmptyPages(t *testing.T) {
	var attributes, sizes, sorts, choices, restrictions int
	projects := filament.NewResource[project]().
		Attributes(func(context.Context) ([]filament.ResourceAttribute, error) {
			attributes++

			return []filament.ResourceAttribute{
				filament.NewAttribute("name").Sortable(func(context.Context) (bool, error) {
					sorts++

					return true, nil
				}),
				filament.NewAttribute("status").Sortable(true),
				filament.NewAttribute("budget").Readable(false).Sortable(true),
				filament.NewAttribute("active"),
			}, nil
		}).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("name").Label("Project").FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
				return strings.ToUpper(state.(string)), nil
			}),
			newStatusColumn("status").Sortable(false),
			tables.NewTextColumn("budget").Sortable(true),
			tables.NewTextColumn("summary").State(func(_ *filament.Context, row filament.Record) (any, error) {
				return fmt.Sprintf("%s: %d", row.Attributes["name"], len(row.Attributes)), nil
			}),
		).Filters([]filament.ListFilter{
			filters.NewSelectFilter("stage").Attribute("status").Options(func(context.Context) ([]forms.SelectOption, error) {
				choices++

				return []forms.SelectOption{forms.NewSelectOption("open", "In progress"), forms.NewSelectOption("closed", "Finished")}, nil
			}),
			filters.NewSelectFilter("cost").Attribute("budget").Options(func(context.Context) ([]forms.SelectOption, error) {
				return nil, errors.New("unreadable filter resolved")
			}),
		}).PaginationPageOptions(func(context.Context) ([]int, error) {
			sizes++

			return []int{2, 5}, nil
		}).EmptyStateHeading("No matching projects")).
		List(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
			return append(inherited, filters.NewFilter("name")), nil
		})).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)}).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			restrictions++

			return query.WhereEq("organization_id", 7)
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		tables.NewTable().Resource("projects").List("active"),
	))))
	for _, row := range []project{
		{ID: 1, Name: "Oak", OrganizationID: 7, Status: "open", Active: true},
		{ID: 2, Name: "Elm", OrganizationID: 9, Status: "open", Active: true},
		{ID: 3, Name: "Ash", OrganizationID: 7, Status: "open"},
	} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.key", "projects").
		AssertProp("page.schema.0.props.total", 1).
		AssertPropMissing("page.schema.0.props.emptyStateHeading").
		AssertProp("page.schema.0.schema.0.schema.0.props.heading", "No matching projects").
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "OAK").
		AssertProp("page.schema.0.props.records.0.cells.1.type", "status-column").
		AssertProp("page.schema.0.props.records.0.cells.2.props.state", "Oak: 2")
	client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{
		"sort": "name", "direction": "desc", "filters": map[string]any{"stage": "closed"}, "perPage": 5,
	}, nil)).AssertOK().AssertJSONPath("result.records", []any{}).
		AssertJSONPath("result.columns.0.label", "Project").AssertJSONPath("result.columns.0.sortable", true).
		AssertJSONPath("result.columns.1.sortable", false).
		AssertJSONPath("result.filters.0.props.name", "stage").AssertJSONPath("result.filters.0.props.options.0.label", "In progress").
		AssertJSONPath("result.filters.0.props.options.1.label", "Finished").AssertJSONPath("result.filters.1.type", "text-input").
		AssertJSONPath("result.paginationPageOptions", []int{2, 5}).AssertJSONPath("result.perPage", 5).
		AssertJSONPath("result.emptyState.0.schema.0.props.heading", "No matching projects").
		AssertJSONMissingPath("result.emptyStateHeading")
	if attributes != 2 || sizes != 2 || sorts != 2 || choices != 2 || restrictions != 2 {
		t.Fatalf("got %d attribute, %d size, %d sort, %d option and %d scope calls, want two each", attributes, sizes, sorts, choices, restrictions)
	}
	for _, arguments := range []map[string]any{
		{"sort": "budget"}, {"sort": "status"}, {"sort": "summary"}, {"direction": "random"}, {"page": 0}, {"perPage": 10},
		{"filters": map[string]any{"cost": "1"}}, {"filters": map[string]any{"stage": "unknown"}},
	} {
		client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertStatus(422)
	}
}

func TestTableMountsOverrideTheEmptyStateAndItsHeadingIndependently(t *testing.T) {
	projects := filament.NewResource[project]().Table(tables.NewTable().
		Columns(tables.NewTextColumn("name")).
		EmptyStateHeading("No projects").
		EmptyState(func(_ *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
			return state.Description("Try changing the filters."), nil
		}))
	page := filament.NewPage("edit").Content(filament.NewSchema(
		tables.NewTable().Resource("projects").Key("active").
			EmptyState(schemas.NewText("Unused")).WithoutEmptyState().
			EmptyStateHeading(func(*filament.Context) (string, error) { return "No active projects", nil }),
		tables.NewTable().Resource("projects").Key("recent").
			EmptyState(func(_ *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
				return state.Footer("Create a project."), nil
			}),
	))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page))
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.heading", "No active projects").
		AssertProp("page.schema.0.schema.0.schema.0.props.description", "Try changing the filters.").
		AssertProp("page.schema.1.schema.0.schema.0.props.heading", "No projects").
		AssertProp("page.schema.1.schema.0.schema.0.props.description", nil).
		AssertProp("page.schema.1.schema.0.schema.0.schema.0.key", "recent.emptyState.footer")
}

func TestTableEmptyStateReplacementsSkipTheDefaultHeadingAndEarlierSettings(t *testing.T) {
	table := func(key string) *tables.Table {
		return tables.NewTable().Key(key).Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }).
			EmptyStateHeading(func(*filament.Context) (string, error) {
				return "", errors.New("unused heading evaluated")
			})
	}
	client := newPage(t,
		table("fixed").EmptyState(func(*filament.Context, *schemas.EmptyState) (filament.Component, error) {
			return nil, errors.New("replaced callback evaluated")
		}).EmptyState(schemas.NewText("No projects yet.")),
		table("dynamic").EmptyState(schemas.NewText("Old")).EmptyState(func(*filament.Context, *schemas.EmptyState) (filament.Component, error) {
			return schemas.NewText("No matches."), nil
		}),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.content", "No projects yet.").
		AssertProp("page.schema.1.schema.0.schema.0.props.content", "No matches.")
}

func TestTableReadsRefreshTheEmptyStateFromTheDraftAndKeepItsModalFormIndependent(t *testing.T) {
	var loads, headings int
	create := actions.NewAction("create").Schema([]filament.Component{forms.NewTextInput("name")}).
		Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil }))
	table := tables.NewTable().Key("projects").StatePath("projects").Columns(tables.NewTextColumn("name")).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			loads++

			return nil, nil
		}).
		EmptyStateHeading(func(ctx *filament.Context) (string, error) {
			headings++

			return "No matches for " + ctx.String("team"), nil
		}).
		EmptyState(func(ctx *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
			return state.Description(ctx.String("team")).Footer([]filament.Component{create}), nil
		})
	client := newPage(t, forms.NewForm("edit").Schema([]filament.Component{forms.NewTextInput("team").Default("Oak"), table}))
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.props.emptyState").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.heading", "No matches for Oak").
		AssertProp("page.schema.0.schema.1.schema.0.schema.0.props.description", "Oak")
	draft := map[string]any{"team": "Ash"}
	client.PostJSON(methodsURL, call("edit.projects", "getRecords", map[string]any{}, draft)).AssertOK().
		AssertJSONPath("result.emptyState.0.type", "slot").AssertJSONPath("result.emptyState.0.key", "edit.projects.emptyState").
		AssertJSONPath("result.emptyState.0.props.slot", "emptyState").
		AssertJSONPath("result.emptyState.0.schema.0.props.heading", "No matches for Ash").
		AssertJSONPath("result.emptyState.0.schema.0.props.description", "Ash").
		AssertJSONPath("result.emptyState.0.schema.0.schema.0.schema.0.key", "edit.projects.emptyState.footer.create")
	client.PostJSON(methodsURL, call("edit.projects.emptyState.footer.create", "prepareSurface", map[string]any{"surface": "modal"}, draft)).
		AssertOK().AssertJSONPath("result.schema.0.schema.0.key", "form.name")
	if loads != 2 || headings != 2 {
		t.Fatalf("got %d record loads and %d heading calls, want two each", loads, headings)
	}
}

func TestTableEmptyStatesRejectFieldsAndInlineFormsInsideASurroundingForm(t *testing.T) {
	table := func() *tables.Table {
		return tables.NewTable().Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
				return []filament.Record{{Key: 1}}, nil
			})
	}
	inner := forms.NewForm("create").Schema(filament.NewSchema(forms.NewTextInput("name")))
	newPage(t, table().EmptyState(inner)).Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.key", "table.emptyState.create.name")
	for _, test := range []struct {
		name      string
		component filament.Component
		problem   string
	}{
		{"field", forms.NewTextInput("note").Hidden(true), "empty state cannot contain fields"},
		{"form", inner, "a form cannot be nested"},
	} {
		t.Run(test.name, func(t *testing.T) {
			section := schemas.NewSection("Details").Schema(filament.NewSchema(test.component))
			fixed := forms.NewForm("edit").Schema(filament.NewSchema(table().EmptyState(section)))
			page := filament.NewPage("edit").Content(filament.NewSchema(fixed))
			if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), test.problem) {
				t.Fatalf("got %v, want a startup error containing %q", err, test.problem)
			}
			dynamic := table().EmptyState(func(_ *filament.Context, state *schemas.EmptyState) (filament.Component, error) {
				return state.Footer([]filament.Component{section}), nil
			})
			newPage(t, forms.NewForm("edit").Schema(filament.NewSchema(dynamic))).Get(editPage).AssertInternalServerError()
		})
	}
}

type projectNameFilter struct{ *filters.Filter }

func (f *projectNameFilter) Clone() filament.ListFilter {
	return &projectNameFilter{new(*f.Filter)}
}

func (f *projectNameFilter) ResolveValue(_ context.Context, value any) (any, error) {
	if value != "oak" {
		return nil, filament.InvalidSelection("filters." + f.Name())
	}

	return "Oak", nil
}

type projectStageFilter struct{ *filters.SelectFilter }

func (f *projectStageFilter) Clone() filament.ListFilter {
	return &projectStageFilter{new(*f.SelectFilter)}
}

func (f *projectStageFilter) ResolveValue(ctx context.Context, value any) (any, error) {
	if value == "closed" {
		return nil, filament.InvalidSelection("filters." + f.Name())
	}

	return f.SelectFilter.ResolveValue(ctx, value)
}

func TestTableFilterControlsPreserveCustomComparisonsAndShareSelectChoices(t *testing.T) {
	loads := 0
	stage := filters.NewSelectFilter("stage").Attribute("status").Options(func(context.Context) ([]forms.SelectOption, error) {
		loads++

		return []forms.SelectOption{forms.NewSelectOption("open", "In progress"), forms.NewSelectOption("closed", "Finished")}, nil
	})
	projects := filament.NewResource[project]().Table(tables.NewTable().
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
		Filters([]filament.ListFilter{&projectNameFilter{filters.NewFilter("name")}, &projectStageFilter{stage}}).
		RecordURL("/projects")).
		List(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
			return append(inherited, filters.NewFilter("project").Attribute("name")), nil
		}))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		tables.NewTable().Resource("projects"),
	))))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	arguments := map[string]any{"key": "1", "filters": map[string]any{"name": "oak", "stage": "open"}}
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.records.0.key", "1").AssertJSONPath("result.filters.1.props.options.0.label", "In progress").
		AssertJSONPath("result.filters.2.props.name", "project")
	client.PostJSON(methodsURL, call("projects", "openRecord", arguments, nil)).AssertOK().AssertJSONPath("result", "/projects")
	if loads != 2 {
		t.Fatalf("got %d option loads, want one per read", loads)
	}
	for _, invalid := range []map[string]any{{"name": "Oak"}, {"stage": "closed"}} {
		arguments["filters"] = invalid
		for _, method := range []string{"getRecords", "openRecord"} {
			client.PostJSON(methodsURL, call("projects", method, arguments, nil)).AssertStatus(422)
		}
	}
}

func TestTableFilterAmendmentsRejectClonesThatLoseTheCustomFilterType(t *testing.T) {
	ctx := newClient(t).Context()
	for _, filter := range []filament.ListFilter{
		&struct{ *filters.Filter }{filters.NewFilter("name")},
		&struct{ *filters.SelectFilter }{filters.NewSelectFilter("status")},
	} {
		projects := filament.NewResource[project]().Table(tables.NewTable().
			Columns(tables.NewTextColumn(filter.Name())).Filters([]filament.ListFilter{filter})).
			List(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
				t.Fatal("passed a clone of the wrong type to the amendment")

				return inherited, nil
			}))
		_, err := projects.Paginate(ctx)
		if _, invalid := errors.AsType[filament.InvalidSelection](err); err == nil || invalid || !strings.Contains(err.Error(), "Clone") {
			t.Fatalf("got %v, want a Clone configuration error for %T", err, filter)
		}
	}
}

type referenceColumn struct {
	filament.ColumnBase[*referenceColumn]
}

var _ filament.Column = (*referenceColumn)(nil)

func (c *referenceColumn) Props(_ *filament.Context, state any) (map[string]any, error) {
	return map[string]any{"native": state == uint64(9007199254740993)}, nil
}

func TestTableColumnPropsReceiveTheFormattedNativeValueBeforeWireConversion(t *testing.T) {
	column := &referenceColumn{}
	column.ColumnBase = filament.NewColumnBase(column, "reference-column", "reference")
	client := newPage(t, tables.NewTable().Columns(column.FormatStateUsing(func(_ *filament.Context, state any) (any, error) {
		return state.(uint64) + 1, nil
	})).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "p7", Attributes: map[string]any{"reference": uint64(9007199254740992)}}}, nil
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.cells.0.props.native", true).
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "9007199254740993")
}

func TestTableOpeningSkipsUnusedControlsButStillEnforcesTheMountedSorts(t *testing.T) {
	loads := 0
	projects := filament.NewResource[project]().Table(tables.NewTable().
		Columns(tables.NewTextColumn("name").Sortable(true), tables.NewTextColumn("status").Sortable(true)).
		Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options(func(context.Context) ([]forms.SelectOption, error) {
			loads++

			return []forms.SelectOption{forms.NewSelectOption("open", "Open")}, nil
		})}).RecordURL("/projects"))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		tables.NewTable().Resource("projects").Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status").Sortable(false)),
	))))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("projects", "openRecord", map[string]any{"key": "1", "sort": "name"}, nil)).AssertOK()
	client.PostJSON(methodsURL, call("projects", "openRecord", map[string]any{"key": "1", "sort": "status"}, nil)).AssertStatus(422)
	if loads != 0 {
		t.Fatalf("got %d option loads, want none when opening an unfiltered record", loads)
	}
}

func TestTableOpeningRequiresCurrentPageMembershipAndIndependentRecordAccess(t *testing.T) {
	opened := 0
	projects := filament.NewResource[project]().
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), newStatusColumn("status")).Paginated(1).
			RecordURL(func(_ *filament.Context, row filament.Record) (string, error) {
				opened++

				return fmt.Sprintf("/projects/%d/%s/%d", row.Key, row.Attributes["name"], len(row.Attributes)), nil
			})).
		AuthorizeRecordUsing(func(_ context.Context, row *project) error { return auth.Allow(row.Status == "open") }).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true).Only("name")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(
		tables.NewTable().Key("current").Resource("projects").List("active").Columns(tables.NewTextColumn("name"), tables.NewTextColumn("budget")),
	))))
	for _, row := range []project{{ID: 1, Status: "open"}, {ID: 2, Status: "closed", Active: true}, {ID: 3, Name: "Oak", Active: true, Status: "open"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.key", "2").
		AssertProp("page.schema.0.props.columns", []map[string]any{{"name": "name", "label": "Name", "sortable": false}})
	for _, arguments := range []map[string]any{{"key": "1", "list": "", "resource": "other"}, {"key": "2"}, {"key": "3"}, {"key": "03", "page": 2}} {
		client.PostJSON(methodsURL, call("current", "openRecord", arguments, nil)).AssertNotFound()
	}
	client.PostJSON(methodsURL, call("current", "openRecord", map[string]any{"key": "3", "page": 2}, nil)).
		AssertOK().AssertJSONPath("result", "/projects/3/Oak/1")
	if opened != 1 {
		t.Fatalf("got %d URL callbacks, want one", opened)
	}
}
