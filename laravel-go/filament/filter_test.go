package filament_test

import (
	"context"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/model"
)

func TestFilterConditionsRespectResourceScopesAcrossTablesAPIAndSelections(t *testing.T) {
	var called []int64
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, record *project) (int, error) {
		called = append(called, record.ID)
		return 1, nil
	})
	var phases []string
	projects := filament.NewResource[project]().Actions(archive).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		}).List(filament.NewRecordList().Filters([]filament.ListFilter{
		filters.NewFilter("featured").Label(func(context.Context) (string, error) { return "Featured only", nil }).
			Query[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			phases = append(phases, "query")
			return query.Where("budget", ">", 85).OrWhereEq("name", "Ash").Union(model.Query[project]().WhereEq("organization_id", 9))
		}),
		filters.NewFilter("flags").Form([]filament.Component{forms.NewCheckbox("archived")}).
			Query[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("name", "Ash")
		}),
		filters.NewFilter("cost").Form([]filament.Component{forms.NewTextInput("from").Integer().Required(true)}).
			BaseQuery[project](func(_ context.Context, query *model.Builder[project], data map[string]any) *model.Builder[project] {
			phases = append(phases, "base")
			return query.Where("budget", ">=", data["from"].(int64)).UnionAll(model.Query[project]().WhereEq("organization_id", 9))
		}),
	})).API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{projects.GetTable()}))).ActingAs(&projectUser{ID: 1})
	ctx := client.Context()
	for _, row := range []project{
		{ID: 1, OrganizationID: 7, Name: "Oak", Budget: 90},
		{ID: 2, OrganizationID: 7, Name: "Ash", Budget: 10},
		{ID: 3, OrganizationID: 9, Name: "Ash", Budget: 90},
		{ID: 4, OrganizationID: 7, Name: "Elm", Budget: 60},
	} {
		if err := model.Create(ctx, &row); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/api/admin/projects"
	client.Get(path+"?filter[featured]=true&filter[cost][from]=30").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "1")
	if !slices.Equal(phases, []string{"base", "query"}) {
		t.Fatalf("got %v, want base before query", phases)
	}
	client.Get(path+"?filter[featured]=false").AssertOK().AssertJSONPath("meta.total", 3)
	// Query strings spell a checkbox's state as text, and an unchecked box is blank.
	for query, total := range map[string]int{"true": 1, "1": 1, "false": 3, "0": 3} {
		client.Get(path+"?filter[flags][archived]="+query).AssertOK().AssertJSONPath("meta.total", total)
	}
	client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"filters": map[string]any{"flags": map[string]any{"archived": false}}}, nil)).
		AssertOK().AssertJSONPath("result.total", 3).AssertJSONMissingPath("result.filterIndicators").AssertJSONCount("result.appliedFilters", 0)
	client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"filters": map[string]any{"flags": map[string]any{"archived": "true"}}}, nil)).
		AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.filterIndicators.0.label", "Flags")
	for _, query := range []string{"filter[featured]=maybe", "filter[cost][from]=bad", "filter[cost][from]=", "filter[cost]=1&filter[cost][from]=30", "filter[cost][from]=30&filter[cost][other]=1"} {
		client.Get(path + "?" + query).AssertStatus(400)
	}
	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertJSONEqual(t, openAPIObject(parameters, "filter[featured]")["type"], "boolean")
	assertJSONEqual(t, openAPIObject(parameters, "filter[cost][from]")["type"], "string")
	client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"filters": map[string]any{"featured": true}}, nil)).AssertOK().AssertJSONPath("result.total", 2).AssertJSONPath("result.filters.0.props.label", "Featured only")
	input := map[string]any{"from": 30}
	options := filament.ListOptions{Filters: map[string]any{"cost": input}}
	page, err := projects.Paginate(ctx, options)
	if err != nil || recordTotal(t, page) != 2 {
		t.Fatalf("got %v, %v, want two projects", page, err)
	}
	selection, err := projects.SelectAllRecords(ctx, options)
	if err != nil {
		t.Fatal(err)
	}
	input["from"] = 100
	if _, err := archive.RunBulk(ctx, projects, selection); err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(called, []int64{1, 4}) {
		t.Fatalf("got %v, want the original selection", called)
	}
}

func TestFilterDefaultsOnlyApplyInitiallyAndRecordsReceiveValidatedData(t *testing.T) {
	var received map[string]any
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("name")).Filters([]filament.ListFilter{
		filters.NewFilter("activeOnly").Toggle().Checkbox().Default(true).Indicator(filters.NewIndicator("Enabled").Color(filament.ColorSuccess)).
			ModifyFormFieldUsing(func(context.Context, filament.Field) (filament.Field, error) { return nil, nil }),
		filters.NewFilter("cost").Form([]filament.Component{schemas.NewSection("Range").Schema([]filament.Component{
			forms.NewTextInput("from").Integer().Default("30"),
			forms.NewSelect("status").Options([][2]string{{"open", "Open"}}),
		})}),
	}).Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		received = options.Filters
		return nil, nil
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.filters.0.type", "checkbox").AssertProp("page.schema.0.props.filters.0.props.label", "Active only").
		AssertProp("page.schema.0.props.filterForms.cost.0.type", "section").
		AssertProp("page.schema.0.props.appliedFilters.activeOnly", true).AssertProp("page.schema.0.props.appliedFilters.cost.from", 30).AssertProp("page.schema.0.props.filterIndicators.0.color", "success")
	// Without filters, as after a reset, the table restores its defaults.
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{}, nil)).AssertOK().
		AssertJSONPath("result.appliedFilters.activeOnly", true).AssertJSONPath("result.appliedFilters.cost.from", 30)
	if received["activeOnly"] != true || received["cost"].(map[string]any)["from"] != int64(30) {
		t.Fatalf("got %v, want the defaults", received)
	}
	for _, input := range []map[string]any{{}, {"activeOnly": false, "cost": map[string]any{"from": nil}}} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": input}, nil)).AssertOK().AssertJSONCount("result.appliedFilters", 0)
		if len(received) != 0 {
			t.Fatalf("got %v, want no filters", received)
		}
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"cost": map[string]any{"from": "0", "status": "open"}}}, nil)).AssertOK().AssertJSONPath("result.appliedFilters.cost.from", "0")
	if data := received["cost"].(map[string]any); data["from"] != int64(0) || data["status"] != "open" {
		t.Fatalf("got %v, want validated values", data)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"cost": map[string]any{"status": "closed"}}}, nil)).AssertInvalid("arguments.filters.cost.status")
}

func TestFilterIncompleteDefaultsStayInTheDraftUntilTheUserAppliesThem(t *testing.T) {
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("name")).Filters([]filament.ListFilter{
		filters.NewFilter("cost").Form([]filament.Component{
			forms.NewTextInput("from").Integer().Required(true),
			forms.NewTextInput("until").Integer().Default("30"),
		}),
	}).Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		if len(options.Filters) != 0 {
			t.Fatalf("got %v, want no active filters", options.Filters)
		}

		return nil, nil
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.filterDrafts.cost.until", 30)
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{}, nil)).AssertOK().
		AssertJSONCount("result.appliedFilters", 0).AssertJSONPath("result.filterDrafts.cost.until", 30)
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"cost": map[string]any{"until": 30}}}, nil)).
		AssertInvalid("arguments.filters.cost.from")
}

func TestFilterQueriesCanUseBaseJoinsAndRepeatedAPIOptions(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{}).ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
		return query.WhereEq("organization_id", 7)
	}).List(filament.NewRecordList().Filters([]filament.ListFilter{
		filters.NewFilter("cost").Form([]filament.Component{
			forms.NewSelect("status").Multiple(true).Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			forms.NewTextInput("from").Integer(),
		}).BaseQuery[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.Join("projects as tasks", "tasks.id", "=", "id")
		}).Query[project](func(_ context.Context, query *model.Builder[project], data map[string]any) *model.Builder[project] {
			return query.WhereIn("tasks.status", data["status"])
		}),
		filters.NewFilter("open").BaseQuery[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.Join("projects as siblings", "siblings.organization_id", "=", "organization_id")
		}).Query[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("siblings.status", "open")
		}),
		filters.NewFilter("second").Query[project](func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("siblings.id", 2)
		}),
	})).API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects)).ActingAs(&projectUser{ID: 1})
	for _, row := range []project{
		{ID: 1, OrganizationID: 7, Status: "open"},
		{ID: 2, OrganizationID: 7, Status: "closed"},
		{ID: 3, OrganizationID: 9, Status: "open"},
	} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/api/admin/projects"
	client.Get(path+"?filter[open]=true").AssertOK().AssertJSONPath("meta.total", 2)
	client.Get(path+"?filter[open]=true&filter[second]=true").AssertOK().AssertJSONPath("meta.total", 0)
	client.Get(path+"?filter[cost][status][]=open&filter[cost][status][]=closed").AssertOK().AssertJSONPath("meta.total", 2)
	client.Get(path+"?filter[cost][status][]=closed").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "2")
	for _, query := range []string{
		"filter[cost][status][]=open&filter[cost][status]=closed", "filter[cost][status]=open&filter[cost][status][]=closed",
		"filter[cost][status][]=open&filter[cost][status][]=other", "filter[cost][from][]=1",
		"filter[cost][status][]=open&filter[cost][status][]=%ff", "filter[cost][from]=1&filter[cost][from]=2",
	} {
		client.Get(path + "?" + query).AssertStatus(400)
	}
	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertJSONEqual(t, openAPIObject(parameters, "filter[cost][status][]"), map[string]any{"type": "array", "items": map[string]any{"type": "string"}})
}

func TestFilterQueriesForAnotherModelStopTheAppOrFailWhenTheListResolves(t *testing.T) {
	archived := func() *filters.Filter {
		return filters.NewFilter("archived").Query[tenantProject](func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query
		})
	}
	featured := filters.NewFilter("featured").BaseQuery[tenantProject](func(_ context.Context, query *model.Builder[tenantProject], _ map[string]any) *model.Builder[tenantProject] {
		return query
	})
	projects := filament.NewResource[project]().List(filament.NewRecordList().Filters([]filament.ListFilter{archived()}))
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Query[project](model.Query[project]()).Filters([]filament.ListFilter{featured})
	err := startupError(filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{table})))
	want := wantStartupError(
		`panel "admin", resource "projects": the "archived" filter's query must use the list's filament_test.project model`,
		`panel "admin", page "edit", component "table": filament: the "featured" filter's query must use the list's filament_test.project model`,
	)
	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}

	// Filters a callback returns can only be checked when the list resolves.
	projects = filament.NewResource[project]().List(filament.NewRecordList().Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
		return []filament.ListFilter{archived()}, nil
	}))
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 1})
	if _, err := projects.Paginate(client.Context()); err == nil || err.Error() != `filament: the "archived" filter's query must use the list's filament_test.project model` {
		t.Fatalf("got %v, want the model mismatch before applying a filter", err)
	}
}
