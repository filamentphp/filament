package filament_test

import (
	"context"
	"encoding/json"
	"maps"
	"os"
	"slices"
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

type reorderFixture struct {
	Records []db.Values
	Cases   []struct {
		Name, Direction string
		Paginated       bool
		Arguments       map[string]any
		Keys, Order     []string
		MovedKey        string
		ToIndex         int
		PositionsByID   []int
	}
}

func reorderingCases(t *testing.T) reorderFixture {
	t.Helper()
	data, err := os.ReadFile("../../conformance/table-reordering.json")
	if err != nil {
		t.Fatal(err)
	}
	var fixture reorderFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}
	for _, row := range fixture.Records {
		row["owner_id"] = row["parent_id"]
		delete(row, "parent_id")
	}

	return fixture
}

func seedOrder(t *testing.T, client *laraveltest.Client, rows []db.Values) {
	t.Helper()
	if err := db.Table("tenant_projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
}

func assertPositions(t *testing.T, client *laraveltest.Client, want []int) {
	t.Helper()
	got, err := model.Query[tenantProject]().OrderBy("id").Pluck[int](client.Context(), "position")
	if err != nil {
		t.Fatal(err)
	}
	if diff := gocmp.Diff(want, got); diff != "" {
		t.Errorf("positions by ID (-want +got):\n%s", diff)
	}
}

func reorderToken(t *testing.T, response *webtest.Response, want ...string) string {
	t.Helper()
	result := response.AssertOK().AssertJSONPath("result.reordering", true).JSON[struct {
		Result struct {
			Records []struct {
				Key string `json:"key"`
			} `json:"records"`
			ReorderToken string `json:"reorderToken"`
		} `json:"result"`
	}]().Result
	var got []string
	for _, row := range result.Records {
		got = append(got, row.Key)
	}
	if diff := gocmp.Diff(want, got); diff != "" {
		t.Fatalf("displayed keys (-want +got):\n%s", diff)
	}
	if result.ReorderToken == "" {
		t.Fatal("missing reorder token")
	}

	return result.ReorderToken
}

func TestTableReorderingSharesTheScopedReorderingCases(t *testing.T) {
	fixture := reorderingCases(t)
	for _, test := range fixture.Cases {
		t.Run(test.Name, func(t *testing.T) {
			table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]().WhereEq("owner_id", 7).OrderByDesc("name")).
				Columns(tables.NewTextColumn("name").Searchable(true).Sortable(true)).Paginated(2).
				RecordURL("/project").RecordActions(actions.NewAction("open").URL("/project")).
				Reorderable("position").ReorderableDirection(db.Desc).Reorderable("tenant_projects.position").
				PaginatedWhileReordering(test.Paginated)
			if test.Direction == "desc" {
				table.ReorderableDirection(db.Desc)
			}
			client := newPage(t, table).ActingAs(&projectUser{ID: 1})
			seedOrder(t, client, fixture.Records)
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.reorderRecordsTriggerAction.props.label", "Reorder records")
			arguments := test.Arguments
			arguments["reordering"] = true
			read := call("table", "getRecords", arguments, nil)
			pages := []int{}
			if test.Paginated {
				pages = []int{2}
			}
			token := reorderToken(t, client.PostJSON(methodsURL, read).AssertOK().
				AssertJSONPath("result.reorderRecordsTriggerAction.key", "table.reorderRecords").
				AssertJSONPath("result.reorderRecordsTriggerAction.type", "button").
				AssertJSONPath("result.reorderRecordsTriggerAction.props.label", "Finish reordering records").
				AssertJSONPath("result.reorderRecordsTriggerAction.props.trigger", "iconButton").
				AssertJSONPath("result.paginationPageOptions", pages).AssertJSONPath("result.hasRecordUrl", false).
				AssertJSONMissingPath("result.records.0.recordActions"), test.Keys...)
			save := maps.Clone(arguments)
			save["movedKey"], save["toIndex"], save["reorderToken"] = test.MovedKey, test.ToIndex, token
			request := call("table", "reorderTable", save, nil)
			client.PostJSON(methodsURL, request).AssertOK()
			assertPositions(t, client, test.PositionsByID)
			reorderToken(t, client.PostJSON(methodsURL, read), test.Order...)
			client.PostJSON(methodsURL, request).AssertConflict()
		})
	}
}

func TestTableReorderingPreservesPositionsHiddenByATernaryFiltersBlankQuery(t *testing.T) {
	oak := func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		return query.Where("name", "like", "Oak%")
	}
	table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]().WhereEq("owner_id", 7)).
		Columns(tables.NewTextColumn("name")).Reorderable("position").
		Filters([]filament.ListFilter{filters.NewTernaryFilter("oak").Queries(oak, func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.Where("name", "not like", "Oak%")
		}).BlankQuery(oak)})
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	arguments := map[string]any{"reordering": true}
	token := reorderToken(t, client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)), "13", "11", "14")
	save := map[string]any{"reordering": true, "movedKey": "13", "toIndex": 2, "reorderToken": token}
	client.PostJSON(methodsURL, call("table", "reorderTable", save, nil)).AssertOK()
	assertPositions(t, client, []int{4, 6, 12, 8, 5})
}

func TestTableReorderingIgnoresDefaultAndRequestedGroupsUntilReorderingEnds(t *testing.T) {
	table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]()).
		List(filament.NewRecordList().Groups([]string{"owner_id", "name"}).DefaultGroup("owner_id").DefaultGroupDirection(db.Desc)).
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("owner_id")).Reorderable("position")
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.grouping", "owner_id").
		AssertProp("page.schema.0.props.records.0.group.key", "8")
	read := func(arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil))
	}
	token := reorderToken(t, read(map[string]any{"reordering": true}).AssertOK().
		AssertJSONMissingPath("result.groups").AssertJSONMissingPath("result.grouping").
		AssertJSONMissingPath("result.groupingDirection").AssertJSONMissingPath("result.records.0.group"), "13", "15", "12", "11", "14")
	client.PostJSON(methodsURL, call("table", "reorderTable", map[string]any{
		"reordering": true, "grouping": "name", "groupingDirection": "desc", "reorderToken": token, "movedKey": "14", "toIndex": 0,
	}, nil)).AssertOK()
	assertPositions(t, client, []int{5, 4, 2, 1, 3})
	reorderToken(t, read(map[string]any{"reordering": true, "grouping": 123, "groupingDirection": false}), "14", "13", "15", "12", "11")
	read(map[string]any{"grouping": 123, "groupingDirection": false}).AssertUnprocessable()
	read(map[string]any{"grouping": "name", "groupingDirection": "desc"}).AssertOK().
		AssertJSONPath("result.grouping", "name").AssertJSONPath("result.records.0.group.key", "Pine")
}

func TestTableReorderingPagesAndUpdatesJoinedModelsOnceByTheirOwnPosition(t *testing.T) {
	query := model.Query[tenantProject]().Join("tenant_projects as peers", "peers.owner_id", "=", "owner_id").
		WhereEq("owner_id", 7).Where("peers.position", ">", 5)
	table := tables.NewTable().Query[tenantProject](query).Columns(tables.NewTextColumn("name")).
		Reorderable("position").Paginated(2).PaginatedWhileReordering(true)
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	read := call("table", "getRecords", map[string]any{"reordering": true, "page": 2}, nil)
	token := reorderToken(t, client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.total", 4), "11", "14")
	client.PostJSON(methodsURL, call("table", "reorderTable", map[string]any{
		"reordering": true, "page": 2, "reorderToken": token, "movedKey": "14", "toIndex": 0,
	}, nil)).AssertOK()
	assertPositions(t, client, []int{12, 6, 4, 8, 5})
	reorderToken(t, client.PostJSON(methodsURL, read), "14", "11")
}

func TestTableReorderingMovesARecordBeyondTheRequestValueLimit(t *testing.T) {
	table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]()).
		Columns(tables.NewTextColumn("name")).Reorderable("position")
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	rows := make([]db.Values, 1001)
	keys := make([]string, len(rows))
	positions := make([]int, len(rows))
	for index := range rows {
		rows[index] = db.Values{"id": index + 1, "position": index + 1}
		keys[index] = strconv.Itoa(index + 1)
		positions[index] = index
	}
	for chunk := range slices.Chunk(rows, 400) {
		seedOrder(t, client, chunk)
	}
	arguments := map[string]any{"reordering": true}
	arguments["reorderToken"] = reorderToken(t, client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)), keys...)
	arguments["movedKey"], arguments["toIndex"] = "1", len(rows)-1
	client.PostJSON(methodsURL, call("table", "reorderTable", arguments, nil)).AssertOK()
	positions[0] = len(rows)
	assertPositions(t, client, positions)
}

func TestTableReorderingRejectsMalformedStaleAndAmbiguousMovesBeforeHooks(t *testing.T) {
	table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]().WhereEq("owner_id", 7)).
		Columns(tables.NewTextColumn("name").Searchable(true)).Paginated(2).
		Reorderable("position").PaginatedWhileReordering(true).
		BeforeReordering(func(*filament.Context, []string) error {
			t.Fatal("an invalid move ran a hook")
			return nil
		})
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	arguments := map[string]any{"reordering": true, "page": 2}
	read := call("table", "getRecords", arguments, nil)
	token := reorderToken(t, client.PostJSON(methodsURL, read), "11", "14")
	save := func(changes map[string]any) *webtest.Response {
		input := maps.Clone(arguments)
		input["reorderToken"], input["movedKey"], input["toIndex"] = token, "14", 0
		maps.Copy(input, changes)

		return client.PostJSON(methodsURL, call("table", "reorderTable", input, nil))
	}
	client.PostJSON(methodsURL, call("table", "reorderTable", map[string]any{"reordering": true, "reorderToken": token, "order": []string{"14", "11"}}, nil)).AssertStatus(422)
	for _, invalid := range []map[string]any{
		{"movedKey": 14},
		{"movedKey": nil},
		{"toIndex": "0"},
		{"toIndex": nil},
		{"toIndex": 0.5},
		{"key": nil},
		{"selection": "selection"},
		{"reordering": false},
		{"reorderToken": nil},
	} {
		save(invalid).AssertStatus(422)
	}
	for _, invalid := range []map[string]any{
		{"toIndex": -1},
		{"toIndex": 2},
		{"movedKey": "15"},
		{"movedKey": "12"},
		{"movedKey": "12", "page": 1},
		{"reorderToken": "forged"},
		{"search": "Oak"},
	} {
		save(invalid).AssertConflict()
	}
	save(map[string]any{"toIndex": 1}).AssertOK()
	if _, err := model.Query[tenantProject]().WhereEq("id", 12).Update(client.Context(), db.Values{"position": 8}); err != nil {
		t.Fatal(err)
	}
	save(nil).AssertConflict()
	token = reorderToken(t, client.PostJSON(methodsURL, read), "12", "14")
	save(nil).AssertUnprocessable()
	assertPositions(t, client, []int{8, 8, 4, 12, 5})
}

func TestTableReorderingChecksTheLockedResourcePageAndRollsBackHookFailures(t *testing.T) {
	var events [][]string
	var deny, rollback bool
	version := 1
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Paginated(2).
		PaginationMode(filament.PaginationModeCursor).Reorderable("position").PaginatedWhileReordering(true).
		AuthorizeReorder(func(ctx *filament.Context) error { return auth.Allow(ctx.Request().Header.Get("Deny") == "") }).
		BeforeReordering(func(_ *filament.Context, order []string) error {
			events = append(events, slices.Clone(order))
			order[0] = "15"

			return nil
		}).AfterReordering(func(_ *filament.Context, order []string) error {
		events = append(events, order)
		if rollback {
			return web.Errorf(409, "rollback")
		}

		return nil
	})
	projects := filament.NewResource[tenantProject]().Slug("projects").Table(table).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.WhereEq("owner_id", 7)
		}).ReadIdentifierUsing(func(context.Context, *tenantProject) (int, error) { return version, nil }).
		AuthorizeReorderUsing(func(context.Context) error {
			if deny {
				return auth.DenyAsNotFound()
			}

			return nil
		}).AuthorizeRecordUsing(func(_ context.Context, record *tenantProject) error {
		return auth.Allow(record.Name != "Hidden")
	}).AuthorizeEditUsing(func(_ context.Context, record *tenantProject) error {
		return auth.Allow(record.Name != "Locked" && record.ID != 13)
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	arguments := map[string]any{"reordering": true, "page": 2}
	read := call("projects", "getRecords", arguments, nil)
	token := reorderToken(t, client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.hasMore", false), "11", "14")
	save := call("projects", "reorderTable", map[string]any{"reordering": true, "page": 2, "movedKey": "14", "toIndex": 0, "reorderToken": token}, nil)
	client.WithHeader("Deny", "yes").PostJSON(methodsURL, save).AssertForbidden()
	deny = true
	client.PostJSON(methodsURL, save).AssertNotFound()
	deny = false
	version++
	client.PostJSON(methodsURL, save).AssertConflict()
	version--
	for _, name := range []string{"Hidden", "Locked", "Oak"} {
		if _, err := model.Query[tenantProject]().WhereEq("id", 11).Update(client.Context(), db.Values{"name": name}); err != nil {
			t.Fatal(err)
		}
		if name != "Oak" {
			client.PostJSON(methodsURL, save).AssertForbidden()
		}
	}
	rollback = true
	client.PostJSON(methodsURL, save).AssertConflict()
	if diff := gocmp.Diff([][]string{{"14", "11"}, {"14", "11"}}, events); diff != "" {
		t.Fatal(diff)
	}
	assertPositions(t, client, []int{8, 6, 4, 12, 5})
	rollback = false
	client.PostJSON(methodsURL, save).AssertOK()
	assertPositions(t, client, []int{12, 6, 4, 8, 5})
}

func TestTableReorderingChecksThePositionAttributeWhetherDisplayedOrNot(t *testing.T) {
	position := filament.NewAttribute("position").AuthorizeUpdate(func(ctx *filament.Context) error {
		record, err := ctx.Subject[tenantProject]()
		if err != nil {
			return err
		}
		if record.ID == 14 {
			return auth.DenyAsNotFound()
		}

		return nil
	})
	projects := filament.NewResource[tenantProject]().Slug("projects").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), position}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Reorderable("position"))
	visible := projects.GetTable().Key("visible").Columns(tables.NewTextColumn("name"), tables.NewTextColumn("position"))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable(), visible)))).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	for _, key := range []string{"projects", "visible"} {
		arguments := map[string]any{"reordering": true}
		arguments["reorderToken"] = reorderToken(t, client.PostJSON(methodsURL, call(key, "getRecords", arguments, nil)), "13", "15", "12", "11", "14")
		arguments["movedKey"], arguments["toIndex"] = "14", 0
		client.PostJSON(methodsURL, call(key, "reorderTable", arguments, nil)).AssertNotFound()
	}
	assertPositions(t, client, []int{8, 6, 4, 12, 5})
}

type positionBinding struct{ definition *filament.Attribute }

func (binding positionBinding) Attribute() *filament.Attribute { return binding.definition }

func TestTableReorderingChecksUnprojectedBindingsAndDeclaredAttributesBeforeSortingAndSaving(t *testing.T) {
	position := func(source string) *filament.Attribute {
		return filament.NewAttribute("position").AuthorizeView(func(ctx *filament.Context) error {
			record, err := ctx.Subject[tenantProject]()
			if err != nil {
				return err
			}
			if record == nil {
				return auth.Allow(ctx.Request().Header.Get("Hide") != source)
			}

			return auth.Allow(record.ID != 13 || ctx.Request().Header.Get("View") != source)
		}).AuthorizeUpdate(func(ctx *filament.Context) error {
			record, err := ctx.Subject[tenantProject]()
			if err != nil {
				return err
			}

			return auth.Allow(record.ID != 13 || ctx.Request().Header.Get("Update") != source)
		})
	}
	table := tables.NewTable().Columns(tables.NewTextColumnFromAttribute(positionBinding{position("column")}).State("Managed")).
		Reorderable("tenant_projects.position").BeforeReordering(func(*filament.Context, []string) error {
		t.Fatal("a denied move ran a hook")
		return nil
	})
	projects := filament.NewResource[tenantProject]().Slug("projects").Table(table).
		Attributes([]filament.ResourceAttribute{position("resource")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(projects.GetTable())))).ActingAs(&projectUser{ID: 1})
	seedOrder(t, client, reorderingCases(t).Records)
	read := call("projects", "getRecords", map[string]any{"reordering": true}, nil)
	token := reorderToken(t, client.PostJSON(methodsURL, read), "13", "15", "12", "11", "14")
	save := call("projects", "reorderTable", map[string]any{"reordering": true, "reorderToken": token, "movedKey": "14", "toIndex": 3}, nil)
	for _, source := range []string{"column", "resource"} {
		client.WithHeader("Hide", source).Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.reorderRecordsTriggerAction")
		client.WithHeader("Hide", source).PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.reorderToken").
			AssertJSONMissingPath("result.reorderRecordsTriggerAction").AssertJSONPath("result.records.0.key", "11")
		for _, header := range []string{"Hide", "View", "Update"} {
			client.WithHeader(header, source).PostJSON(methodsURL, save).AssertForbidden()
		}
	}
	assertPositions(t, client, []int{8, 6, 4, 12, 5})
}

func TestTableReorderingChecksCustomPositionAccessAndBothNeighboringPagesBeforeHooks(t *testing.T) {
	position := filament.NewAttribute("position").AuthorizeView(func(ctx *filament.Context) error {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return err
		}
		if record == nil {
			return auth.Allow(ctx.Request().Header.Get("Hide") == "")
		}

		return auth.Allow(record.Key != "3" || ctx.Request().Header.Get("View") == "")
	}).AuthorizeUpdate(func(ctx *filament.Context) error {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return err
		}

		return auth.Allow(record.Key != "3" || ctx.Request().Header.Get("Update") == "")
	})
	var hooks, saves int
	prioritize := actions.NewAction("prioritize").InputHandler(func(_ context.Context, _ map[string]any) (int, error) {
		saves++
		return saves, nil
	})
	projects := filament.NewResource[project]().Actions(prioritize)
	action, err := actions.Lookup(projects, "prioritize")
	if err != nil {
		t.Fatal(err)
	}
	positions := []int{1, 2, 3, 4, 5, 6}
	table := tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumnFromAttribute(positionBinding{position})).
		List(filament.NewRecordList().DefaultGroup("name")).
		Paginated(2).PaginatedWhileReordering(true).Reorderable("position").ReorderRecordsUsing(action).
		Records(func(ctx *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
			if ctx.Request().Header.Get("Hide") != "" && (options.IsReordering || options.Sort == "position") {
				t.Fatal("a denied position was used for sorting")
			}
			if options.IsReordering && (options.Grouping != nil || options.GroupingDirection != "" || options.Sort != "position" || options.Direction != "asc") {
				t.Fatalf("got %+v, want an ungrouped page in position order", options)
			}
			var rows []filament.Record
			for index := (options.Page - 1) * options.PerPage; index < options.Page*options.PerPage; index++ {
				rows = append(rows, filament.Record{Key: strconv.Itoa(index + 1), Attributes: map[string]any{"position": positions[index]}})
			}

			page := pagination.Page{Number: options.Page, Size: options.PerPage}
			if ctx.Request().Header.Get("Wrong-Page") == strconv.Itoa(options.Page) {
				page.Number++
			}
			if ctx.Request().Header.Get("Wrong-Size") == strconv.Itoa(options.Page) {
				page.Size++
			}

			return pagination.New(rows, len(positions), page), nil
		}).BeforeReordering(func(*filament.Context, []string) error {
		hooks++
		return nil
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(table)))).ActingAs(&projectUser{ID: 1})
	read := call("table", "getRecords", map[string]any{"page": 2, "reordering": true}, nil)
	client.WithHeader("Hide", "yes").PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.reorderRecordsTriggerAction").AssertJSONMissingPath("result.reorderToken")
	token := reorderToken(t, client.PostJSON(methodsURL, read), "3", "4")
	save := call("table", "reorderTable", map[string]any{
		"reordering": true, "page": 2, "grouping": "name", "groupingDirection": "desc", "reorderToken": token, "movedKey": "4", "toIndex": 0,
	}, nil)
	for _, header := range []string{"Hide", "View", "Update"} {
		client.WithHeader(header, "yes").PostJSON(methodsURL, save).AssertForbidden()
	}
	for _, page := range []string{"1", "2", "3"} {
		client.WithHeader("Wrong-Page", page).PostJSON(methodsURL, save).AssertConflict()
		client.WithHeader("Wrong-Size", page).PostJSON(methodsURL, save).AssertConflict()
	}
	positions[1] = 3
	client.PostJSON(methodsURL, save).AssertUnprocessable()
	positions[1], positions[4] = 2, 4
	client.PostJSON(methodsURL, save).AssertUnprocessable()
	positions[4] = 5
	client.PostJSON(methodsURL, save).AssertOK()
	if hooks != 1 || saves != 1 {
		t.Fatalf("got %d hooks and %d saves, want one of each", hooks, saves)
	}
}

func TestTableReorderingReusesTheRegisteredActionForCustomRecords(t *testing.T) {
	type input struct {
		Order     []string `json:"order"`
		Positions []int    `json:"positions"`
	}
	var calls []input
	prioritize := actions.NewAction("prioritize").AuthorizeUsing(func(ctx *filament.Context) error {
		return auth.Allow(ctx.Request().Header.Get("Deny") == "")
	}).InputHandler(func(_ context.Context, data input) (int, error) {
		calls = append(calls, data)
		return len(data.Order), nil
	})
	projects := filament.NewResource[project]().Actions(prioritize)
	action, err := actions.Lookup(projects, "prioritize")
	if err != nil {
		t.Fatal(err)
	}
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Records(func(_ *filament.Context, options filament.ListOptions) ([]filament.Record, error) {
		if options.IsPaginated || options.IsReordering && options.Sort != "position" {
			t.Fatalf("unexpected custom options: %+v", options)
		}

		return []filament.Record{{Key: "01"}, {Key: "1"}}, nil
	}).Reorderable("position").ReorderRecordsUsing(action).BeforeReordering(func(ctx *filament.Context, _ []string) error {
		if ctx.Request().Header.Get("Deny") != "" {
			t.Fatal("denied action ran a hook")
		}

		return nil
	}).ReorderRecordsTriggerAction(func(ctx *filament.Context, action *actions.Action, active bool) {
		if ctx.PanelID() != "admin" {
			t.Fatalf("got panel %q, want admin", ctx.PanelID())
		}
		action.Button().Icon("").Label("Prioritize")
		if active {
			action.Label("Done")
		}
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(table)))).ActingAs(&projectUser{ID: 1})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.reorderRecordsTriggerAction.props.label", "Prioritize").
		AssertPropMissing("page.schema.0.props.reorderRecordsTriggerAction.props.icon")
	arguments := map[string]any{"reordering": true}
	token := reorderToken(t, client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertOK().
		AssertJSONPath("result.reorderRecordsTriggerAction.props.label", "Done").AssertJSONPath("result.reorderRecordsTriggerAction.props.trigger", "button"), "01", "1")
	data := input{[]string{"1", "01"}, []int{1, 2}}
	arguments["reorderToken"], arguments["movedKey"], arguments["toIndex"] = token, "1", 0
	client.WithHeader("Deny", "yes").PostJSON(methodsURL, call("table", "reorderTable", arguments, nil)).AssertForbidden()
	client.PostJSON(methodsURL, call("table", "reorderTable", arguments, nil)).AssertOK()
	if _, err := prioritize.Run(auth.WithUser(client.Context(), &projectUser{ID: 1}), projects, data); err != nil {
		t.Fatal(err)
	}
	if diff := gocmp.Diff([]input{data, data}, calls); diff != "" {
		t.Fatal(diff)
	}
	projects.Actions()
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.reorderRecordsTriggerAction")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"reordering": true}, nil)).AssertOK().
		AssertJSONMissingPath("result.reorderRecordsTriggerAction").AssertJSONMissingPath("result.reorderToken").
		AssertJSONPath("result.records.0.key", "01")
	client.PostJSON(methodsURL, call("table", "reorderTable", arguments, nil)).AssertNotFound()
}

func TestTableReorderingHonorsTenantOwnershipEvenOnSharedReadTables(t *testing.T) {
	var observed []int64
	projects := filament.NewResource[tenantProject]().Slug("projects").Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Reorderable("position")).
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			var err error
			observed, err = query.OrderBy("id").Pluck[int64](ctx, "id")
			if err != nil {
				t.Fatal(err)
			}

			return model.Query[tenantProject]().WhereEq("id", 11).OrWhere("id", ">", 11)
		})
	shared := filament.NewResource[tenantProject]().Slug("shared").ScopeToTenant(false).Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Reorderable("position"))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects, shared).
		Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable(), shared.GetTable())))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	seedOrder(t, client, cases.Projects)
	for _, visit := range cases.Visits {
		if visit.Status != 200 {
			continue
		}
		methods := client.Get(visit.Path).AssertOK().Prop[string]("page.methodsUrl")
		arguments := map[string]any{"reordering": true}
		read := call("projects", "getRecords", arguments, nil)
		keys := tenantKeys(visit.Projects)
		token := reorderToken(t, client.PostJSON(methods, read), keys...)
		if diff := gocmp.Diff(visit.Projects, observed); diff != "" {
			t.Fatal(diff)
		}
		save := func(component, token, movedKey string) *webtest.Response {
			return client.PostJSON(methods, call(component, "reorderTable", map[string]any{"reordering": true, "movedKey": movedKey, "toIndex": 0, "reorderToken": token}, nil))
		}
		save("projects", token, tenantKeys(visit.Sponsored)[0]).AssertConflict()
		save("projects", token, keys[len(keys)-1]).AssertOK()
		assertPositions(t, client, []int{2, 0, 1})
		sharedToken := reorderToken(t, client.PostJSON(methods, call("shared", "getRecords", arguments, nil)), "12", "13", "11")
		save("shared", sharedToken, "13").AssertNotFound()
		assertPositions(t, client, []int{2, 0, 1})
	}
}

func TestTableReorderingProtectsBothResourceAndPanelTenantColumns(t *testing.T) {
	sponsored := filament.NewResource[tenantProject]().Slug("sponsored").TenantOwnershipRelationshipName("Sponsor").
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(sponsored).
		Pages(filament.NewPage("projects").Content(filament.NewSchema(
			sponsored.GetTable().Key("sponsor").Reorderable("sponsor_id"),
			sponsored.GetTable().Key("organization").Reorderable("organization_id"),
		)))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	seedTenants(t, client)
	seedOrder(t, client, []db.Values{{"id": 11, "organization_id": 1, "sponsor_id": 1}, {"id": 12, "organization_id": 1, "sponsor_id": 1}})
	methods := client.Get("/app/north/projects").AssertOK().Prop[string]("page.methodsUrl")
	for _, key := range []string{"sponsor", "organization"} {
		arguments := map[string]any{"reordering": true}
		arguments["reorderToken"] = reorderToken(t, client.PostJSON(methods, call(key, "getRecords", arguments, nil)), "11", "12")
		arguments["movedKey"], arguments["toIndex"] = "12", 0
		client.PostJSON(methods, call(key, "reorderTable", arguments, nil)).AssertForbidden()
	}
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "organization_id": 1, "sponsor_id": 1})
}

func TestTableReorderingRendersTheTriggerAsAnActionIndependentlyOfTableAccess(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Query[tenantProject](model.Query[tenantProject]()).
		Reorderable("position").ReorderRecordsTriggerAction(func(ctx *filament.Context, _ *actions.Action, active bool) *actions.Action {
		ctx.Set("hideTrigger", true)

		return actions.NewAction("prioritize").Disabled(active).ExtraAttributes(map[string]string{"data-topic": "tasks"}).
			Hidden(func(ctx *filament.Context) (bool, error) {
				return ctx.Get("hideTrigger") != nil || ctx.Request().Header.Get("Hide") != "", nil
			}).
			AuthorizeUsing(func(ctx *filament.Context) error { return auth.Allow(ctx.Request().Header.Get("Deny") == "") })
	})
	client := newPage(t, table).ActingAs(&projectUser{ID: 1})
	read := call("table", "getRecords", map[string]any{"reordering": true}, nil)
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.reorderRecordsTriggerAction.key", "table.prioritize").
		AssertJSONPath("result.reorderRecordsTriggerAction.props.disabled", true).
		AssertJSONPath("result.reorderRecordsTriggerAction.props.extraAttributes.data-topic", "tasks")
	for _, header := range []string{"Hide", "Deny"} {
		client.WithHeader(header, "yes").PostJSON(methodsURL, read).AssertOK().
			AssertJSONMissingPath("result.reorderRecordsTriggerAction").AssertJSONPath("result.reordering", true)
	}
}

func TestTableReorderingLocalizesTriggersAndRespectsDisabledAncestors(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), "ar")))
	})
	table := func() *tables.Table {
		return tables.NewTable().Columns(tables.NewTextColumn("name")).Query[tenantProject](model.Query[tenantProject]()).Reorderable("position")
	}
	page := filament.NewPage("edit").Content(filament.NewSchema(table(),
		schemas.NewSection("Locked").Disabled(true).Schema([]filament.Component{table().Key("locked")}),
		tables.NewReorderRecordsTrigger(), tables.NewReorderingIndicator(),
	))
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Pages(page))
	read := call("table", "getRecords", map[string]any{"reordering": true}, nil)
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONMissingPath("result.reorderRecordsTriggerAction")
	client = client.ActingAs(&projectUser{ID: 1})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.reorderRecordsTriggerAction.props.label", "إعادة ترتيب السجلات").
		AssertProp("page.schema.2.type", "table-reorder-trigger").AssertProp("page.schema.3.type", "table-reordering-indicator")
	client.PostJSON(methodsURL, read).AssertOK().AssertJSONPath("result.reorderRecordsTriggerAction.props.label", "إنهاء إعادة ترتيب السجلات")
	client.PostJSON(methodsURL, call("locked", "getRecords", map[string]any{"reordering": true}, nil)).AssertOK().AssertJSONMissingPath("result.reorderToken")
	client.PostJSON(methodsURL, call("locked", "reorderTable", map[string]any{"reordering": true, "movedKey": "11", "toIndex": 0, "reorderToken": "forged"}, nil)).AssertForbidden()
}
