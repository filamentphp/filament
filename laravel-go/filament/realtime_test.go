package filament_test

import (
	"context"
	"errors"
	"slices"
	"strconv"
	"strings"
	"testing"
	"testing/fstest"
	"uuid"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/broadcast"
	"go.laravel.com/broadcasttest"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/event"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/realtime"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
)

func TestRecordChangesOnlySignalAfterTheOuterCommit(t *testing.T) {
	client := newClient(t, realtime.New().Observe[persistedArticle]().Observe[persistedArticle]())
	broadcasts := broadcasttest.New(client)
	article := persistedArticle{Title: "Original", Owner: "Private"}
	rollback := errors.New("rollback")
	err := db.Transaction(client.Context(), func(ctx context.Context) error {
		if err := model.Create(ctx, &article); err != nil {
			return err
		}
		if err := db.Transaction(ctx, func(ctx context.Context) error {
			return model.Update(ctx, &article, db.Values{"title": "Committed"})
		}); err != nil {
			return err
		}
		if err := db.Transaction(ctx, func(ctx context.Context) error {
			if err := model.Delete(ctx, &article); err != nil {
				return err
			}

			return rollback
		}); !errors.Is(err, rollback) {
			t.Fatalf("inner rollback: %v", err)
		}
		if err := model.Update(event.Muted(ctx), &article, db.Values{"title": "Manual"}); err != nil {
			return err
		}
		if err := realtime.BroadcastChange(ctx, article); err != nil {
			return err
		}
		broadcasts.AssertNothingBroadcasted()

		return nil
	})
	if err != nil {
		t.Fatal(err)
	}

	err = db.Transaction(client.Context(), func(ctx context.Context) error {
		if err := db.Transaction(ctx, func(ctx context.Context) error {
			return model.Update(ctx, &article, db.Values{"title": "Rolled back"})
		}); err != nil {
			return err
		}
		if err := realtime.BroadcastChange(ctx, &article); err != nil {
			return err
		}

		return rollback
	})
	if !errors.Is(err, rollback) {
		t.Fatalf("outer rollback: %v", err)
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Manual"})
	if err := model.Delete(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	messages := broadcasts.Broadcasts()
	if len(messages) != 4 {
		t.Fatalf("got %d signals, want one per create, update, manual change and delete", len(messages))
	}
	for _, message := range messages {
		if message.Queued || message.Name != "filament.subject.changed" || string(message.Data) != "{}" || len(message.Channels) != 1 ||
			message.Channels[0] != messages[0].Channels[0] || !strings.HasPrefix(message.Channels[0].String(), "private-filament.subject.") {
			t.Fatalf("unexpected signal: %+v", message)
		}
	}
}

func TestRealtimeResourceListsShareCommittedSignalsAndRecheckAccess(t *testing.T) {
	configureReverb(t)
	allowed := true
	projects := filament.NewResource[project]().AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) }).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true)).DefaultSort("name").Paginated(1).Realtime(true)).
		Lists(map[string]*filament.RecordList{
			"open":   filament.NewRecordList().Where("status", "open"),
			"closed": filament.NewRecordList().Where("status", "closed"),
		})
	page := filament.NewPage("edit").Content(filament.NewSchema(
		projects.GetTableForList("open").Key("open"), projects.GetTableForList("closed").Key("closed"),
	))
	client := newClient(t, realtime.New().Observe[project](), filament.NewPanel("admin").Resources(projects).Pages(page))
	ctx := client.Context()
	oak := project{Name: "Oak", Status: "open"}
	for _, record := range []*project{&oak, {Name: "Ash", Status: "open"}} {
		if err := model.Create(event.Muted(ctx), record); err != nil {
			t.Fatal(err)
		}
	}
	reader := client.ActingAs(&subjectUser{ID: "one"})
	response := reader.Get(editPage).AssertOK().AssertProp("page.schema.0.props.total", 2).AssertProp("page.schema.1.props.total", 0)
	open := response.Prop[map[string]string]("page.schema.0.realtime")
	closed := response.Prop[map[string]string]("page.schema.1.realtime")
	if open["channel"] != closed["channel"] {
		t.Fatal("the same resource's lists should share a channel")
	}
	broadcasts := broadcasttest.New(client)
	rollback := errors.New("rollback")
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, &project{Name: "Discarded"}); err != nil {
			return err
		}

		return rollback
	}); !errors.Is(err, rollback) {
		t.Fatal(err)
	}
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Update(ctx, &oak, db.Values{"status": "closed"}); err != nil {
			return err
		}
		broadcasts.AssertNothingBroadcasted()

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	arguments := map[string]any{"scope": open["scope"], "socketId": "12.34"}
	reader.PostJSON(methodsURL, call("open", "filament:refreshSubject", arguments, nil)).AssertOK().
		AssertJSONPath("result.props.total", 1).AssertJSONPath("result.props.records.0.cells.0.props.state", "Ash")
	reader.PostJSON(methodsURL, call("closed", "filament:refreshSubject", map[string]any{"scope": closed["scope"]}, nil)).AssertOK().
		AssertJSONPath("result.props.total", 1).AssertJSONPath("result.props.records.0.cells.0.props.state", "Oak")
	alder := project{Name: "Alder", Status: "open"}
	if err := model.Create(ctx, &alder); err != nil {
		t.Fatal(err)
	}
	if err := model.Delete(ctx, &alder); err != nil {
		t.Fatal(err)
	}
	messages := broadcasts.Broadcasts()
	if len(messages) != 3 {
		t.Fatalf("got %d signals, want three", len(messages))
	}
	for _, message := range messages {
		if message.Queued || message.Name != "filament.subject.changed" || string(message.Data) != "{}" || len(message.Channels) != 2 || message.Channels[1].String() != open["channel"] {
			t.Fatalf("unexpected signal: %+v", message)
		}
	}
	reader.PostJSON(methodsURL, call("open", "filament:authorizeRealtime", arguments, nil)).AssertOK()
	allowed = false
	for _, method := range []string{"filament:authorizeRealtime", "filament:refreshSubject", "getRecords"} {
		reader.PostJSON(methodsURL, call("open", method, arguments, nil)).AssertForbidden()
	}
}

func TestRealtimeListChangesReachOnlyCurrentAndPreviousTenantsAndSharedResources(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).Realtime(true)
	projects := filament.NewResource[tenantProject]().Table(table)
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Table(table)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(projects, shared).
		Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable(), shared.GetTable())))
	client := newClient(t, panel, realtime.New().Observe[tenantProject]())
	cases := seedTenants(t, client)
	ctx := client.Context()
	if err := db.Table("tenant_projects").Insert(ctx, cases.Projects...); err != nil {
		t.Fatal(err)
	}
	reader := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	first := reader.Get("/app/1/projects").AssertOK()
	north := first.Prop[string]("page.schema.0.realtime.channel")
	catalogue := first.Prop[string]("page.schema.1.realtime.channel")
	second := reader.Get("/app/2/projects").AssertOK().AssertProp("page.schema.1.realtime.channel", catalogue)
	south := second.Prop[string]("page.schema.0.realtime.channel")
	if north == south || north == catalogue || south == catalogue {
		t.Fatal("tenant lists and shared lists must have different channels")
	}
	broadcasts := broadcasttest.New(client)
	record, err := model.Find[tenantProject](ctx, 11)
	if err != nil {
		t.Fatal(err)
	}
	if err := realtime.BroadcastChange(ctx, &record); err != nil {
		t.Fatal(err)
	}
	if err := model.Update(ctx, &record, db.Values{"organization_id": 2}); err != nil {
		t.Fatal(err)
	}
	if err := model.Delete(ctx, &record); err != nil {
		t.Fatal(err)
	}
	messages := broadcasts.Broadcasts()
	if len(messages) != 3 {
		t.Fatalf("got %d signals, want three", len(messages))
	}
	for index, destinations := range [][]string{{north, catalogue}, {north, south, catalogue}, {south, catalogue}} {
		channels := messages[index].Channels
		if len(channels) != len(destinations)+1 {
			t.Fatalf("unexpected destinations: %v", channels)
		}
		for _, destination := range destinations {
			if !slices.ContainsFunc(channels, func(channel broadcast.Channel) bool { return channel.String() == destination }) {
				t.Fatalf("missing %s from %v", destination, channels)
			}
		}
	}
}

func TestRealtimeListsNeverFallBackToSharedSignalsForIndirectOwnership(t *testing.T) {
	projects := filament.NewResource[tenantProject]().TenantOwnershipRelationshipName("organizations").
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).Realtime(true))
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(projects).
		Pages(filament.NewPage("projects").Content(filament.NewSchema(projects.GetTable())))
	client := newClient(t, panel, realtime.New().Observe[tenantProject]())
	seedTenants(t, client)
	client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}}).Get("/app/1/projects").
		AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "direct tenant relationship")
	})
	broadcasts := broadcasttest.New(client)
	if err := realtime.BroadcastChange(client.Context(), tenantProject{ID: 11}); err != nil {
		t.Fatal(err)
	}
	if messages := broadcasts.Broadcasts(); len(messages) != 1 || len(messages[0].Channels) != 1 {
		t.Fatalf("expected only the record signal, got %+v", messages)
	}
}

func TestRecordChangesCaptureAnEmbeddedIDBeforeCommit(t *testing.T) {
	type ArticleKey struct{ ID int64 }
	type article struct {
		*ArticleKey
		Title string
	}
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{realtime.New().Observe[article]()},
		Drivers:  []db.Driver{sqlite.Driver},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": "sqlite::memory:"}))
	broadcasts := broadcasttest.New(client)
	ctx := client.Context()
	if _, err := db.Exec(ctx, "create table articles (id integer primary key, title text)"); err != nil {
		t.Fatal(err)
	}
	record := article{ArticleKey: &ArticleKey{ID: 7}, Title: "Original"}
	if err := model.Create(ctx, &record); err != nil {
		t.Fatal(err)
	}
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Update(ctx, &record, db.Values{"title": "Changed"}); err != nil {
			return err
		}
		record.ID = 8

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	messages := broadcasts.Broadcasts()
	if len(messages) != 2 || messages[0].Channels[0] != messages[1].Channels[0] {
		t.Fatal("expected the update to signal the original article")
	}
}

func TestRealtimeRefreshesAnAPIResponseUntilItsSubjectKeyChanges(t *testing.T) {
	type shipment struct{ ID, Status string }
	current := shipment{ID: "7", Status: "In transit"}
	allowed := true
	status := schemas.NewText(func(ctx *filament.Context) (string, error) {
		item, err := ctx.Subject[shipment]()
		if err != nil {
			return "", err
		}

		return item.Status, nil
	}).Key("status").Subject(filament.NewSubject[shipment]().ResolveUsing(func(*filament.Context) (*shipment, error) {
		item := current

		return &item, auth.Allow(allowed)
	})).SubjectKey("unused").SubjectKey(func(ctx *filament.Context) (string, error) {
		item, err := ctx.Subject[shipment]()
		if err != nil {
			return "", err
		}

		return "shipments.42." + item.ID, nil
	}).Realtime(true)
	page := filament.NewPage("edit").Content([]filament.Component{status})
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{realtime.New(), filament.NewPanel("admin").Middleware(inertia.Middleware{}).Pages(page)},
		Views:    fstest.MapFS{"app.html": {Data: []byte(rootView)}},
	}, laraveltest.Env(map[string]string{"DATABASE_URL": ""}))
	reader := client.ActingAs(&subjectUser{ID: "one"})
	subscription := reader.Get(editPage).AssertOK().AssertProp("page.schema.0.props.content", "In transit").
		Prop[map[string]string]("page.schema.0.realtime")
	if strings.Contains(subscription["channel"], "shipments.42.7") {
		t.Fatal("the channel exposed the subject key")
	}

	current.Status = "Delivered"
	broadcasts := broadcasttest.New(client)
	if err := realtime.BroadcastChange(client.Context(), "shipments.42.7"); err != nil {
		t.Fatal(err)
	}
	if messages := broadcasts.Broadcasts(); len(messages) != 1 || messages[0].Channels[0].String() != subscription["channel"] {
		t.Fatalf("expected a signal on the shipment channel, got %+v", messages)
	}

	read := call("status", "filament:refreshSubject", map[string]any{"scope": subscription["scope"]}, nil)
	reader.PostJSON(editPage, read).AssertOK().AssertJSONPath("result.props.content", "Delivered")
	allowed = false
	reader.PostJSON(editPage, read).AssertForbidden()
	allowed, current.ID = true, "8"
	reader.PostJSON(editPage, read).AssertNotFound()
}

func TestRealtimeBroadcastsAnExplicitKeyOnlyAfterCommit(t *testing.T) {
	client := newClient(t, realtime.New())
	broadcasts := broadcasttest.New(client)
	rollback := errors.New("rollback")
	err := db.Transaction(client.Context(), func(ctx context.Context) error {
		if err := realtime.BroadcastChange(ctx, "shipments.42.8"); err != nil {
			return err
		}

		return rollback
	})
	if !errors.Is(err, rollback) {
		t.Fatal(err)
	}

	if err := db.Transaction(client.Context(), func(ctx context.Context) error {
		if err := realtime.BroadcastChange(ctx, "shipments.42.7"); err != nil {
			return err
		}
		broadcasts.AssertNothingBroadcasted()

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if messages := broadcasts.Broadcasts(); len(messages) != 1 || messages[0].Name != "filament.subject.changed" {
		t.Fatalf("expected only the committed shipment signal, got %+v", messages)
	}
}

func TestRealtimeRequiresAResolvedSubjectOrANonblankSubjectKey(t *testing.T) {
	page := filament.NewPage("edit").Content([]filament.Component{
		schemas.NewText("Missing").Key("status").Subject(filament.NewSubject[persistedArticle]()).Realtime(true),
	})
	client := newClient(t, realtime.New(), filament.NewPanel("admin").Pages(page))
	client.ActingAs(&subjectUser{ID: "one"}).Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "an existing model or an explicit subject key")
	})
	if err := realtime.BroadcastChange(client.Context(), " \t"); err == nil {
		t.Fatal("expected a blank subject key to be rejected")
	}
}

func TestRecordChannelsMatchGeneratedUUIDsForReadsAndWrites(t *testing.T) {
	type document struct {
		ID    uuid.UUID
		Title string
	}
	article := document{Title: "Original"}
	subject := filament.NewSubject[document]().ResolveUsing(func(ctx *filament.Context) (*document, error) {
		record, err := model.Find[document](ctx, article.ID)

		return &record, err
	})
	page := filament.NewPage("edit").Content([]filament.Component{
		schemas.NewText("Summary").Key("summary").Subject(subject).SubjectKey("documents").WithoutSubjectKey().Realtime(true),
		schemas.NewText("All").Key("all").SubjectKey("documents").Subject(subject).Realtime(true),
	})
	client := newClient(t, realtime.New().Observe[document](), filament.NewPanel("admin").Pages(page))
	ctx := client.Context()
	if _, err := db.Exec(ctx, "create temporary table documents (id varchar(36) primary key, title text)"); err != nil {
		t.Fatal(err)
	}
	broadcasts := broadcasttest.New(client)
	if err := model.Create(ctx, &article); err != nil {
		t.Fatal(err)
	}
	if err := realtime.BroadcastChange(ctx, article); err != nil {
		t.Fatal(err)
	}
	if err := realtime.BroadcastChange(ctx, "documents"); err != nil {
		t.Fatal(err)
	}
	reader := client.ActingAs(&subjectUser{ID: "one"})
	response := reader.Get(editPage).AssertOK()
	channel := response.Prop[string]("page.schema.0.realtime.channel")
	all := response.Prop[string]("page.schema.1.realtime.channel")
	messages := broadcasts.Broadcasts()
	if len(messages) != 3 || messages[0].Channels[0].String() != channel || messages[1].Channels[0].String() != channel {
		t.Fatal("expected the create and manual signals on the viewer's channel")
	}
	if all == channel || messages[2].Channels[0].String() != all {
		t.Fatal("expected an explicit subject key to replace model identity")
	}
}

func TestRecordChannelsSeparateModelsAndConnectionsWithTheSameKey(t *testing.T) {
	main := config.Connection{URL: "sqlite:" + t.TempDir() + "/main.sqlite"}
	client := laraveltest.New(t, laravel.Options{
		Packages: []laravel.Package{realtime.New().Observe[persistedArticle]().Observe[persistedNote]()},
		Drivers:  []db.Driver{sqlite.Driver},
		Configure: func(configuration *config.Config, _ *config.Env) {
			configuration.Database = config.Database{
				Default:     "main",
				Connections: map[string]config.Connection{"main": main, "second": {URL: "sqlite::memory:"}},
			}
		},
	})
	broadcasts := broadcasttest.New(client)
	ctx := client.Context()
	article := persistedArticle{ID: 7}
	for _, connection := range []context.Context{ctx, db.Connection(ctx, "second")} {
		if _, err := db.Exec(connection, "create table persisted_articles (id integer primary key, title text, subtitle text, owner text)"); err != nil {
			t.Fatal(err)
		}
	}
	rollback := errors.New("rollback")
	err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, &article); err != nil {
			return err
		}
		if err := realtime.BroadcastChange(ctx, article); err != nil {
			return err
		}
		if err := db.Transaction(db.Connection(ctx, "second"), func(ctx context.Context) error {
			if err := model.Create(ctx, &persistedArticle{ID: article.ID}); err != nil {
				return err
			}
			broadcasts.AssertNothingBroadcasted()

			return realtime.BroadcastChange(ctx, article)
		}); err != nil {
			return err
		}
		if got := len(broadcasts.Broadcasts()); got != 2 {
			t.Fatalf("got %d signals, want only the second connection's 2", got)
		}

		return rollback
	})
	if !errors.Is(err, rollback) {
		t.Fatal(err)
	}
	messages := broadcasts.Broadcasts()
	if len(messages) != 2 || messages[0].Channels[0] != messages[1].Channels[0] {
		t.Fatal("expected only the committed create and manual signal on the same channel")
	}
	if err := realtime.BroadcastChange(ctx, article); err != nil {
		t.Fatal(err)
	}
	if err := realtime.BroadcastChange(db.Connection(ctx, "main"), article); err != nil {
		t.Fatal(err)
	}
	messages = broadcasts.Broadcasts()
	if messages[2].Channels[0] != messages[3].Channels[0] {
		t.Fatal("expected the default database and its named connection to share a channel")
	}
	if err := realtime.BroadcastChange(ctx, persistedNote{ID: 7}); err != nil {
		t.Fatal(err)
	}
	if err := realtime.BroadcastChange(ctx, persistedDetails{ID: 7}); err == nil {
		t.Fatal("expected an error for an unobserved model")
	}
	if err := realtime.BroadcastChange(ctx, persistedArticle{}); err == nil {
		t.Fatal("expected an error for an unsaved model")
	}
	for _, connection := range []context.Context{ctx, db.Connection(ctx, "second")} {
		if err := realtime.BroadcastChange(connection, "7"); err != nil {
			t.Fatal(err)
		}
	}
	channels := map[broadcast.Channel]bool{}
	for _, message := range broadcasts.Broadcasts() {
		channels[message.Channels[0]] = true
	}
	if len(channels) != 4 {
		t.Fatalf("got %d channels, want 3 model channels and one application-wide subject key", len(channels))
	}
}

func TestRuntimeDatabasesNeedExplicitSubjectKeys(t *testing.T) {
	client := newClient(t, realtime.New().Observe[persistedArticle]())
	broadcasts := broadcasttest.New(client)
	connection, err := db.Open(db.Config{URL: "sqlite::memory:"}, sqlite.Driver)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := connection.Close(); err != nil {
			t.Error(err)
		}
	})

	ctx := connection.Context(client.Context())
	if err := realtime.BroadcastChange(ctx, persistedArticle{ID: 7}); err == nil {
		t.Fatal("expected an error instead of signaling the default database")
	}
	broadcasts.AssertNothingBroadcasted()
	if err := realtime.BroadcastChange(ctx, "customer.42.articles.7"); err != nil {
		t.Fatal(err)
	}
}

type offlineBroadcast struct{ failure error }

func (o offlineBroadcast) Publish(context.Context, broadcast.Message) error { return o.failure }

func TestARecordSignalFailureIsReportedWithoutFailingTheSave(t *testing.T) {
	client := newClient(t, realtime.New().Observe[persistedArticle]())
	failure := errors.New("offline")
	broadcast.From(client.Context()).Fake(offlineBroadcast{failure})
	if err := db.Transaction(client.Context(), func(ctx context.Context) error {
		return model.Create(ctx, &persistedArticle{Title: "Committed"})
	}); err != nil {
		t.Fatal(err)
	}
	client.AssertReported(failure).AssertDatabaseHas("persisted_articles", db.Values{"title": "Committed"})
}

func configureReverb(t *testing.T) {
	t.Helper()
	t.Setenv("BROADCAST_CONNECTION", "reverb")
	t.Setenv("REVERB_APP_ID", "test")
	t.Setenv("REVERB_APP_KEY", "test-key")
	t.Setenv("REVERB_APP_SECRET", "test-secret")
}

func TestFormJoinsAndRefreshesRecheckTheProtectedRecordAndScope(t *testing.T) {
	configureReverb(t)
	article := persistedArticle{Title: "Original"}
	allowed, enabled := true, true
	editor := forms.NewForm("editor").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)

		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error {
		return auth.Allow(allowed)
	})).ProtectAgainstConflicts(true).Realtime(false).Realtime(func(*filament.Context) (bool, error) {
		return enabled, nil
	}).Schema(filament.NewSchema(forms.NewTextInput("title")))
	page := filament.NewPage("edit").Content(filament.NewSchema(editor))
	client := newClient(t, realtime.New().Observe[persistedArticle](), filament.NewPanel("admin").Pages(page))
	broadcasts := broadcasttest.New(client)
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	reader := client.ActingAs(&subjectUser{ID: "one"})
	form := reader.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.realtime")
	updates := form.Prop[map[string]string]("page.schema.0.props.realtime")
	channel := broadcasts.Broadcasts()[0].Channels[0]
	grant, err := broadcast.From(client.Context()).Authorize("12.34", channel, nil)
	if err != nil {
		t.Fatal(err)
	}
	arguments := map[string]any{"scope": updates["scope"], "socketId": "12.34"}
	join := call("editor", "filament:authorizeForm", arguments, nil)
	read := call("editor", "filament:refreshForm", arguments, form.Prop[map[string]any]("page.schema.0.props.state"))
	read["editBaseline"] = form.Prop[string]("page.schema.0.props.editBaseline")
	reader.PostJSON(editPage, join).AssertOK().AssertJSONPath("result.auth", grant.Auth)
	if err := model.Update(client.Context(), &article, db.Values{"title": "Current"}); err != nil {
		t.Fatal(err)
	}
	reader.PostJSON(editPage, read).AssertOK().AssertJSONPath("state.title", "Current")
	for _, request := range []map[string]any{join, read} {
		client.ActingAs(&subjectUser{ID: "two"}).PostJSON(editPage, request).AssertNotFound()
		reader = client.ActingAs(&subjectUser{ID: "one"})
		enabled = false
		reader.PostJSON(editPage, request).AssertNotFound()
		enabled, allowed = true, false
		reader.PostJSON(editPage, request).AssertForbidden()
		allowed = true
	}
}

func TestRecordJoinsAndRefreshesRecheckAccessAndTheOriginalScope(t *testing.T) {
	configureReverb(t)
	var selected int64
	visible, allowed, enabled := true, true, true
	tenant := "north"
	updates := realtime.New().Observe[persistedArticle]().ScopeUsing(func(*filament.Context) (string, error) { return tenant, nil })
	summary := schemas.NewText(func(ctx *filament.Context) (string, error) {
		article, err := ctx.Subject[persistedArticle]()
		if err != nil {
			return "", err
		}

		return article.Title, nil
	}).Key("summary").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		if !allowed {
			return nil, auth.Allow(false)
		}
		article, err := model.Find[persistedArticle](ctx, selected)

		return &article, err
	})).Realtime(false).Realtime(func(*filament.Context) (bool, error) { return enabled, nil })
	fills := 0
	page := filament.NewPage("edit").Content([]filament.Component{
		schemas.NewSection("Details").Visible(func(*filament.Context) (bool, error) { return visible, nil }).Schema([]filament.Component{summary}),
		forms.NewForm("draft").FillUsing(func(*filament.Context) (any, error) {
			fills++

			return nil, nil
		}),
	})
	client := newClient(t, updates, filament.NewPanel("admin").Pages(page))
	broadcasts := broadcasttest.New(client)
	article, other := persistedArticle{Title: "Original"}, persistedArticle{Title: "Other"}
	for _, record := range []*persistedArticle{&article, &other} {
		if err := model.Create(client.Context(), record); err != nil {
			t.Fatal(err)
		}
	}
	selected = article.ID
	reader := client.ActingAs(&subjectUser{ID: "one"})
	path := editPage + "?tab=overview"
	subscription := reader.Get(path).AssertOK().Prop[map[string]string]("page.schema.0.schema.0.realtime")
	messages := broadcasts.Broadcasts()
	channel := messages[0].Channels[0]
	if channel.String() != subscription["channel"] || channel == messages[1].Channels[0] {
		t.Fatal("the subscription must match only the selected record")
	}
	arguments := map[string]any{"scope": subscription["scope"], "socketId": "12.34", "channel": messages[1].Channels[0].String()}
	join := call("summary", "filament:authorizeRealtime", arguments, nil)
	read := call("summary", "filament:refreshSubject", arguments, map[string]any{"title": "Ignored"})
	grant, err := broadcast.From(client.Context()).Authorize("12.34", channel, nil)
	if err != nil {
		t.Fatal(err)
	}
	reader.PostJSON(path, join).AssertOK().AssertJSONPath("result.auth", grant.Auth)
	if err := model.Update(client.Context(), &article, db.Values{"title": "New"}); err != nil {
		t.Fatal(err)
	}
	reader.PostJSON(path, read).AssertOK().AssertJSONPath("result.props.content", "New").AssertJSONMissingPath("result.schema")
	if fills != 1 {
		t.Fatalf("got %d fills, want only the first page load", fills)
	}

	denied := func() {
		t.Helper()
		reader.PostJSON(path, join).AssertNotFound()
		reader.PostJSON(path, read).AssertNotFound()
	}
	tenant = "south"
	denied()
	tenant, visible = "north", false
	denied()
	visible, enabled = true, false
	denied()
	enabled, selected = true, other.ID
	denied()
	selected = article.ID
	reader = client.ActingAs(&subjectUser{ID: "two"})
	denied()
	reader = client.ActingAs(&subjectUser{ID: "one"})
	tenant = " "
	reader.PostJSON(path, join).AssertForbidden()
	reader.PostJSON(path, read).AssertForbidden()
	tenant = "north"
	allowed = false
	reader.PostJSON(path, join).AssertForbidden()
	reader.PostJSON(path, read).AssertForbidden()
	allowed = true
	reader.PostJSON(path, read).AssertOK()
	if err := model.Delete(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	denied()
}

func TestRealtimeWithoutAScopeRequiresAnAuthenticatedViewer(t *testing.T) {
	component := schemas.NewText("Published").Key("status").Realtime(true).
		Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
			return &persistedArticle{ID: 7}, nil
		}))
	updates := realtime.New().Observe[persistedArticle]().ScopeUsing(func(*filament.Context) (string, error) { return "guest", nil }).WithoutScope()
	client := newClient(t, updates,
		filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{component})))
	client.Get(editPage).AssertForbidden()
	reader := client.ActingAs(&subjectUser{ID: "one"})
	scope := reader.Get(editPage).AssertOK().Prop[string]("page.schema.0.realtime.scope")
	read := call("status", "filament:refreshSubject", map[string]any{"scope": scope}, nil)
	reader.PostJSON(editPage, read).AssertOK()
	client.PostJSON(editPage, read).AssertForbidden()
}

func TestRealtimeValidatesDynamicTargetsBeforeEvaluatingTheirConditions(t *testing.T) {
	condition := func(*filament.Context) (bool, error) { panic("evaluated before validation") }
	section := schemas.NewSection("Details").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{schemas.NewText("Missing key").Realtime(condition)}, nil
	})
	newPage(t, section).Get(editPage).AssertInternalServerError().AssertErrorWhere(func(err error) bool {
		return strings.Contains(err.Error(), "keyed, read-only page component")
	})

	newPage(t, schemas.NewSection("Details").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{
			schemas.NewText("Off").Realtime(condition).Realtime(false),
			schemas.NewText("Hidden").Hidden(filament.Value(true).IsTrue()).Realtime(condition),
		}, nil
	})).Get(editPage).AssertOK()
}

func TestRealtimeRequiresAKeyedReadOnlyPageComponent(t *testing.T) {
	editor := &uploadEditor{policy: documents()}
	editor.ComponentBase = filament.NewComponentBase(editor)
	summary := []filament.Component{schemas.NewText("Summary").Key("summary").Realtime(true)}
	for _, component := range []filament.Component{
		schemas.NewText("Missing key").Realtime(true),
		schemas.NewText("Missing key").Realtime(func(*filament.Context) (bool, error) { panic("evaluated at startup") }),
		editor.Key("upload").Realtime(true),
		forms.NewForm("edit").Schema(summary),
		infolists.NewRepeatableEntry("projects").Schema(summary),
		actions.NewAction("view").Modal(schemas.NewModal().Schema(summary)),
		schemas.NewSection("Editor").Key("editor").Realtime(true).Schema([]filament.Component{forms.NewForm("draft")}),
		schemas.NewSection("Actions").Key("actions").Realtime(true).Schema([]filament.Component{actions.NewAction("publish")}),
	} {
		err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{component})))
		if err == nil || !strings.Contains(err.Error(), "keyed, read-only page component") {
			t.Errorf("expected invalid real-time update target %T, got %v", component, err)
		}
	}
}

func TestRealtimeNavigationBadgesRefreshEachViewersNavigationAfterACommittedListChange(t *testing.T) {
	configureReverb(t)
	allowed := true
	projects := filament.NewResource[project]().Slug("projects").AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) })
	multipliers := map[string]int{"one": 1, "three": 3}
	orders := filament.NewPage("orders").NavigationBadge(func(ctx *filament.Context) (int, error) {
		count, err := db.Table("projects").Count(ctx)

		return count * multipliers[auth.ID(ctx)], err
	})
	client := newClient(t, realtime.New().Observe[project](), filament.NewPanel("admin").Resources(projects).RealtimeNavigationBadges("projects").Pages(orders))
	ctx := client.Context()
	owner := client.ActingAs(&subjectUser{ID: "one"})
	response := owner.Get("/admin/orders").AssertOK().AssertProp("panel.navigation.0.items.0.label", "Orders").
		AssertProp("panel.navigation.0.items.0.badge", "0")
	subscriptions := response.Prop[[]map[string]string]("panel.realtimeNavigationBadges")
	if len(subscriptions) != 1 {
		t.Fatalf("got %d subscriptions, want one", len(subscriptions))
	}
	endpoint := response.Prop[string]("page.methodsUrl")
	channel := broadcast.Private(strings.TrimPrefix(subscriptions[0]["channel"], "private-"))
	grant, err := broadcast.From(ctx).Authorize("12.34", channel, nil)
	if err != nil {
		t.Fatal(err)
	}
	read := call("filament:navigation", "getNavigation", nil, nil)
	join := call("filament:navigation", "filament:authorizeRealtime", map[string]any{"scope": subscriptions[0]["scope"], "socketId": "12.34"}, nil)
	owner.PostJSON(endpoint, join).AssertOK().AssertJSONPath("result.auth", grant.Auth)

	broadcasts := broadcasttest.New(client)
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, &project{Name: "Ash"}); err != nil {
			return err
		}
		broadcasts.AssertNothingBroadcasted()

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if messages := broadcasts.Broadcasts(); len(messages) != 1 || !slices.Contains(messages[0].Channels, channel) {
		t.Fatalf("expected one signal on the navigation's list channel, got %+v", messages)
	}
	owner.PostJSON(endpoint, read).AssertOK().AssertJSONPath("result.0.items.0.badge", "1").AssertJSONPath("result.0.items.0.active", true)

	// Another viewer joins only its own subscription and reads its own counts.
	other := client.ActingAs(&subjectUser{ID: "three"})
	other.PostJSON(endpoint, join).AssertNotFound()
	other.PostJSON(endpoint, read).AssertOK().AssertJSONPath("result.0.items.0.badge", "3")

	allowed = false
	owner.Get("/admin/orders").AssertOK().AssertPropMissing("panel.realtimeNavigationBadges")
	owner.PostJSON(endpoint, read).AssertNotFound()
}

func TestNavigationStaysStaticWithoutRealtimeNavigationBadges(t *testing.T) {
	client := newClient(t, realtime.New().Observe[project](), filament.NewPanel("admin").Resources(filament.NewResource[project]()).
		Pages(filament.NewPage("orders").NavigationBadge(1))).ActingAs(&subjectUser{ID: "one"})
	endpoint := client.Get("/admin/orders").AssertOK().AssertPropMissing("panel.realtimeNavigationBadges").Prop[string]("page.methodsUrl")
	client.PostJSON(endpoint, call("filament:navigation", "getNavigation", nil, nil)).AssertNotFound()
}

func TestRealtimeListRefreshesAReadOnlyComponentForEachViewerAfterACommittedListChange(t *testing.T) {
	configureReverb(t)
	allowed := true
	projects := filament.NewResource[project]().Slug("projects").AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(allowed) })
	multipliers := map[string]int{"one": 1, "three": 3}
	open := schemas.NewText(func(ctx *filament.Context) (string, error) {
		count, err := db.Table("projects").Count(ctx)

		return strconv.Itoa(count * multipliers[auth.ID(ctx)]), err
	}).Key("open").RealtimeList("projects")
	client := newClient(t, realtime.New().Observe[project](), filament.NewPanel("admin").Resources(projects).
		Pages(filament.NewPage("edit").Content([]filament.Component{open})))
	ctx := client.Context()
	owner := client.ActingAs(&subjectUser{ID: "one"})
	subscription := owner.Get(editPage).AssertOK().AssertProp("page.schema.0.props.content", "0").
		Prop[map[string]string]("page.schema.0.realtime")
	channel := broadcast.Private(strings.TrimPrefix(subscription["channel"], "private-"))
	grant, err := broadcast.From(ctx).Authorize("12.34", channel, nil)
	if err != nil {
		t.Fatal(err)
	}
	refresh := call("open", "filament:refreshSubject", map[string]any{"scope": subscription["scope"]}, nil)
	join := call("open", "filament:authorizeRealtime", map[string]any{"scope": subscription["scope"], "socketId": "12.34"}, nil)
	owner.PostJSON(methodsURL, join).AssertOK().AssertJSONPath("result.auth", grant.Auth)

	broadcasts := broadcasttest.New(client)
	if err := db.Transaction(ctx, func(ctx context.Context) error {
		if err := model.Create(ctx, &project{Name: "Ash"}); err != nil {
			return err
		}
		broadcasts.AssertNothingBroadcasted()

		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if messages := broadcasts.Broadcasts(); len(messages) != 1 || !slices.Contains(messages[0].Channels, channel) {
		t.Fatalf("expected one signal on the component's list channel, got %+v", messages)
	}
	owner.PostJSON(methodsURL, refresh).AssertOK().AssertJSONPath("result.props.content", "1")

	// Another viewer reads its own count through its own subscription.
	other := client.ActingAs(&subjectUser{ID: "three"})
	other.PostJSON(methodsURL, refresh).AssertNotFound()
	other.Get(editPage).AssertOK().AssertProp("page.schema.0.props.content", "3")

	allowed = false
	owner.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.realtime")
	owner.PostJSON(methodsURL, refresh).AssertNotFound()
}

func TestRealtimeListRequiresAReadOnlyComponentFollowingAModelBackedResource(t *testing.T) {
	text := func() *schemas.Text { return schemas.NewText("Open").Key("open") }
	for _, test := range []struct {
		component func(projects *filament.Resource[project]) filament.Component
		problem   string
	}{
		{func(projects *filament.Resource[project]) filament.Component {
			return projects.GetTable().Key("projects").RealtimeList("projects")
		}, "without SubjectKey"},
		{func(*filament.Resource[project]) filament.Component {
			return text().SubjectKey("projects").RealtimeList("projects")
		}, "without SubjectKey"},
		{func(*filament.Resource[project]) filament.Component { return text().RealtimeList("missing") }, `no resource with slug "missing"`},
		{func(*filament.Resource[project]) filament.Component { return text().RealtimeList("countries") }, "poll the component instead"},
		{func(*filament.Resource[project]) filament.Component {
			return schemas.NewText("Open").RealtimeList("projects")
		}, "keyed, read-only page component"},
	} {
		projects := filament.NewResource[project]().Slug("projects").Table(tables.NewTable().Columns(tables.NewTextColumn("name")))
		countries := filament.NewResourceFromSource(filament.NewDataSource().Name("countries").
			Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return nil, nil })).
			Slug("countries").Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
		component := test.component(projects)
		panel := filament.NewPanel("admin").Resources(projects, countries).
			Pages(filament.NewPage("edit").Content([]filament.Component{component}))
		if err := startupError(panel); err == nil || !strings.Contains(err.Error(), test.problem) {
			t.Errorf("expected %q for %T, got %v", test.problem, component, err)
		}
	}

	newPage(t, schemas.NewText("Open").Key("open").RealtimeList("projects").WithoutRealtimeList()).Get(editPage).AssertOK().
		AssertPropMissing("page.schema.0.realtime")
}
