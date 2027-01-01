package filament_test

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"net/url"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/ai"
	"go.laravel.com/aitest"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
	"golang.org/x/net/http/httpguts"
)

const apiMediaType = "application/vnd.api+json"

type apiCaller struct {
	ID int64
	projectAccess
	Outsider bool
}

func (c apiCaller) AuthIdentifier() string {
	return strconv.FormatInt(c.ID, 10)
}

func (apiCaller) AuthPassword() string {
	return ""
}

func (apiCaller) AuthRememberToken() string {
	return ""
}

type apiProjectAttribute string

const (
	apiProjectName   apiProjectAttribute = "name"
	apiProjectStatus apiProjectAttribute = "status"
	apiProjectBudget apiProjectAttribute = "budget"
)

var apiProjectAttributes = []filament.HasAttribute{apiProjectName, apiProjectStatus, apiProjectBudget}

func (a apiProjectAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case apiProjectName:
		return attribute.Sortable(true).Searchable(true).Description("Project name")
	case apiProjectStatus:
		return attribute.Searchable(true).Options([][2]string{{"open", "Open"}, {"closed", "Closed"}})
	default:
		return attribute.Sortable(true)
	}
}

func projectAPIClient(t *testing.T) func(caller string) *laraveltest.Client {
	t.Helper()

	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[apiCaller](ctx).Tenant)
		}).
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Allow(!auth.User[apiCaller](ctx).Blocked)
		}).
		AuthorizeRecordUsing(func(ctx context.Context, record *project) error {
			return auth.Allow(auth.User[apiCaller](ctx).Manager || record.Status != "closed")
		}).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name").Sortable(true),
			filament.NewAttribute("status"),
			filament.NewAttribute("budget").Sortable(true).Readable(func(ctx context.Context) (bool, error) {
				return auth.User[apiCaller](ctx).Manager, nil
			}),
		}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			filters.NewTextFilter("cost").Attribute("budget"),
			filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			filters.NewQueryBuilder().Constraints(
				filters.NewTextConstraint("title").Attribute("name").Operators(filters.NewEqualsOperator()),
				filters.NewTextConstraint("state").Attribute("status"),
				filters.NewTextConstraint("cost").Attribute("budget").Operators(filters.NewEqualsOperator()),
			),
		})).
		Lists(map[string]*filament.RecordList{
			"active":  filament.NewRecordList().Where("active", true).DefaultSort("name").Paginated(2, 5),
			"summary": filament.NewRecordList(),
		})
	tableOnly := filament.NewResource[project]().Slug("table-only").
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList()}).
		API(filament.NewAPI().Lists("active"))
	directory := filament.NewResource[project]().Slug("directory").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttributeFromAttribute(apiProjectBudget)}).
		List(filament.NewRecordList().DefaultSort("budget").Paginated(2)).
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[apiCaller](ctx).Tenant)
		}).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("name"),
			tables.NewTextColumn("budget").Sortable(true),
		).DefaultSort("budget").Paginated(2)).
		API(filament.NewAPI().Only("name"))
	memberMode := func(mode filament.PaginationMode) func(context.Context) (filament.PaginationMode, error) {
		return func(ctx context.Context) (filament.PaginationMode, error) {
			if auth.User[apiCaller](ctx).Manager {
				return filament.PaginationModeDefault, nil
			}

			return mode, nil
		}
	}
	catalog := filament.NewResource[project]().Slug("catalog").
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[apiCaller](ctx).Tenant)
		}).
		Attributes(apiProjectAttributes).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"), tables.NewTextColumn("budget")).
			DefaultSort("budget").DefaultSortDirection(db.Desc).Paginated(10)).
		List(filament.NewRecordList().SortQuery("status_then_name", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
			return query.OrderByDirection("status", direction).OrderByDirection("name", direction)
		})).
		Lists(map[string]*filament.RecordList{
			"active": filament.NewRecordList().ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
				return query.WhereEq("active", true)
			}).Paginated(2, 5),
			"summary": filament.NewRecordList(),
		}).
		API(filament.NewAPI().RecordOnly("name", "budget").
			DefaultList(filament.NewRecordList().Only("name", "status").Paginated(1, 3).PaginationMode(memberMode(filament.PaginationModeSimple)).Filters([]filament.ListFilter{
				filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}}),
			})).
			Lists("active").
			ModifyListUsing("active", func(list *filament.RecordList) *filament.RecordList {
				return list.Only("name").Paginated(2, 3).PaginationMode(memberMode(filament.PaginationModeCursor))
			}).
			ModifyListUsing("summary", func(*filament.RecordList) { panic("unexpected unpublished list read") }))
	admit := func(caller *apiCaller) bool { return !caller.Outsider }
	staff := filament.NewPanel("staff").Path("/admin").CanAccessPanel[apiCaller](admit).OpenAPI(true).
		Resources(projects.API(func(api *filament.API) *filament.API {
			return api.Only("name", "status").Lists("active").
				AttributeSchema("status", map[string]any{"type": "string", "enum": []string{"open", "closed"}})
		}), directory, catalog, tableOnly)
	office := filament.NewPanel("office").CanAccessPanel[apiCaller](admit).OpenAPI(true).
		Resources(projects.API(func(api *filament.API) { api.WithoutOnly().Lists().WithoutAttributeSchema("status") }))
	client := newClient(t, staff, office).WithoutRedirects()

	return func(caller string) *laraveltest.Client {
		if caller == "guest" {
			return client
		}

		return client.ActingAs(&apiCaller{
			ID:            1,
			projectAccess: projectAccess{Tenant: 7, Manager: caller == "manager", Blocked: caller == "blocked"},
			Outsider:      caller == "outsider",
		})
	}
}

func TestResourceAPIReadsUseThePanelAndCallerForEachRequest(t *testing.T) {
	var cases []struct {
		Path         string
		QueryBuilder json.RawMessage
		Caller       string
		Status       int
		Field        string
		JSON         map[string]any
		Accept       string
		ContentType  string
		Unmatched    bool
	}
	var fixture struct{ Projects []db.Values }
	for path, target := range map[string]any{"api-reads.json": &cases, "reads.json": &fixture} {
		data, err := os.ReadFile("../../conformance/" + path)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(data, target); err != nil {
			t.Fatal(err)
		}
	}

	client := projectAPIClient(t)
	if err := db.Table("projects").Insert(client("guest").Context(), fixture.Projects...); err != nil {
		t.Fatal(err)
	}
	client("manager").Get("/api/staff/table-only/lists/active").AssertNotFound()

	for _, test := range cases {
		caller := cmp.Or(test.Caller, "manager")
		if test.QueryBuilder != nil {
			test.Path += "?filter[queryBuilder]=" + url.QueryEscape(string(test.QueryBuilder))
		}
		t.Log(caller, test.Path, test.Accept, test.ContentType)
		request := client(caller).WithHeader("Accept", cmp.Or(test.Accept, apiMediaType))
		if test.ContentType != "" {
			request = request.WithHeader("Content-Type", test.ContentType)
		}
		response := request.Get(test.Path).AssertStatus(test.Status)
		if test.Unmatched {
			continue
		}
		assertAPIHeaders(t, response)
		if test.JSON != nil {
			response.AssertExactJSON(test.JSON)
		}
		if test.Field != "" {
			response.AssertStatus(http.StatusBadRequest).AssertExactJSON(invalidSelectionDocument(test.Field))
		} else if test.Status >= 400 {
			response.AssertJSONPath("errors.0.status", strconv.Itoa(test.Status)).
				AssertJSONPath("errors.0.title", http.StatusText(test.Status))
		}
	}
}

func TestResourceAPISearchTreatsPhrasesWildcardsAndZeroLiterallyAndLimitsTheNumberOfTerms(t *testing.T) {
	client := projectAPIClient(t)("manager")
	phrase := strings.Repeat("x ", 50) + "x"
	for index, name := range []string{"Oak 0", "Oak Avenue", "Avenue Oak", `50%_\`, "x", phrase} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), OrganizationID: 7, Name: name, Status: "open"}); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/api/staff/catalog?searchTerm="
	for _, test := range []struct {
		term  string
		total int
	}{
		{"", 6},
		{"  0  ", 2},
		{`"oak   avenue"`, 1},
		{"oak\tavenue", 2},
		{"%", 1},
		{"_", 1},
		{`\`, 1},
		{strings.Repeat("x ", 50), 2},
		{"  " + phrase + "  ", 1},
		{strings.Repeat("é", 1000), 0},
	} {
		client.Get(path+url.QueryEscape(test.term)).AssertOK().AssertJSONPath("meta.total", test.total)
	}
	for _, invalid := range []string{"oak\x00", strings.Repeat("é", 1001)} {
		client.Get(path + url.QueryEscape(invalid)).AssertStatus(400).AssertExactJSON(invalidSelectionDocument("searchTerm"))
	}
}

func TestResourceAPIReadsAndSearchUseOnlyDeclaredAttributesAvailableToTheCaller(t *testing.T) {
	projects := filament.NewResource[project]().Attributes(apiProjectAttributes).
		Attributes(func(context.Context) ([]filament.ResourceAttribute, error) {
			return []filament.ResourceAttribute{
				filament.NewAttributeFromAttribute(apiProjectName).Searchable(func(ctx context.Context) (bool, error) { return auth.ID(ctx) == "1", nil }),
				filament.NewAttributeFromAttribute(apiProjectStatus).Readable(false),
				filament.NewAttributeFromAttribute(apiProjectBudget),
			}, nil
		}).Table(tables.NewTable().Columns(tables.NewTextColumn("status")).Paginated(1).
		Filters([]filament.ListFilter{filters.NewTextFilter("name")})).
		Lists(map[string]*filament.RecordList{"costs": filament.NewRecordList().Only("budget")}).
		API(filament.NewAPI().Lists("costs"))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "private", Budget: 10}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/staff/projects"
	manager := client.ActingAs(&panelUser{ID: 1})
	manager.Get(path+"?searchTerm=oak").AssertOK().AssertJSONPath("meta.perPage", 10).
		AssertJSONPath("data.0.attributes", map[string]any{"name": "Oak", "budget": 10})
	manager.Get(path+"?searchTerm=private").AssertOK().AssertJSONPath("meta.total", 0)
	manager.Get(path + "/lists/costs?searchTerm=oak").AssertStatus(400)
	manager.Get(path + "?filter[name]=Oak").AssertStatus(400)
	member := client.ActingAs(&panelUser{ID: 2})
	member.Get(path + "?searchTerm=oak").AssertStatus(400)
	document := member.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertKeys(t, parameters, "fields[projects]", "sort", "page[number]", "page[size]")
	projects.Attributes(apiProjectAttributes)
	member.Get(path+"?searchTerm=private").AssertOK().AssertJSONPath("meta.total", 1)
	projects.Attributes([]filament.ResourceAttribute{filament.NewAttributeFromAttribute(apiProjectBudget).Searchable(true)})
	member.Get(path+"?searchTerm=10").AssertOK().AssertJSONPath("meta.total", 1)
}

func TestResourceAPIExcludesDisplayAliasesBeforeResolvingModelColumns(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("budget").Searchable(true), filament.NewAttribute("tasks_count"),
	}).Table(tables.NewTable().Columns(tables.NewTextColumn("tasks_count").Counts("tasks"))).
		List(filament.NewRecordList().DefaultSort("budget")).API(filament.NewAPI().Only("name"))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/api/staff/projects").AssertOK().AssertJSONPath("data.0.attributes", map[string]any{"name": "Oak"})
	client.Get("/api/staff/projects?searchTerm=0").AssertStatus(400)
	client.Get("/api/staff/openapi.json").AssertOK()
}

type guardedBudget func(*filament.Context) error

func (g guardedBudget) Attribute() *filament.Attribute {
	return filament.NewAttribute("budget").Sortable(true).AuthorizeView(g)
}

func TestResourceAPIChecksBothCaseAndLocalViewDecisionsOnceWithTheWholeRecord(t *testing.T) {
	var checks int
	budget := guardedBudget(func(ctx *filament.Context) error {
		checks++
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(auth.ID(ctx) != "2" && (record == nil || record.Active))
	})
	attribute := filament.NewAttributeFromAttribute(budget)
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{attribute}).API(true)
	client := newClient(t, filament.NewPanel("staff").Resources(projects))
	for index, status := range []string{"open", "closed", "open"} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Active: index != 2, Status: status, Budget: 30}); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/api/staff/projects"
	manager := client.ActingAs(&panelUser{ID: 1})
	manager.Get(path).AssertOK().AssertJSONPath("data.1.attributes.budget", 30).AssertJSONMissingPath("data.2.attributes.budget")
	if checks != 4 {
		t.Fatalf("got %d view checks, want one without a record and one per record", checks)
	}
	local := func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(auth.ID(ctx) != "3" && (record == nil || record.Status == "open"))
	}
	attribute.AuthorizeView(local)
	manager.Get(path).AssertOK().AssertJSONPath("data.0.attributes.budget", 30).
		AssertJSONMissingPath("data.1.attributes.budget").AssertJSONMissingPath("data.2.attributes.budget")
	for _, id := range []int64{2, 3} {
		member := client.ActingAs(&panelUser{ID: id})
		member.Get(path + "/1").AssertOK().AssertJSONMissingPath("data.attributes.budget")
		member.Get(path + "?sort=budget").AssertStatus(400)
	}
	projects.Attributes([]filament.ResourceAttribute{filament.NewAttributeFromAttribute(apiProjectBudget).AuthorizeView(local)})
	manager.Get(path).AssertOK().AssertJSONPath("data.0.attributes.budget", 30).AssertJSONMissingPath("data.1.attributes.budget")
}

func TestResourceAPIWithoutAttributesRestoresTableDefaultsOnlyForDirectReads(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name"))
	projects := filament.NewResource[project]().Table(table).Attributes(func(context.Context) ([]filament.ResourceAttribute, error) {
		panic("cleared declaration ran")
	}).WithoutAttributes().API(true)
	keys := filament.NewResource[project]().Slug("keys").Table(table).Attributes([]filament.HasAttribute{}).API(true)
	client := newClient(t, filament.NewPanel("staff").Resources(projects, keys)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/api/staff/projects").AssertNotFound()
	client.Get("/api/staff/keys").AssertOK().AssertJSONPath("data.0.id", "1").AssertJSONPath("data.0.attributes", map[string]any{})
	page, err := projects.Paginate(client.Context())
	if err != nil || page.Items()[0].Attributes["name"] != "Oak" {
		t.Fatalf("got %v, %v, want the name from the table", page, err)
	}
}

func assertAPIHeaders(t *testing.T, response *webtest.Response) {
	t.Helper()
	response.AssertHeader("Content-Type", apiMediaType)
	// Laravel's CORS middleware adds a separate Vary: Origin header.
	if vary := response.Header.Values("Vary"); !httpguts.HeaderValuesContainsToken(vary, "Accept") {
		t.Fatalf("got Vary: %v, want it to include Accept", vary)
	}
}

func invalidSelectionDocument(field string) map[string]any {
	return map[string]any{"errors": []map[string]any{{
		"status": "400", "title": "Invalid selection.", "source": map[string]string{"parameter": field},
	}}}
}

func TestResourceAPIRequiresAGuardBeforeSharedAuthenticationMiddleware(t *testing.T) {
	panel := filament.NewPanel("staff").Middleware(auth.Authenticate{}).
		Resources(filament.NewResource[project]().Attributes([]filament.HasAttribute{}).API(true))
	newClient(t, panel).Get("/api/staff/projects").AssertUnauthorized()
}

func TestResourceAPINegotiatesBeforePanelMiddlewareAndPreservesItsErrorHeaders(t *testing.T) {
	panel := filament.NewPanel("staff").Resources(filament.NewResource[project]().Attributes([]filament.HasAttribute{}).API(true)).
		APIMiddleware(web.MiddlewareFunc(func(*web.Request, web.Next) *web.Response {
			return web.Abortf(http.StatusTooManyRequests, "Internal limit").WithHeader("Retry-After", "60")
		}))
	client := newClient(t, panel)
	const path = "/api/staff/projects"
	client.WithHeader("Accept", apiMediaType+";q=0.000, */*").Get(path).
		AssertStatus(http.StatusNotAcceptable).AssertHeaderMissing("Retry-After")
	client.WithHeader("Content-Type", apiMediaType+";q=1").Get(path).
		AssertStatus(http.StatusUnsupportedMediaType).AssertHeaderMissing("Retry-After")
	response := client.WithHeader("Content-Type", "text/plain").
		WithHeader("Accept", apiMediaType+`;profile="https://example.org/one,two;three";q=0.001`).Get(path)
	assertAPIHeaders(t, response)
	response.AssertStatus(http.StatusTooManyRequests).AssertHeader("Retry-After", "60").
		AssertExactJSON(map[string]any{"errors": []map[string]string{{"status": "429", "title": "Too Many Requests"}}})
}

func TestResourceAPIRunsTheRequestGuardBeforeCommonMiddlewareAndPanelChecksWithoutASession(t *testing.T) {
	guard := auth.Via(func(r *web.Request) (*panelUser, error) {
		if r.HasSession() {
			return nil, errors.New("unexpected session")
		}
		switch r.BearerToken() {
		case "verified":
			return &panelUser{ID: 1, Membership: "staff", EmailVerifiedAt: new(time.Now())}, nil
		case "unverified", "outsider", "exempt":
			return &panelUser{ID: 2, Membership: r.BearerToken()}, nil
		}

		return nil, nil
	})
	panel := filament.NewPanel("staff").Login[panelUser]().EmailVerification[panelUser]().
		RequiresEmailVerification(func(user *panelUser) bool { return user.Membership == "unverified" }).
		CanAccessPanel(func(user *panelUser) bool { return user.Membership != "outsider" }).
		Middleware(auth.Authenticate{}).APIMiddleware(guard).OpenAPI(true).
		Resources(filament.NewResource[project]().Attributes([]filament.HasAttribute{}).API(true))
	client := newClient(t, panel).WithoutRedirects()
	for _, path := range []string{"/api/staff/projects", "/api/staff/openapi.json"} {
		client.Get(path).AssertUnauthorized().AssertHeaderMissing("Location").AssertHeaderMissing("Set-Cookie")
		client.WithToken("outsider").Get(path).AssertForbidden()
		client.WithToken("unverified").Get(path).AssertForbidden().AssertHeaderMissing("Location").AssertHeaderMissing("Set-Cookie")
		client.WithToken("verified").Get(path).AssertOK().AssertHeaderMissing("Set-Cookie")
		client.WithToken("exempt").Get(path).AssertOK()
	}
	client.ActingAs(&panelUser{ID: 1}).Get("/staff/dashboard").AssertOK()
}

func TestResourceAPISettingsAreCapturedPerPanelWithoutReplacingTheResource(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)})
	private := filament.NewPanel("private").Resources(projects)
	settings := filament.NewAPI().DefaultList(false).Lists("active").Only()
	projects.API(settings)
	settings.Lists().WithoutOnly()
	named := filament.NewPanel("named").Resources(projects.API(func(api *filament.API) { api.Record(false) }))
	disabled := filament.NewPanel("disabled").Resources(projects.API(false))
	keys := filament.NewPanel("keys").Resources(projects.API(func(api *filament.API) *filament.API {
		api.Record(true)

		return nil
	}))
	defaults := filament.NewPanel("defaults").Resources(
		projects.API(filament.NewAPI().Enabled(false)).API(true),
		filament.NewResource[project]().Slug("lookup").Attributes([]filament.HasAttribute{}).WithoutList().API(true),
	)
	for _, panel := range []*filament.Panel{private, named, disabled, keys, defaults} {
		if registered, err := panel.Resource("projects"); err != nil || registered != projects {
			t.Fatalf("got %p, %v, want the original resource %p", registered, err, projects)
		}
	}
	client := newClient(t, private, named, disabled, keys, defaults)
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Active: true}); err != nil {
		t.Fatal(err)
	}
	client.Get("/api/defaults/projects").AssertUnauthorized()
	reader := client.ActingAs(&panelUser{ID: 1})
	for _, path := range []string{
		"/api/private/projects", "/api/private/projects/1", "/api/disabled/projects/lists/active",
		"/api/named/projects", "/api/named/projects/1", "/api/defaults/projects/lists/active", "/api/defaults/lookup",
	} {
		reader.Get(path).AssertNotFound()
	}
	reader.Get("/api/named/projects/lists/active").AssertOK().AssertJSONPath("data.0.attributes", map[string]any{})
	reader.Get("/api/keys/projects/1").AssertOK().AssertJSONPath("data.attributes", map[string]any{})
	reader.Get("/api/defaults/lookup/1").AssertOK().AssertJSONPath("data.id", "1")
	reader.Get("/api/defaults/projects/1").AssertOK().AssertJSONPath("data.attributes.name", "Oak")
	reader.Get("/api/defaults/projects").AssertOK().AssertJSONPath("data.0.attributes.name", "Oak")
}

func TestResourceAPIRouteSettingsCanBeResetWithoutChangingEarlierPanelsOrDirectReads(t *testing.T) {
	list := filament.NewRecordList().Only("status", "budget").Paginated(1)
	settings := filament.NewAPI().Only("name", "status").RecordOnly("name", "budget").
		DefaultList(false).DefaultList(list).Lists("active").
		ModifyListUsing("active", func(*filament.RecordList) { panic("replaced callback") }).
		ModifyListUsing("active", func(list *filament.RecordList) *filament.RecordList {
			list.Only()

			return nil
		})
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("status"), filament.NewAttribute("budget"),
	}).Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)}).API(settings)
	staff := filament.NewPanel("staff").Resources(projects)
	list.Only("name").Paginated(5)
	settings.ModifyListUsing("active", func(list *filament.RecordList) { list.Only("status") })
	office := filament.NewPanel("office").Resources(projects.API(func(api *filament.API) {
		api.WithoutRecordOnly().DefaultList(true).WithoutModifyListUsing("active")
	}))
	client := newClient(t, staff, office).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Active: true, Status: "open", Budget: 10}); err != nil {
		t.Fatal(err)
	}
	client.Get("/api/staff/projects/1").AssertOK().AssertJSONPath("data.attributes", map[string]string{"name": "Oak"})
	client.Get("/api/staff/projects").AssertOK().AssertJSONPath("meta.perPage", 1).AssertJSONPath("data.0.attributes", map[string]string{"status": "open"})
	client.Get("/api/staff/projects/lists/active").AssertOK().AssertJSONPath("data.0.attributes", map[string]any{})
	attributes := map[string]string{"name": "Oak", "status": "open"}
	client.Get("/api/office/projects/1").AssertOK().AssertJSONPath("data.attributes", attributes)
	client.Get("/api/office/projects").AssertOK().AssertJSONPath("meta.perPage", 10).AssertJSONPath("data.0.attributes", attributes)
	client.Get("/api/office/projects/lists/active").AssertOK().AssertJSONPath("data.0.attributes", attributes)
	page, err := projects.Paginate(client.Context(), filament.ListOptions{List: "active"})
	if err != nil || page.PerPage() != 10 || len(page.Items()[0].Attributes) != 3 {
		t.Fatalf("got %+v, %v, want the unmodified named list", page, err)
	}
}

func TestResourceAPIListOverridesAndOpenAPIUseFreshSettingsForEachCaller(t *testing.T) {
	failure := errors.New("membership unavailable")
	configure := func(ctx context.Context, list *filament.RecordList) (*filament.RecordList, error) {
		switch auth.User[panelUser](ctx).Membership {
		case "unavailable":
			return nil, failure
		case "manager":
			return list, nil
		default:
			return list.Only("name"), nil
		}
	}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("status"),
	}).Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)}).
		API(filament.NewAPI().DefaultList(configure).Lists("active").ModifyListUsing("active", configure))
	staff := filament.NewPanel("staff").OpenAPI(true).Resources(projects)
	office := filament.NewPanel("office").OpenAPI(true).Resources(projects.API(func(api *filament.API) {
		api.DefaultList(true).WithoutModifyListUsing("active")
	}))
	client := newClient(t, staff, office)
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Active: true, Status: "open"}); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct {
		panel, membership string
		attributes        map[string]string
		fields            []string
	}{
		{"staff", "member", map[string]string{"name": "Oak"}, []string{"name"}},
		{"staff", "manager", map[string]string{"name": "Oak", "status": "open"}, []string{"name", "status"}},
		{"office", "member", map[string]string{"name": "Oak", "status": "open"}, []string{"name", "status"}},
	} {
		reader := client.ActingAs(&panelUser{ID: 1, Membership: test.membership})
		prefix := "/api/" + test.panel
		document := reader.Get(prefix + "/openapi.json").AssertOK().JSON[map[string]any]()
		for _, path := range []string{prefix + "/projects", prefix + "/projects/lists/active"} {
			reader.Get(path).AssertOK().AssertJSONPath("data.0.attributes", test.attributes)
			operation := openAPIObject(document, "paths", path, "get")
			assertKeys(t, openAPIObject(responseSchema(operation, "200"), "properties", "data", "items", "properties", "attributes", "properties"), test.fields...)
		}
	}
	for _, path := range []string{"/api/staff/projects", "/api/staff/projects/lists/active", "/api/staff/openapi.json"} {
		client.ActingAs(&panelUser{ID: 1, Membership: "unavailable"}).Get(path).AssertInternalServerError().AssertError(failure)
	}
}

func TestResourceAPIRejectsNilListSettings(t *testing.T) {
	for name, configure := range map[string]func(){
		"default": func() { filament.NewAPI().DefaultList((*filament.RecordList)(nil)) },
		"named":   func() { filament.NewAPI().ModifyListUsing("active", (func(*filament.RecordList))(nil)) },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Fatal("expected a configuration error")
				}
			}()
			configure()
		})
	}
}

func TestResourceAPIAndCalculatedColumnsShareListSortsButNotTableSorts(t *testing.T) {
	calls := 0
	priority := func(ctx context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
		calls++
		if auth.ID(ctx) != "1" {
			t.Error("sort did not receive the caller")
		}

		return query.OrderByRaw("case when budget > ? then 1 else 0 end "+direction.String(), 50)
	}
	list := filament.NewRecordList().SortQuery("priority", priority).DefaultSort("priority").DefaultSortDirection(db.Desc)
	allowed := false
	column := tables.NewTextColumn("priority").State("Normal").Sortable(func(context.Context) (bool, error) { return allowed, nil })
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name").Sortable(true).Searchable(true),
	}).Table(tables.NewTable().Columns(tables.NewTextColumn("name"), column).
		SortQuery("internal", func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
			return query.OrderByDirection("status", direction)
		})).List(list).Lists(map[string]*filament.RecordList{"names": filament.NewRecordList().Sorts("name")}).
		API(filament.NewAPI().Lists("names"))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects).
		Pages(filament.NewPage("overview").Content([]filament.Component{projects.GetTable()}))).ActingAs(&panelUser{ID: 1})
	for _, row := range []project{{ID: 1, Name: "Oak", Budget: 60}, {ID: 2, Name: "Fir", Budget: 80}, {ID: 3, Name: "Oak", Budget: 40}, {ID: 4, Name: "Oak", Budget: 70}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/api/staff/projects"
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertJSONEqual(t, parameters["sort"], map[string]any{"type": "string", "enum": []string{"priority", "-priority", "name", "-name"}, "default": "-priority"})
	names := parameterSchemas(t, openAPIObject(document, "paths", path+"/lists/names", "get"))
	assertJSONEqual(t, names["sort"], map[string]any{"type": "string", "enum": []string{"name", "-name"}})
	client.Get(path + "?sort=internal").AssertStatus(400)
	client.Get(path + "/lists/names?sort=priority").AssertStatus(400)
	if _, err := projects.Paginate(client.Context(), filament.ListOptions{Sort: "priority"}); !errors.Is(err, filament.InvalidSelection("sort")) {
		t.Fatalf("got %v, want the matching column to disable the named sort for direct reads", err)
	}
	if calls != 0 {
		t.Fatal("describing or rejecting a sort ran the query")
	}
	client.Get(path+"?searchTerm=Oak").AssertOK().AssertJSONPath("meta.total", 3).
		AssertJSONPath("data.0.id", "4").AssertJSONPath("data.1.id", "1").AssertJSONPath("data.2.id", "3")
	client.Get(path+"?sort=priority").AssertOK().AssertJSONPath("data.0.id", "3").AssertJSONPath("data.1.id", "1").
		AssertJSONPath("data.0.attributes", map[string]any{"name": "Oak"})
	allowed = true
	client.PostJSON("/staff/overview", call("projects", "getRecords", map[string]any{"sort": "priority"}, nil)).AssertOK().
		AssertJSONPath("result.columns.1.sortable", true).AssertJSONPath("result.records.0.key", "3").
		AssertJSONPath("result.sorts", []map[string]string{{"name": "internal", "label": "Internal"}})
	if calls != 3 {
		t.Fatalf("got %d sort queries, want one per read", calls)
	}
}

func TestNamedSortsCannotRestoreAnExcludedAttributeOrExtendAnAPIOverride(t *testing.T) {
	byBudget := func(_ context.Context, query *model.Builder[project], direction db.Direction) *model.Builder[project] {
		return query.OrderByDirection("budget", direction)
	}
	override := filament.NewRecordList()
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("budget").Readable(false),
	}).List(filament.NewRecordList().SortQuery("budget", byBudget).DefaultSort("budget").DefaultSortDirection(db.Desc)).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		API(filament.NewAPI().DefaultList(func(context.Context, *filament.RecordList) (*filament.RecordList, error) {
			return override, nil
		}))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects).
		Pages(filament.NewPage("overview").Content([]filament.Component{projects.GetTable()}))).ActingAs(&panelUser{ID: 1})
	for _, row := range []project{{ID: 1, Name: "Oak", Budget: 10}, {ID: 2, Name: "Fir", Budget: 80}} {
		if err := model.Create(client.Context(), &row); err != nil {
			t.Fatal(err)
		}
	}
	client.PostJSON("/staff/overview", call("projects", "getRecords", nil, nil)).AssertOK().
		AssertJSONMissingPath("result.sorts").AssertJSONPath("result.records.0.key", "1")
	client.PostJSON("/staff/overview", call("projects", "getRecords", map[string]any{"sort": "budget"}, nil)).AssertStatus(422)
	const path = "/api/staff/projects"
	client.Get(path).AssertOK().AssertJSONPath("data.0.id", "1")
	client.Get(path + "?sort=budget").AssertStatus(400)
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
	assertKeys(t, parameters, "fields[projects]", "page[number]", "page[size]")
	override.SortQuery("extra", byBudget)
	client.Get(path + "?sort=extra").AssertInternalServerError()
}

func TestResourceAPIOverridesCannotWidenExplicitListSelections(t *testing.T) {
	source := filament.NewRecordList().Only("name", "status").Sorts("name").Paginated(2, 5).Filters([]filament.ListFilter{
		filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
		filters.NewSelectFilter("stage").Attribute("status").Options([][2]string{{"open", "Open"}}),
		filters.NewTextFilter("match").Attribute("name"),
	})
	override := filament.NewRecordList().Only("name", "status", "budget").Sorts("name", "status").Paginated(5, 10).Filters([]filament.ListFilter{
		filters.NewSelectFilter("status").Options([][2]string{{"draft", "Draft"}, {"open", "Open"}}),
		filters.NewTextFilter("stage").Attribute("status"),
		filters.NewTextFilter("match").Attribute("status"),
		filters.NewTextFilter("name"),
	})
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name").Sortable(true), filament.NewAttribute("status").Sortable(true), filament.NewAttribute("budget"),
	}).List(source).Lists(map[string]*filament.RecordList{"active": filament.NewRecordList().Where("active", true)}).
		API(filament.NewAPI().DefaultList(override).Lists("active").ModifyListUsing("active", func(*filament.RecordList) *filament.RecordList {
			return override
		}))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	for _, path := range []string{"/api/staff/projects", "/api/staff/projects/lists/active"} {
		parameters := parameterSchemas(t, openAPIObject(document, "paths", path, "get"))
		assertKeys(t, parameters, "fields[projects]", "filter[stage]", "filter[status]", "sort", "page[number]", "page[size]")
		assertJSONEqual(t, openAPIObject(parameters, "fields[projects]", "items")["enum"], []string{"name", "status"})
		assertJSONEqual(t, openAPIObject(parameters, "filter[status]")["enum"], []string{"open"})
		assertJSONEqual(t, openAPIObject(parameters, "filter[stage]")["enum"], []string{"open"})
		assertJSONEqual(t, openAPIObject(parameters, "sort")["enum"], []string{"name", "-name"})
		assertJSONEqual(t, openAPIObject(parameters, "page[size]")["enum"], []int{5})
		client.Get(path+"?filter[status]=open&sort=name").AssertOK().AssertJSONPath("meta.perPage", 5)
		for _, query := range []string{"sort=status", "page[size]=10", "filter[status]=closed", "filter[status]=draft", "filter[stage]=closed", "filter[name]=Oak", "filter[match]=open"} {
			client.Get(path + "?" + query).AssertStatus(http.StatusBadRequest)
		}
	}
	for _, invalid := range []*filament.RecordList{
		filament.NewRecordList().Paginated(1),
		filament.NewRecordList().Paginated(2, 5).DefaultPaginationPageOption(2),
		filament.NewRecordList().Only("name").DefaultSort("status"),
	} {
		projects.List(invalid)
		client.Get("/api/staff/projects?sort=name").AssertInternalServerError()
		client.Get("/api/staff/openapi.json").AssertInternalServerError()
	}
}

func TestResourceAPIKeepsCustomFilterComparisonsWhenNarrowingChoices(t *testing.T) {
	stage := filters.NewSelectFilter("stage").Attribute("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}, {"draft", "Draft"}})
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			&projectNameFilter{filters.NewTextFilter("name")}, &projectStageFilter{stage},
		})).Lists(map[string]*filament.RecordList{"active": filament.NewRecordList()}).
		API(filament.NewAPI().DefaultList(filament.NewRecordList().Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
			return inherited, nil
		})).Lists("active").ModifyListUsing("active", func(list *filament.RecordList) {
			list.Filters([]filament.ListFilter{
				filters.NewTextFilter("name"),
				filters.NewSelectFilter("stage").Attribute("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
			})
		}))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	for _, path := range []string{"/api/staff/projects", "/api/staff/projects/lists/active"} {
		client.Get(path+"?filter[name]=oak&filter[stage]=open").AssertOK().AssertJSONPath("data.0.id", "1")
		client.Get(path + "?filter[name]=Oak").AssertStatus(http.StatusBadRequest)
		client.Get(path + "?filter[stage]=closed").AssertStatus(http.StatusBadRequest)
	}
	client.Get("/api/staff/projects?filter[stage]=draft").AssertOK()
	client.Get("/api/staff/projects/lists/active?filter[stage]=draft").AssertStatus(http.StatusBadRequest)
}

func TestResourceAPIEnforcesCustomOverrideComparisonsWithoutReplacingSourceValues(t *testing.T) {
	loads := 0
	stage := filters.NewSelectFilter("stage").Attribute("status").Options(func(context.Context) ([]forms.SelectOption, error) {
		loads++

		return []forms.SelectOption{forms.NewSelectOption("open", "Open"), forms.NewSelectOption("closed", "Closed")}, nil
	})
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status")}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("name"), stage})).
		API(filament.NewAPI().DefaultList(filament.NewRecordList().Filters([]filament.ListFilter{
			&projectNameFilter{filters.NewTextFilter("name")}, &projectStageFilter{stage},
		})))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "oak", Status: "open"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/api/staff/projects?filter[name]=Oak").AssertStatus(http.StatusBadRequest)
	client.Get("/api/staff/projects?filter[stage]=closed").AssertStatus(http.StatusBadRequest)
	client.Get("/api/staff/projects?filter[name]=oak&filter[stage]=open").AssertOK().AssertJSONPath("data.0.id", "1")
	if loads != 1 {
		t.Fatalf("got %d option loads, want one for the accepted comparison", loads)
	}
}

func TestResourceAPISnapshotsFixedFiltersForEachDefaultListWithoutLoadingChoices(t *testing.T) {
	loads := 0
	status := filters.NewSelectFilter("status").Options(func(context.Context) ([]forms.SelectOption, error) {
		loads++

		return []forms.SelectOption{forms.NewSelectOption("open", "Open")}, nil
	})
	list := filament.NewRecordList().Filters([]filament.ListFilter{status})
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")})
	api := filament.NewAPI()
	staff := filament.NewPanel("staff").OpenAPI(true).Resources(projects.API(api.DefaultList(list)))
	status.Options([][2]string{{"closed", "Closed"}})
	office := filament.NewPanel("office").OpenAPI(true).Resources(projects.API(api.DefaultList(list)))
	status.Options([][2]string{{"draft", "Draft"}})
	client := newClient(t, staff, office).ActingAs(&panelUser{ID: 1})
	if loads != 0 {
		t.Fatalf("got %d option loads at registration, want none", loads)
	}
	for panel, choice := range map[string]string{"staff": "open", "office": "closed"} {
		prefix := "/api/" + panel
		client.Get(prefix + "/projects?filter[status]=" + choice).AssertOK()
		client.Get(prefix + "/projects?filter[status]=draft").AssertStatus(http.StatusBadRequest)
		document := client.Get(prefix + "/openapi.json").AssertOK().JSON[map[string]any]()
		parameters := parameterSchemas(t, openAPIObject(document, "paths", prefix+"/projects", "get"))
		assertJSONEqual(t, openAPIObject(parameters, "filter[status]")["enum"], []string{choice})
	}
	if loads != 3 {
		t.Fatalf("got %d option loads, want one for each staff request", loads)
	}
}

func TestResourceAPIResolvesNamedSettingsOnceWhenNeededAndDoesNotQueryForOpenAPI(t *testing.T) {
	calls := map[string]int{}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
		Lists(map[string]*filament.RecordList{
			"active": filament.NewRecordList().PaginationPageOptions(func(context.Context) ([]int, error) {
				calls["sizes"]++

				return []int{1, 5}, nil
			}).Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
				calls["filters"]++

				return []filament.ListFilter{filters.NewSelectFilter("status").Options(func(context.Context) ([]forms.SelectOption, error) {
					calls["choices"]++

					return []forms.SelectOption{forms.NewSelectOption("open", "Open")}, nil
				})}, nil
			}),
		}).API(filament.NewAPI().Lists("active").ModifyListUsing("active", func(list *filament.RecordList) {
		calls["builder"]++
		list.Paginated(1, 2).Filters(func(_ context.Context, inherited []filament.ListFilter) ([]filament.ListFilter, error) {
			calls["amend"]++

			return inherited, nil
		}).ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			calls["query"]++

			return query.WhereEq("active", true)
		})
	}))
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	const path = "/api/staff/projects/lists/active"
	client.Get("/api/staff/projects").AssertOK()
	client.Get(path + "?invalid=1").AssertStatus(http.StatusBadRequest)
	projects.AuthorizeResourceUsing(func(context.Context) error { return auth.Deny("Not allowed") })
	client.Get(path).AssertForbidden()
	assertJSONEqual(t, calls, map[string]int{})
	projects.AuthorizeResourceUsing(func(context.Context) error { return nil })
	client.Get(path).AssertOK()
	assertJSONEqual(t, calls, map[string]int{"builder": 1, "sizes": 1, "filters": 1, "amend": 1, "query": 1})
	client.Get(path + "?filter[status]=open").AssertOK()
	assertJSONEqual(t, calls, map[string]int{"builder": 2, "sizes": 2, "filters": 2, "amend": 2, "query": 2, "choices": 1})
	client.Get("/api/staff/openapi.json").AssertOK()
	assertJSONEqual(t, calls, map[string]int{"builder": 3, "sizes": 3, "filters": 3, "amend": 3, "query": 2, "choices": 2})
}

func TestResourceAPIRoundTripsPointerKeysAndOmitsReservedAndInvalidAttributesOnlyOnHTTPReads(t *testing.T) {
	type article struct {
		ID    *string
		Type  string
		Note  string `db:"_note"`
		Title string
	}
	articles := filament.NewResource[article]().API(true).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("id").Sortable(true), filament.NewAttribute("type"),
			filament.NewAttribute("_note"), filament.NewAttribute("title"),
		}).List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewTextFilter("type")}))
	client := newClient(t, filament.NewPanel("staff").Resources(articles)).ActingAs(&panelUser{ID: 1})
	ctx := client.Context()
	if err := schema.Create(ctx, "articles", func(columns *schema.Blueprint) {
		columns.Temporary()
		columns.String("id").Primary()
		columns.String("type")
		columns.String("_note")
		columns.String("title")
	}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &article{ID: new("007"), Type: "news", Note: "Draft", Title: "Elm"}); err != nil {
		t.Fatal(err)
	}
	object := map[string]any{"type": "articles", "id": "007", "attributes": map[string]string{"title": "Elm"}}
	list := client.Get("/api/staff/articles?filter[type]=news&sort=-id&fields[articles]=id,type,title").AssertOK().AssertJSONPath("data.0", object)
	page := list.JSON[struct {
		Data []struct {
			ID string `json:"id"`
		} `json:"data"`
	}]()
	client.Get("/api/staff/articles/" + page.Data[0].ID).AssertOK().AssertExactJSON(map[string]any{"data": object})

	record, err := articles.Find(ctx, "007")
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, record.Attributes, map[string]string{"id": "007", "type": "news", "_note": "Draft", "title": "Elm"})
}

type apiProjectID int64

func (id apiProjectID) MarshalText() ([]byte, error) {
	return []byte(fmt.Sprintf("project-%d", id)), nil
}

func (id *apiProjectID) UnmarshalText(text []byte) error {
	_, err := fmt.Sscanf(string(text), "project-%d", id)

	return err
}

func TestResourceAPIRoundTripsKeysWithACustomTextEncoding(t *testing.T) {
	row := project{ID: 42, Name: "Elm"}
	next := project{ID: 43, Name: "Oak"}
	type project struct {
		ID   apiProjectID
		Name string
	}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		List(filament.NewRecordList().Paginated(1).PaginationMode(filament.PaginationModeCursor)).API(true)
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &row); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &next); err != nil {
		t.Fatal(err)
	}
	first := client.Get("/api/staff/projects").AssertOK().AssertJSONPath("data.0.id", "project-42")
	cursor := first.JSON[map[string]any]()["meta"].(map[string]any)["nextCursor"].(string)
	client.Get("/api/staff/projects?page[cursor]="+url.QueryEscape(cursor)).AssertOK().AssertJSONPath("data.0.id", "project-43")
	client.Get("/api/staff/projects/project-42").AssertOK().AssertJSONPath("data.id", "project-42").AssertJSONPath("data.attributes.name", "Elm")
}

func TestResourceAPIRejectsMalformedAndDuplicateParametersBeforeLoadingListSettings(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{}).API(true).
		List(filament.NewRecordList().Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
			return nil, errors.New("unexpected list read")
		}))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&panelUser{ID: 1})
	for _, test := range []struct{ query, field string }{
		{"sort=", "sort"},
		{"filter[status]=open&filter%5Bstatus%5D=closed", "filter[status]"},
		{"filter[status]=%ff", "query"},
		{"fields[projects]=name,%20status", "fields[projects]"},
		{"fields[projects]=owner.name", "fields[projects]"},
		{"tenant=9", "tenant"},
	} {
		client.Get("/api/staff/projects?" + test.query).AssertStatus(http.StatusBadRequest).AssertExactJSON(invalidSelectionDocument(test.field))
	}
}

func TestResourceAPIReturnsNativeDenialsAndPropagatesPolicyAndListFailures(t *testing.T) {
	failure := errors.New("policy unavailable")
	denial := fmt.Errorf("restricted: %w", auth.DenyWithStatus(http.StatusLocked))
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{}).API(true).
		AuthorizeResourceUsing(func(context.Context) error { return denial })
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	client.Get("/api/staff/openapi.json").AssertOK().AssertJSONPath("paths", map[string]any{})
	client.Get("/api/staff/projects").AssertStatus(http.StatusLocked).AssertError(denial).
		AssertExactJSON(map[string]any{"errors": []map[string]string{{"status": "423", "title": "Locked"}}})
	denial = fmt.Errorf("restricted: %w", auth.Deny("Managers only."))
	client.Get("/api/staff/projects").AssertForbidden().AssertError(denial).
		AssertExactJSON(map[string]any{"errors": []map[string]string{{"status": "403", "title": "Forbidden", "detail": "Managers only."}}})
	client.Get("/api/staff/projects/1").AssertNotFound()
	projects.AuthorizeResourceUsing(func(context.Context) error { return failure })
	client.Get("/api/staff/openapi.json").AssertInternalServerError().AssertError(failure)
	response := client.Get("/api/staff/projects/1").AssertInternalServerError().AssertError(failure).
		AssertExactJSON(map[string]any{"errors": []map[string]string{{"status": "500", "title": "Internal Server Error"}}})
	assertAPIHeaders(t, response)
	projects.AuthorizeResourceUsing(func(context.Context) error { return nil }).
		List(filament.NewRecordList().Filters(func(context.Context, []filament.ListFilter) ([]filament.ListFilter, error) {
			return nil, failure
		}))
	client.Get("/api/staff/projects?filter[status]=open").AssertInternalServerError().AssertError(failure)
	client.Get("/api/staff/openapi.json").AssertInternalServerError().AssertError(failure)
}

func TestResourceAPIRejectsInvalidRouteSegmentsAndAmbiguousOrMissingListsAtStartup(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{}).API(true).Lists(map[string]*filament.RecordList{
		"active": filament.NewRecordList(), "a/b": filament.NewRecordList(),
	})
	for _, panel := range []*filament.Panel{
		filament.NewPanel("sta.ff").Resources(projects),
		filament.NewPanel("staff").Resources(filament.NewResource[project]().Slug("{slug}").API(true)),
		filament.NewPanel("staff").Resources(filament.NewResource[project]().Slug("_projects").API(true)),
		filament.NewPanel("staff").Resources(filament.NewResource[project]().Slug("projects-").API(true)),
		filament.NewPanel("staff").Resources(projects.API(filament.NewAPI().Lists("a/b"))),
		filament.NewPanel("staff").Resources(projects.API(filament.NewAPI().Lists("active", "active"))),
		filament.NewPanel("staff").Resources(projects.API(filament.NewAPI().Lists("missing"))),
	} {
		if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "API") {
			t.Fatalf("got %v, want an API configuration error", err)
		}
	}
}

// toolRunner calls agent tools through the Laravel AI SDK, as a model would.
type toolRunner struct {
	call   aitest.Reply
	result ai.ToolResult
}

func newToolRunner(client *laraveltest.Client) *toolRunner {
	runner := &toolRunner{}
	aitest.New(client).PreventStrayPrompts().RespondFunc(func(request aitest.RecordedRequest) (aitest.Reply, error) {
		messages := request.Request.Messages
		if results := messages[len(messages)-1].ToolResults(); len(results) > 0 {
			runner.result = results[0]

			return aitest.Text("Done."), nil
		}

		return runner.call, nil
	})

	return runner
}

// run returns the named tool's output, and whether the SDK rejected the
// arguments or the tool failed.
func (r *toolRunner) run(ctx context.Context, t *testing.T, tools []ai.Tool, name string, arguments any) (map[string]any, bool) {
	t.Helper()
	index := slices.IndexFunc(tools, func(tool ai.Tool) bool { return tool.Spec().Name == name })
	if index < 0 {
		t.Fatalf("got tools %q, want %s", toolSpecNames(tools), name)
	}
	r.call, r.result = aitest.Call(name, arguments), ai.ToolResult{}
	if _, err := ai.Agent("resource-tools").MaxSteps(2).Tools(tools[index]).Prompt("Use the tool.").Run(ctx); err != nil {
		t.Fatal(err)
	}
	var output map[string]any
	if err := json.Unmarshal(r.result.Output, &output); err != nil {
		t.Fatal(err)
	}

	return output, r.result.IsError
}

// toolErrorStatus returns the status of a document's first error, or "".
func toolErrorStatus(document map[string]any) string {
	problems, _ := document["errors"].([]any)
	if len(problems) == 0 {
		return ""
	}
	problem, _ := problems[0].(map[string]any)

	return fmt.Sprint(problem["status"])
}

func toolSpecNames(tools []ai.Tool) []string {
	names := make([]string, len(tools))
	for index, tool := range tools {
		names[index] = tool.Spec().Name
	}

	return names
}

// orderedResourceTools reads a fixture's map of resource slugs to operations in order.
func orderedResourceTools(t *testing.T, raw json.RawMessage) *agents.ResourceTools {
	t.Helper()
	decoder := json.NewDecoder(bytes.NewReader(raw))
	tools := agents.NewResourceTools()
	if _, err := decoder.Token(); err != nil {
		t.Fatal(err)
	}
	for decoder.More() {
		slug, err := decoder.Token()
		if err != nil {
			t.Fatal(err)
		}
		var operations []string
		if err := decoder.Decode(&operations); err != nil {
			t.Fatal(err)
		}
		tools.Resource(slug.(string), operations...)
	}

	return tools
}

func TestResourceToolsReadExactlyWhatTheSameCallerReadsThroughTheAPI(t *testing.T) {
	var cases struct {
		Offered []struct {
			Panel, Caller string
			Resources     json.RawMessage
			Tools         []string
		}
		Arguments []struct {
			Panel, Tool  string
			Properties   []string
			Filter, Page []string
		}
		Calls []struct {
			Panel, Caller, Tool, Path string
			Arguments                 map[string]any
		}
	}
	var fixture struct{ Projects []db.Values }
	for path, target := range map[string]any{"agent-tools.json": &cases, "reads.json": &fixture} {
		data, err := os.ReadFile("../../conformance/" + path)
		if err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(data, target); err != nil {
			t.Fatal(err)
		}
	}
	client := projectAPIClient(t)
	ctx := client("guest").Context()
	if err := db.Table("projects").Insert(ctx, fixture.Projects...); err != nil {
		t.Fatal(err)
	}
	runner := newToolRunner(client("guest"))
	caller := func(name string) context.Context {
		return auth.WithUser(ctx, &apiCaller{ID: 1, projectAccess: projectAccess{Tenant: 7, Manager: name == "manager", Blocked: name == "blocked"}})
	}
	tools := func(panel, name string, resources *agents.ResourceTools) []ai.Tool {
		t.Helper()
		tools, err := resources.Tools(caller(name), panel)
		if err != nil {
			t.Fatal(err)
		}

		return tools
	}
	resources := agents.NewResourceTools().Resource("projects", "read", "list").Resource("catalog", "read", "list")

	for _, test := range cases.Offered {
		if got := toolSpecNames(tools(test.Panel, test.Caller, orderedResourceTools(t, test.Resources))); !slices.Equal(got, test.Tools) {
			t.Errorf("%s: got tools %q, want %q", test.Caller, got, test.Tools)
		}
	}

	// Go maps don't keep the order of JSON Schema properties.
	keys := func(schema any) []string {
		properties, _ := schema.(map[string]any)["properties"].(map[string]any)

		return slices.Sorted(maps.Keys(properties))
	}
	for _, test := range cases.Arguments {
		offered := tools(test.Panel, "manager", resources)
		schema := offered[slices.IndexFunc(offered, func(tool ai.Tool) bool { return tool.Spec().Name == test.Tool })].Spec().Schema.Raw
		if got := keys(schema); !slices.Equal(got, slices.Sorted(slices.Values(test.Properties))) {
			t.Errorf("%s: got arguments %q, want %q", test.Tool, got, test.Properties)
		}
		for group, want := range map[string][]string{"filter": test.Filter, "page": test.Page} {
			if want != nil {
				if got := keys(schema["properties"].(map[string]any)[group]); !slices.Equal(got, slices.Sorted(slices.Values(want))) {
					t.Errorf("%s: got %s arguments %q, want %q", test.Tool, group, got, want)
				}
			}
		}
	}

	for _, test := range cases.Calls {
		name := cmp.Or(test.Caller, "manager")
		output, rejected := runner.run(caller(name), t, tools(test.Panel, name, resources), test.Tool, test.Arguments)
		response := client(name).WithHeader("Accept", apiMediaType).Get(test.Path)
		if rejected {
			// The SDK checks arguments against the schema, which describes the values the API accepts.
			t.Logf("%s: the SDK rejected %v before the tool ran", test.Path, test.Arguments)
			if response.Status != http.StatusBadRequest || !strings.Contains(fmt.Sprint(output["error"]), "$.") {
				t.Errorf("%s: the SDK rejected %v with %v, want the API to reject it too, got %d", test.Path, test.Arguments, output, response.Status)
			}

			continue
		}
		if diff := gocmp.Diff(response.JSON[map[string]any](), output); diff != "" {
			t.Errorf("%s (-api +tool):\n%s", test.Path, diff)
		}
	}
}
