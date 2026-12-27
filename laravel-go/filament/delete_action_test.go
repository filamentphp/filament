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
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/eventtest"
	"go.laravel.com/model"
)

type deleteActionCase struct {
	Label, Heading, Color, Notification, Failure, Missing string
	Cases                                                 []struct {
		Path, Redirect string
		Remaining      []int64
	}
}

func deleteActionExample(t *testing.T) deleteActionCase {
	t.Helper()
	data, err := os.ReadFile("../../conformance/delete-action.json")
	if err != nil {
		t.Fatal(err)
	}
	var example deleteActionCase
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

func TestDeleteActionUsesTheCurrentTenantsRecordAndRedirectsToItsIndex(t *testing.T) {
	example := deleteActionExample(t)
	projects := filament.NewResource[tenantProject]().Slug("projects").ModelLabel("project").Actions(actions.NewDeleteAction())
	button, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{
		"index": filament.NewResourcePage("/"),
		"view":  filament.NewResourcePage("/{record}").HeaderActions(button),
	})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
	client := newClient(t, panel)
	events := eventtest.New(client, eventtest.Only(model.Deleted[tenantProject]{}))
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	request := call("headerActions.delete", "action", map[string]any{"record": 13}, nil)
	const action = "page.headerActions.0."
	for _, visit := range example.Cases {
		url := member.Get(visit.Path).AssertOK().AssertProp(action+"props.label", example.Label).
			AssertProp(action+"props.color", example.Color).AssertProp(action+"props.requiresConfirmation", true).
			AssertProp(action+"props.keyBindings.0", "mod+d").AssertProp(action+"props.successNotificationTitle", example.Notification).
			AssertProp(action+"props.successRedirectUrl", visit.Redirect).AssertProp(action+"surfaces.modal.props.heading", example.Heading).
			AssertProp(action+"surfaces.modal.props.icon", filament.HeroiconOutlinedTrash).
			AssertProp(action+"surfaces.modal.props.submitActionLabel", example.Label).Prop[string]("page.methodsUrl")
		member.PostJSON(url, request).AssertOK().AssertJSONMissingPath("outcome")
		remaining, err := db.Table("tenant_projects").OrderBy("id").Pluck[int64](client.Context(), "id")
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, remaining, visit.Remaining)
		member.PostJSON(url, request).AssertOK().AssertJSONPath("outcome", "failure").AssertJSONPath("message", example.Missing)
	}
	events.AssertDispatchedTimes[model.Deleted[tenantProject]](len(example.Cases))
}

func TestDeleteActionRejectsStaleOrMissingReadsBeforeRunningAnyHook(t *testing.T) {
	var attempts int
	remove := actions.NewDeleteAction().RequiresReadIdentifier(true).Before(func(*filament.Context) error {
		attempts++
		return nil
	})
	projects := filament.NewResource[project]().Actions(remove).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil })
	button, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	other, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	other.Key("other").Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) {
		return &project{ID: 2}, nil
	}))
	hidden, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button, other, hidden.Key("hidden").Hidden(true))})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	if err := model.Create(ctx, &project{ID: 1, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/projects/1"
	read := func() string {
		return client.Get(path).AssertOK().AssertPropMissing("page.headerActions.1.props.successRedirectUrl").
			Prop[string]("page.headerActions.0.props.arguments.readIdentifier")
	}
	previous := read()
	client.PostJSON(path, call("headerActions.hidden", "action", map[string]any{"readIdentifier": previous}, nil)).AssertNotFound()
	if _, err := db.Table("projects").WhereEq("id", 1).Update(ctx, db.Values{"name": "Changed"}); err != nil {
		t.Fatal(err)
	}
	if _, err := remove.Run(ctx, projects, 1); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want missing read rejection", err)
	}
	for _, arguments := range []map[string]any{nil, {"readIdentifier": previous}, {"readIdentifier": false}} {
		client.PostJSON(path, call("headerActions.delete", "action", arguments, nil)).AssertOK().AssertJSONPath("outcome", "failure")
	}
	client.PostJSON(path, call("headerActions.delete", "action", map[string]any{"readIdentifier": read()}, nil)).AssertOK().AssertJSONMissingPath("outcome")
	if attempts != 1 {
		t.Fatalf("got %d attempts, want 1", attempts)
	}
	if _, err := remove.Run(ctx, projects, 1); !db.IsNotFound(err) {
		t.Fatalf("got %v, want a missing record", err)
	}
}

func TestDeleteActionLocksAndAuthorizesAFreshSubjectBeforeHooksOnThePageAndInRun(t *testing.T) {
	var calls []string
	var locked bool
	remove := actions.NewDeleteAction().DatabaseTransaction(false).RequiresConfirmation(false).WithoutSuccessNotificationTitle().
		Before(func(ctx *filament.Context) error {
			record, err := ctx.Subject[project]()
			if err != nil || record == nil || record.Name != "Fresh" || !db.InTransaction(ctx) || !locked {
				t.Errorf("got %+v, %v, locked %v, want a locked fresh project in a transaction", record, err, locked)
			}
			calls = append(calls, "before")

			return nil
		}).
		Using(func(ctx *filament.Context, record *project) error {
			calls = append(calls, "using")
			record.Status = "archived"

			return model.Save(ctx, record)
		}).
		After(func(ctx *filament.Context) error {
			record, err := ctx.Subject[project]()
			calls = append(calls, record.Status)

			return err
		})
	projects := scopedProjects().Actions(remove)
	button, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	button.AuthorizeUsing(func(*filament.Context) error { return nil })
	subject := filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) {
		return &project{ID: 42, Name: "Stale"}, nil
	})
	menuButton, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	menu := actions.NewActionGroup("tools").Actions([]filament.Component{menuButton.Icon("custom-trash")})
	page := filament.NewPage("edit").Content(filament.NewSchema(button, menu).Subject(subject))
	client := newAppWithQueryListener(t, false, func(ctx context.Context, query db.ExecutedQuery) {
		sql := strings.ToLower(query.SQL)
		if strings.Contains(sql, "projects") && (strings.Contains(sql, "for update") || query.Dialect == db.SQLite && strings.Contains(sql, "0 = 1")) {
			locked = db.InTransaction(ctx)
		}
	}, filament.NewPanel("admin").Pages(page).Resources(projects))
	editor := client.ActingAs(&projectUser{ID: 7, OrganizationID: 1})
	ctx := editor.Context()
	if err := model.Create(ctx, &project{ID: 42, Name: "Fresh", OrganizationID: 1}); err != nil {
		t.Fatal(err)
	}
	request := call("delete", "action", nil, nil)
	deny := auth.Allow(false)
	projects.AuthorizeResourceUsing(func(context.Context) error { return deny })
	if _, err := remove.Run(ctx, projects, 42); !errors.Is(err, deny) {
		t.Fatalf("got %v, want the resource denial", err)
	}
	projects.AuthorizeResourceUsing(func(context.Context) error { return nil })
	projects.AuthorizeDeleteUsing(func(_ context.Context, record *project) error {
		if record.Name == "Fresh" {
			return deny
		}

		return nil
	})
	editor.PostJSON(editPage, request).AssertForbidden()
	if _, err := remove.Run(ctx, projects, 42); !errors.Is(err, deny) {
		t.Fatalf("got %v, want the delete denial", err)
	}
	projects.AuthorizeDeleteUsing(func(context.Context, *project) error { return nil })
	editor.Get(editPage).AssertOK().AssertProp("page.schema.0.props.requiresConfirmation", false).
		AssertProp("page.schema.0.props.action.method", "action").AssertProp("page.schema.1.schema.0.props.icon", "custom-trash").
		AssertPropMissing("page.schema.0.props.successRedirectUrl").AssertPropMissing("page.schema.0.props.successNotificationTitle")
	if _, err := remove.RunWithReadIdentifier(ctx, projects, 42, "stale"); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want stale record", err)
	}
	locked = false
	editor.PostJSON(editPage, request).AssertOK().AssertJSONMissingPath("outcome")
	locked = false
	if success, err := remove.Run(ctx, projects, 42); !success || err != nil {
		t.Fatalf("got %v, %v, want success", success, err)
	}
	assertJSONEqual(t, calls, []string{"before", "using", "archived", "before", "using", "archived"})
	client.AssertDatabaseHas("projects", db.Values{"id": 42, "status": "archived"})
}

func TestDeleteActionCommitsReportedFeedbackButRollsBackReturnedFailures(t *testing.T) {
	remove := actions.NewDeleteAction().After(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}
		switch record.Status {
		case "failure":
			ctx.Failure("Reported")
		case "partialSuccess":
			ctx.PartialSuccess("Reported")
		case "unknown":
			ctx.Unknown("Reported")
		case "rollback":
			return filament.ErrActionFailed
		case "late":
			return db.AfterCommit(ctx, func(context.Context) error { return filament.ErrActionFailed })
		}

		return nil
	})
	projects := filament.NewResource[project]().Actions(remove)
	button, err := actions.Lookup(projects, "delete")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(projects)).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	for _, test := range []struct{ status, outcome string }{
		{"failure", "failure"}, {"partialSuccess", "partialSuccess"}, {"unknown", "unknown"}, {"rollback", "failure"}, {"late", "unknown"},
	} {
		for _, direct := range []bool{true, false} {
			record := &project{Status: test.status}
			if err := model.Create(ctx, record); err != nil {
				t.Fatal(err)
			}
			if direct {
				success, err := remove.Run(ctx, projects, record.ID)
				if success {
					t.Fatalf("got success for %s", test.status)
				}
				switch test.status {
				case "late":
					if _, ok := errors.AsType[*db.AfterCommitError](err); !ok {
						t.Fatalf("got %v, want an after-commit failure", err)
					}
				case "rollback":
					if !errors.Is(err, filament.ErrActionFailed) {
						t.Fatalf("got %v, want a rolled-back failure", err)
					}
				default:
					if err != nil {
						t.Fatalf("got %v, want feedback without an error", err)
					}
				}
			} else {
				client.PostJSON(fmt.Sprintf("/admin/projects/%d", record.ID), call("headerActions.delete", "action", nil, nil)).AssertOK().AssertJSONPath("outcome", test.outcome)
			}
			if test.status == "rollback" {
				client.AssertDatabaseHas("projects", db.Values{"id": record.ID})
			} else {
				client.AssertDatabaseMissing("projects", db.Values{"id": record.ID})
			}
		}
	}
}

func TestDeleteActionRollsBackConstraintFailuresAndNeverRetriesAfterCommit(t *testing.T) {
	example := deleteActionExample(t)
	var attempts int
	remove := actions.NewDeleteAction().Before(func(ctx *filament.Context) error {
		attempts++
		return model.Create(ctx, &project{Name: "Deleting"})
	}).After(func(ctx *filament.Context) error {
		return db.AfterCommit(ctx, func(context.Context) error { return &db.NotFoundError{} })
	})
	articles := filament.NewResource[persistedArticle]().Slug("articles").Actions(remove)
	button, err := actions.Lookup(articles, "delete")
	if err != nil {
		t.Fatal(err)
	}
	articles.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(articles)).ActingAs(&projectUser{ID: 7})
	for _, id := range []int64{1, 2} {
		if err := model.Create(client.Context(), &persistedArticle{ID: id}); err != nil {
			t.Fatal(err)
		}
	}
	if err := model.Create(client.Context(), &persistedNote{ArticleID: 1}); err != nil {
		t.Fatal(err)
	}
	client.Get("/admin/articles/1").AssertOK().AssertProp("page.headerActions.0.props.successRedirectUrl", "/admin")
	request := call("headerActions.delete", "action", nil, nil)
	client.PostJSON("/admin/articles/1", request).AssertOK().AssertJSONPath("outcome", "failure").AssertJSONPath("message", example.Failure)
	client.AssertDatabaseCount("projects", 0).AssertDatabaseCount("persisted_articles", 2)
	client.PostJSON("/admin/articles/2", request).AssertOK().AssertJSONPath("outcome", "unknown")
	client.AssertDatabaseCount("projects", 1).AssertDatabaseCount("persisted_articles", 1)
	if attempts != 2 {
		t.Fatalf("got %d attempts, want 2", attempts)
	}
}
