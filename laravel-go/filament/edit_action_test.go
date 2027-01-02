package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/webtest"
)

func editActionBaseline(t *testing.T, response *webtest.Response) string {
	t.Helper()
	var baseline string
	response.AssertOK().AssertJSONPathWhere("result.schema.0.props.editBaseline", func(value string) bool {
		baseline = value
		return value != ""
	})

	return baseline
}

func saveEditAction(key, baseline string, state map[string]any) map[string]any {
	request := call("form", "submit", map[string]any{}, state)
	request["editBaseline"] = baseline

	return call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
}

func TestSavingAFormComponentRetriesConflictsThroughTheEditActionWithOnlySelectedData(t *testing.T) {
	var received []map[string]any
	edit := actions.NewEditAction().Schema(filament.NewSchema(
		schemas.NewSection("Details").Key("details").Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
			Footer([]filament.Component{actions.NewAction("save").SaveFormComponentOnly("details").SuccessNotificationTitle("Saved details")}),
		forms.NewTextInput("status").Required(true),
	)).SuccessRedirectURL("/all-saved").MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		received = append(received, data)

		return map[string]any{"name": strings.ToUpper(data["name"].(string))}, nil
	})
	projects := filament.NewResource[project]().Actions(edit)
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	record := project{ID: 1, Name: "Atlas", Status: "Private"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	open := call("headerActions.edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	nested := call("form.details.footer.save", "action", map[string]any{}, map[string]any{"name": "Meridian", "status": ""})
	nested["editBaseline"] = editActionBaseline(t, client.PostJSON(path, open))
	if err := model.Update(client.Context(), &record, db.Values{"name": "Other"}); err != nil {
		t.Fatal(err)
	}
	request := call("headerActions.edit", "surface", map[string]any{"surface": "modal", "key": "modal", "request": nested}, nil)
	conflict := client.PostJSON(path, request).AssertOK().AssertJSONPath("result.conflict.fields.0.saved", "Other").AssertJSONMissingPath("result.savedPaths")
	fields := conflict.JSON[struct {
		Result methodConflict `json:"result"`
	}]().Result.Conflict.Fields
	nested["resolutions"] = map[string]any{"name": map[string]any{"choice": "draft", "token": fields[0]["token"]}}
	client.PostJSON(path, request).AssertOK().AssertJSONPath("result.savedPaths", []string{"name"}).
		AssertJSONPath("result.state.name", "MERIDIAN").AssertJSONMissingPath("result.submitted").AssertJSONMissingPath("result.completion").
		AssertJSONMissingPath("result.actionSuccess").AssertJSONMissingPath("notifications")
	assertJSONEqual(t, received, []map[string]any{{"name": "Meridian"}})
	client.AssertDatabaseHas("projects", db.Values{"name": "MERIDIAN", "status": "Private"})
}

func TestEditActionRejectsApprovalAtRegistration(t *testing.T) {
	edit := actions.NewEditAction().RequiresApproval(actions.NewApproval())
	defer func() {
		if recovered := recover(); recovered != "filament: edit actions cannot use RequiresApproval" {
			t.Fatalf("got %v, want an unsupported edit approval error", recovered)
		}
	}()
	filament.NewResource[project]().Actions(edit)
}

// brokenProject runs a query the database rejects when its name changes to
// Broken, so that update fails for a reason other than its data.
type brokenProject project

var _ model.UpdatingHook = (*brokenProject)(nil)

func (brokenProject) TableName() string { return "projects" }

func (p *brokenProject) Updating(ctx context.Context, values db.Values) error {
	if values["name"] != "Broken" {
		return nil
	}
	_, err := db.Exec(ctx, "update missing_projects set name = 'Broken'")

	return err
}

func TestEditActionChecksAccessAndOnlyConfirmsCommittedChanges(t *testing.T) {
	// MySQL commits the test transaction at the unique index's DDL.
	t.Setenv("DATABASE_URL", "sqlite::memory:")
	data, err := os.ReadFile("../../conformance/edit-action.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		Label, Heading, Submit, Notification, Failure, Initial string
		Denied, Deleted                                        int
		Cases                                                  []struct {
			Name, Outcome, Message, Concurrent, Stored string
			Debug, Reported                            bool
		}
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	edit := actions.NewEditAction().Modal(schemas.NewModal().Lazy(false)).Before(func(ctx *filament.Context) error {
		if ctx.String("name") == "Paused" {
			return filament.Halt("Check your plan.")
		}

		return nil
	}).After(func(ctx *filament.Context) error {
		record, err := ctx.Subject[brokenProject]()
		if err != nil || record == nil || record.Name != ctx.String("name") || !db.InTransaction(ctx) {
			t.Fatalf("got %+v, %v, want the updated project in a transaction", record, err)
		}
		if record.Name == "Rollback" {
			return filament.ErrActionFailed
		}

		return nil
	})
	projects := filament.NewResource[brokenProject]().Actions(edit).RecordTitleAttribute("name").
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true)))
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	stale := brokenProject{ID: 1, Name: "Stale"}
	button.Subject(filament.NewSubject[brokenProject]().ResolveUsing(func(*filament.Context) (*brokenProject, error) { return &stale, nil }))
	page := filament.NewPage("edit").Content(filament.NewSchema(button))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 7})
	stored := example.Initial
	if err := model.Create(client.Context(), &brokenProject{ID: 1, Name: stored, Status: "Private"}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Exec(client.Context(), "create unique index projects_name on projects (name)"); err != nil {
		t.Fatal(err)
	}
	taken := brokenProject{ID: 2, Name: "Taken", Status: "Private"}
	if err := model.Create(client.Context(), &taken); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.label", example.Label).
		AssertProp("page.schema.0.surfaces.modal.props.heading", example.Heading).
		AssertProp("page.schema.0.surfaces.modal.props.submitActionLabel", example.Submit).
		AssertPropMissing("page.schema.0.surfaces.modal.content.schema").
		AssertPropMissing("page.schema.0.props.successNotificationTitle")
	client.PostJSON(methodsURL, call("edit", "action", nil, nil)).AssertNotFound()
	open := call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	for _, test := range example.Cases {
		config.From(client.Context()).App.Debug = test.Debug
		baseline := editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().
			AssertJSONPath("result.heading", "Edit "+stored).AssertJSONPath("result.schema.0.props.state.name", stored).
			AssertJSONMissingPath("result.schema.0.props.state.status").AssertJSONCount("result.schema.1.schema", 2).
			AssertJSONPath("result.schema.1.schema.0.key", "footer.submit").
			AssertJSONPath("result.schema.1.schema.0.props.submit", true).
			AssertJSONPath("result.schema.1.schema.0.props.modalLabel", "submit").
			AssertJSONPath("result.schema.1.schema.1.key", "footer.cancel"))
		if test.Concurrent != "" {
			if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"name": test.Concurrent}); err != nil {
				t.Fatal(err)
			}
		}
		response := client.PostJSON(methodsURL, saveEditAction("edit", baseline, map[string]any{"name": test.Name, "status": "forged"}))
		if test.Outcome == "error" {
			response.AssertServerError()
		} else {
			response.AssertOK()
		}
		if want := map[bool]int{true: 1}[test.Reported]; len(response.Reported) != want {
			t.Errorf("%s (debug %t): got %d reported errors, want %d: %v", test.Name, test.Debug, len(response.Reported), want, response.Reported)
		}
		switch test.Outcome {
		case "validation":
			response.AssertJSONPathWhere("result.errors.name", func(message string) bool { return message != "" })
		case "halt":
			response.AssertJSONPath("result.outcome", test.Outcome).AssertJSONPath("result.message", test.Message)
		case "failure":
			response.AssertJSONPath("result.outcome", test.Outcome).AssertJSONPath("result.message", example.Failure)
		case "success":
			response.AssertJSONCount("notifications", 1).AssertJSONPath("notifications.0.title", example.Notification).
				AssertJSONPath("result.result", nil).AssertJSONPath("result.completion.close", true).
				AssertJSONCount("result.submitted.state", 0).AssertJSONMissingPath("result.actionSuccess.redirectUrl")
		case "conflict":
			response.AssertJSONPath("result.conflict.fields.0.saved", test.Concurrent)
		case "error":
		default:
			t.Fatalf("unexpected case %+v", test)
		}
		if test.Outcome != "success" && test.Outcome != "error" {
			response.AssertJSONMissingPath("result.actionSuccess").AssertJSONMissingPath("result.submitted").AssertJSONMissingPath("notifications")
		}
		stored = test.Stored
		client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": stored, "status": "Private"})
	}
	if err := model.Delete(client.Context(), &taken); err != nil {
		t.Fatal(err)
	}
	baseline := editActionBaseline(t, client.PostJSON(methodsURL, open))
	save := saveEditAction("edit", baseline, map[string]any{"name": "Denied"})
	projects.AuthorizeEditUsing(func(context.Context, *brokenProject) error { return auth.Deny("Read only") })
	client.PostJSON(methodsURL, save).AssertStatus(example.Denied)
	client.PostJSON(methodsURL, open).AssertStatus(example.Denied)
	client.AssertDatabaseHas("projects", db.Values{"name": stored})
	projects.AuthorizeEditUsing(func(context.Context, *brokenProject) error { return nil })
	if err := model.Delete(client.Context(), &brokenProject{ID: 1}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, save).AssertStatus(example.Deleted)
	client.PostJSON(methodsURL, open).AssertStatus(example.Deleted)
	client.AssertDatabaseCount("projects", 0)
	if stale.Name != "Stale" {
		t.Fatal("the action changed the original subject")
	}
}

func TestEditActionUsesMappedDataAndCustomizesTheWriteAndFeedback(t *testing.T) {
	var calls []string
	hook := func(name string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			calls = append(calls, name+":"+ctx.String("name"))
			return nil
		}
	}
	edit := actions.NewEditAction().Key("rename").Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		BeforeFormFilled(hook("beforeFill")).AfterFormFilled(hook("afterFill")).
		BeforeFormValidated(hook("beforeValidate")).AfterFormValidated(hook("afterValidate")).
		MutateRecordDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
			record, err := ctx.Subject[project]()
			if err != nil || len(data) != 1 || data["name"] != record.Name {
				t.Fatalf("got %+v, %v, want just the mapped name", data, err)
			}
			data["name"] = record.Status + ": " + record.Name

			return data, nil
		}).MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["name"] = strings.ToUpper(data["name"].(string))
		data["active"] = true

		return data, nil
	}).Before(hook("before")).Using(func(ctx *filament.Context, record *project) error {
		calls = append(calls, "using:"+record.Name)
		record.Name += "!"

		return model.Save(ctx, record)
	}).After(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		calls = append(calls, "after:"+record.Name)

		return err
	}).SuccessNotification(func(ctx *filament.Context) (*filament.Notification, error) {
		if db.InTransaction(ctx) {
			t.Fatal("notification evaluated before commit")
		}
		record, err := ctx.Subject[project]()

		return filament.NewNotification().Title("Updated " + record.Name), err
	}).SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
		record, err := ctx.Subject[project]()
		return "/projects/" + record.Name, err
	})
	projects := filament.NewResource[project]().Actions(edit).Table(tables.NewTable().Columns(tables.NewTextColumn("status"))).
		AuthorizeEditUsing(func(_ context.Context, record *project) error { return auth.Allow(!record.Active) })
	button, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "North"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	const key = "headerActions.rename"
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	baseline := editActionBaseline(t, client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "North: Atlas"))
	client.PostJSON(path, saveEditAction(key, baseline, map[string]any{"name": "New"})).AssertOK().
		AssertJSONPath("result.actionSuccess.redirectUrl", "/projects/NEW!").AssertJSONPath("notifications.0.title", "Updated NEW!")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "NEW!", "active": true})
	client.PostJSON(path, open).AssertNotFound()
	assertJSONEqual(t, calls, []string{"beforeFill:", "afterFill:North: Atlas", "beforeValidate:New", "afterValidate:New", "before:NEW", "using:NEW", "after:NEW!"})
}

func TestEditActionValidatesDirectUpdatesAndChecksReadIdentifiers(t *testing.T) {
	edit := actions.NewEditAction()
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(edit)
	client := newClient(t).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	if err := model.Create(ctx, &project{ID: 1, Name: "Atlas", Status: "draft"}); err != nil {
		t.Fatal(err)
	}
	if _, err := edit.RunEdit(ctx, projects, 1, map[string]any{"name": ""}); err == nil {
		t.Fatal("empty name passed validation")
	}
	data := map[string]any{"name": "Changed", "status": "forged"}
	if _, err := edit.RunEditWithReadIdentifier(ctx, projects, 1, data, "stale"); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want stale read rejection", err)
	}
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	restricted := filament.NewResource[project]().Actions(edit).ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
		return query.WhereEq("active", true)
	})
	if _, err := button.RunEdit(ctx, restricted, 1, data); err == nil {
		t.Fatal("ran another resource's placement against a restricted resource")
	}
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Atlas"})
	record, err := edit.RunEdit(ctx, projects, 1, data)
	if err != nil || record.Name != "Changed" || record.Status != "draft" {
		t.Fatalf("got %+v, %v, want only the name changed", record, err)
	}
	denied := auth.Deny("Read only")
	projects.AuthorizeEditUsing(func(context.Context, *project) error { return denied })
	if _, err := edit.RunEdit(ctx, projects, 1, data); !errors.Is(err, denied) {
		t.Fatalf("got %v, want the original denial", err)
	}
}

func TestEditActionKeepsFixedFillOverridesOnTheServerAndBindsExpressionsInTheBrowser(t *testing.T) {
	edit := actions.NewEditAction().MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		t.Fatal("mutated mapped data despite a FillForm override")

		return data, nil
	}).FillForm(map[string]any{"name": "Override", "status": filament.State("status")})
	projects := filament.NewResource[project]().Actions(edit).Form(filament.NewSchema(forms.NewTextInput("name"), forms.NewTextInput("status")))
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 1}, nil }))
	owner := schemas.NewSection("Defaults").StatePath("defaults").Schema(filament.NewSchema(forms.NewTextInput("status"), button))
	client := newPage(t, forms.NewForm("settings").Schema(filament.NewSchema(owner))).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "draft"}); err != nil {
		t.Fatal(err)
	}
	open := call("settings.edit", "prepareSurface", map[string]any{"surface": "modal"}, map[string]any{"defaults.status": "published"})
	baseline := editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Override").
		AssertJSONMissingPath("result.fill.form.name").AssertJSONPath("result.fill.form.status.state", "defaults.status"))
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"name": "Elsewhere"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, saveEditAction("settings.edit", baseline, map[string]any{"name": "Override", "status": "published"})).
		AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("projects", db.Values{"name": "Elsewhere", "status": "published"})
}

func TestEditActionFillsDottedPathsAndLiteralOperandsOnStandaloneAndDirectEdits(t *testing.T) {
	edit := actions.NewEditAction().FillForm(map[string]any{"details.name": "Override", "details.status": filament.Value("published")})
	details := schemas.NewSection("Details").StatePath("details").Schema(filament.NewSchema(
		forms.NewTextInput("name"), forms.NewTextInput("status").Disabled(true).SubmittedWhenDisabled(true),
	))
	projects := filament.NewResource[project]().Actions(edit).Form(filament.NewSchema(details))
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 1}, nil }))
	client := newPage(t, button.GetForm()).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "draft"}); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"details.name": "Override", "details.status": "published"})
	if _, err := edit.RunEdit(client.Context(), projects, 1, map[string]any{"details.name": "Renamed", "details.status": "forged"}); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Renamed", "status": "published"})
}

func TestEditActionRestrictsReadsAndWritesAndMergesDisjointEdits(t *testing.T) {
	projects := filament.NewResource[project]().RecordTitleAttribute("status").
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("name"), filament.NewAttribute("status").Readable(false),
			filament.NewAttribute("organization_id"), filament.NewAttribute("active"),
			filament.NewAttribute("budget").AuthorizeView(func(ctx *filament.Context) error {
				record, err := ctx.Subject[project]()
				if err != nil {
					return err
				}

				return auth.Allow(record != nil && record.ID == 2)
			}),
		}).Form(filament.NewSchema(forms.NewTextInput("name"), forms.NewTextInput("status"),
		forms.NewTextInput("organization_id").Integer(), forms.NewTextInput("budget").Integer(), forms.NewToggle("active"))).
		Actions(actions.NewEditAction().WithoutSuccessNotificationTitle())
	button, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	for _, id := range []int64{1, 2} {
		if err := model.Create(client.Context(), &project{ID: id, Name: "Atlas", Status: "Private", OrganizationID: 8, Budget: 123}); err != nil {
			t.Fatal(err)
		}
	}
	const key = "headerActions.edit"
	const path = "/admin/projects/1"
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	baseline := editActionBaseline(t, client.PostJSON(path, open).AssertOK().AssertJSONPath("result.heading", "Edit Project").
		AssertJSONPath("result.schema.0.props.state.status", "").AssertJSONPath("result.schema.0.props.state.organization_id", nil).
		AssertJSONPath("result.schema.0.props.state.budget", nil))
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"active": true}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"name": "Beacon", "status": "forged", "budget": 42, "organization_id": 7, "active": false}
	client.PostJSON(path, saveEditAction(key, "", state)).AssertOK().AssertJSONPath("result.conflict.reason", "reload")
	client.PostJSON(path, saveEditAction(key, baseline, state)).AssertOK().AssertJSONPath("result.completion.close", true).AssertJSONMissingPath("notifications")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Beacon", "active": true, "status": "Private", "budget": 123, "organization_id": 8})
	client.PostJSON("/admin/projects/2", open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Atlas").AssertJSONPath("result.schema.0.props.state.budget", 123)
	projects.AuthorizeRecordUsing(func(context.Context, *project) error { return auth.Allow(false) })
	client.PostJSON(path, open).AssertNotFound()
	client.PostJSON(path, saveEditAction(key, baseline, state)).AssertNotFound()
	projects.AuthorizeRecordUsing(func(context.Context, *project) error { return nil }).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
			return query.WhereEq("id", 2)
		})
	client.PostJSON(path, open).AssertNotFound()
	client.PostJSON(path, saveEditAction(key, baseline, state)).AssertNotFound()
}

func TestEditActionChecksTheForeignKeyOfAnAliasedSelect(t *testing.T) {
	post := choicePost{ID: 1, Title: "Original", AuthorID: new(int64(1))}
	cases, _, tags := relationshipSelects(t)
	writer := forms.NewSelect("writer").Relationship[choicePost, choiceUser]("Author", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, user *choiceUser) error { return auth.Allow(user.Allowed) })
	readable := false
	normalize := false
	posts := filament.NewResource[choicePost]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("title"), filament.NewAttribute("author_id").Readable(func(context.Context) (bool, error) {
			return readable, nil
		}),
	}).Form(filament.NewSchema(forms.NewTextInput("title"), writer, tags)).
		Actions(actions.NewEditAction().MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			if _, present := data["writer"]; present != readable {
				t.Fatalf("got mapped data %v, want writer present: %t", data, readable)
			}
			if normalize {
				data["writer"], data["tags"] = "1", []any{"1"}
			}

			return data, nil
		}))
	button, err := actions.Lookup(posts, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[choicePost]().ResolveUsing(func(*filament.Context) (*choicePost, error) { return &post, nil }))
	client := newPage(t, button).ActingAs(&projectUser{ID: 7})
	cases.seed(t, client)
	if err := model.Create(client.Context(), &post); err != nil {
		t.Fatal(err)
	}
	open := call("edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	baseline := editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.writer", nil))
	state := map[string]any{"title": "Changed", "writer": "2", "tags": []string{}}
	client.PostJSON(methodsURL, saveEditAction("edit", baseline, state)).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Changed", "author_id": 1})

	readable, normalize = true, true
	baseline = editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.writer", "1"))
	if _, err := db.Table("choice_posts").WhereEq("id", 1).Update(client.Context(), db.Values{"author_id": 2}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("choice_links").Insert(client.Context(), db.Values{"post_id": 1, "tag_id": 2}); err != nil {
		t.Fatal(err)
	}
	state = map[string]any{"title": "Renamed", "writer": "1", "tags": []string{"1"}}
	client.PostJSON(methodsURL, saveEditAction("edit", baseline, state)).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Renamed", "author_id": 2}).
		AssertDatabaseCount("choice_links", 1).AssertDatabaseHas("choice_links", db.Values{"post_id": 1, "tag_id": 2})

	normalize = false
	baseline = editActionBaseline(t, client.PostJSON(methodsURL, open).AssertOK().AssertJSONPath("result.schema.0.props.state.writer", "2"))
	client.PostJSON(methodsURL, saveEditAction("edit", baseline, state)).AssertOK().AssertJSONPath("result.completion.close", true)
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Renamed", "author_id": 1}).
		AssertDatabaseCount("choice_links", 1).AssertDatabaseHas("choice_links", db.Values{"post_id": 1, "tag_id": 1})
}

func TestEditActionPreservesConcurrentSelectionsWhenFillReordersAndNormalizesReplies(t *testing.T) {
	cases, author, _ := relationshipSelects(t)
	details := schemas.NewSection("Details").StatePath("details").Schema(filament.NewSchema(author))
	replies := forms.NewRepeater("replies").Relationship[choicePost, choicePost]("Replies").Schema(filament.NewSchema(details))
	edit := actions.NewEditAction().MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		rows := data["replies"].([]any)
		rows[0], rows[1] = rows[1], rows[0]
		for _, row := range rows {
			row.(map[string]any)["details"].(map[string]any)["author_id"] = "1"
		}

		return data, nil
	})
	posts := filament.NewResource[choicePost]().Actions(edit).Form(filament.NewSchema(forms.NewTextInput("title"), replies))
	button, err := actions.Lookup(posts, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[choicePost]().ResolveUsing(func(*filament.Context) (*choicePost, error) { return &choicePost{ID: 1}, nil }))
	client := newPage(t, button.GetForm()).ActingAs(&projectUser{ID: 7})
	cases.seed(t, client)
	if err := db.Table("choice_posts").Insert(client.Context(),
		db.Values{"id": 1, "title": "Original", "author_id": 1, "parent_id": nil},
		db.Values{"id": 2, "title": "First", "author_id": 1, "parent_id": 1},
		db.Values{"id": 3, "title": "Second", "author_id": 1, "parent_id": 1},
	); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK()
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	if _, err := db.Table("choice_posts").WhereEq("id", 2).Update(client.Context(), db.Values{"author_id": 2}); err != nil {
		t.Fatal(err)
	}
	state["title"] = "Renamed"
	request := call("edit", "submit", nil, state)
	request["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("notifications.0.title", "Saved")
	client.AssertDatabaseHas("choice_posts", db.Values{"id": 1, "title": "Renamed"}).
		AssertDatabaseHas("choice_posts", db.Values{"id": 2, "author_id": 2}).
		AssertDatabaseHas("choice_posts", db.Values{"id": 3, "author_id": 1})
}

func TestEditActionCannotDropConcurrentlyChangedRowsDuringMutation(t *testing.T) {
	article := persistedArticle{ID: 1, Title: "Original"}
	edit := actions.NewEditAction().MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["notes"] = []any{}

		return data, nil
	}).Using(func(*filament.Context, *persistedArticle) error {
		t.Fatal("called the custom writer before rejecting the changed relationship")

		return nil
	})
	articles := filament.NewResource[persistedArticle]().Form(filament.NewSchema(
		forms.NewTextInput("title"),
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema(filament.NewSchema(forms.NewTextInput("body"))),
	)).Actions(edit)
	button, err := actions.Lookup(articles, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil }))
	client := newPage(t, button.GetForm()).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	note := persistedNote{Body: "Original"}
	if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK()
	if err := model.Update(client.Context(), &note, db.Values{"body": "Revised"}); err != nil {
		t.Fatal(err)
	}
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	state["title"] = "Mine"
	request := call("edit", "submit", nil, state)
	request["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("notifications")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Revised"})
}

func TestEditActionRollsBackRelatedWritesAndCancellationOnAStandaloneForm(t *testing.T) {
	edit := actions.NewEditAction().Using(func(ctx *filament.Context, record *persistedArticle) error {
		return model.Save(ctx, record)
	}).After(func(ctx *filament.Context) error {
		if ctx.String("title") == "Cancel" {
			return filament.ErrCancel
		}

		return nil
	})
	articles := filament.NewResource[persistedArticle]().Form(filament.NewSchema(
		forms.NewTextInput("title"),
		schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
			Schema(filament.NewSchema(forms.NewTextInput("summary"))),
	)).Actions(edit)
	button, err := actions.Lookup(articles, "edit")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &persistedArticle{ID: 1}, nil
	}))
	client := newPage(t, button.GetForm()).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &persistedArticle{ID: 1, Title: "Original"}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &persistedDetails{ArticleID: 1, Summary: "Original"}); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"title": "Original", "details.summary": "Original",
	}).Prop[string]("page.schema.0.props.editBaseline")
	for _, title := range []string{"Cancel", "Save"} {
		request := call("edit", "submit", nil, map[string]any{"title": title, "details.summary": "New"})
		request["editBaseline"] = baseline
		response := client.PostJSON(methodsURL, request).AssertOK()
		if title == "Cancel" {
			response.AssertJSONPath("outcome", "cancel").AssertJSONMissingPath("notifications").AssertJSONMissingPath("submitted")
			client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).AssertDatabaseHas("persisted_details", db.Values{"summary": "Original"})
		} else {
			response.AssertJSONPath("notifications.0.title", "Saved")
			client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Save"}).AssertDatabaseHas("persisted_details", db.Values{"summary": "New"})
		}
	}
}
