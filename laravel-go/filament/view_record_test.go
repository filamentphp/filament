package filament_test

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

func TestViewRecordOpensAuthorizedRowsAndRechecksAccessForEveryRequest(t *testing.T) {
	data, err := os.ReadFile("../../conformance/view-page.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		Title, Breadcrumb, ArabicTitle, Saved string
		Denied                                int
		Project                               struct {
			ID                int64
			Name, Notes, Cost string
		}
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	item := example.Project
	allowed := true
	approve := actions.NewAction("approve").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ map[string]any) (bool, error) {
		record, err := ctx.Subject[persistedArticle]()
		if err != nil {
			return false, err
		}

		return true, model.Update(ctx, record, db.Values{"subtitle": example.Saved})
	})).SuccessRedirectURL(func(ctx *filament.Context) (string, error) { return ctx.Request().FullURL(), nil })
	summary := actions.NewAction("summary").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (*string, error) {
		record, err := ctx.Subject[persistedArticle]()
		if err != nil {
			return nil, err
		}

		return record.Subtitle, nil
	}))
	unexpected := func(*filament.Context) error {
		t.Fatal("ran a form hook for an infolist")
		return nil
	}
	view := filament.NewViewRecord("/{record}").AuthorizeAccess(func(*filament.Context) error { return auth.Allow(allowed) }).
		BeforeFill(unexpected).AfterFill(unexpected).MutateFormDataBeforeFill(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		return data, unexpected(ctx)
	}).HeaderActions(summary)
	projects := filament.NewResource[persistedArticle]().Slug("projects").RecordTitleAttribute("title").
		AuthorizeRecordUsing(func(_ context.Context, record *persistedArticle) error { return auth.Allow(record.ID == item.ID) }).
		Table(tables.NewTable().Columns(tables.NewTextColumn("title"))).
		Infolist(filament.NewSchema(
			infolists.NewTextEntry("subtitle"), infolists.NewTextEntryFromAttribute(articleAttribute("owner")),
			schemas.NewSection("Review").Key("review").Schema(filament.NewSchema(approve)),
		).Columns(2)).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/"), "view": view})
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Resources(projects))
	if err := model.Create(client.Context(), &persistedArticle{ID: item.ID, Title: item.Name, Subtitle: &item.Notes, Owner: item.Cost}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &persistedArticle{ID: 2, Title: "Orion"}); err != nil {
		t.Fatal(err)
	}
	const index, path = "/admin/projects", "/admin/projects/1"
	client.Get(path).AssertNotFound()
	member := client.ActingAs(&projectUser{ID: 7})
	member.Get(index).AssertOK().AssertProp("page.schema.0.props.records.0.hasRecordUrl", true).
		AssertPropMissing("page.schema.0.props.records.1.hasRecordUrl").AssertProp("page.schema.0.props.hasRecordUrl", false)
	open := call("projects", "openRecord", map[string]any{"key": "1"}, nil)
	member.PostJSON(index, open).AssertOK().AssertJSONPath("result", "http://example.com"+path)
	member.PostJSON(index, call("projects", "openRecord", map[string]any{"key": "2"}, nil)).AssertNotFound()
	member.Get(path).AssertOK().AssertProp("page.title", example.Title).AssertProp("page.breadcrumbs.1.label", item.Name).
		AssertProp("page.breadcrumbs.2.label", example.Breadcrumb).AssertProp("page.schema.0.props.state", item.Notes).
		AssertProp("page.schema.2.schema.0.props.successRedirectUrl", "http://example.com"+path).
		AssertPropMissing("page.headerActions.1").AssertDontSee(`"type":"form"`).AssertDontSee(item.Cost)
	save := call("review.approve", "action", map[string]any{"record": 2}, nil)
	member.PostJSON(path, save).AssertOK()
	member.PostJSON(path, call("headerActions.summary", "action", nil, nil)).AssertOK().AssertJSONPath("result", example.Saved)
	member.WithHeader("X-Locale", "ar").Get(path).AssertOK().AssertProp("page.title", example.ArabicTitle).AssertProp("page.schema.0.props.state", example.Saved)
	allowed = false
	member.Get(index).AssertOK().AssertPropMissing("page.schema.0.props.records.0.hasRecordUrl")
	member.PostJSON(index, open).AssertNotFound()
	member.PostJSON(path, save).AssertForbidden()
	allowed = true
	projects.AuthorizeResourceUsing(func(context.Context) error { return auth.Deny("Private") })
	member.PostJSON(path, save).AssertForbidden()
	projects.AuthorizeResourceUsing(func(context.Context) error { return nil }).
		AuthorizeRecordUsing(func(context.Context, *persistedArticle) error { return auth.Deny("Private") })
	member.PostJSON(path, save).AssertStatus(example.Denied)
	member.Get(path).AssertNotFound()
	projects.AuthorizeRecordUsing(func(context.Context, *persistedArticle) error { return nil }).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[persistedArticle]) *model.Builder[persistedArticle] {
			return query.WhereEq("title", "Orion")
		})
	member.PostJSON(path, save).AssertNotFound()
}

func TestViewRecordAuthorizesRowDestinationsWithoutReloadingEachRecord(t *testing.T) {
	view := filament.NewViewRecord("/{record}").AuthorizeAccess(func(ctx *filament.Context) error {
		request := ctx.Request()

		return auth.Allow(request.Method == "GET" && request.Route().Name == "filament.admin.resources.projects.view" &&
			request.URL.RawQuery == "" && request.PathValue("record") != "2")
	})
	projects := filament.NewResource[project]().
		Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		AuthorizeRecordUsing(func(ctx context.Context, record *project) error {
			_, page := (&filament.Context{Context: ctx}).ResourcePage()

			return auth.Allow(page != "view" || record.ID != 3)
		}).Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/"), "view": view, "special": filament.NewResourcePage("/4"),
	})
	var queries []string
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "projects") {
			queries = append(queries, query.SQL)
		}
	}, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	for index, name := range []string{"Atlas", "Orion", "Vega", "Nova"} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Name: name}); err != nil {
			t.Fatal(err)
		}
	}
	queries = nil
	const index, path = "/admin/projects?tab=source", "/admin/projects/1"
	client.Get(index).AssertOK().AssertProp("page.schema.0.props.records.0.hasRecordUrl", true).
		AssertPropMissing("page.schema.0.props.records.1.hasRecordUrl").AssertPropMissing("page.schema.0.props.records.2.hasRecordUrl").
		AssertPropMissing("page.schema.0.props.records.3.hasRecordUrl")
	if len(queries) > 2 {
		t.Fatalf("got %v, want only the count and page queries", queries)
	}
	client.PostJSON(index, call("projects", "openRecord", map[string]any{"key": "1"}, nil)).AssertOK().AssertJSONPath("result", "http://example.com"+path)
	for _, key := range []string{"2", "3", "4"} {
		client.PostJSON(index, call("projects", "openRecord", map[string]any{"key": key}, nil)).AssertNotFound()
	}
}

func TestViewRecordDisablesFormFieldsProtectsTheTitleAndLinksOnlyToAnAuthorizedEditor(t *testing.T) {
	var events []string
	view := filament.NewViewRecord("/{record}").Heading("Details").BeforeFill(func(*filament.Context) error {
		events = append(events, "before")
		return nil
	}).MutateFormDataBeforeFill(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		events = append(events, "mutate")
		if _, leaked := data["name"]; leaked {
			t.Error("unreadable name reached the mutation")
		}
		data["name"], data["status"] = "Restored", strings.ToUpper(data["status"].(string))

		return data, nil
	}).AfterFill(func(ctx *filament.Context) error {
		events = append(events, ctx.String("status"))
		return nil
	}).Footer(filament.NewSchema(infolists.NewTextEntry("name")))
	editor, action := true, true
	projects := filament.NewResource[project]().RecordTitleAttribute("name").Attributes([]filament.ResourceAttribute{filament.NewAttribute("status")}).
		Form(filament.NewSchema(forms.NewTextInput("name").Disabled(false).SubmittedWhenDisabled(true), forms.NewTextInput("status"))).
		Actions(actions.NewEditAction().AuthorizeUsing(func(*filament.Context) error { return auth.Allow(action) })).
		Pages(map[string]*filament.Page{
			"view": view,
			"edit": filament.NewEditRecord("/{record}/change").AuthorizeAccess(func(*filament.Context) error { return auth.Allow(editor) }),
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "Ready"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	client.Get(path).AssertOK().AssertProp("page.title", "View Project").AssertProp("page.heading", "Details").
		AssertProp("page.headerActions.0.props.url", "http://example.com"+path+"/change").AssertPropMissing("page.headerActions.0.props.surface").
		AssertProp("page.schema.0.props.state.status", "READY").AssertProp("page.schema.0.schema.0.props.disabled", true).
		AssertDontSee("Atlas").AssertDontSee("Restored")
	assertJSONEqual(t, events, []string{"before", "mutate", "READY"})
	client.PostJSON(path, call("form", "submit", nil, map[string]any{"name": "Forged"})).AssertForbidden()
	client.PostJSON(path, call("headerActions.edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertNotFound()
	client.AssertDatabaseHas("projects", db.Values{"name": "Atlas"})
	editor = false
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.hidden", true)
	editor, action = true, false
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.hidden", true)
	action = true
	projects.AuthorizeEditUsing(func(context.Context, *project) error { return auth.DenyAsNotFound() })
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.hidden", true)
}

func TestViewRecordAndSearchRecheckTheDestinationScopeAndEditAction(t *testing.T) {
	viewable, editable := true, true
	edit := actions.NewEditAction().AuthorizeUsing(func(ctx *filament.Context) error {
		_, page := ctx.ResourcePage()
		return auth.Allow(page != "edit" || editable && ctx.Request().URL.RawQuery == "")
	})
	projects := filament.NewResource[namedProject]().Slug("projects").GloballySearchable(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true)}).
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(edit).
		Infolist(filament.NewSchema(infolists.NewTextEntry("name"))).
		Pages(map[string]*filament.Page{
			"view": filament.NewViewRecord("/{record}").AuthorizeAccess(func(*filament.Context) error { return auth.Allow(viewable) }),
			"edit": filament.NewEditRecord("/{record}/edit"),
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &namedProject{ID: 1, Name: "atlas"}); err != nil {
		t.Fatal(err)
	}
	const view, dashboard = "/admin/projects/atlas", "/admin/dashboard?source=search"
	search := searchRequest("atlas")
	client.PostJSON(dashboard, search).AssertOK().AssertJSONPath("result.0.results.0.url", view)
	client.Get(view+"?source=list").AssertOK().AssertProp("page.headerActions.0.props.url", "http://example.com"+view+"/edit")
	viewable = false
	client.PostJSON(dashboard, search).AssertOK().AssertJSONPath("result.0.results.0.url", view+"/edit")
	editable = false
	client.PostJSON(dashboard, search).AssertOK().AssertJSONCount("result", 0)
	viewable = true
	client.Get(view).AssertOK().AssertPropMissing("page.headerActions.0.props.url")
	client.Get(view + "/edit").AssertForbidden()

	// A different record with the same route key is visible only to the editor.
	editable = true
	if err := model.Create(client.Context(), &namedProject{ID: 2, Name: "atlas"}); err != nil {
		t.Fatal(err)
	}
	projects.ModifyQueryUsing(func(ctx context.Context, query *model.Builder[namedProject]) *model.Builder[namedProject] {
		_, page := (&filament.Context{Context: ctx}).ResourcePage()
		if page == "edit" {
			return query.WhereEq("id", 2)
		}

		return query.WhereEq("id", 1)
	})
	client.Get(view).AssertOK().AssertPropMissing("page.headerActions.0.props.url")
	viewable = false
	client.PostJSON(dashboard, search).AssertOK().AssertJSONCount("result", 0)
}

func TestViewRecordDisablesFieldsInCustomContentAndCanLinkToAnEditorWithoutAnEditAction(t *testing.T) {
	projects := filament.NewResource[project]().Infolist(filament.NewSchema(infolists.NewTextEntry("status"))).
		Pages(map[string]*filament.Page{
			"view": filament.NewViewRecord("/{record}").Content(filament.NewSchema(forms.NewTextInput("name"))),
			"edit": filament.NewResourcePage("/{record}/edit").AuthorizeAccess(func(ctx *filament.Context) error {
				return auth.Allow(ctx.Request().URL.RequestURI() == "/admin/projects/1/edit" && ctx.Request().Header.Get("X-Workspace") == "north")
			}),
		})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "Ready"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	client.Get(path).AssertOK().AssertPropMissing("page.headerActions.0.props.url")
	north := client.WithHeader("X-Workspace", "north")
	north.Get(path + "/edit").AssertOK()
	north.Get(path+"?tab=source").AssertOK().AssertProp("page.headerActions.0.props.url", "http://example.com"+path+"/edit").
		AssertProp("page.schema.0.props.state.name", "Atlas").AssertProp("page.schema.0.schema.0.props.disabled", true).AssertDontSee("Ready")
	projects.AuthorizeEditUsing(func(context.Context, *project) error { return auth.DenyAsNotFound() })
	north.Get(path).AssertOK().AssertProp("page.headerActions.0.hidden", true)
}

func TestViewRecordKeepsPanelFeaturesAndResolvesOnlyStillAccessibleComponentOrigins(t *testing.T) {
	var origin *filament.ComponentOrigin
	capture := actions.NewAction("capture").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (bool, error) {
		origin = filament.CaptureComponentOrigin(ctx)

		return origin != nil, nil
	}))
	read := actions.NewAction("read").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		var name string
		err := origin.Resolve(ctx, func(ctx *filament.Context, _ filament.Component, _ func(bool) (string, error)) error {
			record, err := ctx.Subject[project]()
			if err != nil {
				return err
			}
			name = record.Name

			return nil
		})

		return name, err
	}))
	projects := filament.NewResource[project]().GloballySearchable(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Searchable(true)}).
		Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}").Content(filament.NewSchema(
			infolists.NewTextEntry("name"), infolists.NewTextEntry("status"), capture, read,
		))})
	panel := filament.NewPanel("admin").CanAccessPanel[projectUser](true).DatabaseNotifications(true).Resources(projects)
	client := newClient(t, panel).ActingAs(&projectUser{ID: 7})
	for _, record := range []*project{{ID: 1, Name: "Atlas", Status: "Confidential"}, {ID: 2, Name: "Orion"}} {
		if err := model.Create(client.Context(), record); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/admin/projects/1"
	scope := client.Get(path).AssertOK().AssertProp("page.schema.0.props.state", "Atlas").AssertDontSee("Confidential").
		AssertProp("panel.globalSearch.debounce", 500).
		AssertProp("panel.databaseNotifications.unreadCount", 0).Prop[string]("panel.databaseNotifications.scope")
	client.PostJSON(path, searchRequest("Atlas")).AssertOK().AssertJSONPath("result.0.results.0.url", path)
	notificationCall(client, path, scope, "getNotifications", "").AssertOK()
	client.PostJSON(path, call("capture", "action", nil, nil)).AssertOK().AssertJSONPath("result", true)
	request := call("read", "action", nil, nil)
	client.PostJSON("/admin/projects/2", request).AssertOK().AssertJSONPath("result", "Atlas")
	projects.AuthorizeRecordUsing(func(_ context.Context, record *project) error { return auth.Allow(record.ID != 1) })
	client.PostJSON("/admin/projects/2", request).AssertOK().AssertJSONPath("result", "")
	notificationCall(client, path, scope, "getNotifications", "").AssertNotFound()
	if _, err := db.Table("projects").WhereEq("id", 1).Delete(client.Context()); err != nil {
		t.Fatal(err)
	}
	client.PostJSON("/admin/projects/2", request).AssertOK().AssertJSONPath("result", "")
}

func TestViewRecordRefreshesTheCurrentURLAfterEditingAndResolvesDynamicFieldsPerRequest(t *testing.T) {
	projects := filament.NewResource[project]().RecordTitleAttribute("name").
		Infolist(filament.NewSchema(schemas.NewSection("Project").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			record, err := ctx.Subject[project]()
			if err != nil {
				return nil, err
			}
			if record.Name == "Atlas" {
				return filament.NewSchema(forms.NewTextInput("name")), nil
			}

			return filament.NewSchema(infolists.NewTextEntry("name")), nil
		}))).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(actions.NewEditAction())
	edit, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	edit.SuccessRedirectURL(func(ctx *filament.Context) (string, error) { return ctx.Request().FullURL(), nil })
	projects.Pages(map[string]*filament.Page{
		"view": filament.NewViewRecord("/{record}").HeaderActions(edit).MutateFormDataBeforeFill(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = "Display only"
			return data, nil
		}),
		"details": filament.NewViewRecord("/{record}/details"),
	})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/admin/projects/1/details").AssertOK().AssertPropMissing("page.headerActions.0")
	const path = "/admin/projects/1?tab=review"
	client.Get(path).AssertOK().AssertProp("page.title", "View Atlas").AssertProp("page.schema.0.props.state.name", "Display only").
		AssertProp("page.schema.0.schema.0.schema.0.props.disabled", true).AssertProp("page.headerActions.0.props.surface", "modal")
	open := call("headerActions.edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	baseline := editActionBaseline(t, client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Atlas"))
	client.PostJSON(path, saveEditAction("headerActions.edit", baseline, map[string]any{"name": "Orion"})).AssertOK().
		AssertJSONPath("result.actionSuccess.redirectUrl", "http://example.com"+path)
	client.Get(path).AssertOK().AssertProp("page.title", "View Orion").AssertProp("page.schema.0.schema.0.props.state", "Orion").AssertDontSee(`"type":"form"`)
}

func TestViewRecordRejectsSeparateFormsIncludingThoseReturnedByASection(t *testing.T) {
	saved := false
	editor := forms.NewForm("editor").Schema(filament.NewSchema(forms.NewTextInput("name"))).
		SubmitUsing(func(*filament.Context, map[string]any) error { saved = true; return nil })
	section := schemas.NewSection("Details").Key("details").Schema(func(*filament.Context) (*filament.Schema, error) {
		return filament.NewSchema(editor), nil
	})
	panel := filament.NewPanel("admin").Resources(
		filament.NewResource[project]().Slug("fixed").Infolist(filament.NewSchema(editor)).
			Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")}),
		filament.NewResource[project]().Slug("dynamic").
			Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}").Content(filament.NewSchema(section))}),
	)
	client := newClient(t, panel).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct{ path, key string }{{"/admin/fixed/1", "editor"}, {"/admin/dynamic/1", "details.editor"}} {
		invalid := func(err error) bool { return strings.Contains(err.Error(), "cannot contain a separate form") }
		client.Get(test.path).AssertInternalServerError().AssertErrorWhere(invalid)
		client.PostJSON(test.path, call(test.key, "submit", nil, map[string]any{"name": "Forged"})).AssertInternalServerError().AssertErrorWhere(invalid)
	}
	if saved {
		t.Fatal("submitted a separate form from a view page")
	}
}

func TestViewRecordRebuildsMaskedValuesForPollingAndLazyLoadingWithoutReopeningTheForm(t *testing.T) {
	var events []string
	view := filament.NewViewRecord("/{record}").BeforeFill(func(*filament.Context) error {
		events = append(events, "before")
		return nil
	}).MutateFormDataBeforeFill(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		events = append(events, "mutate")
		data["name"] = "Masked"

		return data, nil
	}).AfterFill(func(*filament.Context) error {
		events = append(events, "after")
		return nil
	})
	name := func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil }
	projects := filament.NewResource[project]().Form(filament.NewSchema(
		forms.NewTextInput("name"), schemas.NewText(name).Key("summary").Poll(time.Second), schemas.NewText(name).Key("details").LazyLoaded(true),
	)).Pages(map[string]*filament.Page{"view": view})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Confidential"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	client.Get(path).AssertOK().AssertProp("page.schema.0.schema.1.props.content", "Masked").AssertDontSee("Confidential")
	for _, test := range []struct{ key, method string }{{"form.summary", "filament:refresh"}, {"form.details", "filament:load"}} {
		client.PostJSON(path, call(test.key, test.method, nil, map[string]any{"name": "Forged"})).AssertOK().
			AssertJSONPath("result.props.content", "Masked").AssertDontSee("Confidential")
	}
	assertJSONEqual(t, events, []string{"before", "mutate", "after", "mutate", "mutate"})
}

func TestViewRecordMasksReconstructedComponentOriginsAndPresenceWithoutOpeningTheForm(t *testing.T) {
	var presenceName string
	presence := schemas.PresenceForRecord().Hidden(func(ctx *filament.Context) (bool, error) {
		presenceName = ctx.String("name")
		return true, nil
	})
	read := actions.NewAction("read").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		origin := filament.CaptureComponentOrigin(ctx)
		origin.Component = "form.name"
		var name string
		err := origin.Resolve(ctx, func(ctx *filament.Context, _ filament.Component, _ func(bool) (string, error)) error {
			name = ctx.String("name")
			return nil
		})

		return name, err
	}))
	unexpected := func(*filament.Context) error {
		t.Error("opened the form during reconstruction")
		return nil
	}
	view := filament.NewViewRecord("/{record}").HeaderActions(read).BeforeFill(unexpected).AfterFill(unexpected).
		MutateFormDataBeforeFill(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = "Masked"

			return data, nil
		})
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"), presence)).
		Pages(map[string]*filament.Page{"view": view})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Confidential"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	client.PostJSON(path, call("headerActions.read", "action", nil, nil)).AssertOK().AssertJSONPath("result", "Masked")
	heartbeat := call("form.presence", "filament:presence", nil, nil)
	heartbeat["form"] = "form"
	client.PostJSON(path, heartbeat).AssertNotFound()
	if presenceName != "Masked" {
		t.Fatalf("got %q during presence visibility check, want Masked", presenceName)
	}
}

func TestViewRecordKeepsFormDataMaskedWhenPollingAnEntryWithoutFields(t *testing.T) {
	view := filament.NewViewRecord("/{record}").MutateFormDataBeforeFill(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["name"] = "Masked"

		return data, nil
	})
	projects := filament.NewResource[project]().Form(filament.NewSchema(infolists.NewTextEntry("name").Poll(time.Second))).
		Pages(map[string]*filament.Page{"view": view})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Confidential"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	client.Get(path).AssertOK().AssertProp("page.schema.0.schema.0.props.state", "Masked").AssertDontSee("Confidential")
	client.PostJSON(path, call("form.name", "filament:refresh", nil, nil)).AssertOK().
		AssertJSONPath("result.props.state", "Masked").AssertDontSee("Confidential")
}

func TestViewRecordReplacesOnlyTheRootSubjectWhenWrappingFieldsAndEntries(t *testing.T) {
	stale := filament.NewMapSubject(map[string]any{"name": "Stale", "status": "Private"})
	nested := schemas.NewSection("Owner").Subject(filament.NewMapSubject(map[string]any{"name": "Anna"})).Schema(filament.NewSchema(infolists.NewTextEntry("name")))
	content := filament.NewSchema(forms.NewTextInput("name"), infolists.NewTextEntry("status"), nested).Subject(stale)
	projects := filament.NewResource[project]().Infolist(content).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "Approved"}); err != nil {
		t.Fatal(err)
	}
	client.Get("/admin/projects/1").AssertOK().AssertProp("page.schema.0.props.state.name", "Atlas").
		AssertProp("page.schema.0.schema.1.props.state", "Approved").AssertProp("page.schema.0.schema.2.schema.0.props.state", "Anna").
		AssertDontSee("Stale").AssertDontSee("Private")
}

type nullableViewArticle persistedArticle

func (nullableViewArticle) TableName() string    { return "persisted_articles" }
func (nullableViewArticle) RouteKeyName() string { return "subtitle" }

func TestViewRecordSkipsRowsWithoutARouteKey(t *testing.T) {
	articles := filament.NewResource[nullableViewArticle]().Slug("articles").Table(tables.NewTable().Columns(tables.NewTextColumn("title"))).
		Pages(map[string]*filament.Page{"index": filament.NewListRecords("/"), "view": filament.NewViewRecord("/{record}")})
	client := newClient(t, filament.NewPanel("admin").Resources(articles)).ActingAs(&projectUser{ID: 7})
	slug := "atlas"
	for index, subtitle := range []*string{nil, &slug} {
		if err := model.Create(client.Context(), &persistedArticle{ID: int64(index + 1), Title: "Project", Subtitle: subtitle}); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/admin/articles"
	client.Get(path).AssertOK().AssertPropMissing("page.schema.0.props.records.0.hasRecordUrl").AssertProp("page.schema.0.props.records.1.hasRecordUrl", true)
	client.PostJSON(path, call("articles", "openRecord", map[string]any{"key": "1"}, nil)).AssertNotFound()
	client.PostJSON(path, call("articles", "openRecord", map[string]any{"key": "2"}, nil)).AssertOK().AssertJSONPath("result", "http://example.com/admin/articles/atlas")
}

func TestViewRecordSkipsInvalidRouteSegmentsOnlyForDefaultRowNavigation(t *testing.T) {
	projects := filament.NewResource[namedProject]().Slug("projects").Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	table := projects.GetTable()
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(table)))).ActingAs(&projectUser{ID: 7})
	for index, name := range []string{"..", "2026/Atlas", "Orion"} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Name: name}); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.records.0.hasRecordUrl").
		AssertPropMissing("page.schema.0.props.records.1.hasRecordUrl").AssertProp("page.schema.0.props.records.2.hasRecordUrl", true)
	open := func(key string) map[string]any {
		return call("projects", "openRecord", map[string]any{"key": key}, nil)
	}
	client.PostJSON(editPage, open("1")).AssertNotFound()
	client.PostJSON(editPage, open("2")).AssertNotFound()
	client.PostJSON(editPage, open("3")).AssertOK().AssertJSONPath("result", "http://example.com/admin/projects/Orion")
	client.Get("/admin/projects/%2E%2E").AssertNotFound()
	client.Get("/admin/projects/2026%2FAtlas").AssertNotFound()
	client.Get("/admin/projects/Orion").AssertOK().AssertProp("page.breadcrumbs.1.label", "View")
	projects.Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").AuthorizeView(func(*filament.Context) error {
		return auth.Deny("Private")
	})})
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.records.2.hasRecordUrl")
	client.PostJSON(editPage, open("3")).AssertNotFound().AssertDontSee("Orion")
	table.RecordURL("/custom")
	client.PostJSON(editPage, open("2")).AssertOK().AssertJSONPath("result", "/custom")
}

func TestViewRecordChecksCustomRouteKeyAccessForRowAndEditLinksIndependentlyOfTableColumns(t *testing.T) {
	projects := filament.NewResource[namedProject]().Slug("projects").RecordTitleAttribute("name").
		Table(tables.NewTable().Columns(tables.NewTextColumn("status"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"), "view": filament.NewViewRecord("/{record}"), "edit": filament.NewResourcePage("/{record}/edit"),
		})
	projects.Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").AuthorizeView(func(ctx *filament.Context) error {
		record, err := ctx.Subject[namedProject]()
		if err != nil {
			return err
		}

		return auth.Allow(record == nil || record.ID != 2)
	}), filament.NewAttribute("status")})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	for index, name := range []string{"Atlas", "Orion"} {
		if err := model.Create(client.Context(), &project{ID: int64(index + 1), Name: name, Status: "Active"}); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/admin/projects"
	client.Get(path).AssertOK().AssertProp("page.schema.0.props.records.0.hasRecordUrl", true).
		AssertPropMissing("page.schema.0.props.records.1.hasRecordUrl").AssertDontSee("Orion")
	open := func(key string) map[string]any {
		return call("projects", "openRecord", map[string]any{"key": key}, nil)
	}
	client.PostJSON(path, open("1")).AssertOK().AssertJSONPath("result", "http://example.com/admin/projects/Atlas")
	client.PostJSON(path, open("2")).AssertNotFound().AssertDontSee("Orion")
	client.Get(path+"/Atlas").AssertOK().AssertProp("page.headerActions.0.props.url", "http://example.com/admin/projects/Atlas/edit")
	client.Get(path+"/Orion").AssertOK().AssertProp("page.headerActions.0.hidden", true).
		AssertPropMissing("page.headerActions.0.props.url").AssertDontSee("Orion/edit").AssertDontSee("View Orion")
	projects.Attributes([]filament.ResourceAttribute{filament.NewAttribute("name").Readable(false), filament.NewAttribute("status")})
	client.Get(path).AssertOK().AssertPropMissing("page.schema.0.props.records.0.hasRecordUrl")
	client.PostJSON(path, open("1")).AssertNotFound().AssertDontSee("Atlas")
	client.Get(path + "/Atlas").AssertOK().AssertPropMissing("page.headerActions.0.props.url").AssertDontSee("Atlas/edit")
}

func TestViewRecordRespectsExplicitRowDestinationsAndOptOut(t *testing.T) {
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).
		Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	table := projects.GetTable().RecordActions(actions.NewAction("history").URL("/history")).RecordAction("history")
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(filament.NewSchema(table))))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&projectUser{ID: 7})
	open := call("projects", "openRecord", map[string]any{"key": "1"}, nil)
	member.Get(editPage).AssertOK().AssertProp("page.schema.0.props.records.0.recordAction", "projects.recordActions-31.history").
		AssertPropMissing("page.schema.0.props.records.0.hasRecordUrl")
	member.PostJSON(editPage, open).AssertNotFound()
	table.RecordURL("/custom")
	member.PostJSON(editPage, open).AssertOK().AssertJSONPath("result", "/custom")
	table.WithoutRecordAction().WithoutRecordURL()
	member.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.records.0.hasRecordUrl")
	member.PostJSON(editPage, open).AssertNotFound()
}

func TestViewRecordScopesHeaderActionsToTheCurrentTenantUnlessShared(t *testing.T) {
	identify := actions.NewAction("identify").Action(filament.NewMethod(func(ctx *filament.Context, _ map[string]any) (int64, error) {
		record, err := ctx.Subject[tenantProject]()
		if err != nil {
			return 0, err
		}

		return record.ID, nil
	}))
	pages := map[string]*filament.Page{"view": filament.NewViewRecord("/{record}").HeaderActions(identify)}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(
		filament.NewResource[tenantProject]().Slug("projects").Pages(pages),
		filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Pages(pages),
	)
	client := newClient(t, panel)
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	request := call("headerActions.identify", "action", map[string]any{"record": 13}, nil)
	north := member.Get("/app/north/projects/11").AssertOK().Prop[string]("page.methodsUrl")
	south := member.Get("/app/south/projects/12").AssertOK().Prop[string]("page.methodsUrl")
	shared := member.Get("/app/south/catalogue/11").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(north, request).AssertOK().AssertJSONPath("result", 11)
	member.PostJSON(south, request).AssertOK().AssertJSONPath("result", 12)
	member.PostJSON(shared, request).AssertOK().AssertJSONPath("result", 11)
	member.Get("/app/south/projects/11").AssertNotFound()
	if _, err := db.Table("tenant_projects").WhereEq("id", 11).Update(client.Context(), db.Values{"organization_id": 2}); err != nil {
		t.Fatal(err)
	}
	member.PostJSON(north, request).AssertNotFound()
}
