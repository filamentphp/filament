package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"net/url"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/model"
)

func TestResourcePagesAuthorizeNavigationAndRequestsAndScopeTheirTables(t *testing.T) {
	data, err := os.ReadFile("../../conformance/resource-pages.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Visits []struct {
			Path, Title, Active string
			Blocked             bool
			Navigation          []string
		}
		Denied []string
		Tables []struct {
			Path, Key string
			Records   []string
		}
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	projects := filament.NewResource[tenantProject]().Slug("projects").
		AuthorizeResourceUsing(func(ctx context.Context) error { return auth.Allow(auth.ID(ctx) == "7") }).
		ModelLabel("work item").NavigationLabel("Work").NavigationSort(1).
		Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id")))
	link := actions.NewAction("link").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		resource, name := ctx.ResourcePage()
		if resource != projects || name != "history" {
			t.Error("missing resource page identity")
		}

		return resource.URL().Page(name).Record(ctx.Request().PathValue("record")).Absolute(false).Build(ctx)
	}))
	projects.Pages(map[string]*filament.Page{
		"index":   filament.NewListRecords("/"),
		"history": filament.NewResourcePage("/{record}/history").HeaderActions(link),
	})
	catalogue := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).
		PluralModelLabel("catalogue").NavigationSort(2).
		Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id"))).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})
	staff := filament.NewPanel("staff").Pages().Resources(catalogue, projects)
	app := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Pages().Resources(projects, catalogue)
	client := newClient(t, staff, app)
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	blocked := client.ActingAs(&tenantMember{ID: 8})
	for _, visit := range cases.Visits {
		browser := member
		if visit.Blocked {
			browser = blocked
		}
		items := browser.Get(visit.Path).AssertOK().AssertProp("page.title", visit.Title).AssertProp("page.methodsUrl", visit.Path).
			Prop[[]struct {
			Label  string `json:"label"`
			Active bool   `json:"active"`
		}]("panel.navigation.0.items")
		var labels, active []string
		for _, item := range items {
			labels = append(labels, item.Label)
			if item.Active {
				active = append(active, item.Label)
			}
		}
		assertJSONEqual(t, labels, visit.Navigation)
		assertJSONEqual(t, active, []string{visit.Active})
	}
	for _, path := range cases.Denied {
		blocked.Get(path).AssertForbidden()
		blocked.PostJSON(path, call("projects", "getRecords", nil, nil)).AssertForbidden()
	}
	for _, test := range cases.Tables {
		methods := filamenttest.Page(t, member, test.Path).AssertOK().Table(test.Key).
			AssertCountTableRecords(len(test.Records)).AssertCanSeeTableRecordsInOrder(test.Records).
			Response.AssertProp("page.schema.0.key", test.Key).Prop[string]("page.methodsUrl")
		response := member.PostJSON(methods, call(test.Key, "getRecords", nil, nil)).AssertOK().JSON[struct {
			Result struct {
				Records []struct {
					Key string `json:"key"`
				} `json:"records"`
			} `json:"result"`
		}]()
		var keys []string
		for _, record := range response.Result.Records {
			keys = append(keys, record.Key)
		}
		assertJSONEqual(t, keys, test.Records)
	}
	blocked.Get("/staff").AssertRedirect("/staff/catalogue")
	member.Get("/app/west/projects").AssertNotFound()
	const path = "/app/north/projects/11/history"
	methods := member.Get(path + "?tab=work").AssertOK().Prop[string]("page.methodsUrl")
	if !strings.Contains(methods, "tab=work") {
		t.Fatalf("missing query in %s", methods)
	}
	member.PostJSON(methods, call("headerActions.link", "action", map[string]any{"record": 12}, nil)).AssertOK().AssertJSONPath("result", path)

	got, err := projects.URL().Page("history").Panel("staff").Record(&tenantProject{ID: 11}).Absolute(false).Query(url.Values{"tab": {"work"}}).Build(client.Context())
	if err != nil || got != "/staff/projects/11/history?tab=work" {
		t.Fatalf("got %s, %v, want relative history URL", got, err)
	}
	got, err = projects.URL().Panel("app").Tenant(&organization{ID: 2, Slug: "south"}).Build(client.Context())
	if err != nil || got != "http://localhost/app/south/projects" {
		t.Fatalf("got %s, %v, want absolute index URL", got, err)
	}
}

func TestResourceListTabsScopeRecordsAndDeferredCountsToTheRegisteredResource(t *testing.T) {
	data, err := os.ReadFile("../../conformance/resource-pages.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Tabs []struct {
			Path, ActiveTab, SwitchTo string
			Records, SwitchedRecords  []string
			Badges                    map[string]string
		}
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	allowed := true
	var resources []filament.ResourceReader
	for _, slug := range []string{"projects", "catalogue"} {
		resources = append(resources, filament.NewResource[tenantProject]().Slug(slug).ScopeToTenant(slug == "projects").
			AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) }).
			Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id").Sortable(true)).RecordURL("/project").
				RecordActions(actions.NewAction("inspect").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ map[string]any) (int64, error) {
					record, err := ctx.Subject[tenantProject]()
					if err != nil {
						return 0, err
					}

					return record.ID, nil
				})))).
			Lists(map[string]*filament.RecordList{
				"latest": filament.NewRecordList().Paginated(1).ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
					return query.WhereGt("id", 12)
				}),
			}).Pages(map[string]*filament.Page{
			"filtered": filament.NewListRecords("/filtered").Tabs(
				filament.NewListTab("all").Label("All projects").Badge(),
				filament.NewListTab("recent").List("latest").Icon(filament.HeroiconClock).Badge(),
				filament.NewListTab("first-two").ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
					return query.WhereEq("id", 11).OrWhereEq("id", 12)
				}),
			).DefaultActiveTab("recent"),
		}))
	}
	client := newClient(t, filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(resources...))
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	tabs := []map[string]any{
		{"key": "all", "label": "All projects", "hasBadge": true},
		{"key": "recent", "label": "Recent", "icon": "heroicon-clock", "hasBadge": true},
		{"key": "first-two", "label": "First two"},
	}
	for _, test := range cases.Tabs {
		page := member.Get(test.Path).AssertOK().AssertProp("page.schema.0.props.activeTab", test.ActiveTab).
			AssertProp("page.schema.0.props.tabs", tabs).AssertPropCount("page.schema.0.props.records", len(test.Records))
		for index, key := range test.Records {
			page.AssertProp(fmt.Sprintf("page.schema.0.props.records.%d.key", index), key)
		}
		methods, component := page.Prop[string]("page.methodsUrl"), page.Prop[string]("page.schema.0.key")
		badges := call(component, "getTabBadges", nil, nil)
		member.PostJSON(methods, badges).AssertOK().AssertJSONPath("result", test.Badges)
		allowed = false
		member.PostJSON(methods, badges).AssertForbidden()
		allowed = true
		result := member.PostJSON(methods, call(component, "getRecords", map[string]any{"tab": test.SwitchTo, "sort": "sponsor_id"}, nil)).
			AssertOK().AssertJSONPath("result.activeTab", test.SwitchTo).AssertJSONPath("result.tabs", tabs).
			AssertJSONCount("result.records", len(test.SwitchedRecords))
		for index, key := range test.SwitchedRecords {
			result.AssertJSONPath(fmt.Sprintf("result.records.%d.key", index), key)
		}
	}

	const path = "/app/north/projects/filtered"
	member.Get(path + "?tab=latest").AssertNotFound()
	methods := member.Get(path).AssertOK().AssertProp("page.schema.0.key", "projects:latest").Prop[string]("page.methodsUrl")
	for _, key := range []any{"latest", 1, nil, ""} {
		member.PostJSON(methods, call("projects:latest", "getRecords", map[string]any{"tab": key}, nil)).AssertNotFound()
	}
	member.PostJSON(methods, call("projects:latest", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.perPage", 1)
	member.PostJSON(methods, call("projects:latest", "getRecords", map[string]any{"tab": "all"}, nil)).AssertOK().AssertJSONPath("result.perPage", 10)
	member.PostJSON(methods, call("projects:latest", "openRecord", map[string]any{"tab": "first-two", "key": "13"}, nil)).AssertNotFound()
	member.PostJSON(methods, call("projects:latest", "openRecord", map[string]any{"tab": "first-two", "key": "11"}, nil)).AssertOK().AssertJSONPath("result", "/project")
	firstTwo := member.Get(path + "?tab=first-two").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(firstTwo, call("projects:latest", "openRecord", map[string]any{"key": "13"}, nil)).AssertNotFound()
	inspect := func(tab string) map[string]any {
		request := call(fmt.Sprintf("projects:latest.recordActions-%x.inspect", "13"), "action", nil, nil)
		request["table"] = map[string]any{"component": "projects:latest", "key": "13", "tab": tab}

		return request
	}
	member.PostJSON(methods, inspect("recent")).AssertOK().AssertJSONPath("result", 13)
	member.PostJSON(methods, inspect("first-two")).AssertNotFound()
}

func TestResourceListTabsKeepTheirPaginationModesAndRejectAnotherTabsCursor(t *testing.T) {
	projects := filament.NewResource[tenantProject]().Slug("projects").
		Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id")).RecordURL("/project")).
		List(filament.NewRecordList().Paginated(1).PaginationMode(filament.PaginationModeCursor)).
		Lists(map[string]*filament.RecordList{
			"latest": filament.NewRecordList().Where("sponsor_id", 3).PaginationMode(filament.PaginationModeSimple),
		})
	page := filament.NewListRecords("/").Tabs(
		filament.NewListTab("recent").List("latest").Badge(),
		filament.NewListTab("all").Badge(),
		filament.NewListTab("mine").ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.WhereEq("id", 13)
		}),
	)
	page.Content(filament.NewSchema(page.GetTable(projects).PaginationMode(filament.PaginationModeDefault).WithoutPaginationMode()))
	projects.Pages(map[string]*filament.Page{"index": page})
	client := newClient(t, filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)).
		ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}

	first := client.Get("/app/north/projects?tab=all").AssertOK().AssertPropMissing("page.schema.0.props.total").AssertProp("page.schema.0.props.records.0.key", "11")
	methods, component := first.Prop[string]("page.methodsUrl"), first.Prop[string]("page.schema.0.key")
	cursor := first.Prop[string]("page.schema.0.props.nextCursor")
	client.PostJSON(methods, call(component, "getRecords", map[string]any{"cursor": cursor}, nil)).AssertOK().AssertJSONPath("result.records.0.key", "13")
	client.PostJSON(methods, call(component, "openRecord", map[string]any{"cursor": cursor, "key": "13"}, nil)).AssertOK().AssertJSONPath("result", "/project")
	for _, method := range []string{"getRecords", "openRecord"} {
		client.PostJSON(methods, call(component, method, map[string]any{"tab": "mine", "cursor": cursor, "key": "13"}, nil)).
			AssertUnprocessable().AssertInvalid("arguments.cursor")
	}
	client.PostJSON(methods, call(component, "getRecords", map[string]any{"tab": "recent", "page": 2}, nil)).
		AssertOK().AssertJSONPath("result.activeTab", "recent").AssertJSONPath("result.page", 1).AssertJSONPath("result.hasMore", false).AssertJSONPath("result.records.0.key", "13")
	client.PostJSON(methods, call(component, "getTabBadges", nil, nil)).AssertOK().AssertJSONPath("result", map[string]string{"recent": "1", "all": "2"})
}

func TestResourceListTabsNarrowNamedListsAndCountBeforeTableFilters(t *testing.T) {
	queries := 0
	projects := filament.NewResource[tenantProject]().Slug("projects").
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.WhereNe("id", 12)
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id"))).
		Lists(map[string]*filament.RecordList{
			"sponsored": filament.NewRecordList().Where("sponsor_id", 2).Filters([]filament.ListFilter{
				filters.NewFilter("featured").Default(true).Query[tenantProject](func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
					return query.WhereEq("id", 13)
				}),
			}),
		})
	page := filament.NewListRecords("/").Tabs(
		filament.NewListTab("0").Badge().BadgeWhen(false),
		filament.NewListTab("1").List("sponsored").ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			queries++

			return query.WhereLt("id", 14)
		}).BadgeWhen(func(*filament.Context) (bool, error) { return true, nil }),
	).DefaultActiveTab("1").WithoutDefaultActiveTab()
	page.Content(filament.NewSchema(page.GetTable(projects).Paginated(25)))
	projects.Pages(map[string]*filament.Page{"index": page})
	client := newClient(t, filament.NewPanel("staff").Resources(projects))
	if err := db.Table("tenant_projects").Insert(client.Context(), db.Values{"id": 11, "sponsor_id": 2}, db.Values{"id": 12, "sponsor_id": 2},
		db.Values{"id": 13, "sponsor_id": 3}, db.Values{"id": 14, "sponsor_id": 2}); err != nil {
		t.Fatal(err)
	}
	const path = "/staff/projects"
	client.Get(path).AssertOK().AssertProp("page.schema.0.props.activeTab", "0").AssertProp("page.schema.0.props.total", 3)
	if queries != 0 {
		t.Fatalf("got %d inactive tab queries before requesting counts, want 0", queries)
	}
	client.PostJSON(path, call("projects", "getTabBadges", nil, nil)).AssertOK().AssertJSONPath("result", map[string]string{"1": "1"})
	client.PostJSON(path, call("projects", "getRecords", map[string]any{"tab": "1"}, nil)).AssertOK().AssertJSONPath("result.total", 0)
	client.PostJSON(path, call("projects", "getRecords", map[string]any{"tab": "1", "filters": map[string]any{}}, nil)).
		AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "11").AssertJSONPath("result.perPage", 25)
}

func TestResourceListTabsRejectTheWrongQueryModelAtStartup(t *testing.T) {
	page := filament.NewListRecords("/").Tabs(
		filament.NewListTab("all"),
		filament.NewListTab("active").ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("active", true)
		}),
	)
	projects := filament.NewResource[tenantProject]().Slug("projects").
		Table(tables.NewTable().Columns(tables.NewTextColumn("sponsor_id"))).
		Pages(map[string]*filament.Page{"index": page})
	err := startupError(filament.NewPanel("staff").Resources(projects))
	if err == nil || !strings.Contains(err.Error(), `tab "active" must use the resource model`) {
		t.Fatalf("got %v, want a query model error for the inactive tab", err)
	}
}

func TestResourceListTabsRequireAListPage(t *testing.T) {
	for name, configure := range map[string]func(){
		"tabs":    func() { filament.NewPage("dashboard").Tabs(filament.NewListTab("all")) },
		"default": func() { filament.NewResourcePage("/history").DefaultActiveTab("all") },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Error("accepted tabs on a non-list page")
				}
			}()
			configure()
		})
	}
}

func TestResourceDefaultsPreserveSharedFormsAndExplicitOverrides(t *testing.T) {
	data, err := os.ReadFile("../../conformance/resource-pages.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Defaults []struct {
			Path           string
			Notifications  map[string]any
			Protected      []string
			ProtectedModal bool
		}
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}

	type notes struct {
		Notes string `json:"notes"`
	}
	manual := func(key string) *forms.Form {
		return forms.NewForm(key).
			Subject(filament.NewSubject[notes]().ResolveUsing(func(*filament.Context) (*notes, error) { return &notes{Notes: "Original"}, nil })).
			SubjectKey("project.11").
			FillUsing(func(ctx *filament.Context) (*notes, error) { return ctx.Subject[notes]() }).
			SubmitUsing(func(*filament.Context, notes) error { return nil }).
			Schema([]filament.Component{forms.NewTextInput("notes")})
	}
	content := filament.NewSchema(
		forms.NewForm("project").Subject(filament.NewSubject[tenantProject]().ResolveUsing(func(ctx *filament.Context) (*tenantProject, error) {
			record, err := model.Find[tenantProject](ctx, 11)

			return &record, err
		})).Persistence(filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
			Schema([]filament.Component{forms.NewTextInput("sponsor_id")}),
		manual("notes"),
		manual("explicit").ProtectAgainstConflicts(true),
		manual("optOut").ProtectAgainstConflicts(false),
		manual("direct").SubmitDirectly(true),
		manual("incomplete").WithoutSubjectKey(),
		forms.NewForm("search"),
		forms.NewForm("create").Subject(filament.NewSubject[tenantProject]()).
			Persistence(filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
			Schema([]filament.Component{forms.NewTextInput("sponsor_id")}),
		actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{manual("modal")})),
	)
	projects := filament.NewResource[tenantProject]().Slug("projects").ErrorNotifications(true).HiddenErrorNotification(403).
		RegisterErrorNotificationFor(404, "Project missing", "").Pages(map[string]*filament.Page{
		"edit":  filament.NewResourcePage("/{record}/edit").Content(content).HeaderActions(actions.NewAction("refresh").RefreshForm("notes")),
		"quiet": filament.NewResourcePage("/{record}/quiet").ErrorNotifications(false).Content(content),
	}).ProtectAgainstConflicts(true)
	catalogue := filament.NewResource[tenantProject]().Slug("catalogue").ErrorNotifications(false).HiddenErrorNotification(403).
		RegisterErrorNotificationFor(404, "Record missing", "").Pages(map[string]*filament.Page{
		"edit": filament.NewResourcePage("/{record}/edit").ErrorNotifications(true).DisabledErrorNotification(403).
			RegisterErrorNotificationFor(404, "Entry missing", "").Content(content),
	})
	client := newClient(t, filament.NewPanel("staff").ErrorNotifications(false).DisabledErrorNotification(503).Resources(projects, catalogue))
	config.From(client.Context()).App.Debug = false
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7})
	for _, test := range cases.Defaults {
		page := member.Get(test.Path).AssertOK()
		if test.Notifications == nil {
			page.AssertPropMissing("page.errorNotifications")
		}
		for status, expected := range test.Notifications {
			page.AssertProp("page.errorNotifications."+status, expected)
		}
		type node struct {
			Key   string         `json:"key"`
			Props map[string]any `json:"props"`
		}
		schema := page.Prop[[]node]("page.schema")
		var protected []string
		for _, node := range schema {
			if _, exists := node.Props["editBaseline"]; exists {
				protected = append(protected, node.Key)
			}
		}
		assertJSONEqual(t, protected, test.Protected)
		modal := member.PostJSON(test.Path, call("open", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().JSON[struct {
			Result struct {
				Schema []node `json:"schema"`
			} `json:"result"`
		}]()
		if _, exists := modal.Result.Schema[0].Props["editBaseline"]; exists != test.ProtectedModal {
			t.Fatalf("%s: modal protected = %t, want %t", test.Path, exists, test.ProtectedModal)
		}
		request := call("notes", "filament:refreshForm", nil, map[string]any{"notes": "Draft"})
		if baseline, exists := schema[1].Props["editBaseline"]; exists {
			request["editBaseline"] = baseline
			member.PostJSON(test.Path, request).AssertOK().AssertJSONPath("state.notes", "Draft")
		} else {
			member.PostJSON(test.Path, request).AssertNotFound()
		}
	}
}

func TestResourceURLsRequireARegisteredPagePanelAndTenant(t *testing.T) {
	projects := filament.NewResource[tenantProject]().Slug("projects").Pages(map[string]*filament.Page{"history": filament.NewResourcePage("/{record}/history")})
	staff := filament.NewPanel("staff").Tenant[organization]().TenantDomain("{tenant:slug}.example.com").WithoutTenant().Resources(projects)
	app := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantDomain("{tenant:slug}.example.com").Resources(projects)
	client := newClient(t, staff, app)
	got, err := projects.URL().Panel("staff").Page("history").Record(12).Absolute(false).Build(client.Context())
	if err != nil || got != "/staff/projects/12/history" {
		t.Fatalf("got %s, %v, want relative URL after disabling tenancy", got, err)
	}
	got, err = projects.URL().Panel("app").Tenant(organization{ID: 2, Slug: "south"}).Page("history").Record(12).Absolute(false).Build(client.Context())
	if err != nil || got != "http://south.example.com/app/projects/12/history" {
		t.Fatalf("got %s, %v, want absolute tenant domain URL", got, err)
	}
	for _, link := range []*filament.ResourceURL{
		projects.URL().Panel("staff").Page("history").Record("../other"),
		projects.URL().Panel("staff"), projects.URL().Page("history").Record(12), projects.URL().Panel("staff").Page("history"),
		projects.URL().Panel("app").Page("history").Record(12), projects.URL().Panel("other").Page("history").Record(12),
		filament.NewResource[tenantProject]().URL(),
	} {
		if got, err := link.Build(client.Context()); err == nil {
			t.Errorf("unexpected URL %q", got)
		}
	}
}

func TestResourcePagesCanOverrideAndRestoreTheResourceNavigationSort(t *testing.T) {
	projects := filament.NewResource[project]().NavigationSort(10).Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").NavigationSort(0).WithoutNavigationSort().Content(filament.NewSchema()),
	})
	archive := filament.NewResource[project]().Slug("archive").NavigationSort(10).Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").WithoutNavigationSort().NavigationSort(0).Content(filament.NewSchema()),
	})
	client := newClient(t, filament.NewPanel("staff").Pages(filament.NewPage("reports").NavigationSort(5)).Resources(projects, archive))
	client.Get("/staff/projects").AssertOK().AssertPropCount("page.schema", 0).
		AssertProp("panel.navigation.0.items.0.url", "/staff/archive").
		AssertProp("panel.navigation.0.items.1.url", "/staff/reports").
		AssertProp("panel.navigation.0.items.2.url", "/staff/projects")
}

func TestResourcePagesRejectDuplicatePanelRoutes(t *testing.T) {
	resource := filament.NewResource[tenantProject]().Slug("projects").Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})
	err := startupError(filament.NewPanel("staff").Pages(filament.NewPage("projects")).Resources(resource))
	if err == nil || !strings.Contains(err.Error(), "same slug") {
		t.Fatalf("got %v, want duplicate slug error", err)
	}
}

func TestResourcePagesPreferStaticRoutesAndRejectAmbiguousRecordRoutes(t *testing.T) {
	for _, test := range []struct{ static, dynamic string }{{"create", "show"}, {"new", "details"}} {
		projects := filament.NewResource[project]().Pages(map[string]*filament.Page{
			test.static:  filament.NewResourcePage("/create").Title("New project"),
			test.dynamic: filament.NewResourcePage("/{record}").Title("Project"),
		})
		client := newClient(t, filament.NewPanel("staff").Resources(projects))
		client.Get("/staff/projects/create").AssertOK().AssertProp("page.title", "New project")
		client.Get("/staff/projects/11").AssertOK().AssertProp("page.title", "Project")

		ambiguous := filament.NewResource[project]().Pages(map[string]*filament.Page{
			test.static:  filament.NewResourcePage("/archived/{record}"),
			test.dynamic: filament.NewResourcePage("/{record}/history"),
		})
		err := startupError(filament.NewPanel("staff").Resources(ambiguous))
		if err == nil || !strings.Contains(err.Error(), "conflicts") {
			t.Fatalf("got %v, want conflicting route error", err)
		}
	}
}

func TestOneSchemaFunctionVariesTheCreateEditAndViewPagesAndDialogs(t *testing.T) {
	data, err := os.ReadFile("../../conformance/shared-schema.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		Project    project
		Fields     []string
		Operations []struct {
			Operation, Path string
			Fields          map[string]string
		}
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	fields := func(operation string) *filament.Schema {
		return filament.NewSchema(
			forms.NewTextInput("name"),
			forms.NewTextInput("budget").Disabled(operation != "create"),
			forms.NewTextInput("status").Hidden(operation == "view"),
		)
	}
	for _, dialogs := range []bool{false, true} {
		t.Run(fmt.Sprintf("dialogs=%t", dialogs), func(t *testing.T) {
			projects := filament.NewResource[project]().Slug("projects").
				Form(fields("edit")).Infolist(fields("view")).
				Actions(actions.NewCreateAction().Schema(fields("create")), actions.NewEditAction(), actions.NewViewAction())
			table := tables.NewTable().Columns(tables.NewTextColumn("name"))
			pages := map[string]*filament.Page{"index": filament.NewListRecords("/")}
			if dialogs {
				lookup := func(name string) *actions.Action {
					action, err := actions.Lookup(projects, name)
					if err != nil {
						t.Fatal(err)
					}

					return action
				}
				pages["index"].HeaderActions(lookup("create"))
				table.RecordActions(lookup("edit"), lookup("view"))
			} else {
				pages["create"] = filament.NewCreateRecord("/new")
				pages["edit"] = filament.NewEditRecord("/{record}/edit")
				pages["view"] = filament.NewViewRecord("/{record}")
			}
			client := newClient(t, filament.NewPanel("admin").Resources(projects.Table(table).Pages(pages))).ActingAs(&projectUser{ID: 7})
			if err := model.Create(client.Context(), &example.Project); err != nil {
				t.Fatal(err)
			}
			for _, operation := range example.Operations {
				var components []any
				switch {
				case !dialogs:
					components = client.Get(operation.Path).AssertOK().Prop[[]any]("page.schema.0.schema")
				case operation.Operation == "create":
					open := call("headerActions.create", "prepareSurface", map[string]any{"surface": "modal"}, nil)
					components = client.PostJSON("/admin/projects", open).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)["schema"].([]any)
				default:
					open := call("projects.recordActions-31."+operation.Operation, "prepareSurface", map[string]any{"surface": "modal"}, nil)
					open["table"] = map[string]any{"component": "projects", "key": "1"}
					components = client.PostJSON("/admin/projects", open).AssertOK().JSON[map[string]any]()["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)["schema"].([]any)
				}
				states := map[string]string{}
				for index, name := range example.Fields {
					field := components[index].(map[string]any)
					if key, _ := field["key"].(string); !strings.HasSuffix(key, "."+name) {
						t.Fatalf("%s: got field %q at %d, want %s", operation.Operation, key, index, name)
					}
					props, _ := field["props"].(map[string]any)
					switch {
					case field["hidden"] == true:
						states[name] = "hidden"
					case props["disabled"] == true:
						states[name] = "disabled"
					default:
						states[name] = "editable"
					}
				}
				assertJSONEqual(t, states, operation.Fields)
			}
		})
	}
}
