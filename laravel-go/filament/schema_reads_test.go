package filament_test

import (
	"context"
	"database/sql"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
)

type displayProject struct {
	ID             int64
	OrganizationID int64 `json:"-"`
	Name           displayName
	Email          string
	Budget         int64
	TasksCount     int64
	Organization   *displayOrganization `model:"belongs_to"`
	Tasks          []displayTask        `model:"has_many,foreign_key=project_id"`
	CurrentTasks   []displayTask        `model:"has_many,foreign_key=project_id,scope=Current"`
	HiddenTasks    []displayTask        `model:"has_many,foreign_key=project_id" json:"-"`
}

func (displayProject) TableName() string { return "schema_projects" }

type displayOrganization struct {
	ID    int64
	Name  displayName
	Email string
}

type displayTask struct {
	ID        displayTaskID
	ProjectID int64
	Amount    *int64
	Title     string
	Open      bool
	DeletedAt *string `json:"-"`
}

func (displayTask) Current(query *model.Builder[displayTask]) *model.Builder[displayTask] {
	return query.WhereNull("deleted_at")
}

type displayTaskID int64

func (id *displayTaskID) Scan(value any) error {
	var key sql.NullInt64
	if err := key.Scan(value); err != nil {
		return err
	}
	displayScans["tasks"]++
	*id = displayTaskID(key.Int64)

	return nil
}

type displayName string

var displayScans map[string]int

func (n *displayName) Scan(value any) error {
	var name sql.NullString
	if err := name.Scan(value); err != nil {
		return err
	}
	displayScans[name.String]++
	*n = displayName(name.String)

	return nil
}

// schemaReadsMigration creates the schema read tests' tables before each test's transaction starts. MySQL can't
// read a temporary table twice in one query, and commits a transaction that creates an ordinary table.
var schemaReadsMigration = db.Migration{Name: "2026_12_23_000002_create_schema_read_test_tables", Run: func(ctx context.Context) error {
	for _, statement := range []string{
		"create table schema_projects (id integer primary key, organization_id integer, name text, email varchar(255) default 'parent@example.org', budget integer, tasks_count integer default 98765)",
		"create table display_organizations (id integer primary key, name text, email text)",
		"create table display_tasks (id integer primary key, project_id integer, amount bigint, title text, open boolean, deleted_at text)",
	} {
		if _, err := db.Exec(ctx, statement); err != nil {
			return err
		}
	}

	return nil
}}

type schemaReads struct {
	Organizations, Tasks []db.Values
	Related              struct {
		Tasks  []db.Values
		Search string
		Orders []struct {
			Column, Direction string
			First             int
		}
	}
	Pages []struct {
		Size                int
		Organization, Tasks bool
		First               []any
	}
}

func schemaReadCases(t *testing.T) schemaReads {
	t.Helper()
	data, err := os.ReadFile("../../conformance/schema-reads.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases schemaReads
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	return cases
}

func displayProjects() *filament.Resource[displayProject] {
	return filament.NewResource[displayProject]().Slug("projects").Relationships(
		filament.NewRelationship[displayOrganization]("organization"),
		filament.NewRelationship[displayTask]("tasks"),
	)
}

func (s schemaReads) client(t *testing.T, queries *[]string, projects *filament.Resource[displayProject], components ...filament.Component) *laraveltest.Client {
	t.Helper()
	panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(components))
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "projects") || strings.Contains(query.SQL, "display_") {
			*queries = append(*queries, query.SQL)
		}
	}, panel)
	ctx := client.Context()
	if err := db.Table("display_organizations").Insert(ctx, s.Organizations...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("display_tasks").Insert(ctx, s.Tasks...); err != nil {
		t.Fatal(err)
	}
	var rows []db.Values
	for id := 1; id <= 100; id++ {
		name, organization := "Oak", 7
		if id == 2 {
			name, organization = "Ash", 9
		}
		rows = append(rows, db.Values{"id": id, "organization_id": organization, "name": name, "budget": 60})
	}
	if err := db.Table("schema_projects").Insert(ctx, rows...); err != nil {
		t.Fatal(err)
	}
	*queries, displayScans = nil, map[string]int{}

	return client
}

func TestResourceTablesLoadOnlyRequestedColumnsAndRelationshipsForThePage(t *testing.T) {
	cases := schemaReadCases(t)
	for _, test := range cases.Pages {
		t.Run(fmt.Sprintf("size=%d/organization=%t/tasks=%t", test.Size, test.Organization, test.Tasks), func(t *testing.T) {
			projects := displayProjects().Table(tables.NewTable().Columns(
				tables.NewTextColumn("name").Toggleable(true).Sortable(true).Searchable(true).SearchableIsIndividual(true),
				tables.NewTextColumn("organization.name").Toggleable(true).ToggledHiddenByDefault(!test.Organization),
				tables.NewTextColumn("tasks_count").Counts("tasks").Toggleable(true).ToggledHiddenByDefault(!test.Tasks),
				tables.NewTextColumn("budget").Toggleable(true).ToggledHiddenByDefault(true),
			).Paginated(test.Size))
			var queries []string
			client := cases.client(t, &queries, projects, projects.GetTable())
			response := client.Get(editPage).AssertOK().AssertDontSee("@example.com").AssertPropCount("page.schema.0.props.records", test.Size)
			for index, state := range test.First {
				response.AssertProp(fmt.Sprintf("page.schema.0.props.records.0.cells.%d.props.state", index), state)
			}
			wantQueries, wantOwners := 2, 0
			if test.Organization {
				wantQueries, wantOwners = 3, 2
			}
			if len(queries) != wantQueries || displayScans["Oak"]+displayScans["Ash"] != test.Size || displayScans["North"]+displayScans["South"] != wantOwners || displayScans["tasks"] != 0 {
				t.Fatalf("got scans %v and queries %v, want %d projects, %d owners and %d queries", displayScans, queries, test.Size, wantOwners, wantQueries)
			}
			if strings.Contains(queries[1], "organization_id") != test.Organization || strings.Contains(queries[1], "display_tasks") != test.Tasks || strings.Contains(queries[1], "budget") || test.Organization && strings.Contains(queries[2], "email") {
				t.Fatalf("unexpected selected columns: %v", queries)
			}
			client.PostJSON(editPage, call("projects", "getRecords", map[string]any{
				"columnManager": map[string]any{"reordered": false, "columns": []map[string]any{{"name": "name", "visible": false}}},
				"search":        "A", "columnSearches": map[string]string{"name": "sh"}, "sort": "name",
			}, nil)).AssertOK().AssertJSONPath("result.search", "A").AssertJSONPath("result.columnSearches.name", "sh").
				AssertJSONPath("result.sort", "name").AssertJSONPath("result.sorts.0.name", "name").
				AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "2")
			if displayScans["Oak"]+displayScans["Ash"] != test.Size {
				t.Fatalf("searching and sorting by a hidden column loaded its values: %v", displayScans)
			}
			page, err := projects.Paginate(client.Context())
			if err != nil || len(page.Items()[0].Attributes) != 2 || page.Items()[0].Attributes["budget"] != int64(60) || page.Items()[0].Attributes["name"] != displayName("Oak") {
				t.Fatalf("expected both bound attributes in direct reads, got %v, %v", page, err)
			}
		})
	}
}

func TestResourceTableBatchesRelatedListsAndCountsForFiftyRows(t *testing.T) {
	cases := schemaReadCases(t)
	cases.Tasks = []db.Values{
		{"id": 1, "project_id": 1, "title": "Design", "amount": 0},
		{"id": 2, "project_id": 1, "title": "Build", "amount": 5},
		{"id": 3, "project_id": 2, "title": "Test", "amount": 3},
		{"id": 4, "project_id": 2, "title": "  ", "amount": 3},
	}
	projects := displayProjects().List(filament.NewRecordList().Groups([]string{"organization.id", "tasks.title"})).Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("organization.id"), filament.NewAttribute("organization.name"), filament.NewAttribute("tasks.title"), filament.NewAttribute("tasks.amount"), filament.NewAttribute("tasks_count"),
	}).Table(tables.NewTable().Columns(
		tables.NewTextColumn("organization.name"), tables.NewTextColumn("tasks.title"), tables.NewTextColumn("tasks.amount"), tables.NewTextColumn("tasks_count").Counts("tasks").Sortable(true),
	).Paginated(50))
	var queries []string
	client := cases.client(t, &queries, projects, projects.GetTable(), infolists.NewTextEntry("tasks.title").Key("titles").Subject(projects.GetRecordSubject(1)).LazyLoaded(true))
	client.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.records", 50).
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "North").
		AssertProp("page.schema.0.props.records.0.cells.1.props.items.0.state", "Design").
		AssertProp("page.schema.0.props.records.0.cells.1.props.items.1.state", "Build").
		AssertProp("page.schema.0.props.records.0.cells.2.props.items.0.state", 0).
		AssertProp("page.schema.0.props.records.0.cells.3.props.state", 2).
		AssertPropCount("page.schema.0.props.records.1.cells.1.props.items", 1).
		AssertPropCount("page.schema.0.props.records.1.cells.2.props.items", 2).
		AssertProp("page.schema.0.props.records.2.cells.1.props.state", nil)
	if len(queries) != 4 || displayScans["tasks"] != 4 || displayScans["North"] != 1 || displayScans["South"] != 1 {
		t.Fatalf("got scans %v and queries %v, want count, page and one query for each relationship", displayScans, queries)
	}
	queries = nil
	client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"grouping": "organization.id", "sort": "tasks_count"}, nil)).AssertOK().AssertJSONPath("result.records.0.group.key", "7")
	if len(queries) != 4 {
		t.Fatalf("grouping and displaying the organization should share a query, got %v", queries)
	}
	client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"grouping": "tasks.title"}, nil)).AssertUnprocessable()
	client.PostJSON(editPage, call("titles", "filament:load", nil, nil)).AssertOK().AssertSee("Design").AssertSee("Build")
}

func TestResourceTableSearchesAndOrdersRelatedValuesBeforePagination(t *testing.T) {
	cases := schemaReadCases(t)
	cases.Tasks = cases.Related.Tasks
	for _, task := range cases.Tasks {
		task["open"] = task["open"] == float64(1)
	}
	projects := displayProjects().Table(tables.NewTable().Columns(
		tables.NewTextColumn("name").Searchable(true),
		tables.NewTextColumn("organization.name").Sortable(true).Searchable(true),
		tables.NewTextColumn("tasks.title").Sortable(true).Searchable(true).SearchableIsIndividual(true),
		tables.NewTextColumn("open_tasks").CountsWhere("tasks", func(_ *filament.Context, query *model.Builder[displayTask]) *model.Builder[displayTask] {
			return query.WhereEq("open", true)
		}).Sortable(true).Searchable(true).SearchableIsIndividual(true),
	).Paginated(1).DefaultSort("open_tasks").DefaultSortDirection(db.Desc))
	var queries []string
	client := cases.client(t, &queries, projects, projects.GetTable())
	page := filamenttest.Page(t, client, editPage).AssertCanSeeTableRecords(2).SearchTable(cases.Related.Search)
	for _, order := range cases.Related.Orders {
		direction, err := db.ParseDirection(order.Direction)
		if err != nil {
			t.Fatal(err)
		}
		page.SortTable(order.Column, direction).AssertCanSeeTableRecords(order.First)
	}
	page.SearchTable("South Design").AssertCanSeeTableRecords(2).
		SearchTableColumns(map[string]string{"open_tasks": "1"}).AssertCountTableRecords(0).
		SearchTable("").AssertCountTableRecords(1).AssertCanSeeTableRecords(1).
		SearchTableColumns(map[string]string{"tasks.title": "Review 50%"}).AssertCountTableRecords(1).AssertCanSeeTableRecords(1).
		SearchTableColumns(nil).SearchTable("2").AssertCanSeeTableRecords(2).
		SearchTable("").SearchTableColumns(map[string]string{"open_tasks": "0"}).AssertCountTableRecords(98)
}

func TestResourceTableResolvesMappedSearchAndOrderFieldsOnTheSameRelationship(t *testing.T) {
	for _, allowed := range []bool{true, false} {
		t.Run(fmt.Sprintf("allowed=%t", allowed), func(t *testing.T) {
			cases := schemaReadCases(t)
			cases.Organizations[0]["email"] = "z@example.org"
			cases.Organizations[1]["email"] = "a@example.org"
			only := []string{"email", "organization.name", "tasks.id"}
			if allowed {
				only = append(only, "organization.email")
			}
			projects := displayProjects().List(filament.NewRecordList().Only(only...)).Table(tables.NewTable().Columns(
				tables.NewTextColumn("organization.name").Searchable([]string{"email", "tasks.id"}).SearchableIsIndividual(true).Sortable([]string{"email", "name"}),
			).Paginated(1).DefaultSort("organization.name"))
			var queries []string
			client := cases.client(t, &queries, projects, projects.GetTable())
			page := filamenttest.Page(t, client, editPage)
			if allowed {
				page.AssertCanSeeTableRecords(2).SortTable("organization.name", db.Desc).AssertCanSeeTableRecords(100).
					SearchTableColumns(map[string]string{"organization.name": "a@example"}).AssertCountTableRecords(1).AssertCanSeeTableRecords(2).
					SearchTableColumns(nil)
			} else {
				page.AssertCanSeeTableRecords(1).SearchTable("a@example").AssertCountTableRecords(0)
				client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"sort": "organization.name"}, nil)).AssertUnprocessable()
			}
			page.SearchTable("parent@example").AssertCountTableRecords(0).SearchTable("9").AssertCountTableRecords(1).AssertCanSeeTableRecords(2)
			direct, err := projects.Paginate(client.Context())
			if err != nil || direct.Items()[0].Key != int64(1) {
				t.Fatalf("got direct page %v, %v, want key order without the table's related default", direct, err)
			}
		})
	}
}

func TestResourceTableRequiresRelatedAccessForNamedAndCustomSorts(t *testing.T) {
	for _, allowed := range []bool{true, false} {
		t.Run(fmt.Sprintf("allowed=%t", allowed), func(t *testing.T) {
			byName := func(_ context.Context, query *model.Builder[displayProject], direction db.Direction) *model.Builder[displayProject] {
				return query.OrderByDirection("name", direction)
			}
			projects := displayProjects().Table(tables.NewTable().Columns(
				tables.NewTextColumn("organization.name").SortableQuery(byName),
				tables.NewTextColumn("total").Counts("tasks"),
			).SortQuery("total", byName).Paginated(1).DefaultSort("total"))
			if !allowed {
				projects.WithoutRelationships()
			}
			var queries []string
			client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
			page := filamenttest.Page(t, client, editPage)
			if allowed {
				page.AssertCanSeeTableRecords(2).SortTable("organization.name").AssertCanSeeTableRecords(2).SortTable("total").AssertCanSeeTableRecords(2)
				return
			}
			page.AssertCanSeeTableRecords(1)
			for _, name := range []string{"organization.name", "total"} {
				client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"sort": name}, nil)).AssertUnprocessable()
			}
		})
	}
}

func TestResourceTableNarrowsEachAggregateWithinTheRelationshipScope(t *testing.T) {
	cases := schemaReadCases(t)
	cases.Tasks = []db.Values{
		{"id": 1, "project_id": 1, "open": true, "amount": 2, "deleted_at": nil},
		{"id": 2, "project_id": 1, "open": true, "amount": 6, "deleted_at": nil},
		{"id": 3, "project_id": 1, "open": false, "amount": 7, "deleted_at": nil},
		{"id": 4, "project_id": 1, "open": true, "amount": 100, "deleted_at": "2026-01-01"},
		{"id": 5, "project_id": 2, "open": false, "amount": 4, "deleted_at": nil},
	}
	open := func(_ *filament.Context, query *model.Builder[displayTask]) *model.Builder[displayTask] {
		return query.WhereEq("open", true).OrWhereEq("amount", 100)
	}
	projects := displayProjects().Relationships(filament.NewRelationship[displayTask]("current_tasks")).Table(tables.NewTable().Columns(
		tables.NewTextColumn("all").CountsWhere("current_tasks", open).Counts("current_tasks"),
		tables.NewTextColumn("open").CountsWhere(func(*filament.Context) (string, error) { return "current_tasks", nil }, open),
		tables.NewTextColumn("closed").CountsWhere("current_tasks", func(_ *filament.Context, query *model.Builder[displayTask]) *model.Builder[displayTask] {
			return query.WhereEq("open", false)
		}),
		tables.NewTextColumn("has_open").ExistsWhere("current_tasks", open),
		tables.NewTextColumn("total").SumWhere("current_tasks", "amount", open).Searchable(true).Sortable(true),
		tables.NewTextColumn("average").AvgWhere("current_tasks", "amount", open),
		tables.NewTextColumn("low").MinWhere("current_tasks", "amount", open),
		tables.NewTextColumn("high").MaxWhere("current_tasks", "amount", open),
		tables.NewTextColumn("matched").CountsWhere("current_tasks", func(_ *filament.Context, query *model.Builder[displayTask]) *model.Builder[displayTask] {
			return query.Join("display_organizations", "display_organizations.id", "=", "amount")
		}),
	))
	var queries []string
	client := cases.client(t, &queries, projects, projects.GetTable())
	page := filamenttest.Page(t, client, editPage)
	for index, row := range [][]any{{3, 2, 1, true, 8, 4, 2, 6, 1}, {1, 0, 1, false, nil, nil, nil, nil, 0}} {
		for position, name := range []string{"all", "open", "closed", "has_open", "total", "average", "low", "high", "matched"} {
			page.AssertTableColumnStateSet(name, row[position], index+1)
		}
	}
	if len(queries) != 2 {
		t.Fatalf("got queries %v, want count and page", queries)
	}
	page.SearchTable("108").AssertCountTableRecords(0).SearchTable("8").AssertCanSeeTableRecords(1)
}

func TestResourceTableKeepsScopedPivotLinksWithTheirOwnParent(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Relationships(filament.NewRelationship[linkMember]("editors")).Table(tables.NewTable().Columns(
		tables.NewTextColumn("editors.name").Searchable(true).Sortable(true),
		tables.NewTextColumn("editors_count").Counts("editors").SearchableIsIndividual(true).Sortable(true),
	))
	client := newClient(t, filament.NewPanel("admin").Resources(teams).Pages(filament.NewPage("edit").Content(filament.NewSchema(teams.GetTable()))))
	example := relationshipActionExample(t)
	example.seed(t, client)
	if err := db.Table("team_links").Insert(client.Context(), db.Values{"team_id": 2, "member_id": example.Linked, "editor": true}); err != nil {
		t.Fatal(err)
	}
	filamenttest.Page(t, client, editPage).AssertTableColumnStateSet("editors_count", 0, 1).AssertTableColumnStateSet("editors_count", 1, 2).
		SortTable("editors_count", db.Desc).AssertCanSeeTableRecordsInOrder(2, 1).
		SearchTable("Ada").AssertCountTableRecords(1).AssertCanSeeTableRecords(2).
		SearchTable("").SearchTableColumns(map[string]string{"editors_count": "1"}).AssertCountTableRecords(1).AssertCanSeeTableRecords(2)
}

type relatedAttribute string

func (a relatedAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).AuthorizeView(func(ctx *filament.Context) error {
		record, err := ctx.Subject[displayProject]()
		if err != nil {
			return err
		}

		return auth.Allow(record == nil || record.ID != 1)
	})
}

func TestResourceTableKeepsRelatedGroupHeadingsWithinColumnViewRules(t *testing.T) {
	for _, hidden := range []bool{false, true} {
		t.Run(fmt.Sprintf("hidden=%t", hidden), func(t *testing.T) {
			projects := displayProjects().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("organization.name")}).
				List(filament.NewRecordList().DefaultGroup("organization.name")).
				Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumnFromAttribute(relatedAttribute("organization.name")).Toggleable(true).ToggledHiddenByDefault(hidden)))
			var queries []string
			client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.key", "1").
				AssertProp("page.schema.0.props.records.0.group.title", "").
				AssertProp("page.schema.0.props.records.1.group.title", "North")
		})
	}
}

func TestResourceTableCannotSummarizeARestrictedRelatedAttribute(t *testing.T) {
	for _, test := range []struct {
		name   string
		source filament.ResourceAttribute
	}{
		{"unreadable", filament.NewAttribute("tasks.id").Readable(false)},
		{"group", filament.NewAttributeGroup("private").Readable(false).Attributes(filament.NewAttribute("tasks.id"))},
		{"view", filament.NewAttributeFromAttribute(relatedAttribute("tasks.id"))},
	} {
		t.Run(test.name, func(t *testing.T) {
			projects := displayProjects().Attributes([]filament.ResourceAttribute{filament.NewAttribute("total"), test.source}).Table(tables.NewTable().Columns(
				tables.NewTextColumn("total").Sum("tasks", "id").SearchableIsIndividual(true).Sortable(true),
			).DefaultSort("total").DefaultSortDirection(db.Desc))
			var queries []string
			client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
			client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.searchable").
				AssertProp("page.schema.0.props.records.0.key", "1").AssertProp("page.schema.0.props.records.0.cells.0.props.state", nil)
			client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"sort": "total"}, nil)).AssertUnprocessable()
			client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"columnSearches": map[string]string{"total": "9"}}, nil)).AssertUnprocessable()
			if strings.Contains(strings.Join(queries, " "), "display_tasks") {
				t.Fatalf("got queries %v, want no access to restricted tasks", queries)
			}
		})
	}
}

func TestResourceTableRefusesRelatedPredicatesWithoutUnconditionalReadAccess(t *testing.T) {
	projects := displayProjects().Relationships(
		filament.NewRelationship[displayTask]("tasks"), filament.NewRelationship[displayTask]("hidden_tasks"),
	).Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("tasks.id"), filament.NewAttributeFromAttribute(relatedAttribute("total")),
		filament.NewAttribute("tasks.deleted_at"), filament.NewAttribute("hidden"), filament.NewAttribute("unlisted"),
		filament.NewAttribute("capped"), filament.NewAttributeGroup("restricted").Readable(false).Attributes(filament.NewAttribute("grouped")),
	}).List(filament.NewRecordList().Only("tasks.id", "total", "tasks.deleted_at", "hidden", "unlisted", "grouped")).
		Table(tables.NewTable().Columns(
			tables.NewTextColumnFromAttribute(relatedAttribute("tasks.id")).SearchableIsIndividual(true).Sortable(true),
			tables.NewTextColumn("total").Counts("tasks").SearchableIsIndividual(true).Sortable(true),
			tables.NewTextColumn("tasks.deleted_at").SearchableIsIndividual(true).Sortable(true),
			tables.NewTextColumn("hidden").Counts("hidden_tasks").SearchableIsIndividual(true).Sortable(true),
			tables.NewTextColumn("unlisted").Counts("organization").SearchableIsIndividual(true).Sortable(true),
			tables.NewTextColumn("capped").Counts("tasks").SearchableIsIndividual(true).Sortable(true),
			tables.NewTextColumn("grouped").Counts("tasks").SearchableIsIndividual(true).Sortable(true),
		))
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
	response := client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.searchable").
		AssertProp("page.schema.0.props.records.1.cells.0.props.items.0.state", 9).
		AssertProp("page.schema.0.props.records.1.cells.1.props.state", 1)
	for index, name := range []string{"tasks.id", "total", "tasks.deleted_at", "hidden", "unlisted", "capped", "grouped"} {
		response.AssertProp(fmt.Sprintf("page.schema.0.props.records.0.cells.%d.props.state", index), nil).
			AssertPropMissing(fmt.Sprintf("page.schema.0.props.records.0.cells.%d.props.items", index))
		client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"sort": name}, nil)).AssertUnprocessable()
		client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"columnSearches": map[string]string{name: "1"}}, nil)).AssertUnprocessable()
	}
}

func TestResourceTableSearchesAndSortsHiddenRelationshipsWithoutLoadingTheirRows(t *testing.T) {
	projects := displayProjects().Table(tables.NewTable().Columns(
		tables.NewTextColumn("name").Searchable("tasks.id"),
		tables.NewTextColumn("organization.name").Sortable(true).Toggleable(true).ToggledHiddenByDefault(true),
		tables.NewTextColumn("total").Counts("tasks").Sortable(true).SearchableIsIndividual(true).Toggleable(true).ToggledHiddenByDefault(true),
	).Searchable([]string{"organization.name"}).Paginated(1))
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable(), projects.GetTable().Key("cursor").PaginationMode(filament.PaginationModeCursor))
	client.PostJSON(editPage, call("projects", "getRecords", map[string]any{
		"sort": "organization.name", "direction": "desc", "search": "South 9", "columnSearches": map[string]string{"total": "1"},
	}, nil)).AssertOK().AssertJSONPath("result.records.0.key", "2").AssertJSONCount("result.columns", 1)
	if len(queries) != 2 || displayScans["tasks"] != 0 || displayScans["South"] != 0 {
		t.Fatalf("got scans %v and queries %v, want only count and page", displayScans, queries)
	}
	for _, name := range []string{"organization.name", "total"} {
		client.PostJSON(editPage, call("cursor", "getRecords", map[string]any{"sort": name}, nil)).AssertUnprocessable()
	}
}

func TestResourceTableHiddenColumnsSupplyRequestedValuesWithoutResolvingTheirOwnInputs(t *testing.T) {
	reads := 0
	projects := displayProjects().Table(tables.NewTable().Columns(
		tables.NewTextColumn("summary").Requires("organization.name", "tasks_count").State(func(_ *filament.Context, record filament.Record) (any, error) {
			return fmt.Sprintf("%v: %v", record.Attributes["organization.name"], record.Attributes["tasks_count"]), nil
		}),
		tables.NewTextColumn("organization.name").Toggleable(true).ToggledHiddenByDefault(true),
		tables.NewTextColumn("tasks_count").Counts("tasks").Toggleable(true).ToggledHiddenByDefault(true).Requires(func(*filament.Context) ([]string, error) {
			reads++

			return []string{"budget"}, nil
		}),
	))
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
	client.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 1).
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "North: 2")
	if reads != 0 || strings.Contains(strings.Join(queries, " "), "budget") {
		t.Fatalf("resolved hidden inputs: %d reads, %v", reads, queries)
	}
	client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"columnManager": map[string]any{
		"reordered": false, "columns": []map[string]any{{"name": "tasks_count", "visible": true}},
	}}, nil)).AssertOK().AssertJSONCount("result.columns", 2)
	if reads != 1 {
		t.Fatalf("got %d input reads, want one after showing the column", reads)
	}
}

func TestResourceTableHiddenBindingsRemainAvailableOnlyToAuthorizedCalculationsAndRowLinks(t *testing.T) {
	for _, test := range []struct{ declared, allowed bool }{{true, true}, {false, true}, {true, false}} {
		t.Run(fmt.Sprintf("declared=%t/allowed=%t", test.declared, test.allowed), func(t *testing.T) {
			funded := tables.NewTextColumn("funded").State(func(_ *filament.Context, record filament.Record) (any, error) {
				return record.Attributes["budget"] == int64(60), nil
			})
			if test.declared {
				funded.Requires("name")
			}
			projects := displayProjects().Attributes([]filament.ResourceAttribute{
				filament.NewAttribute("name"), filament.NewAttribute("budget").Readable(test.allowed),
			}).Table(tables.NewTable().Columns(
				tables.NewTextColumn("name"), funded,
				tables.NewTextColumn("budget").Toggleable(true).ToggledHiddenByDefault(true),
			).ReorderableColumns(true).RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
				return fmt.Sprintf("/projects/%v?funded=%t", record.Key, record.Attributes["budget"] == int64(60)), nil
			}))
			var queries []string
			client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
			client.Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 2).
				AssertProp("page.schema.0.props.records.0.cells.1.props.state", test.allowed)
			if len(queries) != 2 || strings.Contains(queries[1], "budget") != test.allowed {
				t.Fatalf("unexpected reads: %v", queries)
			}
			client.PostJSON(editPage, call("projects", "openRecord", map[string]any{"key": "1"}, nil)).AssertOK().
				AssertJSONPath("result", fmt.Sprintf("/projects/1?funded=%t", test.allowed))
			if !test.allowed {
				client.PostJSON(editPage, call("projects", "getRecords", map[string]any{"columnManager": map[string]any{
					"reordered": true, "columns": []map[string]any{{"name": "budget", "visible": true}},
				}}, nil)).AssertOK().AssertDontSee("budget").AssertJSONCount("result.columns", 2)
			}
		})
	}
}

func TestTableProjectsPlainQueriesAndPreservesApplicationEagerLoads(t *testing.T) {
	for _, eager := range []bool{false, true} {
		t.Run(fmt.Sprintf("eager=%t", eager), func(t *testing.T) {
			query := model.Query[displayProject]()
			wantQueries, wantOwners := 2, 0
			if eager {
				query = query.With("organization")
				wantQueries, wantOwners = 3, 2
			}
			table := tables.NewTable().Query[displayProject](query).Columns(tables.NewTextColumn("name")).Paginated(2)
			var queries []string
			client := schemaReadCases(t).client(t, &queries, displayProjects(), table)
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.cells.0.props.state", "Oak").AssertDontSee("@example.com")
			if len(queries) != wantQueries || displayScans["Oak"]+displayScans["Ash"] != 2 || displayScans["North"]+displayScans["South"] != wantOwners {
				t.Fatalf("got scans %v and queries %v, want 2 projects, %d owners and %d queries", displayScans, queries, wantOwners, wantQueries)
			}
			if !eager && (!strings.Contains(queries[1], "name") || strings.Contains(queries[1], "*") || strings.Contains(queries[1], "budget") || strings.Contains(queries[1], "organization_id")) {
				t.Fatalf("unexpected standalone projection: %v", queries)
			}
		})
	}
}

func TestResourceAPIReadsDeclaredStoredColumnsEvenWhenTheTableShowsAnAggregateInstead(t *testing.T) {
	projects := displayProjects().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("organization.name"), filament.NewAttribute("tasks_count"),
	}).Table(tables.NewTable().Columns(
		tables.NewTextColumn("name"), tables.NewTextColumn("organization.name"), tables.NewTextColumn("tasks_count").Counts("tasks"),
	)).List(filament.NewRecordList().Only("name", "organization.name", "tasks_count")).API(true)
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable())
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.cells.1.props.state", "North").AssertProp("page.schema.0.props.records.0.cells.2.props.state", 2)
	queries = nil
	record, err := projects.Find(client.Context(), 1)
	if err != nil || record == nil || len(record.Attributes) != 1 || record.Attributes["name"] != displayName("Oak") {
		t.Fatalf("expected only the project name from Find, got %v, %v", record, err)
	}
	page, err := projects.Paginate(client.Context())
	if err != nil || len(page.Items()[0].Attributes) != 1 || page.Items()[0].Attributes["name"] != displayName("Oak") {
		t.Fatalf("expected only the project name from Paginate, got %v, %v", page, err)
	}
	reader := client.ActingAs(&panelUser{ID: 1})
	stored := map[string]any{"name": "Oak", "tasks_count": 98765}
	reader.Get("/api/admin/projects").AssertOK().AssertJSONPath("data.0.attributes", stored)
	reader.Get("/api/admin/projects/1").AssertOK().AssertJSONPath("data.attributes", stored)
	if len(queries) != 6 || strings.Contains(strings.Join(queries, " "), "display_") {
		t.Fatalf("unexpected relationship reads: %v", queries)
	}
}

func TestResourceDisplaySettingsCanBeRemoved(t *testing.T) {
	inputs := func(*filament.Context) ([]string, error) { panic("removed inputs") }
	projects := displayProjects().WithoutRelationships().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("budget"), filament.NewAttribute("organization.name"),
	}).Table(tables.NewTable().Columns(
		tables.NewTextColumn("name").Counts("tasks").WithoutAggregate().Requires(inputs).WithoutRequires(),
		tables.NewTextColumn("organization.name"),
	))
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable(),
		infolists.NewTextEntry("funded").Subject(projects.GetRecordSubject(1)).Requires(inputs).WithoutRequires().State(func(ctx *filament.Context) (any, error) {
			values, err := ctx.Subject[map[string]any]()

			return len(*values) == 2 && (*values)["budget"] == int64(60), err
		}))
	client.Get(editPage).AssertOK().AssertDontSee("North").AssertProp("page.schema.0.props.records.0.cells.0.props.state", "Oak").AssertProp("page.schema.1.props.state", true)
	if len(queries) != 3 || strings.Contains(queries[1], "budget") || strings.Contains(strings.Join(queries, " "), "display_") {
		t.Fatalf("unexpected reads after resets: %v", queries)
	}
}

func TestResourceSubjectBatchesRelatedAttributesAcrossVisibleSections(t *testing.T) {
	projects := displayProjects().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("organization.name"), filament.NewAttribute("organization.email"), filament.NewAttribute("budget"),
	})
	unused := func(*filament.Context) ([]string, error) { panic("planned an unrendered entry") }
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, schemas.NewSection("Details").Schema(filament.NewSchema(
		schemas.NewSection("Name").Schema(filament.NewSchema(infolists.NewTextEntry("organization.name"))),
		schemas.NewSection("Private").Hidden(true).Schema(filament.NewSchema(infolists.NewTextEntry("hidden").Requires(unused))),
		schemas.NewSection("Later").Key("later").Schema(filament.NewSchema(infolists.NewTextEntry("later").Requires(unused)).LazyLoaded(true)),
		schemas.NewSection("Deferred").Key("deferred").LazyLoaded(true).Schema(filament.NewSchema(infolists.NewTextEntry("deferred").Requires(unused))),
		schemas.NewSection("Contact").Schema(filament.NewSchema(infolists.NewTextEntry("organization.email"))),
	).Subject(projects.GetRecordSubject(1))))
	client.Get(editPage).AssertOK().AssertSee("North").AssertSee("north@example.com")
	if len(queries) != 2 || displayScans["North"] != 1 || !strings.Contains(queries[1], "email") || !strings.Contains(queries[1], "name") {
		t.Fatalf("got scans %v and queries %v, want one project and one shared organization read", displayScans, queries)
	}
}

func TestColorEntriesOnlyDeduplicateListsProjectedFromResourceRelationships(t *testing.T) {
	cases := schemaReadCases(t)
	cases.Tasks = []db.Values{
		{"id": 1, "project_id": 1, "title": "#fff"},
		{"id": 2, "project_id": 1, "title": "#111"},
		{"id": 3, "project_id": 1, "title": "#fff"},
		{"id": 4, "project_id": 1, "title": " "},
	}
	projects := displayProjects().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("tasks.title"), filament.NewAttribute("tasks.amount"),
	})
	unused := func(*filament.Context) (bool, error) { panic("not a relationship list") }
	colors := []any{"#fff", "#fff"}
	var queries []string
	client := cases.client(t, &queries, projects, schemas.NewSection("Colors").Schema(filament.NewSchema(
		infolists.NewColorEntry("tasks.title").DistinctList(func(*filament.Context) (bool, error) { return true, nil }),
		infolists.NewColorEntry("tasks.title").DistinctList(true).DistinctList(false),
		infolists.NewColorEntry("tasks.title").Requires("tasks.title").State(colors).DistinctList(unused),
		infolists.NewColorEntry("tasks.amount").Default(colors).DistinctList(unused),
		infolists.NewColorEntry("tasks.title").State("#fff|#fff").Separator("|").DistinctList(unused),
		infolists.NewColorEntry("tasks.title").Subject(filament.NewMapSubject(map[string]any{
			"tasks": map[string]any{"title": colors},
		})).DistinctList(unused),
	).Subject(projects.GetRecordSubject(1))))
	const schema = "page.schema.0.schema."
	response := client.Get(editPage).AssertOK().
		AssertPropCount(schema+"0.props.items", 2).
		AssertProp(schema+"0.props.items.0.state", "#fff").
		AssertProp(schema+"0.props.items.1.state", "#111").
		AssertPropMissing(schema+"0.props.distinctList").
		AssertPropCount(schema+"1.props.items", 3)
	for index := 2; index < 6; index++ {
		response.AssertPropCount(fmt.Sprintf("%s%d.props.items", schema, index), 2)
	}
	if len(queries) != 2 || displayScans["tasks"] != 4 {
		t.Fatalf("got scans %v and queries %v, want one project and one shared task read", displayScans, queries)
	}
}

func TestResourceSummariesPreserveLargeIntegers(t *testing.T) {
	projects := displayProjects().Table(tables.NewTable().Columns(
		tables.NewTextColumn("total").Sum("tasks", "amount"),
		tables.NewTextColumn("low").Min("tasks", "amount"),
		tables.NewTextColumn("high").Max("tasks", "amount"),
	))
	cases := schemaReadCases(t)
	cases.Tasks = []db.Values{
		{"id": 1, "project_id": 1, "amount": int64(9007199254740993)},
		{"id": 2, "project_id": 1, "amount": int64(9007199254740997)},
	}
	var queries []string
	client := cases.client(t, &queries, projects, projects.GetTable())
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.cells.0.props.state", "18014398509481990").
		AssertProp("page.schema.0.props.records.0.cells.1.props.state", "9007199254740993").
		AssertProp("page.schema.0.props.records.0.cells.2.props.state", "9007199254740997")
}

func TestResourceSubjectDefersAndSharesAuthorizedReadsOnTheRequestedBranch(t *testing.T) {
	projects := displayProjects().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("organization.name"), filament.NewAttribute("organization.email"), filament.NewAttribute("budget"),
	}).AuthorizeRecordUsing(func(_ context.Context, record *displayProject) error {
		if record.Budget != 60 {
			return auth.DenyAsNotFound()
		}

		return nil
	})
	var queries []string
	client := schemaReadCases(t).client(t, &queries, projects, schemas.NewSection("Details").Key("details").Schema(filament.NewSchema(
		infolists.NewTextEntry("organization.name"), infolists.NewTextEntry("organization.email"),
		infolists.NewTextEntry("funded").Requires("budget").State(func(ctx *filament.Context) (any, error) {
			values, err := ctx.Subject[map[string]any]()
			return len(*values) == 1 && (*values)["budget"] == int64(60), err
		}),
		infolists.NewTextEntry("nested").Key("nested").LazyLoaded(true).Subject(projects.GetRecordSubject(2)).Requires(func(*filament.Context) ([]string, error) {
			panic("nested lazy entry read before requested")
		}),
	).Subject(projects.GetRecordSubject(1)).LazyLoaded(true)))
	client.Get(editPage).AssertOK()
	if len(queries) != 0 {
		t.Fatalf("read before load: %v", queries)
	}
	request := call("details", "filament:load", nil, nil)
	client.PostJSON(editPage, request).AssertOK().AssertSee("North").AssertSee("north@example.com").AssertDontSee("budget").AssertJSONPath("result.schema.2.props.state", true)
	if len(queries) != 2 || displayScans["North"] != 1 {
		t.Fatalf("expected one authorized lookup and one related read: %v", queries)
	}
	if _, err := db.Table("schema_projects").WhereEq("id", 1).Update(client.Context(), db.Values{"budget": 0}); err != nil {
		t.Fatal(err)
	}
	queries = nil
	client.PostJSON(editPage, request).AssertNotFound()
	if len(queries) != 1 {
		t.Fatalf("read a relationship after denial: %v", queries)
	}
}

func TestResourceTableInputsStayPrivateAndRespectTheRegisteredList(t *testing.T) {
	for _, test := range []struct {
		allowed, capped bool
	}{{true, false}, {false, false}, {true, true}} {
		t.Run(fmt.Sprintf("allowed=%t,capped=%t", test.allowed, test.capped), func(t *testing.T) {
			projects := filament.NewResource[displayProject]().Slug("projects").Attributes([]filament.ResourceAttribute{
				filament.NewAttribute("name"), filament.NewAttribute("budget").Readable(test.allowed),
				filament.NewAttribute("organization_id"), filament.NewAttribute("organization.name"),
			}).Table(tables.NewTable().Columns(
				tables.NewTextColumn("name"),
				tables.NewTextColumn("funded").Requires("status").Requires(func(*filament.Context) ([]string, error) {
					return []string{"budget", "organization_id", "organization.name"}, nil
				}).State(func(_ *filament.Context, record filament.Record) (any, error) {
					if record.Attributes["organization_id"] != nil || record.Attributes["organization.name"] != nil {
						return nil, fmt.Errorf("exposed hidden key or undeclared relationship: %v", record.Attributes)
					}

					return record.Attributes["budget"] == int64(60), nil
				}),
				tables.NewTextColumn("summary").State(func(_ *filament.Context, record filament.Record) (any, error) {
					return len(record.Attributes), nil
				}),
			))
			if test.capped {
				projects.List(filament.NewRecordList().Only("name"))
			}
			var queries []string
			client := schemaReadCases(t).client(t, &queries, projects, projects.GetTable().LazyLoaded(true),
				projects.GetTable().Key("other").LazyLoaded(true).Columns(tables.NewTextColumn("name").Requires(func(*filament.Context) ([]string, error) {
					panic("planned another table")
				})))
			client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.records")
			if len(queries) != 0 {
				t.Fatalf("read before load: %v", queries)
			}
			want := test.allowed && !test.capped
			client.PostJSON(editPage, call("projects", "filament:load", nil, nil)).AssertOK().AssertDontSee("budget").
				AssertJSONPath("result.props.records.0.cells.1.props.state", want).
				AssertJSONPath("result.props.records.0.cells.2.props.state", 1)
			if len(queries) != 2 || strings.Contains(queries[1], "budget") != want || strings.Contains(queries[1], "organization_id") {
				t.Fatalf("unexpected reads: %v", queries)
			}
		})
	}
}

func TestResourceSummariesRespectRelatedTenantOwnership(t *testing.T) {
	organizations := filament.NewResource[organization]().ScopeToTenant(false).
		Relationships(filament.NewRelationship[tenantProject]("projects")).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("total").Counts("projects").Sortable(true),
			tables.NewTextColumn("any").Exists("projects"),
			tables.NewTextColumn("first").Min("projects", "id"),
			tables.NewTextColumn("last").Max("projects", "id"),
			tables.NewTextColumn("mean").Avg("projects", "id"),
			tables.NewTextColumn("sum").Sum("projects", "id"),
			tables.NewTextColumn("projects.id").Searchable(true),
			tables.NewTextColumn("matching").CountsWhere("projects", func(_ *filament.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
				return query.WhereEq("id", 11).OrWhereEq("id", 13)
			}).SearchableIsIndividual(true).SearchableIsGlobal(false),
		))
	page := filament.NewPage("projects").Content([]filament.Component{organizations.GetTable()})
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(organizations).Pages(page)
	}
	client := newClient(t,
		panel("app").TenantSlugAttribute("slug").ScopeModelToTenantOwnershipRelationship[tenantProject]("sponsor"),
		panel("shared"),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, visit := range cases.EagerLoads {
		response := client.Get(visit.Path).AssertOK()
		search := filamenttest.Page(t, client, visit.Path).SortTable("total", db.Desc)
		first, matches := 0, 0
		for index, ids := range visit.ProjectsByOrganization {
			if len(ids) > len(visit.ProjectsByOrganization[first]) {
				first = index
			}
			if index == 0 && len(ids) == 2 {
				matches = 1
			}
			prefix := fmt.Sprintf("page.schema.0.props.records.%d.cells.", index)
			response.AssertProp(prefix+"0.props.state", len(ids)).AssertProp(prefix+"1.props.state", len(ids) > 0)
			if len(ids) > 0 {
				var sum int64
				for _, id := range ids {
					sum += id
				}
				response.AssertProp(prefix+"2.props.state", ids[0]).AssertProp(prefix+"3.props.state", ids[len(ids)-1]).
					AssertProp(prefix+"4.props.state", float64(sum)/float64(len(ids))).AssertProp(prefix+"5.props.state", sum)
			}
		}
		search.Response.AssertJSONPath("result.records.0.key", fmt.Sprint(first+1))
		search.SearchTable("13").AssertCountTableRecords(matches).SearchTable("").SearchTableColumns(map[string]string{"matching": "2"}).AssertCountTableRecords(matches)
	}
}
