package filament_test

import (
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestLazyLoadingDefersOnlyTheBodyAndRechecksVisibilityAndTheCondition(t *testing.T) {
	visible, lazy, reads := true, true, 0
	body := filament.NewSchema(schemas.NewText(func(*filament.Context) (string, error) {
		reads++

		return "Revenue", nil
	})).LazyLoaded(func(*filament.Context) (bool, error) { return lazy, nil }).
		LoadingPlaceholder(func(*filament.Context) (filament.HTMLString, error) { return "<div>Report</div>", nil })
	client := newPage(t,
		schemas.NewSection("Dashboard").Visible(func(*filament.Context) (bool, error) { return visible, nil }).Schema([]filament.Component{
			schemas.NewSection("Report").Key("report").Slot("footer", "Updated daily").Schema(body),
		}),
		schemas.NewText(func(*filament.Context) (string, error) { panic("unrelated read") }).Key("other").LazyLoaded(true).
			LazyLoadingPlaceholder(func(*filament.Context) (filament.HTMLString, error) { return "<span>Other</span>", nil }),
		schemas.NewText("Default").Key("default").LazyLoaded(true).
			LazyLoadingPlaceholder(filament.HTMLString("<span>Removed</span>")).WithoutLazyLoadingPlaceholder(),
		schemas.NewSection("Summary").Key("summary").Schema(filament.NewSchema(schemas.NewText("Total")).LazyLoaded(true).
			LoadingPlaceholder(filament.HTMLString("<span>Removed</span>")).WithoutLoadingPlaceholder()),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.lazyLoaded.placeholder", "<div>Report</div>").
		AssertProp("page.schema.1.lazyLoaded.placeholder", "<span>Other</span>").
		AssertPropMissing("page.schema.2.lazyLoaded.placeholder").
		AssertProp("page.schema.3.lazyLoaded.target", "schema").
		AssertPropMissing("page.schema.3.lazyLoaded.placeholder").
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.content", "Updated daily").
		AssertPropMissing("page.schema.0.schema.0.schema.1")
	if reads != 0 {
		t.Fatalf("got %d reads before loading, want 0", reads)
	}
	request := call("report", "filament:load", nil, nil)
	request["form"] = ""
	client.PostJSON(editPage, request).AssertOK().AssertJSONPath("result.schema.1.props.content", "Revenue").AssertJSONMissingPath("result.lazyLoaded")
	visible = false
	client.PostJSON(editPage, request).AssertNotFound()
	visible, lazy = true, false
	client.PostJSON(editPage, request).AssertNotFound()
	if reads != 1 {
		t.Fatalf("got %d reads after loading, want 1", reads)
	}
}

func TestLazyLoadingPlaceholderCallbacksCanRestoreTheDefaultIndicator(t *testing.T) {
	markup := new(filament.HTMLString("<span>Loading</span>"))
	placeholder := func(*filament.Context) (*filament.HTMLString, error) { return markup, nil }
	client := newPage(t,
		schemas.NewText("Total").Key("total").LazyLoaded(true).LazyLoadingPlaceholder(placeholder),
		schemas.NewSection("Report").Key("report").Schema(filament.NewSchema(schemas.NewText("Sales")).LazyLoaded(true).LoadingPlaceholder(placeholder)),
	)
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.lazyLoaded.placeholder", string(*markup)).
		AssertProp("page.schema.1.lazyLoaded.placeholder", string(*markup))
	markup = nil
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.lazyLoaded.target", "component").
		AssertPropMissing("page.schema.0.lazyLoaded.placeholder").
		AssertProp("page.schema.1.lazyLoaded.target", "schema").
		AssertPropMissing("page.schema.1.lazyLoaded.placeholder")
}

func TestLazyLoadingKeepsTheLiveFieldMountedOnAFullFormRender(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Profile").Key("profile").Schema(filament.NewSchema(
			forms.NewTextInput("name").Live(true),
			schemas.NewText(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil }),
		).LazyLoaded(true)),
		schemas.NewSection("Notes").Key("notes").Schema(filament.NewSchema(forms.NewTextInput("notes")).LazyLoaded(true)),
	}))
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.lazyLoaded.target", "schema")
	client.PostJSON(methodsURL, update("name", map[string]any{"name": "Asha", "notes": ""})).AssertOK().
		AssertJSONMissingPath("schema.0.lazyLoaded").
		AssertJSONPath("schema.0.schema.0.props.name", "name").
		AssertJSONPath("schema.0.schema.1.props.content", "Asha").
		AssertJSONPath("schema.1.lazyLoaded.target", "schema")
}

func TestLazyLoadingKeepsTheBodyDeferredWhenALiveHeaderFieldChanges(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Reports").Key("reports").AfterHeader([]filament.Component{forms.NewTextInput("filter").Live(true)}).
			Schema(filament.NewSchema(schemas.NewText(func(*filament.Context) (string, error) { panic("unrelated read") })).LazyLoaded(true)),
	}))
	request := update("afterHeader.filter", map[string]any{"afterHeader.filter": "Year"})
	request["old"] = map[string]any{"afterHeader.filter": "Month"}
	request["loadedSchemas"] = []string{"form.reports"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("schema.0.lazyLoaded", map[string]any{"target": "schema"})
}

func TestLazyLoadingValidatesLoadedSchemasOnPagesAndSurfaces(t *testing.T) {
	client := newPage(t,
		schemas.NewText("Report").Key("report").LazyLoaded(true),
		actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{schemas.NewText("Report").Key("report").LazyLoaded(true)})),
	)
	read := call("report", "filament:load", map[string]any{}, map[string]any{})
	surface := call("open", "readSurface", map[string]any{"surface": "modal", "key": "modal", "request": read}, nil)
	keys := make([]string, 500)
	for index := range keys {
		keys[index] = "report"
	}
	keys[499] = strings.Repeat("é", 512)
	for _, valid := range []any{nil, []string{}, keys} {
		read["loadedSchemas"] = valid
		client.PostJSON(editPage, read).AssertOK()
		client.PostJSON(editPage, surface).AssertOK()
	}
	for name, invalid := range map[string]any{
		"scalar": "report", "object": map[string]any{"0": "report"}, "number": []any{1}, "null": []any{nil},
		"too many": append(keys, "report"), "too long": []string{keys[499] + "a"},
	} {
		t.Run(name, func(t *testing.T) {
			read["loadedSchemas"] = invalid
			client.PostJSON(editPage, read).AssertUnprocessable()
			client.PostJSON(editPage, surface).AssertUnprocessable()
		})
	}
}

func TestLazyLoadingExcludesLocalItemTemplatesUntilReset(t *testing.T) {
	for _, lazy := range []bool{true, false} {
		section := schemas.NewSection("Report").Key("report").LazyLoaded(true).LazyLoaded(lazy)
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
			forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{section, forms.NewTextInput("name")}),
		}))
		response := client.Get(editPage).AssertOK()
		if lazy {
			response.AssertPropMissing("page.schema.0.props.localItems")
		} else {
			response.AssertProp("page.schema.0.props.localItems.fields.rows.mode", "create")
		}
	}
}

func TestLazyLoadingRevealsOnlyTheBranchesNeededForModalFill(t *testing.T) {
	modal := schemas.NewModal().Fill("details.editor", map[string]any{"name": "Asha"}).Schema([]filament.Component{
		schemas.NewSection("Details").Key("details").Schema(filament.NewSchema(
			forms.NewForm("editor").Schema([]filament.Component{
				schemas.NewSection("Profile").Key("profile").Schema(filament.NewSchema(forms.NewTextInput("name")).LazyLoaded(true)),
				schemas.NewSection("Preview").Key("preview").Schema(filament.NewSchema(forms.NewTextInput("name").Disabled(true)).LazyLoaded(true)),
			}),
		).LazyLoaded(true)),
		schemas.NewSection("History").Key("history").Schema(filament.NewSchema(schemas.NewText("Earlier edits")).LazyLoaded(true)),
	})
	client := newPage(t, actions.NewAction("open").Modal(modal))
	client.PostJSON(editPage, call("open", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.key", "details.editor").
		AssertJSONPath("result.schema.0.schema.0.schema.0.schema.0.props.name", "name").
		AssertJSONPath("result.schema.0.schema.0.schema.1.lazyLoaded.target", "schema").
		AssertJSONPath("result.schema.1.lazyLoaded.target", "schema")
}

func TestLazyLoadingReadsACustomComponentInAModalWithTheCurrentDraft(t *testing.T) {
	client := newPage(t, actions.NewAction("open").Modal(schemas.NewModal().Schema([]filament.Component{
		forms.NewForm("editor").Schema([]filament.Component{
			forms.NewTextInput("period"),
			newConformanceNode("report-card", "report", nil).
				LazyLoaded(func(ctx *filament.Context) (bool, error) { return ctx.String("period") == "year", nil }).
				Schema([]filament.Component{schemas.NewText("Annual report")}),
		}),
	})))
	read := call("editor.report", "filament:load", map[string]any{}, map[string]any{"period": "year"})
	read["form"] = "editor"
	request := call("open", "readSurface", map[string]any{"surface": "modal", "key": "modal", "request": read}, nil)
	client.PostJSON(editPage, request).AssertOK().AssertJSONPath("result.result.type", "report-card").AssertJSONPath("result.result.schema.0.props.content", "Annual report")
	read["state"] = map[string]any{"period": "month"}
	client.PostJSON(editPage, request).AssertNotFound()
}

func TestLazyLoadingRejectsUnsupportedTargetsBeforeEvaluatingCallbacks(t *testing.T) {
	condition := func(*filament.Context) (bool, error) { panic("evaluated before validation") }
	body := filament.NewSchema(schemas.NewText("Report")).LazyLoaded(condition)
	if err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(body))); err == nil || !strings.Contains(err.Error(), "keyed owner") {
		t.Errorf("page: got %v, want a keyed owner error", err)
	}
	for _, component := range []filament.Component{
		schemas.NewText("No key").LazyLoaded(condition),
		schemas.NewSection("No key").Schema(body),
		schemas.NewSection("Editable").Key("editor").LazyLoaded(condition).Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewForm("editor").Schema(body),
		infolists.NewRepeatableEntry("projects").Schema(body),
		forms.NewForm("direct").SubmitDirectly(true).Schema([]filament.Component{schemas.NewSection("Report").Key("report").Schema(body)}),
		forms.NewForm("direct").SubmitDirectly(true).Schema([]filament.Component{schemas.NewText("Report").Key("report").LazyLoaded(condition)}),
		infolists.NewRepeatableEntry("projects").Schema([]filament.Component{schemas.NewText("Report").Key("report").LazyLoaded(condition)}),
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{component})))
		if err == nil || !strings.Contains(err.Error(), "lazy") {
			t.Errorf("component %T: got %v, want an invalid lazy target error", component, err)
		}
	}
}
