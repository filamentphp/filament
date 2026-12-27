package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/webtest"
)

type recoveryCustomer struct {
	ID        int64
	Address   *string
	Phone     string
	Code      string
	UpdatedAt *time.Time
}

type customerUpdate struct {
	Address *string `json:"address"`
	Phone   string  `json:"phone"`
}

// MySQL can't reopen a temporary table in the resource scope's key subquery.
var recoveryMigration = db.Migration{Name: "2026_12_26_000001_create_recovery_customers", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "recovery_customers", func(table *schema.Blueprint) {
		table.ID()
		table.String("address").Nullable()
		table.String("phone")
		table.String("code")
		table.Timestamp("updated_at").Nullable()
	})
}}

func TestRecoveryRechecksTheReviewedChangeBeforeRunningTheRegisteredAction(t *testing.T) {
	raw, err := os.ReadFile("../../conformance/recovery.json")
	if err != nil {
		t.Fatal(err)
	}
	var fixture struct {
		Original, Change, Later, DuringReview, Result db.Values
		Preview, Conflict, History                    []map[string]any
		Restore                                       []string
		Unrestorable                                  string
	}
	if err := json.Unmarshal(raw, &fixture); err != nil {
		t.Fatal(err)
	}
	var denied string
	tracking := history.NewTracking[recoveryCustomer]().Fields("address", "phone").WithoutValues("code").
		When(func(_ context.Context, record *recoveryCustomer) (bool, error) {
			return denied != "tracking" && (denied != "after" || record.Address == nil || *record.Address != fixture.Original["address"]), nil
		})
	update := actions.NewAction("update").
		AuthorizeUsing(func(ctx *filament.Context) error {
			return auth.Allow(denied != "action" && (denied != "proposedAction" || ctx.Get("address") != fixture.Original["address"]))
		}).
		Disabled(func(ctx *filament.Context) (bool, error) {
			return denied == "actionDisabled" || ctx.Get("address") == "Restricted", nil
		}).
		Hidden(func(ctx *filament.Context) (bool, error) {
			return denied == "actionHidden" || denied == "proposedHidden" && ctx.Get("address") == fixture.Original["address"], nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("address").MaxLength(func(*filament.Context) (int, error) {
				if denied == "validation" {
					return 4, nil
				}

				return 100, nil
			}),
			forms.NewTextInput("phone").Disabled(func(ctx *filament.Context) (bool, error) {
				return denied == "disabled" || denied == "proposedDisabled" && ctx.Get("address") == fixture.Original["address"], nil
			}).
				Type(func(*filament.Context) (forms.InputType, error) {
					if denied == "password" {
						return forms.InputTypePassword, nil
					}

					return forms.InputTypeText, nil
				}).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					if denied == "transform" {
						return "changed", nil
					}

					return value, nil
				}),
		}).Handler(func(ctx context.Context, customer *recoveryCustomer, input customerUpdate) (*recoveryCustomer, error) {
		if err := auth.Allow(denied != "handler"); err != nil {
			return nil, err
		}
		if denied == "muted" {
			ctx = event.Muted(ctx)
		}
		if denied == "overwrite" {
			input.Phone = "changed"
		}
		if denied == "silent" {
			if err := model.Update(event.Muted(ctx), customer, db.Values{"code": "changed"}); err != nil {
				return nil, err
			}
		}

		return customer, model.Update(ctx, customer, db.Values{"address": input.Address, "phone": input.Phone})
	})
	changeKey := actions.NewAction("changeKey").Schema([]filament.Component{forms.NewTextInput("id"), forms.NewTextInput("address")}).
		Handler(func(context.Context, *recoveryCustomer, db.Values) (bool, error) {
			t.Fatal("an action that edits the record key must not be available for recovery")

			return false, nil
		})
	customers := filament.NewResource[recoveryCustomer]().Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("id"),
		filament.NewAttribute("address").AuthorizeView(func(*filament.Context) error { return auth.Allow(denied != "read") }),
		filament.NewAttribute("phone").AuthorizeUpdate(func(ctx *filament.Context) error {
			return auth.Allow(denied != "update" && (denied != "proposedUpdate" || ctx.Get("address") != fixture.Original["address"]))
		}),
		filament.NewAttribute("code"),
		filament.NewAttribute("updated_at"),
	}).Actions(update, changeKey).ModifyQueryUsing(func(_ context.Context, query *model.Builder[recoveryCustomer]) *model.Builder[recoveryCustomer] {
		if denied == "scope" {
			return query.WhereEq("id", 2)
		}

		return query
	})
	subject := filament.NewSubject[recoveryCustomer]().ResolveUsing(func(*filament.Context) (*recoveryCustomer, error) {
		return &recoveryCustomer{ID: 1}, nil
	})
	source := history.Record(customers).RecoveryAction("update").AuthorizeUsing(func(*filament.Context, *recoveryCustomer) error { return auth.Allow(denied != "history") })
	panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Resources(customers).
		Pages(filament.NewPage("edit").Content([]filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{source}),
			schemas.NewTimeline().Key("readonly").Subject(subject).Sources([]filament.TimelineSource{history.Record(customers)}),
			schemas.NewTimeline().Key("key").Subject(subject).Sources([]filament.TimelineSource{history.Record(customers).RecoveryAction("changeKey")}),
		}))
	client := newClient(t, history.New().Observe(tracking), panel).ActingAs(&tenantMember{ID: 17})
	ctx := client.Context()
	fixture.Original["id"] = 1
	if err := db.Table("recovery_customers").Insert(ctx, fixture.Original); err != nil {
		t.Fatal(err)
	}
	edit := func(values db.Values) {
		t.Helper()
		client.Travel(time.Minute)
		if err := db.Transaction(ctx, func(ctx context.Context) error {
			customer, err := model.Query[recoveryCustomer]().LockForUpdate().Find(ctx, 1)
			if err != nil {
				return err
			}

			return model.Update(ctx, &customer, values)
		}); err != nil {
			t.Fatal(err)
		}
	}
	edit(fixture.Change)
	const path = "page.schema.0.props.sources.0."
	page := client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.canRecover", true).
		AssertPropMissing("page.schema.1.props.sources.0.entries.0.data.canRecover").
		AssertPropMissing("page.schema.2.props.sources.0.entries.0.data.canRecover")
	id, scope := page.Prop[string](path+"entries.0.id"), page.Prop[string](path+"props.scope")
	arguments := map[string]any{"id": id, "scope": scope}
	client.PostJSON(editPage, call("readonly", "history:previewRecovery", arguments, nil)).AssertNotFound()
	preview := func() *webtest.Response {
		return client.PostJSON(editPage, call("timeline", "history:previewRecovery", arguments, nil))
	}
	token := func(response *webtest.Response) string {
		return response.JSON[struct {
			Result struct {
				Token string `json:"token"`
			} `json:"result"`
		}]().Result.Token
	}
	restore := func(token string, fields ...string) *webtest.Response {
		input := map[string]any{"id": arguments["id"], "scope": arguments["scope"], "token": token, "restore": fields, "address": "Injected", "phone": "Forged"}
		return client.PostJSON(editPage, call("timeline", "history:recover", input, nil))
	}
	first := token(preview().AssertOK().AssertJSONPath("result.fields", fixture.Preview))
	arguments["scope"] = "another viewer"
	preview().AssertNotFound()
	restore(first, fixture.Restore...).AssertNotFound()
	arguments["scope"] = scope
	restore("", fixture.Restore...).AssertUnprocessable()
	restore(first, "code").AssertUnprocessable()
	restore(first, "phone").AssertUnprocessable()
	restore(first, "address", "address").AssertUnprocessable()
	for _, check := range []string{"scope", "history", "read", "update", "action", "actionDisabled", "actionHidden", "tracking", "disabled", "password"} {
		denied = check
		restore(first, fixture.Restore...).AssertNotFound()
	}
	denied = "handler"
	restore(first, fixture.Restore...).AssertForbidden()
	denied = "muted"
	restore(first, fixture.Restore...).AssertUnprocessable().AssertJSONPath("errors.recovery.0", fixture.Unrestorable)
	for _, check := range []string{"proposedAction", "proposedHidden", "proposedDisabled", "proposedUpdate", "validation", "transform", "after", "overwrite", "silent"} {
		denied = check
		restore(first, fixture.Restore...).AssertUnprocessable()
	}
	denied = ""
	tracking.WithoutValues("code", "address")
	restore(first, fixture.Restore...).AssertNotFound()
	tracking.WithoutValues("code")
	client.AssertDatabaseCount("filament_history", 1).AssertDatabaseHas("recovery_customers", fixture.Change)

	edit(fixture.Later)
	preview().AssertOK().AssertJSONPath("result.fields", fixture.Preview).AssertJSONPath("result.token", first)
	edit(fixture.DuringReview)
	next := token(restore(first, fixture.Restore...).AssertOK().AssertJSONPath("result.fields", fixture.Conflict))
	client.AssertDatabaseHas("recovery_customers", fixture.DuringReview)
	client.Travel(time.Minute)
	restore(next, fixture.Restore...).AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseHas("recovery_customers", fixture.Result).AssertDatabaseCount("filament_history", 4)
	client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.source", "recovery").AssertProp(path+"entries.0.data.group", id).
		AssertProp(path+"entries.0.data.performedBy.name", "17").AssertProp(path+"entries.0.data.requestedBy", nil).
		AssertProp(path+"entries.0.data.fields", fixture.History).AssertProp(path+"entries.3.id", id).AssertPropMissing(path + "entries.3.data.canRecover")
	restore(next, fixture.Restore...).AssertOK().AssertJSONPath("result.fields", []any{})

	client.Travel(time.Minute)
	if err := history.ReportChange(ctx, &recoveryCustomer{ID: 1}, db.Values{"address": "Restricted"}, fixture.Result); err != nil {
		t.Fatal(err)
	}
	arguments["id"] = client.Get(editPage).AssertOK().Prop[string](path + "entries.0.id")
	restore(token(preview().AssertOK()), "address").AssertUnprocessable()
	client.AssertDatabaseHas("recovery_customers", fixture.Result)

	// An explicit null can be restored. A missing baseline requires a choice.
	client.Travel(time.Minute)
	if err := history.ReportChange(ctx, &recoveryCustomer{ID: 1}, db.Values{"address": nil}, fixture.Later); err != nil {
		t.Fatal(err)
	}
	arguments["id"] = client.Get(editPage).AssertOK().Prop[string](path + "entries.0.id")
	missing := token(preview().AssertOK().AssertJSONPath("result.fields", []map[string]any{{
		"name": "address", "label": "Address", "previous": nil, "current": fixture.Result["address"], "conflict": true,
	}}))
	restore(missing, "address").AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseHas("recovery_customers", db.Values{"address": nil, "phone": fixture.Result["phone"]})
	preview().AssertOK().AssertJSONPath("result.fields", []any{})

	edit(db.Values{"address": "New address", "phone": "0000"})
	tracking.Fields("phone", "address", "updated_at")
	page = client.Get(editPage).AssertOK()
	arguments["id"], arguments["scope"] = page.Prop[string](path+"entries.0.id"), page.Prop[string](path+"props.scope")
	client.Travel(time.Minute)
	restore(token(preview().AssertOK()), "phone", "address").AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseHas("recovery_customers", db.Values{"address": nil, "phone": fixture.Result["phone"]})
	client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.fields.2.name", "updated_at")
}

type manualTimestampCustomer struct {
	ID        int64
	Address   string
	UpdatedAt *string
}

func (manualTimestampCustomer) TableName() string { return "recovery_customers" }

func TestRecoveryRejectsChangesToAnUpdatedAtColumnThatLaravelDoesNotMaintain(t *testing.T) {
	update := actions.NewAction("update").Schema([]filament.Component{forms.NewTextInput("address")}).
		Handler(func(ctx context.Context, customer *manualTimestampCustomer, input db.Values) (*manualTimestampCustomer, error) {
			input["updated_at"] = "2026-05-08 12:00:00"

			return customer, model.Update(ctx, customer, input)
		})
	customers := filament.NewResource[manualTimestampCustomer]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("address")}).Actions(update)
	customer := &manualTimestampCustomer{ID: 1, Address: "Saved"}
	subject := filament.NewSubject[manualTimestampCustomer]().ResolveUsing(func(*filament.Context) (*manualTimestampCustomer, error) { return customer, nil })
	timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{history.Record(customers).RecoveryAction("update")})
	panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Resources(customers).
		Pages(filament.NewPage("edit").Content([]filament.Component{timeline}))
	client := newClient(t, history.New().Observe(history.NewTracking[manualTimestampCustomer]().Fields("address")), panel).ActingAs(&tenantMember{ID: 17})
	ctx := client.Context()
	if err := db.Table("recovery_customers").Insert(ctx, db.Values{"id": 1, "address": "Saved", "phone": "01234", "code": "private"}); err != nil {
		t.Fatal(err)
	}
	if err := history.ReportChange(ctx, customer, db.Values{"address": "Before"}, db.Values{"address": "Saved"}); err != nil {
		t.Fatal(err)
	}
	const path = "page.schema.0.props.sources.0."
	page := client.Get(editPage).AssertOK()
	arguments := map[string]any{"id": page.Prop[string](path + "entries.0.id"), "scope": page.Prop[string](path + "props.scope")}
	preview := client.PostJSON(editPage, call("timeline", "history:previewRecovery", arguments, nil)).AssertOK()
	arguments["token"] = preview.JSON[map[string]any]()["result"].(map[string]any)["token"]
	arguments["restore"] = []string{"address"}
	client.PostJSON(editPage, call("timeline", "history:recover", arguments, nil)).AssertUnprocessable().AssertJSONPath("errors.recovery.0", "These values can no longer be restored.")
	client.AssertDatabaseHas("recovery_customers", db.Values{"address": "Saved", "updated_at": nil}).AssertDatabaseCount("filament_history", 1)
}

func TestRecoveryLocksTheHandlerReadAndCommitsOnlyWithItsHistoryEntry(t *testing.T) {
	var locks int
	var rollbackReport bool
	update := actions.NewAction("update").Schema([]filament.Component{forms.NewTextInput("title")}).
		Disabled(func(ctx *filament.Context) (bool, error) {
			parent, err := ctx.ParentSubject[persistedArticle]()

			return parent != nil || ctx.Get("title") == "Draft", err
		}).
		Handler(func(ctx context.Context, article *persistedArticle, input db.Values) (*persistedArticle, error) {
			if locks < 2 || !db.InTransaction(ctx) {
				t.Error("the registered handler needs a fresh locking read after the comparison")
			}
			if rollbackReport {
				rollback := errors.New("discard the report")
				err := db.Transaction(ctx, func(ctx context.Context) error {
					if err := history.ReportChange(ctx, article, db.Values{"title": article.Title}, input); err != nil {
						return err
					}

					return rollback
				})
				if !errors.Is(err, rollback) {
					return nil, err
				}
				ctx = event.Muted(ctx)
			}

			return article, model.Update(ctx, article, input)
		})
	articles := filament.NewResource[persistedArticle]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("title")}).Actions(update)
	source := history.Record(articles).RecoveryAction("update").AuthorizeUsing(func(ctx *filament.Context, article *persistedArticle) error {
		parent, err := ctx.ParentSubject[persistedArticle]()
		if err != nil {
			return err
		}

		return auth.Allow(parent != nil && parent.ID == article.ID && ctx.Get("title") == "Draft")
	})
	subject := filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &persistedArticle{ID: 1}, nil
	})
	form := forms.NewForm("editor").Schema([]filament.Component{
		forms.NewTextInput("title").Default("Draft"),
		schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{source}),
	})
	panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Resources(articles).
		Pages(filament.NewPage("edit").Content([]filament.Component{form}))
	client := newAppWithQueryListener(t, false, func(ctx context.Context, query db.ExecutedQuery) {
		sql := strings.ToLower(query.SQL)
		if db.InTransaction(ctx) && strings.Contains(sql, "persisted_articles") && (strings.Contains(sql, "for update") || query.Dialect == db.SQLite && strings.Contains(sql, "0 = 1")) {
			locks++
		}
	}, history.New().Observe(history.NewTracking[persistedArticle]().Fields("title")), panel).ActingAs(&tenantMember{ID: 17})
	ctx := client.Context()
	article := &persistedArticle{ID: 1, Title: "Saved"}
	if err := model.Create(event.Muted(ctx), article); err != nil {
		t.Fatal(err)
	}
	if err := history.ReportChange(ctx, article, db.Values{"title": "Original"}, db.Values{"title": "Saved"}); err != nil {
		t.Fatal(err)
	}
	const path = "page.schema.0.schema.1.props.sources.0."
	page := client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.canRecover", true)
	arguments := map[string]any{"id": page.Prop[string](path + "entries.0.id"), "scope": page.Prop[string](path + "props.scope")}
	state := map[string]any{"title": "Draft"}
	preview := client.PostJSON(editPage, call("editor.timeline", "history:previewRecovery", arguments, state)).AssertOK()
	arguments["token"] = preview.JSON[map[string]any]()["result"].(map[string]any)["token"]
	arguments["restore"] = []string{"title"}
	restore := func() *webtest.Response {
		locks = 0

		return client.PostJSON(editPage, call("editor.timeline", "history:recover", arguments, state))
	}
	rollbackReport = true
	restore().AssertUnprocessable()
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Saved"}).AssertDatabaseCount("filament_history", 1)
	rollbackReport = false
	if db.From(ctx).Dialect() == db.SQLite {
		if _, err := db.Exec(ctx, `create temp trigger reject_history before insert on filament_history begin select raise(abort, 'history unavailable'); end`); err != nil {
			t.Fatal(err)
		}
		restore().AssertServerError()
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Saved"}).AssertDatabaseCount("filament_history", 1)
		if _, err := db.Exec(ctx, `drop trigger reject_history`); err != nil {
			t.Fatal(err)
		}
	}
	restore().AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).AssertDatabaseCount("filament_history", 2)
}

func TestRecoveryRequiresDirectPermissionAtPreviewAndAgainWhenRunningTheLockedAction(t *testing.T) {
	var allowed, revokeOnSubmit bool
	var calls int
	update := func(ctx context.Context, article *persistedArticle, input db.Values) (*persistedArticle, error) {
		calls++

		return article, model.Update(ctx, article, input)
	}
	review := actions.NewApproval().AuthorizeRequestUsing(func(_ context.Context, article *persistedArticle, _ actions.ApprovalTarget) error {
		if allowed && article.Title == "Saved" {
			t.Error("direct recovery consulted the request policy")
		}

		return auth.Allow(false)
	})
	required := actions.NewAction("required").Schema([]filament.Component{forms.NewTextInput("title")}).RequiresApproval(actions.NewApproval()).Handler(update)
	direct := actions.NewAction("direct").RequiresReadIdentifier(true).
		Schema([]filament.Component{forms.NewTextInput("title").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			if revokeOnSubmit {
				allowed = false
			}

			return value, nil
		})}).
		RequiresApproval(review.AuthorizeDirectRunUsing(func(ctx context.Context, article *persistedArticle, target actions.ApprovalTarget) error {
			return auth.Allow(allowed && auth.ID(ctx) == "17" && article != nil && article.Title == "Saved" && target.Key == "1")
		})).Handler(update)
	articles := filament.NewResource[persistedArticle]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("title")}).
		ReadIdentifierUsing(func(_ context.Context, article *persistedArticle) (string, error) { return article.Title, nil }).
		Actions(required, direct)
	subject := filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &persistedArticle{ID: 1}, nil
	})
	panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Resources(articles).
		Pages(filament.NewPage("edit").Content([]filament.Component{
			schemas.NewTimeline().Key("required").Subject(subject).Sources([]filament.TimelineSource{history.Record(articles).RecoveryAction("required")}),
			schemas.NewTimeline().Key("direct").Subject(subject).Sources([]filament.TimelineSource{history.Record(articles).RecoveryAction("direct")}),
		}))
	client := newClient(t, history.New().Observe(history.NewTracking[persistedArticle]().Fields("title")), panel).ActingAs(&tenantMember{ID: 17})
	ctx := client.Context()
	article := &persistedArticle{ID: 1, Title: "Saved"}
	if err := model.Create(event.Muted(ctx), article); err != nil {
		t.Fatal(err)
	}
	if err := history.ReportChange(ctx, article, db.Values{"title": "Original"}, db.Values{"title": "Saved"}); err != nil {
		t.Fatal(err)
	}
	const path = "page.schema.1.props.sources.0."
	page := client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.sources.0.entries.0.data.canRecover").
		AssertPropMissing(path + "entries.0.data.canRecover")
	id := page.Prop[string](path + "entries.0.id")
	arguments := map[string]any{"id": id, "scope": page.Prop[string]("page.schema.0.props.sources.0.props.scope")}
	client.PostJSON(editPage, call("required", "history:previewRecovery", arguments, nil)).AssertNotFound()
	arguments["scope"] = page.Prop[string](path + "props.scope")
	preview := func() *webtest.Response {
		return client.PostJSON(editPage, call("direct", "history:previewRecovery", arguments, nil))
	}
	preview().AssertNotFound()
	allowed = true
	client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.canRecover", true)
	arguments["token"] = preview().AssertOK().JSON[map[string]any]()["result"].(map[string]any)["token"]
	arguments["restore"] = []string{"title"}
	restore := func() *webtest.Response {
		return client.PostJSON(editPage, call("direct", "history:recover", arguments, nil))
	}
	allowed = false
	restore().AssertNotFound()
	allowed, revokeOnSubmit = true, true
	restore().AssertForbidden()
	if calls != 0 {
		t.Fatalf("got %d calls without direct permission, want 0", calls)
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Saved"}).AssertDatabaseCount("filament_history", 1)

	allowed, revokeOnSubmit = true, false
	client.Travel(time.Minute)
	restore().AssertOK().AssertJSONPath("result", nil)
	if calls != 1 {
		t.Fatalf("got %d direct calls, want 1", calls)
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).AssertDatabaseCount("filament_history", 2).
		AssertDatabaseCount("filament_approval_rounds", 0)
	client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.source", "recovery").AssertProp(path+"entries.0.data.group", id).
		AssertProp(path+"entries.0.data.performedBy.name", "17").AssertProp(path+"entries.0.data.requestedBy", nil)
}

func TestRecoveryApprovalsStayInsideHistoryAndOnlyApplyReviewedChanges(t *testing.T) {
	for _, mode := range []string{"run", "apply"} {
		t.Run(mode, func(t *testing.T) {
			var denyHistory, denyWrite, denyDecision, denyRequest, mute bool
			var calls int
			approval := actions.NewApproval().AppliedByReviewer(mode == "apply").
				AuthorizeRequestUsing(func(ctx context.Context, _ *recoveryCustomer, target actions.ApprovalTarget) error {
					_, hasCode := target.Input["code"]

					return auth.Allow(!denyRequest && auth.ID(ctx) == "17" && target.Key == "1" && hasCode == (mode == "run"))
				}).
				AuthorizeDecisionUsing(func(ctx context.Context, _ *recoveryCustomer, _ actions.ApprovalTarget) error {
					return auth.Allow(!denyDecision && auth.ID(ctx) == "18")
				})
			update := actions.NewAction("update").RequiresApproval(approval).
				AuthorizeUsing(func(*filament.Context) error { return auth.Allow(!denyWrite) }).
				Schema([]filament.Component{forms.NewTextInput("address"), forms.NewTextInput("phone"), forms.NewTextInput("code")}).
				Handler(func(ctx context.Context, customer *recoveryCustomer, input db.Values) (*recoveryCustomer, error) {
					calls++
					if !db.InTransaction(ctx) || denyWrite {
						t.Error("recovery ran outside the authorized transaction")
					}
					if mute {
						ctx = event.Muted(ctx)
					}

					return customer, model.Update(ctx, customer, input)
				})
			customers := filament.NewResource[recoveryCustomer]().Attributes([]filament.ResourceAttribute{
				filament.NewAttribute("address"), filament.NewAttribute("phone"), filament.NewAttribute("code"),
			}).Actions(update)
			subject := filament.NewSubject[recoveryCustomer]().ResolveUsing(func(*filament.Context) (*recoveryCustomer, error) {
				return &recoveryCustomer{ID: 1}, nil
			})
			source := history.Record(customers).RecoveryAction("update").AuthorizeUsing(func(*filament.Context, *recoveryCustomer) error {
				return auth.Allow(!denyHistory)
			})
			timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{source, actions.ApprovalsForRecord(customers)})
			panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Resources(customers).
				Pages(filament.NewPage("edit").Content([]filament.Component{timeline}))
			tracking := history.NewTracking[recoveryCustomer]().Fields("address", "phone").WithoutValues("code")
			client := newClient(t, history.New().Observe(tracking), panel)
			requester, reviewer := client.ActingAs(&tenantMember{ID: 17}), client.ActingAs(&tenantMember{ID: 18})
			ctx := client.Context()
			customer := &recoveryCustomer{ID: 1, Address: new("Saved"), Phone: "01234", Code: "private"}
			if err := model.Create(event.Muted(ctx), customer); err != nil {
				t.Fatal(err)
			}
			if err := history.ReportChange(ctx, customer, db.Values{"address": "Original", "phone": "0000"}, db.Values{"address": "Saved", "phone": "01234"}); err != nil {
				t.Fatal(err)
			}
			const path = "page.schema.0.props.sources.0."
			page := requester.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.canRecover", true)
			id, scope := page.Prop[string](path+"entries.0.id"), page.Prop[string](path+"props.scope")
			reviewScope := reviewer.Get(editPage).AssertOK().AssertPropMissing(path + "entries.0.data.canRecover").Prop[string](path + "props.scope")
			post := func(as *laraveltest.Client, method string, arguments map[string]any) *webtest.Response {
				return as.PostJSON(editPage, call("timeline", method, arguments, nil))
			}
			token := func(response *webtest.Response) any {
				return response.AssertOK().JSON[map[string]any]()["result"].(map[string]any)["token"]
			}
			request := map[string]any{"scope": scope, "id": id}
			request["token"] = token(post(requester, "history:previewRecovery", request).AssertJSONPath("result.approval", "request"))
			request["restore"] = []string{"address"}
			denyRequest = true
			post(requester, "history:recover", request).AssertNotFound()
			denyRequest = false
			requestRound := func(fields ...string) string {
				t.Helper()
				request["restore"] = fields
				post(requester, "history:recover", request).AssertOK().AssertJSONPath("result.requested", true)
				row, err := db.Table("filament_approval_rounds").WhereNull("decision").First[struct{ ID, Snapshot string }](ctx)
				if err != nil {
					t.Fatal(err)
				}
				unselected := []string{"code", "private", "other"}
				if len(fields) == 1 {
					unselected = append(unselected, "phone", "01234", "0000")
				}
				for _, value := range unselected {
					if strings.Contains(row.Snapshot, `"`+value+`"`) {
						t.Fatalf("stored an unselected value in %s", row.Snapshot)
					}
				}

				return row.ID
			}
			decide := func(round, decision string) *webtest.Response {
				return post(reviewer, "history:decide", map[string]any{"id": round, "scope": reviewScope, "decision": decision})
			}
			focus := func(as *laraveltest.Client, round string) *webtest.Response {
				return post(as, "getTimeline", map[string]any{"focus": map[string]string{"source": "history", "id": round}}).AssertOK()
			}
			const entry = "result.sources.0.entries.0"
			for _, decision := range []string{"reject", "requestChanges"} {
				denyWrite = false
				round := requestRound("address")
				denyWrite = true
				decide(round, decision).AssertOK()
			}
			denyWrite = false
			round := requestRound("address")
			client.AssertDatabaseCount("filament_history", 1).AssertDatabaseHas("recovery_customers", db.Values{"address": "Saved"})
			post(reviewer, "approvals:decide", map[string]any{"id": round, "decision": "approve"}).AssertNotFound()
			post(requester, "approvals:run", map[string]any{"id": round}).AssertNotFound()
			reviewer.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.sources.1.entries.0")
			denyHistory = true
			decide(round, "approve").AssertNotFound()
			denyHistory = false
			denyDecision = true
			focus(reviewer, round).AssertJSONMissingPath(entry)
			decide(round, "approve").AssertNotFound()
			denyDecision = false
			tracking.WithoutValues("code", "address")
			focus(reviewer, round).AssertJSONMissingPath(entry)
			decide(round, "approve").AssertNotFound()
			tracking.WithoutValues("code")
			denyWrite = true
			pending := focus(reviewer, round).AssertJSONPath(entry+".data.canDecide", true).AssertJSONPath(entry+".data.recoveryOf", id)
			actor, actorID := requester, "17"
			confirm := map[string]any{"id": id, "approvalId": round, "scope": scope}
			if mode == "apply" {
				actor, actorID, confirm["scope"] = reviewer, "18", reviewScope
				pending.AssertJSONPath(entry+".data.canApply", false).AssertJSONPath(entry+".data.fields.0.suggested", "Original")
				decide(round, "approve").AssertConflict()
			} else {
				pending.AssertJSONPath(entry+".data.input.0.value", "Original")
				decide(round, "approve").AssertOK()
				focus(requester, round).AssertJSONPath(entry+".data.canRun", false)
			}
			post(actor, "history:previewRecovery", confirm).AssertNotFound()
			denyWrite = false
			if mode == "apply" {
				focus(actor, round).AssertJSONPath(entry+".data.canApply", true)
			} else {
				focus(actor, round).AssertJSONPath(entry+".data.canRun", true)
			}
			preview := post(actor, "history:previewRecovery", confirm).AssertOK().AssertJSONPath("result.approval", mode)
			preview.AssertJSONMissingPath("result.fields.1")
			confirm["token"], confirm["restore"] = token(preview), []string{"phone"}
			restore := func() *webtest.Response { return post(actor, "history:recover", confirm) }
			restore().AssertUnprocessable()
			confirm["restore"], confirm["address"] = []string{"address"}, "Injected"
			denyWrite = true
			restore().AssertNotFound()
			denyWrite = false
			edit := func(values db.Values) {
				t.Helper()
				if _, err := db.Table("recovery_customers").WhereEq("id", 1).Update(ctx, values); err != nil {
					t.Fatal(err)
				}
			}
			edit(db.Values{"code": "other"})
			code := "other"
			if mode == "run" {
				post(actor, "history:previewRecovery", confirm).AssertConflict()
				restore().AssertConflict()
				code = "private"
				edit(db.Values{"code": code})
			} else {
				edit(db.Values{"address": "Later"})
				confirm["token"] = token(restore().AssertOK().AssertJSONPath("result.fields.0.conflict", true))
				confirm["explanation"] = "Confirmed"
			}
			client.Travel(time.Minute)
			restore().AssertOK().AssertJSONPath("result", nil)
			restore().AssertConflict()
			if calls != 1 {
				t.Fatalf("got %d calls, want 1", calls)
			}
			client.AssertDatabaseHas("recovery_customers", db.Values{"address": "Original", "phone": "01234", "code": code}).
				AssertDatabaseCount("filament_history", 2).AssertDatabaseHas("filament_approval_rounds", db.Values{"id": round, "outcome": "success"})
			reversal := actor.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.source", "recovery").
				AssertProp(path+"entries.0.data.group", id).AssertProp(path+"entries.0.data.performedBy.name", actorID)
			if mode == "apply" {
				reversal.AssertProp(path+"entries.0.data.requestedBy.name", "17")
				client.AssertDatabaseHas("filament_approval_rounds", db.Values{"id": round, "reviewed": `{"address":"Original"}`, "explanation": "Confirmed"})
			} else {
				reversal.AssertProp(path+"entries.0.data.requestedBy", nil)
			}

			// A failed verification leaves the decision and outcome, not the unreported write.
			edit(db.Values{"address": "Saved"})
			mute = true
			round = requestRound("address", "phone")
			if mode == "run" {
				decide(round, "approve").AssertOK()
			}
			confirm["approvalId"] = round
			confirm["token"] = token(post(actor, "history:previewRecovery", confirm))
			if mode == "run" {
				restore().AssertConflict()
				confirm["restore"] = []string{"address", "phone"}
			} else {
				edit(db.Values{"phone": "05678"})
				confirm["token"] = token(restore().AssertOK().AssertJSONPath("result.fields.1.conflict", true))
			}
			restore().AssertUnprocessable()
			restore().AssertConflict()
			if mode == "apply" {
				client.AssertDatabaseHas("filament_approval_rounds", db.Values{"id": round, "reviewed": `{"address":"Original","phone":"05678"}`})
			}
			client.AssertDatabaseHas("recovery_customers", db.Values{"address": "Saved"}).AssertDatabaseCount("filament_history", 2).
				AssertDatabaseHas("filament_approval_rounds", db.Values{"id": round, "decision": "approved", "outcome": "failure"})
		})
	}
}

type recoveryTitlePolicy struct{ deny string }

func (p *recoveryTitlePolicy) Attribute() *filament.Attribute {
	return filament.NewAttribute("title").
		AuthorizeView(func(ctx *filament.Context) error {
			article, err := ctx.Subject[persistedArticle]()
			if err != nil {
				return err
			}

			return auth.Allow(article != nil && article.Owner == "team" && p.deny != "view" && (p.deny != "previousView" || ctx.Get("title") != "Original"))
		}).
		AuthorizeUpdate(func(ctx *filament.Context) error {
			article, err := ctx.Subject[persistedArticle]()
			if err != nil {
				return err
			}

			return auth.Allow(article != nil && article.Owner == "team" && p.deny != "update" && (p.deny != "previousUpdate" || ctx.Get("title") != "Original"))
		})
}

func TestRecoveryEnforcesInferredTablePoliciesOnPlainFieldsAndRejectsOtherSubjects(t *testing.T) {
	policy := &recoveryTitlePolicy{}
	var changeOther bool
	update := actions.NewAction("update").Schema([]filament.Component{forms.NewTextInput("title")}).
		Handler(func(ctx context.Context, article *persistedArticle, input db.Values) (*persistedArticle, error) {
			if err := model.Update(ctx, article, input); err != nil {
				return nil, err
			}
			if changeOther {
				other, err := model.Query[persistedArticle]().LockForUpdate().Find(ctx, 2)
				if err != nil {
					return nil, err
				}
				// Even catching the observer error must not allow either update to commit.
				if err := model.Update(ctx, &other, input); err == nil {
					t.Error("the history observer accepted a report for a different record")
				}
			}

			return article, nil
		})
	articles := filament.NewResource[persistedArticle]().Table(tables.NewTable().Columns(tables.NewTextColumnFromAttribute(policy))).Actions(update)
	subject := filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &persistedArticle{ID: 1}, nil
	})
	timeline := schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{history.Record(articles).RecoveryAction("update")})
	panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Resources(articles).
		Pages(filament.NewPage("edit").Content([]filament.Component{timeline}))
	tracking := history.NewTracking[persistedArticle]().Fields("title").When(func(_ context.Context, article *persistedArticle) (bool, error) {
		return article.ID != 2 || article.Title != "Original", nil
	})
	client := newClient(t, history.New().Observe(tracking), panel).ActingAs(&tenantMember{ID: 17})
	ctx := client.Context()
	article := &persistedArticle{ID: 1, Title: "Saved", Owner: "team"}
	if err := model.Create(event.Muted(ctx), article); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(event.Muted(ctx), &persistedArticle{ID: 2, Title: "Other"}); err != nil {
		t.Fatal(err)
	}
	if err := history.ReportChange(ctx, article, db.Values{"title": "Original"}, db.Values{"title": "Saved"}); err != nil {
		t.Fatal(err)
	}
	const path = "page.schema.0.props.sources.0."
	page := client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.canRecover", true)
	arguments := map[string]any{"id": page.Prop[string](path + "entries.0.id"), "scope": page.Prop[string](path + "props.scope")}
	preview := func() *webtest.Response {
		return client.PostJSON(editPage, call("timeline", "history:previewRecovery", arguments, nil))
	}
	arguments["token"] = preview().AssertOK().JSON[map[string]any]()["result"].(map[string]any)["token"]
	arguments["restore"] = []string{"title"}
	restore := func() *webtest.Response {
		return client.PostJSON(editPage, call("timeline", "history:recover", arguments, nil))
	}
	policy.deny = "view"
	client.Get(editPage).AssertOK().AssertPropMissing(path + "entries.0").AssertDontSee("Original")
	preview().AssertNotFound()
	restore().AssertNotFound()
	policy.deny = "update"
	client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.fields.0.before", "Original").AssertPropMissing(path + "entries.0.data.canRecover")
	preview().AssertNotFound()
	restore().AssertNotFound()
	for _, denial := range []string{"previousView", "previousUpdate"} {
		policy.deny = denial
		restore().AssertUnprocessable()
	}
	policy.deny = ""
	changeOther = true
	restore().AssertUnprocessable()
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": 1, "title": "Saved"}).
		AssertDatabaseHas("persisted_articles", db.Values{"id": 2, "title": "Other"}).AssertDatabaseCount("filament_history", 1)
	changeOther = false
	restore().AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": 1, "title": "Original"}).AssertDatabaseCount("filament_history", 2)
}
