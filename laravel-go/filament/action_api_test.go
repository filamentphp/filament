package filament_test

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

func actionPost(t *testing.T, path string, meta map[string]any) *http.Request {
	t.Helper()
	body, err := json.Marshal(map[string]any{"meta": meta})
	if err != nil {
		t.Fatal(err)
	}
	request := httptest.NewRequest(http.MethodPost, path, bytes.NewReader(body))
	request.Header.Set("Accept", apiMediaType)
	request.Header.Set("Content-Type", apiMediaType)

	return request
}

func TestSharedActionAPIUsesTheSameScopedHandlerAndRejectsStaleModalAndDirectCalls(t *testing.T) {
	var cases []struct {
		Action, Identifier, Outcome, Pointer, Saved string
		Status                                      int
		Input, Result                               map[string]any
	}
	fixture, err := os.ReadFile("../../conformance/api-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(fixture, &cases); err != nil {
		t.Fatal(err)
	}
	before := 0
	base := func(name string) *actions.Action {
		return actions.NewAction(name).Schema([]filament.Component{forms.NewTextInput("name").Required(true).MaxLength(80)})
	}
	rename := base("rename").Before(func(*filament.Context) error { before++; return nil }).RequiresReadIdentifier(true).
		API(func(api *filament.ActionAPI) *filament.ActionAPI {
			return api.Input(map[string]string{"display_name": "name"}).ResultUsing(func(_ *filament.Context, result *project) (map[string]string, error) {
				return map[string]string{"name": result.Name}, nil
			})
		}).Handler(func(ctx context.Context, record *project, input renameInput) (*project, error) {
		if !db.InTransaction(ctx) {
			t.Error("handler ran outside the freshness check's transaction")
		}

		return renameProject(ctx, record, input)
	})
	projects := scopedProjects().AuthorizeRecordUsing(func(context.Context, *project) error { return nil }).API(true).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).
		Actions(rename, base("private").API(true).API(false).Handler(renameProject), base("optional").API(true).Handler(renameProject))
	button, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[project]().ResolveUsing(func(ctx *filament.Context) (*project, error) {
		record, err := model.Find[project](ctx, 42)
		return &record, err
	}))
	client := newClient(t, filament.NewPanel("studio").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button})))
	editor := client.ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	ctx := editor.Context()
	for _, id := range []int64{42, 43} {
		if err := model.Create(ctx, &project{ID: id, OrganizationID: 7, Name: "Original"}); err != nil {
			t.Fatal(err)
		}
	}
	const url = "/api/studio/projects/42"
	read := func() string {
		document := editor.Get(url).AssertOK().JSON[struct {
			Data struct {
				Meta map[string]string `json:"meta"`
			} `json:"data"`
		}]()
		identifier := document.Data.Meta["readIdentifier"]
		if identifier == "" {
			t.Fatal("missing read identifier")
		}

		return identifier
	}
	original := read()
	editor.Get("/studio/edit").AssertOK().AssertProp("page.schema.0.props.arguments.readIdentifier", original)
	meta := map[string]any{"readIdentifier": original, "input": map[string]any{"display_name": "Blocked"}}
	editor.Do(actionPost(t, "/api/studio/projects/43/actions/rename", meta)).AssertStatus(409)
	client.ActingAs(&projectUser{ID: 11, OrganizationID: 7, Editor: true}).Do(actionPost(t, url+"/actions/rename", meta)).AssertStatus(409)
	client.ActingAs(&projectUser{ID: 10, OrganizationID: 8, Editor: true}).Do(actionPost(t, url+"/actions/rename", meta)).AssertNotFound()
	client.ActingAs(&projectUser{ID: 10, OrganizationID: 7}).Do(actionPost(t, url+"/actions/rename", meta)).AssertForbidden()
	editor.Do(actionPost(t, url+"/actions/rename", map[string]any{"readIdentifier": original, "input": map[string]any{}})).AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/meta/input/display_name")
	editor.Do(actionPost(t, url+"/actions/rename", map[string]any{"readIdentifier": original, "input": map[string]any{"name": "Private"}})).
		AssertStatus(422).AssertJSONPath("meta.outcome", "rejected").AssertJSONMissingPath("errors.0.source")
	saved := "Original"
	for _, test := range cases {
		if test.Input == nil {
			test.Input = map[string]any{}
		}
		meta := map[string]any{"input": test.Input}
		switch test.Identifier {
		case "current":
			meta["readIdentifier"] = read()
		case "original":
			meta["readIdentifier"] = original
		case "":
		default:
			meta["readIdentifier"] = test.Identifier
		}
		response := editor.Do(actionPost(t, url+"/actions/"+test.Action, meta)).AssertStatus(test.Status)
		if test.Outcome != "" {
			response.AssertJSONPath("meta.outcome", test.Outcome).AssertJSONMissingPath("data")
			if test.Result != nil {
				response.AssertJSONPath("meta.result", test.Result)
			} else {
				response.AssertJSONMissingPath("meta.result")
			}
		}
		if test.Pointer != "" {
			response.AssertJSONPath("errors.0.source.pointer", test.Pointer)
		}
		if test.Saved != "" {
			saved = test.Saved
		}
		client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": saved})
	}
	submit := func(identifier string) {
		editor.PostJSON("/studio/edit", call("rename", "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{"readIdentifier": identifier},
			"request": call("form", "submit", map[string]any{}, map[string]any{"name": "Panel"}),
		}, nil)).AssertOK()
	}
	submit(original)
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": saved})
	submit(read())
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Panel"})
	if before != 1 {
		t.Fatalf("got %d hooks, want one", before)
	}
	record, err := projects.Find(ctx, 42)
	if err != nil || record == nil {
		t.Fatal(err)
	}
	result, err := rename.RunWithReadIdentifier(ctx, projects, 42, renameInput{Name: "Direct"}, record.ReadIdentifier)
	if err != nil || result.Name != "Direct" || result.ID != 42 {
		t.Fatalf("got %+v, %v, want native record", result, err)
	}
	if _, err := rename.RunWithReadIdentifier(ctx, projects, 42, renameInput{Name: "Stale"}, record.ReadIdentifier); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want stale record", err)
	}
}

func TestSharedActionAPIRollsBackWritesBeforeValidationErrorsWithoutAReadIdentifier(t *testing.T) {
	rename := actions.NewAction("rename").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).API(true).
		Handler(func(ctx context.Context, record *project, input renameInput) (*project, error) {
			if _, err := renameProject(ctx, record, input); err != nil {
				return nil, err
			}
			invalid := &web.InputError{}
			invalid.Fields.Add("name", "Choose another name.")

			return nil, invalid
		})
	projects := scopedProjects().API(true).Actions(rename)
	client := newClient(t, filament.NewPanel("studio").Pages().Resources(projects)).ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	if err := model.Create(client.Context(), &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	client.Do(actionPost(t, "/api/studio/projects/42/actions/rename", map[string]any{"input": map[string]any{"name": "Changed"}})).
		AssertStatus(422).AssertJSONPath("meta.outcome", "rejected").AssertJSONPath("errors.0.source.pointer", "/meta/input/name")
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Original"})
}

func TestSharedActionReadIdentifiersDistinguishNamedConnections(t *testing.T) {
	client := laraveltest.New(t, laravel.Options{
		Drivers: []db.Driver{sqlite.Driver},
		Configure: func(configuration *config.Config, _ *config.Env) {
			configuration.Database = config.Database{
				Default:     "main",
				Connections: map[string]config.Connection{"main": {URL: "sqlite::memory:"}, "second": {URL: "sqlite::memory:"}},
			}
		},
	}).ActingAs(&projectUser{ID: 10})
	ctx := client.Context()
	second := db.Connection(ctx, "second")
	for _, connection := range []context.Context{ctx, second} {
		if err := resourceMigration.Run(connection); err != nil {
			t.Fatal(err)
		}
		if err := model.Create(connection, &project{ID: 42, Name: "Original"}); err != nil {
			t.Fatal(err)
		}
	}
	name := actions.NewAction("name").RecordHandler(func(_ context.Context, record *project) (string, error) { return record.Name, nil })
	projects := filament.NewResource[project]().Actions(name).ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil })
	record, err := projects.Find(ctx, 42)
	if err != nil || record == nil {
		t.Fatal(err)
	}
	if _, err := name.RunWithReadIdentifier(second, projects, 42, record.ReadIdentifier); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want stale record on another connection", err)
	}
	if got, err := name.RunWithReadIdentifier(ctx, projects, 42, record.ReadIdentifier); err != nil || got != "Original" {
		t.Fatalf("got %q, %v, want the original name", got, err)
	}
}

func TestSharedActionCopiesCannotChangeTheReadIdentifierRequirement(t *testing.T) {
	projects := scopedProjects().Actions(actions.NewAction("rename").Handler(renameProject))
	button, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	defer func() {
		if recover() == nil {
			t.Error("accepted RequiresReadIdentifier on a bound copy")
		}
	}()
	button.RequiresReadIdentifier(true)
}

func TestSharedActionsRequireARecordAndVersionProviderEvenWithoutHTTPRoutes(t *testing.T) {
	version := func(_ context.Context, record *project) (string, error) { return record.Name, nil }
	rename := actions.NewAction("rename").RequiresReadIdentifier(true).Handler(renameProject)
	projects := scopedProjects().Actions(rename).ReadIdentifierUsing(version).WithoutReadIdentifierUsing()
	if err := startupError(filament.NewPanel("studio").Pages().Resources(projects)); err == nil || !strings.Contains(err.Error(), "ReadIdentifierUsing") {
		t.Fatalf("got %v, want a missing version provider error", err)
	}

	defer func() {
		if recover() == nil {
			t.Error("accepted a read identifier requirement without a record")
		}
	}()
	sync := actions.NewAction("sync").RequiresReadIdentifier(true).ContextHandler(func(context.Context) (int, error) { return 1, nil })
	projects.ReadIdentifierUsing(version).Actions(sync)
}

func TestSharedActionAPIResetsInputAndResultIndependently(t *testing.T) {
	api := (&filament.ActionAPI{}).Input(map[string]string{"display_name": "name"}).
		ResultUsing(func(_ *filament.Context, record *project) (string, error) { return record.Name, nil })
	base := func(name string) *actions.Action {
		return actions.NewAction(name).Schema([]filament.Component{forms.NewTextInput("name").Required(true)})
	}
	private := *api
	projects := scopedProjects().API(true).Actions(
		base("inferred").API(api.WithoutInput()).Handler(renameProject),
		base("private").API(private.WithoutResultUsing()).Handler(renameProject),
	)
	client := newClient(t, filament.NewPanel("studio").Pages().Resources(projects)).ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	if err := model.Create(client.Context(), &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/studio/projects/42/actions/"
	client.Do(actionPost(t, path+"inferred", map[string]any{"input": map[string]any{"name": "Spring"}})).AssertOK().AssertJSONPath("meta.result", "Spring")
	client.Do(actionPost(t, path+"private", map[string]any{"input": map[string]any{"display_name": "Autumn"}})).AssertOK().AssertJSONMissingPath("meta.result")
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Autumn"})
}

func TestSharedActionAPIMapsIndependentInputAndNeverRetriesAnUnconfirmedWrite(t *testing.T) {
	calls := 0
	fail := func(*filament.Context) error { panic("UI hook ran") }
	rename := actions.NewAction("rename").Before(fail).After(fail).AuthorizeUsing(fail).
		Schema(func(*filament.Context) ([]filament.Component, error) { panic("UI schema ran") }).
		API(func(api *filament.ActionAPI) *filament.ActionAPI {
			return api.InputUsing(func(_ context.Context, _ *project, input map[string]any) (renameInput, error) {
				name, _ := input["title"].(string)
				if name == "" {
					invalid := &web.InputError{}
					invalid.Fields.Add("title", "Required")

					return renameInput{}, invalid
				}

				return renameInput{Name: name}, nil
			}).ResultUsing(func(ctx *filament.Context, result *project) (any, error) {
				switch result.Name {
				case "partialSuccess":
					ctx.PartialSuccess("Check.")
				case "failure":
					ctx.Failure("Check.")
				case "unknown":
					ctx.Unknown("Check.")
				default:
					invalid := &web.InputError{}
					invalid.Fields.Add("title", "Private")

					return nil, invalid
				}

				return nil, nil
			})
		}).Handler(func(ctx context.Context, record *project, input renameInput) (*project, error) {
		calls++
		if input.Name == "Committed" {
			if err := db.AfterCommit(ctx, func(context.Context) error { return filament.ErrStaleRecord }); err != nil {
				return nil, err
			}
		}

		return renameProject(ctx, record, input)
	})
	projects := scopedProjects().API(true).Actions(rename)
	client := newClient(t, filament.NewPanel("studio").Pages().Resources(projects)).ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	if err := model.Create(client.Context(), &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/studio/projects/42/actions/rename"
	client.Do(actionPost(t, path, map[string]any{"input": map[string]any{}})).AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/meta/input/title")
	for _, name := range []string{"partialSuccess", "failure", "unknown"} {
		client.Do(actionPost(t, path, map[string]any{"input": map[string]any{"title": name}})).AssertOK().AssertJSONPath("meta.outcome", name).AssertJSONPath("meta.message", "Check.").AssertJSONMissingPath("meta.result")
	}
	client.Do(actionPost(t, path, map[string]any{"input": map[string]any{"title": "Saved"}})).AssertStatus(500).AssertJSONPath("meta.outcome", "unknown").AssertJSONMissingPath("errors.0.detail")
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Saved"})
	client.Do(actionPost(t, path, map[string]any{"input": map[string]any{"title": "Committed"}})).AssertStatus(500).AssertJSONPath("meta.outcome", "unknown")
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Committed"})
	if calls != 5 {
		t.Fatalf("got %d calls, want 5", calls)
	}
}
