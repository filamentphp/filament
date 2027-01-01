package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/ai"
	"go.laravel.com/aitest"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/queuetest"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func (a *agentApp) taskReply() map[string]string {
	a.t.Helper()
	requests := a.fake.Requests()
	messages := requests[len(requests)-1].Request.Messages
	results := messages[len(messages)-1].ToolResults()
	var output map[string]string
	if len(results) != 1 || results[0].IsError || json.Unmarshal(results[0].Output, &output) != nil {
		a.t.Fatalf("expected an authorized tool result, got %+v", results)
	}

	return output
}

func TestAgentTasksResumeAfterSignOutAsRequesterNotAssignee(t *testing.T) {
	shared := true
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).Tasks(true).
			AuthorizeUsing(func(_ *filament.Context, user *panelUser) error { return auth.Allow(user.ID == 1 || user.ID == 2) }).
			TaskAudienceUsing(func(ctx *filament.Context) ([]panelUser, error) {
				if !shared {
					return nil, nil
				}
				query, err := ctx.NewQuery[panelUser]()
				if err != nil {
					return nil, err
				}

				return query.OrderBy("id").Get(ctx)
			}))
	})
	jobs := queuetest.New(app.client)
	fixture := app.cases.Task
	app.fake.Respond(aitest.Call("askUser", map[string]string{"question": fixture.Question}), aitest.Text(fixture.Result))
	alice := app.visit(app.as(1), "projects/1")
	source := alice.agent.Source
	if source.Audience != nil || source.Tasks.Audience == nil {
		t.Fatalf("unexpected audience: %+v", source)
	}
	request := map[string]any{"source": source.Key, "question": fixture.Request, "audience": source.Tasks.Audience.Key, "choices": source.Defaults}
	alice.ask("delegate", request).AssertStatus(422)
	delete(request, "choices")
	queued := result(alice.ask("delegate", request)).Result
	if queued.Task.Status != "queued" || queued.Task.Requester != "Alice" {
		t.Fatalf("queued: %+v", queued.Task)
	}
	first := jobs.Pushed[any]()[0].Job
	app.client.Attempt(first).AssertSucceeded()
	open := map[string]any{"id": queued.ID}
	waiting := result(alice.ask("open", open)).Result
	if waiting.Task.Status != fixture.Waiting || !waiting.Task.CanAnswer || waiting.Task.Questions[0].Question != fixture.Question || waiting.Task.Assignees[0].Name != "Bob" {
		t.Fatalf("waiting: %+v", waiting.Task)
	}
	bob := app.visit(app.as(2), "home")
	answer := map[string]any{"id": queued.ID, "revision": waiting.Revision, "answer": fixture.Answer}
	bob.ask("answer", answer).AssertStatus(403)
	assigned := result(alice.ask("assign", map[string]any{"id": queued.ID, "revision": waiting.Revision, "assignee": waiting.Task.Assignees[0].Key})).Result
	answer["revision"] = assigned.Revision
	alice.ask("answer", answer).AssertStatus(409)
	bob.ask("cancel", answer).AssertStatus(403)
	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"name": "Private change"}); err != nil {
		t.Fatal(err)
	}
	bob.ask("answer", answer).AssertOK()
	bob.ask("answer", answer).AssertStatus(fixture.Replay)
	app.client.Attempt(first).AssertSucceeded()
	if len(app.fake.Requests()) != 1 {
		t.Fatal("redelivery claimed a later run")
	}
	app.client.Attempt(jobs.Pushed[any]()[1].Job).AssertSucceeded()
	completed := result(bob.ask("open", open)).Result
	if !completed.ReadOnly || completed.Task.Status != fixture.Completed || completed.Task.Result != fixture.Result || completed.Task.Questions[0].AnsweredBy != "Bob" {
		t.Fatalf("completed: %+v", completed.Task)
	}
	if reply := app.taskReply(); reply["answer"] != fixture.Answer || len(reply) != 1 {
		t.Fatalf("unexpected shared reply: %v", reply)
	}
	for _, call := range app.fake.Requests() {
		if !slices.Equal(toolNames(call), []string{"askUser"}) {
			t.Fatalf("unexpected shared tools: %v", toolNames(call))
		}
	}
	shared = false
	alice.ask("open", open).AssertStatus(404)
	bob.ask("open", open).AssertStatus(404)
}

func TestAgentTaskWarnsOnChangedSelectedValuesAndHonorsCancellation(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).Tasks(func(*filament.Context) (bool, error) { return true, nil }))
	})
	fixture := app.cases.Task
	app.fake.Respond(aitest.Call("askUser", map[string]string{"question": fixture.Question}), aitest.Text(fixture.Result))
	page := app.visit(app.as(1), "projects/1")
	request := map[string]any{"source": page.agent.Source.Key, "question": fixture.Request, "choices": page.agent.Source.Defaults}
	waiting := result(page.ask("delegate", request)).Result
	if waiting.Task.Status != fixture.Waiting {
		t.Fatalf("waiting: %+v", waiting.Task)
	}
	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"name": "Updated"}); err != nil {
		t.Fatal(err)
	}
	completed := result(page.ask("answer", map[string]any{"id": waiting.ID, "revision": waiting.Revision, "answer": fixture.Answer})).Result
	if completed.Task.Status != fixture.Completed || app.taskReply()["warning"] == "" {
		t.Fatalf("expected a warning on resume: %+v", completed.Task)
	}
	jobs := queuetest.New(app.client)
	queued := result(page.ask("delegate", request)).Result
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		running := result(page.ask("open", map[string]any{"id": queued.ID})).Result
		cancel := result(page.ask("cancel", map[string]any{"id": running.ID, "revision": running.Revision})).Result
		if cancel.Task.Status != "cancelling" {
			t.Fatalf("expected cancellation requested, got %+v", cancel.Task)
		}

		return aitest.Text("Do not release this"), nil
	})
	app.client.Attempt(jobs.Pushed[any]()[0].Job).AssertSucceeded()
	stopped := result(page.ask("open", map[string]any{"id": queued.ID})).Result
	if stopped.Task.Status != "stopped" || stopped.Task.Result != "" {
		t.Fatalf("expected stopped without result, got %+v", stopped.Task)
	}
}

func TestAgentTaskFailsRatherThanStopsWhenItsWorkerFailsWhileCancelling(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).Tasks(true))
	})
	page := app.visit(app.as(1), "projects/1")
	jobs := queuetest.New(app.client)
	queued := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request})).Result
	job := jobs.Pushed[any]()[0].Job
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		running := result(page.ask("open", map[string]any{"id": queued.ID})).Result
		page.ask("cancel", map[string]any{"id": running.ID, "revision": running.Revision}).AssertOK()
		// The queue gives up on a worker that never returns, such as one past its timeout.
		if err := job.(interface {
			Failed(context.Context, error) error
		}).Failed(app.client.Context(), errors.New("worker lost")); err != nil {
			t.Fatal(err)
		}

		return aitest.Text("Do not release this"), nil
	})
	app.client.Attempt(job).AssertSucceeded()
	failed := result(page.ask("open", map[string]any{"id": queued.ID})).Result
	if failed.Task.Status != "failed" || failed.Task.Result != "" {
		t.Fatalf("expected a failed task without result, got %+v", failed.Task)
	}
}

func (a *agentApp) setRequesterMembership(role string) {
	a.t.Helper()
	if _, err := db.Table("panel_users").WhereEq("id", 1).Update(a.client.Context(), db.Values{"membership": role}); err != nil {
		a.t.Fatal(err)
	}
}

func TestAgentTaskReadsPageValuesWithTheRequesterReloadedAfterInference(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		values := agents.NewAgentContext().DefaultPage(func(ctx *filament.Context) (map[string]any, error) {
			budget := "redacted"
			if auth.User[panelUser](ctx).Membership == "editor" {
				budget = "42000"
			}

			return map[string]any{"budget": budget}, nil
		})
		projects.Agent(agents.NewAgent(projectAssistant).Tasks(true)).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").AgentContext(values)})
	})
	app.setRequesterMembership("editor")
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		if len(app.fake.Requests()) == 1 {
			app.setRequesterMembership("viewer")
			return readItem("1:original:page:budget"), nil
		}

		return aitest.Text("No budget available"), nil
	})
	page := app.visit(app.as(1), "projects/1")
	completed := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": "Read the budget", "choices": page.agent.Source.Defaults})).Result
	if completed.Task.Status != "completed" || app.taskReply()["value"] != "redacted" {
		t.Fatalf("read with the original editor role: %+v", completed.Task)
	}
}

func TestAgentTaskDoesNotInvokeApplicationToolsWithStaleMembership(t *testing.T) {
	for _, mode := range []string{"fixed", "factory"} {
		t.Run(mode, func(t *testing.T) {
			called := false
			app := newAgentApp(t, func(projects *filament.Resource[project]) {
				agent := agents.NewAgent(projectAssistant).Tasks(true)
				tools := func(role string) []ai.Tool {
					return []ai.Tool{ai.Function("membership", "Read current membership.", func(ctx context.Context, _ struct{}) (map[string]string, error) {
						called = true
						if _, ok := ai.ToolContextFrom(ctx); !ok {
							t.Error("lost the SDK invocation context")
						}
						if role == "" {
							role = auth.User[panelUser](ctx).Membership
						}

						return map[string]string{"role": role}, nil
					}).WithSchema(ai.NoInput)}
				}
				if mode == "fixed" {
					agent.Tools(tools(""))
				} else {
					agent.Tools(func(ctx *filament.Context) ([]ai.Tool, error) {
						return tools(auth.User[panelUser](ctx).Membership), nil
					})
				}
				projects.Agent(agent)
			})
			app.setRequesterMembership("editor")
			app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
				if len(app.fake.Requests()) == 1 {
					app.setRequesterMembership("viewer")
					return aitest.Call("membership", nil), nil
				}

				return aitest.Text("Done"), nil
			})
			page := app.visit(app.as(1), "projects/1")
			run := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": "Check membership", "choices": []string{page.agent.Source.Choices[0].Key}})).Result
			if mode == "factory" {
				if called || run.Task.Status != "failed" {
					t.Fatalf("used a tool that captured the editor role: %+v", run.Task)
				}
			} else if !called || run.Task.Status != "completed" || app.taskReply()["role"] != "viewer" {
				t.Fatalf("tool did not see the current viewer role: %+v", run.Task)
			}
		})
	}
}

func TestAgentTasksOfferResourceToolsThatOnlyReadAndRecheckTheRequester(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Actions(actions.NewEditAction()).
			Agent(agents.NewAgent(projectAssistant).Tasks(true).ResourceTools(agents.NewResourceTools().Resource("projects", "read", "update")))
	})
	app.setRequesterMembership("editor")
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		if len(app.fake.Requests()) == 1 {
			app.setRequesterMembership("viewer")
			return aitest.Call("projects_read", map[string]string{"key": "1"}), nil
		}

		return aitest.Text("Done"), nil
	})
	page := app.visit(app.as(1), "projects/1")
	choices := map[string]string{}
	for _, choice := range page.agent.Source.Choices {
		if choice.Kind == "tool" {
			choices[choice.Field] = choice.Key
		}
	}
	delegate := func(tool string) *webtest.Response {
		return page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": "Read the project", "choices": []string{choices[tool]}})
	}
	delegate("projects_update").AssertStatus(422)
	// A resource tool acts as the requester it was built for, so a changed membership stops the task.
	if run := result(delegate("projects_read")).Result; run.Task.Status != "failed" {
		t.Fatalf("used a resource tool that captured the editor role: %+v", run.Task)
	}
	for _, request := range app.fake.Requests() {
		for _, message := range request.Request.Messages {
			for _, output := range message.ToolResults() {
				if !output.IsError {
					t.Fatalf("got tool result %s for a resource tool that captured the editor role", output.Output)
				}
			}
		}
	}
}

func TestAgentTaskHandlerSeesMembershipRevokedBeforeTheReceiptClaim(t *testing.T) {
	var role string
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			RecordHandler(func(ctx context.Context, _ *project) (bool, error) {
				if !db.InTransaction(ctx) || filament.ActionReceiptID(ctx) == "" {
					t.Error("lost the action transaction or receipt")
				}
				role = auth.User[panelUser](ctx).Membership

				return true, auth.Allow(role == "editor")
			}).
			AuthorizeResultUsing(func(ctx context.Context, _ *project, request filament.ActionRequest[struct{}]) error {
				if request.Input == nil {
					return nil
				}
				if auth.User[panelUser](ctx).Membership != "editor" {
					t.Error("the requester was not initially an editor")
				}
				_, err := db.Table("panel_users").WhereEq("id", 1).Update(ctx, db.Values{"membership": "viewer"})

				return err
			})
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"}))
	})
	app.setRequesterMembership("editor")
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync), aitest.Text("Done"))
	page := app.visit(app.as(1), "projects/1")
	pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	failed := result(page.ask("confirm", map[string]any{"id": pending.ID, "revision": pending.Revision})).Result
	if role != "viewer" || failed.Task.Status != "failed" || len(app.fake.Requests()) != 1 {
		t.Fatalf("handler saw %q and task was %+v", role, failed.Task)
	}
}

func TestAgentTaskConfirmsOnlyTheOriginalRecordAndNeverReplaysAnAttempt(t *testing.T) {
	calls := 0
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).RecordHandler(func(ctx context.Context, record *project) (bool, error) {
			calls++
			return true, auth.Allow(auth.ID(ctx) == "1" && record.ID == 1)
		}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions(func(*filament.Context) ([]string, error) {
			return []string{"sync", "unknown"}, nil
		}))
	})
	fixture := app.cases.Task
	page := app.visit(app.as(1), "projects/1")
	if actions := page.agent.Source.Tasks.Actions; len(actions) != 1 || actions[0].Key != "sync" || actions[0].Label != "Sync" {
		t.Fatalf("actions: %+v", page.agent.Source.Tasks)
	}
	request := map[string]any{"source": page.agent.Source.Key, "question": fixture.Request, "actions": []string{"unknown"}}
	page.ask("delegate", request).AssertStatus(422)
	request["actions"] = []string{"sync"}
	app.fake.Respond(aitest.Call("requestAction", fixture.Sync), aitest.Text("Reconsidered"), aitest.Call("requestAction", fixture.Sync), aitest.Text("Done"))
	stale := result(page.ask("delegate", request)).Result
	if stale.Task.Status != "confirming" || stale.Task.Confirmation.Action != "Sync" || !strings.HasSuffix(stale.Task.Confirmation.Target, " #1") || calls != 0 {
		t.Fatalf("confirmation: %+v", stale.Task)
	}
	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"budget": 600}); err != nil {
		t.Fatal(err)
	}
	reconsidered := result(page.ask("confirm", map[string]any{"id": stale.ID, "revision": stale.Revision})).Result
	if reconsidered.Task.Status != fixture.Completed || calls != 0 || !strings.Contains(app.taskReply()["outcome"], "reconsider") {
		t.Fatalf("stale action: %+v", reconsidered.Task)
	}
	confirming := result(page.ask("delegate", request)).Result
	jobs := queuetest.New(app.client)
	other := app.visit(app.as(1), "projects/2")
	confirm := map[string]any{"id": confirming.ID, "revision": confirming.Revision}
	other.ask("confirm", confirm).AssertOK()
	other.ask("confirm", confirm).AssertStatus(fixture.Replay)
	job := jobs.Pushed[any]()[0].Job
	app.client.Attempt(job).AssertSucceeded()
	app.client.Attempt(job).AssertSucceeded()
	completed := result(other.ask("open", map[string]any{"id": confirming.ID})).Result
	if completed.Task.Status != fixture.Completed || calls != 1 || len(completed.Task.Operations) != 1 || completed.Task.Operations[0].Outcome != "success" || app.taskReply()["outcome"] != "success" {
		t.Fatalf("calls %d, completed: %+v", calls, completed.Task)
	}
}

func TestAgentTaskInboxOnItsOriginalTablePageDoesNotRenderItself(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		table := tables.NewTable().Columns(tables.NewTextColumn("name")).
			Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil })
		projects.Agent(agents.NewAgent(projectAssistant).Tasks(true)).Pages(map[string]*filament.Page{
			"index": filament.NewResourcePage("/").AgentContext(agents.NewAgentContext().Table("table")).
				Content(filament.NewSchema(schemas.NewInbox().Sources(agents.TasksInbox()), table)),
		})
	})
	app.fake.Respond(aitest.Call("askUser", map[string]string{"question": app.cases.Task.Question}))
	page := app.visit(app.as(1), "projects")
	task := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request})).Result
	if task.Task.Status != "waiting" {
		t.Fatalf("expected an outstanding question: %+v", task.Task)
	}
	page.client.Get("/admin/projects").AssertOK().AssertSee("#filament-agent-task=" + task.ID)
}

func TestAgentTaskKeepsAuthorizedReceiptsAfterAnActionDisablesItself(t *testing.T) {
	disabled, visible, calls := false, true, 0
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			Disabled(func(*filament.Context) (bool, error) { return disabled, nil }).
			RecordHandler(func(ctx context.Context, _ *project) (filament.ActionReceipt, error) {
				calls++
				disabled = true

				return filament.AcceptAction(ctx)
			}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return auth.Allow(visible) })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"}))
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync), aitest.Text("Accepted"))
	page := app.visit(app.as(1), "projects/1")
	pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	completed := result(page.ask("confirm", map[string]any{"id": pending.ID, "revision": pending.Revision})).Result
	if completed.Task.Status != "completed" || calls != 1 || len(completed.Task.Operations) != 1 || completed.Task.Operations[0].Outcome != "accepted" {
		t.Fatalf("calls %d, task %+v", calls, completed.Task)
	}
	if app.taskReply()["outcome"] != "accepted" || slices.Contains(toolNames(app.fake.Requests()[1]), "requestAction") {
		t.Fatal("the agent should get the outcome but not another permission to run the action")
	}
	if items := result(page.ask("list", map[string]any{})).Result.Items; len(items) != 1 || items[0].ID != pending.ID {
		t.Fatalf("missing history: %+v", items)
	}
	visible = false
	page.ask("open", map[string]any{"id": pending.ID}).AssertNotFound()
	if items := result(page.ask("list", map[string]any{})).Result.Items; len(items) != 0 || calls != 1 {
		t.Fatalf("a task with a revoked result remained in history: %+v", items)
	}
}

func TestAgentTaskKeepsAConfirmationVisibleAndStoppableAfterARecordChangeHidesItsAction(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			Hidden(func(ctx *filament.Context) (bool, error) {
				record, err := ctx.Subject[project]()
				if err != nil {
					return false, err
				}

				return record.Name != "Atlas", nil
			}).
			RecordHandler(func(context.Context, *project) (bool, error) {
				t.Error("ran an action hidden by the record")
				return false, nil
			}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"}))
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync))
	page := app.visit(app.as(1), "projects/1")
	pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	if pending.Task.Status != "confirming" {
		t.Fatalf("confirmation: %+v", pending.Task)
	}
	if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"name": "Atlas UK"}); err != nil {
		t.Fatal(err)
	}
	if items := result(page.ask("list", map[string]any{})).Result.Items; len(items) != 1 || items[0].ID != pending.ID || items[0].TaskStatus != "confirming" {
		t.Fatalf("the confirmation left history: %+v", items)
	}
	opened := result(page.ask("open", map[string]any{"id": pending.ID})).Result
	if opened.Task.Confirmation.Action != "Sync" {
		t.Fatalf("confirmation details: %+v", opened.Task)
	}
	stopped := result(page.ask("cancel", map[string]any{"id": pending.ID, "revision": pending.Revision})).Result
	if stopped.Task.Status != "stopped" || len(app.fake.Requests()) != 1 {
		t.Fatalf("cancelled task: %+v", stopped.Task)
	}
}

func TestAgentTaskReconsidersOrDeclinesAConfirmationWhoseActionIsNoLongerOffered(t *testing.T) {
	offered := []string{"sync"}
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			RecordHandler(func(context.Context, *project) (bool, error) {
				t.Error("ran an action no longer offered")
				return false, nil
			}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions(func(*filament.Context) ([]string, error) { return offered, nil }))
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync), aitest.Text("Not synced"), aitest.Call("requestAction", app.cases.Task.Sync), aitest.Text("Declined"))
	page := app.visit(app.as(1), "projects/1")
	request := map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}}
	for _, method := range []string{"confirm", "decline"} {
		offered = []string{"sync"}
		pending := result(page.ask("delegate", request)).Result
		offered = nil
		completed := result(page.ask(method, map[string]any{"id": pending.ID, "revision": pending.Revision})).Result
		if completed.Task.Status != "completed" || len(completed.Task.Operations) != 0 {
			t.Fatalf("%s: %+v", method, completed.Task)
		}
		if outcome := app.taskReply()["outcome"]; method == "confirm" && !strings.Contains(outcome, "reconsider") || method == "decline" && outcome != "declined" {
			t.Fatalf("%s replied %q", method, outcome)
		}
	}
}

func TestAgentTaskShowsTheActionLabelForTheCurrentRecord(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			Label(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[project]()
				if err != nil {
					return "", err
				}

				return "Sync " + record.Name, nil
			}).
			RecordHandler(func(context.Context, *project) (bool, error) { return true, nil }).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"})).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").
				Content(filament.NewSchema(schemas.NewInbox().Sources(agents.TasksInbox())))})
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync), aitest.Text("Synced"))
	contract := compileContract(t, filepath.Join("..", "..", "conformance", "contract.schema.json"))
	page := app.visit(app.as(1), "projects/1")
	if actions := page.agent.Source.Tasks.Actions; len(actions) != 1 || actions[0].Key != "sync" || actions[0].Label != "Sync Atlas" {
		t.Fatalf("got actions %+v, want sync labelled Sync Atlas", actions)
	}
	inbox := page.client.Get("/admin/projects/1").AssertOK()
	problems := conforms(contract, "AgentProps", inbox.Prop[any]("panel.agent"), "$.props.panel.agent", nil)
	delegated := page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})
	pending := result(delegated).Result
	if pending.Task.Confirmation.Action != "Sync Atlas" || !strings.HasSuffix(pending.Task.Confirmation.Target, " #1") {
		t.Fatalf("confirmation: %+v", pending.Task.Confirmation)
	}
	page.client.Get("/admin/projects/1").AssertOK().AssertSee("Confirm Sync Atlas on " + pending.Task.Confirmation.Target)
	confirmed := page.ask("confirm", map[string]any{"id": pending.ID, "revision": pending.Revision})
	completed := result(confirmed).Result
	if operations := completed.Task.Operations; len(operations) != 1 || operations[0].Action != "Sync Atlas" || operations[0].Outcome != "success" {
		t.Fatalf("got operations %+v, want Sync Atlas with success", operations)
	}
	for _, response := range []*webtest.Response{delegated, confirmed} {
		task := response.JSON[struct {
			Result struct {
				Task any `json:"task"`
			} `json:"result"`
		}]().Result.Task
		problems = conforms(contract, "AgentTask", task, "$.result.task", problems)
	}
	if len(problems) > 0 {
		t.Fatal(strings.Join(problems, "\n"))
	}
}

func TestAgentTaskRechecksReceiptBeforeShowingAQuestionOrResumingSDKHistory(t *testing.T) {
	visible := true
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			RecordHandler(func(context.Context, *project) (bool, error) { return true, nil }).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return auth.Allow(visible) })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"})).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").
				Content(filament.NewSchema(schemas.NewInbox().Sources(agents.TasksInbox())))})
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync), aitest.Call("askUser", map[string]string{"question": "Sync succeeded. Continue?"}), aitest.Text("Not authorized"))
	page := app.visit(app.as(1), "projects/1")
	pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	waiting := result(page.ask("confirm", map[string]any{"id": pending.ID, "revision": pending.Revision})).Result
	answer := map[string]any{"id": pending.ID, "revision": waiting.Revision, "answer": "Yes"}
	page.client.Get("/admin/projects/1").AssertOK().AssertSee("Sync succeeded")
	visible = false
	page.client.Get("/admin/projects/1").AssertOK().AssertDontSee("Sync succeeded")
	page.ask("answer", answer).AssertNotFound()
	visible = true
	jobs := queuetest.New(app.client)
	page.ask("answer", answer).AssertOK()
	visible = false
	app.client.Attempt(jobs.Pushed[any]()[0].Job).AssertSucceeded()
	visible = true
	opened := result(page.ask("open", map[string]any{"id": pending.ID})).Result
	if len(app.fake.Requests()) != 2 || opened.Task.Status != "failed" || opened.Task.Result != "" {
		t.Fatalf("worker reused history without result access: %+v", opened.Task)
	}
}

func TestAgentTaskCanCancelBetweenReservingAnOperationAndClaimingItsReceipt(t *testing.T) {
	var cancel func()
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			RecordHandler(func(context.Context, *project) (bool, error) {
				t.Error("ran a cancelled operation")
				return false, nil
			}).
			AuthorizeResultUsing(func(_ context.Context, _ *project, request filament.ActionRequest[struct{}]) error {
				if request.Input != nil {
					cancel()
				}

				return nil
			})
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"}))
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync))
	page := app.visit(app.as(1), "projects/1")
	pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	jobs := queuetest.New(app.client)
	page.ask("confirm", map[string]any{"id": pending.ID, "revision": pending.Revision}).AssertOK()
	cancel = func() {
		running := result(page.ask("open", map[string]any{"id": pending.ID})).Result
		if len(running.Task.Operations) != 1 || running.Task.Operations[0].Outcome != "unavailable" {
			t.Fatalf("expected a reserved operation without a receipt: %+v", running.Task)
		}
		page.ask("cancel", map[string]any{"id": pending.ID, "revision": running.Revision}).AssertOK()
	}
	app.client.Attempt(jobs.Pushed[any]()[0].Job).AssertSucceeded()
	stopped := result(page.ask("open", map[string]any{"id": pending.ID})).Result
	if stopped.Task.Status != "stopped" || len(app.fake.Requests()) != 1 {
		t.Fatalf("cancelled task: %+v", stopped.Task)
	}
}

func TestAgentTaskAllowsOnlyOneReconsiderationWhenTheRecordKeepsChanging(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).RecordHandler(func(context.Context, *project) (bool, error) {
			t.Error("a stale request reached the handler")
			return false, nil
		}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"}))
	})
	page := app.visit(app.as(1), "projects/1")
	app.fake.RespondFunc(func(aitest.RecordedRequest) (aitest.Reply, error) {
		count := len(app.fake.Requests())
		if count > 2 {
			t.Error("unexpected extra continuation")
			return aitest.Text("Unexpected"), nil
		}
		if _, err := db.Table("projects").WhereEq("id", 1).Update(app.client.Context(), db.Values{"budget": count}); err != nil {
			return aitest.Reply{}, err
		}

		return aitest.Call("requestAction", app.cases.Task.Sync), nil
	})
	failed := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	if failed.Task.Status != "failed" || len(app.fake.Requests()) != 2 || !strings.Contains(app.taskReply()["outcome"], "reconsider") || len(failed.Task.Operations) != 0 {
		t.Fatalf("expected one reconsideration without execution: %+v", failed.Task)
	}
}

func TestAgentTaskConfirmationListsLabelledInputAndWhetherItsActionIsStillOffered(t *testing.T) {
	type input struct {
		Reference int64  `json:"reference"`
		Note      string `json:"note"`
	}
	offered := []string{"sync"}
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		sync := actions.NewAction("sync").Retryable(true).
			Schema([]filament.Component{forms.NewTextInput("reference").Label("External reference").Integer(), forms.NewTextInput("note")}).
			Handler(func(context.Context, *project, input) (bool, error) {
				t.Error("ran an action no longer offered")
				return false, nil
			}).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[input]) error { return nil })
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions(func(*filament.Context) ([]string, error) { return offered, nil }))
	})
	app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": "sync", "input": `{"reference":9007199254740991,"note":"Rush"}`}), aitest.Text("Not synced"))
	page := app.visit(app.as(1), "projects/1")
	pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	want := []agentTaskInput{{Label: "External reference", Value: "9007199254740991"}, {Label: "Note", Value: "Rush"}}
	if diff := gocmp.Diff(want, pending.Task.Confirmation.Input); diff != "" || !pending.Task.Confirmation.Available {
		t.Fatalf("confirmation input (-want +got):\n%s\navailable: %v", diff, pending.Task.Confirmation.Available)
	}
	offered = nil
	if opened := result(page.ask("open", map[string]any{"id": pending.ID})).Result; opened.Task.Confirmation.Available {
		t.Fatalf("got an available confirmation after its action was withdrawn: %+v", opened.Task.Confirmation)
	}
	completed := result(page.ask("confirm", map[string]any{"id": pending.ID, "revision": pending.Revision})).Result
	if completed.Task.Status != "completed" || len(completed.Task.Operations) != 0 {
		t.Fatalf("confirmed task: %+v", completed.Task)
	}
}

func TestAgentTaskRejectsTypedInputChangedByTheResultGuard(t *testing.T) {
	type input struct {
		Amount int `json:"amount"`
	}
	mutated := false
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		change := actions.NewAction("change").Retryable(true).
			Schema([]filament.Component{forms.NewTextInput("amount").Integer().Required(true)}).
			Handler(func(_ context.Context, _ *project, value input) (bool, error) {
				t.Errorf("applied an unconfirmed amount: %d", value.Amount)
				return false, nil
			}).
			AuthorizeResultUsing(func(_ context.Context, _ *project, request filament.ActionRequest[input]) error {
				if request.Input != nil {
					mutated = true
					request.Input.Amount = 200
				}

				return nil
			})
		projects.Actions(change).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"change"}))
	})
	app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": "change", "input": `{"amount":20}`}), aitest.Text("Reconsidered"))
	page := app.visit(app.as(1), "projects/1")
	confirmation := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": "Change amount", "actions": []string{"change"}})).Result
	if input := confirmation.Task.Confirmation.Input; len(input) != 1 || input[0] != (agentTaskInput{Label: "Amount", Value: "20"}) {
		t.Fatalf("confirmation: %+v", confirmation.Task)
	}
	completed := result(page.ask("confirm", map[string]any{"id": confirmation.ID, "revision": confirmation.Revision})).Result
	if !mutated || completed.Task.Status != "completed" || !strings.Contains(app.taskReply()["outcome"], "reconsider") {
		t.Fatalf("expected reconsideration without execution: %+v", completed.Task)
	}
}

func TestAgentTaskMapsTheConfirmedInputAndStillRequiresApproval(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	var applied string
	change := actions.NewAction("rename").Retryable(true).
		Schema([]filament.Component{forms.NewTextInput("name").Trim(true).Required(true)}).
		RequiresApproval(actions.NewApproval().
			AuthorizeDirectRunUsing(func(context.Context, *project, actions.ApprovalTarget) error { return nil }).
			RequiredWhen(func(_ context.Context, _ *project, value input) (bool, error) { return value.Name == "Atlas UK", nil }).
			AuthorizeRequestUsing(func(ctx context.Context, _ *project, target actions.ApprovalTarget) error {
				return auth.Allow(auth.ID(ctx) == "1" && target.Input["name"] == "Atlas UK")
			}).
			AuthorizeDecisionUsing(func(ctx context.Context, _ *project, _ actions.ApprovalTarget) error {
				return auth.Allow(auth.ID(ctx) == "2")
			})).
		Handler(func(_ context.Context, _ *project, value input) (bool, error) {
			applied = value.Name
			return true, nil
		}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[input]) error { return nil })
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		approve := actions.NewAction("approve").Action(filament.NewMethod(func(ctx *filament.Context, arguments struct {
			ID string `json:"id"`
		},
		) (any, error) {
			return nil, change.FindApproval(projects, arguments.ID).Approve(ctx)
		}))
		projects.Actions(change).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"rename"})).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").
				Content(filament.NewSchema(approve, schemas.NewInbox().Sources(agents.TasksInbox())))})
	})
	app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": "rename", "input": `{"name":" Atlas UK "}`}), aitest.Text("Renamed"))
	page := app.visit(app.as(1), "projects/1")
	confirmation := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": "Rename", "actions": []string{"rename"}})).Result
	if input := confirmation.Task.Confirmation.Input; confirmation.Task.Status != "confirming" || len(input) != 1 || input[0] != (agentTaskInput{Label: "Name", Value: "Atlas UK"}) {
		t.Fatalf("confirmation: %+v", confirmation.Task)
	}
	review := result(page.ask("confirm", map[string]any{"id": confirmation.ID, "revision": confirmation.Revision})).Result
	if review.Task.Status != "review" || applied != "" {
		t.Fatalf("review: %+v", review.Task)
	}
	// The reviewer sees the pending approval, so the requester's inbox waits for the decision.
	page.client.Get("/admin/projects/1").AssertOK().AssertDontSee("Check review of")
	row, err := db.Table("filament_approval_rounds").Select("id").First[struct{ ID string }](app.client.Context())
	if err != nil {
		t.Fatal(err)
	}
	// A replaced round leaves no reviewer to decide it, so the owner can still resume the task.
	supersede := func(at any) {
		if _, err := db.Table("filament_approval_rounds").Update(app.client.Context(), db.Values{"superseded_at": at}); err != nil {
			t.Fatal(err)
		}
	}
	supersede(time.Now())
	page.client.Get("/admin/projects/1").AssertOK().AssertSee("Check review of")
	supersede(nil)
	app.as(2).PostJSON(page.methods, call("approve", "action", map[string]any{"id": row.ID}, nil)).AssertOK()
	item := page.client.Get("/admin/projects/1").AssertOK().Prop[map[string]any]("page.schema.1.schema.0")
	if title := item["props"].(map[string]any)["title"]; title != "Check review of Rename on "+confirmation.Task.Confirmation.Target {
		t.Fatalf("got the title %v, want the review", title)
	}
	if diff := gocmp.Diff(app.cases.Task.Inbox.Review, inboxActions(item)); diff != "" {
		t.Fatalf("review actions (-want +got):\n%s", diff)
	}
	if description := item["schema"].([]any)[0].(map[string]any)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)["description"]; description != "Approved" {
		t.Fatalf("got the description %v, want the decision", description)
	}
	completed := result(page.ask("resume", map[string]any{"id": review.ID, "revision": review.Revision})).Result
	if completed.Task.Status != "completed" || applied != "Atlas UK" {
		t.Fatalf("applied %q, completed: %+v", applied, completed.Task)
	}
}

func TestAgentTaskStoresAConfirmedProposalOnTheRequestersBehalfForSomeoneElseToApply(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	var calls []string
	handle := func(ctx context.Context, record *project, value input) (bool, error) {
		calls = append(calls, auth.ID(ctx)+":"+value.Name)
		_, err := db.Table("projects").WhereEq("id", record.ID).Update(ctx, db.Values{"name": value.Name})

		return true, err
	}
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		// Applying the proposal hides the action, which must not make the resumed task stale.
		rename := actions.NewAction("rename").Retryable(true).
			Hidden(func(ctx *filament.Context) (bool, error) {
				record, err := ctx.Subject[project]()
				if err != nil {
					return false, err
				}

				return record.Name != "Atlas", nil
			}).
			Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
			RequiresApproval(actions.NewApproval().AppliedByReviewer(true).
				AuthorizeRequestUsing(func(context.Context, *project, actions.ApprovalTarget) error { return nil }).
				AuthorizeDecisionUsing(func(ctx context.Context, _ *project, _ actions.ApprovalTarget) error {
					return auth.Allow(auth.ID(ctx) == "2")
				})).
			Handler(handle).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[input]) error { return nil })
		// Nobody may request it, so no task can propose it.
		unrequestable := actions.NewAction("unrequestable").Retryable(true).
			Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
			RequiresApproval(actions.NewApproval().AppliedByReviewer(true)).
			Handler(handle).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[input]) error { return nil })
		record := filament.NewSubject[project]().ResolveUsing(func(ctx *filament.Context) (*project, error) {
			query, err := ctx.NewQuery[project]()
			if err != nil {
				return nil, err
			}
			found, err := query.Find(ctx, 1)

			return &found, err
		})
		projects.Actions(rename, unrequestable).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"rename", "unrequestable"})).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").
				Content(filament.NewSchema(schemas.NewTimeline().Subject(record).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(projects)}), schemas.NewInbox().Sources(actions.ApprovalsInbox(projects))))})
	})
	fixture := app.cases.Task.Proposal
	app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": fixture.Action, "input": fixture.Input}), aitest.Text("Proposed"))
	page := app.visit(app.as(1), "projects/1")
	if actions := page.agent.Source.Tasks.Actions; len(actions) != 1 || actions[0].Key != fixture.Action {
		t.Fatalf("got actions %+v, want the reviewer-applied action offered", actions)
	}
	confirmation := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{fixture.Action}})).Result
	if proposal := confirmation.Task.Confirmation.Proposal; confirmation.Task.Status != "confirming" || proposal == nil || !*proposal {
		t.Fatalf("got confirmation %+v, want a proposal", confirmation.Task)
	}
	rounds := func() []struct{ ID, Outcome, Agent *string } {
		t.Helper()
		rows, err := db.Table("filament_approval_rounds").Select("id", "outcome", "agent").Get[struct{ ID, Outcome, Agent *string }](app.client.Context())
		if err != nil {
			t.Fatal(err)
		}

		return rows
	}
	if len(rounds()) != 0 {
		t.Fatal("stored a proposal before the requester confirmed it")
	}
	review := result(page.ask("confirm", map[string]any{"id": confirmation.ID, "revision": confirmation.Revision})).Result
	stored := rounds()
	name, err := db.Table("projects").WhereEq("id", 1).Value[string](app.client.Context(), "name")
	if err != nil {
		t.Fatal(err)
	}
	if review.Task.Status != "review" || len(stored) != 1 || stored[0].Agent == nil || *stored[0].Agent != projectAssistant.Name() || name != "Atlas" || len(calls) != 0 {
		t.Fatalf("got task %+v, rounds %+v and name %q, want one agent proposal without a change", review.Task, stored, name)
	}
	id := *stored[0].ID
	entry := page.client.Get("/admin/projects/1").AssertOK().Prop[map[string]any]("page.schema.0.props.sources.0.entries.0.data")
	if entry["agent"] != true || entry["requester"] != "Alice" || entry["canDecide"] != false {
		t.Fatalf("got entry %v, want the requester's agent proposal without a decision", entry)
	}
	mount := map[string]any{"id": id, "explanation": "Checked"}
	open := func(user *laraveltest.Client) *webtest.Response {
		return user.PostJSON(page.methods, call("timeline", "prepareSurface", map[string]any{"surface": "applyApproval", "mount": mount}, nil))
	}
	open(page.client).AssertForbidden()
	bob := app.as(2)
	// The reviewer's inbox says the assistant proposed it, as the timeline does.
	item := bob.Get("/admin/projects/1").AssertOK().Prop[map[string]any]("page.schema.1.schema.0")
	if description := item["schema"].([]any)[0].(map[string]any)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)["description"]; description != "Rename · "+fixture.RequestedBy {
		t.Fatalf("got the description %v, want the assistant's byline", description)
	}
	form := open(bob).AssertOK().JSON[struct {
		Result struct {
			Schema []struct {
				Props reviewForm `json:"props"`
			} `json:"schema"`
		} `json:"result"`
	}]().Result.Schema[0].Props
	form.State["name"] = fixture.Name
	request := call("approval", "submit", map[string]any{}, form.State)
	request["editBaseline"] = form.EditBaseline
	apply := call("timeline", "applySurface", map[string]any{"surface": "applyApproval", "key": "applyApproval", "mount": mount, "request": request}, nil)
	page.client.PostJSON(page.methods, apply).AssertForbidden()
	bob.PostJSON(page.methods, apply).AssertOK()
	completed := result(page.ask("resume", map[string]any{"id": review.ID, "revision": review.Revision})).Result
	if completed.Task.Status != "completed" || len(completed.Task.Operations) != 0 || app.taskReply()["outcome"] != fixture.Outcome {
		t.Fatalf("got task %+v, want the applied outcome without an operation", completed.Task)
	}
	if stored := rounds(); !slices.Equal(calls, []string{"2:" + fixture.Name}) || len(stored) != 1 || stored[0].Outcome == nil || *stored[0].Outcome != fixture.Outcome {
		t.Fatalf("got calls %v and rounds %+v, want the reviewer's single application", calls, stored)
	}
}

func TestAgentTaskRunsAReviewerAppliedActionDirectlyWhenTheRequesterMaySkipReview(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	var calls []string
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		rename := actions.NewAction("rename").Retryable(true).
			Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
			RequiresApproval(actions.NewApproval().AppliedByReviewer(true).
				AuthorizeDirectRunUsing(func(context.Context, *project, actions.ApprovalTarget) error { return nil })).
			Handler(func(ctx context.Context, _ *project, value input) (bool, error) {
				calls = append(calls, auth.ID(ctx)+":"+value.Name)
				return true, nil
			}).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[input]) error { return nil })
		projects.Actions(rename).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"rename"}))
	})
	fixture := app.cases.Task.Proposal
	app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": fixture.Action, "input": fixture.Input}), aitest.Text("Renamed"))
	page := app.visit(app.as(1), "projects/1")
	confirmation := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{fixture.Action}})).Result
	if confirmation.Task.Status != "confirming" || confirmation.Task.Confirmation.Proposal != nil {
		t.Fatalf("got confirmation %+v, want a direct run", confirmation.Task)
	}
	completed := result(page.ask("confirm", map[string]any{"id": confirmation.ID, "revision": confirmation.Revision})).Result
	count, err := db.Table("filament_approval_rounds").Count(app.client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if completed.Task.Status != "completed" || count != 0 || !slices.Equal(calls, []string{"1:" + fixture.Name}) {
		t.Fatalf("got task %+v, %d rounds and calls %v, want the requester's direct run", completed.Task, count, calls)
	}
}

func TestAgentTaskReportsAProposalTheRecordAlreadyMatchesAsStale(t *testing.T) {
	type input struct {
		Name string `json:"name"`
	}
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		rename := actions.NewAction("rename").Retryable(true).
			Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
			RequiresApproval(actions.NewApproval().AppliedByReviewer(true).
				AuthorizeRequestUsing(func(context.Context, *project, actions.ApprovalTarget) error { return nil })).
			Handler(func(context.Context, *project, input) (bool, error) {
				t.Error("ran a proposal")
				return false, nil
			}).
			AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[input]) error { return nil })
		projects.Actions(rename).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"rename"}))
	})
	app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": "rename", "input": `{"name":"Atlas"}`}), aitest.Text("Unchanged"))
	page := app.visit(app.as(1), "projects/1")
	confirmation := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"rename"}})).Result
	if proposal := confirmation.Task.Confirmation.Proposal; proposal == nil || !*proposal {
		t.Fatalf("got confirmation %+v, want a proposal", confirmation.Task)
	}
	completed := result(page.ask("confirm", map[string]any{"id": confirmation.ID, "revision": confirmation.Revision})).Result
	count, err := db.Table("filament_approval_rounds").Count(app.client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if completed.Task.Status != "completed" || count != 0 || !strings.Contains(app.taskReply()["outcome"], "reconsider") {
		t.Fatalf("got task %+v and %d rounds, want a stale reply without a request", completed.Task, count)
	}
}

func TestAgentTaskMarksTheRequesterRunApprovalRequestsItMakes(t *testing.T) {
	sync := actions.NewAction("sync").Retryable(true).
		RequiresApproval(actions.NewApproval().
			AuthorizeRequestUsing(func(context.Context, *project, actions.ApprovalTarget) error { return nil }).
			AuthorizeDecisionUsing(func(context.Context, *project, actions.ApprovalTarget) error { return nil })).
		RecordHandler(func(context.Context, *project) (bool, error) { return true, nil }).
		AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"}))
	})
	app.fake.Respond(aitest.Call("requestAction", app.cases.Task.Sync))
	page := app.visit(app.as(1), "projects/1")
	confirmation := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
	if confirmation.Task.Status != "confirming" || confirmation.Task.Confirmation.Proposal != nil {
		t.Fatalf("got confirmation %+v, want a requester-run request", confirmation.Task)
	}
	if review := result(page.ask("confirm", map[string]any{"id": confirmation.ID, "revision": confirmation.Revision})).Result; review.Task.Status != "review" {
		t.Fatalf("review: %+v", review.Task)
	}
	if _, err := sync.RequestApproval(auth.WithUser(app.client.Context(), &panelUser{ID: 1}), app.projects, 1); err != nil {
		t.Fatal(err)
	}
	marked, err := db.Table("filament_approval_rounds").OrderBy("requested_at").Pluck[*string](app.client.Context(), "agent")
	if err != nil {
		t.Fatal(err)
	}
	if len(marked) != 2 || marked[0] == nil || *marked[0] != projectAssistant.Name() || marked[1] != nil {
		t.Fatalf("got agents %v, want only the task's request marked", marked)
	}
}

// inboxSubmit submits the modal of an inbox item's action with state.
func inboxSubmit(page agentVisit, component string, state map[string]any) *webtest.Response {
	return page.client.PostJSON(page.methods, call(component, "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{},
		"request": call("form", "submit", map[string]any{}, state),
	}, nil))
}

func TestAgentTaskAnswersAQuestionFromTheInboxAndRefusesAnItemThatChangedAfterItLoaded(t *testing.T) {
	app := newAgentApp(t, func(projects *filament.Resource[project]) {
		projects.Agent(agents.NewAgent(projectAssistant).Tasks(true)).
			Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").
				Content(filament.NewSchema(schemas.NewInbox().Sources(agents.TasksInbox())))})
	})
	fixture := app.cases.Task
	app.fake.Respond(aitest.Call("askUser", map[string]string{"question": fixture.Question}), aitest.Call("askUser", map[string]string{"question": "Which supplier?"}), aitest.Text(fixture.Result))
	page := app.visit(app.as(1), "projects/1")
	task := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": fixture.Request})).Result
	item := func() map[string]any {
		return page.client.Get("/admin/projects/1").AssertOK().Prop[map[string]any]("page.schema.0.schema.0")
	}
	first := item()
	if want := fmt.Sprintf("inbox.agent-task-%s-%d", task.ID, task.Revision); first["key"] != want {
		t.Fatalf("got the key %v, want %s", first["key"], want)
	}
	if diff := gocmp.Diff(fixture.Inbox.Question, inboxActions(first)); diff != "" {
		t.Fatalf("question actions (-want +got):\n%s", diff)
	}
	if heading := first["schema"].([]any)[0].(map[string]any)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)["heading"]; heading != fixture.Question {
		t.Fatalf("got the heading %v, want the question", heading)
	}
	key := first["key"].(string)
	inboxSubmit(page, key+".answer", map[string]any{"answer": " "}).AssertOK().AssertJSONPathWhere("result.errors.answer", func(message string) bool { return message != "" })
	bob := app.visit(app.as(2), "projects/1")
	inboxSubmit(bob, key+".answer", map[string]any{"answer": "Per item"}).AssertNotFound()

	// Answering elsewhere moves the task on, so the old item no longer answers the new question.
	if waiting := result(page.ask("answer", map[string]any{"id": task.ID, "revision": task.Revision, "answer": fixture.Answer})).Result; waiting.Task.Status != "waiting" {
		t.Fatalf("got %+v, want the next question", waiting.Task)
	}
	inboxSubmit(page, key+".answer", map[string]any{"answer": "Per item"}).AssertNotFound()
	second := item()
	if title := second["props"].(map[string]any)["title"]; title != "Which supplier?" {
		t.Fatalf("got the title %v, want the next question", title)
	}
	inboxSubmit(page, second["key"].(string)+".answer", map[string]any{"answer": "Acme"}).AssertOK().AssertJSONMissingPath("result.errors")
	completed := result(page.ask("open", map[string]any{"id": task.ID})).Result
	if completed.Task.Status != fixture.Completed || len(completed.Task.Questions) != 2 || completed.Task.Questions[1].AnsweredBy != "Alice" {
		t.Fatalf("got %+v, want both answers", completed.Task)
	}
	page.client.Get("/admin/projects/1").AssertOK().AssertPropMissing("page.schema.0.schema.0")
}

func TestAgentTaskConfirmsOrDeclinesARequestedActionFromTheInbox(t *testing.T) {
	for _, method := range []string{"confirm", "decline"} {
		t.Run(method, func(t *testing.T) {
			calls := 0
			app := newAgentApp(t, func(projects *filament.Resource[project]) {
				sync := actions.NewAction("sync").Retryable(true).
					Schema([]filament.Component{forms.NewTextInput("note").Label("Note")}).
					Handler(func(context.Context, *project, map[string]any) (bool, error) {
						calls++
						return true, nil
					}).
					AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[map[string]any]) error { return nil })
				projects.Actions(sync).Agent(agents.NewAgent(projectAssistant).Tasks(true).TaskActions([]string{"sync"})).
					Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").
						Content(filament.NewSchema(schemas.NewInbox().Sources(agents.TasksInbox())))})
			})
			app.fake.Respond(aitest.Call("requestAction", map[string]string{"action": "sync", "input": `{"note":"Rush"}`}), aitest.Text("Done"))
			page := app.visit(app.as(1), "projects/1")
			pending := result(page.ask("delegate", map[string]any{"source": page.agent.Source.Key, "question": app.cases.Task.Request, "actions": []string{"sync"}})).Result
			if pending.Task.Status != "confirming" {
				t.Fatalf("got %+v, want a confirmation", pending.Task)
			}
			item := page.client.Get("/admin/projects/1").AssertOK().Prop[map[string]any]("page.schema.0.schema.0")
			if diff := gocmp.Diff(app.cases.Task.Inbox.Confirmation, inboxActions(item)); diff != "" {
				t.Fatalf("confirmation actions (-want +got):\n%s", diff)
			}
			key := item["key"].(string)
			if heading := item["schema"].([]any)[0].(map[string]any)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)["heading"]; heading != "Run Sync on "+pending.Task.Confirmation.Target+"?" {
				t.Fatalf("got the heading %v", heading)
			}
			page.client.PostJSON(page.methods, call(key+".confirm", "prepareSurface", map[string]any{"surface": "modal", "mount": map[string]any{}}, nil)).AssertOK().
				AssertJSONPath("result.schema.0.schema.0.props.label", "Note").
				AssertJSONPath("result.schema.0.schema.0.props.state", "Rush")
			bob := app.visit(app.as(2), "projects/1")
			bob.client.PostJSON(bob.methods, call(key+"."+method, "action", map[string]any{}, nil)).AssertNotFound()
			inboxSubmit(page, key+"."+method, map[string]any{}).AssertOK()
			if want := map[string]int{"confirm": 1, "decline": 0}[method]; calls != want {
				t.Fatalf("got %d calls, want %d", calls, want)
			}
			page.client.Get("/admin/projects/1").AssertOK().AssertPropMissing("page.schema.0.schema.0")
		})
	}
}
