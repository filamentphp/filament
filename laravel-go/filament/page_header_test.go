package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestPageHeadersKeepActionsSeparateFromContentAndReplaceTheDefaultHeader(t *testing.T) {
	export := func(result string) *actions.Action {
		return actions.NewAction("export").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) {
			return result, nil
		}))
	}
	tools := actions.NewActionGroup("tools").Actions(filament.NewSchema(export("Header")))
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("reports").HeaderActions(export("Old")).HeaderActions(tools).Content(filament.NewSchema(export("Content"))),
		filament.NewPage("custom").HeaderActions(tools).Header(filament.NewSchema(export("Custom")).Columns(2)),
		filament.NewSimplePage("simple").Header(filament.NewSchema(export("Hidden"))),
	))
	client.Get("/admin/reports").AssertOK().AssertPropMissing("page.header").AssertPropCount("page.schema", 1).
		AssertProp("page.schema.0.key", "export").AssertProp("page.headerActions.0.schema.0.key", "headerActions.tools.export")
	for key, result := range map[string]string{"headerActions.tools.export": "Header", "export": "Content"} {
		client.PostJSON("/admin/reports", call(key, "action", nil, nil)).AssertOK().AssertJSONPath("result", result)
	}
	client.Get("/admin/custom").AssertOK().AssertPropMissing("page.headerActions").AssertPropCount("page.schema", 0).
		AssertProp("page.header.0.key", "header.export").AssertProp("page.headerLayout.columns.lg", 2)
	client.PostJSON("/admin/custom", call("header.export", "action", nil, nil)).AssertOK().AssertJSONPath("result", "Custom")
	client.PostJSON("/admin/custom", call("headerActions.tools.export", "action", nil, nil)).AssertNotFound()
	client.Get("/admin/simple").AssertOK().AssertPropMissing("page.header")
	client.PostJSON("/admin/simple", call("header.export", "action", nil, nil)).AssertNotFound()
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

func TestPageHeaderKeysAreValidatedWithTheContent(t *testing.T) {
	page := filament.NewPage("reports").Header(filament.NewSchema(schemas.NewText("Title").Key("title"))).
		Content(filament.NewSchema(schemas.NewText("Body").Key("header.title")))
	err := startupError(filament.NewPanel("admin").Pages(page))
	if err == nil || !strings.Contains(err.Error(), `more than one component has the key "header.title"`) {
		t.Fatalf("got %v, want duplicate header key error", err)
	}
}
