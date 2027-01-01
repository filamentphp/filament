package filament_test

import (
	"context"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
)

func TestSourceResourceRestrictsNamedListsBeforePagination(t *testing.T) {
	var calls []filament.DataSourceOptions
	source := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).
		List(filament.NewRecordList().Searchable("name").Paginated(1, 2)).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			calls = append(calls, options)

			return []filament.Record{
				{Key: "hidden"},
				{Key: "007", Attributes: map[string]any{"name": "Japan", "population": 123, "private": true}},
				{Key: 0, Attributes: map[string]any{"name": "Canada"}},
			}, nil
		})
	countries := filament.NewResourceFromSource(source).
		AuthorizeRecordUsing(func(_ context.Context, row *filament.Record) error { return auth.Allow(row.Key != "hidden") }).
		Lists(map[string]*filament.RecordList{"compact": filament.NewRecordList().Paginated(1).Only("name")}).
		DataSource(filament.NewDataSource().Lists("compact")).API(filament.NewAPI().Lists("compact"))
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(countries).OpenAPI(true)).ActingAs(&apiCaller{ID: 2})
	client.Get("/api/staff/openapi.json").AssertOK()
	client.PostJSON("/staff/_data/countries", map[string]any{"list": "compact", "perPage": 2}).AssertStatus(422)
	client.PostJSON("/staff/_data/countries", map[string]any{"sort": "region"}).AssertStatus(422)
	if _, err := filament.NewResourceFromSource(source).List(filament.NewRecordList().Paginated(10)).Paginate(client.Context()); err == nil || len(calls) != 0 {
		t.Fatalf("unsupported selections reached the source: %v, %v", calls, err)
	}
	client.PostJSON("/staff/_data/countries", map[string]any{"list": "compact", "search": " Japan "}).AssertOK().
		AssertJSONPath("records.0.key", "007").AssertJSONPath("records.0.attributes", map[string]any{"name": "Japan"}).AssertJSONPath("total", 2)
	if len(calls) != 1 || calls[0].List != "compact" || calls[0].ListOptions.Search == nil || *calls[0].ListOptions.Search != "Japan" {
		t.Fatalf("got %v", calls)
	}
	client.Get("/api/staff/countries/007").AssertOK().AssertJSONPath("data.id", "007").AssertJSONPath("data.attributes", map[string]any{"name": "Japan"})
	client.Get("/api/staff/countries/hidden").AssertNotFound()
	client.PostJSON("/staff/_data/countries", map[string]any{"key": "0"}).AssertOK().AssertJSONPath("record.attributes.name", "Canada")
}

func TestSourceDefaultListLimitsEveryResourceListBeforeTheProviderRuns(t *testing.T) {
	var loads int
	source := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).
		List(filament.NewRecordList().Paginated(1, 2)).
		DefaultList(func(_ context.Context, list *filament.RecordList) (*filament.RecordList, error) {
			return list.Only("name").Paginated(1), nil
		}).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			loads++
			if options.PerPage != 1 {
				t.Fatalf("got %d records per page, want 1", options.PerPage)
			}

			return []filament.Record{{Key: "007", Attributes: map[string]any{"name": "Japan", "population": 123}}}, nil
		})
	resource := filament.NewResourceFromSource(source).
		Lists(map[string]*filament.RecordList{"compact": filament.NewRecordList()}).
		DataSource(filament.NewDataSource().Lists("compact")).API(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource)).ActingAs(&apiCaller{ID: 1})
	const path = "/staff/_data/countries"
	client.PostJSON(path, map[string]any{"perPage": 2}).AssertStatus(422)
	client.PostJSON(path, map[string]any{"list": "compact", "attributes": []string{"population"}}).AssertStatus(422)
	for _, list := range []*filament.RecordList{filament.NewRecordList().Only("population"), filament.NewRecordList().Paginated(2)} {
		if _, err := filament.NewResourceFromSource(source).List(list).Paginate(client.Context()); err == nil || loads != 0 {
			t.Fatalf("widened list: got %d reads, %v", loads, err)
		}
	}
	client.Get("/api/staff/countries").AssertOK().AssertJSONPath("data.0.attributes", map[string]any{"name": "Japan"})
	client.PostJSON(path, map[string]any{"list": "compact"}).AssertOK().AssertJSONPath("records.0.attributes", map[string]any{"name": "Japan"})
}

func TestSourceResourceAttributeSelectionRetainsTheCasesAndRejectsUnknownNames(t *testing.T) {
	var loads int
	source := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
			loads++
			return []filament.Record{{Key: "007", Attributes: map[string]any{"name": "Japan", "population": 123, "private": true}}}, nil
		})
	resource := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("population"),
	}).DataSource(true).API(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource)).ActingAs(&apiCaller{ID: 2})
	invalid := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{filament.NewAttribute("private")})
	if _, err := invalid.Paginate(client.Context()); err == nil || loads != 0 {
		t.Fatalf("unknown attribute: got %d reads, %v", loads, err)
	}
	client.Get("/api/staff/countries/007").AssertOK().AssertJSONPath("data.attributes", map[string]any{"name": "Japan"})
	client.PostJSON("/staff/_data/countries", map[string]any{}).AssertOK().AssertJSONPath("records.0.attributes", map[string]any{"name": "Japan"})
}

func TestSourceResourceAttributesCanRestrictButNotAddSortingAndSearch(t *testing.T) {
	source := filament.NewDataSource().Name("orders").Attributes([]filament.HasAttribute{orderTotal, orderState, orderCountry}).
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
			t.Fatal("an unsupported selection reached the provider")

			return nil, nil
		})
	resource := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("total").Sortable(false),
		filament.NewAttribute("status").Searchable(false),
		filament.NewAttribute("country").Sortable(true).Searchable(true),
	}).DataSource(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource)).ActingAs(&apiCaller{ID: 1})
	for _, input := range []map[string]any{{"sort": "total"}, {"sort": "country"}, {"search": "Japan"}} {
		client.PostJSON("/staff/_data/orders", input).AssertStatus(422)
	}
}

func TestSourceSortsRestrictedForOneCallerDoNotDisableListingOrDiscovery(t *testing.T) {
	var sorts []string
	source := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).
		List(filament.NewRecordList().Sorts("name")).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			sorts = append(sorts, options.Sort)
			return []filament.Record{{Key: "jp", Attributes: map[string]any{"name": "Japan"}}}, nil
		})
	resource := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name").Sortable(func(ctx context.Context) (bool, error) { return !isAuditor(ctx), nil }),
	}).API(true).DataSource(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource).OpenAPI(true)).ActingAs(&apiCaller{ID: 2})
	client.Get("/api/staff/openapi.json").AssertOK().AssertDontSee("-name")
	client.Get("/api/staff/countries").AssertOK().AssertJSONPath("data.0.attributes.name", "Japan")
	client.Get("/api/staff/countries?sort=name").AssertStatus(400)
	client.PostJSON("/staff/_data/countries", map[string]any{"sort": "name"}).AssertStatus(422)
	if _, err := filament.NewResourceFromSource(source).List(filament.NewRecordList().Sorts("region")).Paginate(client.Context()); err == nil {
		t.Fatal("accepted an unsupported consumer sort")
	}
	noSorting := filament.NewResourceFromSource(source).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(false)}).
		Lists(map[string]*filament.RecordList{"compact": filament.NewRecordList().Sorts("name")})
	if _, err := noSorting.Paginate(client.Context(), filament.ListOptions{List: "compact"}); err == nil {
		t.Fatal("a named list restored a sort disabled on the resource")
	}
	client.ActingAs(&apiCaller{ID: 1}).Get("/api/staff/countries?sort=name").AssertOK()
	assertJSONEqual(t, sorts, []string{"", "name"})
}

type sourceInvoiceAttribute string

func (attribute sourceInvoiceAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(attribute)).Sortable(true)
}

func TestSourceListChoicesAreLimitedToTheCasesSelectedByTheResource(t *testing.T) {
	var searches [][]string
	source := filament.NewDataSource().Name("invoices").
		Attributes([]filament.HasAttribute{sourceInvoiceAttribute("number"), sourceInvoiceAttribute("notes")}).
		List(filament.NewRecordList().Sorts("number", "notes").Searchable("number", "notes").
			IndividuallySearchable("number", "notes").Groups([]string{"number", "notes"}).
			Filters([]filament.ListFilter{filters.NewSelectFilter("notes").Options([][2]string{{"private", "Private"}})})).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			searches = append(searches, options.SearchColumns)

			return []filament.Record{{Key: 1, Attributes: map[string]any{"number": "A1", "notes": "private"}}}, nil
		})
	resource := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{filament.NewAttribute("number")}).API(true).DataSource(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource).OpenAPI(true)).ActingAs(&apiCaller{ID: 1})
	client.Get("/api/staff/openapi.json").AssertOK().AssertDontSee("notes")
	client.Get("/api/staff/invoices").AssertOK().AssertJSONPath("data.0.attributes", map[string]any{"number": "A1"})
	client.PostJSON("/staff/_data/invoices", map[string]any{"sort": "number", "search": "A1"}).AssertOK().AssertDontSee("private")
	for _, input := range []map[string]any{
		{"sort": "notes"},
		{"grouping": "notes"},
		{"filters": map[string]any{"notes": "private"}},
		{"columnSearches": map[string]any{"notes": "private"}},
		{"attributes": []string{"notes"}},
	} {
		client.PostJSON("/staff/_data/invoices", input).AssertStatus(422)
	}
	assertJSONEqual(t, searches, [][]string{nil, {"number"}})
}

func TestSourceNamedSortCannotRestoreAnOmittedCase(t *testing.T) {
	var sorts []string
	source := filament.NewDataSource().Name("invoices").
		Attributes([]filament.HasAttribute{sourceInvoiceAttribute("number"), sourceInvoiceAttribute("notes")}).
		List(filament.NewRecordList().Sort("notes").Sort("priority").Sorts("number", "notes", "priority")).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			sorts = append(sorts, options.Sort)
			return nil, nil
		})
	resource := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{filament.NewAttribute("number")}).API(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource).OpenAPI(true)).ActingAs(&apiCaller{ID: 1})
	client.Get("/api/staff/openapi.json").AssertOK().AssertSee("priority").AssertDontSee("notes")
	client.Get("/api/staff/invoices?sort=notes").AssertStatus(400)
	client.Get("/api/staff/invoices?sort=priority").AssertOK()
	assertJSONEqual(t, sorts, []string{"priority"})
}

func TestSourceInspectionRespectsProviderListLimitsWithoutRunningCallbacks(t *testing.T) {
	provider := func(name string) *filament.DataSource {
		return filament.NewDataSource().Name(name).Attributes(dataCountryAttributes).
			List(filament.NewRecordList().Only("name", "region")).
			Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
				panic("loaded records")
			})
	}
	resource := func(source *filament.DataSource) *filament.Resource[filament.Record] {
		return filament.NewResourceFromSource(source).Lists(map[string]*filament.RecordList{"compact": filament.NewRecordList()}).
			DataSource(filament.NewDataSource().Lists("compact")).API(filament.NewAPI().Lists("compact"))
	}
	panel := filament.NewPanel("staff").Pages().Resources(
		resource(provider("fixed").DefaultList(filament.NewRecordList().Only("name"))),
		resource(provider("dynamic").DefaultList(func(context.Context, *filament.RecordList) (*filament.RecordList, error) {
			panic("ran provider modifier")
		})),
	)
	facts, err := panel.Inspect().Facts(newClient(t, panel).Context())
	if err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{"list.api", "list.data", "lists.compact.api", "lists.compact.data"} {
		fixed := "resources.fixed.reads." + path
		dynamic := "resources.dynamic.reads." + path
		assertFacts(t, map[string]any{
			fixed + ".attributes.name.readable.state":     "none",
			fixed + ".attributes.region":                  nil,
			fixed + ".attributes.population":              nil,
			fixed + ".modifyList":                         nil,
			dynamic + ".attributes.region.readable.state": "none",
			dynamic + ".attributes.population":            nil,
			dynamic + ".modifyList.state":                 "dynamic",
		}, facts)
	}
}

func TestSourceResourceWithManualAttributesCannotReenableDisabledLists(t *testing.T) {
	source := filament.NewDataSource().Name("countries").DefaultList(false).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			if options.Keys == nil {
				t.Fatal("listed a lookup-only source")
			}

			return []filament.Record{{Key: "007", Attributes: map[string]any{"name": "Japan", "private": true}}}, nil
		})
	resource := filament.NewResourceFromSource(source).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		List(filament.NewRecordList()).Lists(map[string]*filament.RecordList{"compact": filament.NewRecordList()}).
		DataSource(filament.NewDataSource().Lists("compact")).API(filament.NewAPI().Lists("compact"))
	panel := filament.NewPanel("staff").Pages().Resources(resource).OpenAPI(true)
	client := newClient(t, panel).ActingAs(&apiCaller{ID: 1})
	for _, name := range []string{"", "compact"} {
		if _, err := resource.Paginate(client.Context(), filament.ListOptions{List: name}); err == nil {
			t.Fatalf("listed %q on a lookup-only source", name)
		}
	}
	client.PostJSON("/staff/_data/countries", map[string]any{}).AssertNotFound()
	client.PostJSON("/staff/_data/countries", map[string]any{"list": "compact"}).AssertNotFound()
	client.PostJSON("/staff/_data/countries", map[string]any{"key": "007"}).AssertOK().AssertJSONPath("record.attributes", map[string]any{"name": "Japan"})
	client.Get("/api/staff/countries").AssertNotFound()
	client.Get("/api/staff/countries/lists/compact").AssertNotFound()
	client.Get("/api/staff/openapi.json").AssertOK().AssertDontSee("compact")
	facts, err := panel.Inspect().Facts(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{"resources.countries.reads.list": nil, "resources.countries.reads.lists": nil, "resources.countries.reads.record.api.route": "GET /api/staff/countries/{key}"}, facts)
}

func TestSourceActionsValidateAndSaveWithoutRegisteringAResource(t *testing.T) {
	var events []string
	var row filament.Record
	source := filament.NewDataSource().Name("countries").
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			events = append(events, "read "+options.Keys[0])

			return []filament.Record{row}, nil
		}).
		CreateUsing(func(_ *filament.Context, data map[string]any) (filament.Record, error) {
			assertJSONEqual(t, data, map[string]any{"name": "New"})
			events = append(events, "create")
			row = filament.Record{Key: 0, Attributes: data}

			return row, nil
		}).
		UpdateUsing(func(_ *filament.Context, current *filament.Record, data map[string]any) (filament.Record, error) {
			events = append(events, "edit "+current.Attributes["name"].(string))
			row.Attributes = data

			return row, nil
		}).
		DeleteUsing(func(_ *filament.Context, current *filament.Record) error {
			events = append(events, "delete "+current.Attributes["name"].(string))

			return nil
		})
	ctx := newClient(t).ActingAs(&projectUser{ID: 7}).Context()
	schema := filament.NewSchema(forms.NewTextInput("title").Attribute("name").Required(true))
	previous := filament.NewDataSource().Name("previous").CreateUsing(func(*filament.Context, map[string]any) (filament.Record, error) {
		t.Fatal("called the previous provider")

		return filament.Record{}, nil
	})
	create := actions.NewCreateAction().Source(previous).Schema(schema)
	create.Source(source)
	edit := actions.NewEditAction().Source(source).Schema(schema)
	remove := actions.NewDeleteAction()
	remove.Source(source)
	if _, err := create.RunSourceCreate(ctx, nil); err == nil {
		t.Fatal("missing name passed validation")
	}
	created, err := create.RunSourceCreate(ctx, map[string]any{"title": "New", "private": true})
	if err != nil {
		t.Fatal(err)
	}
	saved, err := edit.RunSourceEdit(ctx, created.Key, map[string]any{"title": "Updated"})
	if err != nil {
		t.Fatal(err)
	}
	if deleted, err := remove.RunSourceDelete(ctx, saved.Key); err != nil || !deleted {
		t.Fatalf("delete: %v, %v", deleted, err)
	}
	assertJSONEqual(t, events, []string{"create", "read 0", "edit New", "read 0", "delete Updated"})
}

func TestSourceRecordWritesNeedAReaderAndCanBeRemovedIndependently(t *testing.T) {
	source := filament.NewDataSource().Name("countries").
		CreateUsing(func(*filament.Context, map[string]any) (filament.Record, error) { return filament.Record{}, nil }).
		UpdateUsing(func(*filament.Context, *filament.Record, map[string]any) (filament.Record, error) {
			return filament.Record{}, nil
		}).
		DeleteUsing(func(*filament.Context, *filament.Record) error { return nil })
	check := func(create, edit, remove bool) {
		t.Helper()
		resource := filament.NewResourceFromSource(source)
		row := &filament.Record{Key: "007"}
		if allowed, err := resource.CanCreate(t.Context()); err != nil || allowed != create {
			t.Fatalf("CanCreate: got %v, %v, want %v", allowed, err, create)
		}
		if allowed, err := resource.CanEdit(t.Context(), row); err != nil || allowed != edit {
			t.Fatalf("CanEdit: got %v, %v, want %v", allowed, err, edit)
		}
		if allowed, err := resource.CanDelete(t.Context(), row); err != nil || allowed != remove {
			t.Fatalf("CanDelete: got %v, %v, want %v", allowed, err, remove)
		}
	}
	check(true, false, false)
	source.Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return nil, nil }).Record(false)
	check(true, false, false)
	source.Record(true).WithoutCreateUsing()
	check(false, true, true)
	source.WithoutUpdateUsing()
	check(false, false, true)
	source.WithoutDeleteUsing()
	check(false, false, false)
	for name, configure := range map[string]func(){
		"create": func() { source.CreateUsing(nil) },
		"update": func() { source.UpdateUsing(nil) },
		"delete": func() { source.DeleteUsing(nil) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatal("accepted a nil write callback")
				}
			}()
			configure()
		})
	}
}

func TestSourceActionsRejectAnOperationOutsideTheProvider(t *testing.T) {
	source := filament.NewDataSource().Name("countries").CreateUsing(func(*filament.Context, map[string]any) (filament.Record, error) { return filament.Record{}, nil })
	using := func(*filament.Context, *filament.Record) error { return nil }
	for name, configure := range map[string]func(){
		"before":   func() { actions.NewCreateAction().Using(using).Source(source) },
		"after":    func() { actions.NewCreateAction().Source(source).Using(using) },
		"resource": func() { filament.NewResourceFromSource(source).Actions(actions.NewCreateAction().Using(using)) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatal("accepted Using on a source action")
				}
			}()
			configure()
		})
	}
}

func TestSourceEditModalLoadsPermittedValuesAndSubmitsMappedFields(t *testing.T) {
	var writes int
	source := filament.NewDataSource().Name("countries").Attributes([]filament.HasAttribute{writeAttribute("name")}).
		Records(func(_ *filament.Context, _ filament.DataSourceOptions) ([]filament.Record, error) {
			return []filament.Record{{Key: "007", Attributes: map[string]any{"name": "Japan", "private": "hidden"}}}, nil
		}).UpdateUsing(func(ctx *filament.Context, current *filament.Record, data map[string]any) (filament.Record, error) {
		writes++
		if db.InTransaction(ctx) || current.Attributes["name"] != "Japan" {
			t.Fatal("expected a fresh record without a transaction")
		}
		assertJSONEqual(t, data, map[string]any{"name": "France"})

		return filament.Record{Key: current.Key, Attributes: data}, nil
	})
	button := actions.NewEditAction().Source(source).
		Schema(filament.NewSchema(forms.NewTextInput("title").Attribute("name").Required(true), forms.NewTextInput("private"))).
		Subject(filament.NewSubject[filament.Record]().ResolveUsing(func(*filament.Context) (*filament.Record, error) {
			return &filament.Record{Key: "007", Attributes: map[string]any{"name": "Old"}}, nil
		}))
	client := newPage(t, button).ActingAs(&projectUser{ID: 7})
	client.PostJSON(methodsURL, call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)).
		AssertOK().AssertJSONPath("result.schema.0.props.state.title", "Japan").AssertDontSee("hidden")
	request := call("form", "submit", map[string]any{}, map[string]any{"title": "France", "private": "forged"})
	client.PostJSON(methodsURL, call("edit", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).
		AssertOK().AssertJSONPath("notifications.0.title", "Saved")
	if writes != 1 {
		t.Fatalf("got %d writes, want 1", writes)
	}
}

func TestSourceTableEditInheritsTheProviderFormAndCurrentPolicyWithoutRegistration(t *testing.T) {
	allowed := true
	row := filament.Record{Key: "007", Attributes: map[string]any{"name": "Japan"}}
	source := filament.NewDataSource().Name("countries").Attributes([]filament.HasAttribute{writeAttribute("name")}).
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
			return []filament.Record{row}, nil
		}).UpdateUsing(func(ctx *filament.Context, current *filament.Record, data map[string]any) (filament.Record, error) {
		if !allowed || current.Key != row.Key || db.InTransaction(ctx) {
			t.Fatal("expected an authorized provider update without a transaction")
		}
		row.Attributes = data

		return row, nil
	})
	countries := filament.NewResourceFromSource(source).
		AuthorizeEditUsing(func(context.Context, *filament.Record) error { return auth.Allow(allowed) }).
		Form(filament.NewSchema(forms.NewTextInput("title").Attribute("name"))).
		Pages(map[string]*filament.Page{"edit": filament.NewResourcePage("/{record}/edit")}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(actions.NewEditAction()))
	client := newClient(t, filament.NewPanel("admin").Resources(countries).Pages(
		filament.NewPage("edit").Content(filament.NewSchema(countries.GetTable())),
	)).ActingAs(&projectUser{ID: 7})
	const key = "countries.recordActions-303037.edit"
	client.PostJSON(methodsURL, call("countries", "getRecords", nil, nil)).AssertOK().
		AssertJSONPath("result.records.0.recordActions.0.props.surface", "modal").
		AssertJSONMissingPath("result.records.0.recordActions.0.props.url")
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "countries", "key": "007"}
	client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.title", "Japan")
	request := call("form", "submit", map[string]any{}, map[string]any{"title": "France"})
	save := call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
	save["table"] = open["table"]
	allowed = false
	client.PostJSON(methodsURL, save).AssertNotFound()
	allowed = true
	client.PostJSON(methodsURL, save).AssertOK()
	assertJSONEqual(t, row.Attributes, map[string]any{"name": "France"})
}

func TestSourceEditOnlyInfersPermittedRecordValues(t *testing.T) {
	row := filament.Record{Key: "007", Attributes: map[string]any{"name": "Japan", "region": "Asia", "private": "secret"}}
	source := filament.NewDataSource().Name("countries").Only("name", "region").RecordOnly("name", "private").
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) {
			return []filament.Record{row}, nil
		}).
		UpdateUsing(func(*filament.Context, *filament.Record, map[string]any) (filament.Record, error) { return row, nil })
	button := actions.NewEditAction().Source(source).
		Schema(filament.NewSchema(forms.NewTextInput("name"), forms.NewTextInput("region"), forms.NewTextInput("private"))).
		Subject(filament.NewSubject[filament.Record]().ResolveUsing(func(*filament.Context) (*filament.Record, error) { return &row, nil }))
	client := newPage(t, button).ActingAs(&projectUser{ID: 7})
	client.PostJSON(methodsURL, call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)).
		AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Japan").AssertDontSee("Asia").AssertDontSee("secret")
}

func TestSourceResourceAPIReusesActionsAndChecksCurrentIdentifiers(t *testing.T) {
	row := filament.Record{Key: "007", Attributes: map[string]any{"name": "Japan", "private": true}}
	var writes int
	source := filament.NewDataSource().Name("countries").
		Attributes([]filament.HasAttribute{writeAttribute("name"), writeAttribute("status"), writeAttribute("budget")}).
		Records(func(_ *filament.Context, _ filament.DataSourceOptions) ([]filament.Record, error) {
			return []filament.Record{row}, nil
		}).
		UpdateUsing(func(_ *filament.Context, current *filament.Record, data map[string]any) (filament.Record, error) {
			writes++
			row.Attributes["name"] = data["name"]

			return *current, nil
		})
	edit := actions.NewEditAction().RequiresReadIdentifier(true).MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["name"] = strings.ToUpper(data["name"].(string))

		return data, nil
	})
	resource := filament.NewResourceFromSource(source).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("budget"), filament.NewAttribute("status")}).
		ReadIdentifierUsing(func(_ context.Context, record *filament.Record) (string, error) {
			return record.Attributes["name"].(string), nil
		}).
		AuthorizeEditUsing(func(ctx context.Context, _ *filament.Record) error {
			return auth.Allow(auth.User[projectUser](ctx).Editor)
		}).
		Actions(edit).API(filament.NewAPI().Update(true).RecordOnly("name"))
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource)).ActingAs(&projectUser{ID: 1, Editor: true})
	const path = "/api/staff/countries/007"
	rowRead, err := resource.Find(client.Context(), "007")
	if err != nil || rowRead == nil || rowRead.ReadIdentifier == "" {
		t.Fatalf("read: %v, %v", rowRead, err)
	}
	if _, err := edit.RunEdit(client.Context(), resource, "007", nil); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("expected stale record, got %v", err)
	}
	// The API binds read identifiers to the panel as well as the caller.
	identifier := client.Get(path).AssertOK().JSON[struct {
		Data struct {
			Meta map[string]string `json:"meta"`
		} `json:"data"`
	}]().Data.Meta["readIdentifier"]
	patch := func(data string) string {
		return `{"data":{"type":"countries","id":"007","attributes":` + data + `},"meta":{"readIdentifier":"` + identifier + `"}}`
	}
	for _, invalid := range []string{`{"name":""}`, `{"budget":123}`, `{"private":true}`, `{"status":"unknown"}`} {
		client.Do(writeRequest("PATCH", path, patch(invalid))).AssertStatus(422)
	}
	valid := patch(`{"name":"France"}`)
	client.Do(writeRequest("PATCH", path, valid)).AssertOK().AssertJSONPath("data.attributes", map[string]any{"name": "FRANCE"})
	client.Do(writeRequest("PATCH", path, valid)).AssertStatus(409)
	client.ActingAs(&projectUser{ID: 2}).Do(writeRequest("PATCH", path, valid)).AssertForbidden()
	if writes != 1 {
		t.Fatalf("got %d provider writes", writes)
	}
}

func TestSourceWritesDistinguishRefusalsFromFailedAfterHooks(t *testing.T) {
	var writes int
	source := filament.NewDataSource().Name("countries").Attributes([]filament.HasAttribute{writeAttribute("name")}).
		CreateUsing(func(_ *filament.Context, data map[string]any) (filament.Record, error) {
			writes++

			return filament.Record{Key: writes, Attributes: data}, nil
		})
	action := actions.NewCreateAction().Before(func(ctx *filament.Context) error {
		if ctx.Get("name") == "Refused" {
			return filament.ErrActionFailed
		}

		return nil
	}).After(func(*filament.Context) error { return filament.ErrActionFailed })
	resource := filament.NewResourceFromSource(source).Actions(action).API(filament.NewAPI().Create(true))
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource)).ActingAs(&projectUser{ID: 1})
	const path = "/api/staff/countries"
	client.Do(writeRequest("POST", path, `{"data":{"type":"countries","attributes":{"name":"Refused"}}}`)).
		AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
	client.Do(writeRequest("POST", path, `{"data":{"type":"countries","attributes":{"name":"Saved"}}}`)).
		AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
	button := action.Source(source).Schema(filament.NewSchema(forms.NewTextInput("name")))
	client = newPage(t, button).ActingAs(&projectUser{ID: 1})
	request := call("form", "submit", map[string]any{}, map[string]any{"name": "Saved"})
	client.PostJSON(methodsURL, call("create", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).
		AssertOK().AssertJSONPath("result.outcome", "unknown")
	if writes != 2 {
		t.Fatalf("got %d writes, want 2", writes)
	}
}

func TestSourceResourceRequiresVerifiedTenant(t *testing.T) {
	var tenants []int64
	source := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).
		Records(func(ctx *filament.Context, _ filament.DataSourceOptions) ([]filament.Record, error) {
			tenants = append(tenants, filament.Tenant[organization](ctx).ID)

			return []filament.Record{{Key: 1}}, nil
		}).DeleteUsing(func(ctx *filament.Context, _ *filament.Record) error {
		tenants = append(tenants, filament.Tenant[organization](ctx).ID)

		return nil
	})
	remove := actions.NewDeleteAction()
	resource := filament.NewResourceFromSource(source).DataSource(true).Actions(remove).API(filament.NewAPI().Delete(true)).
		AuthorizeRecordUsing(func(context.Context, *filament.Record) error { return auth.Allow(false) })
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages().Resources(resource)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	if _, err := remove.Run(client.Context(), resource, 1); err == nil {
		t.Fatal("deleted without a tenant")
	}
	client.PostJSON("/app/1/_data/countries", map[string]any{}).AssertOK().AssertJSONPath("total", 0)
	client.Do(writeRequest("DELETE", "/api/app/2/countries/1", "")).AssertOK()
	if !slices.Equal(tenants, []int64{1, 2, 2}) {
		t.Fatalf("got tenants %v", tenants)
	}
}

type toolInvoiceAttribute string

func (attribute toolInvoiceAttribute) Attribute() *filament.Attribute {
	switch attribute {
	case "number":
		return filament.NewAttribute("number").Sortable(true)
	case "status":
		return filament.NewAttribute("status").Options([]filament.SelectOption{{Value: "open"}, {Value: "paid"}})
	}

	return filament.NewAttribute(string(attribute))
}

func TestSourceAgentToolsOfferOnlyTheReadsAndWritesTheSourceSupports(t *testing.T) {
	rows := map[string]filament.Record{
		"007": {Key: "007", Attributes: map[string]any{"number": "A", "status": "paid", "total": 42}},
		"B-2": {Key: "B-2", Attributes: map[string]any{"number": "B", "status": "open", "total": 80}},
	}
	var filtered []map[string]any
	source := filament.NewDataSource().Name("invoices").
		Attributes([]filament.HasAttribute{toolInvoiceAttribute("number"), toolInvoiceAttribute("status"), toolInvoiceAttribute("total")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"paid", "Paid"}})}).Paginated(5)).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			if options.Keys != nil {
				var found []filament.Record
				for _, key := range options.Keys {
					if row, ok := rows[key]; ok {
						found = append(found, row)
					}
				}

				return found, nil
			}
			filtered = append(filtered, options.Filters)

			return []filament.Record{rows["007"], rows["B-2"]}, nil
		}).
		UpdateUsing(func(_ *filament.Context, current *filament.Record, data map[string]any) (filament.Record, error) {
			attributes := maps.Clone(current.Attributes)
			maps.Copy(attributes, data)

			return filament.Record{Key: current.Key, Attributes: attributes}, nil
		})
	resource := filament.NewResourceFromSource(source).Actions(actions.NewEditAction()).API(true)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(resource)).ActingAs(&projectUser{ID: 1})
	ctx := auth.WithUser(client.Context(), &projectUser{ID: 1})
	tools, err := agents.NewResourceTools().Resource("invoices", "read", "list", "update").Tools(ctx, "staff")
	if err != nil {
		t.Fatal(err)
	}
	if got := toolSpecNames(tools); !slices.Equal(got, []string{"invoices_read", "invoices_list", "invoices_update"}) {
		t.Fatalf("got tools %q", got)
	}
	runner := newToolRunner(client)
	call := func(name string, arguments map[string]any) (map[string]any, bool) {
		t.Helper()

		return runner.run(ctx, t, tools, name, arguments)
	}

	listed, rejected := call("invoices_list", map[string]any{"filter": map[string]any{"status": "open"}})
	if diff := gocmp.Diff(client.WithHeader("Accept", apiMediaType).Get("/api/staff/invoices?filter[status]=open").AssertOK().JSON[map[string]any](), listed); rejected || diff != "" {
		t.Errorf("list (-api +tool):\n%s", diff)
	}
	if output, _ := call("invoices_list", map[string]any{"filter": map[string]any{"notes": "x"}}); !strings.HasPrefix(fmt.Sprint(output["errors"]), "[map[source:map[parameter:filter[notes]] status:400 ") {
		t.Errorf("unsupported filter: got %v", output)
	}
	// The schema publishes the source's sorts and page sizes, so the SDK
	// rejects these before the tool runs, as the API rejects them.
	for path, arguments := range map[string]map[string]any{
		"$.page.size": {"page": map[string]any{"size": 10}},
		"$.sort":      {"sort": "status"},
	} {
		if output, rejected := call("invoices_list", arguments); !rejected || !strings.HasPrefix(fmt.Sprint(output["error"]), path+":") {
			t.Errorf("%s: got %v", path, output)
		}
	}
	client.Get("/api/staff/invoices?page[size]=10").AssertStatus(400).AssertJSONPath("errors.0.source.parameter", "page[size]")
	client.Get("/api/staff/invoices?sort=status").AssertStatus(400).AssertJSONPath("errors.0.source.parameter", "sort")
	if read, _ := call("invoices_read", map[string]any{"key": "007"}); fmt.Sprint(read["data"].(map[string]any)["attributes"].(map[string]any)["number"]) != "A" {
		t.Errorf("read: got %v", read)
	}
	if updated, _ := call("invoices_update", map[string]any{"key": "007", "attributes": map[string]any{"number": "AB"}}); fmt.Sprint(updated["data"].(map[string]any)["attributes"].(map[string]any)["number"]) != "AB" {
		t.Errorf("update: got %v", updated)
	}
	if _, err := agents.NewResourceTools().Resource("invoices", "create").Tools(ctx, "staff"); err == nil || !strings.Contains(err.Error(), "CreateUsing") {
		t.Errorf("create: got %v", err)
	}

	source.Record(false)
	if _, err := agents.NewResourceTools().Resource("invoices", "read").Tools(ctx, "staff"); err == nil || !strings.Contains(err.Error(), "requires record lookups") {
		t.Errorf("read without lookups: got %v", err)
	}
	// Both list calls reached the provider with the filter.
	assertJSONEqual(t, filtered, []map[string]any{{"status": "open"}, {"status": "open"}})
}
