package filament_test

import (
	"context"
	"encoding/json"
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
	"github.com/filamentphp/filament-laravel-go/proposals"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

type stockedProduct struct {
	ID    int64
	Price int64
	Stock int64
}

type stockedProductAttribute string

const (
	stockedProductPrice stockedProductAttribute = "price"
	stockedProductStock stockedProductAttribute = "stock"
)

// hideStockedProductStock hides the stock attribute from everyone while it is set.
var hideStockedProductStock atomic.Bool

// proposalMigration creates the proposal tests' tables before each test's transaction starts, since MySQL commits
// a transaction that creates a table.
var proposalMigration = db.Migration{Name: "2026_12_23_000000_create_proposal_test_tables", Run: func(ctx context.Context) error {
	if err := proposals.CreateTable(ctx); err != nil {
		return err
	}

	return schema.Create(ctx, "stocked_products", func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("price")
		table.BigInteger("stock")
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

	return product, model.Save(ctx, product)
}

type proposalCase struct {
	Record, Applied map[string]int64
	Suggestion      map[string]any
	LaterEdit       map[string]int64 `json:"laterEdit"`
	Unchanged       string
	Notifications   map[string]string
}

type proposalClient struct {
	t                *testing.T
	path             string
	client           *laraveltest.Client
	support, manager *laraveltest.Client
	example          proposalCase
}

const proposalPage = "/staff/product"

func newProposalClient(t *testing.T) proposalClient {
	t.Helper()

	return newProposalClientIn(t, "")
}

// newProposalClientIn opens the product page in the tenant with this slug, on a
// panel with tenancy, or on a panel without tenancy for "".
func newProposalClientIn(t *testing.T, tenant string) proposalClient {
	t.Helper()
	fixture, err := os.ReadFile("../../conformance/proposals.json")
	if err != nil {
		t.Fatal(err)
	}
	var example proposalCase
	if err := json.Unmarshal(fixture, &example); err != nil {
		t.Fatal(err)
	}

	correct := actions.NewAction("correct").
		Schema([]filament.Component{
			forms.NewTextInput("price").Required(true),
			forms.NewTextInput("stock").Required(true),
		}).
		Proposals(proposals.New(stockedProductPrice, stockedProductStock).
			AuthorizeUsing(func(_ *filament.Context, user *panelUser, operation proposals.Operation, _ *stockedProduct) error {
				switch operation {
				case proposals.Suggest:
					return auth.Allow(user.Membership == "support")
				case proposals.View:
					return nil
				}
				if user.Membership != "manager" {
					return auth.Deny("Only managers can review suggestions.")
				}

				return nil
			})).
		Handler(correctStockedProduct)
	products := filament.NewResource[stockedProduct]().Actions(correct)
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
	page := filament.NewPage("product").Content([]filament.Component{
		schemas.NewSection("Product").Key("product").Subject(subject).Schema([]filament.Component{
			suggest.Suggest(),
			schemas.NewTimeline().Sources([]filament.TimelineSource{proposals.ForRecord(products)}),
			// Managers can also correct the product directly.
			suggest,
		}),
	})
	panel, path := filament.NewPanel("staff").CanAccessPanel[panelUser](true), proposalPage
	if tenant != "" {
		// Every tenant shares the product.
		products.ScopeToTenant(false)
		panel, path = panel.Tenant[organization]().TenantSlugAttribute("slug"), "/staff/"+tenant+"/product"
	}
	client := newClient(t, panel.Resources(products).Pages(page),
		history.New().Observe(history.NewTracking[stockedProduct]().Fields("price", "stock")))
	ctx := client.Context()
	if tenant != "" {
		seedTenants(t, client)
	}
	if err := db.Table("stocked_products").Insert(ctx, db.Values{"id": 1, "price": example.Record["price"], "stock": example.Record["stock"]}); err != nil {
		t.Fatal(err)
	}
	for id, user := range map[int64][2]string{1: {"Maya", "support"}, 2: {"Alex", "manager"}} {
		if err := db.Table("panel_users").Insert(ctx, db.Values{"id": id, "name": user[0], "email": user[0] + "@example.com", "membership": user[1], "password": "unused"}); err != nil {
			t.Fatal(err)
		}
	}

	return proposalClient{
		t: t, path: path, client: client, example: example,
		support: client.ActingAs(&panelUser{ID: 1, Name: "Maya", Membership: "support"}),
		manager: client.ActingAs(&panelUser{ID: 2, Name: "Alex", Membership: "manager"}),
	}
}

// post calls a method on the page's methods URL, which a tenant panel signs.
func (p proposalClient) post(user *laraveltest.Client, body map[string]any) *webtest.Response {
	return user.PostJSON(user.Get(p.path).AssertOK().Prop[string]("page.methodsUrl"), body)
}

// suggest opens the suggestion form, runs whileOpen and then submits state with the opened edit baseline.
func (p proposalClient) suggest(user *laraveltest.Client, state map[string]any, whileOpen ...func()) *webtest.Response {
	opened := p.post(user, call("product.correctSuggestion", "prepareSurface", map[string]any{
		"surface": "modal", "mount": map[string]any{},
	}, nil))
	if opened.Status != http.StatusOK {
		return opened
	}
	for _, run := range whileOpen {
		run()
	}
	request := call("suggestion", "submit", map[string]any{}, state)
	request["editBaseline"] = opened.JSON[struct {
		Result struct {
			Schema []struct {
				Props reviewForm `json:"props"`
			} `json:"schema"`
		} `json:"result"`
	}]().Result.Schema[0].Props.EditBaseline

	return p.post(user, call("product.correctSuggestion", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "request": request,
	}, nil))
}

// source returns the proposals source on the timeline as user sees it.
func (p proposalClient) source(user *laraveltest.Client) map[string]any {
	return user.Get(p.path).AssertOK().Prop[map[string]any]("page.schema.0.schema.1.props.sources.0")
}

func (p proposalClient) entry(user *laraveltest.Client) map[string]any {
	entries, _ := p.source(user)["entries"].([]any)
	if len(entries) == 0 {
		p.t.Fatal("the timeline has no proposals")
	}

	return entries[0].(map[string]any)["data"].(map[string]any)
}

func (p proposalClient) suggestAndOpen(state map[string]any) (scope, id string) {
	p.t.Helper()
	p.suggest(p.support, state).AssertOK().AssertJSONPath("notifications.0.title", p.example.Notifications["suggest"])
	source := p.source(p.manager)

	return source["props"].(map[string]any)["scope"].(string), source["entries"].([]any)[0].(map[string]any)["id"].(string)
}

func (p proposalClient) review(user *laraveltest.Client, scope, id string) *webtest.Response {
	return p.post(user, call("product.timeline", "prepareSurface", map[string]any{
		"surface": "applyProposal", "mount": map[string]any{"scope": scope, "proposal": id},
	}, nil))
}

type reviewForm struct {
	State         map[string]any `json:"state"`
	BaselineState map[string]any `json:"baselineState"`
	EditBaseline  string         `json:"editBaseline"`
}

func (p proposalClient) open(scope, id string) reviewForm {
	p.t.Helper()

	return p.review(p.manager, scope, id).AssertOK().JSON[struct {
		Result struct {
			Schema []struct {
				Props reviewForm `json:"props"`
			} `json:"schema"`
		} `json:"result"`
	}]().Result.Schema[0].Props
}

func (p proposalClient) apply(scope, id string, form reviewForm, resolutions map[string]any) *webtest.Response {
	request := call("proposal", "submit", map[string]any{}, form.State)
	request["editBaseline"] = form.EditBaseline
	if resolutions != nil {
		request["resolutions"] = resolutions
	}

	return p.post(p.manager, call("product.timeline", "applySurface", map[string]any{
		"surface": "applyProposal", "key": "applyProposal", "mount": map[string]any{"scope": scope, "proposal": id}, "request": request,
	}, nil))
}

func (p proposalClient) dismiss(user *laraveltest.Client, scope, id string) *webtest.Response {
	return p.post(user, call("product.timeline", "proposals:dismiss", map[string]any{"scope": scope, "proposal": id}, nil))
}

func (p proposalClient) product() map[string]int64 {
	p.t.Helper()
	product, err := model.Find[stockedProduct](p.client.Context(), 1)
	if err != nil {
		p.t.Fatal(err)
	}

	return map[string]int64{"price": product.Price, "stock": product.Stock}
}

func (p proposalClient) status() string {
	p.t.Helper()
	status, err := db.Table("filament_proposals").Value[string](p.client.Context(), "status")
	if err != nil {
		p.t.Fatal(err)
	}

	return status
}

func TestProposalsApplyOnlyTheReviewedChangeAndKeepEditsMadeSinceTheSuggestion(t *testing.T) {
	proposal := newProposalClient(t)
	example := proposal.example
	scope, id := proposal.suggestAndOpen(example.Suggestion)
	if diff := gocmp.Diff(example.Record, proposal.product()); diff != "" {
		t.Fatalf("suggesting changed the product (-want +got):\n%s", diff)
	}

	if _, err := db.Table("stocked_products").Update(proposal.client.Context(), db.Values{"stock": example.LaterEdit["stock"]}); err != nil {
		t.Fatal(err)
	}
	form := proposal.open(scope, id)
	laterStock := strconv.FormatInt(example.LaterEdit["stock"], 10)
	if diff := gocmp.Diff(map[string]any{"price": example.Suggestion["price"], "stock": laterStock}, form.State); diff != "" {
		t.Errorf("review draft (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff(map[string]any{"price": strconv.FormatInt(example.Record["price"], 10), "stock": laterStock}, form.BaselineState); diff != "" {
		t.Errorf("review baseline (-want +got):\n%s", diff)
	}

	proposal.apply(scope, id, form, nil).AssertOK().AssertJSONPath("notifications.0.title", example.Notifications["apply"])
	if diff := gocmp.Diff(example.Applied, proposal.product()); diff != "" {
		t.Fatalf("applied product (-want +got):\n%s", diff)
	}
	if status := proposal.status(); status != "applied" {
		t.Fatalf("got status %q, want applied", status)
	}
	payloads, err := db.Table("filament_history").Pluck[string](proposal.client.Context(), "payload")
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
	if change.Source != "proposal" || change.RequestedBy.Kind != "user" || change.RequestedBy.Name != "1" ||
		change.PerformedBy.Kind != "user" || change.PerformedBy.Name != "2" {
		t.Errorf("got history %s, want a proposal requested by the support user and performed by the manager", payloads[0])
	}
	if diff := gocmp.Diff([]map[string]any{want}, change.Fields); diff != "" {
		t.Errorf("history fields (-want +got):\n%s", diff)
	}

	proposal.apply(scope, id, form, nil).AssertConflict()
	entry := proposal.entry(proposal.manager)
	if entry["status"] != "applied" || entry["decidedBy"] != "Alex" || entry["canApply"] != false {
		t.Fatalf("got entry %v, want an applied entry decided by Alex", entry)
	}
}

func TestProposalsShowAConflictWhenTheSuggestedValueChanged(t *testing.T) {
	for _, duringReview := range []bool{false, true} {
		t.Run(map[bool]string{false: "since the suggestion", true: "during review"}[duringReview], func(t *testing.T) {
			proposal := newProposalClient(t)
			scope, id := proposal.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
			changePrice := func() {
				if _, err := db.Table("stocked_products").Update(proposal.client.Context(), db.Values{"price": 85}); err != nil {
					t.Fatal(err)
				}
			}

			if !duringReview {
				changePrice()
				field := proposal.entry(proposal.manager)["fields"].([]any)[0].(map[string]any)
				if field["original"] != 89.0 || field["suggested"] != "79" || field["current"] != 85.0 {
					t.Fatalf("got field %v, want the original, suggested and changed current price", field)
				}
			}
			form := proposal.open(scope, id)
			if duringReview {
				changePrice()
			}

			conflict := proposal.apply(scope, id, form, nil).AssertOK().JSON[struct {
				Result struct {
					Conflict struct {
						Fields []map[string]any `json:"fields"`
					} `json:"conflict"`
				} `json:"result"`
			}]().Result.Conflict.Fields
			if len(conflict) != 1 || conflict[0]["path"] != "price" || conflict[0]["saved"] != "85" || conflict[0]["draft"] != "79" {
				t.Fatalf("got conflict %v, want the price", conflict)
			}
			if price := proposal.product()["price"]; price != 85 || proposal.status() != "open" {
				t.Fatalf("got price %d and status %q, want the saved price and an open proposal", price, proposal.status())
			}

			proposal.apply(scope, id, form, map[string]any{"price": map[string]any{"token": conflict[0]["token"], "choice": "draft"}}).AssertOK()
			if diff := gocmp.Diff(map[string]int64{"price": 79, "stock": 24}, proposal.product()); diff != "" {
				t.Fatalf("applied product (-want +got):\n%s", diff)
			}
		})
	}
}

func TestProposalsCheckSuggestingReviewingDismissingAndApplyingSeparately(t *testing.T) {
	proposal := newProposalClient(t)
	example := proposal.example
	proposal.manager.Get(proposal.path).AssertOK().AssertProp("page.schema.0.schema.0.hidden", true)
	proposal.suggest(proposal.manager, map[string]any{"price": "1", "stock": "24"}).AssertNotFound()

	scope, id := proposal.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
	entry := proposal.entry(proposal.support)
	if entry["canApply"] != false || entry["canDismiss"] != false {
		t.Fatalf("got entry %v, want no review controls for the proposer", entry)
	}
	proposal.review(proposal.support, scope, id).AssertForbidden()
	proposal.dismiss(proposal.support, scope, id).AssertForbidden()
	proposal.suggest(proposal.support, map[string]any{"price": "89", "stock": "24"}).AssertOK().AssertJSONPath("result.errors.price", example.Unchanged)

	proposal.dismiss(proposal.manager, "other", id).AssertNotFound()
	proposal.dismiss(proposal.manager, scope, id).AssertOK().AssertJSONPath("notifications.0.title", example.Notifications["dismiss"])
	if price := proposal.product()["price"]; price != example.Record["price"] || proposal.status() != "dismissed" {
		t.Fatalf("got price %d and status %q, want the original price and a dismissed proposal", price, proposal.status())
	}
	proposal.review(proposal.manager, scope, id).AssertConflict()
}

func TestProposalsShowSuggestionsOnlyToPeopleWhoCanViewEverySuggestedAttribute(t *testing.T) {
	proposal := newProposalClient(t)
	t.Cleanup(func() { hideStockedProductStock.Store(false) })
	hideStockedProductStock.Store(true)
	proposal.support.Get(proposal.path).AssertOK().AssertProp("page.schema.0.schema.0.hidden", true)
	proposal.suggest(proposal.support, map[string]any{"price": "79", "stock": "24"}).AssertNotFound()

	hideStockedProductStock.Store(false)
	scope, id := proposal.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
	hideStockedProductStock.Store(true)
	entry := proposal.entry(proposal.manager)
	if entry["hiddenFields"] != 0.0 || entry["canApply"] != false || entry["canDismiss"] != true || len(entry["fields"].([]any)) != 1 {
		t.Fatalf("got entry %v, want the visible price without Apply", entry)
	}
	proposal.review(proposal.manager, scope, id).AssertForbidden()
}

func TestProposalsRejectAnActionThatRequiresAReadIdentifier(t *testing.T) {
	defer func() {
		if recovered := recover(); !strings.Contains(fmt.Sprint(recovered), "can't require a read identifier") {
			t.Fatalf("got %v, want a read identifier rejection", recovered)
		}
	}()
	correct := actions.NewAction("correct").
		Schema([]filament.Component{forms.NewTextInput("price"), forms.NewTextInput("stock")}).
		RequiresReadIdentifier(true).
		Proposals(proposals.New(stockedProductPrice, stockedProductStock).
			AuthorizeUsing(func(*filament.Context, *panelUser, proposals.Operation, *stockedProduct) error { return nil })).
		Handler(correctStockedProduct)
	filament.NewResource[stockedProduct]().
		ReadIdentifierUsing(func(_ context.Context, record *stockedProduct) (int64, error) { return record.Price, nil }).
		Actions(correct)
}

func TestProposalsRequireAuthorizeUsingWhenTheActionIsRegistered(t *testing.T) {
	defer func() {
		if recovered := recover(); fmt.Sprint(recovered) != "filament: proposals require AuthorizeUsing" {
			t.Fatalf("got %v, want an AuthorizeUsing rejection", recovered)
		}
	}()
	correct := actions.NewAction("correct").
		Schema([]filament.Component{forms.NewTextInput("price"), forms.NewTextInput("stock")}).
		Proposals(proposals.New(stockedProductPrice, stockedProductStock)).
		Handler(correctStockedProduct)
	filament.NewResource[stockedProduct]().Actions(correct)
}

func TestProposalsKeepEditsSavedWhileTheSuggestionFormIsOpen(t *testing.T) {
	proposal := newProposalClient(t)
	proposal.suggest(proposal.support, map[string]any{"price": "79", "stock": "24"}, func() {
		if _, err := db.Table("stocked_products").Update(proposal.client.Context(), db.Values{"stock": 30}); err != nil {
			t.Fatal(err)
		}
	}).AssertOK().AssertJSONPath("notifications.0.title", proposal.example.Notifications["suggest"])

	rows, err := db.Table("filament_proposals").Get[struct{ Original, Changes string }](proposal.client.Context())
	if err != nil || len(rows) != 1 {
		t.Fatalf("got proposals %v (%v), want one", rows, err)
	}
	// MySQL reformats JSON columns, so compare the decoded values.
	var changes, original map[string]any
	if json.Unmarshal([]byte(rows[0].Changes), &changes) != nil || json.Unmarshal([]byte(rows[0].Original), &original) != nil ||
		fmt.Sprint(changes) != "map[price:79]" || fmt.Sprint(original) != "map[price:89 stock:30]" {
		t.Fatalf("got changes %s from %s, want only the price from the saved stock", rows[0].Changes, rows[0].Original)
	}
}

func TestProposalsKeepSuggestionsWithinTheirTenant(t *testing.T) {
	north := newProposalClientIn(t, "north")
	scope, id := north.suggestAndOpen(map[string]any{"price": "79", "stock": "24"})
	south := north
	south.path = "/staff/south/product"

	source := south.source(south.manager)
	if source["props"].(map[string]any)["scope"] == scope || len(source["entries"].([]any)) != 0 {
		t.Fatalf("got source %v in the south, want another scope without the north's suggestion", source)
	}
	south.dismiss(south.manager, scope, id).AssertNotFound()
	south.review(south.manager, source["props"].(map[string]any)["scope"].(string), id).AssertNotFound()
	if north.status() != "open" {
		t.Fatalf("got status %q, want the north's suggestion open", north.status())
	}
}
