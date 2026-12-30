package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
)

func TestPageHeadersKeepActionsSeparateFromContentAndReplaceTheDefaultHeader(t *testing.T) {
	export := func(result string) *actions.Action {
		return actions.NewAction("export").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) {
			return result, nil
		}))
	}
	tools := actions.NewActionGroup("tools").Actions(filament.NewSchema(export("Header")))
	hiddenTrail := func(*filament.Context) ([]filament.Breadcrumb, error) {
		t.Error("resolved breadcrumbs without a default header")

		return nil, nil
	}
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("reports").Header([]string{"Old"}).Header(filament.NewSchema()).
			Heading("Old").Heading(filament.NewSchema(export("Heading"))).Subheading(filament.Center(filament.NewSchema(export("Subheading")))).
			HeaderActions(export("Old")).HeaderActions(export("Reports"), tools).Content(filament.NewSchema(export("Content")).Dense(true)).
			Footer(filament.NewSchema(export("Footer"))),
		filament.NewPage("custom").Breadcrumbs(hiddenTrail).Heading(filament.NewSchema(export("Hidden"))).
			HeaderActions(tools).Header(filament.NewSchema(export("Custom")).Columns(2)).Footer(filament.NewSchema(export("Footer"))),
		filament.NewSimplePage("simple").Breadcrumbs(hiddenTrail).Header(filament.NewSchema(export("Hidden"))).
			HeaderActions(tools).Footer(filament.NewSchema(export("Footer"))),
	))
	client.Get("/admin/reports").AssertOK().AssertPropMissing("page.header").AssertPropCount("page.schema", 1).
		AssertProp("page.heading", "Reports").AssertPropMissing("page.subheading").AssertPropMissing("page.breadcrumbs").
		AssertProp("page.headingSchema.0.key", "heading.export").AssertProp("page.subheadingSchema.0.key", "subheading.export").
		AssertProp("page.subheadingLayout.alignment", "center").AssertProp("page.schemaLayout.gap", "compact").
		AssertProp("page.schema.0.key", "export").AssertProp("page.headerActions.1.schema.0.key", "headerActions.tools.export")
	page := filamenttest.Page(t, client, "/admin/reports")
	for key, result := range map[string]string{
		"heading.export": "Heading", "subheading.export": "Subheading", "headerActions.tools.export": "Header",
		"headerActions.export": "Reports", "export": "Content", "footer.export": "Footer",
	} {
		page.CallAction(key).Response.AssertOK().AssertJSONPath("result", result)
	}
	client.Get("/admin/custom").AssertOK().AssertPropMissing("page.headerActions").AssertPropCount("page.schema", 0).
		AssertPropMissing("page.headingSchema").AssertPropMissing("page.breadcrumbs").AssertProp("page.footer.0.key", "footer.export").
		AssertProp("page.header.0.key", "header.export").AssertProp("page.headerLayout.columns.lg", 2)
	client.PostJSON("/admin/custom", call("header.export", "action", nil, nil)).AssertOK().AssertJSONPath("result", "Custom")
	client.PostJSON("/admin/custom", call("heading.export", "action", nil, nil)).AssertNotFound()
	client.PostJSON("/admin/custom", call("headerActions.tools.export", "action", nil, nil)).AssertNotFound()
	client.Get("/admin/simple").AssertOK().AssertPropMissing("page.header").AssertPropMissing("page.headerActions").AssertPropMissing("page.breadcrumbs")
	client.PostJSON("/admin/simple", call("header.export", "action", nil, nil)).AssertNotFound()
	client.PostJSON("/admin/simple", call("footer.export", "action", nil, nil)).AssertOK().AssertJSONPath("result", "Footer")
}

func TestPageBreadcrumbsResolveOnlyTheLastTrailForEachRequest(t *testing.T) {
	trail := func(ctx *filament.Context) ([]filament.Breadcrumb, error) {
		parent := filament.NewBreadcrumb(filament.HTMLString("<strong>Reports</strong>"))
		parent.URL = "/admin/reports"

		return []filament.Breadcrumb{parent, {Label: ctx.Request().URL.Query().Get("year")}}, nil
	}
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("reports").Breadcrumb("Summary"),
		filament.NewPage("year").Breadcrumbs([]filament.Breadcrumb{{Label: "Old"}}).Breadcrumbs(trail),
		filament.NewPage("hidden").Breadcrumbs(trail).WithoutBreadcrumbs(),
	))
	client.Get("/admin/reports").AssertOK().AssertPropCount("page.breadcrumbs", 1).AssertProp("page.breadcrumbs.0.label", "Summary")
	client.Get("/admin/hidden").AssertOK().AssertPropMissing("page.breadcrumbs")
	for _, year := range []string{"2025", "2026"} {
		client.Get("/admin/year?year="+year).AssertOK().AssertProp("page.breadcrumbs.0.label.plain", "Reports").
			AssertProp("page.breadcrumbs.0.url", "/admin/reports").AssertProp("page.breadcrumbs.1.label", year)
	}
}

func TestResourceBreadcrumbsOnlyLinkToAnAccessibleIndexAndDoNotInferRecordTitles(t *testing.T) {
	allowed := false
	projects := filament.NewResource[project]().PluralModelLabel("work items").NavigationLabel("Work").Pages(map[string]*filament.Page{
		"index":   filament.NewResourcePage("/").RegisterNavigation(false).AuthorizeAccess(func(*filament.Context) error { return auth.Allow(allowed) }),
		"history": filament.NewResourcePage("/{record}/history").Title("Changes"),
		"hidden":  filament.NewResourcePage("/hidden").Breadcrumbs([]filament.Breadcrumb{}),
	})
	archive := filament.NewResource[project]().Slug("archive").Breadcrumb("Past projects").Pages(map[string]*filament.Page{
		"history": filament.NewResourcePage("/{record}/history").Breadcrumb("Activity"),
	})
	drafts := filament.NewResource[project]().Slug("drafts").Pages(map[string]*filament.Page{
		"index":   filament.NewCreateRecord("/").Content([]string{"Create"}).RegisterNavigation(false),
		"summary": filament.NewResourcePage("/summary"),
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects, archive, drafts))
	client.Get("/admin/drafts/summary").AssertOK().AssertPropMissing("page.breadcrumbs.0.url")
	const path = "/admin/projects/42/history"
	client.Get(path).AssertOK().AssertPropCount("page.breadcrumbs", 2).AssertProp("page.breadcrumbs.0.label", "Work Items").
		AssertPropMissing("page.breadcrumbs.0.url").AssertProp("page.breadcrumbs.1.label", "Changes")
	allowed = true
	client.Get(path).AssertOK().AssertProp("page.breadcrumbs.0.url", "/admin/projects")
	client.Get("/admin/projects/hidden").AssertOK().AssertPropMissing("page.breadcrumbs")
	client.Get("/admin/archive/42/history").AssertOK().AssertProp("page.breadcrumbs.0.label", "Past projects").
		AssertPropMissing("page.breadcrumbs.0.url").AssertProp("page.breadcrumbs.1.label", "Activity")
}

func TestPageHeaderAndFormFooterSubmitOnlyTheNamedForm(t *testing.T) {
	var submissions []string
	form := func(key string) *forms.Form {
		return forms.NewForm(key).Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
			SubmitUsing(func(_ *filament.Context, data map[string]string) error {
				submissions = append(submissions, key+":"+data["name"])

				return nil
			})
	}
	save := actions.NewAction("save").SubmitForm("address")
	checkout := filament.NewPage("checkout").HeaderActions(filament.End(filament.NewSchema(save))).
		Content(filament.NewSchema(form("payment"), form("address").SubmitAction(false).Footer(filament.NewSchema(save))))
	client := newClient(t, filament.NewPanel("admin").Pages(checkout))
	page := filamenttest.Page(t, client, "/admin/checkout").AssertOK()
	page.Form("payment").FillForm(map[string]any{"name": "Pending"}).
		CallAction("headerActions.save", map[string]any{"name": "Oak"}).AssertSchemaComponentStateSet("name", "Pending").
		CallAction("address.footer.save", map[string]any{"name": "Ash"}).AssertSchemaComponentStateSet("name", "Pending")
	assertJSONEqual(t, submissions, []string{"address:Oak", "address:Ash"})
}

func TestPageHeaderFormsSubmitDirectlyOnTheCurrentResourcePage(t *testing.T) {
	var submitted map[string]any
	form := recordingForm(&submitted).SubmitDirectly(true).Schema(filament.NewSchema(forms.NewTextInput("year")))
	resource := filament.NewResource[project]().Pages(map[string]*filament.Page{
		"history": filament.NewResourcePage("/{record}/history").Header(filament.NewSchema(form)),
	})
	client := newClient(t, filament.NewPanel("admin").Resources(resource))
	const path = "/admin/projects/11/history?tab=work"
	client.WithHeader("X-Filament-Form", "header.form").PostJSON(path, map[string]any{"year": "2026"}).AssertRedirect(path)
	assertJSONEqual(t, submitted, map[string]any{"year": "2026"})
}

func TestPageAreasRequireAKeyedComponentForLazyLoading(t *testing.T) {
	page := filament.NewPage("reports").Footer(filament.NewSchema(schemas.NewText("Totals")).LazyLoaded(true))
	err := startupError(filament.NewPanel("admin").Pages(page))
	if err == nil || !strings.Contains(err.Error(), "keyed component") {
		t.Fatalf("got %v, want a keyed component error", err)
	}
}

func TestPageHeaderKeysAreValidatedWithTheContent(t *testing.T) {
	page := filament.NewPage("reports").Header(filament.NewSchema(schemas.NewText("Title").Key("title"))).
		Content(filament.NewSchema(schemas.NewText("Body").Key("header.title")))
	err := startupError(filament.NewPanel("admin").Pages(page))
	if err == nil || !strings.Contains(err.Error(), `more than one component has the key "header.title"`) {
		t.Fatalf("got %v, want duplicate header key error", err)
	}
}
