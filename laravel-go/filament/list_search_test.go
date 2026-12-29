package filament_test

import (
	"context"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestTableSearchPassesOnlyAllowedTermsAndColumnsToRecords(t *testing.T) {
	var received filament.ListOptions
	table := tables.NewTable().Columns(
		tables.NewTextColumn("name").Searchable(func(context.Context) (bool, error) { return true, nil }).
			SearchableIsIndividual(true).SearchableIsGlobal(false).
			SplitIndividualSearchTerms(func(context.Context) (bool, error) { return true, nil }),
		tables.NewTextColumn("status").Searchable("private").SearchableIsIndividual(true).Searchable(false),
		tables.NewTextColumn("contact").State("Contact").Searchable([]string{"first_name", "last_name"}),
	).Searchable([]string{"email"}).Searchable(true).
		SplitSearchTerms(func(context.Context) (bool, error) { return false, nil }).
		SearchPlaceholder(func(*filament.Context) (string, error) { return "Find contacts", nil }).
		SearchDebounce(func(*filament.Context) (time.Duration, error) { return 750 * time.Millisecond, nil }).
		SearchOnBlur(func(*filament.Context) (bool, error) { return true, nil }).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			received = options

			return nil, nil
		})
	client := newPage(t, table)
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{
		"search": "  Oak tree ", "columnSearches": map[string]string{"name": "\u31640\u1160\"New York\" "},
	}, nil)).AssertOK().AssertJSONPath("result.search", "Oak tree").AssertJSONPath("result.columnSearches.name", "0\u1160\"New York\"").
		AssertJSONPath("result.searchable", true).AssertJSONPath("result.columns.0.individuallySearchable", true).
		AssertJSONMissingPath("result.columns.1.individuallySearchable").AssertJSONPath("result.searchPlaceholder", "Find contacts").
		AssertJSONPath("result.searchOnBlur", true).AssertJSONPath("result.searchDebounce", 750)
	assertJSONEqual(t, received.SearchWords, []string{"Oak tree"})
	assertJSONEqual(t, received.ColumnSearchWords, map[string][]string{"name": {"0", "New York"}})
	assertJSONEqual(t, received.SearchColumns, []string{"first_name", "last_name", "email"})
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"columnSearches": map[string]string{"status": "open"}}, nil)).
		AssertStatus(422).AssertInvalid("arguments.columnSearches.status")
	table.Searchable(false)
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"search": "Oak"}, nil)).AssertStatus(422).AssertInvalid("arguments.search")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"columnSearches": map[string]string{"name": "oak"}}, nil)).
		AssertOK().AssertJSONMissingPath("result.searchable").AssertJSONPath("result.columnSearches.name", "oak")
}

func TestTableSearchGroupsEachAlternativeAndOnlyOverridesTheGlobalSearch(t *testing.T) {
	var terms []string
	table := tables.NewTable().Query[project](model.Query[project]().WhereEq("organization_id", 7).OrWhereEq("organization_id", 8)).
		Columns(
			tables.NewTextColumn("name").SearchableQuery[project](func(_ context.Context, query *model.Builder[project], search string) *model.Builder[project] {
				terms = append(terms, search)

				return query.WhereEq("name", search).OrWhereEq("name", "Other "+search)
			}).SearchableIsIndividual(true),
			tables.NewTextColumn("label").State("Project").Searchable([]string{"name", "status"}).SearchableIsIndividual(true).SearchableIsGlobal(false),
		).SearchableQuery[project](func(_ context.Context, query *model.Builder[project], search string) *model.Builder[project] {
		return query.WhereEq("status", search)
	}).RecordURL("/projects")
	client := newPage(t, table)
	for _, row := range []project{
		{ID: 1, OrganizationID: 7, Name: "Oak", Status: "closed"},
		{ID: 2, OrganizationID: 8, Name: "Other Oak", Status: "open"},
		{ID: 3, OrganizationID: 9, Name: "Other Oak", Status: "open"},
	} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"search": "Oak open"}, nil)).
		AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "2").
		AssertJSONPath("result.searchPlaceholder", "Search").AssertJSONPath("result.searchDebounce", 500)
	assertJSONEqual(t, terms, []string{"Oak", "open"})
	client.PostJSON(methodsURL, call("table", "openRecord", map[string]any{"search": "Oak open", "key": "1"}, nil)).AssertNotFound()
	var ordered []int64
	table.SearchUsing[project](func(_ context.Context, query *model.Builder[project], search string) *model.Builder[project] {
		return query.WhereEq("name", search).OrWhereEq("status", "closed")
	}).SortQuery("by_name", func(ctx context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
		var err error
		ordered, err = query.Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}

		return query.OrderByDirection("name", direction)
	})
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{
		"search": " Other Oak ", "columnSearches": map[string]string{"label": "oak open", "name": "Oak"}, "sort": "by_name",
	}, nil)).AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "2")
	assertJSONEqual(t, ordered, []int64{2})
}

func TestTableSearchSkipsAnUnchangedAlternativeWithoutDroppingOtherMatches(t *testing.T) {
	table := tables.NewTable().Query[panelUser](model.Query[panelUser]().WherePast("email_verified_at")).Columns(
		tables.NewTextColumn("name").Searchable(true),
		tables.NewTextColumn("id").SearchableQuery[panelUser](func(_ context.Context, query *model.Builder[panelUser], search string) *model.Builder[panelUser] {
			return query.Scope(func(group *model.Builder[panelUser]) *model.Builder[panelUser] {
				id, err := strconv.Atoi(search)

				return group.WhereEqIf(err == nil, "id", id)
			})
		}).SearchableIsIndividual(true),
	)
	client := newPage(t, table)
	verified := time.Now().Add(-24 * time.Hour)
	for _, row := range []panelUser{
		{ID: 1, Name: "Oak", Email: "oak@example.com", EmailVerifiedAt: &verified},
		{ID: 2, Name: "Elm", Email: "elm@example.com", EmailVerifiedAt: &verified},
		{ID: 3, Name: "Oak", Email: "other@example.com"},
	} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"search": "Oak"}, nil)).
		AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "1")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"search": "2"}, nil)).
		AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "2")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"columnSearches": map[string]string{"id": "Oak"}}, nil)).
		AssertOK().AssertJSONPath("result.total", 2)
}

func TestListSearchIsIndependentOfTableAndSparseFieldsAndCannotWidenExposure(t *testing.T) {
	projects := filament.NewResource[project]().Attributes(apiProjectAttributes).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name").Searchable(true))).
		List(filament.NewRecordList().Searchable("status").IndividuallySearchable("name", "budget")).
		API(filament.NewAPI().Only("name", "status").DefaultList(filament.NewRecordList().
			Searchable("name", "status").IndividuallySearchable("name", "budget", "status")))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open", Budget: 60}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/staff/projects"
	client.Get(path+"?searchTerm=oak").AssertOK().AssertJSONPath("meta.total", 0)
	client.Get(path+"?searchTerm=open&columnSearches[name]=oak&fields[projects]=status").AssertOK().
		AssertJSONPath("meta.total", 1).AssertJSONPath("data.0.attributes", map[string]any{"status": "open"})
	for _, test := range []struct{ query, field string }{
		{"?columnSearches[status]=open", "columnSearches[status]"},
		{"?columnSearches[budget]=60", "columnSearches[budget]"},
		{"?columnSearches[name]=oak&columnSearches[name]=elm", "columnSearches[name]"},
		{"?columnSearches[name]=" + strings.Repeat("a", 1001), "columnSearches[name]"},
		{"?columnSearches[name]=o%00ak", "columnSearches[name]"},
		{"/1?columnSearches[name]=oak", "columnSearches[name]"},
	} {
		client.Get(path + test.query).AssertStatus(400).AssertExactJSON(invalidSelectionDocument(test.field))
	}
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertKeys(t, parameters, "fields[projects]", "sort", "page[number]", "page[size]", "searchTerm", "columnSearches[name]")
	assertJSONEqual(t, parameters["columnSearches[name]"], map[string]any{"type": "string", "maxLength": 1000})
}

func TestListSearchChecksAccessToSearchOnlyInputsAndKeepsThemOutOfResults(t *testing.T) {
	projects := filament.NewResource[dataProject]().Slug("projects").Attributes(dataProjectAttributes).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Searchable([]string{"budget"})).
		List(filament.NewRecordList().Searchable("status").IndividuallySearchable("budget")).DataSource(true).API(true)
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects).
		Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))))
	if err := model.Create(client.Context(), &dataProject{ID: 1, Name: "Oak", Status: "open", Budget: 60}); err != nil {
		t.Fatal(err)
	}
	request := call("projects", "getRecords", map[string]any{"search": "60"}, nil)
	body := map[string]any{"attributes": []string{"name"}, "search": "open", "columnSearches": map[string]string{"budget": "60"}}
	manager := client.ActingAs(&apiCaller{ID: 1})
	manager.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.total", 1).AssertJSONCount("result.columns", 1)
	manager.PostJSON("/admin/_data/projects", body).AssertOK().AssertJSONPath("records.0.attributes", map[string]any{"name": "Oak"})
	auditor := client.ActingAs(&apiCaller{ID: 2})
	auditor.PostJSON(methodsURL, request).AssertStatus(422).AssertInvalid("arguments.search")
	auditor.PostJSON("/admin/_data/projects", body).AssertStatus(422).AssertJSONPath("parameter", "columnSearches.budget")
	auditor.Get("/api/admin/projects?columnSearches[budget]=60").AssertStatus(400)
	document := auditor.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", "/api/admin/projects", "get"))
	if _, allowed := parameters["columnSearches[budget]"]; allowed {
		t.Fatal("the document exposed a denied attribute")
	}
}

func TestTableSearchAColumnCaseCannotGrantAccessDeniedByTheResource(t *testing.T) {
	projects := filament.NewResource[dataProject]().Slug("projects").Attributes(dataProjectAttributes).
		Table(tables.NewTable().Columns(tables.NewTextColumnFromAttribute(apiProjectBudget).Searchable(true)))
	named := projects.GetTable().Key("named").Columns(tables.NewTextColumn("budget").Sortable(true))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).
		Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable(), named))))
	if err := model.Create(client.Context(), &dataProject{ID: 1, Name: "Oak", Status: "open", Budget: 60}); err != nil {
		t.Fatal(err)
	}
	request := call("projects", "getRecords", map[string]any{"search": "60"}, nil)
	client.ActingAs(&apiCaller{ID: 1}).PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.columns.0.sortable", true)
	auditor := client.ActingAs(&apiCaller{ID: 2})
	for _, key := range []string{"projects", "named"} {
		auditor.PostJSON(methodsURL, call(key, "getRecords", map[string]any{"sort": "budget"}, nil)).
			AssertOK().AssertJSONPath("result.columns.0.sortable", true).AssertJSONMissingPath("result.searchable").
			AssertJSONPath("result.records.0.cells.0.props.state", 60)
	}
	auditor.PostJSON(methodsURL, request).AssertStatus(422).AssertInvalid("arguments.search")
}

func TestStandaloneListSearchKeepsOptionTitleMatchingSeparate(t *testing.T) {
	var received filament.DataSourceOptions
	source := filament.NewDataSource().Name("places").Attributes(dataCountryAttributes).RecordTitleAttribute("name").
		List(filament.NewRecordList().Searchable("name", "population").IndividuallySearchable("region")).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			received = options

			return nil, nil
		})
	client := newClient(t, webRoutes(source.Register)).ActingAs(&apiCaller{ID: 2})
	const path = "/_data/places"
	client.PostJSON(path, map[string]any{"search": ` New "South Wales" `, "columnSearches": map[string]string{"region": " a b "}}).AssertOK()
	if received.Search != nil {
		t.Fatal("list search received an option title search")
	}
	assertJSONEqual(t, received.ListOptions.Search, `New "South Wales"`)
	assertJSONEqual(t, received.SearchColumns, []string{"name"})
	assertJSONEqual(t, received.SearchWords, []string{"New", "South Wales"})
	assertJSONEqual(t, received.ColumnSearches, map[string]string{"region": "a b"})
	assertJSONEqual(t, received.ColumnSearchWords, map[string][]string{"region": {"a", "b"}})
	client.PostJSON(path, map[string]any{"options": map[string]any{"search": "New South"}}).AssertOK()
	assertJSONEqual(t, received.Search, "New South")
	if received.ListOptions.Search != nil || len(received.ColumnSearches)+len(received.SearchWords)+len(received.ColumnSearchWords)+len(received.SearchColumns) != 0 {
		t.Fatalf("option search received list settings: %+v", received)
	}
	for _, body := range []map[string]any{
		{"columnSearches": map[string]string{"name": "a"}},
		{"columnSearches": []string{}},
		{"search": nil},
		{"options": map[string]any{}, "search": "abc"},
		{"key": "fr", "columnSearches": map[string]string{"region": "a"}},
	} {
		client.PostJSON(path, body).AssertStatus(422)
	}
}

func TestListSearchCallbacksReceiveOnlyTheCurrentTenantsRecords(t *testing.T) {
	var scoped []int64
	list := filament.NewRecordList().Searchable("id").SearchUsing[tenantProject](func(ctx context.Context, query *model.Builder[tenantProject], search string) *model.Builder[tenantProject] {
		var err error
		scoped, err = query.OrderBy("id").Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}

		return model.Query[tenantProject]().WhereEq("id", 11).OrWhere("id", ">", 11)
	})
	resource := func(slug string) *filament.Resource[tenantProject] {
		return filament.NewResource[tenantProject]().Slug(slug).Attributes([]filament.ResourceAttribute{filament.NewAttribute("id")}).List(list).API(true)
	}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(resource("projects"), resource("catalogue").ScopeToTenant(false))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, visit := range cases.Visits {
		if visit.Status != 200 {
			continue
		}
		client.Get("/api"+visit.Path+"?searchTerm=all").AssertOK().AssertJSONPath("meta.total", len(visit.Projects))
		if !slices.Equal(scoped, visit.Projects) {
			t.Fatalf("got scoped records %v, want %v", scoped, visit.Projects)
		}
		client.Get("/api"+strings.TrimSuffix(visit.Path, "/projects")+"/catalogue?searchTerm=all").AssertOK().AssertJSONPath("meta.total", visit.Catalogue)
	}
}
