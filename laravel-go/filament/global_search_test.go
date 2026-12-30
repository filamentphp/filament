package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/numeric"
)

type searchResponse struct {
	Groups []struct {
		Results []struct {
			Title string `json:"title"`
			URL   string `json:"url"`
		} `json:"results"`
	} `json:"result"`
}

func searchRequest(term any) map[string]any {
	return call("filament:globalSearch", "getResults", map[string]any{"search": term}, nil)
}

func TestGlobalSearchGroupsScopedRecordsAndMatchesOnlyAuthorizedAttributes(t *testing.T) {
	var cases struct {
		Panel, Request map[string]any
		Groups         []any
		Queries        []struct {
			Search string
			URLs   []string
		}
	}
	data, err := os.ReadFile("../../conformance/global-search.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	projects := filament.NewResource[dataProject]().Slug("projects").PluralModelLabel("projects").
		GloballySearchable(true).RecordTitleAttribute("name").ModifyQueryUsing(organizationSeven).
		AuthorizeRecordUsing(func(_ context.Context, record *dataProject) error { return auth.Allow(record.Status != "closed") }).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name").Searchable(true), filament.NewAttribute("status"),
			filament.NewAttribute("organization.name").Searchable(true), filament.NewAttribute("budget").Searchable(true).Readable(false),
		}).Relationships(filament.NewRelationship[dataOrganization]("organization")).GlobalSearchResultsLimit(2).
		GlobalSearchResultDetails([][2]string{{"Status", "status"}, {"Budget", "budget"}}).
		Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}"), "edit": filament.NewResourcePage("/{record}/edit")})
	catalogue := filament.NewResource[dataProject]().Slug("catalogue").PluralModelLabel("catalogue").GloballySearchable(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status").Searchable(true)}).
		GloballySearchableAttributes("name").GlobalSearchSort(-1).GlobalSearchResultsLimit(1).
		GlobalSearchResultTitle(func(_ context.Context, record *filament.Record) (string, error) {
			return fmt.Sprint("Item ", record.Key), nil
		}).
		GlobalSearchResultURL(func(_ context.Context, record *filament.Record) (string, error) {
			if record.Key == int64(1) {
				return "/items/1", nil
			}

			return "", nil
		})
	panel := filament.NewPanel("staff").GlobalSearchKeyBindings("command+k", "ctrl+k").
		GlobalSearchDebounce(func(*filament.Context) (time.Duration, error) { return 250 * time.Millisecond, nil }).
		Resources(projects, catalogue).Pages(filament.NewPage("home"), filament.NewSimplePage("welcome"))
	client := newClient(t, panel)
	fixture, rows := readDataFixture(t)
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("data_organizations").Insert(client.Context(), fixture.Organizations...); err != nil {
		t.Fatal(err)
	}

	client.Get("/staff/home").AssertOK().AssertProp("panel.globalSearch", cases.Panel)
	client.PostJSON("/staff/home", cases.Request).AssertOK().AssertExactJSON(map[string]any{"result": cases.Groups})
	for _, test := range cases.Queries {
		response := client.PostJSON("/staff/home", searchRequest(test.Search)).AssertOK().JSON[searchResponse]()
		urls := []string{}
		for _, group := range response.Groups {
			for _, result := range group.Results {
				urls = append(urls, result.URL)
			}
		}
		assertJSONEqual(t, urls, test.URLs)
	}
	catalogue.WithoutGlobalSearchSort()
	client.PostJSON("/staff/home", cases.Request).AssertOK().AssertJSONPath("result.0.resource", "projects")
	projects.SplitGlobalSearchTerms(false)
	client.PostJSON("/staff/home", searchRequest("Oak North")).AssertOK().AssertJSONCount("result", 0)
	client.PostJSON("/staff/home", searchRequest(strings.Repeat("x", 1001))).AssertStatus(422)
	client.PostJSON("/staff/home", searchRequest(1)).AssertStatus(422)
	client.PostJSON("/staff/home", searchRequest(nil)).AssertStatus(422)
	client.PostJSON("/staff/home", call("filament:globalSearch", "open", nil, nil)).AssertNotFound()
	client.Get("/staff/welcome").AssertOK().AssertPropMissing("panel.globalSearch")
	client.PostJSON("/staff/welcome", cases.Request).AssertNotFound()
	panel.GlobalSearch(false)
	client.PostJSON("/staff/home", cases.Request).AssertNotFound()
	panel.GlobalSearch(true)
	catalogue.GloballySearchable(false)
	projects.AuthorizeResourceUsing(func(context.Context) error { return auth.DenyAsNotFound() })
	client.Get("/staff/home").AssertOK().AssertPropMissing("panel.globalSearch")
	client.PostJSON("/staff/home", cases.Request).AssertNotFound()
}

func TestGlobalSearchLimitsMatchesBeforeRecordChecksAndBatchesRelatedDetails(t *testing.T) {
	checked := map[int64]bool{}
	projects := filament.NewResource[dataProject]().GloballySearchable(true).
		Relationships(filament.NewRelationship[dataOrganization]("organization")).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true), filament.NewAttribute("organization.name"), filament.NewAttribute("active")}).
		GlobalSearchResultDetails([][2]string{{"Organization", "organization.name"}, {"Active", "active"}}).
		AuthorizeRecordUsing(func(_ context.Context, record *dataProject) error {
			checked[record.ID] = true

			return nil
		}).Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}")})
	var queries []string
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "projects") || strings.Contains(query.SQL, "data_organizations") {
			queries = append(queries, query.SQL)
		}
	}, filament.NewPanel("staff").Resources(projects))
	fixture, rows := readDataFixture(t)
	for index := range 51 {
		rows = append(rows, db.Values{"id": 10 + index, "organization_id": 7, "active": true, "name": "Pine", "status": "open", "budget": 0})
	}
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("data_organizations").Insert(client.Context(), fixture.Organizations...); err != nil {
		t.Fatal(err)
	}
	for term, count := range map[string]int{"Fir": 1, "Pine": 50} {
		queries = nil
		clear(checked)
		client.PostJSON("/staff/dashboard", searchRequest(term)).AssertOK().AssertJSONCount("result.0.results", count).
			AssertJSONPath(fmt.Sprintf("result.0.results.%d.details.0.value", count-1), "North")
		if len(checked) != count || len(queries) != 2 || !strings.Contains(strings.ToLower(queries[0]), "limit") {
			t.Fatalf("checked %d records and ran %v, want %d records, one bounded search and one related read", len(checked), queries, count)
		}
	}
	client.PostJSON("/staff/dashboard", searchRequest("Elm")).AssertOK().AssertJSONPath("result.0.results.0.details.1.value", "false")
}

type searchStatus string

func (status searchStatus) Label() string {
	if status == "open" {
		return "In progress"
	}

	return ""
}

type searchBudget struct {
	ID     int64
	Name   string
	Status searchStatus
	Budget numeric.Decimal
}

func (searchBudget) TableName() string { return "projects" }

func TestGlobalSearchShowsEnumLabelsAndDecimalDetails(t *testing.T) {
	projects := filament.NewResource[searchBudget]().GloballySearchable(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true), filament.NewAttribute("status"), filament.NewAttribute("budget")}).
		GlobalSearchResultDetails([][2]string{{"Status", "status"}, {"Budget", "budget"}}).
		Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}")})
	client := newClient(t, filament.NewPanel("staff").Resources(projects))
	if err := db.Table("projects").Insert(client.Context(),
		db.Values{"id": 1, "organization_id": 7, "active": true, "name": "Oak", "status": "open", "budget": 1200},
		db.Values{"id": 2, "organization_id": 7, "active": true, "name": "Oak", "status": "awaiting_pickup", "budget": 0},
	); err != nil {
		t.Fatal(err)
	}
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().
		AssertJSONPath("result.0.results.0.details.0.value", "In progress").
		AssertJSONPath("result.0.results.0.details.1.value", "1200").
		AssertJSONPath("result.0.results.1.details.0.value", "Awaiting pickup").
		AssertJSONPath("result.0.results.1.details.1.value", "0")
}

type searchProject struct {
	ID        int64
	Name      string
	Tasks     []displayTask `model:"has_many,foreign_key=project_id"`
	FirstTask *displayTask  `model:"has_one,foreign_key=project_id"`
}

func (searchProject) TableName() string { return "schema_projects" }

func TestGlobalSearchMatchesCollectionsWithoutLoadingThemAndReadsOneChildPerParent(t *testing.T) {
	projects := filament.NewResource[searchProject]().GloballySearchable(true).
		Relationships(filament.NewRelationship[displayTask]("tasks"), filament.NewRelationship[displayTask]("first_task")).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name"), filament.NewAttribute("tasks.title").Searchable(true), filament.NewAttribute("first_task.title"),
		}).GlobalSearchResultTitle(func(_ context.Context, record *filament.Record) (string, error) {
		if _, loaded := record.Attributes["tasks.title"]; loaded {
			t.Fatal("a collection reached a result callback")
		}

		return fmt.Sprint(record.Attributes["name"], ": ", record.Attributes["first_task.title"]), nil
	}).GlobalSearchResultURL("/projects")
	client := newClient(t, filament.NewPanel("staff").Resources(projects))
	if err := db.Table("schema_projects").Insert(client.Context(), db.Values{"id": 1, "name": "Oak"}, db.Values{"id": 2, "name": "Ash"}); err != nil {
		t.Fatal(err)
	}
	for _, task := range schemaReadCases(t).Related.Tasks {
		task["open"] = task["open"] == float64(1)
		if err := db.Table("display_tasks").Insert(client.Context(), task); err != nil {
			t.Fatal(err)
		}
	}
	displayScans = map[string]int{}
	client.PostJSON("/staff/dashboard", searchRequest("Review")).AssertOK().AssertJSONCount("result.0.results", 2).
		AssertJSONPath("result.0.results.0.title", "Oak: Design 50%").AssertJSONPath("result.0.results.1.title", "Ash: Design 500")
	if displayScans["tasks"] != 2 {
		t.Fatalf("got %d task rows, want only one child per parent", displayScans["tasks"])
	}
}

func TestGlobalSearchRequiresPageAndEditAccessEvenForCustomDestinations(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true)}).
		AuthorizeEditUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Budget == 30) }).
		Pages(map[string]*filament.Page{
			"view":    filament.NewResourcePage("/{record}").AuthorizeAccess(auth.DenyAsNotFound()),
			"edit":    filament.NewResourcePage("/{record}/edit"),
			"summary": filament.NewResourcePage("/summary"),
		})
	archive := filament.NewResource[project]().Slug("archive").Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}")})
	client := newClient(t, filament.NewPanel("staff").Resources(projects, archive).Pages(
		filament.NewPage("dashboard"), filament.NewPage("reports").AuthorizeAccess(auth.DenyAsNotFound()),
	))
	_, rows := readDataFixture(t)
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
	client.Get("/staff/dashboard").AssertOK().AssertPropMissing("panel.globalSearch")
	projects.GloballySearchable(true)
	client.Get("/staff/dashboard").AssertOK().AssertProp("panel.globalSearch", map[string]any{"keyBindings": []string{}, "debounce": 500})
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result.0.results", 1).
		AssertJSONPath("result.0.results.0.url", "/staff/projects/5/edit")
	projects.GlobalSearchResultURL(func(_ context.Context, record *filament.Record) (string, error) {
		return fmt.Sprint("/staff/projects/", record.Key, "/?tab=details"), nil
	})
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result", 0)
	for _, destination := range []string{"/staff/reports?group=projects", "reports", "/staff/archive/1", "archive/1"} {
		projects.GlobalSearchResultURL(destination)
		client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result", 0)
	}
	projects.GlobalSearchResultURL("/staff/projects/5/edit")
	client.PostJSON("/staff/dashboard", searchRequest("Ash")).AssertOK().AssertJSONCount("result", 0)
	projects.GlobalSearchResultURL("https://example.net/staff/reports?group=projects")
	client.PostJSON("/staff/dashboard", searchRequest("Fir")).AssertOK().AssertJSONPath("result.0.results.0.url", "https://example.net/staff/reports?group=projects")
	projects.GlobalSearchResultURL("/staff/projects/summary")
	client.PostJSON("/staff/dashboard", searchRequest("Fir")).AssertOK().AssertJSONPath("result.0.results.0.url", "/staff/projects/summary")
	projects.GlobalSearchResultURL(func(ctx context.Context, record *filament.Record) (string, error) {
		return projects.URL().Page("edit").Record(record).Build(ctx)
	})
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result.0.results", 1).
		AssertJSONPath("result.0.results.0.title", "5")
}

func TestGlobalSearchChecksTheEditActionWithViewerHeadersAndOnlyTheDestinationQuery(t *testing.T) {
	edit := actions.NewEditAction().AuthorizeUsing(func(ctx *filament.Context) error {
		request := ctx.Request()

		return auth.Allow(request.Header.Get("X-Gateway") == "verified" && request.URL.Query().Get("mode") != "blocked")
	})
	projects := filament.NewResource[namedProject]().Slug("projects").GloballySearchable(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true)}).
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(edit).
		Pages(map[string]*filament.Page{"edit": filament.NewEditRecord("/{record}/edit")})
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &namedProject{ID: 1, Name: "atlas"}); err != nil {
		t.Fatal(err)
	}
	const path = "/staff/dashboard?mode=blocked"
	const destination = "/staff/projects/atlas/edit"
	client.PostJSON(path, searchRequest("atlas")).AssertOK().AssertJSONCount("result", 0)
	verified := client.WithHeader("X-Gateway", "verified")
	verified.PostJSON(path, searchRequest("atlas")).AssertOK().AssertJSONPath("result.0.results.0.url", destination)
	projects.GlobalSearchResultURL(destination + "?mode=blocked")
	verified.PostJSON("/staff/dashboard", searchRequest("atlas")).AssertOK().AssertJSONCount("result", 0)
	projects.GlobalSearchResultURL(destination + "?mode=manage")
	verified.PostJSON(path, searchRequest("atlas")).AssertOK().AssertJSONPath("result.0.results.0.url", destination+"?mode=manage")
}

func TestGlobalSearchAuthorizesTheDestinationRecordAndQueryInsteadOfTheOrigin(t *testing.T) {
	projects := filament.NewResource[project]().GloballySearchable(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true)}).
		AuthorizeEditUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Budget == 30) }).
		Pages(map[string]*filament.Page{
			"info": filament.NewResourcePage("/{record}/info"),
			"edit": filament.NewResourcePage("/{record}/edit"),
			"view": filament.NewResourcePage("/{record}").AuthorizeAccess(func(ctx *filament.Context) error {
				request := ctx.Request()

				return auth.Allow(request.PathValue("record") == "5" && request.URL.RawQuery == "")
			}),
			"report": filament.NewResourcePage("/{record}/report").AuthorizeAccess(func(ctx *filament.Context) error {
				request := ctx.Request()

				return auth.Allow(request.PathValue("record") == "1" && request.URL.Query().Get("tab") == "summary")
			}),
		})
	client := newClient(t, filament.NewPanel("staff").Resources(projects))
	_, rows := readDataFixture(t)
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
	client.PostJSON("/staff/projects/1/info?tab=origin", searchRequest("Oak")).AssertOK().AssertJSONCount("result.0.results", 1).
		AssertJSONPath("result.0.results.0.url", "/staff/projects/5")
	projects.AuthorizeRecordUsing(func(ctx context.Context, _ *project) error {
		_, page := (&filament.Context{Context: ctx}).ResourcePage()

		return auth.Allow(page != "view")
	})
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result.0.results", 1).
		AssertJSONPath("result.0.results.0.url", "/staff/projects/5/edit")
	projects.GlobalSearchResultURL("/staff/projects/5")
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result", 0)
	projects.GlobalSearchResultURL(func(_ context.Context, record *filament.Record) (string, error) {
		return fmt.Sprint("/staff/projects/", record.Key, "/report?tab=summary"), nil
	})
	client.PostJSON("/staff/dashboard", searchRequest("Oak")).AssertOK().AssertJSONCount("result.0.results", 1).
		AssertJSONPath("result.0.results.0.url", "/staff/projects/1/report?tab=summary")
}

func TestGlobalSearchChecksFieldAccessBeforeMatchingAndBeforeCallingResultCallbacks(t *testing.T) {
	projects := filament.NewResource[dataProject]().GloballySearchable(true).RecordTitleAttribute("budget").
		Attributes([]filament.ResourceAttribute{
			dataProjectName.Attribute(), dataProjectBudget.Attribute(), filament.NewAttribute("organization.name"),
			filament.NewAttributeGroup("internal").Readable(false).Attributes(filament.NewAttribute("status")),
			filament.NewAttribute("organization_id"), filament.NewAttribute("active"),
		}).List(filament.NewRecordList().Only("name", "status", "budget", "organization_id", "organization.name").Where("organization_id", 7).Searchable("status")).
		GloballySearchableAttributes(func(context.Context) ([]string, error) {
			return []string{"name", "budget", "organization_id", "organization.name", "status", "active"}, nil
		}).
		GlobalSearchResultURL(func(_ context.Context, record *filament.Record) (string, error) {
			assertJSONEqual(t, record.Attributes, map[string]any{"name": "Ash"})
			record.Key, record.Attributes["name"] = 42, "Changed"

			return "/projects", nil
		}).
		GlobalSearchResultDetails(func(_ context.Context, record *filament.Record) ([][2]string, error) {
			assertJSONEqual(t, record.Key, 6)
			record.Key, record.Attributes["budget"] = 100, "Hidden"

			return [][2]string{{"Name", record.Attributes["name"].(string)}, {"Blank", " "}, {"Phase", "0"}}, nil
		})
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&resourceReader{ID: 2})
	fixture, rows := readDataFixture(t)
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("data_organizations").Insert(client.Context(), fixture.Organizations...); err != nil {
		t.Fatal(err)
	}
	for _, search := range []string{"Fir", "North", "open", "60", "7", "1"} {
		client.PostJSON("/staff/dashboard", searchRequest(search)).AssertOK().AssertJSONCount("result", 0)
	}
	client.PostJSON("/staff/dashboard", searchRequest("Ash")).AssertOK().AssertJSONCount("result.0.results", 1).
		AssertJSONPath("result.0.results.0.title", "6").AssertJSONPath("result.0.results.0.details", []map[string]string{
		{"label": "Name", "value": "Ash"}, {"label": "Phase", "value": "0"},
	})
}

func TestGlobalSearchRechecksPartiallyVisibleMatchesOncePerSetOfReadableAttributes(t *testing.T) {
	projects := filament.NewResource[dataProject]().GloballySearchable(true).RecordTitleAttribute("name").
		Attributes([]filament.ResourceAttribute{dataProjectName.Attribute().Searchable(true), filament.NewAttribute("status").Searchable(true)}).
		GlobalSearchResultURL("/projects")
	var queries []string
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "projects") {
			queries = append(queries, strings.ToLower(query.SQL))
		}
	}, filament.NewPanel("staff").Resources(projects)).ActingAs(&resourceReader{ID: 2})
	_, rows := readDataFixture(t)
	rows = append(rows, db.Values{"id": 9, "organization_id": 7, "active": true, "name": "Fir", "status": "closed", "budget": 0})
	if err := db.Table("projects").Insert(client.Context(), rows...); err != nil {
		t.Fatal(err)
	}

	// The auditor can read the status of a closed project, but not its name.
	queries = nil
	client.PostJSON("/staff/dashboard", searchRequest("closed")).AssertOK().AssertJSONCount("result.0.results", 2).
		AssertJSONPath("result.0.results.0.title", "4").AssertJSONPath("result.0.results.1.title", "9")
	// PostgreSQL binds the candidate keys as one array, so it compares them with `= any()` instead of `in ()`.
	isLimitedToCandidates := len(queries) == 2 && (strings.Contains(queries[1], " in (") || strings.Contains(queries[1], " = any(")) && strings.Contains(queries[1], "limit")
	if !isLimitedToCandidates {
		t.Fatalf("got %v, want a bounded search and one recheck limited to candidate keys", queries)
	}
	for _, term := range []string{"Fir", "Fir closed"} {
		client.PostJSON("/staff/dashboard", searchRequest(term)).AssertOK().AssertJSONCount("result", 0)
	}
}

func TestGlobalSearchScopesRecordsAndLinksToEachTenantUnlessShared(t *testing.T) {
	resource := func(slug string) *filament.Resource[tenantProject] {
		return filament.NewResource[tenantProject]().Slug(slug).GloballySearchable(true).
			Attributes([]filament.ResourceAttribute{filament.NewAttribute("id").Searchable(true)}).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}")})
	}
	var received []int64
	projects := resource("projects").ModifyQueryUsing(func(ctx context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		var err error
		received, err = query.OrderBy("id").Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}

		return model.Query[tenantProject]().WhereEq("id", 11).OrWhere("id", ">", 11)
	})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects, resource("catalogue").ScopeToTenant(false))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, test := range cases.Visits {
		if test.Status != 200 {
			continue
		}
		methods := client.Get(strings.TrimSuffix(test.Path, "projects") + "dashboard").AssertOK().Prop[string]("page.methodsUrl")
		response := client.PostJSON(methods, searchRequest("1")).AssertOK().AssertJSONCount("result", 2).
			AssertJSONCount("result.0.results", len(test.Projects)).AssertJSONCount("result.1.results", 3).JSON[searchResponse]()
		assertJSONEqual(t, received, test.Projects)
		for index, key := range test.Projects {
			assertJSONEqual(t, response.Groups[0].Results[index].URL, fmt.Sprintf("%s/%d", test.Path, key))
		}
		for index, row := range cases.Projects {
			assertJSONEqual(t, response.Groups[1].Results[index].Title, fmt.Sprint(row["id"]))
		}
	}
}
