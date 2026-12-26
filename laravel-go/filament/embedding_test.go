package filament_test

import (
	"context"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/routing"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
)

func TestEmbeddingTheDefaultTableWithoutAPageRechecksAuthenticationResourceAndTableAccess(t *testing.T) {
	allowed, embeddable := true, true
	table := tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true), tables.NewTextColumn("status")).
		Filters([]filament.ListFilter{filters.NewTextFilter("status")}).Paginated(2, 5).
		Embeddable(false).Embeddable(func(*filament.Context) (bool, error) { return embeddable, nil })
	projects := filament.NewResource[project]().Table(table).
		Lists(map[string]*filament.RecordList{"active": filament.NewRecordList()}).
		AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) }).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("organization_id", 7)
		})
	client := newClient(t, filament.NewPanel("embed").Pages().Resources(
		projects,
		filament.NewResource[project]().Slug("private").Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Embeddable(false)),
		filament.NewResource[project]().Slug("unconfigured"),
		filament.NewResource[project]().Slug("lookup").WithoutList().Table(table),
	))
	for index, record := range []project{
		{OrganizationID: 7, Name: "Ada", Status: "open"},
		{OrganizationID: 7, Name: "Ben", Status: "open"},
		{OrganizationID: 7, Name: "Cara", Status: "closed"},
		{OrganizationID: 9, Name: "Dee", Status: "open"},
	} {
		record.ID = int64(index + 1)
		if err := model.Create(client.Context(), &record); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/embed/_schemas/resources/projects"
	read := call("projects", "getRecords", map[string]any{"sort": "name", "direction": "desc", "filters": map[string]string{"status": "open"}}, nil)
	client.GetJSON(path).AssertUnauthorized()
	client.PostJSON(path, read).AssertUnauthorized()
	user := client.ActingAs(&projectAccess{Tenant: 7})
	user.GetJSON(path).AssertOK().AssertHeader("Cache-Control", "private, no-store").
		AssertJSONPath("methodsUrl", path).AssertJSONCount("schema", 1).AssertJSONPath("schema.0.type", "table").AssertJSONMissingPath("panel")
	user.PostJSON(path, read).AssertOK().AssertJSONPath("result.records.0.key", "2").AssertJSONPath("result.total", 2)
	user.GetJSON(path + "?list=active").AssertUnprocessable()
	user.PostJSON(path+"?list=active", read).AssertUnprocessable()
	user.GetJSON(path + "/active").AssertNotFound()
	for _, slug := range []string{"private", "unconfigured", "lookup"} {
		user.GetJSON("/embed/_schemas/resources/" + slug).AssertNotFound()
	}
	embeddable = false
	user.GetJSON(path).AssertNotFound()
	user.PostJSON(path, read).AssertNotFound()
	embeddable, allowed = true, false
	user.GetJSON(path).AssertForbidden()
	user.PostJSON(path, read).AssertForbidden()
}

func TestEmbeddedStandaloneSchemaUsesTheApplicationsRouteMiddleware(t *testing.T) {
	client := laraveltest.New(t, laravel.Options{
		Routes: laravel.Routes{Web: func(route *routing.Router, _ *config.Config) {
			filament.NewSchema(schemas.NewText("Directory")).Name("directory").
				Inputs(map[string][]validation.Rule{"team": {rule.In("north", "south")}}).
				Register(route.Middleware(auth.Session[panelUser]{}, auth.Authenticate{}))
		}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	const path = "/_schemas/directory"
	client.GetJSON(path).AssertUnauthorized()
	client.PostJSON(path, call("summary", "team", nil, nil)).AssertUnauthorized()
	user := client.ActingAs(&panelUser{Membership: "staff"})
	user.GetJSON(path).AssertOK()
	user.GetJSON(path + "?team=east").AssertUnprocessable()
}

func TestEmbeddedPanelSchemasValidateInputsBeforeLoadingAndRejectActionsAndWrites(t *testing.T) {
	reads := 0
	schema := filament.NewSchema(
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			reads++

			return ctx.Request().URL.Query().Get("team"), nil
		}).Key("report").LazyLoaded(true),
		actions.NewAction("run").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { panic("unexpected action") })),
		forms.NewForm("filters").SubmitAction(false).Schema([]filament.Component{
			newConformanceNode("preview", "preview", map[string]filament.Method{
				"save": filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) { panic("unexpected write") }),
			}),
		}),
	).Name("directory").Columns(2).Inputs(map[string][]validation.Rule{"team": {rule.Required, rule.In("north", "south")}})
	client := newClient(t, filament.NewPanel("admin").Middleware(auth.Session[panelUser]{}).CanAccessPanel[panelUser](true).Pages().EmbeddableSchemas(schema))
	const path = "/admin/_schemas/directory"
	const url = path + "?team=north"
	load := call("report", "filament:load", nil, nil)
	client.GetJSON(url).AssertUnauthorized()
	user := client.ActingAs(&panelUser{Membership: "staff"})
	user.GetJSON(url).AssertOK().AssertJSONPath("schemaLayout.columns.lg", 2).AssertJSONPath("schema.0.lazyLoaded.target", "component")
	for _, query := range []string{"", "?team=east", "?team=north&team=south", "?team=north&other=1"} {
		user.PostJSON(path+query, load).AssertUnprocessable()
	}
	user.PostJSON(url, load).AssertOK().AssertJSONPath("result.props.content", "north")
	if reads != 1 {
		t.Fatalf("got %d lazy reads, want 1", reads)
	}
	user.PostJSON(url, call("run", "action", nil, nil)).AssertForbidden()
	user.PostJSON(url, call("filters.preview", "save", nil, nil)).AssertForbidden()
	user.PostJSON(url, call("filters", "afterStateUpdated", nil, nil)).AssertForbidden()
	user.WithHeader("X-Filament-Upload", "start").PostJSON(url, load).AssertForbidden()
}

func TestEmbeddedSchemasReauthorizeTheParentForMethodsFormSearchesAndLazyLoads(t *testing.T) {
	team := "north"
	parent := filament.NewSubject[string]().ResolveUsing(func(ctx *filament.Context) (*string, error) {
		name := ctx.Request().URL.Query().Get("team")

		return &name, auth.Allow(name == team)
	})
	name := func(ctx *filament.Context) (string, error) {
		value, err := ctx.Subject[string]()
		if err != nil {
			return "", err
		}

		return *value, nil
	}
	directory := filament.NewSchema(
		newConformanceNode("summary", "summary", map[string]filament.Method{
			"name": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) { return name(ctx) }),
		}),
		schemas.NewText(name).Key("report").LazyLoaded(true),
		forms.NewForm("filters").SubmitAction(false).Schema([]filament.Component{
			forms.NewTextInput("country"),
			forms.NewSelect("owner").Searchable(true).Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}

				return []forms.SelectOption{forms.NewSelectOption("1", *search+" in "+ctx.String("country"))}, nil
			}).GetOptionLabelsUsing(resolveOptions),
		}),
	).Name("directory").Inputs(map[string][]validation.Rule{"team": {rule.Required}}).Subject(parent)
	client := newClient(t, filament.NewPanel("admin").Pages().EmbeddableSchemas(directory))
	const url = "/admin/_schemas/directory?team=north"
	draft := map[string]any{"team": "south", "country": "fr"}
	read := call("summary", "name", nil, draft)
	load := call("report", "filament:load", nil, nil)
	search := call("filters.owner", "search", map[string]any{"search": "Ada"}, draft)
	client.GetJSON(url).AssertOK().AssertJSONPath("schema.1.lazyLoaded.target", "component")
	client.PostJSON(url, read).AssertOK().AssertJSONPath("result", "north")
	client.PostJSON(url, load).AssertOK().AssertJSONPath("result.props.content", "north")
	client.PostJSON(url, search).AssertOK().AssertJSONPath("result.0.label", "Ada in fr")
	team = "south"
	client.PostJSON(url, read).AssertForbidden()
	client.PostJSON(url, load).AssertForbidden()
	client.PostJSON(url, search).AssertForbidden()
	client.GetJSON(url).AssertForbidden()
}

func TestEmbeddableSchemasRequireUniqueNamesAndValidComponents(t *testing.T) {
	for _, schemas := range [][]*filament.Schema{
		{filament.NewSchema()},
		{filament.NewSchema().Name("invalid/name")},
		{filament.NewSchema().Name("directory"), filament.NewSchema().Name("directory")},
		{filament.NewSchema(newGreeter("duplicate"), newGreeter("duplicate")).Name("directory")},
	} {
		if err := startupError(filament.NewPanel("admin").EmbeddableSchemas(schemas...)); err == nil {
			t.Error("invalid embeddable schema registered")
		}
	}
}
