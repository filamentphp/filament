package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"os"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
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

func TestResourceAPIWritesRunRegisteredActionsWithAttributeAccessAndRules(t *testing.T) {
	fixture, err := os.ReadFile("../../conformance/api-writes.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct {
		Method, Identifier, Pointer, Saved string
		Status                             int
		Denied, General                    bool
		Attributes                         map[string]any
	}
	if err := json.Unmarshal(fixture, &cases); err != nil {
		t.Fatal(err)
	}
	projects := filament.NewResource[project]().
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
		API(filament.NewAPI().Create(true).Update(true).UpdateOnly("name", "budget").Delete(true).RecordOnly("name"))
	panel := filament.NewPanel("staff").Resources(projects)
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
	const path = "/api/staff/projects"
	client.Do(writeRequest("POST", path, "")).AssertUnauthorized().AssertJSONPath("meta.outcome", "rejected")
	var saved, id, original, current string
	for _, test := range cases {
		actor := client.ActingAs(&projectUser{ID: 1, Editor: !test.Denied})
		url := path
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
			switch test.Identifier {
			case "current":
				document["meta"] = map[string]string{"readIdentifier": current}
			case "original":
				document["meta"] = map[string]string{"readIdentifier": original}
			}
			body, err = json.Marshal(document)
			if err != nil {
				t.Fatal(err)
			}
		}
		response := actor.Do(writeRequest(test.Method, url, string(body))).AssertStatus(test.Status)
		if test.Status < 300 {
			response.AssertJSONPath("meta.outcome", "success")
		} else {
			response.AssertJSONPath("meta.outcome", "rejected")
		}
		if test.Pointer != "" {
			response.AssertJSONPath("errors.0.source.pointer", test.Pointer)
		}
		if test.General {
			response.AssertJSONPath("errors.0.detail", "Reserved name.").AssertJSONMissingPath("errors.0.source")
		}
		if test.Saved != "" {
			saved = test.Saved
			response.AssertJSONPath("data.type", "projects").AssertJSONPath("data.attributes", map[string]any{"name": saved})
			record := response.JSON[struct {
				Data struct {
					ID   string            `json:"id"`
					Meta map[string]string `json:"meta"`
				} `json:"data"`
			}]().Data
			id, current = record.ID, record.Meta["readIdentifier"]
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
			t.Fatalf("after %s %s: got %+v, want %q with open status and budget 13, or no rows for an empty name", test.Method, body, rows, saved)
		}
	}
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
