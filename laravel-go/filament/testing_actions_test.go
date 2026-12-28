package filament_test

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"sync"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/web"
)

type testedActionRequest struct {
	Form      string         `json:"form"`
	Method    string         `json:"method"`
	Arguments map[string]any `json:"arguments"`
}

func TestActionHelpersDistinguishValidationFromTheReportedOutcome(t *testing.T) {
	fixture, err := os.ReadFile("../../conformance/testing-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases []struct{ Reason, Outcome, Notification string }
	if err := json.Unmarshal(fixture, &cases); err != nil {
		t.Fatal(err)
	}
	for _, test := range cases {
		t.Run(test.Outcome, func(t *testing.T) {
			var archived []any
			calls := 0
			archive := actions.NewAction("archive").
				AuthorizeUsing(func(ctx *filament.Context) error { return auth.Allow(auth.ID(ctx.Request()) == "1") }).
				Arguments(map[string]any{"source": "default"}).
				Schema([]filament.Component{forms.NewTextInput("reason").Required(true)}).
				FillForm(func(ctx *filament.Context) (map[string]any, error) {
					return map[string]any{"reason": ctx.MountArguments()["source"]}, nil
				}).
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (bool, error) {
					calls++
					switch data["reason"] {
					case "Locked":
						ctx.Failure("Project locked")
					case "Offline":
						ctx.PartialSuccess("Archived without email")
					case "Timeout":
						ctx.Unknown("Check the archive")
					case "Failed without a message":
						ctx.Failure("")
					case "Partial without a message":
						ctx.PartialSuccess("")
					case "Unknown without a message":
						ctx.Unknown("")
					case "Review":
						return false, filament.Halt("Review the project first")
					default:
						archived = append(archived, data["reason"], ctx.MountArguments()["source"], ctx.Request().URL.Query().Get("project"))
					}

					return false, nil
				})).
				SuccessNotificationTitle("Project archived").SuccessRedirectURL("https://example.com/admin")
			client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("projects").HeaderActions(archive)))
			target := filamenttest.NewTestAction("archive").Arguments(map[string]any{"source": "header"})
			manager := client.ActingAs(&panelUser{ID: 1})
			page := filamenttest.Page(t, manager, "/admin/projects?project=7").
				AssertActionVisible("archive").MountAction(target).AssertActionMounted(target).
				AssertActionMounted(filamenttest.NewTestAction("archive").Arguments(func(values map[string]any) bool { return values["source"] == "header" })).
				AssertSchemaStateSet(map[string]any{"reason": "header"}).FillForm(map[string]any{"reason": ""}).CallMountedAction().
				AssertHasActionErrors("reason").AssertHasActionErrors(map[string]string{"reason": "The reason field is required."}).
				AssertHasNoActionErrors("source").AssertHasFormErrors("reason").AssertNotNotified()
			page.FillForm(map[string]any{"reason": test.Reason}).CallMountedAction().AssertHasNoActionErrors().AssertActionOutcome(test.Outcome)
			if test.Notification != "" {
				page.AssertNotified(test.Notification)
			} else {
				page.AssertActionHalted("archive").AssertNotNotified()
			}
			if test.Outcome == "success" {
				page.AssertActionNotMounted().AssertRedirect("/admin").AssertNotified(filament.NewNotification().Title("Project archived").Success())
				assertJSONEqual(t, archived, []string{"Complete", "header", "7"})
			} else {
				page.AssertActionMounted("archive").AssertNotNotified("Project archived")
				if len(archived) != 0 {
					t.Fatalf("unexpected archive: %v", archived)
				}
			}
			if test.Outcome == "unknown" || test.Outcome == "partialSuccess" {
				page.AssertNotified(filament.NewNotification().Title(test.Notification).Warning().Persistent(true))
			}
			denied := filamenttest.Page(t, client.ActingAs(&panelUser{ID: 2}), "/admin/projects").AssertActionHidden("archive").
				CallAction(target, map[string]any{"reason": "Complete"}).Response.AssertNotFound()
			request, err := denied.Request.Bind[testedActionRequest]()
			if err != nil {
				t.Fatal(err)
			}
			assertJSONEqual(t, request.Method, "prepareSurface")
			assertJSONEqual(t, request.Arguments, map[string]any{"surface": "modal", "key": "modal", "mount": map[string]any{"source": "header"}})
			if calls != 1 {
				t.Fatalf("got %d handler calls, want 1", calls)
			}
		})
	}
}

func TestActionHelpersRejectFalseOutcomesAndUnsafeResubmissions(t *testing.T) {
	for _, test := range []struct {
		name, reason, want string
		attempt            func(*filamenttest.TestPage)
	}{
		{"validation is not success", "", "outcome", func(page *filamenttest.TestPage) { page.AssertActionOutcome("success") }},
		{"validation is not a halt", "", "outcome", func(page *filamenttest.TestPage) { page.AssertActionHalted("archive") }},
		{"mounted", "offline", "reload", func(page *filamenttest.TestPage) { page.CallMountedAction() }},
		{"form", "timeout", "reload", func(page *filamenttest.TestPage) { page.SubmitForm() }},
		{"reopened", "timeout", "reload", func(page *filamenttest.TestPage) { page.UnmountAction().CallAction("archive") }},
	} {
		t.Run(test.name, func(t *testing.T) {
			calls := 0
			client := newPage(t, actions.NewAction("archive").Schema([]filament.Component{forms.NewTextInput("reason").Required(true)}).
				Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
					calls++
					if data["reason"] == "offline" {
						ctx.PartialSuccess("Email not sent")
					} else {
						ctx.Unknown("Check the archive")
					}

					return nil, nil
				})))
			checks := &stopping{TB: t}
			var group sync.WaitGroup
			group.Go(func() {
				test.attempt(filamenttest.Page(checks, client, editPage).CallAction("archive", map[string]any{"reason": test.reason}))
			})
			group.Wait()
			if len(checks.failures) != 1 || !strings.Contains(checks.failures[0], test.want) {
				t.Fatalf("got failures %v, want one containing %q", checks.failures, test.want)
			}
			if calls > 1 {
				t.Fatalf("got %d handler calls, want at most 1", calls)
			}
		})
	}
}

func TestActionHelpersKeepOwnerDraftsAndLiveChangesSeparateAtEveryDepth(t *testing.T) {
	var hooks []string
	rename := actions.NewAction("rename").Schema([]filament.Component{
		forms.NewTextInput("name").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("copy", strings.ToUpper(ctx.String("name")))

			return nil
		}),
		forms.NewTextInput("copy"),
	}).Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
		if data["name"] == "Review" {
			return nil, filament.Halt("Please check")
		}
		ctx.Set("title", ctx.MountArguments()["prefix"].(string)+" "+data["copy"])

		return nil, filament.NewNotification().Title("Renamed").Info().Send(ctx.Request())
	}))
	edit := actions.NewAction("edit").Modal(schemas.NewModal().Lazy(false)).FillForm(map[string]any{"title": filament.State("title")}).
		Schema([]filament.Component{forms.NewTextInput("title"), rename}).
		Action(filament.NewWriteMethod(func(ctx *filament.Context, data map[string]string) (any, error) {
			ctx.Set("title", data["title"])

			return nil, nil
		}))
	client := newPage(t, actions.NewAction("edit").URL("/projects"), forms.NewForm("project").Schema([]filament.Component{
		forms.NewTextInput("title").Default("Page").AfterStateUpdated(func(ctx *filament.Context) error {
			hooks = append(hooks, ctx.String("title"))

			return nil
		}),
		schemas.NewSection("Details").Key("details").Schema([]filament.Component{edit}),
	}))
	parent := filamenttest.NewTestAction("edit").SchemaComponent("details")
	child := filamenttest.NewTestAction("rename").Arguments(map[string]any{"prefix": "New"})
	path := []*filamenttest.TestAction{parent, child}
	page := filamenttest.Page(t, client, editPage).FillForm(map[string]any{"title": "Draft"}).
		AssertActionExists(path).AssertActionNotMounted().MountAction(parent).AssertSchemaComponentStateSet("title", "Draft").
		FillForm(map[string]any{"title": "Discard"}).CallAction(child, map[string]any{"name": "Review"}).
		AssertActionMounted(path).AssertActionMounted("rename").AssertActionNotMounted([]string{"other", "rename"}).
		AssertActionHalted("rename").AssertActionHalted(path).AssertNotNotified().UnmountAction("edit").
		AssertActionNotMounted().AssertSchemaComponentStateSet("title", "Draft").
		CallAction(path, map[string]any{"name": "title"}).AssertActionOutcome("success").AssertNotified("Renamed").
		AssertActionMounted(parent).AssertSchemaComponentStateSet("title", "New TITLE")
	request, err := page.Response.Request.Bind[testedActionRequest]()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, request.Form, "project")
	inner := request.Arguments["request"].(map[string]any)
	if _, ok := inner["form"]; ok {
		t.Fatalf("inherited modal request includes an owner form: %v", inner)
	}
	if len(hooks) != 0 {
		t.Fatalf("owner hooks ran before apply: %v", hooks)
	}
	page.CallMountedAction().AssertActionNotMounted().AssertSchemaComponentStateSet("title", "New TITLE").AssertNotNotified()
	assertJSONEqual(t, hooks, []string{"Draft"})
}

func TestActionHelpersOnlySubmitTheFormTargetedByTheButton(t *testing.T) {
	var submissions [][]any
	form := func(key string) *forms.Form {
		return forms.NewForm(key).Schema([]filament.Component{forms.NewTextInput("title").Required(true)}).
			SubmitUsing(func(ctx *filament.Context, data map[string]string) error {
				submissions = append(submissions, []any{key, data["title"], ctx.MountArguments()["source"]})

				return nil
			})
	}
	preview := form("previewForm").SuccessNotificationTitle("Preview ready").FailureNotificationTitle("Check preview")
	modal := schemas.NewModal().Schema([]filament.Component{forms.NewForm("editor"), preview}).
		ApplyUsing("editor", func(ctx *filament.Context, _ struct{}, _ any) (any, error) {
			submissions = append(submissions, []any{"editor", ctx.MountArguments()["source"]})

			return nil, nil
		}).ExtraFooterActions(
		actions.NewAction("preview").RequiresConfirmation(true).SubmitForm("previewForm").Arguments(map[string]any{"source": "footer"}),
		actions.NewAction("save").SubmitForm("editor").Arguments(map[string]any{"source": "save"}),
	)
	client := newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").
		HeaderActions(actions.NewAction("publish").SubmitForm("project").Arguments(map[string]any{"source": "header"}).SuccessNotificationTitle("Published")).
		Content([]filament.Component{form("project"), actions.NewAction("edit").Modal(modal).SuccessNotificationTitle("Applied")})))
	filamenttest.Page(t, client, editPage).FillForm(map[string]any{"title": "Project"}).CallAction("publish").
		AssertNotified(filament.NewNotification().Title("Saved").Success()).AssertNotNotified("Published").
		MountAction("edit").Form("previewForm").CallAction("preview").AssertHasActionErrors("title").
		AssertNotified(filament.NewNotification().Title("Check preview").Danger()).AssertActionMounted("edit").
		FillForm(map[string]any{"title": "Draft"}).CallAction("preview").AssertNotified("Preview ready").
		AssertActionMounted("edit").AssertHasNoFormErrors().CallAction("save").AssertActionNotMounted().
		AssertNotified("Applied").AssertNotNotified("Saved")
	assertJSONEqual(t, submissions, [][]string{{"project", "Project", "header"}, {"previewForm", "Draft", "footer"}, {"editor", "save"}})
}

func TestActionHelpersRefuseUnsupportedSubmittersBeforeWriting(t *testing.T) {
	for _, test := range []struct {
		name, want string
		button     *filament.Action
		direct     bool
	}{
		{"reset", "test form resets in a browser", actions.NewAction("save").SubmitForm("project").ResetFormAfterSubmit(), false},
		{"direct arguments", "do not support action arguments", actions.NewAction("save").SubmitForm("project").Arguments(map[string]any{"source": "header"}), true},
	} {
		t.Run(test.name, func(t *testing.T) {
			client := newPage(t, test.button, forms.NewForm("project").SubmitDirectly(test.direct).SubmitUsing(func(*filament.Context, struct{}) error {
				t.Error("unsupported submitter ran")

				return nil
			}))
			checks := &stopping{TB: t}
			var group sync.WaitGroup
			group.Go(func() { filamenttest.Page(checks, client, editPage).CallAction("save") })
			group.Wait()
			if len(checks.failures) != 1 || !strings.Contains(checks.failures[0], test.want) {
				t.Fatalf("got failures %v, want one containing %q", checks.failures, test.want)
			}
		})
	}
}

func TestActionHelpersCheckRenderedPropertiesAndLeaveRefusalsToTheServer(t *testing.T) {
	refused := filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) {
		t.Error("refused action ran")

		return nil, nil
	})
	client := newPage(t,
		actions.NewActionGroup("links").Actions([]filament.Component{
			actions.NewAction("project.open").Label("Open project").Icon("heroicon-eye").Color(filament.ColorPrimary).URL("/projects/7").OpenURLInNewTab(true),
		}),
		actions.NewAction("hidden").Hidden(true).Action(refused),
		actions.NewAction("locked").Disabled(true).Action(refused),
		actions.NewAction("send").RequiresConfirmation(true).SuccessNotification(filament.NewNotification().Title("Delivered").Body("By email")).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, values map[string]string) (any, error) {
				return map[string]any{"outcome": "failure"}, filament.NewNotification().Title(values["title"]).Info().Persistent(true).Send(ctx.Request())
			})),
		actions.NewAction("edit").Schema([]filament.Component{
			actions.NewAction("private").AuthorizeUsing(func(*filament.Context) error { return auth.Allow(false) }).Action(refused),
			actions.NewAction("locked").Disabled(true).Action(refused),
		}).Action(refused),
	)
	denied := filamenttest.Page(t, client, editPage).
		AssertActionExists("project.open", func(props map[string]any) bool { return props["label"] == "Open project" }).
		AssertActionDoesNotExist("missing").AssertActionDoesNotExist("project.open", func(props map[string]any) bool { return props["label"] == "Missing" }).
		AssertActionHasLabel("project.open", "Open project").AssertActionDoesNotHaveLabel("project.open", "Close").
		AssertActionHasIcon("project.open", "heroicon-eye").AssertActionDoesNotHaveIcon("project.open", "heroicon-plus").
		AssertActionHasColor("project.open", filament.ColorPrimary).AssertActionDoesNotHaveColor("project.open", filament.ColorDanger).
		AssertActionHasURL("project.open", "/projects/7").AssertActionDoesNotHaveURL("project.open", "/projects").
		AssertActionShouldOpenURLInNewTab("project.open").AssertActionShouldNotOpenURLInNewTab("send").
		AssertActionEnabled("send").CallAction(filamenttest.NewTestAction("send").Arguments(map[string]any{"title": "Sent"})).
		AssertActionOutcome("success").AssertNotified().AssertNotified(filament.NewNotification().Title("Sent").Info().Persistent(true).ID("other")).
		AssertNotNotified(filament.NewNotification().Title("Sent").Info()).AssertNotified(filament.NewNotification().Title("Delivered").Body("By email").Success()).
		AssertActionHidden("hidden").CallAction("hidden").Response.AssertNotFound()
	request, err := denied.Request.Bind[testedActionRequest]()
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, request.Method, "action")
	filamenttest.Page(t, client, editPage).AssertActionDisabled("locked").CallAction("locked").Response.AssertForbidden()
	filamenttest.Page(t, client, editPage).CallAction([]string{"edit", "private"}).Response.AssertNotFound()
	filamenttest.Page(t, client, editPage).CallAction([]string{"edit", "locked"}).Response.AssertForbidden()
}

func TestActionHelpersReportAcceptedBackgroundWork(t *testing.T) {
	start := actions.NewAction("start").ContextHandler(func(ctx context.Context) (filament.ActionReceipt, error) {
		return filament.AcceptAction(ctx)
	}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return nil })
	projects := filament.NewResource[project]().Actions(start)
	button, err := actions.Lookup(projects, "start")
	if err != nil {
		t.Fatal(err)
	}
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request, request.Header.Get("X-Locale"))))
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button})))
	filamenttest.Page(t, client.ActingAs(&panelUser{ID: 1}), editPage).MountAction("start").
		AssertActionOutcome("accepted").AssertNotified(filament.NewNotification().Title("Accepted").Body("The action finishes in the background.").Info())
	filamenttest.Page(t, client.ActingAs(&panelUser{ID: 1}).WithHeader("X-Locale", "ar"), editPage).MountAction("start").
		AssertActionOutcome("accepted").AssertNotified(filament.NewNotification().Title("تم القبول").Body("سيكتمل تنفيذ الإجراء في الخلفية.").Info())
}

func TestActionHelpersValidateTheParentBeforeOpeningAndFollowReplacements(t *testing.T) {
	client := newPage(t, forms.NewForm("project").Schema([]filament.Component{
		forms.NewTextInput("title").Required(true),
		actions.NewAction("edit").ValidateParentForm(true).Schema([]filament.Component{actions.NewAction("open").URL("/projects")}).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil })),
		actions.NewAction("archive").RequiresConfirmation(true).ValidateParentForm(true).
			Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.ReplaceAction("review", map[string]any{"title": ctx.ParentData()["title"]})

				return nil, nil
			})),
		actions.NewAction("review").RequiresConfirmation(true).
			Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (any, error) { return nil, filament.ErrCancel })),
	}))
	filamenttest.Page(t, client, editPage).
		AssertActionVisible([]string{"edit", "open"}).AssertActionNotMounted().
		MountAction("archive").AssertHasActionErrors("title").AssertActionNotMounted().
		FillForm(map[string]any{"title": "Draft"}).CallAction("archive").AssertActionOutcome("success").
		AssertActionMounted(filamenttest.NewTestAction("review").Arguments(map[string]any{"title": "Draft"})).
		CallMountedAction().AssertActionOutcome("cancel").AssertActionNotMounted().AssertSchemaComponentStateSet("title", "Draft")
}
