package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"os"
	"strconv"
	"strings"
	"sync/atomic"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type stockedProduct struct {
	ID    int64
	Price int64
	Stock int64
	Cost  string
}

type stockedProductAttribute string

const (
	stockedProductPrice stockedProductAttribute = "price"
	stockedProductStock stockedProductAttribute = "stock"
)

// hideStockedProductStock hides the stock attribute from everyone while it is set.
var hideStockedProductStock atomic.Bool

// reviewMigration creates the review tests' tables before each test's transaction starts, since MySQL commits
// a transaction that creates a table.
var reviewMigration = db.Migration{Name: "2026_12_23_000000_create_review_test_tables", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "stocked_products", func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("price")
		table.BigInteger("stock")
		table.String("cost").Default("89.00")
	})
}}

func (a stockedProductAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).AuthorizeView(func(*filament.Context) error {
		return auth.Allow(a != stockedProductStock || !hideStockedProductStock.Load())
	})
}

type correctionInput struct {
	Price string `json:"price"`
	Stock string `json:"stock"`
}

func correctStockedProduct(ctx context.Context, product *stockedProduct, input correctionInput) (*stockedProduct, error) {
	price, err := strconv.ParseInt(input.Price, 10, 64)
	if err != nil {
		return nil, err
	}
	stock, err := strconv.ParseInt(input.Stock, 10, 64)
	if err != nil {
		return nil, err
	}
	product.Price, product.Stock = price, stock

	if err := model.Save(ctx, product); err != nil {
		return nil, err
	}
	if price < 0 {
		return nil, filament.ErrActionFailed
	}

	return product, nil
}

type reviewCase struct {
	Record, Applied map[string]int64
	Suggestion      map[string]any
	LaterEdit       map[string]int64 `json:"laterEdit"`
	Unchanged       string
	Notifications   map[string]string
}

type reviewClient struct {
	t                *testing.T
	path             string
	client           *laraveltest.Client
	support, manager *laraveltest.Client
	example          reviewCase
}

const reviewPage = "/staff/product"

func newReviewClient(t *testing.T) reviewClient {
	t.Helper()

	return newReviewClientIn(t, "", nil)
}

// newReviewClientIn opens the product page in the tenant with this slug, on a
// panel with tenancy, or on a panel without tenancy for "".
func newReviewClientIn(t *testing.T, tenant string, after func(*filament.Context) error) reviewClient {
	t.Helper()
	fixture, err := os.ReadFile("../../conformance/reviewer-applied.json")
	if err != nil {
		t.Fatal(err)
	}
	var example reviewCase
	if err := json.Unmarshal(fixture, &example); err != nil {
		t.Fatal(err)
	}

	correct := actions.NewAction("correct").
		After(after).
		Schema([]filament.Component{
			forms.NewTextInput("price").Required(true),
			forms.NewTextInput("stock").Required(true),
		}).
		RequiresApproval(actions.NewApproval().SharedAcrossPanels([]string{"teams", "reviews"}).AppliedByReviewer(true).
			AuthorizeDirectRunUsing(func(ctx context.Context, _ *stockedProduct, _ actions.ApprovalTarget) error {
				return auth.Allow(auth.User[panelUser](ctx).Membership == "editor")
			}).
			AuthorizeRequestUsing(func(ctx context.Context, _ *stockedProduct, _ actions.ApprovalTarget) error {
				membership := auth.User[panelUser](ctx).Membership
				if membership == "editor" {
					return errors.New("the request policy must not run for direct edits")
				}

				return auth.Allow(membership == "support")
			}).
			AuthorizeViewUsing(func(context.Context, *stockedProduct, actions.ApprovalTarget) error { return nil }).
			AuthorizeDecisionUsing(func(ctx context.Context, _ *stockedProduct, _ actions.ApprovalTarget) error {
				return auth.Allow(auth.User[panelUser](ctx).Membership == "manager")
			})).
		Handler(correctStockedProduct)
	products := filament.NewResource[stockedProduct]().Attributes([]filament.ResourceAttribute{stockedProductPrice.Attribute(), stockedProductStock.Attribute()}).Actions(correct)
	suggest, err := actions.Lookup(products, "correct")
	if err != nil {
		t.Fatal(err)
	}
	subject := filament.NewSubject[stockedProduct]().ResolveUsing(func(ctx *filament.Context) (*stockedProduct, error) {
		query, err := ctx.NewQuery[stockedProduct]()
		if err != nil {
			return nil, err
		}
		product, err := query.Find(ctx, 1)

		return &product, err
	})
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[panelUser](true).Resources(products).Pages(filament.NewPage("product").Content([]filament.Component{
			schemas.NewSection("Product").Key("product").Subject(subject).Schema([]filament.Component{
				suggest,
				schemas.NewTimeline().Sources([]filament.TimelineSource{actions.ApprovalsForRecord(products)}),
			}),
		}), filament.NewPage("inbox").Content([]filament.Component{schemas.NewInbox().Sources(actions.ApprovalsInbox(products))}))
	}
	tracking := history.New().Observe(history.NewTracking[stockedProduct]().Fields("price", "stock"))
	path := reviewPage
	var client *laraveltest.Client
	if tenant != "" {
		// Every tenant shares the product.
		products.ScopeToTenant(false)
		path = "/teams/" + tenant + "/product"
		client = newClient(t, tracking, panel("staff"), panel("teams").Tenant[organization]().TenantSlugAttribute("slug"), panel("reviews").Tenant[organization]().TenantSlugAttribute("slug"))
		seedTenants(t, client)
	} else {
		client = newClient(t, tracking, panel("staff"))
	}
	ctx := client.Context()
	if err := db.Table("stocked_products").Insert(ctx, db.Values{"id": 1, "price": example.Record["price"], "stock": example.Record["stock"]}); err != nil {
		t.Fatal(err)
	}
	for id, user := range map[int64][2]string{1: {"Maya", "support"}, 2: {"Alex", "manager"}} {
		if err := db.Table("panel_users").Insert(ctx, db.Values{"id": id, "name": user[0], "email": user[0] + "@example.com", "membership": user[1], "password": "unused"}); err != nil {
			t.Fatal(err)
		}
	}

	return reviewClient{
		t: t, path: path, client: client, example: example,
		support: client.ActingAs(&panelUser{ID: 1, Name: "Maya", Membership: "support"}),
		manager: client.ActingAs(&panelUser{ID: 2, Name: "Alex", Membership: "manager"}),
	}
}

// post calls a method on the page's methods URL, which a tenant panel signs.
func (p reviewClient) post(user *laraveltest.Client, body map[string]any) *webtest.Response {
	return user.PostJSON(user.Get(p.path).AssertOK().Prop[string]("page.methodsUrl"), body)
}

// submitEdit opens the suggestion form, runs whileOpen and then submits state with the opened edit baseline.
func (p reviewClient) submitEdit(user *laraveltest.Client, state map[string]any, whileOpen ...func()) *webtest.Response {
	opened := p.post(user, call("product.correct", "prepareSurface", map[string]any{
		"surface": "modal", "mount": map[string]any{},
	}, nil))
	if opened.Status != http.StatusOK {
		return opened
	}
	for _, run := range whileOpen {
		run()
	}
	request := call("form", "submit", map[string]any{}, state)
	request["editBaseline"] = opened.JSON[struct {
		Result struct {
			Schema []struct {
				Props reviewForm `json:"props"`
			} `json:"schema"`
		} `json:"result"`
	}]().Result.Schema[0].Props.EditBaseline

	return p.post(user, call("product.correct", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": request,
	}, nil))
}

// source returns the approvals source on the timeline as user sees it.
func (p reviewClient) source(user *laraveltest.Client) map[string]any {
	return user.Get(p.path).AssertOK().Prop[map[string]any]("page.schema.0.schema.1.props.sources.0")
}

func (p reviewClient) entry(user *laraveltest.Client) map[string]any {
	entries, _ := p.source(user)["entries"].([]any)
	if len(entries) == 0 {
		p.t.Fatal("the timeline has no approvals")
	}

	return entries[0].(map[string]any)["data"].(map[string]any)
}

func (p reviewClient) suggestAndOpen(state map[string]any) (scope, id string) {
	p.t.Helper()
	p.submitEdit(p.support, state).AssertOK().
		AssertJSONPath("notifications.0.id", p.example.Notifications["requestId"]).
		AssertJSONPath("notifications.0.title", p.example.Notifications["request"])
	source := p.source(p.manager)

	return source["props"].(map[string]any)["scope"].(string), source["entries"].([]any)[0].(map[string]any)["id"].(string)
}

func (p reviewClient) review(user *laraveltest.Client, id string) *webtest.Response {
	return p.post(user, call("product.timeline", "prepareSurface", map[string]any{
		"surface": "applyApproval", "mount": map[string]any{"id": id, "explanation": "Checked"},
	}, nil))
}

type reviewForm struct {
	State         map[string]any `json:"state"`
	BaselineState map[string]any `json:"baselineState"`
	EditBaseline  string         `json:"editBaseline"`
}

func (p reviewClient) open(id string) reviewForm {
	p.t.Helper()

	return p.review(p.manager, id).AssertOK().JSON[struct {
		Result struct {
			Schema []struct {
				Props reviewForm `json:"props"`
			} `json:"schema"`
		} `json:"result"`
	}]().Result.Schema[0].Props
}

func (p reviewClient) apply(id string, form reviewForm, resolutions map[string]any) *webtest.Response {
	return p.applyWithExplanation(id, form, resolutions, "Checked")
}

func (p reviewClient) applyWithExplanation(id string, form reviewForm, resolutions map[string]any, explanation any) *webtest.Response {
	request := call("approval", "submit", map[string]any{}, form.State)
	request["editBaseline"] = form.EditBaseline
	if resolutions != nil {
		request["resolutions"] = resolutions
	}

	return p.post(p.manager, call("product.timeline", "applySurface", map[string]any{
		"surface": "applyApproval", "key": "applyApproval", "mount": map[string]any{"id": id, "explanation": explanation}, "request": request,
	}, nil))
}

func (p reviewClient) reject(user *laraveltest.Client, id string) *webtest.Response {
	return p.post(user, call("product.timeline", "approvals:decide", map[string]any{"decision": "reject", "id": id, "explanation": "Checked"}, nil))
}

func (p reviewClient) product() map[string]int64 {
	p.t.Helper()
	product, err := model.Find[stockedProduct](p.client.Context(), 1)
	if err != nil {
		p.t.Fatal(err)
	}

	return map[string]int64{"price": product.Price, "stock": product.Stock}
}

func (p reviewClient) status() string {
	p.t.Helper()
	status, err := db.Table("filament_approval_rounds").Value[*string](p.client.Context(), "decision")
	if err != nil {
		p.t.Fatal(err)
	}

	if status == nil {
		return "pending"
	}

	return *status
}

func TestApprovalsValidateTimelineExplanationsBeforeDecidingOrApplying(t *testing.T) {
	review := newReviewClient(t)
	_, id := review.suggestAndOpen(review.example.Suggestion)
	form := review.open(id)
	limit := strings.Repeat("界", 2000)
	for _, explanation := range []any{limit + "界", false, 42, []string{"Checked"}} {
		review.post(review.manager, call("product.timeline", "approvals:decide", map[string]any{
			"id": id, "decision": "reject", "explanation": explanation,
		}, nil)).AssertUnprocessable()
		review.applyWithExplanation(id, form, nil, explanation).AssertUnprocessable()
		if status := review.status(); status != "pending" {
			t.Fatalf("got status %q, want a pending request", status)
		}
		if diff := gocmp.Diff(review.example.Record, review.product()); diff != "" {
			t.Fatalf("invalid explanation changed the product (-want +got):\n%s", diff)
		}
	}

	review.applyWithExplanation(id, form, nil, " "+limit+" ").AssertOK()
	if entry := review.entry(review.manager); entry["status"] != "approved" || entry["explanation"] != limit {
		t.Fatal("the reviewer could not apply the suggestion with a trimmed 2000-character explanation")
	}
}

func TestApprovalsTreatNullAndBlankTimelineExplanationsAsAbsent(t *testing.T) {
	for name, explanation := range map[string]any{"null": nil, "blank": "  \t"} {
		t.Run(name, func(t *testing.T) {
			review := newReviewClient(t)
			_, id := review.suggestAndOpen(review.example.Suggestion)
			review.post(review.manager, call("product.timeline", "approvals:decide", map[string]any{
				"id": id, "decision": "reject", "explanation": explanation,
			}, nil)).AssertOK()
			if entry := review.entry(review.manager); entry["status"] != "rejected" || entry["explanation"] != nil {
				t.Fatalf("got %v, want a rejection without an explanation", entry)
			}
		})
	}
}

func TestReviewerAppliedApprovalsApplyOnlyTheReviewedChangeAndKeepEditsMadeSinceTheSuggestion(t *testing.T) {
	review := newReviewClient(t)
	example := review.example
	_, id := review.suggestAndOpen(example.Suggestion)
	if diff := gocmp.Diff(example.Record, review.product()); diff != "" {
		t.Fatalf("suggesting changed the product (-want +got):\n%s", diff)
	}

	if _, err := db.Table("stocked_products").Update(review.client.Context(), db.Values{"stock": example.LaterEdit["stock"]}); err != nil {
		t.Fatal(err)
	}
	form := review.open(id)
	laterStock := strconv.FormatInt(example.LaterEdit["stock"], 10)
	if diff := gocmp.Diff(map[string]any{"price": example.Suggestion["price"], "stock": laterStock}, form.State); diff != "" {
		t.Errorf("review draft (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff(map[string]any{"price": strconv.FormatInt(example.Record["price"], 10), "stock": laterStock}, form.BaselineState); diff != "" {
		t.Errorf("review baseline (-want +got):\n%s", diff)
	}

	review.apply(id, form, nil).AssertOK().AssertJSONPath("notifications.0.title", example.Notifications["apply"])
	if diff := gocmp.Diff(example.Applied, review.product()); diff != "" {
		t.Fatalf("applied product (-want +got):\n%s", diff)
	}
	if status := review.status(); status != "approved" {
		t.Fatalf("got status %q, want applied", status)
	}
	payloads, err := db.Table("filament_history").Pluck[string](review.client.Context(), "payload")
	if err != nil || len(payloads) != 1 {
		t.Fatalf("got history %v (%v), want one entry", payloads, err)
	}
	var change struct {
		Source                   string
		RequestedBy, PerformedBy struct{ Kind, Name string }
		Fields                   []map[string]any
	}
	if err := json.Unmarshal([]byte(payloads[0]), &change); err != nil {
		t.Fatal(err)
	}
	want := map[string]any{"name": "price", "before": float64(example.Record["price"]), "after": float64(example.Applied["price"])}
	if change.Source != "approval" || change.RequestedBy.Kind != "user" || change.RequestedBy.Name != "1" ||
		change.PerformedBy.Kind != "user" || change.PerformedBy.Name != "2" {
		t.Errorf("got history %s, want a review requested by the support user and performed by the manager", payloads[0])
	}
	if diff := gocmp.Diff([]map[string]any{want}, change.Fields); diff != "" {
		t.Errorf("history fields (-want +got):\n%s", diff)
	}

	review.apply(id, form, nil).AssertConflict()
	entry := review.entry(review.manager)
	if entry["status"] != "approved" || entry["reviewer"] != "Alex" || entry["canApply"] != false || entry["outcome"] != "success" || entry["explanation"] != "Checked" || entry["canRun"] != false {
		t.Fatalf("got entry %v, want an applied entry decided by Alex", entry)
	}
}

func TestReviewerAppliedApprovalsKeepTheRequestAndFinalValuesEvenWhenTheHandlerFails(t *testing.T) {
	for _, price := range []string{"72", "-1"} {
		t.Run(price, func(t *testing.T) {
			review := newReviewClient(t)
			_, id := review.suggestAndOpen(review.example.Suggestion)
			auditor := review.client.ActingAs(&panelUser{ID: 3, Membership: "auditor"})
			entry := review.entry(auditor)
			if entry["canApply"] != false || entry["canDecide"] != false || len(entry["input"].([]any)) != 0 {
				t.Fatalf("got %v for read-only auditor", entry)
			}
			review.review(auditor, id).AssertForbidden()
			review.reject(auditor, id).AssertForbidden()
			review.post(review.manager, call("product.timeline", "approvals:decide", map[string]any{"id": id, "decision": "approve", "explanation": "Checked"}, nil)).AssertConflict()
			form := review.open(id)
			form.State["price"] = price
			review.apply(id, form, nil).AssertOK()
			review.apply(id, form, nil).AssertConflict()
			row, err := db.Table("filament_approval_rounds").WhereEq("id", id).First[struct{ Snapshot, Reviewed, Outcome, Decision string }](review.client.Context())
			if err != nil || row.Decision != "approved" {
				t.Fatalf("got round %+v (%v)", row, err)
			}
			snapshot := decodeApprovalJSON[struct{ Input map[string]any }](t, row.Snapshot)
			assertJSONEqual(t, snapshot.Input, map[string]any{"price": "79"})
			reviewed := decodeApprovalJSON[map[string]any](t, row.Reviewed)
			if reviewed["price"] != price {
				t.Fatalf("got reviewed price %v, want %s", reviewed["price"], price)
			}
			fields := review.entry(auditor)["fields"].([]any)
			if len(fields) != 1 || fields[0].(map[string]any)["suggested"] != "79" || fields[0].(map[string]any)["reviewed"] != price {
				t.Fatalf("expected only the requested price with both suggested and reviewed values, got %v", fields)
			}
			if price == "-1" {
				if row.Outcome != "failure" || review.product()["price"] != 89 {
					t.Fatal("failed write was not rolled back and recorded")
				}
			} else if row.Outcome != "success" || review.product()["price"] != 72 {
				t.Fatal("reviewer's final price wasn't saved")
			}
		})
	}
}

func TestReviewerAppliedApprovalsRunTheHandlerWithoutTheOriginalPageHooks(t *testing.T) {
	review := newReviewClientIn(t, "", func(*filament.Context) error {
		t.Error("the original page's After hook ran from the timeline")
		return nil
	})
	_, id := review.suggestAndOpen(review.example.Suggestion)
	review.apply(id, review.open(id), nil).AssertOK().AssertJSONPath("notifications.0.title", "Changes applied")
	entry := review.entry(review.manager)
	if entry["status"] != "approved" || entry["outcome"] != "success" || review.product()["price"] != 79 {
		t.Fatalf("expected the handler to save the approved price, got %v", entry)
	}
}

func TestReviewerAppliedApprovalsKeepTheDecisionWithAnUnknownOutcomeOnUnexpectedHandlerErrors(t *testing.T) {
	review := newReviewClient(t)
	_, id := review.suggestAndOpen(review.example.Suggestion)
	form := review.open(id)
	// The handler returns a parse error, not an explicit action failure.
	form.State["price"] = "not-a-price"
	review.apply(id, form, nil).AssertStatus(http.StatusInternalServerError)
	entry := review.entry(review.manager)
	if entry["status"] != "approved" || entry["outcome"] != "unknown" || entry["canApply"] != false {
		t.Fatalf("expected a final decision with an unknown outcome, got %v", entry)
	}
	review.apply(id, form, nil).AssertConflict()
}

func TestReviewerAppliedApprovalsDistinguishClearedValuesFromPendingReview(t *testing.T) {
	review := newReviewClient(t)
	_, id := review.suggestAndOpen(review.example.Suggestion)
	field := review.entry(review.manager)["fields"].([]any)[0].(map[string]any)
	if _, exists := field["reviewed"]; exists {
		t.Fatalf("unexpected reviewed value before a decision: %v", field)
	}
	if _, err := db.Table("filament_approval_rounds").WhereEq("id", id).Update(review.client.Context(), db.Values{
		"decision": "approved", "reviewed": `{"price":null,"stock":"24"}`,
	}); err != nil {
		t.Fatal(err)
	}
	fields := review.entry(review.manager)["fields"].([]any)
	if value, exists := fields[0].(map[string]any)["reviewed"]; !exists || value != nil || len(fields) != 1 {
		t.Fatalf("expected the requested price with an explicit null, got %v", fields)
	}
}

func TestReviewerAppliedApprovalsShowAConflictWhenTheSuggestedValueChanged(t *testing.T) {
	for _, duringReview := range []bool{false, true} {
		t.Run(map[bool]string{false: "since the suggestion", true: "during review"}[duringReview], func(t *testing.T) {
			review := newReviewClient(t)
			_, id := review.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
			changePrice := func() {
				if _, err := db.Table("stocked_products").Update(review.client.Context(), db.Values{"price": 85}); err != nil {
					t.Fatal(err)
				}
			}

			if !duringReview {
				changePrice()
				field := review.entry(review.manager)["fields"].([]any)[0].(map[string]any)
				if field["original"] != 89.0 || field["suggested"] != "79" || field["current"] != 85.0 {
					t.Fatalf("got field %v, want the original, suggested and changed current price", field)
				}
			}
			form := review.open(id)
			if duringReview {
				changePrice()
			}

			conflict := review.apply(id, form, nil).AssertOK().JSON[struct {
				Result struct {
					Conflict struct {
						Fields []map[string]any `json:"fields"`
					} `json:"conflict"`
				} `json:"result"`
			}]().Result.Conflict.Fields
			if len(conflict) != 1 || conflict[0]["path"] != "price" || conflict[0]["saved"] != "85" || conflict[0]["draft"] != "79" {
				t.Fatalf("got conflict %v, want the price", conflict)
			}
			if price := review.product()["price"]; price != 85 || review.status() != "pending" {
				t.Fatalf("got price %d and status %q, want the saved price and an open review", price, review.status())
			}

			review.apply(id, form, map[string]any{"price": map[string]any{"token": conflict[0]["token"], "choice": "draft"}}).AssertOK()
			if diff := gocmp.Diff(map[string]int64{"price": 79, "stock": 24}, review.product()); diff != "" {
				t.Fatalf("applied product (-want +got):\n%s", diff)
			}
		})
	}
}

func TestReviewerAppliedApprovalsSkipTheRequestPolicyForDirectEditsButStillRequireFieldAccess(t *testing.T) {
	review := newReviewClient(t)
	editor := review.client.ActingAs(&panelUser{ID: 4, Membership: "editor"})
	const submit = "page.schema.0.schema.0.surfaces.modal.props.submitActionLabel"
	review.support.Get(review.path).AssertOK().AssertProp(submit, "Request approval")
	editor.Get(review.path).AssertOK().AssertProp(submit, "Submit")
	review.submitEdit(editor, review.example.Suggestion).AssertOK()
	if diff := gocmp.Diff(map[string]int64{"price": 79, "stock": 24}, review.product()); diff != "" {
		t.Fatalf("direct edit (-want +got):\n%s", diff)
	}
	if count, err := db.Table("filament_approval_rounds").Count(review.client.Context()); err != nil || count != 0 {
		t.Fatalf("got %d approvals (%v), want none", count, err)
	}

	t.Cleanup(func() { hideStockedProductStock.Store(false) })
	hideStockedProductStock.Store(true)
	editor.Get(review.path).AssertOK().AssertProp("page.schema.0.schema.0.hidden", true)
	review.submitEdit(editor, review.example.Suggestion).AssertNotFound()
}

func TestReviewerAppliedApprovalsCheckRequestAndDecisionAccessSeparately(t *testing.T) {
	review := newReviewClient(t)
	example := review.example
	review.manager.Get(review.path).AssertOK().AssertProp("page.schema.0.schema.0.hidden", true)
	review.submitEdit(review.manager, map[string]any{"price": "1", "stock": "24"}).AssertNotFound()

	_, id := review.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
	entry := review.entry(review.support)
	if entry["canApply"] != false || entry["canDecide"] != false {
		t.Fatalf("got entry %v, want no review controls for the proposer", entry)
	}
	review.review(review.support, id).AssertForbidden()
	review.reject(review.support, id).AssertForbidden()
	review.submitEdit(review.support, map[string]any{"price": "89", "stock": "24"}).AssertOK().AssertJSONPath("result.errors.price", example.Unchanged)

	review.reject(review.manager, id).AssertOK()
	if price := review.product()["price"]; price != example.Record["price"] || review.status() != "rejected" {
		t.Fatalf("got price %d and status %q, want the original price and a dismissed review", price, review.status())
	}
	review.review(review.manager, id).AssertConflict()
}

func TestReviewerAppliedApprovalsShowSuggestionsOnlyToPeopleWhoCanViewEverySuggestedAttribute(t *testing.T) {
	review := newReviewClient(t)
	t.Cleanup(func() { hideStockedProductStock.Store(false) })
	hideStockedProductStock.Store(true)
	review.support.Get(review.path).AssertOK().AssertProp("page.schema.0.schema.0.hidden", true)
	review.submitEdit(review.support, map[string]any{"price": "79", "stock": "24"}).AssertNotFound()

	hideStockedProductStock.Store(false)
	_, id := review.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
	hideStockedProductStock.Store(true)
	entry := review.entry(review.manager)
	if entry["hiddenFields"] != 0.0 || entry["canApply"] != false || entry["canDecide"] != true || len(entry["fields"].([]any)) != 1 {
		t.Fatalf("got entry %v, want the visible price without Apply", entry)
	}
	review.review(review.manager, id).AssertForbidden()
}

func TestReviewerAppliedApprovalsIgnoreDecimalScaleOnlyForNumericFields(t *testing.T) {
	review := newReviewClient(t)
	ctx := auth.WithUser(review.client.Context(), &panelUser{ID: 1})
	for _, numeric := range []bool{true, false} {
		cost := forms.NewTextInput("cost")
		if numeric {
			cost.Numeric()
		}
		correct := actions.NewAction("correct").Schema([]filament.Component{cost, forms.NewTextInput("stock")}).
			RequiresApproval(actions.NewApproval().AppliedByReviewer(true).
				AuthorizeRequestUsing(func(context.Context, *stockedProduct, actions.ApprovalTarget) error { return nil })).
			Handler(func(context.Context, *stockedProduct, map[string]any) (bool, error) { return true, nil })
		products := filament.NewResource[stockedProduct]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("cost"), stockedProductStock.Attribute()}).Actions(correct)
		request, err := correct.RequestApproval(ctx, products, 1, map[string]any{"cost": "89", "stock": "12"})
		if err != nil {
			t.Fatal(err)
		}
		input, err := request.Input(ctx)
		if err != nil {
			t.Fatal(err)
		}
		want := map[string]any{"stock": "12"}
		if !numeric {
			want["cost"] = "89"
		}
		assertJSONEqual(t, input, want)
	}
}

func TestReviewerAppliedApprovalInputOmitsReadableAttributesOutsideTheReviewForm(t *testing.T) {
	review := newReviewClient(t)
	ctx := review.client.Context()
	attributes := []filament.ResourceAttribute{stockedProductPrice.Attribute(), stockedProductStock.Attribute()}
	approval := actions.NewApproval().AppliedByReviewer(true).
		AuthorizeRequestUsing(func(context.Context, *stockedProduct, actions.ApprovalTarget) error { return nil }).
		AuthorizeDecisionUsing(func(context.Context, *stockedProduct, actions.ApprovalTarget) error { return nil })
	correct := actions.NewAction("correct").RequiresApproval(approval).
		Schema([]filament.Component{forms.NewTextInput("price"), forms.NewTextInput("stock")}).Handler(correctStockedProduct)
	products := filament.NewResource[stockedProduct]().Attributes(attributes).Actions(correct)
	request, err := correct.RequestApproval(auth.WithUser(ctx, &panelUser{ID: 1}), products, 1, correctionInput{Price: "79", Stock: "12"})
	if err != nil {
		t.Fatal(err)
	}

	priceOnly := actions.NewAction("correct").RequiresApproval(approval.ReviewableInputs([]string{"stock"})).
		Schema([]filament.Component{forms.NewTextInput("price")}).Handler(correctStockedProduct)
	current := filament.NewResource[stockedProduct]().Attributes(attributes).Actions(priceOnly)
	input, err := priceOnly.FindApproval(current, request.ID).Input(auth.WithUser(ctx, &panelUser{ID: 2}))
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, input, map[string]any{"price": "79"})
}

func TestReviewerAppliedApprovalsRejectAnActionThatRequiresAReadIdentifier(t *testing.T) {
	defer func() {
		if recovered := recover(); !strings.Contains(fmt.Sprint(recovered), "can't require a read identifier") {
			t.Fatalf("got %v, want a read identifier rejection", recovered)
		}
	}()
	correct := actions.NewAction("correct").
		Schema([]filament.Component{forms.NewTextInput("price"), forms.NewTextInput("stock")}).
		RequiresReadIdentifier(true).
		RequiresApproval(actions.NewApproval().AppliedByReviewer(true)).
		Handler(correctStockedProduct)
	filament.NewResource[stockedProduct]().
		ReadIdentifierUsing(func(_ context.Context, record *stockedProduct) (int64, error) { return record.Price, nil }).
		Actions(correct)
}

func TestReviewerAppliedApprovalsKeepEditsSavedWhileTheSuggestionFormIsOpen(t *testing.T) {
	review := newReviewClient(t)
	review.submitEdit(review.support, map[string]any{"price": "79", "stock": "24"}, func() {
		if _, err := db.Table("stocked_products").Update(review.client.Context(), db.Values{"stock": 30}); err != nil {
			t.Fatal(err)
		}
	}).AssertOK().AssertJSONPath("notifications.0.title", review.example.Notifications["request"])

	rows, err := db.Table("filament_approval_rounds").Pluck[string](review.client.Context(), "snapshot")
	if err != nil || len(rows) != 1 {
		t.Fatalf("got approvals %v (%v), want one", rows, err)
	}
	snapshot := decodeApprovalJSON[struct{ Input, Original map[string]any }](t, rows[0])
	assertJSONEqual(t, snapshot.Input, map[string]any{"price": "79"})
	assertJSONEqual(t, snapshot.Original, map[string]any{"price": 89, "stock": 30})
}

func TestReviewerAppliedApprovalsAllowAnotherPanelToApplyChangesOnlyForTheSameTenant(t *testing.T) {
	north := newReviewClientIn(t, "north", nil)
	scope, id := north.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
	review := north
	for _, path := range []string{"/teams/south/product", "/reviews/south/product", reviewPage} {
		review.path = path
		source := review.source(review.manager)
		if source["props"].(map[string]any)["scope"] == scope || len(source["entries"].([]any)) != 0 {
			t.Fatalf("got source %v at %s, want another scope without the north's suggestion", source, path)
		}
		review.reject(review.manager, id).AssertNotFound()
		review.review(review.manager, id).AssertNotFound()
	}
	if north.status() != "pending" {
		t.Fatalf("got status %q, want the north's suggestion open", north.status())
	}

	review.path = "/reviews/north/product"
	review.apply(id, review.open(id), nil).AssertOK()
	if entry := north.entry(north.support); entry["outcome"] != "success" || entry["reviewer"] != "Alex" || north.product()["price"] != 79 {
		t.Fatalf("got entry %v, want the manager's edit applied in the north", entry)
	}
}

func TestReviewerAppliedApprovalsOfferOnlyRejectingOrRequestingChangesInTheInbox(t *testing.T) {
	review := newReviewClient(t)
	_, id := review.suggestAndOpen(review.example.Suggestion)
	item := review.manager.Get("/staff/inbox").AssertOK().Prop[map[string]any]("page.schema.0.schema.0")
	if diff := gocmp.Diff(approvalInboxExample(t).AppliedByReviewerActions, inboxActions(item)); diff != "" || item["key"] != "inbox.approval-"+id {
		t.Fatalf("got %v, want the reviewer-applied actions (-want +got):\n%s", item["key"], diff)
	}
	before := review.product()
	review.manager.PostJSON("/staff/inbox", call("inbox.approval-"+id+".approve", "action", map[string]any{}, nil)).AssertNotFound()
	if review.product()["price"] != before["price"] || review.status() != "pending" {
		t.Fatalf("got %v (%s), want the product unchanged and the request pending", review.product(), review.status())
	}
}
