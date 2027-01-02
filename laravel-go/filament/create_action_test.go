package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func TestCreateActionValidatesAndSavesFromTheResourceHeader(t *testing.T) {
	data, err := os.ReadFile("../../conformance/create-action.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		Label, Heading, Submit, Another, Notification, Failure string
		Denied                                                 int
		Cases                                                  []struct {
			Name, Outcome, Message string
			Another                bool
			Count                  int
		}
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	create := actions.NewCreateAction().PreserveFormDataWhenCreatingAnother([]string{"name"}).
		Before(func(ctx *filament.Context) error {
			if ctx.Get("name") == "Paused" {
				return filament.Halt("Check your plan.")
			}

			return nil
		}).After(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil || record == nil || record.ID == 0 {
			t.Fatalf("got %+v, %v, want a saved project", record, err)
		}
		if record.Name == "Rollback" {
			return filament.ErrActionFailed
		}

		return nil
	}).SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
		record, err := ctx.Subject[project]()
		return "/admin/projects?created=" + record.Name, err
	})
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"index": filament.NewListRecords("/").Content(filament.NewSchema()).HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	const path = "/admin/projects"
	const key = "headerActions.create"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.props.label", example.Label).
		AssertProp("page.headerActions.0.surfaces.modal.props.heading", example.Heading).
		AssertProp("page.headerActions.0.surfaces.modal.props.submitActionLabel", example.Submit)
	open := call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON(path, open).AssertOK().
		AssertJSONPath("result.schema.1.schema.0.props.submit", true).
		AssertJSONPath("result.schema.1.schema.1.props.label", example.Another).
		AssertJSONPath("result.schema.1.schema.1.props.color", "gray").
		AssertJSONMissingPath("result.schema.1.schema.1.props.resetFormAfterSubmit.0").
		AssertJSONPath("result.schema.1.schema.2.key", "footer.cancel")
	client.PostJSON(path, call(key, "action", nil, nil)).AssertNotFound()
	for _, test := range example.Cases {
		request := call("form", "submit", map[string]any{"another": test.Another}, map[string]any{"name": test.Name, "status": "forged"})
		response := client.PostJSON(path, call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).AssertOK()
		switch test.Outcome {
		case "validation":
			response.AssertJSONPathWhere("result.errors.name", func(message string) bool { return message != "" })
		case "halt":
			response.AssertJSONPath("result.outcome", test.Outcome).AssertJSONPath("result.message", test.Message)
		case "failure":
			response.AssertJSONPath("result.outcome", test.Outcome).AssertJSONPath("result.message", example.Failure)
		case "success":
			response.AssertJSONPath("notifications.0.title", example.Notification).AssertJSONPath("notifications.0.status", "success").AssertJSONPath("result.result", nil).
				AssertJSONPath("result.completion.close", true)
			if test.Another {
				response.AssertJSONMissingPath("result.actionSuccess.redirectUrl").AssertJSONPath("result.actionSuccess.preserve.name", test.Name)
			} else {
				response.AssertJSONPath("result.actionSuccess.redirectUrl", path+"?created="+test.Name)
			}
			client.AssertDatabaseHas("projects", db.Values{"name": test.Name, "status": ""})
		default:
			t.Fatalf("unexpected case %+v", test)
		}
		if test.Outcome != "success" {
			response.AssertJSONMissingPath("result.actionSuccess").AssertJSONMissingPath("result.submitted").AssertJSONMissingPath("notifications")
		}
		client.AssertDatabaseCount("projects", test.Count)
	}
	projects.AuthorizeCreateUsing(func(context.Context) error { return auth.Deny("Read only") })
	client.PostJSON(path, open).AssertStatus(example.Denied)
	client.PostJSON(path, call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{"name": "Denied"})}, nil)).AssertStatus(example.Denied)
	client.AssertDatabaseCount("projects", 2)
}

func TestCreateActionInheritsLateResourceSettingsAndDoesNotInviteRetryAfterSaving(t *testing.T) {
	var invalid validation.Errors
	invalid.Add("name", "Already saved")
	rejected := &web.InputError{Fields: invalid}
	projects := filament.NewResource[project]().Actions(actions.NewCreateAction().
		SuccessRedirectURL(func(*filament.Context) (string, error) { return "", rejected })).
		ModelLabel("initiative").Form(filament.NewSchema(forms.NewTextInput("name").Required(true)))
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	tools := actions.NewActionGroup("tools").Actions(filament.NewSchema(button.Icon(filament.HeroiconPencil)))
	projects.Pages(map[string]*filament.Page{"index": filament.NewResourcePage("/").HeaderActions(tools)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	const path = "/admin/projects"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.schema.0.props.label", "New initiative").
		AssertProp("page.headerActions.0.schema.0.props.icon", filament.HeroiconPencil).
		AssertProp("page.headerActions.0.schema.0.surfaces.modal.props.heading", "Create Initiative")
	child := call("form", "submit", map[string]any{}, map[string]any{"name": "Atlas"})
	client.PostJSON(path, call("headerActions.tools.create", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": child}, nil)).
		AssertOK().AssertReported(rejected).AssertExactJSON(map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}})
	client.AssertDatabaseCount("projects", 1).AssertDatabaseHas("projects", db.Values{"name": "Atlas"})
}

func TestCreateActionRunsOnceWithoutAPageAndRollsBackAfterTheCustomInsert(t *testing.T) {
	var calls []string
	create := actions.NewCreateAction().Schema(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = data["name"].(string) + "!"
			data["status"] = "draft"

			return data, nil
		}).Using(func(ctx *filament.Context, record *project) error {
		calls = append(calls, "using "+record.Name)
		record.Active = true

		return model.Create(ctx, record)
	}).After(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		calls = append(calls, "after "+record.Name)
		if record.Name == "Reject!" {
			return filament.ErrActionFailed
		}

		return err
	})
	projects := filament.NewResource[project]().Actions(create)
	client := newClient(t).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	if _, err := create.RunCreate(ctx, projects, nil); err == nil {
		t.Fatal("missing name passed validation")
	}
	record, err := create.RunCreate(ctx, projects, map[string]any{"name": "First", "budget": 99})
	if err != nil || !record.Active || record.Status != "draft" || record.Budget != 0 {
		t.Fatalf("got %+v, %v, want a draft with no budget", record, err)
	}
	if _, err := create.RunCreate(ctx, projects, map[string]any{"name": "Reject"}); !errors.Is(err, filament.ErrActionFailed) {
		t.Fatalf("got %v, want rejected write", err)
	}
	placement, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	placement.MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["name"] = data["name"].(string) + "?"
		return data, nil
	})
	if record, err := placement.RunCreate(ctx, projects, map[string]any{"name": "Second"}); err != nil || record.Name != "Second?" {
		t.Fatalf("got %+v, %v, want the placement's own mutation", record, err)
	}
	if _, err := actions.NewCreateAction().RunCreate(ctx, projects, map[string]any{"name": "Stray"}); err == nil {
		t.Fatal("ran an unregistered create action")
	}
	denial := auth.Deny("Read only")
	projects.AuthorizeResourceUsing(func(context.Context) error { return denial })
	if _, err := create.RunCreate(ctx, projects, map[string]any{"name": "Denied"}); !errors.Is(err, denial) {
		t.Fatalf("got %v, want resource denial", err)
	}
	client.AssertDatabaseCount("projects", 2)
	assertJSONEqual(t, calls, []string{"using First!", "after First!", "using Reject!", "after Reject!", "using Second?", "after Second?"})
}

func TestRetryableCreateActionRecoversAModalSubmissionWithoutWritingTheProjectTwice(t *testing.T) {
	create := actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(func(_ context.Context, record *project, _ filament.ActionRequest[map[string]any]) error {
		return auth.Allow(record == nil)
	})
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	func() {
		defer func() {
			if recovered := recover(); recovered == nil || !strings.Contains(fmt.Sprint(recovered), "require a modal, slide-over or create page") {
				t.Fatalf("got %v, want an embedded form rejection", recovered)
			}
		}()
		button.GetForm()
	}()
	projects.Pages(map[string]*filament.Page{"index": filament.NewListRecords("/").Content(filament.NewSchema()).HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	const path = "/admin/projects"
	const key = "headerActions.create"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.props.retryable", true)
	client.PostJSON(path, call(key, "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().
		AssertJSONMissingPath("result.schema.0.props.requiresRequestId").AssertJSONMissingPath("result.schema.0.props.usesFreshDefaults")
	mount := map[string]any{"requestId": "create-project-1"}
	submit := call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "mount": mount, "request": call("form", "submit", map[string]any{}, map[string]any{"name": "Atlas"})}, nil)
	client.PostJSON(path, call(key, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": call("form", "submit", map[string]any{}, map[string]any{"name": "Atlas"})}, nil)).
		AssertUnprocessable()
	client.PostJSON(path, submit).AssertOK().AssertJSONPath("notifications.0.title", "Created")
	client.PostJSON(path, submit).AssertOK().AssertJSONMissingPath("notifications").AssertJSONMissingPath("result.actionSuccess")
	client.PostJSON(path, call(key, "actionResult", mount, nil)).AssertOK().AssertJSONPath("result.outcome", "success")
	client.AssertDatabaseCount("projects", 1)
}

func TestCreateActionFillsTheMountedFormFromItsOpeningOwner(t *testing.T) {
	projects := filament.NewResource[project]().Actions(actions.NewCreateAction().
		FillForm(map[string]any{"name": filament.State("title")})).
		Form(filament.NewSchema(forms.NewTextInput("name").Default("Untitled")))
	bound, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	computed, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	computed.Key("computed").FillForm(func(ctx *filament.Context) (map[string]any, error) {
		suffix, _ := ctx.MountArguments()["suffix"].(string)
		return map[string]any{"name": ctx.String("title") + suffix}, nil
	})
	page := filament.NewPage("new").Content(filament.NewSchema(forms.NewForm("settings").Schema(filament.NewSchema(
		forms.NewTextInput("title"), bound, computed,
	))))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 7})
	arguments := map[string]any{"surface": "modal", "mount": map[string]any{"suffix": "!"}}
	state := map[string]any{"title": "Draft"}
	client.PostJSON("/admin/new", call("settings.create", "prepareSurface", arguments, state)).AssertOK().
		AssertJSONPath("result.fill.form.name.state", "title").AssertJSONPath("result.schema.0.props.state.name", "Untitled")
	client.PostJSON("/admin/new", call("settings.computed", "prepareSurface", arguments, state)).AssertOK().
		AssertJSONMissingPath("result.fill").AssertJSONPath("result.schema.0.props.state.name", "Draft!")
}

func TestCreateActionSharesItsFormWithAPageAndResetsToTheOpeningDefaults(t *testing.T) {
	allowAnother := true
	create := actions.NewCreateAction().FillForm(map[string]any{"name": "New"}).
		CreateAnother(func(*filament.Context) (bool, error) { return allowAnother, nil }).
		PreserveFormDataWhenCreatingAnother(func(_ *filament.Context, data map[string]any) (map[string]any, error) { return data, nil }).
		MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["name"] = fmt.Sprint(data["name"], "!")
			return data, nil
		}).WithoutSuccessNotificationTitle()
	projects := filament.NewResource[project]().Form(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
		forms.NewTextInput("secret").Password().Submitted(false),
		forms.NewHidden("token").Default("Private").Submitted(false),
		forms.NewTextInput("internal").Hidden(true).Default("Private").Submitted(false),
	)).Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	page := filament.NewPage("new").Content(filament.NewSchema(button.GetForm()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 7})
	const path = "/admin/new"
	client.Get(path).AssertOK().AssertProp("page.schema.0.props.state.name", "New")
	request := call("create", "submit", map[string]any{"another": true}, map[string]any{"name": "First", "secret": "password"})
	client.PostJSON(path, request).AssertOK().AssertJSONPath("submitted.state.name", "New").
		AssertJSONPath("actionSuccess.preserve.name", "First").AssertJSONMissingPath("notifications").
		AssertJSONMissingPath("actionSuccess.preserve.token").
		AssertJSONMissingPath("actionSuccess.preserve.secret").AssertJSONMissingPath("actionSuccess.preserve.internal")
	allowAnother = false
	client.PostJSON(path, request).AssertForbidden()
	client.AssertDatabaseCount("projects", 1).AssertDatabaseHas("projects", db.Values{"name": "First!"})
}

func TestCreateActionPreservesListedFieldsAndRepeaterRowsOnTheServer(t *testing.T) {
	create := actions.NewCreateAction().PreserveFormDataWhenCreatingAnother([]string{"name", "members"}).
		CreateAnother(filament.State("name").IsNot("Solo"))
	projects := filament.NewResource[project]().Form(filament.NewSchema(
		forms.NewTextInput("name").Required(true),
		forms.NewTextInput("status").Submitted(false),
		forms.NewRepeater("members").DefaultItems(0).Submitted(false).Schema([]filament.Component{
			forms.NewTextInput("email"),
			forms.NewTextInput("password").Password(),
			forms.NewHidden("token").Default("Private"),
		}),
	)).Actions(create)
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	page := filament.NewPage("new").Content(filament.NewSchema(button.GetForm()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 7})
	const path = "/admin/new"
	state := map[string]any{
		"name": "Atlas", "status": "draft", "members": []string{"a"},
		"members.a.email": "ada@example.org", "members.a.password": "secret", "members.a.token": "forged",
	}
	client.PostJSON(path, call("create", "submit", map[string]any{"another": true}, state)).AssertOK().
		AssertJSONPath("actionSuccess.preserve", map[string]any{
			"name": "Atlas", "members": []string{"a"}, "members.a.email": "ada@example.org",
		})
	state["name"] = "Solo"
	client.PostJSON(path, call("create", "submit", map[string]any{"another": true}, state)).AssertForbidden()
	client.AssertDatabaseCount("projects", 1)
}

func TestCreateActionRejectsAConfirmation(t *testing.T) {
	defer func() {
		if recover() == nil {
			t.Fatal("a create action accepted RequiresConfirmation")
		}
	}()
	actions.NewCreateAction().RequiresConfirmation(true)
}

func TestCreateActionSendsASuccessNotificationBuiltFromTheCreatedRecord(t *testing.T) {
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).
		Actions(actions.NewCreateAction().SuccessNotificationTitle("Ignored").
			SuccessNotification(func(ctx *filament.Context) (*filament.Notification, error) {
				record, err := ctx.Subject[project]()
				if err != nil {
					return nil, err
				}

				return filament.NewNotification().Title("Created " + record.Name).Body("Invite your team next."), nil
			}))
	button, err := actions.Lookup(projects, "create")
	if err != nil {
		t.Fatal(err)
	}
	page := filament.NewPage("new").Content(filament.NewSchema(button.GetForm()))
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(page)).ActingAs(&projectUser{ID: 7})
	client.PostJSON("/admin/new", call("create", "submit", map[string]any{}, map[string]any{"name": "Atlas"})).AssertOK().
		AssertJSONCount("notifications", 1).AssertJSONPath("notifications.0.title", "Created Atlas").
		AssertJSONPath("notifications.0.body", "Invite your team next.").AssertJSONPath("notifications.0.status", "success")
}
