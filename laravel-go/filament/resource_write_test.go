package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/ai"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

func writeRequest(method, path, body string) *http.Request {
	request := httptest.NewRequest(method, path, strings.NewReader(body))
	request.Header.Set("Accept", apiMediaType)
	if body != "" {
		request.Header.Set("Content-Type", apiMediaType)
	}

	return request
}

type writeAttribute string

func (a writeAttribute) Attribute() *filament.Attribute {
	attribute := filament.NewAttribute(string(a))
	switch a {
	case "name":
		return attribute.Rules([]validation.Rule{rule.Required})
	case "status":
		return attribute.Options([]filament.SelectOption{{Value: "open"}, {Value: "closed"}})
	case "budget":
		return attribute.AuthorizeUpdate(func(*filament.Context) error { return auth.Allow(false) })
	}

	return attribute
}

type writeCase struct {
	Method, Identifier, Pointer, Saved string
	Status                             int
	Denied, General                    bool
	Attributes                         map[string]any
}

// writeProjects is the resource conformance/api-writes.json describes, with these API settings.
func writeProjects(api *filament.API) *filament.Resource[project] {
	return filament.NewResource[project]().
		Attributes([]filament.HasAttribute{writeAttribute("name"), writeAttribute("status"), writeAttribute("budget")}).
		Form(filament.NewSchema(forms.NewTextInput("budget").Required(true))).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).
		AuthorizeEditUsing(func(ctx context.Context, _ *project) error { return auth.Allow(auth.User[projectUser](ctx).Editor) }).
		Actions(actions.NewCreateAction().MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["budget"] = 13
			return data, nil
		}), actions.NewEditAction().RequiresReadIdentifier(true).
			MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
				if name, ok := data["name"].(string); ok {
					data["name"] = strings.TrimSpace(name)
				}

				return data, nil
			}).Before(func(ctx *filament.Context) error {
			if ctx.Get("name") == "Reserved" {
				return filament.Halt("Reserved name.")
			}

			return nil
		}), actions.NewDeleteAction()).
		API(api)
}

// runWriteCases runs conformance/api-writes.json through write, which returns
// the status and document, or rejected when the SDK refused the arguments
// before a tool ran.
func runWriteCases(t *testing.T, client *laraveltest.Client, write func(user *projectUser, test writeCase, id, identifier string) (status int, document map[string]any, rejected bool)) {
	t.Helper()
	fixture, err := os.ReadFile("../../conformance/api-writes.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []writeCase
	if err := json.Unmarshal(fixture, &cases); err != nil {
		t.Fatal(err)
	}
	path := func(document any, keys ...any) any {
		for _, key := range keys {
			switch group := document.(type) {
			case map[string]any:
				document = group[key.(string)]
			case []any:
				if index := key.(int); index < len(group) {
					document = group[index]
				} else {
					document = nil
				}
			default:
				return nil
			}
		}

		return document
	}
	var saved, id, original, current string
	for _, test := range cases {
		identifier := ""
		switch test.Identifier {
		case "current":
			identifier = current
		case "original":
			identifier = original
		}
		status, document, rejected := write(&projectUser{ID: 1, Editor: !test.Denied}, test, id, identifier)
		outcome := "rejected"
		if test.Status < 300 {
			outcome = "success"
		}
		switch {
		case rejected:
			// The schema describes the attribute's options and the required
			// read identifier, which the API rejects too.
			if (test.Status != http.StatusUnprocessableEntity || test.Pointer == "") && (test.Status != http.StatusConflict || test.Identifier != "") {
				t.Fatalf("%s %v: the SDK rejected the arguments, want status %d", test.Method, test.Attributes, test.Status)
			}
		case status != test.Status || path(document, "meta", "outcome") != outcome:
			t.Fatalf("%s %v: got %d %v, want %d with outcome %s", test.Method, test.Attributes, status, document, test.Status, outcome)
		case test.Pointer != "" && path(document, "errors", 0, "source", "pointer") != test.Pointer:
			t.Fatalf("%s %v: got %v, want the pointer %s", test.Method, test.Attributes, document, test.Pointer)
		case test.General && (path(document, "errors", 0, "detail") != "Reserved name." || path(document, "errors", 0, "source") != nil):
			t.Fatalf("%s %v: got %v, want a general error", test.Method, test.Attributes, document)
		}
		if test.Saved != "" {
			saved = test.Saved
			if path(document, "data", "type") != "projects" || gocmp.Diff(map[string]any{"name": saved}, path(document, "data", "attributes")) != "" {
				t.Fatalf("%s %v: got %v, want the saved name only", test.Method, test.Attributes, document)
			}
			id, _ = path(document, "data", "id").(string)
			current, _ = path(document, "data", "meta", "readIdentifier").(string)
			if original == "" {
				original = current
			}
		} else if test.Method == "DELETE" {
			saved = ""
		}
		rows, err := model.Query[project]().Get(client.Context())
		if err != nil {
			t.Fatal(err)
		}
		if saved == "" && len(rows) != 0 || saved != "" && (len(rows) != 1 || strconv.FormatInt(rows[0].ID, 10) != id || rows[0].Name != saved || rows[0].Budget != 13 || rows[0].Status != "open") {
			t.Fatalf("after %s %v: got %+v, want %q with open status and budget 13, or no rows for an empty name", test.Method, test.Attributes, rows, saved)
		}
	}
}

// sendWrite sends a write case to the API.
func sendWrite(t *testing.T, client *laraveltest.Client, user *projectUser, test writeCase, id, identifier string) (int, map[string]any, bool) {
	t.Helper()
	url := "/api/staff/projects"
	if test.Method != "POST" {
		url += "/" + id
	}
	var body []byte
	if test.Method != "DELETE" {
		data := map[string]any{"type": "projects", "attributes": test.Attributes}
		if test.Method == "PATCH" {
			data["id"] = id
		}
		document := map[string]any{"data": data}
		if identifier != "" {
			document["meta"] = map[string]string{"readIdentifier": identifier}
		}
		var err error
		if body, err = json.Marshal(document); err != nil {
			t.Fatal(err)
		}
	}
	response := client.ActingAs(user).Do(writeRequest(test.Method, url, string(body)))

	return response.Status, response.JSON[map[string]any](), false
}

func TestResourceAPIWritesRunRegisteredActionsWithAttributeAccessAndRules(t *testing.T) {
	panel := filament.NewPanel("staff").Resources(writeProjects(filament.NewAPI().Create(true).Update(true).UpdateOnly("name", "budget").Delete(true).RecordOnly("name")))
	client := newClient(t, panel)
	facts, err := panel.Inspect().Facts(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"resources.projects.actions.create.api.route":                "POST /api/staff/projects",
		"resources.projects.actions.create.api.readIdentifier.state": "none",
		"resources.projects.actions.edit.api.route":                  "PATCH /api/staff/projects/{key}",
		"resources.projects.actions.edit.api.input.state":            "dynamic",
		"resources.projects.actions.delete.api.route":                "DELETE /api/staff/projects/{key}",
		"resources.projects.actions.delete.api.input.state":          "none",
	}, facts)
	client.Do(writeRequest("POST", "/api/staff/projects", "")).AssertUnauthorized().AssertJSONPath("meta.outcome", "rejected")
	runWriteCases(t, client, func(user *projectUser, test writeCase, id, identifier string) (int, map[string]any, bool) {
		return sendWrite(t, client, user, test, id, identifier)
	})
}

func TestResourceToolWritesRunTheSameRegisteredActionsWithoutAPIWriteRoutes(t *testing.T) {
	client := newClient(t, filament.NewPanel("staff").Resources(writeProjects(filament.NewAPI().Delete(true).UpdateOnly("name", "budget").RecordOnly("name"))))
	if status := client.ActingAs(&projectUser{ID: 1}).Do(writeRequest("POST", "/api/staff/projects", `{"data":{"type":"projects","attributes":{"name":"Atlas"}}}`)).Status; status < 400 {
		t.Fatalf("got %d, want no create route", status)
	}
	runner := newToolRunner(client)
	checkedSchema := false
	runWriteCases(t, client, func(user *projectUser, test writeCase, id, identifier string) (int, map[string]any, bool) {
		if test.Method == "DELETE" {
			return sendWrite(t, client, user, test, id, identifier)
		}
		ctx := auth.WithUser(client.Context(), user)
		tools, err := agents.NewResourceTools().Resource("projects", "create", "update").Tools(ctx, "staff")
		if err != nil {
			t.Fatal(err)
		}
		name, status := "projects_create", http.StatusCreated
		arguments := map[string]any{"attributes": test.Attributes}
		if test.Method == "PATCH" {
			name, status = "projects_update", http.StatusOK
			arguments["key"] = id
		}
		if identifier != "" {
			arguments["meta"] = map[string]string{"readIdentifier": identifier}
		}
		if test.Method == "PATCH" && !checkedSchema {
			// The edit action requires a read identifier, as in its API request.
			checkedSchema = true
			schema := tools[slices.IndexFunc(tools, func(tool ai.Tool) bool { return tool.Spec().Name == name })].Spec().Schema.Raw
			meta := map[string]any{
				"type": "object", "additionalProperties": false, "required": []any{"readIdentifier"},
				"properties": map[string]any{"readIdentifier": map[string]any{"type": "string", "description": "`data.meta.readIdentifier` from your last read of the record."}},
			}
			if diff := gocmp.Diff(meta, schema["properties"].(map[string]any)["meta"]); diff != "" || !slices.Contains(schema["required"].([]any), any("meta")) {
				t.Errorf("got update meta (-want +got):\n%s, required %v", diff, schema["required"])
			}
		}
		document, rejected := runner.run(ctx, t, tools, name, arguments)
		if rejected {
			message := fmt.Sprint(document["error"])
			missing := identifier == "" && message == "$.meta: missing required field"

			return 0, document, strings.Contains(message, "$.attributes.") || missing
		}
		if problems, _ := document["errors"].([]any); len(problems) > 0 {
			status, _ = strconv.Atoi(problems[0].(map[string]any)["status"].(string))
		}

		return status, document, false
	})
}

type routedProject project

func (routedProject) TableName() string { return "projects" }

func (routedProject) RouteKeyName() string { return "name" }

func TestResourceAPIWritesReloadSavedRecordsByPrimaryKeyInsteadOfRouteKey(t *testing.T) {
	projects := filament.NewResource[routedProject]().Slug("projects").Attributes([]filament.HasAttribute{writeAttribute("name")}).
		Actions(actions.NewCreateAction(), actions.NewEditAction()).API(filament.NewAPI().Create(true).Update(true))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&projectUser{ID: 1})
	other := &project{Name: "Other"}
	if err := model.Create(client.Context(), other); err != nil {
		t.Fatal(err)
	}
	const path = "/api/staff/projects"
	name := strconv.FormatInt(other.ID, 10)
	created := client.Do(writeRequest("POST", path, `{"data":{"type":"projects","attributes":{"name":"`+name+`"}}}`)).
		AssertCreated().AssertJSONPath("data.attributes.name", name)
	id := created.JSON[map[string]any]()["data"].(map[string]any)["id"].(string)
	client.Do(writeRequest("PATCH", path+"/"+id, `{"data":{"type":"projects","id":"`+id+`","attributes":{"name":"Edited"}}}`)).
		AssertOK().AssertJSONPath("data.id", id).AssertJSONPath("data.attributes.name", "Edited")
	client.AssertDatabaseHas("projects", db.Values{"id": other.ID, "name": "Other"})
}

func TestResourceAPIWritesAuthorizeTheLockedRecordBeforeCheckingStaleReads(t *testing.T) {
	edit := actions.NewEditAction().AuthorizeUsing(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil || record == nil || record.Name != "Current" || !db.InTransaction(ctx) {
			t.Fatalf("got %+v, %v, want the current project in a transaction", record, err)
		}

		return auth.DenyAsNotFound()
	})
	projects := filament.NewResource[project]().Attributes([]filament.HasAttribute{writeAttribute("name")}).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) {
			t.Error("read the version of a denied record")

			return record.Name, nil
		}).Actions(edit).API(filament.NewAPI().Update(true))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Current"}); err != nil {
		t.Fatal(err)
	}
	const body = `{"data":{"type":"projects","id":"1","attributes":{"name":"Denied"}},"meta":{"readIdentifier":"stale"}}`
	client.Do(writeRequest("PATCH", "/api/staff/projects/1", body)).AssertNotFound().AssertJSONPath("meta.outcome", "rejected")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Current"})
}

func TestResourceAPIWritesRequireSeparateOptInsAndRegisteredBuiltInActions(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status")})
	if err := startupError(filament.NewPanel("invalid").Resources(projects.API(filament.NewAPI().Update(true)))); err == nil || !strings.Contains(err.Error(), "API writes") {
		t.Fatalf("got %v, want an error for the missing edit action", err)
	}
	projects.Actions(actions.NewCreateAction(), actions.NewEditAction(), actions.NewDeleteAction())
	reads := filament.NewPanel("reads").Resources(projects.API(filament.NewAPI()))
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), "ar")))
	})
	staff := filament.NewPanel("staff").APIMiddleware(locale).Resources(projects.API(func(api *filament.API) {
		api.Create(true).CreateOnly("name").Delete(true).Delete(false)
	}))
	projects.API(filament.NewAPI().Update(true).Delete(true))
	client := newClient(t, reads, staff).ActingAs(&projectUser{ID: 1})
	const body = `{"data":{"type":"projects","attributes":{"name":"Atlas","status":"open"}}}`
	client.Do(writeRequest("POST", "/api/reads/projects", body)).AssertMethodNotAllowed()
	client.Do(writeRequest("PATCH", "/api/staff/projects/1", body)).AssertMethodNotAllowed()
	client.Do(writeRequest("DELETE", "/api/staff/projects/1", "")).AssertMethodNotAllowed()
	client.Do(writeRequest("POST", "/api/staff/projects", body)).AssertStatus(422).
		AssertJSONPath("errors.0.source.pointer", "/data/attributes/status").AssertJSONPath("errors.0.detail", "بيانات إدخال الإجراء غير متوقعة.")
}

func TestResourceAPIWritesRejectMalformedDocumentsAndDistinguishUnconfirmedResults(t *testing.T) {
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("id"), filament.NewAttribute("name"), filament.NewAttribute("budget"),
		filament.NewAttributeGroup("hidden").Readable(false).Attributes(filament.NewAttributeFromAttribute(writeAttribute("status"))),
	}).Actions(actions.NewCreateAction().After(func(ctx *filament.Context) error {
		if ctx.Get("name") == "Reject" {
			return filament.ErrActionFailed
		}

		return db.AfterCommit(ctx, func(context.Context) error { return errors.New("connection lost") })
	}), actions.NewEditAction(), actions.NewDeleteAction().Before(func(*filament.Context) error {
		invalid := &web.InputError{}
		invalid.Fields.Add("name", "This project is still in use.")

		return invalid
	})).
		API(filament.NewAPI().Create(true).CreateOnly().WithoutCreateOnly().Update(true).UpdateOnly().Delete(true))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&projectUser{ID: 1})
	const path = "/api/staff/projects"
	for _, test := range []struct {
		method, body string
		status       int
	}{
		{"POST", `{"data":[{}]}`, 400},
		{"POST", `{"data":{"type":"projects","attributes":[]}}`, 400},
		{"POST", `{"data":{"type":"orders","attributes":{}}}`, 409},
		{"POST", `{"data":{"type":"projects","id":"1","attributes":{}}}`, 400},
		{"POST", `{"data":{"type":"projects","attributes":{},"relationships":{}}}`, 400},
		{"POST", `{"data":{"type":"projects","attributes":{}},"meta":{"readIdentifier":"1"}}`, 400},
		{"POST", `{"data":{"type":"projects","attributes":{}},"meta":{"requestId":"one"}}`, 400},
		{"PATCH", `{"data":{"type":"projects","attributes":{}}}`, 400},
		{"PATCH", `{"data":{"type":"projects","id":1,"attributes":{}}}`, 400},
		{"PATCH", `{"data":{"type":"projects","id":"2","attributes":{}}}`, 409},
		{"DELETE", `{"data":{}}`, 400},
		{"DELETE", `{"meta":{"input":{}}}`, 400},
	} {
		url := path
		if test.method != "POST" {
			url += "/1"
		}
		client.Do(writeRequest(test.method, url, test.body)).AssertStatus(test.status).AssertJSONPath("meta.outcome", "rejected")
	}
	for field, value := range map[string]any{"id": 1, "name": nil, "status": "missing", "budget": "1", "unknown": true} {
		body, err := json.Marshal(map[string]any{"data": map[string]any{"type": "projects", "attributes": map[string]any{field: value}}})
		if err != nil {
			t.Fatal(err)
		}
		client.Do(writeRequest("POST", path, string(body))).AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/attributes/"+field)
	}
	client.Do(writeRequest("POST", path, `{"data":{"type":"projects","attributes":{"name":"Reject"}}}`)).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
	client.Do(writeRequest("POST", path, `{"data":{"type":"projects","attributes":{"name":"Saved","status":"open"}}}`)).AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
	rows, err := model.Query[project]().Get(client.Context())
	if err != nil || len(rows) != 1 || rows[0].Name != "Saved" || rows[0].Status != "open" {
		t.Fatalf("got %+v, %v, want only the committed project", rows, err)
	}
	id := strconv.FormatInt(rows[0].ID, 10)
	client.Do(writeRequest("PATCH", path+"/"+id, `{"data":{"type":"projects","id":"`+id+`","attributes":{"name":"Blocked"}}}`)).AssertStatus(422)
	client.Do(writeRequest("DELETE", path+"/"+id, "")).AssertStatus(422).AssertJSONPath("errors.0.detail", "This project is still in use.").AssertJSONMissingPath("errors.0.source")
}

func TestResourceAPIWritesRecoverRetryableCreatesAndDeletesWithoutRepeatingHooks(t *testing.T) {
	creates, deletes := 0, 0
	allowed := true
	guard := func(_ context.Context, _ *project, _ filament.ActionRequest[map[string]any]) error {
		return auth.Allow(allowed)
	}
	create := actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(guard).Before(func(ctx *filament.Context) error {
		if ctx.Get("name") == "Reserved" {
			return filament.Halt("Reserved name.")
		}

		return nil
	}).Using(func(ctx *filament.Context, record *project) error {
		creates++
		if filament.ActionReceiptID(ctx) == "" {
			t.Fatal("missing provider key")
		}
		if record.Name == "Refused" {
			ctx.Failure("Name unavailable.")

			return nil
		}
		if record.Name == "Lost" {
			return errors.New("connection lost")
		}

		return model.Create(ctx, record)
	})
	remove := actions.NewDeleteAction().Retryable(true).AuthorizeResultUsing(guard).Before(func(*filament.Context) error {
		deletes++

		return nil
	})
	projects := filament.NewResource[project]().Attributes([]filament.HasAttribute{writeAttribute("name")}).Actions(create, remove).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) {
			if record.Name == "Unreadable" {
				return "", errors.New("version service unavailable")
			}

			return record.Name, nil
		}).
		API(filament.NewAPI().Create(true).Delete(true))
	panel := filament.NewPanel("staff").Resources(projects)
	client := newClient(t, panel).ActingAs(&projectUser{ID: 1})
	facts, err := panel.Inspect().Facts(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"resources.projects.actions.create.api.results.route": "GET /api/staff/projects/actions/create/results/{requestId}",
		"resources.projects.actions.delete.api.results.route": "GET /api/staff/projects/actions/delete/results/{requestId}",
	}, facts)
	const path = "/api/staff/projects"
	post := func(id, name string) *http.Request {
		return writeRequest("POST", path, `{"data":{"type":"projects","attributes":{"name":"`+name+`"}},"meta":{"requestId":"`+id+`"}}`)
	}
	client.Do(writeRequest("POST", path, `{"data":{"type":"projects","attributes":{"name":"Atlas"}}}`)).AssertStatus(400)
	client.Do(post("one", "")).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
	client.Get(path+"/actions/create/results/one").AssertOK().AssertJSONPath("meta.outcome", "failure")
	client.Do(post("halt", "Reserved")).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected").AssertJSONPath("errors.0.detail", "Reserved name.")
	client.Get(path+"/actions/create/results/halt").AssertOK().AssertJSONPath("meta.outcome", "failure")
	client.Do(post("halt", "Reserved")).AssertOK().AssertJSONPath("meta.outcome", "failure")
	client.Do(post("refused", "Refused")).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected").AssertJSONPath("errors.0.detail", "Name unavailable.")
	client.Get(path+"/actions/create/results/refused").AssertOK().AssertJSONPath("meta.outcome", "failure")
	client.Do(post("two", "Lost")).AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
	client.Do(post("two", "Lost")).AssertOK().AssertJSONPath("meta.outcome", "unknown")
	created := client.Do(post("three", "Atlas")).AssertCreated().AssertJSONPath("data.attributes.name", "Atlas")
	client.Do(post("three", "Atlas")).AssertOK().AssertJSONPath("meta.outcome", "success").AssertJSONMissingPath("data")
	client.Do(post("three", "Other")).AssertStatus(409)
	id := created.JSON[map[string]any]()["data"].(map[string]any)["id"].(string)
	for range 2 {
		client.Do(writeRequest("DELETE", path+"/"+id, `{"meta":{"requestId":"four"}}`)).AssertOK().AssertJSONPath("meta.outcome", "success")
	}
	client.Get(path+"/actions/delete/results/four").AssertOK().AssertJSONPath("meta.outcome", "success")
	client.Do(post("five", "Unreadable")).AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
	client.Get(path+"/actions/create/results/five").AssertOK().AssertJSONPath("meta.outcome", "success")
	client.Do(post("five", "Unreadable")).AssertOK().AssertJSONPath("meta.outcome", "success")
	client.AssertDatabaseHas("projects", db.Values{"name": "Unreadable"})

	// Reboot with the same database and guards but no new retryable writes.
	current := filament.NewPanel("staff").Resources(filament.NewResource[project]().Attributes([]filament.HasAttribute{writeAttribute("name")}).
		Actions(create.Retryable(false), remove.Retryable(false)).API(filament.NewAPI().Create(true).Delete(true)))
	restarted := newClient(t, current).WithContext(db.From(client.Context()).Context).ActingAs(&projectUser{ID: 1})
	facts, err = current.Inspect().Facts(restarted.Context())
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"resources.projects.actions.create.api.retries.state": "none",
		"resources.projects.actions.delete.api.retries.state": "none",
		"resources.projects.actions.create.api.results.route": "GET /api/staff/projects/actions/create/results/{requestId}",
		"resources.projects.actions.delete.api.results.route": "GET /api/staff/projects/actions/delete/results/{requestId}",
	}, facts)
	restarted.Do(post("three", "Atlas")).AssertBadRequest()
	restarted.Get(path+"/actions/create/results/three").AssertOK().AssertJSONPath("meta.outcome", "success")
	restarted.Get(path+"/actions/delete/results/four").AssertOK().AssertJSONPath("meta.outcome", "success")
	allowed = false
	restarted.Get(path + "/actions/create/results/three").AssertForbidden()
	client.Get(path + "/actions/create/results/three").AssertForbidden()
	client.Do(post("three", "Atlas")).AssertForbidden()
	client.Get(path + "/actions/delete/results/four").AssertForbidden()
	if creates != 4 || deletes != 1 {
		t.Fatalf("got %d create attempts and %d deletes, want 4 and 1", creates, deletes)
	}
}

func TestResourceAPIWritesOnlySettleConfirmedRetryableDeleteFailures(t *testing.T) {
	guard := func(context.Context, *project, filament.ActionRequest[map[string]any]) error { return nil }
	remove := actions.NewDeleteAction().Retryable(true).AuthorizeResultUsing(guard).Using(func(ctx *filament.Context, record *project) error {
		if err := model.Update(ctx, record, db.Values{"active": false}); err != nil {
			return err
		}
		switch record.Status {
		case "refused":
			return filament.ErrActionFailed
		case "reported":
			ctx.Failure("Project in use.")
		case "query":
			return model.Create(ctx, &persistedNote{ArticleID: 99})
		case "joined":
			return errors.Join(filament.ErrActionFailed, errors.New("rollback failed"))
		case "late":
			return db.AfterCommit(ctx, func(context.Context) error { return filament.ErrActionFailed })
		}

		return nil
	})
	projects := filament.NewResource[project]().Attributes([]filament.HasAttribute{writeAttribute("name")}).Actions(remove).API(filament.NewAPI().Delete(true))
	client := newClient(t, filament.NewPanel("staff").Resources(projects)).ActingAs(&projectUser{ID: 1})
	const path = "/api/staff/projects"
	for _, test := range []struct{ id, message, outcome string }{
		{"refused", deleteActionExample(t).Failure, "failure"},
		{"reported", "Project in use.", "failure"},
		{"query", "", "unknown"},
		{"joined", "", "unknown"},
		{"late", "", "unknown"},
	} {
		record := &project{Status: test.id, Active: true}
		if err := model.Create(client.Context(), record); err != nil {
			t.Fatal(err)
		}
		url := path + "/" + strconv.FormatInt(record.ID, 10)
		body := `{"meta":{"requestId":"` + test.id + `"}}`
		response := client.Do(writeRequest("DELETE", url, body))
		if test.outcome == "failure" {
			response.AssertStatus(422).AssertJSONPath("meta.outcome", "rejected").AssertJSONPath("errors.0.detail", test.message)
		} else {
			response.AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
		}
		client.Get(path+"/actions/delete/results/"+test.id).AssertOK().AssertJSONPath("meta.outcome", test.outcome)
		client.Do(writeRequest("DELETE", url, body)).AssertOK().AssertJSONPath("meta.outcome", test.outcome)
		client.AssertDatabaseHas("projects", db.Values{"id": record.ID, "active": test.id != "late"})
	}
}

func TestResourceAPIWritesDistinguishBuiltInConstraintRefusalsFromHookErrors(t *testing.T) {
	remove := actions.NewDeleteAction().Retryable(true).AuthorizeResultUsing(func(context.Context, *persistedArticle, filament.ActionRequest[map[string]any]) error {
		return nil
	}).After(func(ctx *filament.Context) error {
		return model.Create(ctx, &persistedNote{ArticleID: 99})
	})
	create := actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(func(context.Context, *persistedNote, filament.ActionRequest[map[string]any]) error {
		return nil
	}).Before(func(ctx *filament.Context) error {
		if ctx.Get("body") == "Before" {
			return model.Create(ctx, &persistedNote{ArticleID: 99})
		}

		return nil
	})
	articles := filament.NewResource[persistedArticle]().Slug("articles").Attributes([]filament.ResourceAttribute{filament.NewAttribute("title")}).
		Actions(remove).API(filament.NewAPI().Delete(true))
	notes := filament.NewResource[persistedNote]().Slug("notes").Attributes([]filament.ResourceAttribute{filament.NewAttribute("article_id"), filament.NewAttribute("body")}).
		Actions(create).API(filament.NewAPI().Create(true))
	client := newClient(t, filament.NewPanel("staff").Resources(articles, notes)).ActingAs(&projectUser{ID: 1})
	for _, id := range []int64{1, 2} {
		if err := model.Create(client.Context(), &persistedArticle{ID: id}); err != nil {
			t.Fatal(err)
		}
	}
	if err := model.Create(client.Context(), &persistedNote{ArticleID: 1}); err != nil {
		t.Fatal(err)
	}
	const articlePath, notePath = "/api/staff/articles", "/api/staff/notes"
	client.Do(writeRequest("DELETE", articlePath+"/1", `{"meta":{"requestId":"blocked"}}`)).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
	client.Get(articlePath+"/actions/delete/results/blocked").AssertOK().AssertJSONPath("meta.outcome", "failure")
	client.Do(writeRequest("DELETE", articlePath+"/2", `{"meta":{"requestId":"after"}}`)).AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
	client.Get(articlePath+"/actions/delete/results/after").AssertOK().AssertJSONPath("meta.outcome", "unknown")
	client.Do(writeRequest("POST", notePath, `{"data":{"type":"notes","attributes":{"article_id":99}},"meta":{"requestId":"missing"}}`)).AssertStatus(422).AssertJSONPath("meta.outcome", "rejected")
	client.Get(notePath+"/actions/create/results/missing").AssertOK().AssertJSONPath("meta.outcome", "failure")
	client.Do(writeRequest("POST", notePath, `{"data":{"type":"notes","attributes":{"body":"Before","article_id":1}},"meta":{"requestId":"before"}}`)).AssertInternalServerError().AssertJSONPath("meta.outcome", "unknown")
	client.Get(notePath+"/actions/create/results/before").AssertOK().AssertJSONPath("meta.outcome", "unknown")
	client.AssertDatabaseCount("persisted_articles", 2).AssertDatabaseCount("persisted_notes", 1)
}

func TestResourceAPIWritesRespectTenantOwnershipAndCurrentRecordAccess(t *testing.T) {
	projects := filament.NewResource[tenantProject]().Slug("projects").Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("name"), filament.NewAttribute("organization_id"),
	}).Actions(actions.NewCreateAction(), actions.NewEditAction(), actions.NewDeleteAction()).
		API(filament.NewAPI().Create(true).Update(true).UpdateOnly().WithoutUpdateOnly().Delete(true))
	hooks := 0
	before := func(*filament.Context) error {
		hooks++

		return nil
	}
	shared := filament.NewResource[tenantProject]().Slug("shared").ScopeToTenant(false).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		ReadIdentifierUsing(func(_ context.Context, record *tenantProject) (string, error) { return record.Name, nil }).
		Actions(actions.NewEditAction().Before(before), actions.NewDeleteAction().Before(before)).API(filament.NewAPI().Update(true).Delete(true))
	panel := filament.NewPanel("staff").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects, shared)
	unscoped := filament.NewPanel("catalogue").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(shared)
	client := newClient(t, panel, unscoped)
	seedTenants(t, client)
	member := client.ActingAs(&tenantMember{ID: 1, Memberships: []int64{1, 2}})
	const north = "/api/staff/north/projects"
	const south = "/api/staff/south/projects"
	const create = `{"data":{"type":"projects","attributes":{"name":"Local"}}}`
	member.Do(writeRequest("POST", "/api/staff/west/projects", create)).AssertNotFound()
	member.Do(writeRequest("POST", north, `{"data":{"type":"projects","attributes":{"organization_id":2}}}`)).AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/attributes/organization_id")
	created := member.Do(writeRequest("POST", north, create)).AssertCreated().AssertJSONPath("data.attributes.organization_id", 1)
	id := created.JSON[map[string]any]()["data"].(map[string]any)["id"].(string)
	patch := `{"data":{"type":"projects","id":"` + id + `","attributes":{"name":"Edited"}}}`
	member.Do(writeRequest("PATCH", south+"/"+id, patch)).AssertNotFound()
	member.Do(writeRequest("DELETE", south+"/"+id, "")).AssertNotFound()
	sharedPath := "/api/staff/south/shared/" + id
	sharedPatch := `{"data":{"type":"shared","id":"` + id + `","attributes":{"name":"Shared"}}}`
	member.Get(sharedPath).AssertOK().AssertJSONPath("data.attributes.name", "Local")
	member.Do(writeRequest("PATCH", sharedPath, sharedPatch)).AssertNotFound()
	member.Do(writeRequest("DELETE", sharedPath, `{"meta":{"readIdentifier":"stale"}}`)).AssertNotFound()
	member.Do(writeRequest("DELETE", sharedPath, "")).AssertNotFound()
	if hooks != 0 {
		t.Fatalf("got %d hooks, want none for another tenant's record", hooks)
	}
	member.Get(north+"/"+id).AssertOK().AssertJSONPath("data.attributes.name", "Local")
	member.Do(writeRequest("PATCH", "/api/catalogue/south/shared/"+id, sharedPatch)).AssertOK().AssertJSONPath("data.attributes.name", "Shared")
	member.Do(writeRequest("PATCH", north+"/"+id, patch)).AssertOK().AssertJSONPath("data.attributes.name", "Edited")
	member.Do(writeRequest("DELETE", north+"/"+id, `{"meta":{}}`)).AssertOK().AssertJSONPath("meta.outcome", "success")
}

func TestResourceAPIWritesProtectBothResourceAndPanelTenantColumns(t *testing.T) {
	projects := filament.NewResource[tenantProject]().Slug("projects").TenantOwnershipRelationshipName("Sponsor").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("organization_id"), filament.NewAttribute("sponsor_id")}).
		Actions(actions.NewCreateAction(), actions.NewEditAction()).API(filament.NewAPI().Create(true).Update(true))
	panel := filament.NewPanel("staff").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 1, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	if err := model.Create(client.Context(), &tenantProject{ID: 11, OrganizationID: 1, SponsorID: 1}); err != nil {
		t.Fatal(err)
	}
	const path = "/api/staff/north/projects"
	for _, column := range []string{"organization_id", "sponsor_id"} {
		client.Do(writeRequest("POST", path, `{"data":{"type":"projects","attributes":{"`+column+`":2}}}`)).
			AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/attributes/"+column)
		client.Do(writeRequest("PATCH", path+"/11", `{"data":{"type":"projects","id":"11","attributes":{"`+column+`":2}}}`)).
			AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/data/attributes/"+column)
	}
	client.AssertDatabaseCount("tenant_projects", 1).AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "organization_id": 1, "sponsor_id": 1})
}

func TestResourceToolNamesMustBeUniqueAndNamedListsMustBeToolNames(t *testing.T) {
	lists := map[string]*filament.RecordList{"create": filament.NewRecordList(), "open orders": filament.NewRecordList()}
	orders := writeProjects(filament.NewAPI().Enabled(false).Lists("create")).Slug("orders").Lists(lists)
	unnamed := writeProjects(filament.NewAPI().Enabled(false).Lists("open orders")).Slug("orders").Lists(lists)
	client := newClient(t,
		filament.NewPanel("staff").Resources(orders, writeProjects(filament.NewAPI().Enabled(false)).Slug("orders_list")),
		filament.NewPanel("sales").Resources(unnamed),
	)
	ctx := auth.WithUser(client.Context(), &projectUser{ID: 1})
	// The list `create` on `orders` and the create tool on `orders_list` are both `orders_list_create`.
	if _, err := agents.NewResourceTools().Resource("orders", "list").Resource("orders_list", "create").Tools(ctx, "staff"); err == nil || !strings.Contains(err.Error(), `"orders_list_create"`) {
		t.Errorf("got %v, want a duplicate tool name error", err)
	}
	if _, err := agents.NewResourceTools().Resource("orders", "list").Tools(ctx, "sales"); err == nil || !strings.Contains(err.Error(), `"open orders"`) {
		t.Errorf("got %v, want an invalid list name error", err)
	}
}

func TestResourceToolsReachTheProviderAsNonStrictToolsWithTheirOwnSchema(t *testing.T) {
	var requests []map[string]any
	// A local stand-in for the OpenAI Responses API, so the SDK encodes the tools as it would for OpenAI.
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var request map[string]any
		if err := json.NewDecoder(r.Body).Decode(&request); err != nil {
			t.Error(err)
		}
		requests = append(requests, request)
		// The model leaves out every optional argument and attribute, which strict mode wouldn't allow.
		call := func(name, arguments string) []any {
			return []any{map[string]any{"type": "function_call", "call_id": name, "name": name, "arguments": arguments}}
		}
		var output []any
		switch len(requests) {
		case 1:
			output = call("projects_read", `{"key":"1"}`)
		case 2:
			read := map[string]any{}
			if results := toolOutputs(request); len(results) == 1 {
				_ = json.Unmarshal([]byte(results[0]), &read)
			}
			identifier, _ := factAt(read, "data.meta.readIdentifier").(string)
			output = call("projects_update", `{"key":"1","attributes":{"name":"Orion"},"meta":{"readIdentifier":"`+identifier+`"}}`)
		default:
			output = []any{map[string]any{"type": "message", "content": []any{map[string]any{"type": "output_text", "text": "Done."}}}}
		}
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{"id": "response", "status": "completed", "output": output})
	}))
	defer server.Close()
	t.Setenv("OPENAI_URL", server.URL)
	client := newClient(t, filament.NewPanel("staff").Resources(writeProjects(filament.NewAPI().Enabled(false))))
	if err := db.Table("projects").Insert(client.Context(), db.Values{"id": 1, "organization_id": 0, "active": true, "name": "Atlas", "status": "open", "budget": 13}); err != nil {
		t.Fatal(err)
	}
	ctx := auth.WithUser(client.Context(), &projectUser{ID: 1, Editor: true})
	tools, err := agents.NewResourceTools().Resource("projects", "read", "list", "update").Tools(ctx, "staff")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := ai.Agent("resource-tools").Provider(ai.OpenAI("test")).MaxSteps(3).Tools(tools...).Prompt("Rename the project.").Run(ctx); err != nil {
		t.Fatal(err)
	}
	if len(requests) != 3 {
		t.Fatalf("got %d provider requests, want 3", len(requests))
	}

	encoded, _ := requests[0]["tools"].([]any)
	if len(encoded) != len(tools) {
		t.Fatalf("got tools %v, want %d", encoded, len(tools))
	}
	for index, tool := range tools {
		want, err := json.Marshal(map[string]any{"type": "function", "name": tool.Spec().Name, "description": tool.Spec().Description, "parameters": tool.Spec().Schema.Raw, "strict": false})
		if err != nil {
			t.Fatal(err)
		}
		var expected map[string]any
		if err := json.Unmarshal(want, &expected); err != nil {
			t.Fatal(err)
		}
		if diff := gocmp.Diff(expected, encoded[index]); diff != "" {
			t.Errorf("%s (-want +sent):\n%s", tool.Spec().Name, diff)
		}
	}

	// The update changed only the attribute the model sent.
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Orion", "status": "open", "budget": 13})
	if results := toolOutputs(requests[2]); len(results) != 2 || !strings.Contains(results[1], `"outcome":"success"`) {
		t.Errorf("got tool results %q, want the update's successful document", results)
	}
}

// toolOutputs returns the tool results in a Responses API request, in order.
func toolOutputs(request map[string]any) []string {
	input, _ := request["input"].([]any)
	var outputs []string
	for _, item := range input {
		if item, _ := item.(map[string]any); item["type"] == "function_call_output" {
			output, _ := item["output"].(string)
			outputs = append(outputs, output)
		}
	}

	return outputs
}
