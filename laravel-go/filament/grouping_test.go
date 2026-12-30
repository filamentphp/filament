package filament_test

import (
	"context"
	"errors"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/numeric"
	"go.laravel.com/pagination"
)

func TestGroupingOrdersBeforeTheListSortAndProjectsOnlyTheSelectedInputs(t *testing.T) {
	ctx := newClient(t).Context()
	_, rows := readDataFixture(t)
	if err := db.Table("projects").Insert(ctx, rows...); err != nil {
		t.Fatal(err)
	}
	group := filament.NewGroup("stage").Column("status").
		GetKeyFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
			if len(record.Attributes) != 2 || record.Attributes["name"] == nil {
				t.Fatalf("unexpected group inputs %v", record.Attributes)
			}

			return strings.ToUpper(record.Attributes["status"].(string)), nil
		}).
		GetTitleFromRecordUsing(func(context.Context, filament.Record) (string, error) { return "Projects", nil }).
		GetDescriptionFromRecordUsing(func(_ context.Context, record filament.Record, title string) (string, error) {
			if record.Attributes["status"] == "closed" {
				return "", nil
			}

			return title + ": " + record.Attributes["status"].(string), nil
		}).
		OrderQueryUsing(func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
			return query.Reorder().OrderByRaw("case when status = ? then 1 else 0 end "+direction.String(), "open")
		})
	list := filament.NewRecordList().
		Groups([]*filament.Group{group, filament.NewGroup("budget"), filament.NewGroup("organization_id")}).
		DefaultGroup(func(context.Context) (string, error) { return "stage", nil }).
		DefaultGroupDirection(func(context.Context) (db.Direction, error) { return db.Desc, nil }).
		Where("organization_id", 7).
		SortQuery("replace", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
			return query.Reorder().OrderByDirection("name", direction)
		}).
		SortQuery("rebind", func(_ context.Context, query *model.Builder[project], _ db.Direction) *model.Builder[project] {
			return query.Reorder().OrderByRaw("case when status = ? then 1 else 0 end "+db.Desc.String(), "closed")
		}).
		SortQuery("priority", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
			return query.OrderByRaw("case when name = ? then 0 else 1 end", "Elm").OrderByDirection("name", direction)
		}).DefaultSort("priority")
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name"),
			filament.NewAttribute("status"),
			filament.NewAttribute("organization_id"),
			filament.NewAttribute("budget").Readable(false),
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).List(list).
		Lists(map[string]*filament.RecordList{
			"simple":  filament.NewRecordList().PaginationMode(filament.PaginationModeSimple),
			"limited": filament.NewRecordList().Only("name"),
			"plain":   filament.NewRecordList().WithoutDefaultGroup(),
			"cursor":  filament.NewRecordList().WithoutDefaultSort().PaginationMode(filament.PaginationModeCursor),
		})
	for _, name := range []string{"", "simple"} {
		page, err := projects.Paginate(ctx, filament.ListOptions{List: name})
		if err != nil {
			t.Fatal(err)
		}
		var keys []any
		for _, record := range page.Items() {
			keys = append(keys, record.Key)
			if len(record.Attributes) != 1 || record.Attributes["name"] == nil {
				t.Fatalf("unexpected output %v", record.Attributes)
			}
		}
		assertJSONEqual(t, keys, []int{3, 6, 1, 5, 8, 4})
		assertJSONEqual(t, page.Items()[0].Group, filament.RecordGroup{ID: "stage", Key: new("OPEN"), Title: "Projects", Description: new("Projects: open")})
		assertJSONEqual(t, page.Items()[5].Group, filament.RecordGroup{ID: "stage", Key: new("CLOSED"), Title: "Projects"})
	}
	for _, sort := range []string{"replace", "rebind"} {
		if _, err := projects.Paginate(ctx, filament.ListOptions{Sort: sort}); err == nil {
			t.Fatalf("accepted %q which changes the grouping order", sort)
		}
	}
	ungrouped, err := projects.Paginate(ctx, filament.ListOptions{Grouping: new(""), Sort: "replace"})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, ungrouped.Items()[0].Key, 6)
	for _, options := range []filament.ListOptions{{Grouping: new("")}, {List: "plain"}, {List: "limited"}} {
		page, err := projects.Paginate(ctx, options)
		if err != nil {
			t.Fatal(err)
		}
		if page.Items()[0].Group != nil {
			t.Fatal("expected ungrouped records")
		}
	}
	for _, options := range []filament.ListOptions{{Grouping: new("budget")}, {Grouping: new("organization_id")}, {List: "limited", Grouping: new("stage")}, {List: "cursor", Grouping: new("stage")}} {
		if _, err := projects.Paginate(ctx, options); !errors.Is(err, filament.InvalidSelection("grouping")) {
			t.Fatalf("got %v, want invalid grouping", err)
		}
	}
	if _, err := projects.Paginate(ctx, filament.ListOptions{List: "cursor"}); err == nil {
		t.Fatal("accepted a grouped cursor default")
	}
}

type groupedOrder struct {
	ID        int64
	Name      string
	OrderedAt *time.Time
}

func TestGroupingScopedTablesKeepColumnInputsPrivateAndAllowAppendedSorts(t *testing.T) {
	priority := db.Table("group_priorities").Select("priority").WhereColumn("group_priorities.name", "=", "grouped_orders.name")
	group := filament.NewGroup("name").GetTitleFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
		if _, exposed := record.Attributes["ordered_at"]; exposed {
			return "exposed", nil
		}

		return record.Attributes["name"].(string), nil
	}).OrderQueryUsing(func(_ context.Context, query *model.Builder[groupedOrder], _ db.Direction) *model.Builder[groupedOrder] {
		return query.OrderBySub(priority.WherePast("effective_at"))
	})
	table := tables.NewTable().Query[groupedOrder](model.Query[groupedOrder]().WherePast("ordered_at").Limit(10)).
		List(filament.NewRecordList().DefaultGroup(group)).
		SortQuery("historical", func(_ context.Context, query *model.Builder[groupedOrder], _ db.Direction) *model.Builder[groupedOrder] {
			return query.Reorder().OrderBySub(priority.WhereLt("effective_at", time.Unix(0, 0))).OrderByDesc("ordered_at")
		}).
		SortQuery("newest", func(_ context.Context, query *model.Builder[groupedOrder], _ db.Direction) *model.Builder[groupedOrder] {
			return query.OrderByDesc("ordered_at")
		}).Columns(tables.NewTextColumn("name"), tables.NewTextColumn("placed").Requires("ordered_at").State(func(_ *filament.Context, record filament.Record) (any, error) {
		if record.Attributes["ordered_at"] == nil {
			return nil, errors.New("missing the private input")
		}

		return record.Attributes["ordered_at"], nil
	}))
	client := newPage(t, table)
	if _, err := db.Exec(client.Context(), "create temporary table group_priorities (name varchar(20) primary key, priority integer, effective_at timestamp)"); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("group_priorities").Insert(client.Context(),
		db.Values{"name": "A", "priority": 1, "effective_at": "2020-04-01 01:00:00"},
		db.Values{"name": "B", "priority": 2, "effective_at": "2020-04-01 01:00:00"},
	); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec(client.Context(), "create temporary table grouped_orders (id integer primary key, name text, ordered_at timestamp null)"); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("grouped_orders").Insert(client.Context(),
		db.Values{"id": 1, "name": "A", "ordered_at": "2020-04-01 01:00:00"},
		db.Values{"id": 2, "name": "A", "ordered_at": "2020-04-02 01:00:00"},
		db.Values{"id": 3, "name": "B", "ordered_at": "2020-04-03 01:00:00"},
	); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.group.title", "A")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": "newest"}, nil)).AssertOK().
		AssertJSONPath("result.records.0.key", "2").AssertJSONPath("result.records.1.key", "1").AssertJSONPath("result.records.2.key", "3")
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"sort": "historical"}, nil)).AssertInternalServerError().
		AssertErrorWhere(func(err error) bool { return strings.Contains(err.Error(), "grouping order") })
}

func TestGroupingOrdersDatesByDayAndKeepsUndatedRowsSeparate(t *testing.T) {
	group := filament.NewGroup("ordered_at").Date(true).Collapsible(true).TitlePrefixedWithLabel(false)
	table := tables.NewTable().Query[groupedOrder](func(ctx *filament.Context) (*model.Builder[groupedOrder], error) {
		return model.Query[groupedOrder]().On(db.From(ctx)), nil
	}).
		List(filament.NewRecordList().Groups([]*filament.Group{group}).DefaultGroup("ordered_at")).
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("ordered_at").Toggleable(true).ToggledHiddenByDefault(true)).
		DefaultSort("name").CollapsedGroupsByDefault(func(*filament.Context) (bool, error) { return true, nil }).
		GroupingDirectionSettingHidden(true).GroupingSettingsInDropdownOnDesktop(true).
		GroupRecordsTriggerAction(func(action *filament.Action) *filament.Action { return action.Button().Label("Group orders") })
	client := newPage(t, table)
	if _, err := db.Exec(client.Context(), "create temporary table grouped_orders (id integer primary key, name text, ordered_at timestamp null)"); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("grouped_orders").Insert(client.Context(),
		db.Values{"id": 1, "name": "Z", "ordered_at": "2026-04-03 01:00:00"},
		db.Values{"id": 2, "name": "A", "ordered_at": "2026-04-03 22:00:00"},
		db.Values{"id": 3, "name": "B", "ordered_at": nil},
	); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, call("table", "getRecords", nil, nil)).AssertOK().AssertJSONCount("result.columns", 1).
		AssertJSONPath("result.groups.0.label", "Ordered at").AssertJSONPath("result.collapsedGroupsByDefault", true).
		AssertJSONPath("result.groupingDirectionSettingHidden", true).AssertJSONPath("result.groupingSettingsInDropdownOnDesktop", true).
		AssertJSONPath("result.titlePrefixedWithLabel", false).AssertJSONPath("result.groupRecordsTriggerAction.label", "Group orders").
		AssertJSONPath("result.groupRecordsTriggerAction.trigger", "button")
	for _, direction := range []string{"asc", "desc"} {
		first := 0
		if (direction == "asc") != (db.From(client.Context()).Dialect() == db.Postgres) {
			first = 1
		}
		response := client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"grouping": "ordered_at", "groupingDirection": direction}, nil)).AssertOK()
		rows := response.JSON[map[string]any]()["result"].(map[string]any)["records"].([]any)
		assertJSONEqual(t, rows[first].(map[string]any)["key"], "2")
		assertJSONEqual(t, rows[first+1].(map[string]any)["key"], "1")
		assertJSONEqual(t, rows[first].(map[string]any)["group"], map[string]any{"id": "ordered_at", "key": "2026-04-03", "title": "Apr 3, 2026"})
		assertJSONEqual(t, rows[2-2*first].(map[string]any)["group"], map[string]any{"id": "ordered_at", "key": nil, "title": ""})
	}
	client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"grouping": ""}, nil)).AssertOK().AssertJSONPath("result.grouping", "").AssertJSONMissingPath("result.records.0.group")
	for _, arguments := range []map[string]any{{"grouping": 123}, {"groupingDirection": "desc"}, {"grouping": "", "groupingDirection": "asc"}} {
		client.PostJSON(methodsURL, call("table", "getRecords", arguments, nil)).AssertUnprocessable()
	}
}

type groupedValue struct {
	ID     int64
	Status *string
	Amount int64
}

func TestGroupingCombinesBlankAndNullKeysWithoutMixingCaseOrSortingNumbersAsText(t *testing.T) {
	ctx := newClient(t).Context()
	dialect := db.From(ctx).Dialect()
	text := "varchar(40)"
	switch dialect {
	case db.SQLite:
		text += " collate nocase"
	case db.MySQL, db.MariaDB:
		text += " character set utf8mb4 collate utf8mb4_unicode_ci"
	}
	if _, err := db.Exec(ctx, "create temporary table grouped_values (id integer primary key, status "+text+" null, amount integer)"); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("grouped_values").Insert(ctx,
		db.Values{"id": 1, "status": "a", "amount": 20},
		db.Values{"id": 2, "status": "A", "amount": 3},
		db.Values{"id": 3, "status": "a", "amount": 3},
		db.Values{"id": 4, "status": " \t", "amount": 20},
		db.Values{"id": 5, "status": nil, "amount": 3},
		db.Values{"id": 6, "status": "", "amount": 3},
		db.Values{"id": 7, "status": "\u00a0\u2003", "amount": 20},
		db.Values{"id": 8, "status": "B", "amount": 20},
	); err != nil {
		t.Fatal(err)
	}
	values := filament.NewResource[groupedValue]().List(filament.NewRecordList().Groups([]string{"status", "amount"}))
	page, err := values.Paginate(ctx, filament.ListOptions{Grouping: new("status")})
	if err != nil {
		t.Fatal(err)
	}
	var groups []string
	keys := map[string][]any{}
	for _, row := range page.Items() {
		key := ""
		if row.Group.Key != nil {
			key = *row.Group.Key
			if key == "" {
				t.Fatal("got an empty group key, want null")
			}
		}
		groups = append(groups, key)
		keys[key] = append(keys[key], row.Key)
	}
	assertJSONEqual(t, keys, map[string][]int{"": {4, 5, 6, 7}, "a": {1, 3}, "A": {2}, "B": {8}})
	want := []string{"", "A", "a", "B"}
	switch dialect {
	case db.SQLite:
		want = []string{"", "A", "B", "a"}
	case db.Postgres:
		// The database locale decides whether lowercase or uppercase sorts first.
		ordered, err := db.Table("grouped_values").WhereIn("id", []int{1, 2, 8}).OrderBy("status").OrderByDesc("id").Pluck[string](ctx, "status")
		if err != nil {
			t.Fatal(err)
		}
		want = append(ordered, "")
	}
	assertJSONEqual(t, slices.Compact(groups), want)
	page, err = values.Paginate(ctx, filament.ListOptions{Grouping: new("amount")})
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, page.Items()[0].Group.Key, "3")
}

func TestGroupingKeepsTheAPIAndOpenAPIWithinTheSourceList(t *testing.T) {
	list := filament.NewRecordList().Groups([]string{"organization.name", "status", "budget", "organization_id"}).DefaultGroup("status").DefaultGroupDirection(db.Desc)
	projects := filament.NewResource[dataProject]().Slug("projects").
		Relationships(filament.NewRelationship[dataOrganization]("organization")).
		Attributes([]filament.ResourceAttribute{filament.NewAttributeFromAttribute(dataProjectName), filament.NewAttributeFromAttribute(dataProjectStatus), filament.NewAttribute("organization.name"), filament.NewAttribute("budget"), filament.NewAttribute("organization_id")}).
		List(list).ReadIdentifierUsing(func(_ context.Context, record *dataProject) (string, error) { return record.Status, nil }).
		API(filament.NewAPI().Only("name", "status", "organization.name", "organization_id").DefaultList(filament.NewRecordList().Groups(func(_ context.Context, inherited []*filament.Group) ([]*filament.Group, error) {
			inherited[1].Column("name")
			return append(inherited, filament.NewGroup("name")), nil
		}))).DataSource(filament.NewDataSource().Only("name", "status", "organization.name"))
	client := newClient(t, filament.NewPanel("admin").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	fixture, rows := readDataFixture(t)
	if err := db.Table("data_organizations").Insert(client.Context(), fixture.Organizations...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
	const path = "/api/admin/projects"
	document := client.Get("/api/admin/openapi.json").AssertOK().JSON[map[string]any]()
	operation := openAPIObject(document, "paths", path, "get")
	assertJSONEqual(t, parameterSchemas(t, operation)["groupBy"], map[string]any{"type": "string", "enum": []string{"", "organization.name", "-organization.name", "status", "-status"}, "default": "-status"})
	meta := openAPIObject(responseSchema(operation, "200"), "properties", "data", "items", "properties", "meta", "properties")
	assertJSONEqual(t, openAPIObject(meta, "group")["required"], []string{"id", "key", "title"})
	assertJSONEqual(t, openAPIObject(meta, "readIdentifier")["type"], "string")
	client.Get(path+"?fields[projects]=name").AssertOK().AssertJSONPath("data.0.attributes", map[string]any{"name": "Oak"}).AssertJSONPath("data.0.meta.group.key", "open").AssertJSONPath("meta.total", 7)
	client.Get(path+"?groupBy=-organization.name&sort=name").AssertOK().AssertJSONPath("data.0.id", "2").AssertJSONPath("data.0.meta.group.title", "South").AssertJSONCount("data.0.attributes", 2)
	client.Get(path+"?groupBy=").AssertOK().AssertJSONMissingPath("data.0.meta.group").AssertJSONCount("data.0.meta", 1)
	client.PostJSON("/admin/_data/projects", map[string]any{"grouping": "organization.name", "attributes": []string{"name"}}).AssertOK().AssertJSONPath("records.0.group.key", "North").AssertJSONCount("records.0.attributes", 1)
	for _, suffix := range []string{"?groupBy=-", "?groupBy=--status", "?groupBy=name", "?groupBy=budget", "?groupBy=organization_id", "?groupBy=status&groupBy=", "/1?groupBy=status"} {
		client.Get(path+suffix).AssertStatus(400).AssertJSONPath("errors.0.source.parameter", "groupBy")
	}
}

func TestGroupingKeepsFixedSourceDefaultsUnlessTheRouteExcludesTheirID(t *testing.T) {
	for _, test := range []struct {
		name     string
		override *filament.RecordList
		grouped  bool
	}{
		{"page size only", filament.NewRecordList().Paginated(5), true},
		{"retained by ID", filament.NewRecordList().Groups([]string{"stage"}), true},
		{"cannot replace", filament.NewRecordList().Groups([]*filament.Group{filament.NewGroup("stage").Column("name")}).DefaultGroup(filament.NewGroup("stage").Column("name")), true},
		{"excluded", filament.NewRecordList().Groups([]string{"name"}), false},
	} {
		t.Run(test.name, func(t *testing.T) {
			projects := filament.NewResource[dataProject]().Slug("projects").Attributes(dataProjectAttributes).
				List(filament.NewRecordList().DefaultGroup(filament.NewGroup("stage").Column("status"))).
				API(filament.NewAPI().DefaultList(test.override)).
				DataSource(filament.NewDataSource().DefaultList(test.override))
			countries := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).
				List(filament.NewRecordList().DefaultGroup(filament.NewGroup("stage").Column("region"))).
				DefaultList(test.override).
				Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
					if (options.Grouping != nil) != test.grouped || options.Grouping != nil && *options.Grouping != "stage" {
						t.Fatalf("unexpected provider grouping %v", options.Grouping)
					}

					return []filament.Record{{Key: "fr", Attributes: map[string]any{"name": "France", "region": "europe"}}}, nil
				})
			client := newClient(t, filament.NewPanel("admin").Resources(projects), webRoutes(countries.Register)).ActingAs(&panelUser{ID: 1})
			_, rows := readDataFixture(t)
			if err := db.Table("projects").Insert(client.Context(), rows[0]); err != nil {
				t.Fatal(err)
			}

			api := client.Get("/api/admin/projects").AssertOK()
			resource := client.PostJSON("/admin/_data/projects", map[string]any{}).AssertOK()
			provider := client.PostJSON("/_data/countries", map[string]any{}).AssertOK()
			if test.grouped {
				api.AssertJSONPath("data.0.meta.group.key", "open")
				resource.AssertJSONPath("grouping", "stage").AssertJSONPath("groupingDirection", "asc").AssertJSONPath("records.0.group.key", "open")
				provider.AssertJSONPath("grouping", "stage").AssertJSONPath("groupingDirection", "asc").AssertJSONPath("records.0.group.key", "europe")
				for _, path := range []string{"/admin/_data/projects", "/_data/countries"} {
					client.PostJSON(path, map[string]any{"page": 2, "grouping": "stage", "groupingDirection": "desc"}).AssertOK().
						AssertJSONCount("records", 0).AssertJSONPath("grouping", "stage").AssertJSONPath("groupingDirection", "desc")
				}
			} else {
				api.AssertJSONMissingPath("data.0.meta.group")
				resource.AssertJSONMissingPath("grouping").AssertJSONMissingPath("groupingDirection").AssertJSONMissingPath("records.0.group")
				provider.AssertJSONMissingPath("grouping").AssertJSONMissingPath("groupingDirection").AssertJSONMissingPath("records.0.group")
				client.Get("/api/admin/projects?groupBy=stage").AssertStatus(400)
				client.PostJSON("/_data/countries", map[string]any{"grouping": "stage"}).AssertUnprocessable()
			}
		})
	}
}

func TestGroupingOnlyPassesAuthorizedSelectionsToProviders(t *testing.T) {
	var reads []string
	source := filament.NewDataSource().Name("countries").Attributes(dataCountryAttributes).RecordTitleAttribute("name").
		List(filament.NewRecordList().Groups([]string{"region", "population"}).DefaultGroup("region").DefaultGroupDirection(db.Desc)).
		DefaultList(filament.NewRecordList().Groups([]*filament.Group{filament.NewGroup("name"), filament.NewGroup("region").Column("name"), filament.NewGroup("population")})).
		Records(func(_ *filament.Context, options filament.DataSourceOptions) ([]filament.Record, error) {
			var name string
			if options.Grouping != nil {
				name = *options.Grouping
			}
			reads = append(reads, name+":"+options.GroupingDirection)

			return []filament.Record{{Key: "fr", Attributes: map[string]any{"name": "France", "region": "europe"}}}, nil
		})
	client := newClient(t, webRoutes(source.Register)).ActingAs(&apiCaller{ID: 2})
	const path = "/_data/countries"
	client.PostJSON(path, map[string]any{"attributes": []string{"name"}}).AssertOK().AssertJSONPath("records.0.attributes", map[string]any{"name": "France"}).AssertJSONPath("records.0.group.key", "europe")
	client.PostJSON(path, map[string]any{"grouping": "region"}).AssertOK()
	client.PostJSON(path, map[string]any{"grouping": ""}).AssertOK().AssertJSONMissingPath("records.0.group")
	client.PostJSON(path, map[string]any{"options": map[string]any{}}).AssertOK().AssertJSONPath("options.0.label", "France")
	for _, input := range []map[string]any{{"grouping": "name"}, {"grouping": "population"}, {"grouping": nil}, {"grouping": "region", "groupingDirection": "bad"}, {"key": "fr", "grouping": "region"}, {"options": map[string]any{}, "grouping": "region"}, {"optionLabels": []string{"fr"}, "groupingDirection": "asc"}} {
		client.PostJSON(path, input).AssertUnprocessable()
	}
	assertJSONEqual(t, reads, []string{"region:desc", "region:asc", ":asc", ":asc"})
}

func TestGroupingUsesRawDecimalKeysAndKeepsProviderExtrasOutOfCallbacks(t *testing.T) {
	group := filament.NewGroup("price").GetTitleFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
		if len(record.Attributes) != 2 || record.Attributes["price"] == nil || record.Attributes["name"] == nil {
			t.Fatalf("unexpected projected attributes %v", record.Attributes)
		}

		return "Same title", nil
	})
	table := tables.NewTable().List(filament.NewRecordList().Only("price", "name", "region").DefaultGroup(group)).
		Columns(tables.NewTextColumn("name"), tables.NewTextColumn("private"), tables.NewTextColumnFromAttribute(dataCountryAttribute("region"))).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "a", Attributes: map[string]any{"price": numeric.MustParse("1.12"), "name": "A", "private": true, "region": "asia", "extra": true}},
				{Key: "b", Attributes: map[string]any{"price": numeric.MustParse("1.23"), "name": "B"}},
			}, nil
		})
	newPage(t, table).ActingAs(&apiCaller{ID: 2}).Get(editPage).AssertOK().AssertPropCount("page.schema.0.props.columns", 2).
		AssertProp("page.schema.0.props.groupingSettingsHidden", true).
		AssertProp("page.schema.0.props.records.0.group.key", "1.12").AssertProp("page.schema.0.props.records.1.group.key", "1.23")
}

type groupedCheckbox struct{}

func (groupedCheckbox) Attribute() *filament.Attribute {
	return filament.NewAttribute("active").AuthorizeView(func(ctx *filament.Context) error {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return err
		}

		return auth.Allow(record == nil || record.Key != "hidden")
	})
}

func TestGroupingChecksCheckboxAccessWithTheCustomRecord(t *testing.T) {
	approved := tables.NewCheckboxColumn("approved").Authorize(func(ctx *filament.Context) error {
		record, err := ctx.Subject[filament.Record]()
		if err != nil {
			return err
		}

		return auth.Allow(record.Attributes["active"] != false)
	}).UpdateStateUsing(func(*filament.Context, bool) error {
		return errors.New("approved an inactive record")
	})
	table := tables.NewTable().List(filament.NewRecordList().DefaultGroup("active")).
		Columns(tables.NewCheckboxColumnFromAttribute(groupedCheckbox{}), approved).
		Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
			return []filament.Record{
				{Key: "hidden", Attributes: map[string]any{"active": false, "approved": false}},
				{Key: "visible", Attributes: map[string]any{"active": true, "approved": false}},
			}, nil
		})
	client := newPage(t, table)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.records.0.group.key", nil).
		AssertProp("page.schema.0.props.records.1.group.key", "1").
		AssertProp("page.schema.0.props.records.0.cells.1.props.disabled", true)
	client.PostJSON(methodsURL, call("table", "updateTableColumnState", map[string]any{"key": "hidden", "column": "approved", "input": true}, nil)).AssertForbidden()
}

func TestGroupingStandaloneListsPreserveTableOverridesInEitherOrder(t *testing.T) {
	list := filament.NewRecordList().Where("organization_id", 7).DefaultGroup("status").
		Paginated(5).Filters([]filament.ListFilter{filters.NewTextFilter("name")}).DefaultSort("name")
	for _, order := range []string{"list first", "list last"} {
		t.Run(order, func(t *testing.T) {
			table := tables.NewTable().Query[project](model.Query[project]()).
				Columns(tables.NewTextColumn("name"), tables.NewTextColumn("status")).
				List(filament.NewRecordList().Where("organization_id", 9).DefaultGroup("name"))
			if order == "list first" {
				table.List(list)
			}
			table.Paginated(2).Filters([]filament.ListFilter{filters.NewTextFilter("status")}).
				SortQuery("priority", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
					return query.OrderByDirection("budget", direction)
				}).DefaultSort("priority").DefaultSortDirection(db.Desc)
			if order == "list last" {
				table.List(list)
			}
			client := newPage(t, table)
			_, rows := readDataFixture(t)
			if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
				t.Fatal(err)
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.grouping", "status").
				AssertProp("page.schema.0.props.total", 6).AssertProp("page.schema.0.props.perPage", 2)
			client.PostJSON(methodsURL, call("table", "getRecords", map[string]any{"filters": map[string]any{"status": "open"}}, nil)).AssertOK().
				AssertJSONPath("result.total", 5).AssertJSONCount("result.records", 2).
				AssertJSONPath("result.records.0.key", "8").AssertJSONPath("result.records.1.key", "1")
		})
	}
}

func TestGroupingStandaloneProvidersInheritPaginationForValidationAndReads(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).DefaultSortDirection(db.Desc).
		List(filament.NewRecordList().Paginated(3).DefaultGroup("name").DefaultSort("name")).
		Records(func(_ *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
			if options.Sort != "name" || options.Direction != "desc" {
				t.Fatalf("got %s %s, want name desc", options.Sort, options.Direction)
			}
			records := []filament.Record{{Key: 1, Attributes: map[string]any{"name": "Elm"}}}

			return pagination.New(records, 1, pagination.Page{Number: options.Page, Size: options.PerPage}), nil
		})
	newPage(t, table).Get(editPage).AssertOK().AssertProp("page.schema.0.props.perPage", 3).
		AssertProp("page.schema.0.props.records.0.group.key", "Elm")
}

func TestGroupingRejectsStandaloneListsOnAttachedTables(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name"))
	resource := filament.NewResource[project]().Table(table).List(filament.NewRecordList())
	defer func() {
		if recover() == nil {
			t.Fatal("resource inherited a standalone grouping")
		}
	}()
	table.List(filament.NewRecordList().Only("name").DefaultGroup("budget"))
	resource.GetTable()
}

type groupedStatus struct {
	deniedID     int64
	deniedCaller string
}

func (s groupedStatus) Attribute() *filament.Attribute {
	return filament.NewAttribute("status").AuthorizeView(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(auth.ID(ctx) != s.deniedCaller && (record == nil || record.ID != s.deniedID))
	})
}

func TestGroupingRequiresBothColumnAndResourceCasesBeforeAndAfterReadingRows(t *testing.T) {
	column := tables.NewTextColumnFromAttribute(groupedStatus{deniedID: 1, deniedCaller: "2"})
	projects := filament.NewResource[project]().
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name"),
			filament.NewAttributeFromAttribute(groupedStatus{deniedID: 2, deniedCaller: "3"}),
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), column)).
		List(filament.NewRecordList().Groups([]string{"status"}).DefaultGroup("status"))
	page := filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&panelUser{ID: 1})
	_, rows := readDataFixture(t)
	if err := db.Table("projects").Insert(client.Context(), rows[:3]...); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects"
	response := client.Get(path).AssertOK().AssertPropCount("page.schema.0.props.groups", 1)
	for _, index := range []string{"0", "1"} {
		response.AssertProp("page.schema.0.props.records."+index+".group.key", nil).
			AssertProp("page.schema.0.props.records."+index+".group.title", "")
	}
	response.AssertProp("page.schema.0.props.records.2.group.key", "open").AssertProp("page.schema.0.props.records.2.group.title", "open")
	for _, id := range []int64{2, 3} {
		caller := client.ActingAs(&panelUser{ID: id})
		caller.PostJSON(path, call("projects", "getRecords", map[string]any{}, nil)).AssertOK().
			AssertJSONMissingPath("result.groups").AssertJSONMissingPath("result.records.0.group")
		caller.PostJSON(path, call("projects", "getRecords", map[string]any{"grouping": "status"}, nil)).AssertUnprocessable()
	}
}

func TestGroupingStandaloneListModifiersCannotWidenTheSourceOrTenant(t *testing.T) {
	var seen []int64
	list := filament.NewRecordList().DefaultGroup("sponsor_id").
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			var err error
			seen, err = query.OrderBy("id").Pluck[int64](ctx, "id")
			if err != nil {
				t.Fatal(err)
			}

			return query.WhereEq("id", 11).OrWhereEq("id", 13)
		})
	table := tables.NewTable().Query[tenantProject](model.Query[tenantProject]().WhereNe("id", 13)).
		List(list).Columns(tables.NewTextColumn("name"))
	page := filament.NewPage("projects").Content(filament.NewSchema(table))
	projects := filament.NewResource[tenantProject]()
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects).Pages(page)
	shared := filament.NewPanel("staff").Resources(projects).Pages(page)
	client := newClient(t, panel, shared).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		path  string
		keys  []int64
		count int
	}{
		{"/app/north/projects", []int64{11}, 1},
		{"/app/south/projects", []int64{12}, 0},
		{"/staff/projects", []int64{11, 12}, 1},
	} {
		response := client.Get(test.path).AssertOK().AssertPropCount("page.schema.0.props.records", test.count)
		if test.count > 0 {
			response.AssertProp("page.schema.0.props.records.0.key", "11").AssertProp("page.schema.0.props.records.0.group.key", "2")
		}
		if !slices.Equal(seen, test.keys) {
			t.Fatalf("got list modifier keys %v, want %v", seen, test.keys)
		}
	}
}

func TestGroupingRelatedRecordsKeepsTenantAndSharedReadsSeparate(t *testing.T) {
	var seen []int64
	list := filament.NewRecordList().Groups([]*filament.Group{filament.NewGroup("organization.slug"), filament.NewGroup("sponsor_id").OrderQueryUsing(func(ctx context.Context, query *model.Builder[tenantProject], direction db.Direction) *model.Builder[tenantProject] {
		var err error
		seen, err = query.OrderBy("id").Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}

		return query.OrderByDirection("sponsor_id", direction)
	})}).DefaultGroup("organization.slug")
	projects := filament.NewResource[tenantProject]().Slug("projects").Relationships(filament.NewRelationship[organization]("organization")).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).List(list)
	page := filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable()))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects).Pages(page)
	shared := filament.NewPanel("staff").Resources(projects).Pages(page)
	client := newClient(t, panel, shared).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		path, first string
		keys        []int64
	}{{"/app/north/projects", "north", []int64{11, 13}}, {"/app/south/projects", "south", []int64{12}}, {"/staff/projects", "north", []int64{11, 12, 13}}} {
		methods := client.Get(test.path).AssertOK().AssertProp("page.schema.0.props.records.0.group.key", test.first).AssertPropCount("page.schema.0.props.records", len(test.keys)).Prop[string]("page.methodsUrl")
		client.PostJSON(methods, call("projects", "getRecords", map[string]any{"grouping": "sponsor_id"}, nil)).AssertOK().AssertJSONCount("result.records", len(test.keys))
		if !slices.Equal(seen, test.keys) {
			t.Fatalf("got order query keys %v, want %v", seen, test.keys)
		}
	}
}
