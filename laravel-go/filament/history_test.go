package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"slices"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/realtime"
	"github.com/filamentphp/filament-laravel-go/schemas"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/db"
	"go.laravel.com/event"
	"go.laravel.com/model"
)

func TestHistoryRejectsUnknownColumnsBeforeAnyWrite(t *testing.T) {
	changes := history.New().Observe(history.NewTracking[persistedArticle]().Fields("titel"))
	if err := changes.Register(nil); err == nil || !strings.Contains(err.Error(), "titel") {
		t.Fatalf("expected an unknown column error, got %v", err)
	}
}

func TestHistoryKeepsOnlyCommittedTrackedChangesAndNeverStoresRedactedValues(t *testing.T) {
	tracking := history.NewTracking[persistedArticle]().Fields("title", "subtitle", "owner").WithoutValues("owner").
		When(func(_ context.Context, record *persistedArticle) (bool, error) { return record.Title != "Ignored", nil })
	changes := history.New().Observe(history.NewTracking[persistedArticle]()).Observe(tracking)
	if changes.GetTracking[persistedArticle]() != tracking || changes.GetTracking[project]() != nil ||
		!slices.Equal(tracking.GetFields(), []string{"title", "subtitle", "owner"}) || !slices.Equal(tracking.GetFieldsWithoutValues(), []string{"owner"}) {
		t.Fatal("the registry did not expose the latest tracking settings")
	}
	client := newClient(t, changes).Freeze()
	writtenAt := client.Now().UTC().Format("2006-01-02T15:04:05.000000Z")
	user := history.User(tenantMember{ID: 8})
	if user.Guard == nil || *user.Guard != "web" {
		t.Fatal("the default user guard is not web")
	}
	ctx := client.Context()
	article := &persistedArticle{Title: "First", Owner: "secret"}
	rollback := errors.New("rollback")
	err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, article); err != nil {
			return err
		}
		err := db.Transaction(ctx, func(ctx context.Context) error {
			if err := model.Update(ctx, article, db.Values{"subtitle": "discarded"}); err != nil {
				return err
			}
			if err := history.ReportChange(ctx, article, nil, db.Values{"title": "discarded"}); err != nil {
				return err
			}

			return rollback
		})
		if !errors.Is(err, rollback) {
			t.Fatalf("got %v, want an inner rollback", err)
		}
		err = history.NewChange("import").RequestedBy(&tenantMember{ID: 42}).RequestedByGuard("buyers").PerformedBy(history.Agent("assistant")).Run(ctx, func(ctx context.Context) error {
			if err := history.NewChange("sync").PerformedBy(user.WithGuard("staff")).Run(ctx, func(ctx context.Context) error {
				return model.Update(ctx, article, db.Values{"subtitle": "", "owner": "new secret"})
			}); err != nil {
				return err
			}
			if err := model.Update(event.Muted(ctx), article, db.Values{"title": "Manual"}); err != nil {
				return err
			}

			return history.ReportChange(ctx, article, db.Values{"title": "First"}, db.Values{"title": article.Title})
		})
		if err != nil {
			return err
		}
		if count, err := db.Table("filament_history").Count(ctx); err != nil || count != 0 {
			t.Fatalf("got %d entries before commit and error %v, want none", count, err)
		}

		client.Travel(time.Hour)
		if err := model.Delete(ctx, &persistedArticle{ID: article.ID}); err != nil {
			return err
		}

		return history.ReportChange(ctx, article, db.Values{"title": article.Title, "subtitle": article.Subtitle, "owner": article.Owner}, nil)
	})
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("filament_history", db.Values{"occurred_at": writtenAt})
	if err := model.Create(ctx, &persistedArticle{Title: "Ignored"}); err != nil {
		t.Fatal(err)
	}
	rows, err := db.Table("filament_history").OrderBy("id").Pluck[string](ctx, "payload")
	if err != nil || len(rows) != 4 || strings.Contains(strings.Join(rows, ""), "secret") {
		t.Fatalf("got %d entries and error %v, want four redacted changes", len(rows), err)
	}
	var entries []map[string]any
	if err := json.Unmarshal([]byte("["+strings.Join(rows, ",")+"]"), &entries); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, entries[0]["fields"], []map[string]any{{"name": "title", "after": "First"}, {"name": "subtitle", "after": nil}, {"name": "owner"}})
	assertJSONEqual(t, entries[1]["fields"], []map[string]any{{"name": "subtitle", "before": nil, "after": ""}, {"name": "owner"}})
	assertJSONEqual(t, entries[2]["fields"], []map[string]any{{"name": "title", "before": "First", "after": "Manual"}})
	assertJSONEqual(t, entries[3]["fields"], []map[string]any{{"name": "title", "before": "Manual"}, {"name": "subtitle", "before": ""}, {"name": "owner"}})
	if entries[0]["performedBy"] != nil || entries[3]["source"] != "model" || entries[3]["requestedBy"] != nil {
		t.Fatal("a change leaked into a different write")
	}
	requester := entries[2]["requestedBy"].(map[string]any)
	if requester["guard"] != "buyers" || requester["name"] != "42" || !strings.HasSuffix(requester["type"].(string), ".tenantMember") {
		t.Fatalf("unexpected requester: %v", requester)
	}
	assertJSONEqual(t, entries[1]["performedBy"], map[string]any{"kind": "user", "name": "8", "type": requester["type"], "guard": "staff"})
	assertJSONEqual(t, entries[2]["performedBy"], map[string]any{"kind": "agent", "name": "assistant", "type": nil, "guard": nil})
}

func TestHistoryOrdersTiesAcrossBatchesAndPagesAndRechecksAccessOnFocus(t *testing.T) {
	tracking := history.NewTracking[persistedArticle]().Fields("title", "owner")
	allowed, readable := true, true
	posts := filament.NewResource[persistedArticle]().
		AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) }).
		AuthorizeRecordUsing(func(_ context.Context, record *persistedArticle) error { return auth.Allow(record.Title != "Hidden") }).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("title").AuthorizeView(func(*filament.Context) error { return auth.Allow(readable) }),
			filament.NewAttribute("owner").Readable(false),
		})
	article := &persistedArticle{Title: "Original"}
	timeline := schemas.NewTimeline().Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return article, nil
	})).Sources([]filament.TimelineSource{history.Record(posts)})
	client := newClient(t, history.New().Observe(tracking), filament.NewPanel("admin").Resources(posts).Pages(filament.NewPage("edit").Content([]filament.Component{timeline})))
	ctx := client.Context()
	if err := model.Create(ctx, article); err != nil {
		t.Fatal(err)
	}
	client.Travel(time.Hour)
	for range 101 {
		if err := history.ReportChange(ctx, article, nil, db.Values{"owner": "private"}); err != nil {
			t.Fatal(err)
		}
	}
	for index := range 51 {
		if err := history.ReportChange(ctx, article, nil, db.Values{"title": strconv.Itoa(index)}); err != nil {
			t.Fatal(err)
		}
	}
	const path = "page.schema.0.props.sources.0."
	first := client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.fields.0.after", "0").AssertProp(path+"entries.49.data.fields.0.after", "49")
	if _, err := time.Parse("2006-01-02T15:04:05.000000Z", first.Prop[string](path+"entries.0.occurredAt")); err != nil {
		t.Fatal(err)
	}
	scope := first.Prop[string](path + "props.scope")
	cursor := first.Prop[string](path + "nextCursor")
	older := call("timeline", "getTimeline", map[string]any{"cursors": map[string]string{"history": cursor}}, nil)
	client.PostJSON(editPage, older).AssertOK().AssertJSONPath("result.sources.0.entries.0.data.fields.0.after", "50").
		AssertJSONPath("result.sources.0.entries.1.data.fields.0.after", "Original").AssertJSONPath("result.sources.0.nextCursor", nil)
	id := first.Prop[string](path + "entries.49.id")
	focus := call("timeline", "getTimeline", map[string]any{"focus": map[string]string{"source": "history", "id": id}}, nil)
	client.PostJSON(editPage, focus).AssertOK().AssertJSONPath("result.sources.0.entries.0.id", id).AssertJSONMissingPath("result.sources.0.entries.1")
	tracking.WithoutValues("title")
	redacted := client.Get(editPage).AssertOK().AssertProp(path+"entries.0.data.fields.0", map[string]any{"name": "title"})
	if scope == redacted.Prop[string](path+"props.scope") {
		t.Fatal("changing redaction did not invalidate the timeline scope")
	}
	readable = false
	client.PostJSON(editPage, focus).AssertOK().AssertJSONPath("result.sources.0.entries", []any{})
	readable, allowed = true, false
	client.PostJSON(editPage, older).AssertOK().AssertJSONPath("result.sources", []any{})
	allowed = true
	if _, err := db.Table("persisted_articles").WhereEq("id", article.ID).Update(ctx, db.Values{"title": "Hidden"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(editPage, focus).AssertOK().AssertJSONPath("result.sources", []any{})
}

func TestHistoryScopesTheSameSubjectToTheCurrentTenantAndViewer(t *testing.T) {
	var updates int
	update := actions.NewAction("update").Schema([]filament.Component{forms.NewTextInput("name")}).
		Handler(func(ctx context.Context, project *tenantProject, input db.Values) (*tenantProject, error) {
			updates++

			return project, model.Update(ctx, project, input)
		})
	projects := filament.NewResource[tenantProject]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).Actions(update)
	shared := filament.NewResource[tenantProject]().Slug("shared").ScopeToTenant(false).Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")}).Actions(update)
	subject := filament.NewSubject[tenantProject]().ResolveUsing(func(*filament.Context) (*tenantProject, error) { return &tenantProject{ID: 12}, nil })
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects, shared).
		Pages(filament.NewPage("projects").Content([]filament.Component{
			schemas.NewTimeline().Subject(subject).Sources([]filament.TimelineSource{history.Record(projects).RecoveryAction("update")}),
			schemas.NewTimeline().Key("shared").Subject(subject).Sources([]filament.TimelineSource{history.Record(shared).RecoveryAction("update")}),
		}))
	client := newClient(t, history.New().Observe(history.NewTracking[tenantProject]().Fields("name")), panel)
	cases := seedTenants(t, client)
	for _, project := range cases.Projects {
		project["name"] = "Original"
	}
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	project, err := model.Query[tenantProject]().LockForUpdate().Find(client.Context(), 12)
	if err != nil {
		t.Fatal(err)
	}
	if err := model.Update(client.Context(), &project, db.Values{"name": "South"}); err != nil {
		t.Fatal(err)
	}
	reader := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	north := reader.Get("/app/north/projects").AssertOK().AssertProp("page.schema.0.props.sources", []any{})
	south := reader.Get("/app/south/projects").AssertOK().AssertProp("page.schema.0.props.sources.0.entries.0.data.fields.0.after", "South")
	other := client.ActingAs(&tenantMember{ID: 8, Memberships: []int64{2}}).Get("/app/south/projects").AssertOK()
	const path = "page.schema.1.props.sources.0.props.scope"
	if south.Prop[string](path) == north.Prop[string](path) || south.Prop[string](path) == other.Prop[string](path) {
		t.Fatal("shared history reused the same scope across tenants or viewers")
	}
	const source = "page.schema.0.props.sources.0."
	arguments := map[string]any{"id": south.Prop[string](source + "entries.0.id"), "scope": south.Prop[string](source + "props.scope")}
	northMethods, southMethods := north.Prop[string]("page.methodsUrl"), south.Prop[string]("page.methodsUrl")
	preview := reader.PostJSON(southMethods, call("timeline", "history:previewRecovery", arguments, nil)).AssertOK().JSON[struct {
		Result struct {
			Token string `json:"token"`
		} `json:"result"`
	}]()
	if preview.Result.Token == "" {
		t.Fatal("the recovery preview did not return a token")
	}
	reader.PostJSON(northMethods, call("timeline", "history:previewRecovery", arguments, nil)).AssertNotFound()
	arguments["token"], arguments["restore"] = preview.Result.Token, []string{"name"}
	reader.PostJSON(northMethods, call("timeline", "history:recover", arguments, nil)).AssertNotFound()
	reader.PostJSON(northMethods, call("shared", "history:recover", arguments, nil)).AssertNotFound()
	reader.PostJSON(northMethods, call("shared", "history:previewRecovery", map[string]any{
		"id": arguments["id"], "scope": north.Prop[string](path),
	}, nil)).AssertOK().AssertJSONPath("result.fields.0.previous", "Original")
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "name": "South"}).AssertDatabaseCount("filament_history", 1)
	if updates != 0 {
		t.Fatalf("got %d registered updates before authorized recovery, want 0", updates)
	}
	reader.PostJSON(southMethods, call("timeline", "history:recover", arguments, nil)).AssertOK().AssertJSONPath("result", nil)
	client.AssertDatabaseCount("tenant_projects", len(cases.Projects)).AssertDatabaseCount("filament_history", 2)
	for _, project := range cases.Projects {
		client.AssertDatabaseHas("tenant_projects", project)
	}
	if updates != 1 {
		t.Fatalf("got %d registered updates after authorized recovery, want 1", updates)
	}
}

func TestHistoryAttributesAPanelFormSaveToTheSignedInUser(t *testing.T) {
	article := persistedArticle{Title: "First", Owner: "Ada"}
	form := forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).
		Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
			AfterSave(func(ctx *filament.Context) error {
				return model.Save(ctx, &persistedArticle{ID: article.ID, Title: "After save", Owner: "Ada"})
			})).
		Schema([]filament.Component{forms.NewTextInput("title")})
	panel := filament.NewPanel("admin").CanAccessPanel[tenantMember](true).Pages(filament.NewPage("edit").Content([]filament.Component{form}))
	client := newClient(t, history.New().Observe(history.NewTracking[persistedArticle]().Fields("title")), panel)
	ctx := client.Context()
	if err := model.Create(ctx, &article); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submit(client.ActingAs(&tenantMember{ID: 7}), map[string]any{"title": "Edited"}))
	outside := persistedArticle{ID: article.ID, Title: "Outside", Owner: "Ada"}
	if err := model.Save(ctx, &outside); err != nil {
		t.Fatal(err)
	}

	rows, err := db.Table("filament_history").OrderBy("id").Pluck[string](ctx, "payload")
	if err != nil || len(rows) != 4 {
		t.Fatalf("expected four entries, got %v (%v)", rows, err)
	}
	var panelSave map[string]any
	if err := json.Unmarshal([]byte(rows[1]), &panelSave); err != nil {
		t.Fatal(err)
	}
	actor, _ := panelSave["performedBy"].(map[string]any)
	if panelSave["source"] != "panel" || actor["kind"] != "user" || actor["name"] != "7" || actor["guard"] != "web" ||
		actor["type"] != "github.com/filamentphp/filament-laravel-go_test.tenantMember" {
		t.Fatalf("the panel save was not attributed to the signed-in user: %v", panelSave)
	}
	fields, _ := json.Marshal(panelSave["fields"])
	if string(fields) != `[{"after":"Edited","before":"First","name":"title"}]` {
		t.Fatalf("unexpected panel save fields %s", fields)
	}
	for _, row := range rows[2:] {
		var other map[string]any
		if err := json.Unmarshal([]byte(row), &other); err != nil {
			t.Fatal(err)
		}
		if other["source"] != "model" || other["performedBy"] != nil {
			t.Fatalf("a write after the panel save was attributed: %v", other)
		}
	}
}

// storedHistoryBroadcast records each signal's first channel with the history entries stored when it was sent.
type storedHistoryBroadcast struct{ signals *[][2]string }

func (s storedHistoryBroadcast) Publish(ctx context.Context, message broadcast.Message) error {
	count, err := db.Table("filament_history").Count(ctx)
	if err != nil {
		return err
	}
	*s.signals = append(*s.signals, [2]string{message.Channels[0].String(), strconv.Itoa(count)})

	return nil
}

func TestLiveHistorySignalsOnlyAfterItsEntryIsStoredAndRechecksTheViewerOnEveryJoin(t *testing.T) {
	configureReverb(t)
	allowed := true
	posts := filament.NewResource[persistedArticle]().Attributes([]filament.ResourceAttribute{filament.NewAttribute("title")})
	article := &persistedArticle{Title: "Original"}
	timeline := schemas.NewTimeline().Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return article, nil
	})).Sources([]filament.TimelineSource{history.Record(posts).Realtime(true).AuthorizeUsing(func(*filament.Context, *persistedArticle) error {
		return auth.Allow(allowed)
	})})
	// The model's own signal is queued first, so only the history signal can follow the stored entry.
	client := newClient(t, realtime.New().Observe[persistedArticle](), history.New().Observe(history.NewTracking[persistedArticle]().Fields("title")),
		filament.NewPanel("admin").Resources(posts).Pages(filament.NewPage("edit").Content([]filament.Component{timeline})))
	ctx := client.Context()
	if err := model.Create(event.Muted(ctx), article); err != nil {
		t.Fatal(err)
	}
	reader := client.ActingAs(&subjectUser{ID: "one"})
	subscription := reader.Get(editPage).AssertOK().Prop[map[string]string]("page.schema.0.props.sources.0.props.realtime")
	grant, err := broadcast.From(ctx).Authorize("12.34", broadcast.Private(strings.TrimPrefix(subscription["channel"], "private-")), nil)
	if err != nil {
		t.Fatal(err)
	}
	join := call("timeline", "history:authorizeRealtime", map[string]any{"scope": subscription["scope"], "socketId": "12.34"}, nil)
	reader.PostJSON(editPage, join).AssertOK().AssertJSONPath("result.auth", grant.Auth)

	var signals [][2]string
	broadcast.From(ctx).Fake(storedHistoryBroadcast{&signals})
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		return model.Update(ctx, article, db.Values{"title": "Final"})
	}); err != nil {
		t.Fatal(err)
	}
	if len(signals) == 0 || signals[len(signals)-1] != [2]string{subscription["channel"], "1"} {
		t.Fatalf("got signals %v, want the last on the record's channel after its entry", signals)
	}
	// A manual report has no model event to signal it.
	signals = nil
	if err := history.ReportChange(ctx, article, db.Values{"title": "Final"}, db.Values{"title": "Imported"}); err != nil {
		t.Fatal(err)
	}
	if diff := gocmp.Diff([][2]string{{subscription["channel"], "2"}}, signals); diff != "" {
		t.Fatalf("manual report signals (-want +got):\n%s", diff)
	}

	client.ActingAs(&subjectUser{ID: "two"}).PostJSON(editPage, join).AssertNotFound()
	allowed = false
	reader.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.sources.0")
	reader.PostJSON(editPage, call("timeline", "history:authorizeRealtime", map[string]any{"scope": "any", "socketId": "12.34"}, nil)).AssertNotFound()
}
