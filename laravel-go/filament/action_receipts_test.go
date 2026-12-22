package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

type refundOrder struct{ ID, Refunded int64 }

type receiptExample struct {
	RequestID                   string
	Target, Mismatch            int
	Input, ChangedInput, Result map[string]any
	PageChecks                  []struct {
		Method    string
		Arguments map[string]any
		Status    int
	}
}

func loadReceiptExample(t *testing.T) receiptExample {
	t.Helper()
	var example receiptExample
	raw, err := os.ReadFile("../../conformance/action-receipts.json")
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(raw, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

func TestActionReceiptsRecoverConcurrentAndLostRefundsUnderCurrentPermissions(t *testing.T) {
	example := loadReceiptExample(t)
	ctx := auth.WithUser(newClient(t).Context(), &projectUser{ID: 7, Editor: true})
	if err := filament.ActionReceiptsMigration().Run(ctx); err != nil {
		t.Fatal(err)
	}
	if err := schema.Create(ctx, "refund_orders", func(table *schema.Blueprint) { table.ID(); table.BigInteger("refunded") }); err != nil {
		t.Fatal(err)
	}
	for _, id := range []int64{42, 43} {
		if err := model.Create(ctx, &refundOrder{ID: id}); err != nil {
			t.Fatal(err)
		}
	}
	approved, finance, allowMissing := true, true, false
	provider := make(chan string, 4)
	release := make(chan struct{})
	disconnect := errors.New("response lost")
	run := func(ctx context.Context, order *refundOrder, input map[string]any) (*refundOrder, error) {
		order.Refunded += int64(input["amount"].(float64))
		if err := model.Save(ctx, order); err != nil {
			return nil, err
		}
		provider <- filament.ActionReceiptID(ctx)
		if order.ID == 43 {
			return nil, disconnect
		}
		<-release

		return order, nil
	}
	refund := actions.NewAction("refund").Retryable(true).Handler(run).
		AuthorizeResultUsing(func(ctx context.Context, record *refundOrder, request filament.ActionRequest[map[string]any]) error {
			return auth.Allow(auth.User[projectUser](ctx).Editor && approved && request.Key != "" && (record != nil || allowMissing))
		}).ResultDataUsing(func(result *refundOrder) map[string]any {
		return map[string]any{"refunded": result.Refunded, "private": true}
	})
	ordinary := actions.NewAction("ordinary").Handler(run)
	orders := filament.NewResource[refundOrder]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("refunded").Readable(func(context.Context) (bool, error) { return finance, nil }),
	}).Actions(refund, ordinary)
	id := example.RequestID
	if _, err := ordinary.Attempt(ctx, orders, 43, example.Input, id); err == nil {
		t.Fatal("ordinary action claimed a receipt")
	}
	done := make(chan error, 1)
	go func() {
		_, err := refund.Attempt(ctx, orders, example.Target, example.Input, id)
		done <- err
	}()
	var first string
	select {
	case first = <-provider:
	case err := <-done:
		t.Fatalf("first attempt returned before the provider call: %v", err)
	}
	concurrent, err := refund.Attempt(ctx, orders, "42", example.Input, id)
	close(release)
	if err != nil || concurrent.Outcome != "unknown" || first == "" || first == id {
		t.Fatalf("concurrent receipt %+v, %v, provider ID %q", concurrent, err, first)
	}
	if err := <-done; err != nil {
		t.Fatal(err)
	}
	if _, err := db.Table("refund_orders").WhereEq("id", 42).Update(ctx, db.Values{"refunded": 125}); err != nil {
		t.Fatal(err)
	}
	retry, err := refund.Attempt(ctx, orders, "42", map[string]any{"currency": "GBP", "amount": float64(50)}, id)
	if err != nil || retry.Outcome != "success" || retry.ID != id {
		t.Fatalf("retry %+v, %v", retry, err)
	}
	assertJSONEqual(t, retry.Data, example.Result)
	if _, err := refund.Attempt(ctx, orders, 43, example.Input, id); web.StatusOf(err) != example.Mismatch {
		t.Fatalf("changed target: %v", err)
	}
	if _, err := refund.Attempt(ctx, orders, 42, example.ChangedInput, id); web.StatusOf(err) != example.Mismatch {
		t.Fatalf("changed input: %v", err)
	}
	finance = false
	if receipt, err := refund.Result(ctx, orders, id); err != nil || len(receipt.Data) != 0 {
		t.Fatalf("hidden data %+v, %v", receipt, err)
	}
	finance = true
	approved = false
	if _, err := refund.Attempt(ctx, orders, 42, example.Input, id); web.StatusOf(err) != 403 {
		t.Fatalf("revoked approval: %v", err)
	}
	approved = true
	if _, err := refund.Result(auth.WithUser(ctx, &projectUser{ID: 7}), orders, id); web.StatusOf(err) != 403 {
		t.Fatalf("revoked permission: %v", err)
	}
	if _, err := refund.Result(auth.WithUser(ctx, &projectUser{ID: 8, Editor: true}), orders, id); web.StatusOf(err) != 404 {
		t.Fatalf("other requester: %v", err)
	}
	if _, err := refund.Attempt(ctx, orders, 43, example.Input, "second"); !errors.Is(err, disconnect) {
		t.Fatal(err)
	}
	second := <-provider
	if second == first || second == "" {
		t.Fatal("missing unique provider ID")
	}
	if retry, err := refund.Attempt(ctx, orders, 43, example.Input, "second"); err != nil || retry.Outcome != "unknown" || len(provider) != 0 {
		t.Fatalf("ambiguous retry %+v, %v", retry, err)
	}
	if _, err := filament.ResolveActionReceipt(ctx, second, "success", " ", nil); err == nil {
		t.Fatal("missing evidence accepted")
	}
	if changed, err := filament.ResolveActionReceipt(ctx, second, "success", "provider confirmation 123", example.Result); err != nil || !changed {
		t.Fatalf("resolution %v, %v", changed, err)
	}
	if changed, err := filament.ResolveActionReceipt(ctx, second, "failure", "other", nil); err != nil || changed {
		t.Fatalf("second resolution %v, %v", changed, err)
	}
	if receipt, err := refund.Result(ctx, orders, "second"); err != nil || receipt.Outcome != "success" {
		t.Fatalf("resolved %+v, %v", receipt, err)
	}
	if _, err := db.Table("refund_orders").WhereEq("id", 42).Delete(ctx); err != nil {
		t.Fatal(err)
	}
	if _, err := refund.Result(ctx, orders, id); web.StatusOf(err) != 403 {
		t.Fatalf("missing record: %v", err)
	}
	allowMissing = true
	if receipt, err := refund.Attempt(ctx, orders, 42, example.Input, id); err != nil || len(receipt.Data) != 0 || receipt.Outcome != "success" {
		t.Fatalf("status only %+v, %v", receipt, err)
	}
	if _, err := refund.Attempt(ctx, orders, 42, example.Input, "new"); web.StatusOf(err) != 404 {
		t.Fatalf("new missing target: %v", err)
	}
}

func TestActionReceiptsSkipModalAndDirectHooksOnRetries(t *testing.T) {
	hooks := 0
	rename := actions.NewAction("rename").Retryable(true).RequiresReadIdentifier(true).
		Before(func(*filament.Context) error { hooks++; return nil }).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		Handler(renameProject).AuthorizeResultUsing(func(ctx context.Context, record *project, _ filament.ActionRequest[renameInput]) error {
		return auth.Allow(record != nil && auth.User[projectUser](ctx).Editor)
	}).
		ResultDataUsing(func(result *project) map[string]any { return map[string]any{"name": result.Name} })
	calls := 0
	sync := actions.NewAction("sync").Retryable(true).InputHandler(func(_ context.Context, input map[string]any) (int, error) {
		if len(input) != 0 {
			t.Error("direct arguments became input")
		}
		calls++

		return calls, nil
	}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[map[string]any]) error { return nil })
	projects := filament.NewResource[project]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).
		ReadIdentifierUsing(func(_ context.Context, record *project) (string, error) { return record.Name, nil }).Actions(rename, sync)
	modal, err := actions.Lookup(projects, "rename")
	if err != nil {
		t.Fatal(err)
	}
	direct, err := actions.Lookup(projects, "sync")
	if err != nil {
		t.Fatal(err)
	}
	direct.After(func(ctx *filament.Context) error {
		ctx.Unknown("Check the provider.")

		return nil
	})
	modal.Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) { return &project{ID: 42}, nil }))
	panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{modal, direct}))
	client := newClient(t, panel).ActingAs(&projectUser{ID: 7, Editor: true})
	if err := filament.ActionReceiptsMigration().Run(client.Context()); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &project{ID: 42}); err != nil {
		t.Fatal(err)
	}
	identifier := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.retryable", true).Prop[string]("page.schema.0.props.arguments.readIdentifier")
	mount := map[string]any{"requestId": "rename-1", "readIdentifier": identifier}
	submitter := map[string]any{}
	submit := call("rename", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": mount,
		"request": call("form", "submit", submitter, map[string]any{"name": "Alice"}),
	}, nil)
	for _, check := range loadReceiptExample(t).PageChecks {
		client.PostJSON(editPage, call("sync", check.Method, check.Arguments, nil)).AssertStatus(check.Status)
	}
	if calls != 0 || hooks != 0 {
		t.Fatalf("invalid requests ran %d direct calls and %d modal hooks", calls, hooks)
	}
	client.PostJSON(editPage, submit).AssertOK()
	submitter["requestId"] = "different"
	client.PostJSON(editPage, submit).AssertOK()
	client.PostJSON(editPage, call("rename", "actionResult", mount, nil)).AssertOK().
		AssertJSONPath("result.id", "rename-1").AssertJSONPath("result.outcome", "success").AssertJSONPath("result.data.name", "Alice")
	client.PostJSON(editPage, call("rename", "actionResult", submitter, nil)).AssertNotFound()
	client.PostJSON(editPage, call("sync", "actionResult", mount, nil)).AssertNotFound()
	mount["readIdentifier"] = "changed"
	client.PostJSON(editPage, submit).AssertStatus(409)
	mount["requestId"] = "rename-2"
	client.PostJSON(editPage, submit).AssertOK()
	client.PostJSON(editPage, call("rename", "actionResult", mount, nil)).AssertOK().AssertJSONPath("result.outcome", "failure")
	ctx := client.Context()
	record, err := projects.Find(ctx, 42)
	if err != nil || record == nil {
		t.Fatalf("read project: %v", err)
	}
	input := renameInput{Name: "Direct"}
	for range 2 {
		receipt, err := rename.AttemptWithReadIdentifier(ctx, projects, 42, input, "direct", record.ReadIdentifier)
		if err != nil || receipt.Outcome != "success" || receipt.Data["name"] != "Direct" {
			t.Fatalf("got %+v, %v, want the original direct result", receipt, err)
		}
	}
	if _, err := rename.Attempt(ctx, projects, 42, input, "direct"); web.StatusOf(err) != 409 {
		t.Fatalf("got %v, want conflict when omitting the original identifier", err)
	}
	if _, err := rename.AttemptWithReadIdentifier(ctx, projects, 42, input, "stale", record.ReadIdentifier); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want stale record", err)
	}
	arguments := map[string]any{"requestId": "sync-1"}
	client.PostJSON(editPage, call("sync", "action", arguments, nil)).AssertOK().AssertJSONPath("outcome", "unknown").AssertJSONPath("message", "Check the provider.")
	client.PostJSON(editPage, call("sync", "action", arguments, nil)).AssertOK().AssertJSONPath("outcome", "unknown")
	client.PostJSON(editPage, call("sync", "actionResult", arguments, nil)).AssertOK().AssertJSONPath("result.outcome", "unknown")
	if calls != 1 || hooks != 1 {
		t.Fatalf("got %d direct calls and %d modal hooks, want one each", calls, hooks)
	}
}

func TestActionReceiptsScopeEvenSharedActionsToTheVerifiedPanelAndTenant(t *testing.T) {
	var references []string
	sync := actions.NewAction("sync").Retryable(true).
		ContextHandler(func(ctx context.Context) (int, error) {
			references = append(references, filament.ActionReceiptID(ctx))

			return len(references), nil
		}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return nil })
	shared := filament.NewResource[tenantProject]().ScopeToTenant(false).Actions(sync)
	panel := func(name string) *filament.Panel {
		button, err := actions.Lookup(shared, "sync")
		if err != nil {
			t.Fatal(err)
		}

		return filament.NewPanel(name).CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(shared).
			Pages(filament.NewPage("projects").Content([]filament.Component{button}))
	}
	client := newClient(t, panel("app"), panel("staff")).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	if err := filament.ActionReceiptsMigration().Run(client.Context()); err != nil {
		t.Fatal(err)
	}
	arguments := map[string]any{"requestId": "sync-1"}
	for _, path := range []string{"/app/1/projects", "/app/2/projects", "/staff/1/projects"} {
		methods := client.Get(path).AssertOK().Prop[string]("page.methodsUrl")
		client.PostJSON(methods, call("sync", "actionResult", arguments, nil)).AssertNotFound()
		client.PostJSON(methods, call("sync", "action", arguments, nil)).AssertOK()
		client.PostJSON(methods, call("sync", "actionResult", arguments, nil)).AssertOK().AssertJSONPath("result.outcome", "success")
	}
	if len(references) != 3 || references[0] == references[1] || references[0] == references[2] {
		t.Fatalf("got %v, want distinct provider references", references)
	}
}

func TestActionReceiptsRequireAGuardAtRegistration(t *testing.T) {
	action := actions.NewAction("unsafe").Retryable(true)
	if !action.IsRetryable() || action.Retryable(false).IsRetryable() {
		t.Fatal("IsRetryable did not follow the configured flag")
	}
	unguarded := action.Retryable(true).ContextHandler(func(context.Context) (int, error) { return 0, nil })
	defer func() {
		if recover() == nil {
			t.Fatal("registered a retryable action without result authorization")
		}
	}()
	filament.NewResource[project]().Actions(unguarded)
}

func TestActionReceiptsRemainReadableWithoutOptInAndKeepPanelAndDirectClaimsSeparate(t *testing.T) {
	calls := 0
	run := func(context.Context) (int, error) {
		calls++

		return calls, nil
	}
	guard := func(ctx context.Context, _ filament.ActionRequest[struct{}]) error {
		return auth.Allow(auth.User[projectUser](ctx).Editor)
	}
	original := actions.NewAction("sync").Retryable(true).ContextHandler(run).AuthorizeResultUsing(guard)
	current := actions.NewAction("sync").Retryable(false).ContextHandler(run).AuthorizeResultUsing(guard)
	projects := filament.NewResource[project]().Actions(current)
	button, err := actions.Lookup(projects, "sync")
	if err != nil || button.IsRetryable() {
		t.Fatalf("expected an ordinary button: %v", err)
	}
	projects.Actions(original)
	previous, err := actions.Lookup(projects, "sync")
	if err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button, previous.Key("previous")}))
	user := &projectUser{ID: 7, Editor: true}
	client := newClient(t, panel).ActingAs(user)
	ctx := auth.WithUser(client.Context(), user)
	if err := filament.ActionReceiptsMigration().Run(ctx); err != nil {
		t.Fatal(err)
	}
	if _, err := original.Attempt(ctx, projects, "existing"); err != nil {
		t.Fatal(err)
	}
	arguments := map[string]any{"requestId": "existing"}
	client.PostJSON(editPage, call("previous", "actionResult", arguments, nil)).AssertNotFound()
	client.PostJSON(editPage, call("previous", "action", arguments, nil)).AssertOK()
	projects.Actions(current)
	if _, err := current.Attempt(ctx, projects, "new"); err == nil {
		t.Fatal("attempt succeeded after retries were disabled")
	}
	if receipt, err := current.Result(ctx, projects, "existing"); err != nil || receipt.Outcome != "success" {
		t.Fatalf("existing receipt %+v, %v", receipt, err)
	}
	client.PostJSON(editPage, call("sync", "actionResult", arguments, nil)).AssertOK().AssertJSONPath("result.outcome", "success")
	client.PostJSON(editPage, call("sync", "action", arguments, nil)).AssertStatus(409)
	for range 2 {
		client.PostJSON(editPage, call("sync", "action", nil, nil)).AssertOK()
	}
	if calls != 4 {
		t.Fatalf("got %d calls, want distinct direct and panel claims and two ordinary executions", calls)
	}
}

func TestActionReceiptsKeepEvenHandlerDenialsAndInputErrorsUnknown(t *testing.T) {
	ctx := auth.WithUser(newClient(t).Context(), &projectUser{ID: 7})
	if err := filament.ActionReceiptsMigration().Run(ctx); err != nil {
		t.Fatal(err)
	}
	for id, failure := range map[string]error{"denied": auth.Allow(false), "invalid": &web.InputError{}} {
		calls := 0
		action := actions.NewAction("publish").Retryable(true).ContextHandler(func(context.Context) (int, error) {
			calls++

			return calls, failure
		}).AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return nil })
		projects := filament.NewResource[project]().Actions(action)
		if _, err := action.Attempt(ctx, projects, id); !errors.Is(err, failure) {
			t.Fatalf("%s: got %v, want %v", id, err, failure)
		}
		if retry, err := action.Attempt(ctx, projects, id); err != nil || retry.Outcome != "unknown" || calls != 1 {
			t.Fatalf("%s retry %+v, %v, calls %d", id, retry, err, calls)
		}
	}
}

func TestOrdinaryActionArgumentsMayStillIncludeRequestID(t *testing.T) {
	button := actions.NewAction("echo").Action(filament.NewMethod(func(_ *filament.Context, input map[string]string) (string, error) {
		return input["requestId"], nil
	}))
	newPage(t, button).PostJSON(editPage, call("echo", "action", map[string]any{"requestId": "ordinary"}, nil)).AssertOK().AssertJSONPath("result", "ordinary")
}

func TestActionReceiptsOnlyReturnCorrectableErrorsBeforeTheClaim(t *testing.T) {
	var effects []string
	var failure string
	issue := actions.NewAction("issue").Retryable(true).
		Schema([]filament.Component{forms.NewTextInput("name").Required(true)}).
		After(func(*filament.Context) error { return auth.Allow(failure != "hook") }).
		InputHandler(func(ctx context.Context, input renameInput) (string, error) {
			effects = append(effects, filament.ActionReceiptID(ctx))
			if failure == "handler" {
				var invalid validation.Errors
				invalid.Add("name", "Choose another name.")

				return "", &web.InputError{Fields: invalid}
			}

			return input.Name, nil
		}).
		AuthorizeResultUsing(func(context.Context, filament.ActionRequest[renameInput]) error { return nil }).
		ResultDataUsing(func(result string) map[string]any {
			if failure == "settlement" {
				return map[string]any{"invalid": make(chan int)}
			}

			return map[string]any{"name": result}
		})
	projects := filament.NewResource[project]().Actions(issue)
	button, err := actions.Lookup(projects, "issue")
	if err != nil {
		t.Fatal(err)
	}
	panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button}))
	client := newClient(t, panel).ActingAs(&projectUser{ID: 7})
	if err := filament.ActionReceiptsMigration().Run(client.Context()); err != nil {
		t.Fatal(err)
	}
	for index, stage := range []string{"handler", "hook", "settlement"} {
		failure = stage
		arguments := map[string]any{"requestId": stage}
		submit := func(name string) map[string]any {
			return call("issue", "applySurface", map[string]any{
				"surface": "modal", "key": "modal", "mount": arguments,
				"request": call("form", "submit", map[string]any{}, map[string]any{"name": name}),
			}, nil)
		}
		read := call("issue", "actionResult", arguments, nil)
		client.PostJSON(editPage, submit("")).AssertOK().AssertJSONStructure(map[string]any{"result": map[string]any{"errors": []any{"name"}}})
		client.PostJSON(editPage, read).AssertNotFound()
		for range 2 {
			client.PostJSON(editPage, submit("Spring")).AssertOK().AssertJSONPath("result.outcome", "unknown")
		}
		client.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.outcome", "unknown")
		if len(effects) != index+1 || effects[index] == "" {
			t.Fatalf("%s: got %v, want one provider effect per claim", stage, effects)
		}
	}
}

func TestActionReceiptsOnlyReplayPageInterruptionsFromBeforeTheHandler(t *testing.T) {
	for outcome, interruption := range map[string]error{"halt": filament.ErrHalt, "cancel": filament.ErrCancel} {
		t.Run(outcome, func(t *testing.T) {
			var stage string
			var starts, effects int
			action := actions.NewAction("sync").Retryable(true).DatabaseTransaction(true).
				Before(func(*filament.Context) error {
					starts++
					if stage == "before" {
						return interruption
					}

					return nil
				}).
				After(func(*filament.Context) error { return interruption }).
				ContextHandler(func(context.Context) (*project, error) {
					effects++
					if stage == "handler" {
						return nil, interruption
					}

					return nil, nil
				}).
				AuthorizeResultUsing(func(context.Context, filament.ActionRequest[struct{}]) error { return nil }).
				ResultDataUsing(func(*project) map[string]any { panic("projected an interrupted action") })
			projects := filament.NewResource[project]().Actions(action)
			button, err := actions.Lookup(projects, "sync")
			if err != nil {
				t.Fatal(err)
			}
			panel := filament.NewPanel("admin").Resources(projects).Pages(filament.NewPage("edit").Content([]filament.Component{button}))
			client := newClient(t, panel).ActingAs(&projectUser{ID: 7})
			if err := filament.ActionReceiptsMigration().Run(client.Context()); err != nil {
				t.Fatal(err)
			}
			for _, test := range []struct {
				stage, want string
				effects     int
			}{
				{"before", outcome, 0},
				{"handler", "unknown", 1},
				{"after", "unknown", 1},
			} {
				stage, starts, effects = test.stage, 0, 0
				arguments := map[string]any{"requestId": stage}
				for range 2 {
					client.PostJSON(editPage, call("sync", "action", arguments, nil)).AssertOK().AssertJSONPath("outcome", test.want)
				}
				client.PostJSON(editPage, call("sync", "actionResult", arguments, nil)).AssertOK().AssertJSONPath("result.outcome", test.want)
				if starts != 1 || effects != test.effects {
					t.Fatalf("%s: got %d starts and %d effects, want one start and %d effects", stage, starts, effects, test.effects)
				}
			}
		})
	}
}
