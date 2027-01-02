package filament_test

import (
	"context"
	"database/sql"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"os"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"
	gocmp "github.com/google/go-cmp/cmp"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

type approvalOrder struct{ ID, Refunded int64 }

type approvalUser struct {
	ID   int64
	Name string
}

func (u approvalUser) AuthIdentifier() string { return strconv.FormatInt(u.ID, 10) }

func (approvalUser) AuthPassword() string { return "" }

func (approvalUser) AuthRememberToken() string { return "" }

const (
	requesterID int64 = 7
	reviewerID  int64 = 8
)

// MySQL commits the test transaction if the fixture creates these tables itself.
var approvalMigration = db.Migration{Name: "2026_12_22_000002_create_approval_test_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "approval_orders", func(table *schema.Blueprint) { table.ID(); table.BigInteger("refunded") }); err != nil {
		return err
	}
	if err := schema.Create(ctx, "approval_shops", func(table *schema.Blueprint) { table.ID() }); err != nil {
		return err
	}
	if err := schema.Create(ctx, "approval_shop_orders", func(table *schema.Blueprint) { table.ID(); table.Integer("shop_id") }); err != nil {
		return err
	}

	return schema.Create(ctx, "approval_users", func(table *schema.Blueprint) { table.ID(); table.String("name") })
}}

type approvalCase struct {
	Target, OtherTarget    int64
	Input, Revision        map[string]any
	Explanation, RequestID string
	SharedPanels           []string
	DirectRun              struct{ ReviewFrom, AllowedAmount, ReviewAmount int64 }
	// Timeline holds, for each step, the entry data each viewer sees, or nil for none.
	Timeline         map[string]map[string]map[string]any
	Names            struct{ Requester, Reviewer string }
	AwaitingApproval map[string]any
}

type approvalRound struct {
	Target, PreviousID, Decision, Explanation, Outcome *string
	SupersededAt                                       *time.Time
}

func decodeApprovalJSON[T any](t *testing.T, raw string) T {
	t.Helper()
	var value T
	if err := json.Unmarshal([]byte(raw), &value); err != nil {
		t.Fatal(err)
	}

	return value
}

type approvalFixture struct {
	approvalCase
	requester, reviewer context.Context
	support, manager    map[int64]bool
	declined            bool
	review              *filament.Approval
	refund              func(context.Context, *approvalOrder, map[string]any) (*approvalOrder, error)
}

// fixtureReview is the fixture's review, for definitions made before the fixture's client starts.
func fixtureReview(fixture func() *approvalFixture) *filament.Approval {
	return filament.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(fixture().support[auth.User[approvalUser](ctx).ID])
		}).
		AuthorizeDecisionUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(fixture().manager[auth.User[approvalUser](ctx).ID])
		})
}

// newHistoryFixture starts a client that tracks refunds in record history, with
// orders registered on a panel whose users record history can attribute.
func newHistoryFixture(t *testing.T, review *filament.Approval, orders *filament.Resource[approvalOrder]) *approvalFixture {
	t.Helper()
	client := newClient(t, history.New().Observe(history.NewTracking[approvalOrder]().Fields("refunded")),
		filament.NewPanel("staff").CanAccessPanel[approvalUser](true).Resources(orders))
	f := &approvalFixture{review: review}
	f.init(t, client)

	return f
}

// changes returns the record history entries after the fixture's own inserts, oldest first.
func (f *approvalFixture) changes(t *testing.T) []map[string]any {
	t.Helper()
	payloads, err := db.Table("filament_history").OrderBy("id").Pluck[string](f.requester, "payload")
	if err != nil {
		t.Fatal(err)
	}
	if len(payloads) < 2 {
		t.Fatalf("got %d history entries, want the fixture's two inserts first", len(payloads))
	}
	var changes []map[string]any
	for _, payload := range payloads[2:] {
		var change map[string]any
		if err := json.Unmarshal([]byte(payload), &change); err != nil {
			t.Fatal(err)
		}
		changes = append(changes, change)
	}

	return changes
}

// assertApprovedChange checks that record history attributed a write to the requester's approved round.
func assertApprovedChange(t *testing.T, change map[string]any, id string) {
	t.Helper()
	performer, _ := change["performedBy"].(map[string]any)
	if change["source"] != "approval" || change["group"] != id || performer["kind"] != "user" || performer["name"] != strconv.FormatInt(requesterID, 10) {
		t.Fatalf("got %v, want the approval's change by the requester", change)
	}
}

func newApprovalFixture(t *testing.T, client *laraveltest.Client) *approvalFixture {
	t.Helper()
	f := &approvalFixture{}
	f.init(t, client)

	return f
}

func approvalExample(t *testing.T) approvalCase {
	t.Helper()
	raw, err := os.ReadFile("../../conformance/approval-rounds.json")
	if err != nil {
		t.Fatal(err)
	}

	return decodeApprovalJSON[approvalCase](t, string(raw))
}

func (f *approvalFixture) init(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	f.approvalCase = approvalExample(t)
	f.support, f.manager = map[int64]bool{requesterID: true}, map[int64]bool{reviewerID: true}
	ctx := client.Context()
	for _, id := range []int64{f.Target, f.OtherTarget} {
		if err := model.Create(ctx, &approvalOrder{ID: id}); err != nil {
			t.Fatal(err)
		}
	}
	// A panel with a login shows the shared case's names for its stored users.
	requester, reviewer := &approvalUser{ID: requesterID, Name: f.Names.Requester}, &approvalUser{ID: reviewerID, Name: f.Names.Reviewer}
	for _, user := range []*approvalUser{requester, reviewer} {
		if err := model.Create(ctx, user); err != nil {
			t.Fatal(err)
		}
	}
	f.requester = auth.WithUser(ctx, requester)
	f.reviewer = auth.WithUser(ctx, reviewer)
	if f.review == nil {
		f.review = fixtureReview(func() *approvalFixture { return f })
	}
	f.refund = func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
		amount, err := strconv.ParseFloat(fmt.Sprint(input["amount"]), 64)
		if err != nil {
			return nil, err
		}
		order.Refunded += int64(amount)
		if err := model.Save(ctx, order); err != nil {
			return nil, err
		}
		if f.declined {
			return nil, filament.ErrActionFailed
		}

		return order, nil
	}
}

func (f *approvalFixture) refunded(t *testing.T) int64 {
	t.Helper()
	amounts, err := db.Table("approval_orders").Pluck[int64](f.requester, "refunded")
	if err != nil {
		t.Fatal(err)
	}
	var total int64
	for _, amount := range amounts {
		total += amount
	}

	return total
}

func (f *approvalFixture) round(t *testing.T, id string) approvalRound {
	t.Helper()
	row, err := db.Table("filament_approval_rounds").WhereEq("id", id).First[approvalRound](f.requester)
	if err != nil {
		t.Fatal(err)
	}

	return row
}

// pendingRound returns the ID of the one round awaiting review.
func (f *approvalFixture) pendingRound(t *testing.T) string {
	t.Helper()
	ids, err := db.Table("filament_approval_rounds").WhereNull("superseded_at").WhereNull("decision").Pluck[string](f.requester, "id")
	if err != nil || len(ids) != 1 {
		t.Fatalf("got the pending rounds %v (%v), want one", ids, err)
	}

	return ids[0]
}

// assertApprovalRequested checks that a request step closed without running
// the action, with only its popup. A modal reports the outcome under result.
func assertApprovalRequested(t *testing.T, response *webtest.Response, outcome string) {
	t.Helper()
	response.AssertOK().AssertJSONPath(outcome, "cancel").
		AssertJSONPath("notifications.0.title", "Approval requested").
		AssertJSONPath("notifications.0.status", "success").
		AssertJSONMissingPath("notifications.1")
}

func assertApprovalUnavailable(t *testing.T, err error) {
	t.Helper()
	assertStatus(t, err, 409)
	if err.Error() != "This approval is no longer available." {
		t.Fatalf("got %q, want the used approval refused", err)
	}
}

func assertStatus(t *testing.T, err error, want int) {
	t.Helper()
	if got := web.StatusOf(err); err == nil || got != want {
		t.Fatalf("got %d (%v), want %d", got, err, want)
	}
}

type approvalRefundInput struct {
	Amount int64 `json:"amount"`
}

func TestApprovalsCanOnlyAddReviewToDirectRunsAndRetriesNotReceiptReads(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	limit := f.DirectRun.ReviewFrom
	checks := 0
	review := f.review.AuthorizeDirectRunUsing(func(ctx context.Context, order *approvalOrder, target actions.ApprovalTarget) error {
		return auth.Allow(f.support[auth.User[approvalUser](ctx).ID] && order.ID == f.Target && len(target.Input) == 0)
	}).RequiredWhen(func(_ context.Context, _ *approvalOrder, input approvalRefundInput) (bool, error) {
		checks++

		return input.Amount >= limit, nil
	})
	run := func(ctx context.Context, order *approvalOrder, input approvalRefundInput) (*approvalOrder, error) {
		return f.refund(ctx, order, map[string]any{"amount": input.Amount})
	}
	refund := actions.NewAction("refund").RequiresApproval(review).Retryable(true).Handler(run).
		AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[approvalRefundInput]) error { return nil })
	other := actions.NewAction("other").RequiresApproval(review.WithoutRequiredWhen()).Handler(run)
	restricted := actions.NewAction("restricted").RequiresApproval(actions.NewApproval().RequiredWhen(func(context.Context, *approvalOrder, approvalRefundInput) (bool, error) {
		return false, nil
	})).Handler(run)
	orders := filament.NewResource[approvalOrder]().Actions(refund, other, restricted)
	high, low := approvalRefundInput{f.DirectRun.ReviewAmount}, approvalRefundInput{f.DirectRun.AllowedAmount}
	_, err := refund.Run(f.requester, orders, f.Target, high)
	assertStatus(t, err, 409)
	_, err = restricted.Run(f.requester, orders, f.Target, low)
	assertStatus(t, err, 409)
	attempt := func() (filament.ActionReceipt, error) {
		return refund.Attempt(f.requester, orders, f.Target, low, f.RequestID)
	}
	if receipt, err := attempt(); err != nil || receipt.Outcome != "success" {
		t.Fatalf("got %v, %v, want success", receipt, err)
	}
	limit = low.Amount
	_, err = attempt()
	assertStatus(t, err, 409)
	before := checks
	if receipt, err := refund.Result(f.requester, orders, f.RequestID); err != nil || receipt.Outcome != "success" || checks != before {
		t.Fatalf("got %v, %v, want success without another input check", receipt, err)
	}
	if _, err := other.Run(f.requester, orders, f.Target, high); err != nil {
		t.Fatal(err)
	}
	f.support[requesterID] = false
	_, err = refund.Result(f.requester, orders, f.RequestID)
	assertStatus(t, err, 403)
	if total := f.refunded(t); total != high.Amount+low.Amount {
		t.Fatalf("got %d refunded, want %d", total, high.Amount+low.Amount)
	}
}

func TestApprovalsCheckNormalizedModalInputAndMatchApprovedAPIReplays(t *testing.T) {
	var f *approvalFixture
	var seen []int64
	review := fixtureReview(func() *approvalFixture { return f }).
		AuthorizeDirectRunUsing(func(context.Context, *approvalOrder, actions.ApprovalTarget) error { return nil }).
		RequiredWhen(func(ctx context.Context, _ *approvalOrder, input approvalRefundInput) (bool, error) {
			seen = append(seen, input.Amount)

			return input.Amount >= f.DirectRun.ReviewFrom || (input.Amount == 42 && db.InTransaction(ctx)), nil
		})
	refund := actions.NewAction("refund").RequiresApproval(review).
		Schema([]filament.Component{forms.NewTextInput("amount").Integer().StripCharacters(",").Required(true)}).
		API(func(api *filament.ActionAPI) { api.Input(map[string]string{"refund_amount": "amount"}) }).Retryable(true).
		Handler(func(ctx context.Context, order *approvalOrder, input approvalRefundInput) (*approvalOrder, error) {
			return f.refund(ctx, order, map[string]any{"amount": input.Amount})
		}).AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[approvalRefundInput]) error { return nil })
	orders := filament.NewResource[approvalOrder]().Slug("orders").API(true).Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")}).Actions(refund)
	button, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
		record, err := model.Find[approvalOrder](ctx, f.Target)
		return &record, err
	}))
	var id string
	decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		return nil, refund.FindApproval(orders, id).Approve(ctx)
	}))
	client := newClient(t, filament.NewPanel("admin").CanAccessPanel[approvalUser](true).Resources(orders).Pages(filament.NewPage("edit").Content(filament.NewSchema(button, decide))))
	f = newApprovalFixture(t, client)
	requester := client.ActingAs(&approvalUser{ID: requesterID})
	requester.Get(editPage).AssertOK()
	submit := func(amount, id string) *webtest.Response {
		return requester.PostJSON(methodsURL, call("refund", "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{"amount": 1, "requestId": id},
			"request": call("form", "submit", map[string]any{}, map[string]any{"amount": amount}),
		}, nil))
	}
	submit("", "empty").AssertOK().AssertJSONPathWhere("result.errors.amount", func(message string) bool { return message != "" })
	assertApprovalRequested(t, submit("10,000", "large"), "result.outcome")
	if diff := gocmp.Diff([]int64{f.DirectRun.ReviewAmount}, seen); diff != "" {
		t.Fatalf("input checks (-want +got): %s", diff)
	}
	if count, err := db.Table("filament_action_receipts").Count(f.requester); err != nil || count != 0 {
		t.Fatalf("got %d receipts (%v), want none before approval", count, err)
	}
	id = f.pendingRound(t)
	client.ActingAs(&approvalUser{ID: reviewerID}).PostJSON(methodsURL, call("decide", "action", nil, nil)).AssertOK()
	post := func(amount int64) *webtest.Response {
		return requester.Do(actionPost(t, "/api/admin/orders/42/actions/refund", map[string]any{
			"input": map[string]any{"refund_amount": amount}, "approvalId": id, "requestId": "approved-refund",
		}))
	}
	post(f.DirectRun.AllowedAmount).AssertConflict()
	post(f.DirectRun.ReviewAmount).AssertOK().AssertJSONPath("meta.outcome", "success")
	post(f.DirectRun.ReviewAmount).AssertOK().AssertJSONPath("meta.outcome", "success")
	submit("42", "changed").AssertOK().AssertJSONPath("result.outcome", "failure")
	submit("9,999", "small").AssertOK()
	if total := f.refunded(t); total != f.DirectRun.AllowedAmount+f.DirectRun.ReviewAmount {
		t.Fatalf("got %d refunded, want the approved refund and the direct one", total)
	}
}

func TestApprovalsRecheckMappedInputUnderLockAndOnReplayButNotOnResultReads(t *testing.T) {
	threshold := approvalExample(t).DirectRun.ReviewFrom
	rate, extra, mappings := int64(100), int64(0), 0
	var f *approvalFixture
	refund := actions.NewAction("refund").Retryable(true).
		RequiresApproval(actions.NewApproval().
			AuthorizeDirectRunUsing(func(context.Context, *approvalOrder, actions.ApprovalTarget) error { return nil }).
			RequiredWhen(func(_ context.Context, _ *approvalOrder, input approvalRefundInput) (bool, error) {
				return input.Amount >= threshold, nil
			})).
		API(func(api *filament.ActionAPI) {
			api.InputUsing(func(ctx context.Context, _ *approvalOrder, raw map[string]any) (approvalRefundInput, error) {
				mappings++
				units, err := strconv.ParseInt(fmt.Sprint(raw["units"]), 10, 64)
				if err != nil {
					return approvalRefundInput{}, web.Errorf(422, "Invalid units")
				}
				amount := units * rate
				if db.InTransaction(ctx) {
					amount += extra
				}

				return approvalRefundInput{amount}, nil
			})
		}).Handler(func(ctx context.Context, order *approvalOrder, input approvalRefundInput) (*approvalOrder, error) {
		return f.refund(ctx, order, map[string]any{"amount": input.Amount})
	}).AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[approvalRefundInput]) error { return nil })
	orders := filament.NewResource[approvalOrder]().Slug("orders").API(true).Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")}).Actions(refund)
	client := newClient(t, filament.NewPanel("staff").Resources(orders))
	f = newApprovalFixture(t, client)
	requester := client.ActingAs(&approvalUser{ID: requesterID})
	post := func(units any, id string) *webtest.Response {
		return requester.Do(actionPost(t, "/api/staff/orders/42/actions/refund", map[string]any{"input": map[string]any{"units": units}, "requestId": id}))
	}
	post("invalid", "refund-1").AssertUnprocessable()
	post(100, "refund-1").AssertConflict().AssertJSONPath("meta.outcome", "rejected")
	post(50, "refund-1").AssertOK().AssertJSONPath("meta.outcome", "success")
	post(50, "refund-1").AssertOK().AssertJSONPath("meta.outcome", "success")
	post("50", "refund-1").AssertConflict()
	rate = 101
	post(50, "refund-1").AssertConflict()
	rate = 200
	post(50, "refund-1").AssertConflict().AssertJSONPath("meta.outcome", "rejected")
	before := mappings
	requester.Get("/api/staff/orders/actions/refund/results/refund-1").AssertOK().AssertJSONPath("meta.outcome", "success")
	if mappings != before {
		t.Fatal("result read ran the input mapper")
	}
	rate, extra = 100, 1
	post(50, "changed").AssertConflict().AssertJSONPath("meta.outcome", "rejected")
	if total := f.refunded(t); total != 5000 {
		t.Fatalf("got %d refunded, want 5000", total)
	}
}

func TestApprovalsMatchAModalRequestToMappedAPIInputAndRecheckOnReplay(t *testing.T) {
	orders := filament.NewResource[approvalOrder]().Slug("orders").API(true).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")})
	var f *approvalFixture
	refund := actions.NewAction("refund").
		Schema([]filament.Component{forms.NewTextInput("amount").Required(true)}).
		API(func(api *filament.ActionAPI) { api.Input(map[string]string{"refund_amount": "amount"}) }).
		Retryable(true).
		RequiresApproval(filament.NewApproval().
			SharedAcrossPanels(approvalExample(t).SharedPanels).
			AuthorizeRequestUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
				return auth.Allow(f.support[auth.User[approvalUser](ctx).ID])
			}).
			AuthorizeDecisionUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
				return auth.Allow(f.manager[auth.User[approvalUser](ctx).ID])
			})).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		}).
		AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[map[string]any]) error { return nil })
	orders.Actions(refund)
	button, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
		record, err := model.Find[approvalOrder](ctx, 42)
		return &record, err
	}))
	decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, arguments struct {
		ID string `json:"id"`
	},
	) (any, error) {
		return nil, refund.FindApproval(orders, arguments.ID).Approve(ctx)
	}))
	client := newClient(t,
		filament.NewPanel("staff").CanAccessPanel[approvalUser](true).OpenAPI(true).Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button})),
		filament.NewPanel("app").CanAccessPanel[approvalUser](true).Resources(orders).Pages(filament.NewPage("review").Content([]filament.Component{decide})))
	f = newApprovalFixture(t, client)
	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	document := requester.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	meta := openAPIObject(requestSchema(openAPIObject(document, "paths", "/api/staff/orders/{key}/actions/refund", "post")), "properties", "meta")
	assertJSONEqual(t, meta["required"], []string{"input", "requestId", "approvalId"})
	assertJSONEqual(t, openAPIObject(meta, "properties", "approvalId"), map[string]any{"type": "string", "format": "uuid"})

	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("refund", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{"requestId": "modal-refund"},
		"request": call("form", "submit", map[string]any{}, map[string]any{"amount": "50"}),
	}, nil)), "result.outcome")
	id := f.pendingRound(t)
	post := func(panel, amount, requestID string) *webtest.Response {
		return requester.Do(actionPost(t, "/api/"+panel+"/orders/42/actions/refund", map[string]any{
			"input": map[string]any{"refund_amount": amount}, "approvalId": id, "requestId": requestID,
		}))
	}
	post("staff", "50", "same-refund").AssertStatus(409).AssertExactJSON(f.AwaitingApproval)
	reviewer.PostJSON("/app/review", call("decide", "action", map[string]any{"id": id}, nil)).AssertOK()
	post("app", "50", "same-refund").AssertForbidden()
	post("staff", "500", "changed-refund").AssertStatus(409).AssertJSONPath("meta.outcome", "rejected").
		AssertJSONPath("errors.0.detail", "The request has changed. Request approval again.")
	if outcomes, err := db.Table("filament_action_receipts").Pluck[string](f.requester, "outcome"); err != nil || !gocmp.Equal(outcomes, []string{"failure"}) {
		t.Fatalf("got the receipts %v (%v), want one refused claim", outcomes, err)
	}
	// Reusing a request ID with different input is a receipt conflict, not an approval refusal.
	post("staff", "50", "changed-refund").AssertStatus(409).AssertExactJSON(map[string]any{
		"errors": []any{map[string]any{"status": "409", "title": "Conflict"}},
	})
	post("staff", "50", "same-refund").AssertOK().AssertJSONPath("meta.outcome", "success")
	post("staff", "50", "same-refund").AssertOK().AssertJSONPath("meta.outcome", "success")
	post("app", "50", "same-refund").AssertForbidden()
	post("staff", "50", "another-refund").AssertStatus(409).AssertJSONPath("meta.outcome", "rejected").
		AssertJSONPath("errors.0.detail", "This approval is no longer available.")
	if count, err := db.Table("filament_action_receipts").Count(f.requester); err != nil || count != 2 {
		t.Fatalf("got %d receipts (%v), want the refused claim and the approved run", count, err)
	}
	f.support[requesterID] = false
	post("staff", "50", "same-refund").AssertForbidden()
	if total := f.refunded(t); total != 50 {
		t.Fatalf("got %d refunded, want 50", total)
	}
}

func TestApprovalsDistinguishAHandlerConflictFromAnApprovalRefusalInTheAPI(t *testing.T) {
	for _, retryable := range []bool{false, true} {
		t.Run(fmt.Sprintf("retryable=%t", retryable), func(t *testing.T) {
			allowed, calls := false, 0
			orders := filament.NewResource[approvalOrder]().Slug("orders").API(true).
				Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")})
			publish := actions.NewAction("publish").RequiresApproval(actions.NewApproval()).
				RecordHandler(func(context.Context, *approvalOrder) (bool, error) { return true, nil })
			sync := actions.NewAction("sync").API(true).Retryable(retryable).
				RequiresApproval(actions.NewApproval().AuthorizeDirectRunUsing(func(context.Context, *approvalOrder, actions.ApprovalTarget) error {
					return auth.Allow(allowed)
				})).
				RecordHandler(func(ctx context.Context, order *approvalOrder) (bool, error) {
					calls++
					if calls == 2 {
						return publish.Run(ctx, orders, order.ID)
					}

					return false, web.Errorf(http.StatusConflict, "A conflicting external update occurred.")
				}).AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[struct{}]) error { return nil })
			orders.Actions(sync, publish)
			client := newClient(t, filament.NewPanel("staff").Resources(orders))
			newApprovalFixture(t, client)
			requester := client.ActingAs(&approvalUser{ID: requesterID})
			meta := map[string]any{"input": map[string]any{}}
			if retryable {
				meta["requestId"] = "sync-42"
			}
			post := func() *webtest.Response {
				return requester.Do(actionPost(t, "/api/staff/orders/42/actions/sync", meta))
			}
			post().AssertForbidden()
			allowed = true
			if retryable {
				post().AssertStatus(500).AssertJSONPath("meta.outcome", "unknown")
				post().AssertOK().AssertJSONPath("meta.outcome", "unknown")
				if calls != 1 {
					t.Fatalf("got %d handler calls, want 1", calls)
				}

				return
			}
			// Neither a handler conflict nor a nested action's refusal stopped the outer action.
			for range 2 {
				post().AssertStatus(409).AssertExactJSON(map[string]any{
					"errors": []any{map[string]any{"status": "409", "title": "Conflict"}},
				})
			}
		})
	}
}

func TestApprovalsCheckDirectPermissionForAPIRunsReplaysAndSuppliedRounds(t *testing.T) {
	allowed := true
	var fixture *approvalFixture
	refund := actions.NewAction("refund").Disabled(true).
		Schema([]filament.Component{forms.NewTextInput("amount").Required(true)}).
		API(func(api *filament.ActionAPI) { api.Input(map[string]string{"amount": "amount"}) }).Retryable(true).
		RequiresApproval(fixtureReview(func() *approvalFixture { return fixture }).
			AuthorizeDirectRunUsing(func(ctx context.Context, order *approvalOrder, target actions.ApprovalTarget) error {
				return auth.Allow(allowed && order.ID == 42 && target.Key == "42")
			})).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return fixture.refund(ctx, order, input)
		}).
		AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[map[string]any]) error { return nil })
	orders := filament.NewResource[approvalOrder]().Slug("orders").API(true).Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")}).Actions(refund)
	client := newClient(t, filament.NewPanel("staff").OpenAPI(true).Resources(orders))
	fixture = newApprovalFixture(t, client)
	requester := client.ActingAs(&approvalUser{ID: requesterID})
	document := requester.Get("/api/staff/openapi.json").AssertOK().JSON[map[string]any]()
	meta := openAPIObject(requestSchema(openAPIObject(document, "paths", "/api/staff/orders/{key}/actions/refund", "post")), "properties", "meta")
	assertJSONEqual(t, meta["required"], []string{"input", "requestId"})
	post := func() *webtest.Response {
		return requester.Do(actionPost(t, "/api/staff/orders/42/actions/refund", map[string]any{"input": map[string]any{"amount": "50"}, "requestId": "direct-refund"}))
	}
	post().AssertOK()
	post().AssertOK()
	request, err := refund.RequestApproval(fixture.requester, orders, 42, fixture.Input)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := refund.RunWithApproval(fixture.requester, orders, 42, fixture.Input, request); err == nil {
		t.Fatal("a pending request bypassed approval")
	}
	allowed = false
	post().AssertForbidden()
	if _, err := refund.Run(fixture.requester, orders, 42, fixture.Input); err == nil {
		t.Fatal("direct run allowed after revocation")
	}
	if got := fixture.refunded(t); got != 50 {
		t.Fatalf("got %d refunded, want 50", got)
	}
}

func TestApprovalsKeepStandaloneDecisionsSeparateAndPreserveEarlierRounds(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	review := f.review.Name("refund")
	for _, key := range []any{nil, ""} {
		if _, err := review.Request(f.requester, key, f.Input); err == nil {
			t.Fatalf("got a request without a key %#v", key)
		}
	}
	first, err := review.Request(f.requester, 42, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	if target := f.round(t, first.ID).Target; target == nil || *target != "42" {
		t.Fatalf("got the target %v, want the standalone key", target)
	}
	// Nobody decides their own request, even with the decision permission.
	f.manager[requesterID] = true
	err = first.Approve(f.requester)
	assertStatus(t, err, 403)
	if denial, ok := errors.AsType[*auth.Denial](err); !ok || denial.Error() != "Someone else needs to review your request." {
		t.Fatalf("got %v, want the self-review denial", err)
	}
	f.manager[requesterID] = false
	if _, err := review.Request(f.reviewer, 42, nil); web.StatusOf(err) != 403 {
		t.Fatalf("got %v, want the reviewer refused as a requester", err)
	}
	if err := first.RequestChangesWithExplanation(f.reviewer, "Check the amount."); err != nil {
		t.Fatal(err)
	}
	assertStatus(t, first.Approve(f.reviewer), 409)
	_, err = review.Revise(f.requester, 42, f.Revision, nil)
	assertStatus(t, err, 409)
	second, err := review.Revise(f.requester, 42, f.Revision, first)
	if err != nil {
		t.Fatal(err)
	}
	if err := review.Find(second.ID).Reject(f.reviewer); err != nil {
		t.Fatal(err)
	}
	original := f.round(t, first.ID)
	if *original.Decision != "changesRequested" || *original.Explanation != "Check the amount." || original.SupersededAt == nil {
		t.Fatalf("got %+v, want the earlier decision kept on a superseded round", original)
	}
	if decision := f.round(t, second.ID).Decision; *decision != "rejected" {
		t.Fatalf("got %q, want rejected", *decision)
	}
}

func TestApprovalsShareStandaloneDecisionsOnlyForTheSameLoginAndExplicitAccess(t *testing.T) {
	var id string
	view := false
	review := actions.NewApproval().Name("budget").SharedAcrossPanels([]string{"app", "staff", "accounts"}).
		AuthorizeRequestUsing(func(context.Context, *struct{}, actions.ApprovalTarget) error { return nil }).
		AuthorizeDecisionUsing(func(ctx context.Context, _ *struct{}, _ actions.ApprovalTarget) error {
			return auth.Allow(auth.ID(ctx) == strconv.FormatInt(reviewerID, 10))
		}).
		AuthorizeViewUsing(func(context.Context, *struct{}, actions.ApprovalTarget) error { return auth.Allow(view) })
	page := func() *filament.Page {
		return filament.NewPage("budget").Content([]filament.Component{
			actions.NewAction("request").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				request, err := review.Request(ctx, "spring", nil)
				if err == nil {
					id = request.ID
				}

				return nil, err
			})),
			actions.NewAction("read").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				decision, err := review.Find(id).Decision(ctx)

				return decision.Status, err
			})),
			actions.NewAction("approve").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				return nil, review.Find(id).Approve(ctx)
			})),
		})
	}
	client := newClient(t, filament.NewPanel("app").CanAccessPanel[approvalUser](true).Pages(page()),
		filament.NewPanel("staff").CanAccessPanel[approvalUser](true).Pages(page()),
		filament.NewPanel("accounts").CanAccessPanel[panelUser](true).Pages(page()))
	requester := client.ActingAs(&approvalUser{ID: requesterID})
	requester.PostJSON("/app/budget", call("request", "action", map[string]any{}, nil)).AssertOK()
	read := call("read", "action", map[string]any{}, nil)
	requester.PostJSON("/staff/budget", read).AssertForbidden()
	view = true
	requester.PostJSON("/staff/budget", read).AssertOK().AssertJSONPath("result", "pending")
	approve := call("approve", "action", map[string]any{}, nil)
	client.ActingAs(&panelUser{ID: reviewerID}).PostJSON("/accounts/budget", approve).AssertNotFound()
	if err := review.Find(id).Approve(auth.WithUser(client.Context(), &approvalUser{ID: reviewerID})); !db.IsNotFound(err) {
		t.Fatalf("got %v, want a direct call outside a panel not to find the request", err)
	}
	client.ActingAs(&approvalUser{ID: reviewerID}).PostJSON("/staff/budget", approve).AssertOK()
	view = false
	requester.PostJSON("/app/budget", read).AssertOK().AssertJSONPath("result", "approved")
}

func TestApprovalsRefuseANamedApprovalOnAnAction(t *testing.T) {
	defer func() {
		if recovered := recover(); recovered != "filament: an action's approval uses the action's name, so remove `Name()` from the approval." {
			t.Fatalf("got %v, want the named approval refused", recovered)
		}
	}()
	actions.NewAction("refund").RequiresApproval(actions.NewApproval().Name("budget"))
}

func TestApprovalsCanRemoveInheritedViewAndDirectRunPermissions(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	allow := func(context.Context, *approvalOrder, actions.ApprovalTarget) error { return nil }
	review := f.review.AuthorizeViewUsing(allow).AuthorizeDirectRunUsing(allow).
		WithoutAuthorizeViewUsing().WithoutAuthorizeDirectRunUsing()
	refund := actions.NewAction("refund").RequiresApproval(review).Handler(f.refund)
	orders := filament.NewResource[approvalOrder]().Actions(refund)
	_, err := refund.Run(f.requester, orders, f.Target, f.Input)
	assertStatus(t, err, 409)
	request, err := refund.RequestApproval(f.requester, orders, f.Target, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	_, err = request.Decision(auth.WithUser(f.requester, &approvalUser{ID: 9}))
	assertStatus(t, err, 403)
	if err := request.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
}

func TestApprovalsKeepDifferentModelsAndRecordlessBindingsSeparateOutsidePanels(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	refund := actions.NewAction("refund").RequiresApproval(f.review).Handler(f.refund)
	orders := filament.NewResource[approvalOrder]().Slug("orders").Actions(refund)
	request, err := refund.RequestApproval(f.requester, orders, f.Target, f.Input)
	if err != nil {
		t.Fatal(err)
	}

	// The action name, resource slug and key coincide, but the record has changed.
	if err := model.Create(f.requester, &project{ID: f.Target}); err != nil {
		t.Fatal(err)
	}
	allow := func(context.Context, *project, actions.ApprovalTarget) error { return nil }
	replacement := actions.NewAction("refund").RequiresApproval(actions.NewApproval().
		AuthorizeRequestUsing(allow).AuthorizeDecisionUsing(allow)).
		Handler(func(context.Context, *project, map[string]any) (bool, error) { return true, nil })
	projects := filament.NewResource[project]().Slug("orders").Actions(replacement)
	other := replacement.FindApproval(projects, request.ID)
	if err := other.Approve(f.reviewer); !db.IsNotFound(err) {
		t.Fatalf("got %v, want a different model not to find the round", err)
	}
	keyless := actions.NewAction("refund").RequiresApproval(f.review).
		InputHandler(func(context.Context, map[string]any) (bool, error) { return true, nil })
	otherOrders := filament.NewResource[approvalOrder]().Slug("orders").Actions(keyless)
	if _, err := keyless.FindApproval(otherOrders, request.ID).Input(f.requester); !db.IsNotFound(err) {
		t.Fatalf("got %v, want a recordless action not to find the round", err)
	}
	if err := request.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	if _, err := replacement.RunWithApproval(f.requester, projects, f.Target, f.Input, request); !db.IsNotFound(err) {
		t.Fatalf("got %v, want the replacement action not to spend the round", err)
	}
	if _, err := refund.RunWithApproval(f.requester, orders, f.Target, f.Input, request); err != nil {
		t.Fatal(err)
	}
}

func TestApprovalsRecheckTheLogicalRecordBeforeReadingDecidingOrRunning(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	refund := actions.NewAction("refund").RequiresApproval(f.review).Handler(f.refund)
	orders := filament.NewResource[approvalOrder]().Slug("orders").Actions(refund)
	request, err := refund.RequestApproval(f.requester, orders, f.Target, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	other, err := refund.RequestApproval(f.requester, orders, f.OtherTarget, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	if err := other.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	// Keep the frozen keys intact while pointing each round at the other logical record.
	first, second := f.round(t, request.ID).Target, f.round(t, other.ID).Target
	for id, target := range map[string]*string{request.ID: second, other.ID: first} {
		if _, err := db.Table("filament_approval_rounds").WhereEq("id", id).Update(f.requester, db.Values{"target": *target}); err != nil {
			t.Fatal(err)
		}
	}
	_, err = request.Input(f.requester)
	assertStatus(t, err, 404)
	_, err = request.Decision(f.reviewer)
	assertStatus(t, err, 404)
	assertStatus(t, request.Approve(f.reviewer), 404)
	_, err = refund.RunWithApproval(f.requester, orders, f.OtherTarget, f.Input, other)
	assertStatus(t, err, 404)
	if f.round(t, request.ID).Decision != nil || f.round(t, other.ID).Outcome != nil || f.refunded(t) != 0 {
		t.Fatal("a mismatched target was decided or spent")
	}
}

func TestApprovalsRequireTheCurrentApprovedRoundForOneExactExecution(t *testing.T) {
	var f *approvalFixture
	review := fixtureReview(func() *approvalFixture { return f })
	run := func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
		return f.refund(ctx, order, input)
	}
	refund := actions.NewAction("refund").RequiresApproval(review).Handler(run)
	ordinary := actions.NewAction("ordinary").Handler(run)
	orders := filament.NewResource[approvalOrder]().Slug("orders").Actions(refund, ordinary)
	f = newHistoryFixture(t, review, orders)
	key, input := f.Target, f.Input
	first, err := refund.RequestApproval(f.requester, orders, key, input)
	if err != nil {
		t.Fatal(err)
	}
	// A record's round stores the shared record identity, not its bare key.
	if target := f.round(t, first.ID).Target; target == nil || len(*target) != 64 || *target == "42" {
		t.Fatalf("got the target %v, want the hashed record identity", target)
	}
	if status, err := first.Decision(f.requester); err != nil || status.Status != filament.ApprovalPending || status.DecidedAt != nil || status.RequesterID != auth.ID(f.requester) || status.ReviewerID != nil {
		t.Fatalf("got %+v, %v, want a pending round", status, err)
	}
	_, err = refund.Run(f.requester, orders, key, input)
	assertStatus(t, err, 409)
	_, err = refund.RunWithApproval(f.requester, orders, key, input, first)
	assertStatus(t, err, 409)
	_, err = ordinary.RunWithApproval(f.requester, orders, key, input, first)
	assertStatus(t, err, 409)
	if err := first.ApproveWithExplanation(f.reviewer, f.Explanation); err != nil {
		t.Fatal(err)
	}
	if explanation := f.round(t, first.ID).Explanation; *explanation != f.Explanation {
		t.Fatalf("got %q, want the explanation", *explanation)
	}
	denied, err := first.Decision(auth.WithUser(f.requester, &approvalUser{ID: 9}))
	assertStatus(t, err, 403)
	if denied.RequesterID != "" || denied.ReviewerID != nil {
		t.Fatal("the denied viewer received participant IDs")
	}
	for _, reader := range []context.Context{f.requester, f.reviewer} {
		status, err := first.Decision(reader)
		if err != nil || status.Status != filament.ApprovalApproved || *status.Explanation != f.Explanation || status.DecidedAt == nil || status.Superseded {
			t.Fatalf("got %+v, %v, want the approval", status, err)
		}
		if status.RequesterID != auth.ID(f.requester) || status.ReviewerID == nil || *status.ReviewerID != auth.ID(f.reviewer) {
			t.Fatalf("got %+v, want the stored requester and reviewer IDs", status)
		}
	}
	_, err = refund.RunWithApproval(f.reviewer, orders, key, input, first)
	assertStatus(t, err, 403)
	_, err = refund.RunWithApproval(f.requester, orders, key, f.Revision, first)
	assertStatus(t, err, 409)
	_, err = refund.RunWithApproval(f.requester, orders, f.OtherTarget, input, first)
	assertStatus(t, err, 409)
	// A revision replaces a round for the same record only.
	_, err = refund.ReviseApproval(f.requester, orders, key, f.Revision, nil)
	assertStatus(t, err, 409)
	_, err = refund.ReviseApproval(f.requester, orders, f.OtherTarget, f.Revision, first)
	assertStatus(t, err, 409)
	if row := f.round(t, first.ID); row.SupersededAt != nil {
		t.Fatal("a request for another record superseded the round")
	}
	second, err := refund.ReviseApproval(f.requester, orders, key, f.Revision, first)
	if err != nil {
		t.Fatal(err)
	}
	if status, err := first.Decision(f.requester); err != nil || status.Status != filament.ApprovalApproved || !status.Superseded {
		t.Fatalf("got %+v, %v, want the superseded approval", status, err)
	}
	_, err = refund.RunWithApproval(f.requester, orders, key, input, first)
	assertStatus(t, err, 409)
	if err := second.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	if _, err := refund.RunWithApproval(f.requester, orders, strconv.FormatInt(key, 10), maps.Clone(f.Revision), second); err != nil {
		t.Fatal(err)
	}
	_, err = refund.RunWithApproval(f.requester, orders, key, f.Revision, second)
	assertStatus(t, err, 409)
	if total := f.refunded(t); total != 500 {
		t.Fatalf("got %d refunded, want 500", total)
	}
	changes := f.changes(t)
	if len(changes) != 1 {
		t.Fatalf("got %v, want the approved run's change", changes)
	}
	assertApprovedChange(t, changes[0], second.ID)
}

func TestApprovalsRecheckApprovalAndAccessForDuplicateAttemptsAndResultReads(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	refund := actions.NewAction("refund").RequiresApproval(f.review).Retryable(true).Handler(f.refund).
		AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[map[string]any]) error { return nil })
	orders := filament.NewResource[approvalOrder]().Actions(refund)
	approval, err := refund.RequestApproval(f.requester, orders, f.Target, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	attempt := func() (filament.ActionReceipt, error) {
		return refund.AttemptWithApproval(f.requester, orders, f.Target, f.Input, f.RequestID, approval)
	}
	_, err = attempt()
	assertStatus(t, err, 409)
	if count, err := db.Table("filament_action_receipts").Count(f.requester); err != nil || count != 0 {
		t.Fatalf("got %d receipts (%v), want none", count, err)
	}
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	for range 2 {
		if receipt, err := attempt(); err != nil || receipt.Outcome != "success" {
			t.Fatalf("got %+v, %v, want success", receipt, err)
		}
	}
	// A used approval only replays the attempt that used it, so a new request ID stores nothing.
	_, err = refund.AttemptWithApproval(f.requester, orders, f.Target, f.Input, "another-refund", approval)
	assertApprovalUnavailable(t, err)
	if count, err := db.Table("filament_action_receipts").Count(f.requester); err != nil || count != 1 {
		t.Fatalf("got %d receipts (%v), want one", count, err)
	}
	f.support[requesterID] = false
	_, err = attempt()
	assertStatus(t, err, 403)
	_, err = refund.Result(f.requester, orders, f.RequestID)
	assertStatus(t, err, 403)
	if total := f.refunded(t); total != 50 {
		t.Fatalf("got %d refunded, want 50", total)
	}
}

func TestApprovalsKeepAnApprovedDecisionAfterThePaymentFails(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	viewable := true
	var refusal error
	refund := actions.NewAction("refund").RequiresApproval(f.review).Handler(f.refund)
	refuse := actions.NewAction("refuse").RequiresApproval(f.review).
		Handler(func(context.Context, *approvalOrder, map[string]any) (*approvalOrder, error) {
			return nil, refusal
		})
	orders := filament.NewResource[approvalOrder]().
		AuthorizeRecordUsing(func(context.Context, *approvalOrder) error { return auth.Allow(viewable) }).
		Actions(refund, refuse)
	approval, err := refund.RequestApproval(f.requester, orders, f.Target, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	// The run rechecks record access on the locked record, and a refusal leaves the round unused.
	viewable = false
	_, err = refund.RunWithApproval(f.requester, orders, f.Target, f.Input, approval)
	assertStatus(t, err, 403)
	if row := f.round(t, approval.ID); row.Outcome != nil {
		t.Fatalf("got the outcome %q, want the round still unused", *row.Outcome)
	}
	if total := f.refunded(t); total != 0 {
		t.Fatalf("got %d refunded, want 0", total)
	}
	viewable = true
	f.declined = true
	if _, err := refund.RunWithApproval(f.requester, orders, f.Target, f.Input, approval); !errors.Is(err, filament.ErrActionFailed) {
		t.Fatalf("got %v, want the declined payment", err)
	}
	if row := f.round(t, approval.ID); *row.Decision != "approved" || *row.Outcome != "failure" {
		t.Fatalf("got %+v, want an approved round with a failed outcome", row)
	}
	if total := f.refunded(t); total != 0 {
		t.Fatalf("got %d refunded, want 0", total)
	}
	// A client error or a missing record the handler returns also confirms the failure.
	for _, refusal = range []error{
		web.Errorf(http.StatusForbidden, "The provider refused the refund."),
		fmt.Errorf("load the payment: %w", sql.ErrNoRows),
	} {
		request, err := refuse.RequestApproval(f.requester, orders, f.Target, f.Input)
		if err != nil {
			t.Fatal(err)
		}
		if err := request.Approve(f.reviewer); err != nil {
			t.Fatal(err)
		}
		if _, err := refuse.RunWithApproval(f.requester, orders, f.Target, f.Input, request); err == nil {
			t.Fatalf("got no error, want %v", refusal)
		}
		if row := f.round(t, request.ID); row.Outcome == nil || *row.Outcome != "failure" {
			t.Fatalf("got %+v after %v, want a failed outcome", row, refusal)
		}
	}
}

func TestApprovalsShowReviewersReadableFieldsAndOnlyTheListedActionInputs(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	hidesAmounts := false
	refund := actions.NewAction("refund").RequiresApproval(f.review.ReviewableInputs([]string{"amount", "reason"})).Handler(f.refund)
	orders := filament.NewResource[approvalOrder]().
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("amount").Readable(func(ctx context.Context) (bool, error) {
			return f.manager[auth.User[approvalUser](ctx).ID] && !hidesAmounts, nil
		})}).
		Actions(refund)
	input := maps.Clone(f.Input)
	input["card"] = "4242"
	request, err := refund.RequestApproval(f.requester, orders, f.Target, input)
	if err != nil {
		t.Fatal(err)
	}
	// The requester entered the input, so they may read it without the decision permission.
	got, err := request.Input(f.requester)
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, got, map[string]any{"reason": f.Input["reason"]})
	_, err = request.Input(auth.WithUser(f.requester, &approvalUser{ID: 9}))
	assertStatus(t, err, 403)
	for _, test := range []struct {
		hidesAmounts bool
		want         map[string]any
	}{
		{false, f.Input},
		{true, map[string]any{"reason": f.Input["reason"]}},
	} {
		hidesAmounts = test.hidesAmounts
		got, err := request.Input(f.reviewer)
		if err != nil {
			t.Fatal(err)
		}
		assertJSONEqual(t, got, test.want)
	}
}

func TestApprovalsReleaseUnusedWholeSelectionsAndConsumeStartedRunsOnce(t *testing.T) {
	for _, test := range []struct {
		outcome, status string
		failure         error
	}{
		{"success", "completed", nil},
		{"failure", "failed", filament.ErrActionFailed},
		{"unknown", "unknown", errors.New("lost response")},
	} {
		t.Run(test.outcome, func(t *testing.T) {
			var f *approvalFixture
			allowed := true
			calls := 0
			review := fixtureReview(func() *approvalFixture { return f }).
				AuthorizeRequestUsing(func(_ context.Context, record *approvalOrder, _ actions.ApprovalTarget) error {
					return auth.Allow(allowed || record.ID != f.OtherTarget)
				}).AuthorizeDirectRunUsing(func(context.Context, *approvalOrder, actions.ApprovalTarget) error { return nil }).
				RequiredWhen(func(_ context.Context, record *approvalOrder, input approvalRefundInput) (bool, error) {
					return record.ID == f.OtherTarget && input.Amount >= f.DirectRun.ReviewFrom, nil
				})
			settle := actions.NewAction("settle").RequiresApproval(review).BulkHandlerWithInput(func(ctx context.Context, records []*approvalOrder, input approvalRefundInput) error {
				calls++
				for _, record := range records {
					if _, err := f.refund(ctx, record, map[string]any{"amount": input.Amount}); err != nil {
						return err
					}
				}

				return test.failure
			})
			individual := actions.NewAction("refund").RequiresApproval(review).Handler(func(_ context.Context, order *approvalOrder, _ approvalRefundInput) (int64, error) {
				return order.ID, nil
			})
			orders := filament.NewResource[approvalOrder]().Actions(settle, individual)
			f = newHistoryFixture(t, review, orders)
			selection, err := orders.SelectAllRecords(f.requester)
			if err != nil {
				t.Fatal(err)
			}
			input := approvalRefundInput{f.DirectRun.ReviewAmount}
			check := func(status string, options ...filament.BulkActionOption) {
				t.Helper()
				results, err := settle.RunBulk(f.requester, orders, selection, input, options...)
				want := []filament.BulkActionResult{{Key: "42", Status: status}, {Key: "43", Status: status}}
				if diff := gocmp.Diff(want, results); err != nil || diff != "" {
					t.Fatalf("results (-want +got): %s, error %v", diff, err)
				}
			}
			check("rejected")
			request, err := settle.RequestBulkApproval(f.requester, orders, selection, input)
			if err != nil {
				t.Fatal(err)
			}
			if err := request.Approve(f.reviewer); err != nil {
				t.Fatal(err)
			}
			_, err = settle.RunBulk(f.requester, orders, selection, approvalRefundInput{1}, request)
			assertStatus(t, err, 409)
			allowed = false
			check("rejected", request)
			if calls != 0 || f.round(t, request.ID).Outcome != nil {
				t.Fatal("a rejected selection consumed the approval")
			}
			allowed = true
			check(test.status, request)
			_, err = settle.RunBulk(f.requester, orders, selection, input, request)
			assertApprovalUnavailable(t, err)
			if outcome := f.round(t, request.ID).Outcome; calls != 1 || outcome == nil || *outcome != test.outcome {
				t.Fatalf("got %d calls with outcome %v, want one %s", calls, outcome, test.outcome)
			}
			var want int64
			if test.failure == nil {
				want = 2 * input.Amount
				for _, change := range f.changes(t) {
					assertApprovedChange(t, change, request.ID)
				}
			}
			if total := f.refunded(t); total != want {
				t.Fatalf("got %d refunded, want %d", total, want)
			}
			results, err := individual.RunBulk(f.requester, orders, selection, input)
			if err != nil || len(results) != 2 || results[0].Status != "completed" || results[1].Status != "rejected" {
				t.Fatalf("got %v, %v, want only the second record rejected", results, err)
			}
		})
	}
}

func TestApprovalsBindABulkApprovalToTheExactSelectionAndReportEachRecord(t *testing.T) {
	var f *approvalFixture
	review := fixtureReview(func() *approvalFixture { return f })
	refund := actions.NewAction("bulkRefund").RequiresApproval(review).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		})
	orders := filament.NewResource[approvalOrder]().Slug("orders").Actions(refund)
	f = newHistoryFixture(t, review, orders)
	both, err := orders.SelectRecords(f.requester, []int64{f.Target, f.OtherTarget})
	if err != nil {
		t.Fatal(err)
	}
	// An empty selection has no record to check, so it can't be requested.
	none, err := orders.SelectRecords(f.requester, []int64{})
	if err != nil {
		t.Fatal(err)
	}
	_, err = refund.RequestBulkApproval(f.requester, orders, none, f.Input)
	assertStatus(t, err, 422)
	approval, err := refund.RequestBulkApproval(f.requester, orders, both, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	if target := f.round(t, approval.ID).Target; target != nil {
		t.Fatalf("got the target %q, want none for a bulk round", *target)
	}
	_, err = refund.RunBulk(f.requester, orders, both, f.Input, approval)
	assertStatus(t, err, 409)
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	one, err := orders.SelectRecords(f.requester, []int64{f.Target})
	if err != nil {
		t.Fatal(err)
	}
	_, err = refund.ReviseBulkApproval(f.requester, orders, both, f.Revision, nil)
	assertStatus(t, err, 409)
	_, err = refund.ReviseBulkApproval(f.requester, orders, one, f.Revision, approval)
	assertStatus(t, err, 409)
	_, err = refund.RunBulk(f.requester, orders, one, f.Input, approval)
	assertStatus(t, err, 409)
	_, err = refund.RunBulk(f.requester, orders, both, f.Revision, approval)
	assertStatus(t, err, 409)
	_, err = refund.RunBulk(f.requester, orders, both, f.Input)
	assertStatus(t, err, 409)
	if _, err := db.Table("approval_orders").WhereEq("id", f.OtherTarget).Delete(f.requester); err != nil {
		t.Fatal(err)
	}
	results, err := refund.RunBulk(f.requester, orders, both, f.Input, approval)
	if err != nil {
		t.Fatal(err)
	}
	want := []filament.BulkActionResult{{Key: "42", Status: "completed"}, {Key: "43", Status: "rejected"}}
	if diff := gocmp.Diff(want, results); diff != "" {
		t.Fatalf("results (-want +got): %s", diff)
	}
	// Each record's write is attributed to the bulk round. The deleted record wrote nothing.
	changes := f.changes(t)
	if len(changes) != 1 {
		t.Fatalf("got %v, want the completed record's change", changes)
	}
	assertApprovedChange(t, changes[0], approval.ID)
	_, err = refund.RunBulk(f.requester, orders, both, f.Input, approval)
	assertStatus(t, err, 409)
	if row := f.round(t, approval.ID); *row.Decision != "approved" || *row.Outcome != "partialSuccess" {
		t.Fatalf("got %+v, want an approved round with a partial success", row)
	}
	if total := f.refunded(t); total != 50 {
		t.Fatalf("got %d refunded, want 50", total)
	}
}

func TestApprovalsBindBulkKeysToTheirLogicalConnection(t *testing.T) {
	// Both connections can see the same stored round and record keys.
	file := config.Connection{URL: "sqlite:" + t.TempDir() + "/orders.sqlite"}
	client := laraveltest.New(t, laravel.Options{
		Drivers: []db.Driver{sqlite.Driver},
		Configure: func(configuration *config.Config, _ *config.Env) {
			configuration.Database = config.Database{
				Default:     "main",
				Connections: map[string]config.Connection{"main": file, "second": file},
			}
		},
	})
	if err := filament.ApprovalRoundsMigration().Run(client.Context()); err != nil {
		t.Fatal(err)
	}
	if err := approvalMigration.Run(client.Context()); err != nil {
		t.Fatal(err)
	}
	f := newApprovalFixture(t, client)
	refund := actions.NewAction("refund").RequiresApproval(f.review).Handler(f.refund)
	orders := filament.NewResource[approvalOrder]().Actions(refund)
	selection, err := orders.SelectRecords(f.requester, []int64{f.Target})
	if err != nil {
		t.Fatal(err)
	}
	request, err := refund.RequestBulkApproval(f.requester, orders, selection, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	if err := request.Approve(db.Connection(f.reviewer, "second")); !db.IsNotFound(err) {
		t.Fatalf("got %v, want the second connection not to find the round", err)
	}
	if err := request.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
}

func TestApprovalsRejectChangedBulkInputBeforeRunningTheNextRecord(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	refund := actions.NewAction("refund").RequiresApproval(f.review).Handler(f.refund)
	orders := filament.NewResource[approvalOrder]().Slug("orders").Actions(refund)
	both, err := orders.SelectRecords(f.requester, []int64{f.Target, f.OtherTarget})
	if err != nil {
		t.Fatal(err)
	}
	request, err := refund.RequestBulkApproval(f.requester, orders, both, f.Input)
	if err != nil {
		t.Fatal(err)
	}
	if err := request.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	results, err := refund.RunBulk(f.requester, orders, both, f.Input, request, filament.ContinueUsing(func(filament.BulkActionResult) bool {
		f.Input["amount"] = f.Revision["amount"]

		return true
	}))
	if err != nil {
		t.Fatal(err)
	}
	want := []filament.BulkActionResult{{Key: "42", Status: "completed"}, {Key: "43", Status: "rejected"}}
	if diff := gocmp.Diff(want, results); diff != "" {
		t.Fatalf("results (-want +got): %s", diff)
	}
	if total := f.refunded(t); total != 50 || *f.round(t, request.ID).Outcome != "partialSuccess" {
		t.Fatalf("got %d refunded, want only the original 50 and a partial success", total)
	}
}

func TestApprovalsRunAPageModalOnlyThroughTheApprovedRound(t *testing.T) {
	var f *approvalFixture
	refund := actions.NewAction("refund").
		Color(func(*filament.Context) (filament.Color, error) { return filament.ColorWarning, nil }).
		Modal(schemas.NewModal().Heading(func(ctx *filament.Context) (string, error) {
			order, err := ctx.Subject[approvalOrder]()
			if err != nil {
				return "", err
			}

			return fmt.Sprintf("Refund order %d?", order.ID), nil
		}).Description("The payment will be returned.").SubmitActionLabel("Issue refund").CancelActionLabel("Go back")).
		Schema([]filament.Component{forms.NewTextInput("amount").Required(true)}).
		RequiresApproval(filament.NewApproval().
			AuthorizeRequestUsing(func(context.Context, *approvalOrder, filament.ApprovalTarget) error { return nil }).
			AuthorizeDecisionUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
				return auth.Allow(f.manager[auth.User[approvalUser](ctx).ID])
			})).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		})
	orders := filament.NewResource[approvalOrder]().Actions(refund)
	button, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
		record, err := model.Find[approvalOrder](ctx, 42)
		return &record, err
	})
	button.Subject(subject)
	timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(orders)})
	decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, arguments struct {
		ID string `json:"id"`
	},
	) (any, error) {
		return nil, refund.FindApproval(orders, arguments.ID).Approve(ctx)
	}))
	client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button, decide, timeline})))
	f = newApprovalFixture(t, client)
	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	requester.Get("/staff/support").AssertOK().AssertProp("page.schema.0.surfaces.modal.props.submitActionLabel", "Issue refund")
	submit := func(arguments map[string]any, amount string) *webtest.Response {
		return requester.PostJSON("/staff/support", call("refund", "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": arguments,
			"request": call("form", "submit", map[string]any{}, map[string]any{"amount": amount}),
		}, nil))
	}
	assertApprovalRequested(t, submit(map[string]any{}, "40"), "result.outcome")
	first := f.pendingRound(t)
	assertApprovalRequested(t, submit(map[string]any{"previousApprovalId": first}, "50"), "result.outcome")
	second := f.pendingRound(t)
	if f.round(t, first).SupersededAt == nil {
		t.Fatal("the revision did not supersede the first round")
	}
	submit(map[string]any{"previousApprovalId": first}, "60").AssertStatus(409)
	reviewer.PostJSON("/staff/support", call("decide", "action", map[string]any{"id": second}, nil)).AssertOK()
	requester.PostJSON("/staff/support", call("timeline", "getTimeline", map[string]any{
		"focus": map[string]any{"source": "approvals", "id": second},
	}, nil)).AssertOK().
		AssertJSONPath("result.sources.0.entries.0.data.confirmation", map[string]any{
			"heading": "Refund order 42?", "description": "The payment will be returned.",
			"submitActionLabel": "Issue refund", "cancelActionLabel": "Go back", "color": "warning",
		})
	submit(map[string]any{"approvalId": second}, "500").AssertStatus(409)
	submit(map[string]any{"approvalId": first}, "40").AssertStatus(409)
	submit(map[string]any{"approvalId": second}, "50").AssertOK()
	submit(map[string]any{"approvalId": second}, "50").AssertStatus(409)
	if total := f.refunded(t); total != 50 {
		t.Fatalf("got %d refunded, want 50", total)
	}
	if outcome := f.round(t, second).Outcome; *outcome != "success" {
		t.Fatalf("got %q, want success", *outcome)
	}
}

func TestApprovalsGuardRecordlessHandlersOnDirectRunsRetriesAndPageSubmits(t *testing.T) {
	var f *approvalFixture
	adjust := actions.NewAction("adjust").
		Retryable(true).
		RequiresApproval(filament.NewApproval().
			AuthorizeRequestUsing(func(ctx context.Context, record *struct{}, target filament.ApprovalTarget) error {
				return auth.Allow(f.support[auth.User[approvalUser](ctx).ID] && record == nil && target.Key == "")
			}).
			AuthorizeDecisionUsing(func(ctx context.Context, _ *struct{}, _ filament.ApprovalTarget) error {
				return auth.Allow(f.manager[auth.User[approvalUser](ctx).ID])
			})).
		InputHandler(func(ctx context.Context, input map[string]any) (int64, error) {
			order, err := model.Find[approvalOrder](ctx, 42)
			if err != nil {
				return 0, err
			}
			amount := int64(1)
			if value, ok := input["amount"]; ok {
				amount, err = strconv.ParseInt(fmt.Sprint(value), 10, 64)
				if err != nil {
					return 0, err
				}
			}
			order.Refunded += amount

			return order.Refunded, model.Save(ctx, &order)
		}).
		AuthorizeResultUsing(func(context.Context, filament.ActionRequest[map[string]any]) error { return nil })
	orders := filament.NewResource[approvalOrder]().Actions(adjust)
	button, err := actions.Lookup(orders, "adjust")
	if err != nil {
		t.Fatal(err)
	}
	plain := actions.NewAction("plain").Action(filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return nil, nil }))
	decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, arguments struct {
		ID string `json:"id"`
	},
	) (any, error) {
		return nil, adjust.FindApproval(orders, arguments.ID).Approve(ctx)
	}))
	client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button, plain, decide})))
	f = newApprovalFixture(t, client)
	input := f.Input

	_, err = adjust.Run(f.requester, orders, input)
	assertStatus(t, err, 409)
	_, err = adjust.Attempt(f.requester, orders, input, "plain")
	assertStatus(t, err, 409)
	approval, err := adjust.RequestApproval(f.requester, orders, input)
	if err != nil {
		t.Fatal(err)
	}
	attempt := func(input map[string]any, requestID string) (filament.ActionReceipt, error) {
		return adjust.AttemptWithApproval(f.requester, orders, input, requestID, approval)
	}
	_, err = attempt(input, "early")
	assertStatus(t, err, 409)
	if count, err := db.Table("filament_action_receipts").Count(f.requester); err != nil || count != 0 {
		t.Fatalf("got %d receipts (%v), want none", count, err)
	}
	assertStatus(t, approval.Approve(f.requester), 403)
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	_, err = attempt(f.Revision, "changed")
	assertStatus(t, err, 409)
	for range 2 {
		if receipt, err := attempt(input, "approved"); err != nil || receipt.Outcome != "success" {
			t.Fatalf("got %+v, %v, want success", receipt, err)
		}
	}
	_, err = attempt(input, "again")
	assertApprovalUnavailable(t, err)
	if count, err := db.Table("filament_action_receipts").Count(f.requester); err != nil || count != 1 {
		t.Fatalf("got %d receipts (%v), want only the approved attempt", count, err)
	}
	if outcome := f.round(t, approval.ID).Outcome; *outcome != "success" {
		t.Fatalf("got %q, want success", *outcome)
	}
	_, err = adjust.ReviseApproval(f.requester, orders, input, nil)
	assertStatus(t, err, 409)
	_, err = adjust.ReviseApproval(f.requester, orders, input, approval)
	assertStatus(t, err, 409)
	second, err := adjust.RequestApproval(f.requester, orders, input)
	if err != nil {
		t.Fatal(err)
	}
	if err := second.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	_, err = adjust.RunWithApproval(f.requester, orders, f.Revision, second)
	assertStatus(t, err, 409)
	if _, err := adjust.RunWithApproval(f.requester, orders, input, second); err != nil {
		t.Fatal(err)
	}
	_, err = adjust.RunWithApproval(f.requester, orders, input, second)
	assertStatus(t, err, 409)
	if total := f.refunded(t); total != 100 {
		t.Fatalf("got %d refunded, want 100", total)
	}

	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("adjust", "action", map[string]any{}, nil)), "outcome")
	id := f.pendingRound(t)
	arguments := func(requestID string) map[string]any { return map[string]any{"approvalId": id, "requestId": requestID} }
	requester.PostJSON("/staff/support", call("adjust", "action", arguments("early"), nil)).AssertStatus(409)
	reviewer.PostJSON("/staff/support", call("decide", "action", map[string]any{"id": id}, nil)).AssertOK()
	for range 2 {
		requester.PostJSON("/staff/support", call("adjust", "action", arguments("page"), nil)).AssertOK().AssertJSONMissingPath("outcome")
	}
	requester.PostJSON("/staff/support", call("adjust", "action", arguments("again"), nil)).AssertStatus(409).
		AssertJSONPath("message", "This approval is no longer available.")
	if outcomes, err := db.Table("filament_action_receipts").OrderBy("outcome").Pluck[string](f.requester, "outcome"); err != nil || !gocmp.Equal(outcomes, []string{"success", "success"}) {
		t.Fatalf("got the receipts %v (%v), want only the two approved attempts", outcomes, err)
	}
	requester.PostJSON("/staff/support", call("plain", "action", map[string]any{"approvalId": id}, nil)).AssertStatus(409)
	requester.PostJSON("/staff/support", call("plain", "action", map[string]any{}, nil)).AssertOK()
	if total := f.refunded(t); total != 101 {
		t.Fatalf("got %d refunded, want 101", total)
	}
}

func TestApprovalsGuardDeleteActionsForTheApprovedRecordOnEveryPath(t *testing.T) {
	var f *approvalFixture
	remove := actions.NewDeleteAction().RequiresApproval(filament.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(f.support[auth.User[approvalUser](ctx).ID])
		}).
		AuthorizeDecisionUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(f.manager[auth.User[approvalUser](ctx).ID])
		}))
	orders := filament.NewResource[approvalOrder]().ModelLabel("order").Actions(remove)
	button, err := actions.Lookup(orders, "delete")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
		record, err := model.Find[approvalOrder](ctx, 43)
		return &record, err
	})
	button.Subject(subject)
	timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(orders)})
	decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, arguments struct {
		ID string `json:"id"`
	},
	) (any, error) {
		return nil, remove.FindApproval(orders, arguments.ID).Approve(ctx)
	}))
	client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button, decide, timeline})))
	f = newApprovalFixture(t, client)
	remaining := func() []int64 {
		ids, err := db.Table("approval_orders").OrderBy("id").Pluck[int64](f.requester, "id")
		if err != nil {
			t.Fatal(err)
		}

		return ids
	}

	approval, err := remove.RequestApproval(f.requester, orders, f.Target)
	if err != nil {
		t.Fatal(err)
	}
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	_, err = remove.Run(f.requester, orders, f.Target)
	assertStatus(t, err, 409)
	_, err = remove.RunWithApproval(f.requester, orders, f.OtherTarget, approval)
	assertStatus(t, err, 409)
	if deleted, err := remove.RunWithApproval(f.requester, orders, f.Target, approval); err != nil || !deleted {
		t.Fatalf("got %v, %v, want the approved delete", deleted, err)
	}
	_, err = remove.RunWithApproval(f.requester, orders, f.Target, approval)
	assertStatus(t, err, 409)
	if diff := gocmp.Diff([]int64{f.OtherTarget}, remaining()); diff != "" {
		t.Fatalf("remaining (-want +got): %s", diff)
	}

	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	requester.Get("/staff/support").AssertOK().AssertProp("page.schema.0.surfaces.modal.props.submitActionLabel", "Request approval")
	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("delete", "action", map[string]any{}, nil)), "outcome")
	if diff := gocmp.Diff([]int64{f.OtherTarget}, remaining()); diff != "" {
		t.Fatalf("the request step deleted the record (-want +got): %s", diff)
	}
	id := f.pendingRound(t)
	requester.PostJSON("/staff/support", call("delete", "action", map[string]any{"approvalId": id}, nil)).AssertStatus(409)
	reviewer.PostJSON("/staff/support", call("decide", "action", map[string]any{"id": id}, nil)).AssertOK()
	requester.PostJSON("/staff/support", call("timeline", "getTimeline", map[string]any{}, nil)).AssertOK().
		AssertJSONPath("result.sources.0.entries.0.data.confirmation", map[string]any{
			"heading": "Delete order", "description": "Are you sure you would like to do this?",
			"submitActionLabel": "Delete", "cancelActionLabel": "Cancel", "color": "danger",
		})
	requester.PostJSON("/staff/support", call("delete", "action", map[string]any{"approvalId": id}, nil)).AssertOK()
	if ids := remaining(); len(ids) != 0 {
		t.Fatalf("got %v, want the approved record deleted", ids)
	}
	if outcome := f.round(t, id).Outcome; *outcome != "success" {
		t.Fatalf("got %q, want success", *outcome)
	}
}

func TestApprovalsShareReviewOnlyBetweenOptedInPanelsAndKeepExecutionWithTheOriginalPanel(t *testing.T) {
	var f *approvalFixture
	var appRequest func(string) *actions.ApprovalRequest
	var appRun func(context.Context) (any, error)
	shared := approvalExample(t).SharedPanels
	canViewOrder := true
	panel := func(id string, review *actions.Approval) *filament.Panel {
		if id == "app" {
			review.AuthorizeDirectRunUsing(func(ctx context.Context, _ *approvalOrder, _ actions.ApprovalTarget) error {
				return auth.Allow(auth.User[approvalUser](ctx).ID == reviewerID)
			})
		}
		refund := actions.NewAction("refund").
			RequiresApproval(review.ReviewableInputs([]string{"amount"})).
			Schema([]filament.Component{forms.NewTextInput("amount").Required(true)}).
			Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
				return f.refund(ctx, order, input)
			})
		orders := filament.NewResource[approvalOrder]().Actions(refund).
			AuthorizeRecordUsing(func(_ context.Context, order *approvalOrder) error {
				return auth.Allow(id != "staff" || (canViewOrder && order.ID == f.Target))
			})
		button, err := actions.Lookup(orders, "refund")
		if err != nil {
			t.Fatal(err)
		}
		subject := filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
			record, err := model.Find[approvalOrder](ctx, f.Target)

			return &record, err
		})
		timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(orders)})
		content := []filament.Component{button.Subject(subject), timeline}
		switch id {
		case "app":
			appRequest = func(id string) *actions.ApprovalRequest { return refund.FindApproval(orders, id) }
			appRun = func(ctx context.Context) (any, error) { return refund.Run(ctx, orders, f.Target, f.Input) }
		case "staff":
			content = append(content, actions.NewAction("stale").Action(filament.NewMethod(func(ctx *filament.Context, input map[string]string) (any, error) {
				if input["id"] == "" {
					return appRun(ctx)
				}

				return appRequest(input["id"]).Input(ctx)
			})))
		}

		return filament.NewPanel(id).CanAccessPanel[approvalUser](true).Resources(orders).Pages(filament.NewPage("order").Content(content))
	}
	review := func() *actions.Approval {
		return fixtureReview(func() *approvalFixture { return f }).SharedAcrossPanels(shared)
	}
	client := newClient(t,
		panel("app", review()), panel("staff", review().SharedAcrossPanels([]string{"staff", "app", "staff"})),
		panel("other", review()), panel("local", review().WithoutSharedPanels()),
		panel("extra", review().SharedAcrossPanels([]string{"app", "staff", "extra"})))
	f = newApprovalFixture(t, client)
	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	submit := func(panel string, mount map[string]any) *webtest.Response {
		return requester.PostJSON("/"+panel+"/order", call("refund", "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": mount,
			"request": call("form", "submit", map[string]any{}, map[string]any{"amount": "50"}),
		}, nil))
	}
	submit("app", map[string]any{}).AssertOK()
	id := f.pendingRound(t)
	entry := func(as *laraveltest.Client, panel string) *webtest.Response {
		return as.PostJSON("/"+panel+"/order", call("timeline", "getTimeline", map[string]any{}, nil)).AssertOK()
	}
	decide := func(as *laraveltest.Client, panel string) *webtest.Response {
		return as.PostJSON("/"+panel+"/order", call("timeline", "approvals:decide", map[string]any{"id": id, "decision": "approve"}, nil))
	}
	run := func(panel string) *webtest.Response {
		return requester.PostJSON("/"+panel+"/order", call("timeline", "approvals:run", map[string]any{"id": id}, nil))
	}
	const entries = "result.sources.0.entries"
	for _, panel := range []string{"other", "local", "extra"} {
		entry(reviewer, panel).AssertJSONCount(entries, 0)
		decide(reviewer, panel).AssertNotFound()
	}
	entry(requester, "staff").AssertJSONCount(entries, 0)
	submit("staff", map[string]any{"previousApprovalId": id}).AssertConflict()
	f.manager[requesterID] = true
	entry(requester, "staff").AssertJSONPath(entries+".0.data.canDecide", false)
	decide(requester, "staff").AssertForbidden()
	canViewOrder = false
	decide(reviewer, "staff").AssertNotFound()
	reviewer.PostJSON("/staff/order", call("stale", "action", map[string]any{"id": id}, nil)).AssertNotFound()
	reviewer.PostJSON("/staff/order", call("stale", "action", map[string]any{}, nil)).AssertNotFound()
	canViewOrder = true
	entry(reviewer, "staff").AssertJSONPath(entries+".0.data.canDecide", true)
	decide(reviewer, "staff").AssertOK()
	entry(requester, "staff").AssertJSONPath(entries+".0.data.canRun", false)
	run("staff").AssertForbidden()
	f.manager[requesterID] = false
	submit("staff", map[string]any{}).AssertOK()
	entry(requester, "app").AssertJSONPath(entries+".0.data.canRun", true)
	run("app").AssertOK()
	run("app").AssertConflict()
	reviewer.PostJSON("/staff/order", call("timeline", "getTimeline", map[string]any{
		"focus": map[string]any{"source": "approvals", "id": id},
	}, nil)).AssertOK().AssertJSONPath(entries+".0.data.outcome", "success")
	if total := f.refunded(t); total != 50 || f.round(t, id).SupersededAt != nil {
		t.Fatalf("got %d refunded, want one execution of the original round", total)
	}
}

func TestApprovalsLetReviewersDecideAndRequestersRunFromTheRecordTimeline(t *testing.T) {
	var f *approvalFixture
	var blockedBy string
	refund := actions.NewAction("refund").
		Label("Refund").
		AuthorizeUsing(func(*filament.Context) error { return auth.Allow(blockedBy != "authorization") }).
		Hidden(func(*filament.Context) (bool, error) { return blockedBy == "hidden", nil }).
		Disabled(func(*filament.Context) (bool, error) { return blockedBy == "disabled", nil }).
		Schema([]filament.Component{
			// A section doesn't add to the input's path, so the timeline still finds the field's label.
			schemas.NewSection("Refund").Schema([]filament.Component{forms.NewTextInput("amount").Label("Refund amount").Required(true)}),
			forms.NewTextInput("reason"),
		}).
		SuccessNotificationTitle("Refunded").
		SuccessRedirectURL("/orders").
		RequiresApproval(filament.NewApproval().
			AuthorizeDirectRunUsing(func(ctx context.Context, order *approvalOrder, target filament.ApprovalTarget) error {
				return auth.Allow(auth.User[approvalUser](ctx).ID == reviewerID && order.ID == f.Target && target.Key == "42")
			}).
			AuthorizeRequestUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
				return auth.Allow(f.support[auth.User[approvalUser](ctx).ID])
			}).
			AuthorizeDecisionUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
				return auth.Allow(f.manager[auth.User[approvalUser](ctx).ID])
			}).
			ReviewableInputs([]string{"amount", "reason"})).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		})
	orders := filament.NewResource[approvalOrder]().Actions(refund)
	order := func() *filament.Subject {
		return filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
			record, err := model.Find[approvalOrder](ctx, 42)
			return &record, err
		})
	}
	button, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(order())
	timeline := schemas.NewTimeline().Subject(order()).Sources([]filament.TimelineSource{filament.ApprovalsForRecord(orders)})
	client := newClient(t, filament.NewPanel("staff").CanAccessPanel[approvalUser](true).Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button, timeline})))
	f = newApprovalFixture(t, client)
	requester, reviewer, other := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID}), client.ActingAs(&approvalUser{ID: 9})
	entry := func(as *laraveltest.Client) *webtest.Response {
		return as.PostJSON("/staff/support", call("timeline", "getTimeline", map[string]any{}, nil)).AssertOK()
	}
	const data = "result.sources.0.entries.0.data."
	timelineCall := func(as *laraveltest.Client, method string, arguments map[string]any) *webtest.Response {
		return as.PostJSON("/staff/support", call("timeline", "approvals:"+method, arguments, nil))
	}

	const submit = "page.schema.0.surfaces.modal.props.submitActionLabel"
	requester.Get("/staff/support").AssertOK().AssertProp(submit, "Request approval")
	reviewer.Get("/staff/support").AssertOK().AssertProp(submit, "Submit")
	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("refund", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{},
		"request": call("form", "submit", map[string]any{}, map[string]any{"amount": "50", "reason": "Late delivery"}),
	}, nil)), "result.outcome")
	id := f.pendingRound(t)
	// Each viewer sees the shared case's entry data at each step, or no entry.
	step := func(name string, viewers map[string]*laraveltest.Client) {
		t.Helper()
		for viewer, as := range viewers {
			want, listed := f.Timeline[name][viewer]
			if !listed {
				t.Fatalf("the case has no %s entry for %s", name, viewer)
			}
			response := entry(as)
			if want == nil {
				response.AssertJSONMissingPath("result.sources.0.entries.0")
			}
			for key, value := range want {
				response.AssertJSONPath(data+key, value)
			}
		}
	}
	step("requested", map[string]*laraveltest.Client{"requester": requester, "reviewer": reviewer, "stranger": other})
	timelineCall(other, "decide", map[string]any{"id": id, "decision": "approve"}).AssertForbidden()

	entry(reviewer).AssertJSONMissingPath(data + "input.2")
	timelineCall(reviewer, "decide", map[string]any{"id": id, "decision": "approve", "explanation": " " + f.Explanation + " "}).AssertOK()
	step("approved", map[string]*laraveltest.Client{"reviewer": reviewer})
	timelineCall(reviewer, "run", map[string]any{"id": id}).AssertForbidden()
	if total := f.refunded(t); total != 0 {
		t.Fatalf("got %d refunded, want 0", total)
	}

	for _, blockedBy = range []string{"authorization", "hidden", "disabled"} {
		entry(requester).AssertJSONPath(data+"canRun", false).AssertJSONMissingPath(data + "confirmation")
		timelineCall(requester, "run", map[string]any{"id": id}).AssertForbidden()
		if f.round(t, id).Outcome != nil || f.refunded(t) != 0 {
			t.Fatalf("the %s guard did not leave the approved request unused", blockedBy)
		}
	}
	blockedBy = ""
	step("approved", map[string]*laraveltest.Client{"requester": requester})
	entry(requester).AssertJSONPath(data+"confirmation", map[string]any{
		"heading": "Refund", "description": "Are you sure you would like to do this?",
		"submitActionLabel": "Refund", "cancelActionLabel": "Cancel",
	})
	entry(reviewer).AssertJSONMissingPath(data + "confirmation")
	timelineCall(requester, "run", map[string]any{"id": id}).AssertOK().AssertJSONPath("notifications.0.title", "Refunded").AssertJSONPath("result", "/orders")
	timelineCall(requester, "run", map[string]any{"id": id}).AssertStatus(409)
	if total := f.refunded(t); total != 50 {
		t.Fatalf("got %d refunded, want 50", total)
	}
	step("ran", map[string]*laraveltest.Client{"requester": requester})

	// Newer requests by another user are hidden from the requester, so they neither fill the page nor give it a cursor.
	original, err := db.Table("filament_approval_rounds").WhereEq("id", id).First[struct {
		Scope, Target, Requester, Snapshot string
		RequestedAt                        time.Time
	}](f.requester)
	if err != nil {
		t.Fatal(err)
	}
	snapshot := decodeApprovalJSON[map[string]any](t, original.Snapshot)
	snapshot["input"] = map[string]any{"amount": 50, "reason": true}
	hidden, err := json.Marshal(snapshot)
	if err != nil {
		t.Fatal(err)
	}
	participant := decodeApprovalJSON[[]string](t, original.Requester)
	participant[1] = "9"
	otherRequester, err := json.Marshal(participant)
	if err != nil {
		t.Fatal(err)
	}
	// Reverse the IDs so ordering and pagination must distinguish requests a microsecond apart.
	start := original.RequestedAt.Truncate(time.Second).Add(time.Second)
	for index := range 25 {
		if err := db.Table("filament_approval_rounds").Insert(f.requester, db.Values{
			"id": fmt.Sprintf("00000000-0000-4000-8000-%012d", 25-index), "scope": original.Scope, "target": original.Target, "snapshot": string(hidden),
			"requester":    string(otherRequester),
			"requested_at": start.Add(time.Duration(index+1) * time.Microsecond),
		}); err != nil {
			t.Fatal(err)
		}
	}
	entry(requester).AssertJSONPath("result.sources.0.entries.0.id", id).
		AssertJSONMissingPath("result.sources.0.entries.1").AssertJSONPath("result.sources.0.nextCursor", nil)
	// The reviewer may decide them all. Numbers and booleans keep their JSON types.
	var cursor string
	entry(reviewer).AssertJSONPath(data+"input.0.value", 50).AssertJSONPath(data+"input.1.value", true).
		AssertJSONPath("result.sources.0.entries.0.id", "00000000-0000-4000-8000-000000000001").
		AssertJSONPathWhere("result.sources.0.entries", func(entries []any) bool { return len(entries) == 20 }).
		AssertJSONPathWhere("result.sources.0.nextCursor", func(next string) bool { cursor = next; return next != "" })
	reviewer.PostJSON("/staff/support", call("timeline", "getTimeline", map[string]any{"cursors": map[string]any{"approvals": cursor}}, nil)).
		AssertOK().AssertJSONPath("result.sources.0.entries.0.id", "00000000-0000-4000-8000-000000000021").
		AssertJSONPath("result.sources.0.entries.5.id", id).
		AssertJSONMissingPath("result.sources.0.entries.6").AssertJSONPath("result.sources.0.nextCursor", nil)

	// Submitting the modal again replaces the requester's open request for the record, but not a used one.
	for _, amount := range []string{"60", "70"} {
		assertApprovalRequested(t, requester.PostJSON("/staff/support", call("refund", "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{},
			"request": call("form", "submit", map[string]any{}, map[string]any{"amount": amount, "reason": "Late delivery"}),
		}, nil)), "result.outcome")
	}
	type resubmission struct {
		ID, Snapshot string
		PreviousID   *string
		SupersededAt *time.Time
	}
	rounds, err := db.Table("filament_approval_rounds").Get[resubmission](f.requester)
	if err != nil {
		t.Fatal(err)
	}
	byAmount := map[string]resubmission{}
	for _, round := range rounds {
		snapshot := decodeApprovalJSON[struct{ Input map[string]any }](t, round.Snapshot)
		if amount, ok := snapshot.Input["amount"].(string); ok {
			byAmount[amount] = round
		}
	}
	sixty, seventy := byAmount["60"], byAmount["70"]
	if sixty.ID == "" || seventy.ID == "" || sixty.SupersededAt == nil || seventy.SupersededAt != nil ||
		seventy.PreviousID == nil || *seventy.PreviousID != sixty.ID || sixty.PreviousID != nil || f.round(t, id).SupersededAt != nil {
		t.Fatalf("got the rounds %+v, want the $60 request replaced and the used round kept", byAmount)
	}
}

func TestApprovalsRefuseADecisionOnYourOwnRequestFromTheTimeline(t *testing.T) {
	var f *approvalFixture
	refund := actions.NewAction("refund").
		Schema([]filament.Component{forms.NewTextInput("amount").Required(true)}).
		RequiresApproval(filament.NewApproval().
			AuthorizeRequestUsing(func(context.Context, *approvalOrder, filament.ApprovalTarget) error { return nil }).
			AuthorizeDecisionUsing(func(context.Context, *approvalOrder, filament.ApprovalTarget) error { return nil })).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		})
	orders := filament.NewResource[approvalOrder]().Actions(refund)
	order := func() *filament.Subject {
		return filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
			record, err := model.Find[approvalOrder](ctx, 42)
			return &record, err
		})
	}
	button, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(order())
	timeline := schemas.NewTimeline().Subject(order()).Sources([]filament.TimelineSource{filament.ApprovalsForRecord(orders)})
	client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button, timeline})))
	f = newApprovalFixture(t, client)
	requester := client.ActingAs(&approvalUser{ID: requesterID})
	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("refund", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{},
		"request": call("form", "submit", map[string]any{}, map[string]any{"amount": "50"}),
	}, nil)), "result.outcome")
	id := f.pendingRound(t)
	// The requester could decide someone else's request, but not their own.
	requester.PostJSON("/staff/support", call("timeline", "getTimeline", map[string]any{}, nil)).AssertOK().
		AssertJSONPath("result.sources.0.entries.0.id", id).
		AssertJSONPath("result.sources.0.entries.0.data.canDecide", false)
	requester.PostJSON("/staff/support", call("timeline", "approvals:decide", map[string]any{"id": id, "decision": "approve"}, nil)).
		AssertForbidden()
	if decision := f.round(t, id).Decision; decision != nil {
		t.Fatalf("got %q, want the request still pending", *decision)
	}
}

func TestApprovalsHideRequestsForAPageSubjectOutsideTheResourceQuery(t *testing.T) {
	var f *approvalFixture
	review := fixtureReview(func() *approvalFixture { return f })
	refund := actions.NewAction("refund").
		Schema([]filament.Component{forms.NewTextInput("amount").Required(true)}).
		RequiresApproval(review).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		})
	orders := filament.NewResource[approvalOrder]().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[approvalOrder]) *model.Builder[approvalOrder] {
			return query.Where("refunded", "<", 100)
		}).
		Actions(refund)
	// The page loads its subject without the resource's query.
	order := func() *filament.Subject {
		return filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
			record, err := model.Find[approvalOrder](ctx, 42)
			return &record, err
		})
	}
	button, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	button.Subject(order())
	timeline := schemas.NewTimeline().Subject(order()).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(orders)})
	client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button, timeline})))
	f = newApprovalFixture(t, client)
	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("refund", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{},
		"request": call("form", "submit", map[string]any{}, map[string]any{"amount": "50"}),
	}, nil)), "result.outcome")
	getTimeline := call("timeline", "getTimeline", map[string]any{}, nil)
	reviewer.PostJSON("/staff/support", getTimeline).AssertOK().AssertJSONCount("result.sources.0.entries", 1)
	if _, err := db.Table("approval_orders").WhereEq("id", f.Target).Update(f.requester, db.Values{"refunded": 500}); err != nil {
		t.Fatal(err)
	}
	reviewer.PostJSON("/staff/support", getTimeline).AssertOK().AssertJSONCount("result.sources", 0)
}

func TestApprovalsShowTheActionFailureInsteadOfTheDatabaseErrorWhenAnApprovedRunFails(t *testing.T) {
	var f *approvalFixture
	remove := actions.NewDeleteAction().RequiresApproval(fixtureReview(func() *approvalFixture { return f })).
		Using(func(ctx *filament.Context, _ *approvalOrder) error {
			_, err := db.Exec(ctx, "delete from missing_orders")

			return err
		})
	orders := filament.NewResource[approvalOrder]().Actions(remove)
	button, err := actions.Lookup(orders, "delete")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
		record, err := model.Find[approvalOrder](ctx, f.Target)
		return &record, err
	})
	timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(orders)})
	decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, arguments struct {
		ID string `json:"id"`
	},
	) (any, error) {
		return nil, remove.FindApproval(orders, arguments.ID).Approve(ctx)
	}))
	client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{button.Subject(subject), decide, timeline})))
	config.From(client.Context()).App.Debug = false
	f = newApprovalFixture(t, client)
	requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
	assertApprovalRequested(t, requester.PostJSON("/staff/support", call("delete", "action", map[string]any{}, nil)), "outcome")
	id := f.pendingRound(t)
	reviewer.PostJSON("/staff/support", call("decide", "action", map[string]any{"id": id}, nil)).AssertOK()

	response := requester.PostJSON("/staff/support", call("timeline", "approvals:run", map[string]any{"id": id}, nil)).
		AssertOK().AssertJSONPath("notifications.0.title", "The record could not be deleted.").
		AssertReportedWhere(func(*db.QueryError) bool { return true })
	if len(response.Reported) != 1 {
		t.Errorf("reported %v, want one database error", response.Reported)
	}
}

func TestApprovalsBindBuiltInActionsToAReadWithoutInput(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	remove := actions.NewDeleteAction().RequiresReadIdentifier(true).RequiresApproval(f.review)
	orders := filament.NewResource[approvalOrder]().ReadIdentifierUsing(func(_ context.Context, order *approvalOrder) (int64, error) { return order.Refunded, nil }).Actions(remove)
	order, err := orders.Find(f.requester, f.Target)
	if err != nil || order == nil {
		t.Fatal(err)
	}
	if _, err := remove.RequestApprovalWithReadIdentifier(f.requester, orders, f.Target, "stale"); !errors.Is(err, filament.ErrStaleRecord) {
		t.Fatalf("got %v, want a stale read rejection", err)
	}
	previous, err := remove.RequestApprovalWithReadIdentifier(f.requester, orders, f.Target, order.ReadIdentifier)
	if err != nil {
		t.Fatal(err)
	}
	_, err = remove.ReviseApprovalWithReadIdentifier(f.requester, orders, f.Target, order.ReadIdentifier, nil)
	assertStatus(t, err, 409)
	approval, err := remove.ReviseApprovalWithReadIdentifier(f.requester, orders, f.Target, order.ReadIdentifier, previous)
	if err != nil || f.round(t, previous.ID).SupersededAt == nil {
		t.Fatalf("got %v, want a revision bound to the read", err)
	}
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	if deleted, err := remove.RunWithApproval(f.requester, orders, f.Target, approval); err != nil || !deleted {
		t.Fatalf("got %v, %v, want the approved delete", deleted, err)
	}
}

func TestApprovalsSettleWithTheMappedAPIOutcomeAndReuseTheApprovedRead(t *testing.T) {
	for _, retryable := range []bool{false, true} {
		t.Run(fmt.Sprintf("retryable=%t", retryable), func(t *testing.T) {
			var fixture *approvalFixture
			var outcome, identifier string
			projections := 0
			sync := actions.NewAction("sync").RequiresReadIdentifier(true).Retryable(retryable).
				RequiresApproval(fixtureReview(func() *approvalFixture { return fixture })).
				API(func(api *filament.ActionAPI) {
					api.ResultUsing(func(ctx *filament.Context, _ filament.ActionReceipt) (any, error) {
						projections++
						switch outcome {
						case "failure":
							ctx.Failure("Failed")
						case "partialSuccess":
							ctx.PartialSuccess("Check")
						case "unknown":
							ctx.Unknown("Check")
						case "error":
							return nil, &web.InputError{}
						}

						return nil, nil
					})
				}).RecordHandler(func(ctx context.Context, _ *approvalOrder) (filament.ActionReceipt, error) {
				if outcome == "accepted" {
					return filament.AcceptAction(ctx)
				}

				return filament.ActionReceipt{}, nil
			}).AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[struct{}]) error { return nil })
			orders := filament.NewResource[approvalOrder]().Slug("orders").API(true).Attributes([]filament.ResourceAttribute{filament.NewAttribute("refunded")}).
				ReadIdentifierUsing(func(_ context.Context, order *approvalOrder) (int64, error) { return order.Refunded, nil }).Actions(sync)
			request := actions.NewAction("request").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				order, err := orders.Find(ctx, fixture.Target)
				if err != nil {
					return nil, err
				}
				identifier = order.ReadIdentifier
				_, err = sync.RequestApprovalWithReadIdentifier(ctx, orders, fixture.Target, identifier)

				return nil, err
			}))
			decide := actions.NewAction("decide").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				return nil, sync.FindApproval(orders, fixture.pendingRound(t)).Approve(ctx)
			}))
			client := newClient(t, filament.NewPanel("staff").Resources(orders).Pages(filament.NewPage("support").Content([]filament.Component{request, decide})))
			fixture = newApprovalFixture(t, client)
			requester, reviewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID})
			for _, outcome = range []string{"failure", "partialSuccess", "unknown", "error", "accepted"} {
				projections = 0
				requester.PostJSON("/staff/support", call("request", "action", map[string]any{}, nil)).AssertOK()
				id := fixture.pendingRound(t)
				reviewer.PostJSON("/staff/support", call("decide", "action", map[string]any{}, nil)).AssertOK()
				meta := map[string]any{"input": map[string]any{}, "approvalId": id}
				if retryable {
					meta["requestId"] = id
				}
				post := func() *webtest.Response {
					return requester.Do(actionPost(t, "/api/staff/orders/42/actions/sync", meta))
				}
				response := post()
				want, status, calls := outcome, 200, 1
				switch outcome {
				case "accepted":
					status, calls = 202, 0
				case "error":
					want, status = "unknown", 500
				}
				response.AssertStatus(status).AssertJSONPath("meta.outcome", want)
				if stored := fixture.round(t, id).Outcome; stored == nil || *stored != want {
					t.Fatalf("expected approval outcome %s", want)
				}
				if retryable {
					meta["readIdentifier"] = identifier
					post().AssertJSONPath("meta.outcome", want)
				}
				if outcome == "accepted" {
					requestID := response.JSON[struct {
						Meta struct {
							RequestID string `json:"requestId"`
						} `json:"meta"`
					}]().Meta.RequestID
					url := "/api/staff/orders/actions/sync/results/" + requestID
					requester.Get(url).AssertOK().AssertJSONPath("meta.outcome", "accepted")
					fixture.support[requesterID] = false
					requester.Get(url).AssertForbidden()
				}
				if projections != calls {
					t.Fatalf("got %d projections for %s, want %d", projections, outcome, calls)
				}
			}
		})
	}
}

func TestApprovalsRecordAcceptedBackgroundWorkAsTheOutcomeWithoutSettlingIt(t *testing.T) {
	f := newApprovalFixture(t, newClient(t))
	sync := actions.NewAction("sync").RequiresApproval(f.review).
		RecordHandler(func(ctx context.Context, _ *approvalOrder) (filament.ActionReceipt, error) {
			return filament.AcceptAction(ctx)
		}).
		AuthorizeResultUsing(func(context.Context, *approvalOrder, filament.ActionRequest[struct{}]) error { return nil })
	orders := filament.NewResource[approvalOrder]().Actions(sync)
	approval, err := sync.RequestApproval(f.requester, orders, f.Target)
	if err != nil {
		t.Fatal(err)
	}
	if err := approval.Approve(f.reviewer); err != nil {
		t.Fatal(err)
	}
	if receipt, err := sync.RunWithApproval(f.requester, orders, f.Target, approval); err != nil || receipt.Outcome != "accepted" {
		t.Fatalf("got %+v, %v, want accepted work", receipt, err)
	}
	if outcome := f.round(t, approval.ID).Outcome; outcome == nil || *outcome != "accepted" {
		t.Fatalf("got %v, want the accepted outcome", outcome)
	}
	_, err = sync.RunWithApproval(f.requester, orders, f.Target, approval)
	assertStatus(t, err, 409)
}

type approvalShop struct {
	ID     int64
	Orders []approvalShopOrder `model:"has_many,foreign_key=shop_id"`
}

func (approvalShop) TableName() string { return "approval_shops" }

type approvalShopOrder struct {
	ID, ShopID int64
	Shop       *approvalShop `model:"belongs_to,foreign_key=shop_id"`
}

func (approvalShopOrder) TableName() string { return "approval_shop_orders" }

func TestApprovalsListANestedResourcesRequestsOnlyUnderTheirParentRecord(t *testing.T) {
	review := filament.NewApproval().
		AuthorizeRequestUsing(func(ctx context.Context, _ *approvalShopOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(auth.User[approvalUser](ctx).ID == requesterID)
		}).
		AuthorizeDecisionUsing(func(ctx context.Context, _ *approvalShopOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(auth.User[approvalUser](ctx).ID == reviewerID)
		})
	shops := filament.NewResource[approvalShop]().Slug("shops")
	orders := filament.NewResource[approvalShopOrder]().Slug("orders").RecordTitleAttribute("id").
		ParentResource(shops.AsParent().Relationship("Orders").InverseRelationship("Shop")).
		Actions(actions.NewAction("refund").Label("Refund").RequiresApproval(review).
			Schema([]filament.Component{forms.NewTextInput("amount")}).
			Handler(func(_ context.Context, order *approvalShopOrder, _ map[string]any) (*approvalShopOrder, error) {
				return order, nil
			}))
	refund, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	refund.Subject(filament.NewSubject[approvalShopOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalShopOrder, error) {
		record, err := model.Find[approvalShopOrder](ctx, 42)
		return &record, err
	}))
	orders.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(refund)})
	shops.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").Content([]filament.Component{schemas.NewInbox().Sources(actions.ApprovalsInbox(orders))})})
	client := newClient(t, filament.NewPanel("staff").CanAccessPanel[approvalUser](true).Resources(shops, orders).Pages(
		filament.NewPage("inbox").Content([]filament.Component{schemas.NewInbox().Sources(actions.ApprovalsInbox(orders))}),
	))
	ctx := client.Context()
	if err := db.Table("approval_shops").Insert(ctx, db.Values{"id": 1}, db.Values{"id": 2}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("approval_shop_orders").Insert(ctx, db.Values{"id": 42, "shop_id": 1}); err != nil {
		t.Fatal(err)
	}
	assertApprovalRequested(t, client.ActingAs(&approvalUser{ID: requesterID}).PostJSON("/staff/shops/1/orders/42", call("headerActions.refund", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{},
		"request": call("form", "submit", map[string]any{}, map[string]any{"amount": "50"}),
	}, nil)), "result.outcome")
	reviewer := client.ActingAs(&approvalUser{ID: reviewerID})

	listed := reviewer.Get("/staff/shops/1").AssertOK().Prop[[]map[string]any]("page.schema.0.schema")
	if len(listed) != 1 || listed[0]["props"].(map[string]any)["title"] != "Review Refund on 42" {
		t.Fatalf("got %v, want the refund listed under its shop", listed)
	}
	buttons := listed[0]["schema"].([]any)
	if url := buttons[len(buttons)-1].(map[string]any)["props"].(map[string]any)["url"]; url != "/staff/shops/1/orders/42" {
		t.Errorf("got the URL %v, want the order under its shop", url)
	}
	reviewer.Get("/staff/shops/2").AssertOK().AssertPropMissing("page.schema.0.schema")
	reviewer.Get("/staff/inbox").AssertOK().AssertPropMissing("page.schema.0.schema")
}

type approvalInboxCase struct {
	Titles                                                   []string
	Assignee                                                 map[string]any
	ReviewerActions, ViewerActions, AppliedByReviewerActions []string
	Explanation                                              struct{ Submitted, Stored string }
	Selection                                                struct {
		Title, Label string
		Records      []string
	}
}

func approvalInboxExample(t *testing.T) approvalInboxCase {
	t.Helper()
	raw, err := os.ReadFile("../../conformance/approval-rounds.json")
	if err != nil {
		t.Fatal(err)
	}

	return decodeApprovalJSON[struct{ Inbox approvalInboxCase }](t, string(raw)).Inbox
}

// inboxActions returns the keys of an inbox item's actions, relative to the item.
func inboxActions(item map[string]any) []string {
	actions := []string{}
	children, _ := item["schema"].([]any)
	for _, child := range children {
		key, _ := child.(map[string]any)["key"].(string)
		actions = append(actions, strings.TrimPrefix(key, item["key"].(string)+"."))
	}

	return actions
}

func TestApprovalsListPendingRequestsInTheInboxAndDecideThemWithTheSameChecks(t *testing.T) {
	var f *approvalFixture
	review := fixtureReview(func() *approvalFixture { return f }).ReviewableInputs([]string{"amount", "format"}).
		AuthorizeViewUsing(func(ctx context.Context, _ *approvalOrder, _ filament.ApprovalTarget) error {
			return auth.Allow(auth.User[approvalUser](ctx).ID == 9)
		})
	refund := actions.NewAction("refund").Label("Refund").
		Schema([]filament.Component{forms.NewTextInput("amount").Label("Refund amount").Required(true)}).
		RequiresApproval(review).
		Handler(func(ctx context.Context, order *approvalOrder, input map[string]any) (*approvalOrder, error) {
			return f.refund(ctx, order, input)
		})
	export := actions.NewAction("export").Label("Export orders").
		Schema([]filament.Component{forms.NewTextInput("format")}).
		RequiresApproval(review).
		InputHandler(func(context.Context, map[string]any) (bool, error) { return true, nil })
	orders := filament.NewResource[approvalOrder]().Slug("orders").ModelLabel("Order").RecordTitleAttribute("id").Actions(refund, export).
		Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}")})
	order := filament.NewSubject[approvalOrder]().ResolveUsing(func(ctx *filament.Context) (*approvalOrder, error) {
		record, err := model.Find[approvalOrder](ctx, 42)
		return &record, err
	})
	refundButton, err := actions.Lookup(orders, "refund")
	if err != nil {
		t.Fatal(err)
	}
	exportButton, err := actions.Lookup(orders, "export")
	if err != nil {
		t.Fatal(err)
	}
	refundButton.Subject(order)
	// Requests on selected records come from a table in the panel, so request one in a panel request.
	var requested *actions.ApprovalRequest
	requestSelection := actions.NewAction("requestSelection").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
		selection, err := orders.SelectRecords(ctx, []int64{42, f.OtherTarget})
		if err != nil {
			return nil, err
		}
		requested, err = refund.RequestBulkApproval(ctx, orders, selection, map[string]any{"amount": "5"})

		return nil, err
	}))
	client := newClient(t, filament.NewPanel("staff").CanAccessPanel[approvalUser](true).Resources(orders).Pages(
		filament.NewPage("support").Content([]filament.Component{refundButton, exportButton, requestSelection}),
		filament.NewPage("inbox").Content([]filament.Component{schemas.NewInbox().Sources(actions.ApprovalsInbox(orders))}),
	))
	f = newApprovalFixture(t, client)
	inbox := approvalInboxExample(t)
	requester, reviewer, viewer := client.ActingAs(&approvalUser{ID: requesterID}), client.ActingAs(&approvalUser{ID: reviewerID}), client.ActingAs(&approvalUser{ID: 9})
	for component, state := range map[string]map[string]any{"refund": {"amount": "50"}, "export": {"format": "csv"}} {
		assertApprovalRequested(t, requester.PostJSON("/staff/support", call(component, "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{},
			"request": call("form", "submit", map[string]any{}, state),
		}, nil)), "result.outcome")
	}
	// The refund was requested first.
	refundID, err := db.Table("filament_approval_rounds").Where("snapshot", "like", `%"50"%`).Pluck[string](f.requester, "id")
	if err != nil || len(refundID) != 1 {
		t.Fatalf("got the refund rounds %v (%v), want one", refundID, err)
	}
	id := refundID[0]
	if _, err := db.Table("filament_approval_rounds").WhereEq("id", id).Update(f.requester, db.Values{"requested_at": time.Now().Add(-time.Hour)}); err != nil {
		t.Fatal(err)
	}
	items := func(as *laraveltest.Client) []map[string]any {
		return as.Get("/staff/inbox").AssertOK().Prop[[]map[string]any]("page.schema.0.schema")
	}
	decide := func(as *laraveltest.Client, decision string, explanation any) *webtest.Response {
		return as.PostJSON("/staff/inbox", call("inbox.approval-"+id+"."+decision, "applySurface", map[string]any{
			"surface": "modal", "key": "modal", "mount": map[string]any{},
			"request": call("form", "submit", map[string]any{}, map[string]any{"explanation": explanation}),
		}, nil))
	}

	// Requesters wait for someone else, so their own requests aren't work for them.
	requester.Get("/staff/inbox").AssertOK().AssertPropMissing("page.schema.0.schema")

	listed := items(reviewer)
	var titles []string
	for _, item := range listed {
		titles = append(titles, item["props"].(map[string]any)["title"].(string))
	}
	if diff := gocmp.Diff(inbox.Titles, titles); diff != "" {
		t.Fatalf("titles (-want +got):\n%s", diff)
	}
	refundItem := listed[1]
	if refundItem["key"] != "inbox.approval-"+id {
		t.Fatalf("got the key %v, want the refund's round", refundItem["key"])
	}
	if diff := gocmp.Diff(inbox.Assignee, refundItem["props"].(map[string]any)["assignee"]); diff != "" {
		t.Fatalf("assignee (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff(inbox.ReviewerActions, inboxActions(refundItem)); diff != "" {
		t.Fatalf("reviewer actions (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff(inbox.ReviewerActions[:3], inboxActions(listed[0])); diff != "" {
		t.Fatalf("actions without a record (-want +got):\n%s", diff)
	}
	buttons := refundItem["schema"].([]any)
	if url := buttons[3].(map[string]any)["props"].(map[string]any)["url"]; url != "/staff/orders/42" {
		t.Fatalf("got the URL %v, want the order's view page", url)
	}
	if redirect := buttons[2].(map[string]any)["props"].(map[string]any)["successRedirectUrl"]; !strings.HasSuffix(fmt.Sprint(redirect), "/staff/inbox") {
		t.Fatalf("got the redirect %v, want the inbox", redirect)
	}
	if description := buttons[0].(map[string]any)["surfaces"].(map[string]any)["modal"].(map[string]any)["props"].(map[string]any)["description"]; description != "Refund · Requested by "+f.Names.Requester {
		t.Fatalf("got the description %v, want the requester", description)
	}
	reviewer.PostJSON("/staff/inbox", call("inbox.approval-"+id+".approve", "prepareSurface", map[string]any{"surface": "modal", "mount": map[string]any{}}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.label", "Order").
		AssertJSONPath("result.schema.0.schema.1.props.label", "Refund amount").
		AssertJSONPath("result.schema.0.schema.1.props.state", "50").
		AssertJSONPath("result.schema.0.schema.2.props.label", "Explanation (optional)")

	listed = items(viewer)
	if len(listed) != 2 || listed[1]["props"].(map[string]any)["assignee"].(map[string]any)["mine"] != false {
		t.Fatalf("got %v, want both requests outside Mine", listed)
	}
	if diff := gocmp.Diff(inbox.ViewerActions, inboxActions(listed[1])); diff != "" {
		t.Fatalf("viewer actions (-want +got):\n%s", diff)
	}
	decide(viewer, "approve", nil).AssertNotFound()

	// Losing permission between loading the inbox and deciding refuses the decision.
	f.manager[reviewerID] = false
	decide(reviewer, "approve", nil).AssertNotFound()
	f.manager[reviewerID] = true
	decide(reviewer, "requestChanges", strings.Repeat("a", 2001)).AssertOK().AssertJSONPathWhere("result.errors.explanation", func(message string) bool { return message != "" })
	decide(reviewer, "requestChanges", inbox.Explanation.Submitted).AssertOK()
	round := f.round(t, id)
	if round.Decision == nil || *round.Decision != "changesRequested" || round.Explanation == nil || *round.Explanation != inbox.Explanation.Stored {
		t.Fatalf("got %+v, want the requested changes with the trimmed explanation", round)
	}
	if listed := items(reviewer); len(listed) != 1 || listed[0]["props"].(map[string]any)["title"] != inbox.Titles[0] {
		t.Fatalf("got %v, want only the export left", listed)
	}
	decide(reviewer, "approve", nil).AssertNotFound()

	// A request on selected records lists them, so the reviewer knows what they're deciding.
	requester.PostJSON("/staff/support", call("requestSelection", "action", map[string]any{}, nil)).AssertOK()
	var selected map[string]any
	for _, item := range items(reviewer) {
		if item["key"] == "inbox.approval-"+requested.ID {
			selected = item
		}
	}
	if selected == nil || selected["props"].(map[string]any)["title"] != inbox.Selection.Title {
		t.Fatalf("got %v, want the selection's item", selected)
	}
	modal := reviewer.PostJSON("/staff/inbox", call("inbox.approval-"+requested.ID+".reject", "prepareSurface", map[string]any{"surface": "modal", "mount": map[string]any{}}, nil)).AssertOK().
		AssertJSONPath("result.schema.0.schema.0.props.label", inbox.Selection.Label).
		JSON[struct {
		Result struct {
			Schema []struct {
				Schema []struct {
					Props struct {
						Items []struct {
							Text string `json:"text"`
						} `json:"items"`
					} `json:"props"`
				} `json:"schema"`
			} `json:"schema"`
		} `json:"result"`
	}]()
	var texts []string
	for _, entry := range modal.Result.Schema[0].Schema[0].Props.Items {
		texts = append(texts, entry.Text)
	}
	if diff := gocmp.Diff(inbox.Selection.Records, texts); diff != "" {
		t.Fatalf("selected records (-want +got):\n%s", diff)
	}
}
