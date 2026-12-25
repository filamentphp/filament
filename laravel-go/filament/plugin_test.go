package filament_test

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

type reportsPlugin struct {
	currency string
}

var _ filament.Plugin = (*reportsPlugin)(nil)

func newReportsPlugin() *reportsPlugin {
	return &reportsPlugin{currency: "USD"}
}

func (p *reportsPlugin) Currency(currency string) *reportsPlugin {
	p.currency = currency

	return p
}

func (p *reportsPlugin) Register(panel *filament.Panel) {
	panel.Pages(filament.NewPage("revenue").Content(filament.NewSchema(
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			plugin, ok := filament.CurrentPlugin[*reportsPlugin](ctx)
			if !ok {
				return "", errors.New("the panel has no reports plugin")
			}

			return "Revenue in " + plugin.currency, nil
		}),
	)))
	panel.Middleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
		plugin, ok := filament.CurrentPlugin[*reportsPlugin](r)
		if !ok {
			return web.Abort(http.StatusInternalServerError)
		}

		return next(r).WithHeader("X-Currency", plugin.currency)
	}))
}

func navigationURLs(t *testing.T, items []map[string]any) []string {
	t.Helper()

	urls := make([]string, 0, len(items))
	for _, item := range items {
		urls = append(urls, fmt.Sprint(item["url"]))
	}

	return urls
}

func TestAPluginKeepsThePanelsOwnPagesWhetherTheyAreRegisteredBeforeOrAfterIt(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("admin").
			Resources(filament.NewResource[project]().
				Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
				Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})).
			Pages(filament.NewPage("settings")).
			Plugin(newReportsPlugin()),
		filament.NewPanel("staff").Plugin(newReportsPlugin()).Pages(filament.NewPage("settings")),
		filament.NewPanel("guest").Plugin(newReportsPlugin()),
	)

	for path, want := range map[string][]string{
		"/admin/settings":  {"/admin/settings", "/admin/revenue", "/admin/projects"},
		"/staff/settings":  {"/staff/settings", "/staff/revenue"},
		"/guest/dashboard": {"/guest/dashboard", "/guest/revenue"},
	} {
		items := client.Get(path).AssertOK().Prop[[]map[string]any]("panel.navigation.0.items")
		if diff := gocmp.Diff(want, navigationURLs(t, items)); diff != "" {
			t.Errorf("%s: navigation URLs (-want +got):\n%s", path, diff)
		}
	}
}

func TestEachPanelReadsItsOwnPluginSettingsOnItsRequests(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("admin").Plugin(newReportsPlugin().Currency("GBP")),
		filament.NewPanel("staff").Plugin(newReportsPlugin()),
		filament.NewPanel("guest").Pages(filament.NewPage("dashboard").Content(filament.NewSchema(
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				_, ok := filament.CurrentPlugin[*reportsPlugin](ctx)

				return fmt.Sprint("Has reports: ", ok), nil
			}),
		))),
	)

	client.Get("/admin/revenue").AssertOK().AssertProp("page.schema.0.props.content", "Revenue in GBP")
	client.Get("/staff/revenue").AssertOK().AssertProp("page.schema.0.props.content", "Revenue in USD")
	client.Get("/guest/revenue").AssertNotFound()
	client.Get("/guest/dashboard").AssertOK().AssertProp("page.schema.0.props.content", "Has reports: false")

	if _, ok := filament.CurrentPlugin[*reportsPlugin](context.Background()); ok {
		t.Error("got a plugin outside a panel request")
	}
}

func TestPluginMiddlewareRunsOnlyOnItsPanel(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("admin").Plugin(newReportsPlugin().Currency("GBP")),
		filament.NewPanel("guest"),
	)

	client.Get("/admin/revenue").AssertOK().AssertHeader("X-Currency", "GBP")
	client.Get("/guest/dashboard").AssertOK().AssertHeaderMissing("X-Currency")
}

func TestAPluginReadsItsSettingsOnATenantPanel(t *testing.T) {
	client := newClient(t,
		filament.NewPanel("workspace").CanAccessPanel[tenantMember](true).Tenant[organization]().Plugin(newReportsPlugin().Currency("EUR")),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	seedTenants(t, client)

	client.Get("/workspace/1/revenue").AssertOK().
		AssertHeader("X-Currency", "EUR").
		AssertProp("page.schema.0.props.content", "Revenue in EUR")
}

func TestPluginMiddlewareReadsThePluginOnItsPanelsResourceAPI(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).API(true)
	client := newClient(t,
		filament.NewPanel("staff").Plugin(newReportsPlugin().Currency("GBP")).Resources(projects),
		filament.NewPanel("office").Resources(projects),
	).ActingAs(&panelUser{ID: 1}).WithHeader("Accept", apiMediaType)

	client.Get("/api/staff/projects").AssertOK().AssertHeader("X-Currency", "GBP")
	client.Get("/api/office/projects").AssertOK().AssertHeaderMissing("X-Currency")
}

func TestAPanelRejectsASecondPluginOfTheSameType(t *testing.T) {
	defer func() {
		want := `filament: panel "admin" already has the plugin *filament_test.reportsPlugin`
		if got := recover(); got != want {
			t.Errorf("got panic %v, want %q", got, want)
		}
	}()

	filament.NewPanel("admin").Plugin(newReportsPlugin()).Plugin(newReportsPlugin().Currency("GBP"))
}
