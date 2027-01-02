package filament_test

import (
	"context"
	"encoding/json"
	"os"
	"strings"
	"sync/atomic"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filamenttest"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

type createPageProject struct {
	ID, OrganizationID, Budget int64
	Name, Status               string
	Active                     bool
	Organization               *organization `model:"belongs_to"`
}

func (createPageProject) TableName() string { return "projects" }

type namedProject project

func (namedProject) TableName() string    { return "projects" }
func (namedProject) RouteKeyName() string { return "name" }

func TestCreatePageRedirectsOnlyToTheNewRecordsAccessibleEditPage(t *testing.T) {
	for _, test := range []struct {
		name, want string
		create     *filament.Action
	}{
		{"atlas", "/app/projects/atlas/edit", actions.NewCreateAction()},
		{"excluded", "/app/projects", actions.NewCreateAction()},
		{"denied", "/app/projects", actions.NewCreateAction()},
		{"private", "/app/projects", actions.NewCreateAction()},
		{"neither", "", actions.NewCreateAction()},
		{"custom", "/done", actions.NewCreateAction().SuccessRedirectURL("/done")},
		{"stay", "", actions.NewCreateAction().WithoutSuccessRedirectURL()},
		{"another", "", actions.NewCreateAction()},
	} {
		t.Run(test.name, func(t *testing.T) {
			edit := actions.NewEditAction().AuthorizeUsing(func(ctx *filament.Context) error {
				record, err := ctx.Subject[namedProject]()
				if err != nil {
					return err
				}

				return auth.Allow(record.Name != "denied")
			})
			projects := filament.NewResource[namedProject]().Slug("projects").
				ModifyQueryUsing(func(_ context.Context, query *model.Builder[namedProject]) *model.Builder[namedProject] {
					return query.Where("name", "!=", "excluded")
				}).
				Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(test.create, edit).
				Pages(map[string]*filament.Page{
					"index":  filament.NewListRecords("/").Content([]string{"Projects"}).AuthorizeAccess(auth.Allow(test.name != "neither")),
					"create": filament.NewCreateRecord("/new"),
					"edit": filament.NewEditRecord("/{record}/edit").AuthorizeAccess(func(ctx *filament.Context) error {
						key := ctx.Request().PathValue("record")

						return auth.Allow(key != "neither" && (key != "private" || ctx.Request().URL.Query().Get("mode") == "manage"))
					}),
				})
			client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
			page := client.Get("/app/projects/new?mode=manage").AssertOK()
			arguments := map[string]any{"another": test.name == "another"}
			response := client.PostJSON(page.Prop[string]("page.methodsUrl"), call("create", "submit", arguments, map[string]any{"name": test.name})).
				AssertOK().AssertJSONPath("notifications.0.title", "Created")
			switch test.want {
			case "":
				response.AssertJSONMissingPath("actionSuccess.redirectUrl")
			case "/done":
				response.AssertJSONPath("actionSuccess.redirectUrl", test.want)
			default:
				response.AssertJSONPath("actionSuccess.redirectUrl", page.Request.Root()+test.want)
				client.Get(test.want).AssertOK()
			}
		})
	}
}

func TestCreateAndEditPagesAskBeforeLeavingWithUnsavedChangesWhenThePanelEnablesIt(t *testing.T) {
	projects := filament.NewResource[project]().Slug("projects").
		Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(actions.NewCreateAction(), actions.NewEditAction()).
		Pages(map[string]*filament.Page{
			"index":  filament.NewListRecords("/").Content([]string{"Projects"}),
			"create": filament.NewCreateRecord("/new"),
			"edit":   filament.NewEditRecord("/{record}/edit"),
			"rename": filament.NewEditRecord("/{record}/rename").UnsavedDataChangesAlert(false),
		})
	panel := filament.NewPanel("studio").
		UnsavedChangesAlerts(func(ctx *filament.Context) (bool, error) {
			return ctx.Request().Header.Get("X-Alerts") != "", nil
		}).
		Resources(projects).
		Pages(filament.NewPage("notes").UnsavedDataChangesAlert(true))
	client := newClient(t, panel).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	assertFlag := func(page *webtest.Response, path string, want bool) {
		t.Helper()
		if want {
			page.AssertProp(path, true)
		} else {
			page.AssertPropMissing(path)
		}
	}

	for _, enabled := range []bool{true, false} {
		requests := client
		if enabled {
			requests = client.WithHeader("X-Alerts", "1")
		}
		for path, want := range map[string]bool{
			"/studio/projects":          false,
			"/studio/projects/new":      enabled,
			"/studio/projects/1/edit":   enabled,
			"/studio/projects/1/rename": false,
			"/studio/notes":             true,
		} {
			page := requests.Get(path).AssertOK()
			assertFlag(page, "panel.unsavedChangesAlerts", enabled)
			assertFlag(page, "page.unsavedDataChangesAlert", want)
		}
	}
}

type createPageSubmission struct {
	RequestID, Name, Outcome, Message, Notification string
	Another                                         bool
	Count                                           int
}

func TestCreatePageCreatesWithoutReceiptsUnlessTheActionIsRetryableForEachTenantAndRechecksAccess(t *testing.T) {
	data, err := os.ReadFile("../../conformance/create-page.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases struct {
		Title, Link                 string
		Denied, UnexpectedRequestID int
		Visits                      []struct {
			List, Create string
			Tenant       int64
		}
		Submissions []createPageSubmission
		Retryable   struct {
			MissingRequestID, UnexpectedApproval, ChangedInput int
			Submissions                                        []createPageSubmission
		}
	}
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	for _, retryable := range []bool{false, true} {
		t.Run(map[bool]string{false: "default", true: "retryable"}[retryable], func(t *testing.T) {
			create := actions.NewCreateAction().Before(func(ctx *filament.Context) error {
				if ctx.String("name") == "Paused" {
					return filament.Halt("Check your plan.")
				}

				return nil
			}).After(func(ctx *filament.Context) error {
				record, err := ctx.Subject[createPageProject]()
				if err != nil {
					return err
				}
				if record.Name == "Rollback" {
					return filament.ErrActionFailed
				}

				return nil
			}).SuccessNotificationTitle(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[createPageProject]()
				return "Created " + record.Name, err
			}).PreserveFormDataWhenCreatingAnother([]string{"status"})
			submissions := cases.Submissions
			if retryable {
				create.Retryable(true).AuthorizeResultUsing(func(_ context.Context, record *createPageProject, _ filament.ActionRequest[map[string]any]) error {
					return auth.Allow(record == nil)
				})
				submissions = cases.Retryable.Submissions
			}
			allowed := true
			projects := filament.NewResource[createPageProject]().Slug("projects").ModelLabel("project").
				AuthorizeCreateUsing(func(context.Context) error { return auth.Allow(allowed) }).
				Form(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewTextInput("status").Default("draft"))).
				Actions(create)
			button, err := actions.Lookup(projects, "create")
			if err != nil {
				t.Fatal(err)
			}
			help := actions.NewAction("help").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Help", nil }))
			projects.Pages(map[string]*filament.Page{
				"index":  filament.NewListRecords("/").Content(filament.NewSchema(schemas.NewText("Projects"))).HeaderActions(filament.End(filament.NewSchema(button))),
				"create": filament.NewCreateRecord("/new").HeaderActions(help),
			})
			panel := filament.NewPanel("app").Middleware(web.MiddlewareFunc(requestLocale)).CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
			client := newClient(t, panel)
			if !retryable {
				// The default page works without the receipts migration.
				if err := schema.Drop(client.Context(), "filament_action_receipts"); err != nil {
					t.Fatal(err)
				}
			}
			seedTenants(t, client)
			member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
			for _, visit := range cases.Visits {
				member.WithHeader("X-Locale", "ar").Get(visit.List).AssertOK().AssertProp("page.breadcrumbs.1.label", "القائمة")
				member.WithHeader("X-Locale", "ar").Get(visit.Create).AssertOK().AssertProp("page.breadcrumbs.1.label", "إضافة")
				list := member.Get(visit.List).AssertOK().AssertProp("page.headerActions.0.props.label", cases.Link).
					AssertProp("page.headerActionsLayout.alignment", "end").AssertProp("page.breadcrumbs.0.label", "Projects").
					AssertProp("page.breadcrumbs.0.url", visit.List).AssertProp("page.breadcrumbs.1.label", "List").
					AssertPropMissing("page.headerActions.0.surfaces").AssertPropMissing("page.headerActions.0.props.surface")
				link := list.AssertProp("page.headerActions.0.props.url", list.Request.Root()+visit.Create).Prop[string]("page.headerActions.0.props.url")
				index := list.Request.Root() + visit.List
				page := member.Get(link).AssertOK().AssertProp("page.title", cases.Title).
					AssertProp("page.breadcrumbs.0.url", visit.List).AssertProp("page.breadcrumbs.1.label", "Create").
					AssertProp("page.schema.0.props.usesFreshDefaults", true).AssertProp("page.schema.0.props.state.status", "draft").
					AssertProp("page.schema.0.props.submitActionLabel", "Create").
					AssertProp("page.schema.0.schema.2.schema.0.props.label", "Create & create another").
					AssertProp("page.schema.0.schema.2.schema.1.props.label", "Cancel").
					AssertProp("page.schema.0.schema.2.schema.1.props.url", index)
				if retryable {
					page.AssertProp("page.schema.0.props.requiresRequestId", true)
				} else {
					page.AssertPropMissing("page.schema.0.props.requiresRequestId")
				}
				methods := page.Prop[string]("page.methodsUrl")
				state := map[string]any{"name": "Atlas", "status": "active", "organization_id": 3}
				request := call("create", "submit", nil, state)
				if retryable {
					member.PostJSON(methods, request).AssertStatus(cases.Retryable.MissingRequestID)
					request["arguments"] = map[string]any{"requestId": "first", "approvalId": "stale"}
					member.PostJSON(methods, request).AssertStatus(cases.Retryable.UnexpectedApproval)
				} else {
					unexpected := call("create", "submit", map[string]any{"requestId": "first"}, map[string]any{"name": "Unexpected"})
					member.PostJSON(methods, unexpected).AssertStatus(cases.UnexpectedRequestID)
				}
				filamenttest.Page(t, member, visit.Create).FillForm(map[string]any{"name": "Rollback"}).SubmitForm().
					Response.AssertOK().AssertJSONPath("outcome", "failure").AssertJSONMissingPath("notifications")
				for _, test := range submissions {
					state["name"] = test.Name
					request["arguments"] = map[string]any{"another": test.Another}
					if test.RequestID != "" {
						request["arguments"].(map[string]any)["requestId"] = test.RequestID
					}
					response := member.PostJSON(methods, request).AssertOK()
					switch test.Outcome {
					case "validation":
						assertErrors(t, response, "name")
					case "halt":
						response.AssertJSONPath("outcome", "halt").AssertJSONPath("message", test.Message)
					case "replay":
						response.AssertJSONMissingPath("notifications").AssertJSONMissingPath("actionSuccess").AssertJSONMissingPath("outcome").
							AssertJSONPath("submitted.state.status", "draft").AssertJSONPath("submitted.schema.0.key", "create.name")
					case "success":
						response.AssertJSONPath("notifications.0.title", test.Notification).AssertJSONPath("submitted.state.status", "draft")
						if test.Another {
							response.AssertJSONMissingPath("actionSuccess.redirectUrl").AssertJSONPath("actionSuccess.preserve.status", "active")
						} else {
							response.AssertJSONPath("actionSuccess.redirectUrl", index).AssertJSONMissingPath("actionSuccess.preserve")
						}
						client.AssertDatabaseHas("projects", db.Values{"organization_id": visit.Tenant, "name": test.Name, "status": "active"})
					default:
						t.Fatalf("unexpected case %+v", test)
					}
					count, err := db.Table("projects").WhereEq("organization_id", visit.Tenant).Count(client.Context())
					if err != nil || count != test.Count {
						t.Fatalf("got %d projects, %v, want %d", count, err, test.Count)
					}
				}
				if retryable {
					request["arguments"].(map[string]any)["another"] = true
					member.PostJSON(methods, request).AssertStatus(cases.Retryable.ChangedInput)
					request["arguments"].(map[string]any)["another"] = false
					state["name"] = "Changed"
					member.PostJSON(methods, request).AssertStatus(cases.Retryable.ChangedInput)
				}

				// Revoke access for the same user who obtained the signed methods URL.
				allowed = false
				member.Get(visit.List).AssertOK().AssertProp("page.headerActions.0.hidden", true).AssertPropMissing("page.headerActions.0.props.url")
				member.Get(link).AssertStatus(cases.Denied)
				member.PostJSON(methods, call("headerActions.help", "action", nil, nil)).AssertStatus(cases.Denied)
				member.PostJSON(methods, request).AssertStatus(cases.Denied)
				allowed = true
			}
			client.AssertDatabaseCount("projects", 4)
			if present, err := schema.HasTable(client.Context(), "filament_action_receipts"); err != nil || present != retryable {
				t.Fatalf("got receipts table %v, %v, want %v", present, err, retryable)
			}
		})
	}
}

func allowCreateResult(context.Context, *project, filament.ActionRequest[map[string]any]) error {
	return nil
}

func TestRetryableCreatePageClaimsBeforeStoringUploadsAndRefillsOnlyTheNewDraft(t *testing.T) {
	var stores, transforms, validations, fills int
	name := forms.NewTextInput("name").Default("Draft").SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
		transforms++
		return value, nil
	})
	file := forms.NewFileUpload("status").Upload(documents()).SaveUploadedFileUsing(func(ctx *filament.Context, reference string) (string, error) {
		stores++
		return filament.ActionReceiptID(ctx), nil
	})
	create := actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(allowCreateResult).AfterFormValidated(func(*filament.Context) error {
		validations++
		return nil
	}).BeforeFormFilled(func(*filament.Context) error {
		fills++
		return nil
	}).AfterFormFilled(func(ctx *filament.Context) error {
		ctx.Set("name", ctx.String("name")+"!")
		return nil
	})
	projects := filament.NewResource[project]().Form(filament.NewSchema(name, file)).Actions(create).
		Pages(map[string]*filament.Page{"create": filament.NewCreateRecord("/create")})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
	methods := client.Get("/app/projects/create").AssertOK().AssertProp("page.schema.0.props.state.name", "Draft!").Prop[string]("page.methodsUrl")
	upload := uploadFile(client, methods, "create.status", webtest.FakeImage("file", "cover.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	arguments := map[string]any{"requestId": "upload", "another": true}
	request := call("create", "submit", arguments, map[string]any{"name": "Atlas", "status": upload.Reference})
	client.PostJSON(methods, request).AssertOK().AssertJSONPath("submitted.state.name", "Draft!").AssertJSONPath("notifications.0.title", "Created")
	client.PostJSON(methods, request).AssertOK().AssertJSONPath("submitted.schema.0.key", "create.name").AssertJSONMissingPath("actionSuccess")
	arguments["another"] = false
	client.PostJSON(methods, request).AssertStatus(409)
	if stores != 1 || transforms != 1 || validations != 1 || fills != 2 {
		t.Fatalf("got %d stores, %d transforms, %d validation hooks and %d fills, want 1, 1, 1 and 2", stores, transforms, validations, fills)
	}
	client.AssertDatabaseCount("projects", 1)
	upload = uploadFile(client, methods, "create.status", webtest.FakeImage("file", "next.png", 8, 8)).AssertCreated().JSON[filament.UploadFile]()
	client.PostJSON(methods, call("create", "submit", map[string]any{"requestId": "next"}, map[string]any{"name": "Beacon", "status": upload.Reference})).
		AssertOK().AssertJSONPath("submitted.state.name", "Draft!").AssertJSONMissingPath("actionSuccess.redirectUrl")
	client.AssertDatabaseCount("projects", 2)
}

func TestCreatePageKeepsMovedFilesAfterCommit(t *testing.T) {
	for _, failure := range []string{"callback", "receipt"} {
		t.Run(failure, func(t *testing.T) {
			policy := documents().Disk("public").GetUploadedFileNameForStorageUsing(func(*filament.Context, filament.UploadFile) (string, error) {
				return "cover", nil
			})
			create := actions.NewCreateAction().After(func(ctx *filament.Context) error {
				if failure == "callback" {
					return db.AfterCommit(ctx, func(context.Context) error { return filament.ErrActionFailed })
				}
				_, err := filament.ResolveActionReceipt(ctx, filament.ActionReceiptID(ctx), "success", "Already settled", nil)

				return err
			})
			arguments := map[string]any{}
			if failure == "receipt" {
				create.Retryable(true).AuthorizeResultUsing(allowCreateResult)
				arguments["requestId"] = "move"
			}
			projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewFileUpload("name").Upload(policy).MoveFiles(true))).Actions(create).
				Pages(map[string]*filament.Page{"create": filament.NewCreateRecord("/create")})
			client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
			const path = "/app/projects/create"
			photo := webtest.FakeImage("file", "cover.png", 8, 8)
			upload := uploadFile(client, path, "create.name", photo).AssertCreated().JSON[filament.UploadFile]()
			request := call("create", "submit", arguments, map[string]any{"name": upload.Reference})
			response := client.PostJSON(path, request).AssertOK()
			if failure == "receipt" {
				response.AssertJSONPath("outcome", "unknown")
			} else {
				response.AssertJSONPath("savedWithoutReload", true)
			}
			client.AssertDatabaseHas("projects", db.Values{"name": "cover.png"})
			client.Disk("public").AssertContents("cover.png", string(photo.Content))
		})
	}
}

func TestRetryableCreatePageRunsTheRegisteredInsertOnceForConcurrentSubmissions(t *testing.T) {
	var calls atomic.Int32
	create := actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(allowCreateResult).CreateAnother(false).WithoutSuccessRedirectURL().Using(func(ctx *filament.Context, record *project) error {
		calls.Add(1)
		if !db.InTransaction(ctx) || filament.ActionReceiptID(ctx) == "" {
			t.Error("custom insert ran without a transaction or receipt")
		}

		return model.Create(ctx, record)
	})
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(create)
	form, err := projects.GetCreateFormContentComponent()
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{
		"index":  filament.NewListRecords("/").Content(filament.NewSchema(schemas.NewText("Projects"))),
		"create": filament.NewCreateRecord("/create").Content(filament.NewSchema(schemas.NewText("Projects"), form)),
	})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
	methods := client.Get("/app/projects/create").AssertOK().AssertPropCount("page.schema.1.schema.1.schema", 1).
		AssertProp("page.schema.1.schema.1.schema.0.props.label", "Cancel").Prop[string]("page.methodsUrl")
	request := call("create", "submit", map[string]any{"requestId": "one"}, map[string]any{"name": "Atlas"})
	responses := make(chan *webtest.Response, 2)
	for range 2 {
		go func() { responses <- client.WithContext(db.Concurrent).PostJSON(methods, request) }()
	}
	var successes int
	for range 2 {
		response := (<-responses).AssertOK().AssertJSONMissingPath("actionSuccess.redirectUrl")
		if _, notified := response.JSON[map[string]any]()["notifications"]; notified {
			response.AssertJSONPath("notifications.0.title", "Created")
			successes++
		}
	}
	if calls.Load() != 1 || successes != 1 {
		t.Fatalf("got %d custom inserts and %d successes, want one each", calls.Load(), successes)
	}
	client.AssertDatabaseCount("projects", 1)
}

func TestRetryableCreatePageRejectsDirectSubmission(t *testing.T) {
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewCreateAction().Retryable(true).AuthorizeResultUsing(allowCreateResult))
	form, err := projects.GetCreateFormContentComponent()
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"create": filament.NewCreateRecord("/create").Content(filament.NewSchema(form.SubmitDirectly(true)))})
	if err := startupError(filament.NewPanel("app").Resources(projects)); err == nil || !strings.Contains(err.Error(), "SubmitDirectly") {
		t.Fatalf("expected SubmitDirectly to be rejected, got %v", err)
	}
}

func TestCreatePageRejectsActionsThatRequireApproval(t *testing.T) {
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewCreateAction().RequiresApproval(actions.NewApproval()))
	if _, err := projects.GetCreateFormContentComponent(); err == nil || !strings.Contains(err.Error(), "requires approval") {
		t.Fatalf("got %v, want create page approval rejection", err)
	}
}

func TestCreatePageChecksBothPoliciesWithCustomContent(t *testing.T) {
	help := actions.NewAction("help").Action(filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "Help", nil }))
	projects := filament.NewResource[project]().
		AuthorizeResourceUsing(func(ctx context.Context) error { return auth.Allow(auth.ID(ctx) != "8") }).
		AuthorizeCreateUsing(func(ctx context.Context) error { return auth.Allow(auth.ID(ctx) != "9") }).
		Pages(map[string]*filament.Page{"create": filament.NewCreateRecord("/new").Content(filament.NewSchema(help))})
	client := newClient(t, filament.NewPanel("app").Resources(projects))
	const path = "/app/projects/new"
	request := call("help", "action", nil, nil)
	client.GetJSON(path).AssertUnauthorized()
	client.PostJSON(path, request).AssertUnauthorized()
	client.ActingAs(&projectUser{ID: 7}).PostJSON(path, request).AssertOK().AssertJSONPath("result", "Help")
	for _, id := range []int64{8, 9} {
		blocked := client.ActingAs(&projectUser{ID: id})
		blocked.Get(path).AssertForbidden()
		blocked.PostJSON(path, request).AssertForbidden()
	}
}
