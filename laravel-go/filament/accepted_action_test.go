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
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/queue"
	"go.laravel.com/schema"
	"go.laravel.com/web"
)

type acceptedExamples struct {
	Accepted struct {
		Status  int
		Outcome string
	}
	Revoked int
	Cases   map[string]filament.ActionReceipt
}

func acceptedActions(t *testing.T) acceptedExamples {
	t.Helper()
	raw, err := os.ReadFile("../../conformance/accepted-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	var examples acceptedExamples
	if err := json.Unmarshal(raw, &examples); err != nil {
		t.Fatal(err)
	}

	return examples
}

var acceptedActionMigration = db.Migration{Name: "2026_12_21_000002_create_accepted_action_test_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "project_users", func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("organization_id").Default(0)
		table.Boolean("editor")
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "import_batches", func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("processed")
		table.String("owner")
	}); err != nil {
		return err
	}

	return queue.CreateTables(ctx)
}}

type importBatch struct {
	ID, Processed int64
	Owner         string
}

type processImport struct {
	ReceiptID    string
	LoseResponse bool
}

func (j processImport) Handle(ctx context.Context) error {
	identity, err := filament.AcceptedActionIdentity(ctx, j.ReceiptID)
	if err != nil || identity == nil {
		return err
	}
	if auth.ID(ctx) != "99" {
		return errors.New("unexpected worker")
	}
	if identity.Panel != "staff" || identity.TenantID != "" || identity.TenantType != "" || identity.RequesterType != "project_users" || identity.RequesterID != "7" ||
		identity.Action != "start" || identity.Resource != "imports" || identity.Target != "42" {
		_, err = filament.FailActionReceipt(ctx, j.ReceiptID, nil)

		return err
	}
	allowed, err := db.Table("project_users").WhereEq("id", identity.RequesterID).WhereEq("editor", true).Exists(ctx)
	if err != nil {
		return err
	}
	if !allowed {
		_, err = filament.FailActionReceipt(ctx, j.ReceiptID, map[string]any{"processed": 0})

		return err
	}
	changed, err := db.Table("import_batches").WhereEq("id", identity.Target).WhereEq("owner", identity.RequesterID).Update(ctx, db.Values{"processed": 2})
	if err != nil {
		return err
	}
	if changed == 0 {
		_, err = filament.FailActionReceipt(ctx, j.ReceiptID, nil)

		return err
	}
	if j.LoseResponse {
		return errors.New("lost the provider response")
	}
	_, err = filament.CompleteActionReceipt(ctx, j.ReceiptID, map[string]any{"processed": 2})

	return err
}

func (j processImport) Failed(ctx context.Context, _ error) error {
	_, err := filament.MarkActionReceiptUnknown(ctx, j.ReceiptID)

	return err
}

func TestAcceptedActionRunsOnTheDatabaseQueueAfterTheAPIResponse(t *testing.T) {
	examples := acceptedActions(t)
	for _, test := range []struct {
		name          string
		retry, revoke bool
		denyResult    bool
		loseResponse  bool
	}{
		{name: "server ID"},
		{name: "retry", retry: true},
		{name: "access lost during submission", denyResult: true},
		{name: "revoked before execution", revoke: true},
		{name: "uncertain after the last attempt", loseResponse: true},
	} {
		t.Run(test.name, func(t *testing.T) {
			var jobs *queue.Queue
			var workerID string
			start := actions.NewAction("start").Retryable(test.retry).API(true).
				RecordHandler(func(ctx context.Context, batch *importBatch) (filament.ActionReceipt, error) {
					if batch.Owner != auth.ID(ctx) {
						return filament.ActionReceipt{}, auth.Allow(false)
					}
					receipt, err := filament.AcceptAction(ctx)
					if err != nil {
						return receipt, err
					}
					workerID = receipt.ID
					if test.retry && filament.ActionReceiptID(ctx) != workerID {
						t.Error("did not reuse the retry claim")
					}
					_, err = jobs.Dispatch(ctx, processImport{ReceiptID: receipt.ID, LoseResponse: test.loseResponse})

					return receipt, err
				}).AuthorizeResultUsing(func(ctx context.Context, batch *importBatch, _ filament.ActionRequest[struct{}]) error {
				return auth.Allow(batch != nil && auth.User[projectUser](ctx).Editor && (!test.denyResult || workerID == ""))
			})
			imports := filament.NewResource[importBatch]().Slug("imports").API(true).
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("processed")}).
				AuthorizeRecordUsing(func(context.Context, *importBatch) error { return nil }).Actions(start)
			client := newClient(t, filament.NewPanel("staff").CanAccessPanel[projectUser](true).Resources(imports).Pages())
			ctx := client.Context()
			if err := db.Table("project_users").Insert(ctx, db.Values{"id": 7, "editor": true}); err != nil {
				t.Fatal(err)
			}
			if err := model.Create(ctx, &importBatch{ID: 42, Owner: "7"}); err != nil {
				t.Fatal(err)
			}
			var err error
			jobs, err = queue.New(queue.Config{
				Default: "database", Jobs: []any{processImport{}},
				Connections: map[string]queue.Connection{"database": {Driver: queue.NewDatabaseDriver(db.From(ctx), "jobs")}},
			})
			if err != nil {
				t.Fatal(err)
			}
			t.Cleanup(func() { _ = jobs.Close() })
			editor := client.ActingAs(&projectUser{ID: 7, Editor: true})
			const post = "/api/staff/imports/42/actions/start"
			meta := map[string]any{"input": map[string]any{}}
			if test.retry {
				meta["requestId"] = "import-1"
			}
			if test.denyResult {
				editor.Do(actionPost(t, post, meta)).AssertStatus(examples.Revoked)

				return
			}
			response := editor.Do(actionPost(t, post, meta)).AssertStatus(examples.Accepted.Status)
			if workerID == "" || workerID == "import-1" {
				t.Fatalf("invalid worker ID %q", workerID)
			}
			id := workerID
			if test.retry {
				id = "import-1"
				editor.Do(actionPost(t, post, meta)).AssertStatus(examples.Accepted.Status).AssertJSONPath("meta.requestId", id)
			}
			response.AssertExactJSON(map[string]any{"meta": map[string]string{"outcome": examples.Accepted.Outcome, "requestId": id}})
			url := "/api/staff/imports/actions/start/results/" + id
			editor.Get(url).AssertOK().AssertJSONPath("meta.outcome", examples.Accepted.Outcome)
			want := examples.Cases["success"]
			wantJob := queue.Succeeded
			if test.revoke {
				if _, err := db.Table("project_users").WhereEq("id", 7).Update(ctx, db.Values{"editor": false}); err != nil {
					t.Fatal(err)
				}
				want = examples.Cases["failure"]
			}
			if test.loseResponse {
				want = examples.Cases["unknown"]
				wantJob = queue.Failed
			}
			worker, err := jobs.Worker("database")
			if err != nil {
				t.Fatal(err)
			}
			job, err := worker.Reserve(ctx, []string{"default"})
			if err != nil || job == nil {
				t.Fatalf("missing job: %v", err)
			}
			processed, err := worker.Process(auth.WithUser(ctx, &projectUser{ID: 99}), job)
			if err != nil || processed.Outcome != wantJob {
				t.Fatalf("job %+v, %v", processed, err)
			}
			if extra, err := worker.Reserve(ctx, []string{"default"}); err != nil || extra != nil {
				t.Fatalf("unexpected job %v, %v", extra, err)
			}
			result := editor.Get(url).AssertOK().AssertJSONPath("meta.outcome", want.Outcome)
			if test.loseResponse {
				result.AssertJSONMissingPath("meta.result")
				client.AssertDatabaseHas("import_batches", db.Values{"id": 42, "processed": 2})
			} else {
				result.AssertJSONPath("meta.result", want.Data)
			}
			client.ActingAs(&projectUser{ID: 7}).Get(url).AssertStatus(examples.Revoked)
		})
	}
}

func TestAcceptedActionReturnsAReceiptOnThePageAndInAModal(t *testing.T) {
	examples := acceptedActions(t)
	var workerIDs []string
	start := func(ctx context.Context, _ map[string]any) (filament.ActionReceipt, error) {
		receipt, err := filament.AcceptAction(ctx)
		workerIDs = append(workerIDs, receipt.ID)

		return receipt, err
	}
	guard := func(ctx context.Context, _ filament.ActionRequest[map[string]any]) error {
		return auth.Allow(auth.User[projectUser](ctx).Editor)
	}
	direct := actions.NewAction("direct").InputHandler(start).AuthorizeResultUsing(guard)
	modal := actions.NewAction("upload").Retryable(true).Schema([]filament.Component{forms.NewTextInput("file")}).InputHandler(start).AuthorizeResultUsing(guard)
	projects := filament.NewResource[project]().Actions(direct, modal)
	var buttons []filament.Component
	for _, name := range []string{"direct", "upload"} {
		button, err := actions.Lookup(projects, name)
		if err != nil {
			t.Fatal(err)
		}
		buttons = append(buttons, button)
	}
	client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content(buttons)))
	ctx := client.Context()
	editor := client.ActingAs(&projectUser{ID: 7, Editor: true})
	response := editor.PostJSON(editPage, call("direct", "action", nil, nil)).AssertOK().AssertJSONPath("outcome", examples.Accepted.Outcome).AssertJSONPath("result", nil)
	response.AssertJSONPath("requestId", workerIDs[0])
	read := call("direct", "actionResult", map[string]any{"requestId": workerIDs[0]}, nil)
	editor.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.outcome", examples.Accepted.Outcome)
	partial := examples.Cases["partialSuccess"]
	if changed, err := filament.PartialSuccessActionReceipt(ctx, workerIDs[0], partial.Data); err != nil || !changed {
		t.Fatalf("partial success: %v, %v", changed, err)
	}
	if changed, err := filament.CompleteActionReceipt(ctx, workerIDs[0], nil); err != nil || changed {
		t.Fatalf("late completion: %v, %v", changed, err)
	}
	editor.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.outcome", partial.Outcome).AssertJSONPath("result.data", partial.Data)
	mount := map[string]any{"requestId": "upload-1"}
	submit := call("upload", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": mount,
		"request": call("form", "submit", nil, map[string]any{"file": "orders.csv"}),
	}, nil)
	for range 2 {
		editor.PostJSON(editPage, submit).AssertOK().AssertJSONPath("result.outcome", examples.Accepted.Outcome).AssertJSONPath("result.requestId", "upload-1").AssertJSONPath("result.result", nil)
	}
	if len(workerIDs) != 2 || workerIDs[1] == "upload-1" {
		t.Fatalf("got %v, want two worker IDs", workerIDs)
	}
	if changed, err := filament.MarkActionReceiptUnknown(ctx, workerIDs[1]); err != nil || !changed {
		t.Fatalf("unknown: %v, %v", changed, err)
	}
	if changed, err := filament.FailActionReceipt(ctx, workerIDs[1], nil); err != nil || changed {
		t.Fatalf("late failure: %v, %v", changed, err)
	}
	unknown := examples.Cases["unknown"]
	editor.PostJSON(editPage, call("upload", "actionResult", mount, nil)).AssertOK().AssertJSONPath("result.outcome", unknown.Outcome).AssertJSONPath("result.data", unknown.Data)
	client.ActingAs(&projectUser{ID: 7}).PostJSON(editPage, read).AssertStatus(examples.Revoked)
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	within := editor.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	uncommitted := within.PostJSON(editPage, call("direct", "action", nil, nil)).AssertOK().AssertJSONPath("outcome", "unknown")
	uncommitted.AssertJSONPath("requestId", workerIDs[len(workerIDs)-1])
	if err := transaction.Rollback(ctx); err != nil {
		t.Fatal(err)
	}
}

func TestAcceptedActionKeepsWorkerAndRequesterIDsSeparateOnDirectAttempts(t *testing.T) {
	ctx := auth.WithUser(newClient(t).Context(), &projectUser{ID: 7})
	var workerID string
	start := actions.NewAction("start").Retryable(true).ContextHandler(func(ctx context.Context) (filament.ActionReceipt, error) {
		if workerID != "" {
			t.Error("called the handler again on retry")
		}
		receipt, err := filament.AcceptAction(ctx)
		workerID = receipt.ID

		return receipt, err
	}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return nil })
	projects := filament.NewResource[project]().Actions(start)
	for range 2 {
		receipt, err := start.Attempt(ctx, projects, "start-1")
		if err != nil || receipt.ID != "start-1" || receipt.Outcome != "accepted" || workerID == receipt.ID {
			t.Fatalf("got %+v, %v, worker ID %q", receipt, err, workerID)
		}
	}
	worker := auth.WithUser(ctx, &projectUser{ID: 99})
	if changed, err := filament.CompleteActionReceipt(worker, workerID, map[string]any{"processed": 2}); err != nil || !changed {
		t.Fatalf("completion: %v, %v", changed, err)
	}
	if _, err := start.Result(worker, projects, "start-1"); web.StatusOf(err) != 404 {
		t.Fatalf("worker read the requester's receipt: %v", err)
	}
	if _, err := start.Result(ctx, projects, workerID); web.StatusOf(err) != 404 {
		t.Fatalf("worker ID worked as a client request ID: %v", err)
	}
	if result, err := start.Result(ctx, projects, "start-1"); err != nil || result.Outcome != "success" || result.Data["processed"] != json.Number("2") {
		t.Fatalf("got %+v, %v, want the worker's result", result, err)
	}
}

func TestAcceptedActionRechecksResultAccessAfterDispatch(t *testing.T) {
	ctx := auth.WithUser(newClient(t).Context(), &projectUser{ID: 7})
	allowed := true
	start := actions.NewAction("start").Retryable(true).ContextHandler(func(ctx context.Context) (filament.ActionReceipt, error) {
		receipt, err := filament.AcceptAction(ctx)
		allowed = false

		return receipt, err
	}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return auth.Allow(allowed) })
	projects := filament.NewResource[project]().Actions(start)
	if _, err := start.Attempt(ctx, projects, "start-1"); web.StatusOf(err) != 403 {
		t.Fatalf("got %v, want a denied result read", err)
	}
}

func TestAcceptedActionMarksOnlyUnsettledReceiptsUnknownOnAfterCommitFailure(t *testing.T) {
	for _, test := range []struct {
		name, outcome string
		complete      bool
	}{
		{name: "failed dispatch", outcome: "unknown"},
		{name: "later callback failed", outcome: "success", complete: true},
	} {
		t.Run(test.name, func(t *testing.T) {
			start := actions.NewAction("start").Retryable(true).DatabaseTransaction(true).API(true).
				RecordHandler(func(ctx context.Context, _ *project) (filament.ActionReceipt, error) {
					receipt, err := filament.AcceptAction(ctx)
					if err != nil {
						return receipt, err
					}

					return receipt, db.AfterCommit(ctx, func(ctx context.Context) error {
						if test.complete {
							if _, err := filament.CompleteActionReceipt(ctx, receipt.ID, nil); err != nil {
								return err
							}
						}

						return errors.New("after-commit callback failed")
					})
				}).AuthorizeResultUsing(func(context.Context, *project, filament.ActionRequest[struct{}]) error { return nil })
			projects := filament.NewResource[project]().API(true).Actions(start)
			button, err := actions.Lookup(projects, "start")
			if err != nil {
				t.Fatal(err)
			}
			button.Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 42}, nil }))
			client := newClient(t, filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button}))).ActingAs(&projectUser{ID: 7})
			if err := model.Create(client.Context(), &project{ID: 42}); err != nil {
				t.Fatal(err)
			}
			client.Do(actionPost(t, "/api/admin/projects/42/actions/start", map[string]any{"requestId": "api-1", "input": map[string]any{}})).AssertStatus(500)
			client.Get("/api/admin/projects/actions/start/results/api-1").AssertOK().AssertJSONPath("meta.outcome", test.outcome)
			arguments := map[string]any{"requestId": "page-1"}
			client.PostJSON(editPage, call("start", "action", arguments, nil)).AssertOK().AssertJSONPath("outcome", "unknown")
			client.PostJSON(editPage, call("start", "actionResult", arguments, nil)).AssertOK().AssertJSONPath("result.outcome", test.outcome)
		})
	}
}

func TestBulkRecordsCannotAcceptWorkOnBehalfOfTheOuterAction(t *testing.T) {
	ctx := auth.WithUser(newClient(t).Context(), &projectUser{ID: 7})
	if err := model.Create(ctx, &project{ID: 42}); err != nil {
		t.Fatal(err)
	}
	sync := actions.NewAction("sync").RecordHandler(func(ctx context.Context, _ *project) (filament.ActionReceipt, error) {
		if filament.ActionReceiptID(ctx) != "" {
			t.Error("a bulk record inherited the outer receipt ID")
		}
		receipt, err := filament.AcceptAction(ctx)
		if err == nil || !strings.Contains(err.Error(), "bulk actions can't accept") {
			t.Errorf("accepted a bulk record using the outer receipt: %v", err)
		}

		return receipt, err
	})
	projects := filament.NewResource[project]().Actions(sync).AuthorizeRecordUsing(func(context.Context, *project) error { return nil })
	var results []filament.BulkActionResult
	outer := actions.NewAction("batch").Retryable(true).ContextHandler(func(ctx context.Context) (int, error) {
		if filament.ActionReceiptID(ctx) == "" {
			t.Error("the outer attempt has no receipt ID")
		}
		selection, err := projects.SelectRecords(ctx, []int{42})
		if err != nil {
			return 0, err
		}
		results, err = sync.RunBulk(ctx, projects, selection)

		return len(results), err
	}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return nil })
	if _, err := outer.Attempt(ctx, filament.NewResource[project]().Actions(outer), "batch-1"); err != nil {
		t.Fatal(err)
	}
	if len(results) != 1 || results[0].Status != "unknown" {
		t.Fatalf("got %+v", results)
	}
}

func TestAcceptedActionRequiresTheOriginalReceiptAndAResultGuard(t *testing.T) {
	ctx := auth.WithUser(newClient(t).Context(), &projectUser{ID: 7})
	if _, err := filament.AcceptAction(ctx); err == nil {
		t.Fatal("accepted outside a handler")
	}
	unguarded := actions.NewAction("unsafe").ContextHandler(filament.AcceptAction)
	var id string
	allowed := true
	broken := actions.NewAction("broken").Retryable(true).ContextHandler(func(ctx context.Context) (filament.ActionReceipt, error) {
		receipt, err := filament.AcceptAction(ctx)
		id = receipt.ID
		if _, err := filament.AcceptAction(ctx); err == nil {
			t.Error("accepted twice")
		}

		return filament.ActionReceipt{}, err
	}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return auth.Allow(allowed) })
	projects := filament.NewResource[project]().Actions(unguarded, broken)
	if _, err := unguarded.Run(ctx, projects); err == nil {
		t.Fatal("accepted without a guard")
	}
	if _, err := broken.Attempt(ctx, projects, "broken-1"); err == nil || id == "" {
		t.Fatalf("expected a rejected return after acceptance, got %q, %v", id, err)
	}
	if result, err := broken.Result(ctx, projects, "broken-1"); err != nil || result.Outcome != "unknown" {
		t.Fatalf("got %+v, %v, want unknown", result, err)
	}
	allowed = false
	if _, err := broken.Result(ctx, projects, "broken-1"); web.StatusOf(err) != 403 {
		t.Fatalf("revoked read: %v", err)
	}
}
