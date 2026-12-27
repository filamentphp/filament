package filament_test

import (
	"context"
	"encoding/json"
	"net/url"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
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
		methods := member.Get(test.Path).AssertOK().AssertProp("page.schema.0.key", test.Key).Prop[string]("page.methodsUrl")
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
