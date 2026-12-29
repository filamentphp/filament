package filament_test

import (
	"context"
	"errors"
	"net/url"
	"slices"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/schema"
)

type paginationProject struct {
	ID             int64
	OrganizationID int64
	Name           *string
}

func (paginationProject) TableName() string { return "pagination_projects" }

var paginationMigration = db.Migration{Name: "2026_12_26_000001_create_pagination_tables", Run: func(ctx context.Context) error {
	columns := func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("organization_id")
		table.String("name").Nullable()
	}
	if err := schema.Create(ctx, "pagination_projects", columns); err != nil {
		return err
	}

	return schema.Create(ctx, "filament_scope", columns)
}}

func seedPaginationProjects(ctx context.Context, t *testing.T) {
	t.Helper()
	for index, name := range []any{nil, nil, "Ash", "Oak", "Oak", "Oak", "Other"} {
		organization := 7
		if index == 6 {
			organization = 9
		}
		if err := db.Table("pagination_projects").Insert(ctx, db.Values{"id": index + 1, "organization_id": organization, "name": name}); err != nil {
			t.Fatal(err)
		}
	}
}

func pageKeys(page *filament.RecordPage) []any {
	keys := make([]any, len(page.Items()))
	for index, row := range page.Items() {
		keys[index] = row.Key
	}

	return keys
}

func TestCursorSortsSeekByOneMappedModelFieldWithoutExposingIt(t *testing.T) {
	column := tables.NewTextColumn("name").Sortable([]string{"budget"}).Searchable(true).SearchableIsIndividual(true)
	table := tables.NewTable().Columns(column).Paginated(2).PaginationMode(filament.PaginationModeCursor).DefaultSort("name")
	projects := filament.NewResource[project]().Table(table).List(filament.NewRecordList())
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable()))))
	for index, budget := range []int64{30, 10, 20, 20} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Name: "Oak", Budget: budget}); err != nil {
			t.Fatal(err)
		}
	}
	first, err := projects.Paginate(client.Context())
	if err != nil || first.NextCursor() == nil {
		t.Fatalf("got %v, %v, want a cursor", first, err)
	}
	assertJSONEqual(t, pageKeys(first), []int{2, 3})
	second, err := projects.Paginate(client.Context(), filament.ListOptions{Sort: "name", Cursor: *first.NextCursor()})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, pageKeys(second), []int{4, 1})
	assertJSONEqual(t, second.Items()[0].Attributes, map[string]any{"name": "Oak"})
	arguments := map[string]any{"sort": "name", "direction": "desc", "search": "oak", "columnSearches": map[string]string{"name": "ak"}}
	response := client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.sort", "name").AssertJSONCount("result.columns", 1).AssertJSONPath("result.records.0.key", "1").AssertJSONPath("result.records.1.key", "4")
	arguments["cursor"] = response.JSON[map[string]any]()["result"].(map[string]any)["nextCursor"]
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.records.0.key", "3").AssertJSONPath("result.records.1.key", "2").AssertJSONPath("result.nextCursor", nil)
	arguments["search"] = "oa"
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertStatus(422).AssertInvalid("arguments.cursor")
	arguments["search"] = "oak"
	column.Sortable([]string{"id"})
	client.PostJSON(methodsURL, call("projects", "getRecords", arguments, nil)).AssertStatus(422).AssertInvalid("arguments.cursor")
}

func TestCursorSortsRejectIncompatibleDefaultsAndNeverOfferTheMatchingAttributeInstead(t *testing.T) {
	byBudget := func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
		return query.OrderByDirection("budget", direction)
	}
	list := filament.NewRecordList().SortQuery("name", byBudget).PaginationMode(filament.PaginationModeCursor)
	resource := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true)}).
		List(list).API(filament.NewAPI())
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(resource)).ActingAs(&apiCaller{ID: 1})
	client.Get("/api/staff/projects?sort=name").AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "sort")
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", "/api/staff/projects", "get"))
	assertKeys(t, parameters, "fields[projects]", "page[cursor]", "page[size]")
	list.DefaultSort("name")
	client.Get("/api/staff/projects").AssertInternalServerError()
	list.PaginationMode(filament.PaginationModeSimple)
	client.Get("/api/staff/projects").AssertOK().AssertJSONPath("meta.hasMore", false)

	table := tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true)).Sort("name").Paginated(2).
		PaginationMode(filament.PaginationModeCursor).Records(func(*filament.Context, filament.ListOptions) (*pagination.CursorPaginator[filament.Record], error) {
		t.Fatal("the provider received an incompatible sort")

		return nil, nil
	})
	provider := newPage(t, table)
	provider.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": "name"}, nil)).AssertStatus(422)
	table.DefaultSort("name")
	provider.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertInternalServerError()
}

func TestPaginationModesWalkNullableTiesForwardAndBackWithoutCounting(t *testing.T) {
	var queries []string
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) { queries = append(queries, query.SQL) })
	ctx := client.Context()
	seedPaginationProjects(ctx, t)
	for _, direction := range []string{"asc", "desc"} {
		list := filament.NewRecordList().PaginationMode(filament.PaginationModeCursor).Paginated(2).DefaultSort("name")
		resource := filament.NewResource[paginationProject]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true)}).
			ModifyQueryUsing(func(_ context.Context, query *model.Builder[paginationProject]) *model.Builder[paginationProject] {
				return query.WhereEq("organization_id", 7)
			}).List(list)
		options := filament.ListOptions{Sort: "name", Direction: direction}
		var pages []*filament.RecordPage
		queries = nil
		for {
			page, err := resource.Paginate(ctx, options)
			if err != nil {
				t.Fatal(err)
			}
			if _, present := page.Total(); present {
				t.Fatal("cursor page exposes a total")
			}
			if _, present := page.CurrentPage(); present {
				t.Fatal("cursor page exposes a page number")
			}
			pages = append(pages, page)
			if page.NextCursor() == nil {
				break
			}
			options.Cursor = *page.NextCursor()
			if len(pages) > 4 {
				t.Fatal("cursor did not advance")
			}
		}
		var keys []any
		for _, page := range pages {
			keys = append(keys, pageKeys(page)...)
		}
		want := []any{int64(1), int64(2), int64(3), int64(4), int64(5), int64(6)}
		if db.From(ctx).Dialect() == db.Postgres {
			want = []any{int64(3), int64(4), int64(5), int64(6), int64(1), int64(2)}
		}
		if direction == "desc" {
			for left, right := 0, len(want)-1; left < right; left, right = left+1, right-1 {
				want[left], want[right] = want[right], want[left]
			}
		}
		assertJSONEqual(t, keys, want)
		for index := len(pages) - 1; index > 0; index-- {
			options.Cursor = *pages[index].PreviousCursor()
			page, err := resource.Paginate(ctx, options)
			if err != nil {
				t.Fatal(err)
			}
			assertJSONEqual(t, pageKeys(page), pageKeys(pages[index-1]))
		}
		for _, query := range queries {
			if strings.Contains(strings.ToLower(query), "count(") {
				t.Fatalf("unexpected count: %s", query)
			}
		}
		options.Cursor = *pages[0].NextCursor()
		if direction == "asc" {
			page, err := resource.Paginate(ctx, filament.ListOptions{Cursor: options.Cursor})
			if err != nil {
				t.Fatal(err)
			}
			assertJSONEqual(t, pageKeys(page), pageKeys(pages[1]))
		}
		for _, invalid := range []filament.ListOptions{
			{Cursor: "invalid"},
			{Cursor: options.Cursor + "altered", Sort: "name", Direction: direction},
			{Cursor: options.Cursor, Sort: "name", Direction: direction, PerPage: 5},
			{Cursor: options.Cursor, Sort: "name", Direction: map[string]string{"asc": "desc", "desc": "asc"}[direction]},
			{Page: 2},
		} {
			if _, err := resource.Paginate(ctx, invalid); err == nil {
				t.Fatalf("accepted %+v", invalid)
			}
		}
		list.PaginationMode(filament.PaginationModeSimple)
		queries = nil
		page, err := resource.Paginate(ctx, filament.ListOptions{Page: 2})
		if err != nil {
			t.Fatal(err)
		}
		if _, counted := page.Total(); counted || !page.HasMorePages() {
			t.Fatal("want a simple page with lookahead and no total")
		}
		if number, present := page.CurrentPage(); !present || number != 2 {
			t.Fatal("want page 2")
		}
		if len(queries) != 1 || strings.Contains(queries[0], "count(") {
			t.Fatalf("got %v, want one bounded read", queries)
		}
	}
}

func TestPaginationModesReapplyAMovingQueryBoundaryOnEachPage(t *testing.T) {
	ctx := newClient(t).Context()
	seedPaginationProjects(ctx, t)
	cutoff := 0
	resource := filament.NewResource[paginationProject]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[paginationProject]) *model.Builder[paginationProject] {
			return query.Where("id", ">", cutoff)
		}).List(filament.NewRecordList().Paginated(2).PaginationMode(filament.PaginationModeCursor))
	first, err := resource.Paginate(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, pageKeys(first), []any{int64(1), int64(2)})
	cutoff = 4
	second, err := resource.Paginate(ctx, filament.ListOptions{Cursor: *first.NextCursor()})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, pageKeys(second), []any{int64(5), int64(6)})
}

func TestPaginationModesTablesEchoOnlySuppliedCursorsAndRecoverEmptyPagesWithoutCounts(t *testing.T) {
	for _, mode := range []filament.PaginationMode{filament.PaginationModeSimple, filament.PaginationModeCursor} {
		t.Run(string(mode), func(t *testing.T) {
			var queries []string
			table := tables.NewTable().Query[paginationProject](model.Query[paginationProject]().WhereEq("organization_id", 7).OrWhereEq("organization_id", 9)).
				Columns(tables.NewTextColumn("name").Sortable(true)).Paginated(2).PaginationMode(mode).
				RecordURL("/projects")
			client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) { queries = append(queries, query.SQL) }, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(table))))
			seedPaginationProjects(client.Context(), t)
			queries = nil
			first := client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().
				AssertJSONPath("result.records.0.cells.0.props.state", nil).JSON[map[string]any]()["result"].(map[string]any)
			if _, present := first["total"]; present {
				t.Fatal("uncounted table exposes a total")
			}
			if _, present := first["cursor"]; present {
				t.Fatal("initial table echoes a cursor")
			}
			arguments := map[string]any{"page": 2}
			if mode == filament.PaginationModeCursor {
				arguments = map[string]any{"cursor": first["nextCursor"]}
			}
			second := client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
				AssertJSONPath("result.records.0.key", "3").AssertJSONPath("result.records.0.cells.0.props.state", "Ash")
			if mode == filament.PaginationModeCursor {
				second.AssertJSONPath("result.cursor", first["nextCursor"])
				previous := second.JSON[map[string]any]()["result"].(map[string]any)["previousCursor"]
				client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"cursor": previous}, nil)).AssertOK().AssertJSONPath("result.records.0.key", "1")
			}
			opening := map[string]any{"key": "3"}
			for name, value := range arguments {
				opening[name] = value
			}
			client.PostJSON(methodsURL, call("table", "openRecord", opening, nil)).AssertOK().AssertJSONPath("result", "/projects")
			if _, err := db.Table("pagination_projects").Where("id", ">", 2).Delete(client.Context()); err != nil {
				t.Fatal(err)
			}
			client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().AssertJSONPath("result.records.0.key", "1")
			for _, query := range queries {
				if strings.Contains(strings.ToLower(query), "count(") {
					t.Fatalf("unexpected count: %s", query)
				}
			}
		})
	}
}

func TestPaginationModesTablesKeepAppliedSearchesWhenPagingAndOpeningRecords(t *testing.T) {
	for _, mode := range []filament.PaginationMode{filament.PaginationModeSimple, filament.PaginationModeCursor} {
		t.Run(string(mode), func(t *testing.T) {
			table := tables.NewTable().Query[project](model.Query[project]()).
				Columns(tables.NewTextColumn("name").Searchable(true), tables.NewTextColumn("status").SearchableIsIndividual(true).SearchableIsGlobal(false)).
				Paginated(1).PaginationMode(mode).RecordURL("/projects")
			client := newPage(t, table)
			for _, row := range []project{
				{ID: 1, Name: "Ash", Status: "open"},
				{ID: 2, Name: "Oak", Status: "closed"},
				{ID: 3, Name: "Oak", Status: "open"},
				{ID: 4, Name: "Olive", Status: "open"},
			} {
				if err := model.Create(client.Context(), &row); err != nil {
					t.Fatal(err)
				}
			}
			arguments := map[string]any{"search": " O ", "columnSearches": map[string]string{"status": " pen "}}
			first := client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
				AssertJSONPath("result.records.0.key", "3").JSON[map[string]any]()["result"].(map[string]any)
			arguments = map[string]any{"search": first["search"], "columnSearches": first["columnSearches"]}
			if mode == filament.PaginationModeCursor {
				arguments["cursor"] = first["nextCursor"]
			} else {
				arguments["page"] = 2
			}
			client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
				AssertJSONCount("result.records", 1).AssertJSONPath("result.records.0.key", "4").
				AssertJSONPath("result.search", "O").AssertJSONPath("result.columnSearches.status", "pen")
			arguments["key"] = "4"
			client.PostJSON(methodsURL, call("table", "openRecord", arguments, nil)).AssertOK().AssertJSONPath("result", "/projects")
			if mode == filament.PaginationModeCursor {
				arguments["columnSearches"] = map[string]string{"status": "open"}
				client.PostJSON(methodsURL, call("table", "openRecord", arguments, nil)).AssertUnprocessable().AssertInvalid("arguments.cursor")
			}
		})
	}
}

func TestPaginationModesDataReadsKeepSparseProjectionAndBindTheSelection(t *testing.T) {
	client, _ := dataSourceClient(t, nil)
	reader := client.ActingAs(&apiCaller{ID: 1})
	path := "/admin/_data/projects"
	first := reader.PostJSON(path, map[string]any{"list": "cursor", "attributes": []string{}}).AssertOK().JSON[map[string]any]()
	if _, total := first["total"]; total {
		t.Fatal("unexpected total")
	}
	cursor := first["nextCursor"].(string)
	reader.PostJSON(path, map[string]any{"list": "cursor", "attributes": []string{}, "cursor": cursor}).AssertOK().AssertJSONPath("records.0", map[string]any{"key": "4", "attributes": map[string]any{}})
	for _, body := range []map[string]any{
		{"list": "cursor", "cursor": cursor + "altered"},
		{"list": "cursor", "cursor": cursor, "filters": map[string]any{"status": "open"}},
		{"list": "cursor", "cursor": cursor, "perPage": 5},
		{"list": "simple", "cursor": cursor},
	} {
		reader.PostJSON(path, body).AssertStatus(422).AssertJSONPath("parameter", "cursor")
	}
	reader.ActingAs(&apiCaller{ID: 2}).PostJSON(path, map[string]any{"list": "cursor", "cursor": cursor}).AssertStatus(422).AssertJSONPath("parameter", "cursor")
}

func TestPaginationModesAPIOverridesAndOpenAPIDoNotInferTheTableMode(t *testing.T) {
	resource := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Sortable(true).Searchable(true)}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true)).PaginationMode(filament.PaginationModeCursor).Paginated(2)).
		List(filament.NewRecordList().Paginated(2, 5)).
		Lists(map[string]*filament.RecordList{
			"simple": filament.NewRecordList().PaginationMode(filament.PaginationModeSimple),
			"cursor": filament.NewRecordList().PaginationMode(filament.PaginationModeCursor).IndividuallySearchable("name"),
			"reset":  filament.NewRecordList().PaginationMode(filament.PaginationModeSimple).WithoutPaginationMode(),
		}).API(filament.NewAPI().Lists("simple", "cursor", "reset").ModifyListUsing("reset", func(list *filament.RecordList) { list.PaginationMode(filament.PaginationModeSimple) }))
	mounted := resource.GetTableForList("simple").PaginationMode(filament.PaginationModeDefault).WithoutPaginationMode()
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(resource).
		Pages(filament.NewPage("edit").Content(filament.NewSchema(mounted)))).ActingAs(&apiCaller{ID: 1})
	for index := range 5 {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Name: "Oak"}); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON("/staff/edit", call("projects:simple", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.hasMore", true)
	client.Get("/api/staff/projects").AssertOK().AssertJSONPath("meta.total", 5)
	client.Get("/api/staff/projects/lists/simple?page[number]=2").AssertOK().AssertJSONPath("meta", map[string]any{"page": 2, "perPage": 2, "hasMore": true})
	first := client.Get("/api/staff/projects/lists/cursor").AssertOK().JSON[map[string]any]()["meta"].(map[string]any)
	client.Get("/api/staff/projects/lists/cursor?page[cursor]="+url.QueryEscape(first["nextCursor"].(string))).AssertOK().AssertJSONPath("data.0.id", "3")
	client.Get("/api/staff/projects/lists/cursor?searchTerm=Oak&page[cursor]="+url.QueryEscape(first["nextCursor"].(string))).AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "page[cursor]")
	searched := client.Get("/api/staff/projects/lists/cursor?searchTerm=Oak&fields[projects]=").AssertOK().JSON[map[string]any]()["meta"].(map[string]any)
	client.Get("/api/staff/projects/lists/cursor?searchTerm=Oak&fields[projects]=&page[cursor]="+url.QueryEscape(searched["nextCursor"].(string))).AssertOK().AssertJSONPath("data.0.attributes", map[string]any{}).AssertJSONPath("data.0.id", "3")
	client.Get("/api/staff/projects/lists/cursor?searchTerm=Ash&page[cursor]="+url.QueryEscape(searched["nextCursor"].(string))).AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "page[cursor]")
	client.Get("/api/staff/projects/lists/cursor?page[cursor]="+url.QueryEscape(searched["nextCursor"].(string))).AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "page[cursor]")
	const search = "/api/staff/projects/lists/cursor?searchTerm=Oak&columnSearches[name]="
	combined := client.Get("/api/staff/projects/lists/cursor?searchTerm=+Oak+&columnSearches[name]=+ak+").AssertOK().JSON[map[string]any]()["meta"].(map[string]any)
	cursor := "&page[cursor]=" + url.QueryEscape(combined["nextCursor"].(string))
	client.Get(search+"ak"+cursor).AssertOK().AssertJSONPath("data.0.id", "3")
	client.Get(search+"Oak"+cursor).AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "page[cursor]")
	client.Get("/api/staff/projects/lists/cursor?page[number]=2").AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "page[number]")
	client.Get("/api/staff/projects/lists/cursor?page[cursor]=invalid").AssertBadRequest().AssertJSONPath("errors.0.source.parameter", "page[cursor]")
	client.Get("/api/staff/projects/lists/reset").AssertOK().AssertJSONPath("meta.hasMore", true)
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	cursorOperation := openAPIObject(document, "paths", "/api/staff/projects/lists/cursor", "get")
	parameters := parameterSchemas(t, cursorOperation)
	assertKeys(t, parameters, "fields[projects]", "searchTerm", "columnSearches[name]", "sort", "page[cursor]", "page[size]")
	assertJSONEqual(t, parameters["page[cursor]"], map[string]any{"type": "string", "minLength": 1})
	assertKeys(t, openAPIObject(responseSchema(cursorOperation, "200"), "properties", "meta", "properties"), "perPage", "previousCursor", "nextCursor")
	simpleOperation := openAPIObject(document, "paths", "/api/staff/projects/lists/simple", "get")
	assertKeys(t, openAPIObject(responseSchema(simpleOperation, "200"), "properties", "meta", "properties"), "page", "perPage", "hasMore")
	page, err := resource.Paginate(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if _, present := page.Total(); present {
		t.Fatal("direct read did not inherit Table")
	}
}

func TestPaginationModesRejectAnotherListAtTheSameTableKey(t *testing.T) {
	projects := filament.NewResource[project]().
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Paginated(1).PaginationMode(filament.PaginationModeCursor)).
		Lists(map[string]*filament.RecordList{
			"open":   filament.NewRecordList().Where("status", "open"),
			"closed": filament.NewRecordList().Where("status", "closed"),
		})
	list := "open"
	section := schemas.NewSection("Projects").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{projects.GetTableForList(list).Key("results")}, nil
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(section))))
	for index, status := range []string{"open", "closed", "open"} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Name: "Oak", Status: status}); err != nil {
			t.Fatal(err)
		}
	}
	first := client.PostJSON(methodsURL, call("results", "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()
	next := call("results", "getRecords", map[string]any{"cursor": first["result"].(map[string]any)["nextCursor"]}, nil)
	client.PostJSON(methodsURL, next).AssertOK().AssertJSONPath("result.records.0.key", "3")
	list = "closed"
	client.PostJSON(methodsURL, next).AssertUnprocessable().AssertInvalid("arguments.cursor")
}

func TestPaginationModesBindCursorsToTheMountedTable(t *testing.T) {
	action := func(name string) *actions.Action {
		table := tables.NewTable().Query[paginationProject](model.Query[paginationProject]()).
			Columns(tables.NewTextColumn("name")).Paginated(2).PaginationMode(filament.PaginationModeCursor)

		return actions.NewAction(name).Modal(schemas.NewModal().Schema(filament.NewSchema(table)))
	}
	client := newPage(t, action("preview"), action("compare"))
	seedPaginationProjects(client.Context(), t)
	modal := client.PostJSON(methodsURL, call("preview", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().JSON[map[string]any]()
	table := modal["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)
	cursor := table["props"].(map[string]any)["nextCursor"].(string)
	arguments := map[string]any{
		"surface": "modal", "key": "modal", "request": call("table", "getRecords", map[string]any{"cursor": cursor}, nil),
	}
	client.PostJSON(methodsURL, call("preview", "readSurface", arguments, nil)).AssertOK().AssertJSONPath("result.result.records.0.key", "3")
	client.PostJSON(methodsURL, call("compare", "readSurface", arguments, nil)).AssertStatus(422)
}

func TestPaginationModesUnpaginatedTablesIgnoreTheMode(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).PaginationMode(filament.PaginationModeCursor).
		Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
			if options.PaginationMode != filament.PaginationModeDefault {
				t.Errorf("got %q, want default", options.PaginationMode)
			}

			return []filament.Record{{Key: 1}}, nil
		})
	node, err := table.Render(&filament.Context{Context: context.Background(), State: filament.NewFormState(nil)})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, node.Props.(map[string]any)["paginationPageOptions"], []int{})
}

func TestPaginationModesCustomProvidersUseMatchingNativePaginators(t *testing.T) {
	for _, mode := range []filament.PaginationMode{filament.PaginationModeSimple, filament.PaginationModeCursor} {
		table := tables.NewTable().Columns(tables.NewTextColumn("name")).Paginated(2).
			PaginationMode(func(context.Context) (filament.PaginationMode, error) { return mode, nil })
		if mode == filament.PaginationModeSimple {
			table.Records(func(_ *filament.Context, options filament.ListOptions) (*pagination.SimplePaginator[filament.Record], error) {
				return pagination.NewSimple([]filament.Record{{Key: 1}, {Key: 2}, {Key: 3}}, pagination.Page{Number: options.Page, Size: options.PerPage}), nil
			})
		} else {
			table.Records(func(_ *filament.Context, options filament.ListOptions) (*pagination.CursorPaginator[filament.Record], error) {
				if options.PaginationMode != filament.PaginationModeCursor {
					t.Errorf("got %q, want cursor", options.PaginationMode)
				}
				if options.Cursor != "" {
					if _, err := pagination.ParseCursor(options.Cursor); err != nil {
						return nil, err
					}

					return pagination.NewCursor([]filament.Record{{Key: 3}}, pagination.Page{Size: options.PerPage}, pagination.Cursor{Values: map[string]any{"id": 2}, Before: true}, pagination.Cursor{}), nil
				}

				return pagination.NewCursor([]filament.Record{{Key: 1}, {Key: 2}}, pagination.Page{Size: options.PerPage}, pagination.Cursor{}, pagination.Cursor{Values: map[string]any{"id": 2}}), nil
			})
		}
		client := newPage(t, table)
		first := client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().JSON[map[string]any]()["result"].(map[string]any)
		if mode == filament.PaginationModeSimple {
			if first["hasMore"] != true {
				t.Fatal("lost simple lookahead")
			}
		} else {
			client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"cursor": first["nextCursor"]}, nil)).AssertOK().AssertJSONPath("result.records.0.key", "3")
		}
	}
	failure := errors.New("pagination unavailable")
	resource := filament.NewResource[project]().List(filament.NewRecordList().PaginationMode(func(context.Context) (filament.PaginationMode, error) { return "", failure }))
	if _, err := resource.Paginate(newClient(t).Context()); !errors.Is(err, failure) {
		t.Fatalf("got %v, want callback failure", err)
	}
	resource.List(filament.NewRecordList().PaginationMode(filament.PaginationModeCursor).WithoutPaginationMode())
	page, err := resource.Paginate(newClient(t).Context())
	if err != nil {
		t.Fatal(err)
	}
	if _, counted := page.Total(); !counted {
		t.Fatal("reset did not restore counted pagination")
	}
}

func TestPaginationModesStandaloneSourcesExposeUncountedNavigation(t *testing.T) {
	source := filament.NewDataSource().Name("simple-countries").List(filament.NewRecordList().PaginationMode(filament.PaginationModeSimple).Paginated(2)).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) (*pagination.SimplePaginator[filament.Record], error) {
			return pagination.NewSimple([]filament.Record{{Key: "fr"}, {Key: "jp"}, {Key: "ca"}}, pagination.Page{Number: options.Page, Size: options.PerPage}), nil
		})
	client := newClient(t, webRoutes(source.Register)).ActingAs(&apiCaller{ID: 1})
	client.PostJSON("/_data/simple-countries", map[string]any{}).AssertOK().AssertExactJSON(map[string]any{
		"records": []any{map[string]any{"key": "fr", "attributes": map[string]any{}}, map[string]any{"key": "jp", "attributes": map[string]any{}}},
		"page":    1, "perPage": 2, "hasMore": true,
	})
}

func TestPaginationModesCursorProviderServesNumberedOptionsAndLookups(t *testing.T) {
	source := filament.NewDataSource().Name("cities").Attributes(dataCountryAttributes).RecordTitleAttribute("name").
		List(filament.NewRecordList().PaginationMode(filament.PaginationModeCursor).Paginated(1).Searchable("name").IndividuallySearchable("name")).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) (filament.RecordPaginator, error) {
			cities := []filament.Record{{Key: "3", Attributes: map[string]any{"name": "Oslo"}}, {Key: "5", Attributes: map[string]any{"name": "Oxford"}}}
			page := pagination.Page{Number: options.Page, Size: options.PerPage}
			if options.PaginationMode == filament.PaginationModeCursor {
				if options.Cursor != "" {
					assertJSONEqual(t, options.ListOptions.Search, "O")
					assertJSONEqual(t, options.ColumnSearches, map[string]string{"name": "o"})

					return pagination.NewCursor(cities[1:], page, pagination.Cursor{Values: map[string]any{"id": 5}, Before: true}, pagination.Cursor{}), nil
				}

				return pagination.NewCursor(cities[:1], page, pagination.Cursor{}, pagination.Cursor{Values: map[string]any{"id": 3}}), nil
			}
			if options.PaginationMode != filament.PaginationModeSimple {
				t.Errorf("got %q, want simple", options.PaginationMode)
			}
			cities = slices.DeleteFunc(cities, func(city filament.Record) bool {
				return options.Keys != nil && !slices.Contains(options.Keys, city.Key.(string)) ||
					options.Search != nil && !strings.HasPrefix(city.Attributes["name"].(string), *options.Search)
			})

			return pagination.NewSimple(cities[options.Page-1:], page), nil
		})
	client := newClient(t, webRoutes(source.Register)).ActingAs(&apiCaller{ID: 1})
	const path = "/_data/cities"
	first := client.PostJSON(path, map[string]any{}).AssertOK().AssertJSONPath("records.0.key", "3").JSON[map[string]any]()
	if first["nextCursor"] == nil {
		t.Fatal("missing next cursor")
	}
	search := map[string]any{"search": "O", "columnSearches": map[string]string{"name": "o"}}
	search["cursor"] = client.PostJSON(path, search).AssertOK().JSON[map[string]any]()["nextCursor"]
	client.PostJSON(path, search).AssertOK().AssertJSONPath("records.0.key", "5")
	search["columnSearches"] = map[string]string{"name": "Ox"}
	client.PostJSON(path, search).AssertStatus(422).AssertJSONPath("parameter", "cursor")
	client.PostJSON(path, map[string]any{"options": map[string]any{"page": 1}}).AssertOK().AssertJSONPath("options.0.label", "Oslo").AssertJSONPath("hasMore", true)
	client.PostJSON(path, map[string]any{"options": map[string]any{"search": "O", "page": 2}}).AssertOK().AssertJSONPath("options.0.label", "Oxford").AssertJSONPath("hasMore", false)
	client.PostJSON(path, map[string]any{"options": map[string]any{"search": "Ox", "page": 1}}).AssertOK().AssertJSONPath("options.0.label", "Oxford")
	client.PostJSON(path, map[string]any{"optionLabels": []string{"5"}}).AssertOK().AssertExactJSON(map[string]any{"optionLabels": map[string]any{"5": "Oxford"}})
	client.PostJSON(path, map[string]any{"key": "5"}).AssertOK().AssertJSONPath("record.key", "5")
}

type scopePaginationProject struct {
	ID             int64
	OrganizationID int64
	Name           string
}

func (scopePaginationProject) TableName() string { return "filament_scope" }

func TestPaginationModesScopeAliasesCannotShadowTheModelTable(t *testing.T) {
	ctx := newClient(t).Context()
	for index, organization := range []int{7, 9, 7} {
		if err := model.Create(ctx, &scopePaginationProject{ID: int64(index + 1), OrganizationID: int64(organization), Name: "Oak"}); err != nil {
			t.Fatal(err)
		}
	}
	for _, mode := range []filament.PaginationMode{filament.PaginationModeDefault, filament.PaginationModeSimple, filament.PaginationModeCursor} {
		resource := filament.NewResource[scopePaginationProject]().
			Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
			ModifyQueryUsing(func(_ context.Context, query *model.Builder[scopePaginationProject]) *model.Builder[scopePaginationProject] {
				return query.WhereEq("organization_id", 7)
			}).List(filament.NewRecordList().PaginationMode(mode).Paginated(2))
		page, err := resource.Paginate(ctx)
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, pageKeys(page), []any{int64(1), int64(3)})
		if record, err := resource.Find(ctx, 2); err != nil || record != nil {
			t.Fatalf("got %+v, %v, want a scoped-out lookup", record, err)
		}
	}
}
