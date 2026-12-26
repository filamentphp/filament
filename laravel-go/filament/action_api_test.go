package filament_test

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
	"math"
	"net/http"
	"net/http/httptest"
	"os"
	"path"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/tables"
	"github.com/santhosh-tekuri/jsonschema/v6"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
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

func requestSchema(operation map[string]any) map[string]any {
	return openAPIObject(operation, "requestBody", "content", apiMediaType, "schema")
}

// responseSchemaFor returns the schema of the response with status, resolving
// a reference to the document's components.
func responseSchemaFor(document, operation map[string]any, status int) map[string]any {
	schema := responseSchema(operation, strconv.Itoa(status))
	if reference, ok := schema["$ref"].(string); ok {
		return openAPIObject(document, "components", "schemas", path.Base(reference))
	}

	return schema
}

// matchesSchema reports whether value, as JSON, matches the JSON Schema,
// including its formats.
func matchesSchema(t *testing.T, schema map[string]any, value any) bool {
	t.Helper()
	compiler := jsonschema.NewCompiler()
	compiler.AssertFormat()
	if err := compiler.AddResource("schema.json", schema); err != nil {
		t.Fatal(err)
	}
	compiled, err := compiler.Compile("schema.json")
	if err != nil {
		t.Fatal(err)
	}
	encoded, err := json.Marshal(value)
	if err != nil {
		t.Fatal(err)
	}
	instance, err := jsonschema.UnmarshalJSON(bytes.NewReader(encoded))
	if err != nil {
		t.Fatal(err)
	}

	return compiled.Validate(instance) == nil
}

func TestSharedActionAPIUsesTheSameScopedHandlerAndRejectsStaleModalAndDirectCalls(t *testing.T) {
	var cases []struct {
		Action, Identifier, Outcome, Pointer, Saved string
		Status                                      int
		Input, Result                               map[string]any
		Described                                   *bool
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
			}).ResultSchema(map[string]any{
				"type": "object", "properties": map[string]any{"name": map[string]any{"type": "string"}}, "required": []string{"name"},
			})
		}).Handler(func(ctx context.Context, record *project, input renameInput) (*project, error) {
		if !db.InTransaction(ctx) {
			t.Error("handler ran outside the freshness check's transaction")
		}

		return renameProject(ctx, record, input)
	})
	projects := scopedProjects().AuthorizeRecordUsing(func(context.Context, *project) error { return nil }).API(true).
		Attributes([]filament.ResourceAttribute{}).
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
	client := newClient(t, filament.NewPanel("studio").OpenAPI(true).Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button})))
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
	document := editor.Get("/api/studio/openapi.json").AssertOK().JSON[map[string]any]()
	var descriptions map[string]struct {
		Meta          []string
		Input, Result any
	}
	fixture, err = os.ReadFile("../../conformance/action-descriptions.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(fixture, &descriptions); err != nil {
		t.Fatal(err)
	}
	for path, want := range descriptions {
		operation := openAPIObject(document, "paths", path, "post")
		meta := openAPIObject(requestSchema(operation), "properties", "meta")
		assertJSONEqual(t, meta["required"], want.Meta)
		assertJSONEqual(t, openAPIObject(meta, "properties")["input"], want.Input)
		assertJSONEqual(t, openAPIObject(responseSchema(operation, "200"), "properties", "meta", "properties")["result"], want.Result)
	}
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
		if operation, ok := openAPIObject(document, "paths")["/api/studio/projects/{key}/actions/"+test.Action].(map[string]any); ok {
			operation = operation["post"].(map[string]any)
			if described := test.Described == nil || *test.Described; matchesSchema(t, requestSchema(operation), map[string]any{"meta": meta}) != described {
				t.Fatalf("got request %v described %v, want %v", meta, !described, described)
			}
			if !matchesSchema(t, responseSchemaFor(document, operation, test.Status), response.JSON[any]()) {
				t.Fatalf("got %d response %s outside its schema", test.Status, response.Body)
			}
		}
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

func TestActionReceiptsAndOpenAPINeverInferResultFieldsFromTheTable(t *testing.T) {
	report := actions.NewAction("report").Retryable(true).API(true).
		RecordHandler(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).
		AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil }).
		ResultDataUsing(func(name string) map[string]any { return map[string]any{"name": name} })
	projects := filament.NewResource[project]().Table(tables.NewTable().Columns(tables.NewTextColumn("name"))).Actions(report).API(true)
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(projects)).ActingAs(&panelUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 42, Name: "Private"}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/staff/projects"
	client.Get(path + "/42").AssertNotFound()
	for range 2 {
		client.Do(actionPost(t, path+"/42/actions/report", map[string]any{"input": map[string]any{}, "requestId": "report-1"})).
			AssertOK().AssertJSONPath("meta.outcome", "success").AssertJSONMissingPath("meta.result")
	}
	client.Get(path + "/actions/report/results/report-1").AssertOK().AssertJSONMissingPath("meta.result")
	document := client.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	paths := openAPIObject(document, "paths")
	assertKeys(t, paths, path+"/{key}/actions/report", path+"/actions/report/results/{requestId}")
	result := responseSchema(openAPIObject(paths, path+"/actions/report/results/{requestId}", "get"), "200")
	assertJSONEqual(t, openAPIObject(result, "properties", "meta", "properties", "result", "properties"), map[string]any{})
}

func TestActionReceiptsReplayOnlyTheVisibleResultWithoutRepeatingTheWrite(t *testing.T) {
	var cases []struct {
		Method, RequestID, Identifier, Outcome string
		Status                                 int
		Input, Result                          map[string]any
	}
	fixture, err := os.ReadFile("../../conformance/api-receipts.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(fixture, &cases); err != nil {
		t.Fatal(err)
	}
	effects, projections := 0, 0
	var sawRaw, sawRead bool
	rename := actions.NewAction("rename").Retryable(true).RequiresReadIdentifier(true).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true).MaxLength(80)}).
		API(func(api *filament.ActionAPI) *filament.ActionAPI {
			return api.Input(map[string]string{"display_name": "name"}).ResultUsing(func(ctx *filament.Context, result *project) (*project, error) {
				projections++
				if result.Name == "Partial" {
					ctx.PartialSuccess("Check.")
				}

				return result, nil
			})
		}).Handler(func(ctx context.Context, record *project, input renameInput) (*project, error) {
		if !db.InTransaction(ctx) || filament.ActionReceiptID(ctx) == "" {
			t.Error("expected a claimed write inside a transaction")
		}
		effects++

		return renameProject(ctx, record, input)
	}).AuthorizeResultUsing(func(ctx context.Context, record *project, request filament.ActionRequest[renameInput]) error {
		if request.Input != nil {
			t.Error("API guard received mapped input")
		}
		sawRaw = sawRaw || request.APIInput["display_name"] == " Spring "
		sawRead = sawRead || request.APIInput == nil
		if request.APIInput == nil && request.ID == "broken-read" {
			return filament.ErrStaleRecord
		}

		return auth.Allow(record != nil && auth.User[projectUser](ctx).Editor)
	}).ResultDataUsing(func(result *project) map[string]any {
		return map[string]any{"name": result.Name, "budget": 100, "status": "private", "active": true, "id": 42}
	})
	ordinary := actions.NewAction("ordinary").API(true).RecordHandler(func(context.Context, *project) (int, error) {
		t.Error("delayed request ran as an ordinary write")
		return 0, nil
	})
	projects := scopedProjects().AuthorizeRecordUsing(func(context.Context, *project) error { return nil }).
		API(filament.NewAPI().Only("name", "status", "active", "id").RecordOnly("name", "budget", "active", "id")).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("budget"), filament.NewAttribute("status"), filament.NewAttribute("id")}).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).
		Actions(rename, ordinary)
	client := newClient(t, filament.NewPanel("staff").Pages().Resources(projects))
	editor := client.ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	ctx := editor.Context()
	if err := model.Create(ctx, &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	const recordURL = "/api/staff/projects/42"
	const post = recordURL + "/actions/rename"
	const results = "/api/staff/projects/actions/rename/results/"
	read := func() string {
		return editor.Get(recordURL).AssertOK().JSON[struct {
			Data struct {
				Meta map[string]string `json:"meta"`
			} `json:"data"`
		}]().Data.Meta["readIdentifier"]
	}
	original := read()
	for _, id := range []any{nil, 123, "", "not valid", " padded ", ".", ".."} {
		editor.Do(actionPost(t, post, map[string]any{"input": map[string]any{}, "requestId": id})).AssertStatus(400)
	}
	editor.Do(actionPost(t, post, map[string]any{"input": map[string]any{}})).AssertStatus(400)
	editor.Do(actionPost(t, recordURL+"/actions/ordinary", map[string]any{"input": map[string]any{}, "requestId": "late"})).AssertStatus(400)
	editor.Do(actionPost(t, post, map[string]any{"input": map[string]any{}, "requestId": "invalid", "readIdentifier": original})).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
	for _, test := range cases {
		request := httptest.NewRequest(test.Method, results+test.RequestID, nil)
		if test.Method == http.MethodPost {
			meta := map[string]any{"input": test.Input, "requestId": test.RequestID}
			switch test.Identifier {
			case "original":
				meta["readIdentifier"] = original
			case "current":
				meta["readIdentifier"] = read()
			}
			request = actionPost(t, post, meta)
		}
		response := editor.Do(request).AssertStatus(test.Status)
		if test.Outcome != "" {
			response.AssertJSONPath("meta.outcome", test.Outcome)
		}
		if test.Result != nil {
			response.AssertJSONPath("meta.result", test.Result)
		} else {
			response.AssertJSONMissingPath("meta.result")
		}
	}
	if effects != 1 || projections != 1 {
		t.Fatalf("got %d effects and %d projections, want one each", effects, projections)
	}
	if !sawRaw || !sawRead {
		t.Error("expected raw API input on attempts and nil on reads")
	}
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "name": "Spring"})
	editor.Do(actionPost(t, post, map[string]any{"input": map[string]any{"display_name": "Spring"}, "requestId": "rename-1", "readIdentifier": original})).AssertStatus(409)
	client.Get(results + "rename-1").AssertStatus(401)
	client.ActingAs(&projectUser{ID: 10, OrganizationID: 7}).Get(results + "rename-1").AssertForbidden()
	client.ActingAs(&projectUser{ID: 11, OrganizationID: 7, Editor: true}).Get(results + "rename-1").AssertNotFound()
	editor.Get(results+"rename-2").AssertOK().AssertJSONPath("meta.outcome", "failure").AssertJSONMissingPath("meta.result")
	editor.Get(results+"invalid").AssertOK().AssertJSONPath("meta.outcome", "failure").AssertJSONMissingPath("meta.result")
	for _, test := range []struct {
		name, outcome string
		status        int
	}{{"Partial", "partialSuccess", 200}, {"Admin", "unknown", 500}} {
		meta := map[string]any{"input": map[string]any{"display_name": test.name}, "requestId": test.name, "readIdentifier": read()}
		editor.Do(actionPost(t, post, meta)).AssertStatus(test.status).AssertJSONPath("meta.outcome", test.outcome)
		editor.Do(actionPost(t, post, meta)).AssertOK().AssertJSONPath("meta.outcome", test.outcome)
		editor.Get(results+test.name).AssertOK().AssertJSONPath("meta.outcome", test.outcome)
	}
	if effects != 3 || projections != 2 {
		t.Fatalf("got %d effects and %d projections, want 3 and 2", effects, projections)
	}
	meta := map[string]any{"input": map[string]any{"display_name": "Winter"}, "requestId": "broken-read", "readIdentifier": read()}
	for range 2 {
		editor.Do(actionPost(t, post, meta)).AssertStatus(500).AssertJSONPath("meta.outcome", "unknown")
	}
	if effects != 4 {
		t.Fatal("a failed receipt lookup must not repeat the write")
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

func TestActionAPIDescribesTheFixedSettingsOfEachKindOfFieldAndChecksTheDescriptionAgainstRealRequests(t *testing.T) {
	var fixture struct {
		Input                        map[string]any
		Valid, Invalid, Unrestricted []map[string]any
	}
	contents, err := os.ReadFile("../../conformance/action-field-descriptions.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(contents, &fixture); err != nil {
		t.Fatal(err)
	}
	configure := actions.NewAction("configure").Schema([]filament.Component{
		forms.NewTextInput("seats").Integer().MinValue(1).MaxValue(50).Required(true),
		forms.NewTextInput("rate").Numeric().MinValue(0),
		forms.NewTextInput("contact").Email().MaxLength(120),
		forms.NewTextInput("website").URL(),
		forms.NewTextInput("code").Length(4).Required(true),
		forms.NewTextInput("title").Required(true).Default("Untitled"),
		forms.NewTextarea("summary").MinLength(3).MaxLength(20).Required(true).Default("Draft"),
		forms.NewTextarea("remarks").MinLength(2).MaxLength(5),
		forms.NewSelect("status").Options([][2]string{{"open", "Open"}, {"closed", "Closed"}, {"archived", "Archived"}}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "archived", nil }).
			Required(true),
		forms.NewSelect("region").Options(func(*filament.Context) ([]forms.SelectOption, error) {
			return []forms.SelectOption{forms.NewSelectOption("north", "North"), forms.NewSelectOption("south", "South")}, nil
		}),
		forms.NewSelect("tags").Options([][2]string{{"design", "Design"}, {"build", "Build"}}).Multiple(true),
		forms.NewSelect("reviewers").Options([][2]string{{"ana", "Ana"}, {"ben", "Ben"}, {"cy", "Cy"}}).Multiple(true).MaxItems(2).Required(true),
		forms.NewSelect("pair").Options([][2]string{{"x", "X"}, {"y", "Y"}, {"z", "Z"}}).Multiple(true).MinItems(2),
		forms.NewSelect("layout").Options([][2]string{{"grid", "Grid"}, {"list", "List"}}).
			Multiple(func(*filament.Context) (bool, error) { return false, nil }),
		forms.NewRadio("priority").Options([][2]string{{"low", "Low"}, {"high", "High"}}),
		forms.NewToggle("billable"),
		forms.NewCheckbox("notify").Required(true),
		forms.NewTextInput("nickname").Required(func(*filament.Context) (bool, error) { return true, nil }),
		forms.NewTextInput("owner").Disabled(true),
		forms.NewTextInput("notes").Submitted(false),
		forms.NewTextInput("alias").Hidden(true).Required(true),
		forms.NewTextInput("budget").Numeric().MaxValue(func(ctx *filament.Context) (*float64, error) {
			record, err := ctx.Subject[project]()
			if err != nil || record == nil {
				return nil, cmp.Or(err, errors.New("the budget needs the record"))
			}
			budget := float64(record.ID)

			return &budget, nil
		}),
	}).API(func(api *filament.ActionAPI) *filament.ActionAPI {
		return api.ResultUsing(func(_ *filament.Context, result map[string]any) (map[string]any, error) { return result, nil })
	}).Handler(func(_ context.Context, _ *project, input map[string]any) (map[string]any, error) { return input, nil })
	projects := scopedProjects().AuthorizeRecordUsing(func(context.Context, *project) error { return nil }).API(true).Actions(configure)
	client := newClient(t, filament.NewPanel("studio").Pages().OpenAPI(true).Resources(projects)).ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	if err := model.Create(client.Context(), &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	document := client.Get("/api/studio/openapi.json").AssertOK().JSON[map[string]any]()
	request := requestSchema(openAPIObject(document, "paths", "/api/studio/projects/{key}/actions/configure", "post"))
	meta := openAPIObject(request, "properties", "meta")
	assertJSONEqual(t, meta["required"], []string{"input"})
	assertJSONEqual(t, openAPIObject(meta, "properties", "input"), fixture.Input)

	post := func(input map[string]any) *webtest.Response {
		return client.Do(actionPost(t, "/api/studio/projects/42/actions/configure", map[string]any{"input": input}))
	}
	describes := func(input map[string]any) bool {
		return matchesSchema(t, request, map[string]any{"meta": map[string]any{"input": input}})
	}
	for _, input := range fixture.Valid {
		post(input).AssertOK().AssertJSONPath("meta.outcome", "success").AssertJSONPath("meta.result.seats", input["seats"])
		if !describes(input) {
			t.Fatalf("got valid input %v outside the description", input)
		}
	}
	for _, input := range fixture.Invalid {
		post(input).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
		if describes(input) {
			t.Fatalf("got invalid input %v inside the description", input)
		}
	}
	for _, input := range fixture.Unrestricted {
		post(input).AssertStatus(422)
		if !describes(input) {
			t.Fatalf("got input %v, which only a callback rejects, outside the description", input)
		}
	}
}

type refundInput struct {
	Amount string `json:"amount"`
}

func TestActionAPIDescribesIndependentInputAndResultsThatDifferFromTheForm(t *testing.T) {
	refundSchema := map[string]any{
		"type": "object",
		"properties": map[string]any{
			"amount_cents": map[string]any{"type": "integer", "minimum": 1, "description": "The refund in cents."},
			"items": map[string]any{"type": "array", "items": map[string]any{
				"type":       "object",
				"properties": map[string]any{"sku": map[string]any{"type": "string"}, "quantity": map[string]any{"type": "integer", "minimum": 1}},
				"required":   []string{"sku", "quantity"},
			}},
		},
		"required": []string{"amount_cents"},
	}
	refund := actions.NewAction("refund").Schema([]filament.Component{
		forms.NewTextInput("amount").Numeric().MinValue(0.01).Prefix("$").Required(true),
		forms.NewRepeater("items").Schema([]filament.Component{forms.NewTextInput("sku")}),
	}).API(func(api *filament.ActionAPI) *filament.ActionAPI {
		return api.InputUsing(func(_ context.Context, _ *project, input map[string]any) (refundInput, error) {
			cents, ok := input["amount_cents"].(float64)
			if !ok || cents < 1 || cents != math.Trunc(cents) {
				invalid := &web.InputError{}
				invalid.Fields.Add("amount_cents", "Enter a whole number of cents.")

				return refundInput{}, invalid
			}

			items, _ := input["items"].([]any)
			for _, entry := range items {
				item, _ := entry.(map[string]any)
				sku, _ := item["sku"].(string)
				quantity, _ := item["quantity"].(float64)
				if sku == "" || quantity < 1 || quantity != math.Trunc(quantity) {
					invalid := &web.InputError{}
					invalid.Fields.Add("items", "Enter a SKU and a quantity of at least 1 for each item.")

					return refundInput{}, invalid
				}
			}

			return refundInput{Amount: strconv.FormatFloat(cents/100, 'f', 2, 64)}, nil
		}).InputSchema(refundSchema).ResultUsing(func(_ *filament.Context, result refundInput) (map[string]string, error) {
			return map[string]string{"amount": result.Amount}, nil
		}).ResultSchema(map[string]any{
			"type": "object", "properties": map[string]any{"amount": map[string]any{"type": "string"}}, "required": []string{"amount"},
		})
	}).Handler(func(_ context.Context, _ *project, input refundInput) (refundInput, error) { return input, nil })
	notify := actions.NewAction("notify").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{forms.NewTextInput("message")}, nil
	}).API(func(api *filament.ActionAPI) *filament.ActionAPI {
		return api.InputUsing(func(_ context.Context, _ *project, input map[string]any) (map[string]any, error) { return input, nil })
	}).Handler(func(_ context.Context, _ *project, input map[string]any) (map[string]any, error) { return input, nil })
	touch := actions.NewAction("touch").API(true).RecordHandler(func(context.Context, *project) (bool, error) { return true, nil })
	sync := actions.NewAction("sync").API(func(api *filament.ActionAPI) *filament.ActionAPI {
		return api.ResultUsing(func(*filament.Context, filament.ActionReceipt) (map[string]bool, error) {
			return map[string]bool{"queued": true}, nil
		}).ResultSchema(map[string]any{"type": "object", "properties": map[string]any{"queued": map[string]any{"type": "boolean"}}})
	}).RecordHandler(func(ctx context.Context, _ *project) (filament.ActionReceipt, error) {
		return filament.AcceptAction(ctx)
	}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
	rename := actions.NewAction("rename").Retryable(true).Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).API(true).
		Handler(renameProject).
		AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[renameInput]) error { return nil }).
		ResultDataUsing(func(result *project) map[string]any { return map[string]any{"name": result.Name} })
	projects := scopedProjects().AuthorizeRecordUsing(func(context.Context, *project) error { return nil }).API(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("id")}).
		Actions(refund, notify, touch, sync, rename)
	client := newClient(t, filament.NewPanel("studio").Pages().OpenAPI(true).Resources(projects)).ActingAs(&projectUser{ID: 10, OrganizationID: 7, Editor: true})
	if err := model.Create(client.Context(), &project{ID: 42, OrganizationID: 7, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	document := client.Get("/api/studio/openapi.json").AssertOK().JSON[map[string]any]()
	operation := func(path, method string) map[string]any {
		return openAPIObject(document, "paths", "/api/studio/projects"+path, method)
	}
	input := func(operation map[string]any) any {
		return openAPIObject(requestSchema(operation), "properties", "meta", "properties")["input"]
	}
	result := func(operation map[string]any) any {
		return openAPIObject(responseSchema(operation, "200"), "properties", "meta", "properties")["result"]
	}

	refunds := operation("/{key}/actions/refund", "post")
	assertJSONEqual(t, input(refunds), refundSchema)
	assertJSONEqual(t, result(refunds), map[string]any{"type": "object", "properties": map[string]any{"amount": map[string]any{"type": "string"}}, "required": []string{"amount"}})
	invalid := map[string]any{"meta": map[string]any{"input": map[string]any{"amount_cents": 2500, "items": []any{map[string]any{"sku": "mug", "quantity": 0}}}}}
	client.Do(actionPost(t, "/api/studio/projects/42/actions/refund", invalid["meta"].(map[string]any))).AssertStatus(422)
	if matchesSchema(t, requestSchema(refunds), invalid) {
		t.Fatal("got an item without a quantity inside the refund description")
	}
	body := map[string]any{"meta": map[string]any{"input": map[string]any{"amount_cents": 2500, "items": []any{map[string]any{"sku": "mug", "quantity": 2}}}}}
	response := client.Do(actionPost(t, "/api/studio/projects/42/actions/refund", body["meta"].(map[string]any))).AssertOK().AssertJSONPath("meta.result", map[string]any{"amount": "25.00"})
	if !matchesSchema(t, requestSchema(refunds), body) || !matchesSchema(t, responseSchema(refunds, "200"), response.JSON[any]()) {
		t.Fatal("got a refund outside its description")
	}

	assertJSONEqual(t, input(operation("/{key}/actions/notify", "post")), map[string]any{"type": "object"})
	assertJSONEqual(t, result(operation("/{key}/actions/notify", "post")), nil)
	assertJSONEqual(t, input(operation("/{key}/actions/touch", "post")), map[string]any{"type": "object", "properties": map[string]any{}, "additionalProperties": false})

	renames := operation("/{key}/actions/rename", "post")
	results := operation("/actions/rename/results/{requestId}", "get")
	stored := map[string]any{"type": "object", "properties": map[string]any{"name": map[string]any{"type": "string"}}, "additionalProperties": false}
	assertJSONEqual(t, openAPIObject(requestSchema(renames), "properties", "meta")["required"], []string{"input", "requestId"})
	assertJSONEqual(t, result(renames), stored)
	assertJSONEqual(t, result(results), stored)
	assertJSONEqual(t, results["parameters"], []map[string]any{{
		"name": "requestId", "in": "path", "required": true, "schema": map[string]any{"type": "string", "pattern": "^[A-Za-z0-9._:-]{1,255}$", "not": map[string]any{"enum": []string{".", ".."}}},
	}})
	body = map[string]any{"meta": map[string]any{"input": map[string]any{"name": "Autumn"}, "requestId": "rename-7"}}
	response = client.Do(actionPost(t, "/api/studio/projects/42/actions/rename", body["meta"].(map[string]any))).AssertOK().AssertJSONPath("meta.result", map[string]any{"name": "Autumn"})
	if !matchesSchema(t, requestSchema(renames), body) || !matchesSchema(t, responseSchema(renames, "200"), response.JSON[any]()) ||
		!matchesSchema(t, responseSchema(results, "200"), client.Get("/api/studio/projects/actions/rename/results/rename-7").AssertOK().JSON[any]()) {
		t.Fatal("got a retryable rename outside its description")
	}

	syncs := operation("/{key}/actions/sync", "post")
	syncResults := operation("/actions/sync/results/{requestId}", "get")
	assertJSONEqual(t, result(syncs), map[string]any{"type": "object", "properties": map[string]any{"queued": map[string]any{"type": "boolean"}}})
	assertJSONEqual(t, result(syncResults), stored)
	if _, documented := openAPIObject(refunds, "responses")["202"]; documented {
		t.Fatal("got a 202 for an action without background work")
	}
	accepted := client.Do(actionPost(t, "/api/studio/projects/42/actions/sync", map[string]any{"input": map[string]any{}})).
		AssertStatus(http.StatusAccepted).AssertJSONPath("meta.outcome", "accepted")
	requestID := accepted.JSON[struct {
		Meta struct {
			RequestID string `json:"requestId"`
		} `json:"meta"`
	}]().Meta.RequestID
	checked := client.Get("/api/studio/projects/actions/sync/results/"+requestID).AssertOK().AssertJSONPath("meta.outcome", "accepted")
	if !matchesSchema(t, responseSchema(syncs, "202"), accepted.JSON[any]()) || !matchesSchema(t, responseSchema(syncResults, "200"), checked.JSON[any]()) {
		t.Fatal("got accepted work outside its description")
	}
}

func TestActionAPIRejectsAResultSchemaWithoutAResultUsingOrOnARetryableAction(t *testing.T) {
	describe := func(api *filament.ActionAPI) *filament.ActionAPI {
		return api.ResultSchema(map[string]any{"type": "object"})
	}
	projection := func(_ *filament.Context, result bool) (bool, error) { return result, nil }
	for name, action := range map[string]filament.RegisteredAction{
		"no projection": actions.NewAction("report").API(describe).
			RecordHandler(func(context.Context, *project) (bool, error) { return true, nil }),
		"retryable": actions.NewAction("report").Retryable(true).API(func(api *filament.ActionAPI) *filament.ActionAPI {
			return describe(api.ResultUsing(projection))
		}).RecordHandler(func(context.Context, *project) (bool, error) { return true, nil }).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil }),
	} {
		err := startupError(filament.NewPanel("reports").Pages().Resources(scopedProjects().API(true).Actions(action)))
		if err == nil || !strings.Contains(err.Error(), "`ResultSchema()`") {
			t.Fatalf("got %v for %s, want a ResultSchema error", err, name)
		}
	}
}
