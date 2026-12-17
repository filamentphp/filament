package filament_test

import (
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"os"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/tables"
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

func projectAPIClient(t *testing.T) func(caller string) *laraveltest.Client {
	t.Helper()

	type user struct {
		ID int64
		projectAccess
		Outsider bool
	}
	projects := filament.NewResource[project]().
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[user](ctx).Tenant)
		}).
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Allow(!auth.User[user](ctx).Blocked)
		}).
		AuthorizeRecordUsing(func(ctx context.Context, record *project) error {
			return auth.Allow(auth.User[user](ctx).Manager || record.Status != "closed")
		}).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name").Sortable(true),
			filament.NewAttribute("status"),
			filament.NewAttribute("budget").Sortable(true).Readable(func(ctx context.Context) (bool, error) {
				return auth.User[user](ctx).Manager, nil
			}),
		}).
		List(filament.NewRecordList().Filters([]filament.ListFilter{
			filters.NewFilter("cost").Attribute("budget"),
			filters.NewSelectFilter("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}}),
		})).
		Lists(map[string]*filament.RecordList{
			"active":  filament.NewRecordList().Where("active", true).DefaultSort("name").Paginated(2, 5),
			"summary": filament.NewRecordList(),
		})
	directory := filament.NewResource[project]().Slug("directory").
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", auth.User[user](ctx).Tenant)
		}).
		Table(tables.NewTable().Columns(
			tables.NewTextColumn("name"),
			tables.NewTextColumn("budget").Sortable(true),
		).DefaultSort("budget").Paginated(2)).
		API(filament.NewAPI().Only("name"))
	admit := func(caller *user) bool { return !caller.Outsider }
	staff := filament.NewPanel("staff").Path("/admin").CanAccessPanel[user](admit).OpenAPI(true).
		Resources(projects.API(func(api *filament.API) *filament.API {
			return api.Only("name", "status").Lists("active").
				AttributeSchema("status", map[string]any{"type": "string", "enum": []string{"open", "closed"}})
		}), directory)
	office := filament.NewPanel("office").CanAccessPanel[user](admit).OpenAPI(true).
		Resources(projects.API(func(api *filament.API) { api.WithoutOnly().Lists().WithoutAttributeSchema("status") }))
	client := newClient(t, staff, office).WithoutRedirects()

	return func(caller string) *laraveltest.Client {
		if caller == "guest" {
			return client
		}

		return client.ActingAs(&user{
			ID:            1,
			projectAccess: projectAccess{Tenant: 7, Manager: caller == "manager", Blocked: caller == "blocked"},
			Outsider:      caller == "outsider",
		})
	}
}

func TestResourceAPIReadsUseThePanelAndCallerForEachRequest(t *testing.T) {
	var cases []struct {
		Path        string
		Caller      string
		Status      int
		Field       string
		JSON        map[string]any
		Accept      string
		ContentType string
		Unmatched   bool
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

	for _, test := range cases {
		caller := cmp.Or(test.Caller, "manager")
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
		Resources(filament.NewResource[project]().API(true))
	newClient(t, panel).Get("/api/staff/projects").AssertUnauthorized()
}

func TestResourceAPINegotiatesBeforePanelMiddlewareAndPreservesItsErrorHeaders(t *testing.T) {
	panel := filament.NewPanel("staff").Resources(filament.NewResource[project]().API(true)).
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
	panel := filament.NewPanel("staff").Login[panelUser]().EmailVerification().
		RequiresEmailVerification(func(user *panelUser) bool { return user.Membership == "unverified" }).
		CanAccessPanel(func(user *panelUser) bool { return user.Membership != "outsider" }).
		Middleware(auth.Authenticate{}).APIMiddleware(guard).OpenAPI(true).
		Resources(filament.NewResource[project]().API(true))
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
		filament.NewResource[project]().Slug("lookup").WithoutList().API(true),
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
		}).List(filament.NewRecordList().Filters([]filament.ListFilter{filters.NewFilter("type")}))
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
	type project struct {
		ID   apiProjectID
		Name string
	}
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).API(true)
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &row); err != nil {
		t.Fatal(err)
	}
	client.Get("/api/staff/projects").AssertOK().AssertJSONPath("data.0.id", "project-42")
	client.Get("/api/staff/projects/project-42").AssertOK().AssertJSONPath("data.id", "project-42").AssertJSONPath("data.attributes.name", "Elm")
}

func TestResourceAPIRejectsMalformedAndDuplicateParametersBeforeLoadingListSettings(t *testing.T) {
	projects := filament.NewResource[project]().API(true).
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
	projects := filament.NewResource[project]().API(true).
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
	projects := filament.NewResource[project]().API(true).Lists(map[string]*filament.RecordList{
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
