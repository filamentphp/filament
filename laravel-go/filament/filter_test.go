package filament_test

import (
	"context"
	"errors"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"github.com/google/go-cmp/cmp/cmpopts"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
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
	defaults := 0
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).Filters([]filament.ListFilter{
		filters.NewFilter("activeOnly").Toggle().Checkbox().Default(true).Indicator(filters.NewIndicator("Enabled").Color(filament.ColorSuccess)).
			ModifyFormFieldUsing(func(context.Context, filament.Field) (filament.Field, error) { return nil, nil }),
		filters.NewFilter("cost").Form([]filament.Component{schemas.NewSection("Range").Schema([]filament.Component{
			forms.NewTextInput("from").Integer().Default("30"),
			forms.NewSelect("status").Options([][2]string{{"open", "Open"}}),
		})}),
		filters.NewTextFilter("name").Default("Oak").WithoutDefault(),
		filters.NewSelectFilter("status").Default(1).WithoutDefault().
			Options([]forms.SelectOption{forms.NewSelectOption(0, "Open"), forms.NewSelectOption(1, "Closed")}).
			Default(func(context.Context) (int, error) {
				defaults++

				return 0, nil
			}),
	}).Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		received = options.Filters
		return nil, nil
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.filters.0.type", "checkbox").AssertProp("page.schema.0.props.filters.0.props.label", "Active only").
		AssertProp("page.schema.0.props.filterForms.cost.0.type", "section").
		AssertProp("page.schema.0.props.appliedFilters.status", "0").AssertPropMissing("page.schema.0.props.appliedFilters.name").
		AssertProp("page.schema.0.props.appliedFilters.activeOnly", true).AssertProp("page.schema.0.props.appliedFilters.cost.from", 30).AssertProp("page.schema.0.props.filterIndicators.0.color", "success")
	// Without filters, as after a reset, the table restores its defaults.
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{}, nil)).AssertOK().
		AssertJSONPath("result.appliedFilters.activeOnly", true).AssertJSONPath("result.appliedFilters.cost.from", 30).AssertJSONPath("result.appliedFilters.status", "0")
	if received["activeOnly"] != true || received["cost"].(map[string]any)["from"] != int64(30) || received["status"] != 0 {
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
	if defaults != 2 {
		t.Fatalf("got %d default calls, want only initial load and reset", defaults)
	}
}

func TestFilterResetDiscardsOnlyNamedInputsBeforeValidation(t *testing.T) {
	var received map[string]any
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
		Filters([]filament.ListFilter{
			filters.NewTextFilter("name").Default("Oak"),
			filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}).Default("open"),
			filters.NewFilter("activeOnly").Default(true),
			filters.NewFilter("featured"),
			filters.NewFilter("cost").Form([]filament.Component{forms.NewTextInput("from").Integer().Default("30")}),
		}).Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		received = options.Filters

		return nil, nil
	}))
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{
		"filters":      map[string]any{"name": "Ash", "status": "closed", "featured": true, "cost": "invalid"},
		"resetFilters": []string{"name", "featured", "cost"},
	}, nil)).AssertOK().AssertJSONCount("result.appliedFilters", 3).
		AssertJSONPath("result.appliedFilters.name", "Oak").AssertJSONPath("result.appliedFilters.status", "closed").
		AssertJSONPath("result.appliedFilters.cost.from", 30)
	assertJSONEqual(t, received, map[string]any{"name": "Oak", "status": "closed", "cost": map[string]any{"from": 30}})
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{
		"filters":      map[string]any{"status": "invalid", "activeOnly": false},
		"resetFilters": []string{"status", "activeOnly"},
	}, nil)).AssertOK().AssertJSONPath("result.appliedFilters", map[string]any{"status": "open", "activeOnly": true})
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{
		"filters":      map[string]any{"status": "invalid"},
		"resetFilters": []string{"name"},
	}, nil)).AssertInvalid("arguments.filters.status")
	for _, invalid := range []any{"status", map[string]any{"name": true}, []any{"status", 1}, []any{nil}} {
		client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{}, "resetFilters": invalid}, nil)).AssertInvalid("arguments.resetFilters")
	}
}

func TestFilterUnavailableSelectDefaultsAreSkippedButSubmittedValuesAreChecked(t *testing.T) {
	choices := []forms.SelectOption{{Value: "open", Label: "Open", Disabled: true}}
	var received map[string]any
	var optionsError error
	defaults, loads := 0, 0
	status := filters.NewSelectFilter("status").Default(func(context.Context) (string, error) {
		defaults++

		return "open", nil
	}).Options(func(context.Context) ([]forms.SelectOption, error) {
		loads++

		return choices, optionsError
	})
	client := newPage(t, tables.NewTable().Columns(tables.NewTextColumn("status")).Filters([]filament.ListFilter{status}).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			received = options.Filters

			return nil, nil
		}))
	client.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.appliedFilters", 0).AssertProp("page.schema.0.props.filters.0.props.name", "status")
	if len(received) != 0 {
		t.Fatalf("got %v, want no disabled default", received)
	}
	choices = []forms.SelectOption{forms.NewSelectOption("closed", "Closed")}
	reset := call("table", "getRecords", nil, nil)
	client.PostJSON(methodsURL, reset).AssertOK().AssertJSONCount("result.appliedFilters", 0)
	if len(received) != 0 {
		t.Fatalf("got %v, want no unavailable default", received)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"status": "open"}}, nil)).AssertInvalid("arguments.filters.status")
	choices = append(choices, forms.NewSelectOption("open", "Open"))
	client.PostJSON(methodsURL, reset).AssertOK().AssertJSONPath("result.appliedFilters.status", "open")
	if defaults != 3 || loads != 4 {
		t.Fatalf("got %d default and %d option calls, want three defaults and one option call per read", defaults, loads)
	}
	optionsError = errors.New("could not load options")
	client.PostJSON(methodsURL, reset).AssertServerError()
}

func TestFilterDefaultsUseTheTableComparisonButDoNotFilterTheListOrAPI(t *testing.T) {
	name := filters.NewTextFilter("name").Default(func(context.Context) (string, error) { return "oak", nil })
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status"))).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			&projectNameFilter{name},
			filters.NewSelectFilter("status").Default(shipped).Options(forms.SelectOptions(shipped, awaitingPickup)),
		})).
		API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	for _, row := range []project{{ID: 1, Name: "Oak", Status: "sent"}, {ID: 2, Name: "Ash", Status: "sent"}, {ID: 3, Name: "Oak", Status: "pending"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	filamenttest.Page(t, client, editPage).
		AssertCountTableRecords(1).AssertCanSeeTableRecords(1).
		RemoveTableFilter("name").AssertCanSeeTableRecords(1, 2).AssertCanNotSeeTableRecords(3).
		RemoveTableFilter("status").AssertCountTableRecords(3).
		ResetTableFilters().AssertCountTableRecords(1).AssertCanSeeTableRecords(1)
	client.Get("/api/admin/projects").AssertOK().AssertJSONPath("meta.total", 3)
	page, err := projects.Paginate(client.Context())
	if err != nil || recordTotal(t, page) != 3 {
		t.Fatalf("got %v, %v, want three projects", page, err)
	}
}

func TestFilterSettingsResolveOnEachReadAndCountHiddenIndicators(t *testing.T) {
	layout := filament.FiltersLayoutAboveContent
	var calls []string
	setting := func(ctx *filament.Context, name string) {
		if ctx.PanelID() != "admin" || ctx.Get("setting") != nil {
			t.Fatal("expected an isolated context for the admin panel")
		}
		ctx.Set("setting", name)
		calls = append(calls, name)
	}
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		FiltersLayout(filament.FiltersLayoutModal).
		FiltersLayout(func(ctx *filament.Context) (filament.FiltersLayout, error) {
			setting(ctx, "layout")

			return layout, nil
		}).
		Filters([]filament.ListFilter{filters.NewFilter("featured").Default(true).
			IndicateUsing(func(context.Context, map[string]any) ([]*filters.Indicator, error) {
				return []*filters.Indicator{filters.NewIndicator("Featured"), filters.NewIndicator("Recommended")}, nil
			})}).
		FiltersFormColumns(3).FiltersFormColumns(func(ctx *filament.Context) (filament.Columns, error) {
		setting(ctx, "columns")

		return filament.Columns{"md": 2, "xl": 3}, nil
	}).
		DeferFilters(func(ctx *filament.Context) (bool, error) {
			setting(ctx, "defer")

			return false, nil
		}).
		HiddenFilterIndicators(func(ctx *filament.Context) (bool, error) {
			setting(ctx, "hidden")

			return true, nil
		}).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	client := newPage(t, table)
	read := call("table", "getRecords", nil, nil)
	client.PostJSON(methodsURL, read).AssertOK().
		AssertJSONPath("result.filtersLayout", "above_content").AssertJSONPath("result.filtersFormColumns", filament.Columns{"md": 2, "xl": 3}).
		AssertJSONPath("result.deferredFilters", false).AssertJSONPath("result.hiddenFilterIndicators", true).
		AssertJSONPath("result.filterIndicatorCounts.featured", 2).
		AssertJSONPath("result.appliedFilters.featured", true).AssertJSONMissingPath("result.filterIndicators")
	slices.Sort(calls)
	if !slices.Equal(calls, []string{"columns", "defer", "hidden", "layout"}) {
		t.Fatalf("got %v, want one call per setting", calls)
	}
	layout = filament.FiltersLayoutHidden
	table.WithoutFiltersFormColumns().DeferFilters(true).HiddenFilterIndicators(false)
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.filtersLayout", "hidden").
		AssertJSONMissingPath("result.filtersFormColumns").AssertJSONMissingPath("result.deferredFilters").
		AssertJSONMissingPath("result.hiddenFilterIndicators").AssertJSONPath("result.filterIndicators.0.label", "Featured")
	for _, placement := range []filament.FiltersLayout{
		filament.FiltersLayoutModal, filament.FiltersLayoutBeforeContent, filament.FiltersLayoutBeforeContentCollapsible,
		filament.FiltersLayoutAfterContent, filament.FiltersLayoutAfterContentCollapsible,
		filament.FiltersLayoutAboveContent, filament.FiltersLayoutAboveContentCollapsible, filament.FiltersLayoutBelowContent,
	} {
		layout = placement
		client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.filtersLayout", layout).AssertJSONMissingPath("result.filtersFormColumns")
	}
	table.FiltersFormColumns(func(*filament.Context) (int, error) { return 1, nil })
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.filtersFormColumns", filament.Columns{"lg": 1})
	table.FiltersFormColumns(func(*filament.Context) (filament.Columns, error) { return nil, nil })
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.filtersFormColumns")
	table.FiltersFormColumns(filament.Columns{"md": 2})
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.filtersFormColumns", filament.Columns{"md": 2})
	table.WithoutFiltersLayout().FiltersFormColumns(3)
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.filtersLayout").AssertJSONPath("result.filtersFormColumns", filament.Columns{"lg": 3})
}

func TestFilterPlacementsKeepNamedFiltersSeparateFromTheRemainder(t *testing.T) {
	unused := func(*filament.Action) { t.Fatal("unexpected trigger customization") }
	label := "Category"
	category := tables.NewFilters("category").Modal().Dropdown().TriggerAction(unused).
		TriggerAction(func(ctx *filament.Context, action *filament.Action) (*filament.Action, error) {
			if ctx.Get("setting") != nil {
				t.Fatal("expected an isolated context")
			}

			return action.Label(label).URL("/other"), nil
		})
	remaining := tables.NewFilters().Dropdown().Modal().Columns(filament.Columns{"md": 2, "lg": 3}).Columns(1).
		TriggerAction(func(action *filament.Action) *filament.Action {
			return action.Label("More").Modal(schemas.NewModal().SlideOver(true))
		})
	table := tables.NewTable().Columns(tables.NewTextColumn("status"), tables.NewTextColumn("category"), tables.NewTextColumn("country")).
		Filters([]filament.ListFilter{filters.NewTextFilter("status"), filters.NewTextFilter("category"), filters.NewTextFilter("country")}).
		FiltersTriggerAction(func(ctx *filament.Context, action *filament.Action) (*filament.Action, error) {
			ctx.Set("setting", "table")

			return action.Button().Label("Refine"), nil
		}).Header(filament.NewSchema(
		tables.NewFilters("status").Columns(1).Modal().WithoutLayout().TriggerAction(unused),
		tables.NewToolbar(category, remaining),
	)).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	client := newPage(t, table)
	const header = "page.schema.0.schema.1.schema."
	const toolbar = header + "1.schema."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.filtersTriggerAction.props.label", "Refine").
		AssertProp(header+"0.type", "table-filters").AssertProp(header+"0.props", map[string]any{"names": []string{"status"}, "columns": filament.Columns{"lg": 1}}).
		AssertProp(toolbar+"0.props.names", []string{"category"}).AssertProp(toolbar+"0.props.layout", "dropdown").
		AssertProp(toolbar+"0.props.triggerAction.props.trigger", "button").AssertProp(toolbar+"0.props.triggerAction.props.label", "Category").
		AssertPropMissing(toolbar+"0.props.triggerAction.props.url").AssertPropMissing(toolbar+"0.props.triggerAction.modal").
		AssertPropMissing(toolbar+"1.props.names").AssertProp(toolbar+"1.props.layout", "modal").
		AssertProp(toolbar+"1.props.columns", filament.Columns{"md": 2, "lg": 1}).
		AssertProp(toolbar+"1.props.triggerAction.modal.props.heading", "More").AssertProp(toolbar+"1.props.triggerAction.modal.props.slideOver", true)
	label = "Categories"
	remaining.WithoutTriggerAction().WithoutColumns()
	const refreshed = "result.layoutSlots.0.schema.1.schema."
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath(refreshed+"0.props.triggerAction.props.label", "Categories").
		AssertJSONMissingPath(refreshed + "1.props.triggerAction").AssertJSONMissingPath(refreshed + "1.props.columns")
}

func TestFiltersTriggerActionCustomizesTheButtonAndModalWithoutReplacingTheFilters(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		Filters([]filament.ListFilter{filters.NewTextFilter("name")}).FiltersLayout(filament.FiltersLayoutModal).
		FiltersTriggerAction(func(action *filament.Action) {
			action.Button().Label("Refine").Modal(schemas.NewModal().SlideOver(true)).
				ExtraAttributes(map[string]string{"data-testid": "refine"}).URL("/other").KeyBindings("alt+f")
		}).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	client := newPage(t, table)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.filtersTriggerAction.props.label", "Refine")
	read := call("table", "getRecords", nil, nil)
	client.PostJSON(methodsURL, read).AssertOK().
		AssertJSONPath("result.filtersTriggerAction.props.trigger", "button").
		AssertJSONPath("result.filtersTriggerAction.props.label", "Refine").
		AssertJSONPath("result.filtersTriggerAction.props.icon", "tables::actions.filter").
		AssertJSONPath("result.filtersTriggerAction.props.color", "gray").
		AssertJSONPath("result.filtersTriggerAction.props.extraAttributes.data-testid", "refine").
		AssertJSONMissingPath("result.filtersTriggerAction.props.url").AssertJSONMissingPath("result.filtersTriggerAction.props.keyBindings").
		AssertJSONMissingPath("result.filtersTriggerAction.props.actionName").AssertJSONMissingPath("result.filtersTriggerAction.props.surface").
		AssertJSONPath("result.filtersTriggerAction.modal.props.heading", "Refine").
		AssertJSONPath("result.filtersTriggerAction.modal.props.slideOver", true).
		AssertJSONMissingPath("result.filtersTriggerAction.modal.content").AssertJSONPath("result.filters.0.props.name", "name")
	table.WithoutFiltersTriggerAction()
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.filtersTriggerAction")
}

func TestFiltersTriggerActionResolvesOnlyForAvailableFiltersAndKeepsExpressionsSeparate(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	calls := 0
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		FiltersTriggerAction(func(action *filament.Action) {
			calls++
			action.Disabled(filament.State("locked").IsTrue()).
				Modal(schemas.NewModal().SlideOver(filament.State("compact").IsTrue()))
		}).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("edit").Content(filament.NewSchema(table))))
	read := call("table", "getRecords", nil, nil)
	client.WithHeader("X-Locale", "en").PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.filtersTriggerAction")
	table.Filters([]filament.ListFilter{filters.NewFilter("cost").Form([]filament.Component{forms.NewTextInput("from")})})
	for language, label := range map[string]string{"en": "Filters", "ar": "عوامل التصفية"} {
		client.WithHeader("X-Locale", language).PostJSON(methodsURL, read).AssertOK().
			AssertJSONPath("result.filtersTriggerAction.props.label", label).
			AssertJSONPath("result.filtersTriggerAction.props.trigger", "iconButton").
			AssertJSONPath("result.filtersTriggerAction.expressions.disabled.eq.0.state", "locked").
			AssertJSONPath("result.filtersTriggerAction.modal.expressions.slideOver.eq.0.state", "compact")
	}
	if calls != 2 {
		t.Fatalf("got %d trigger callbacks, want one per read with filters", calls)
	}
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

func TestSelectFilterMultipleMatchesAnyChosenOptionAndRejectsOtherShapes(t *testing.T) {
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status"))).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			filters.NewSelectFilter("status").Multiple(true).Options([][2]string{{"open", "Open"}, {"closed", "Closed"}, {"draft", "Draft"}}),
		})).
		API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	for _, row := range []project{{ID: 11, Name: "Oak", Status: "open"}, {ID: 12, Name: "Ash", Status: "closed"}, {ID: 13, Name: "Elm", Status: "draft"}, {ID: 14, Name: "Fir", Status: "open"}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	read := func(status any) *webtest.Response {
		return client.PostJSON(methodsURL, call("projects", "getRecords", map[string]any{"filters": map[string]any{"status": status}}, nil))
	}
	response := read([]string{"open", "closed", "open"}).AssertOK().
		AssertJSONPath("result.appliedFilters.status", []any{"open", "closed", "open"}).
		AssertJSONPath("result.filters.0.props.multiple", true).AssertJSONPath("result.filters.0.props.placeholder", "All")
	assertRecordKeys(t, response, "11", "12", "14")
	for _, invalid := range []any{[]string{"open", "archived"}, "open", []string{}, []any{[]string{"open"}}} {
		read(invalid).AssertInvalid("arguments.filters.status")
	}

	const path = "/api/admin/projects"
	client.Get(path+"?filter[status][]=open&filter[status][]=closed").AssertOK().AssertJSONPath("meta.total", 3)
	client.Get(path+"?filter[status][]=draft").AssertOK().AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.id", "13")
	for _, query := range []string{"filter[status]=open", "filter[status][]=archived", "filter[status][]=open&filter[status]=closed"} {
		client.Get(path + "?" + query).AssertStatus(400).AssertExactJSON(invalidSelectionDocument("filter[status]"))
	}
	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertJSONEqual(t, openAPIObject(parameters, "filter[status][]"), map[string]any{
		"type": "array", "items": map[string]any{"type": "string", "enum": []any{"open", "closed", "draft"}},
	})
}

func TestSelectFilterRelationshipMatchesAuthorizedRelatedRecordsAndRecordsWithoutOne(t *testing.T) {
	author := filters.NewSelectFilter("author").Multiple(true).
		Relationship[choicePost, choiceUser]("author", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceUser) error { return auth.Allow(record.Allowed) }).
		EmptyRelationshipOption(true)
	tags := filters.NewSelectFilter("tags").Relationship[choicePost, choiceTag]("tags", "name").
		AuthorizeOptionUsing(func(*filament.Context, *choiceTag) error { return nil })
	posts := filament.NewResource[choicePost]().Slug("posts").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("title")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("title"))).
		List(filament.NewRecordList().Filters([]filament.ListFilter{author, tags})).
		API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(posts).Pages(filament.NewPage("edit").Content(filament.NewSchema(posts.GetTable())))).ActingAs(&projectUser{ID: 1})
	seedChoicePosts(t, client)
	read := func(filters map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("posts", "getRecords", map[string]any{"filters": filters}, nil))
	}

	response := read(map[string]any{"author": []string{"2", "__empty"}}).AssertOK().
		AssertJSONPath("result.filters.0.props.optionLabels", map[string]any{"2": "Globex", "__empty": "None"}).
		AssertJSONPath("result.filters.0.props.searchesPages", true)
	assertRecordKeys(t, response, "12", "14")
	assertRecordKeys(t, read(map[string]any{"author": []string{"1"}}).AssertOK(), "11")
	assertRecordKeys(t, read(map[string]any{"author": []string{"__empty"}}).AssertOK(), "14")
	assertRecordKeys(t, read(map[string]any{"tags": "1"}).AssertOK(), "11", "14")
	assertRecordKeys(t, read(map[string]any{"author": []string{"1", "2"}, "tags": "2"}).AssertOK(), "12")
	for _, invalid := range []map[string]any{{"author": []string{"3"}}, {"author": "1"}, {"tags": []string{"1"}}, {"tags": "__empty"}, {"tags": "9"}} {
		read(invalid).AssertStatus(422)
	}

	const path = "/api/admin/posts"
	client.Get(path+"?filter[author][]=1&filter[author][]=__empty").AssertOK().AssertJSONPath("meta.total", 2).
		AssertJSONPath("data.0.id", "11").AssertJSONPath("data.1.id", "14")
	client.Get(path + "?filter[author][]=3").AssertStatus(400).AssertExactJSON(invalidSelectionDocument("filter[author]"))
	client.Get(path+"?filter[tags]=2").AssertOK().AssertJSONPath("meta.total", 1)
	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertJSONEqual(t, openAPIObject(parameters, "filter[author][]"), map[string]any{"type": "array", "items": map[string]any{"type": "string"}})
	assertJSONEqual(t, openAPIObject(parameters, "filter[tags]"), map[string]any{"type": "string"})
}

func TestSelectFilterRelationshipSearchesAndPagesAuthorizedOptionsThroughTheTable(t *testing.T) {
	type page struct {
		search  any
		page    int
		labels  []string
		hasMore bool
	}
	author := func() *filters.SelectFilter {
		return filters.NewSelectFilter("author").Relationship[choicePost, choiceUser]("author", "name").
			AuthorizeOptionUsing(func(_ *filament.Context, record *choiceUser) error { return auth.Allow(record.Allowed) }).
			EmptyRelationshipOption(true).Searchable(true).OptionsLimit(2)
	}
	for _, test := range []struct {
		name   string
		filter *filters.SelectFilter
		pages  []page
	}{
		{"searched", author().EmptyRelationshipOptionLabel("No author"), []page{
			{nil, 1, nil, false}, {"au", 1, []string{"No author"}, false}, {"o", 1, []string{"No author", "Globex"}, false}, {"ME", 1, []string{"Acme"}, false},
		}},
		{"preloaded", author().Preload(true).OptionsLimit(1), []page{
			{nil, 1, []string{"None"}, true}, {nil, 2, []string{"Acme"}, true}, {nil, 3, []string{"Globex"}, false},
		}},
	} {
		// Each case gets its own app and database transaction, so seeding the same rows doesn't wait on the other's locks.
		t.Run(test.name, func(t *testing.T) {
			table := tables.NewTable().Query[choicePost](model.Query[choicePost]()).Key("posts").Columns(tables.NewTextColumn("title")).
				Filters([]filament.ListFilter{test.filter, filters.NewSelectFilter("title").Options([][2]string{{"Oak", "Oak"}})})
			client := newPage(t, table).ActingAs(&projectUser{ID: 1})
			seedChoicePosts(t, client)
			search := func(filter string, search any, page int) *webtest.Response {
				return client.PostJSON(methodsURL, call("posts", "searchTableFilterOptions", map[string]any{
					"filter": filter, "method": "optionsPage", "arguments": map[string]any{"search": search, "page": page},
				}, nil))
			}
			for _, want := range test.pages {
				result := search("author", want.search, want.page).AssertOK().JSON[struct {
					Result struct {
						Options []struct {
							Label string `json:"label"`
						} `json:"options"`
						HasMore bool `json:"hasMore"`
					} `json:"result"`
				}]()
				var labels []string
				for _, option := range result.Result.Options {
					labels = append(labels, option.Label)
				}
				if diff := gocmp.Diff(want.labels, labels, cmpopts.EquateEmpty()); diff != "" || result.Result.HasMore != want.hasMore {
					t.Errorf("search %v, page %d (-want +got):\n%s\ngot has more %v, want %v", want.search, want.page, diff, result.Result.HasMore, want.hasMore)
				}
			}
			search("title", nil, 1).AssertNotFound()
			search("missing", nil, 1).AssertNotFound()
		})
	}
}

func seedChoicePosts(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	ctx := client.Context()
	for table, rows := range map[string][]db.Values{
		"choice_users": {{"id": 1, "name": "Acme", "email": "a@example.com", "allowed": true}, {"id": 2, "name": "Globex", "email": "g@example.com", "allowed": true}, {"id": 3, "name": "Initech", "email": "i@example.com", "allowed": false}},
		"choice_tags":  {{"id": 1, "name": "Urgent", "allowed": true, "active": true}, {"id": 2, "name": "Internal", "allowed": true, "active": true}},
		"choice_posts": {{"id": 11, "title": "Oak", "author_id": 1}, {"id": 12, "title": "Ash", "author_id": 2}, {"id": 13, "title": "Elm", "author_id": 3}, {"id": 14, "title": "Fir", "author_id": nil}},
		"choice_links": {{"post_id": 11, "tag_id": 1}, {"post_id": 12, "tag_id": 2}, {"post_id": 14, "tag_id": 1}},
	} {
		if err := db.Table(table).Insert(ctx, rows...); err != nil {
			t.Fatal(err)
		}
	}
}

// assertRecordKeys checks the keys of a table read's records, in order.
func assertRecordKeys(t *testing.T, response *webtest.Response, want ...string) {
	t.Helper()
	result := response.JSON[struct {
		Result struct {
			Records []struct {
				Key string `json:"key"`
			} `json:"records"`
		} `json:"result"`
	}]()
	var got []string
	for _, record := range result.Result.Records {
		got = append(got, record.Key)
	}
	if diff := gocmp.Diff(want, got, cmpopts.EquateEmpty()); diff != "" {
		t.Errorf("record keys (-want +got):\n%s", diff)
	}
}
