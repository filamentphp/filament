package filamentlaravel_test

import (
	"context"
	"fmt"
	"net/http"
	"strings"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

type persistedArticle struct {
	ID      int64             `json:"id"`
	Title   string            `json:"title"`
	Owner   string            `json:"owner"`
	Details *persistedDetails `json:"details,omitzero" model:"has_one,foreign_key=article_id"`
	Notes   []persistedNote   `json:"notes,omitzero" model:"has_many,foreign_key=article_id"`
}

type persistedDetails struct {
	ID        int64  `json:"id"`
	ArticleID int64  `json:"article_id"`
	Summary   string `json:"summary"`
}

type persistedNote struct {
	ID         int64                `json:"id"`
	ArticleID  int64                `json:"article_id"`
	Body       string               `json:"body"`
	Annotation *persistedAnnotation `json:"annotation,omitzero" model:"has_one,foreign_key=note_id"`
}

type persistedAnnotation struct {
	ID      int64  `json:"id"`
	NoteID  int64  `json:"note_id"`
	Content string `json:"content"`
}

func (persistedArticle) TableName() string    { return "persisted_articles" }
func (persistedDetails) TableName() string    { return "persisted_details" }
func (persistedNote) TableName() string       { return "persisted_notes" }
func (persistedAnnotation) TableName() string { return "persisted_annotations" }

// MySQL and MariaDB commit DDL, so create tables before the test transaction.
// Every app in this test binary needs the same migrations for `RefreshDatabase`.
var persistenceMigrations = []db.Migration{{Name: "2026_12_08_000000_create_persistence_tables", Run: func(ctx context.Context) error {
	for _, table := range []string{"persisted_articles", "persisted_details", "persisted_notes"} {
		if err := schema.Create(ctx, table, func(columns *schema.Blueprint) {
			columns.ID()
			if table == "persisted_articles" {
				columns.String("title")
				columns.String("owner")
			} else {
				columns.ForeignID("article_id").References("persisted_articles", "id")
				if table == "persisted_details" {
					columns.String("summary")
				} else {
					columns.String("body")
				}
			}
		}); err != nil {
			return err
		}
	}
	return schema.Create(ctx, "persisted_annotations", func(columns *schema.Blueprint) {
		columns.ID()
		columns.ForeignID("note_id").References("persisted_notes", "id")
		columns.String("content")
	})
}}}

func TestPersistenceIsolatesFormsAndAtomicallySavesTheirOwnedTrees(t *testing.T) {
	var selected int64
	denyDelete := false
	detailsDisabled := false
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	notes := filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(func(ctx *filamentlaravel.Context, _ filamentlaravel.Operation) error {
		parent, err := ctx.ParentRecord[persistedArticle]()
		if err != nil || parent == nil || parent.ID == 0 {
			return fmt.Errorf("missing persisted parent: %w", err)
		}
		return nil
	})
	annotation := filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(func(ctx *filamentlaravel.Context, operation filamentlaravel.Operation) error {
		parent, err := ctx.ParentRecord[persistedNote]()
		if err != nil || parent == nil || parent.ID == 0 {
			return fmt.Errorf("missing persisted note: %w", err)
		}
		if operation == filamentlaravel.OperationDelete && denyDelete {
			return web.Errorf(http.StatusForbidden, "Deleting this note is forbidden.")
		}

		return nil
	})
	mapping := func() *filamentlaravel.Persistence[persistedArticle] {
		return filamentlaravel.NewPersistence[persistedArticle]().
			AuthorizeUsing(allow).
			Value("owner", "server")
	}
	fields := func() []filamentlaravel.Component {
		return []filamentlaravel.Component{
			filamentlaravel.NewTextInput("headline").Attribute("title").Required(true),
			filamentlaravel.NewSection("Details").StatePath("details").Relationship[persistedArticle]("Details", filamentlaravel.NewPersistence[persistedDetails]().AuthorizeUsing(allow)).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("summary").Disabled(func(*filamentlaravel.Context) (bool, error) { return detailsDisabled, nil }),
			}),
			filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", notes).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("body").Required(true),
				filamentlaravel.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote]("Annotation", annotation).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
			}),
		}
	}
	client := newPage(t,
		filamentlaravel.NewForm("create").Persistence(mapping().AfterSave(func(ctx *filamentlaravel.Context) error {
			record, err := ctx.Record[persistedArticle]()
			if err == nil {
				selected = record.ID
			}

			return err
		})).Schema(fields()),
		filamentlaravel.NewForm("edit").Persistence(mapping().RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)

			return &record, err
		})).Schema(fields()),
		filamentlaravel.NewForm("sibling").Persistence(mapping()).Schema(fields()),
		filamentlaravel.NewForm("data").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("headline")}),
	)
	ctx := client.Context()
	write := func(form string, state map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, map[string]any{"component": form, "method": "submit", "state": state})
	}
	assertSubmitted(t, write("create", map[string]any{
		"headline": "First", "owner": "forged", "details.summary": "Original",
		"notes": []string{"browser-key"}, "notes.browser-key._record": nil, "notes.browser-key.body": "Keep me",
		"notes.browser-key.annotation.content": "Nested",
	}))
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "owner": "server", "title": "First"})
	client.AssertDatabaseHas("persisted_details", db.Values{"article_id": selected, "summary": "Original"})
	note, err := model.Query[persistedNote]().First(ctx)
	if err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.1.props.state.headline", "First").AssertProp("page.schema.2.props.state.headline", "")
	denyDelete = true
	write("edit", map[string]any{"headline": "Must roll back", "details.summary": "Must roll back", "notes": []string{}}).AssertStatus(http.StatusForbidden)
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "First"}).AssertDatabaseHas("persisted_details", db.Values{"summary": "Original"})
	client.AssertDatabaseCount("persisted_annotations", 1)
	denyDelete = false
	detailsDisabled = true
	assertSubmitted(t, write("edit", map[string]any{
		"headline": "Updated", "details.summary": "Must stay unchanged", "notes": []string{"existing", "new"},
		"notes.existing._record": fmt.Sprint(note.ID), "notes.existing.body": "Edited", "notes.new.body": "Created",
		"notes.existing.annotation.content": "Edited annotation", "notes.new.annotation.content": "New annotation",
	}))
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseCount("persisted_notes", 2).
		AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Edited"}).AssertDatabaseHas("persisted_details", db.Values{"summary": "Original"})
	assertSubmitted(t, write("sibling", map[string]any{
		"headline": "Other root", "notes": []string{"foreign"}, "notes.foreign.body": "Foreign", "notes.foreign.annotation.content": "Other annotation",
	}))
	foreign, err := model.Query[persistedNote]().Where("body", "=", "Foreign").First(ctx)
	if err != nil {
		t.Fatal(err)
	}
	for index, state := range []map[string]any{
		{"headline": "Invalid", "notes": []string{"a", "b"}, "notes.a._record": fmt.Sprint(note.ID), "notes.a.body": "A", "notes.a.annotation.content": "A", "notes.b._record": fmt.Sprint(note.ID), "notes.b.body": "B"},
		{"headline": "Invalid", "notes": []string{"a"}, "notes.a._record": "99999", "notes.a.body": "A"},
		{"headline": "Invalid", "notes": []string{"a"}, "notes.a._record": fmt.Sprint(foreign.ID), "notes.a.body": "Stolen"},
	} {
		response := write("edit", state)
		if index == 0 {
			response.AssertOK().AssertJSONMissingPath("submitted")
		} else {
			response.AssertStatus(http.StatusNotFound)
		}
		client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Updated"}).AssertDatabaseCount("persisted_notes", 3)
	}
	assertSubmitted(t, write("edit", map[string]any{"headline": "Final", "notes": []string{}}))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": foreign.ID, "body": "Foreign"})
	client.AssertDatabaseCount("persisted_annotations", 1).AssertDatabaseHas("persisted_annotations", db.Values{"note_id": foreign.ID, "content": "Other annotation"})
	assertSubmitted(t, write("data", map[string]any{"headline": "Data only"}))
	client.AssertDatabaseCount("persisted_articles", 2)
}

func TestPersistenceDefersContinuationUntilTheOutermostCommit(t *testing.T) {
	var continued int64
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
		AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
		Value("owner", "server").
		AfterSave(func(ctx *filamentlaravel.Context) error {
			record, err := ctx.Record[persistedArticle]()
			if err == nil {
				continued = record.ID
			}
			return err
		})).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("headline").Attribute("title")}))
	ctx := client.Context()
	for _, commit := range []bool{false, true} {
		transaction, err := db.From(ctx).Begin(ctx)
		if err != nil {
			t.Fatal(err)
		}
		within := client.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
		assertSubmitted(t, submit(within, map[string]any{"headline": "Awaiting commit"}))
		if continued != 0 {
			t.Fatal("continuation ran before the enclosing transaction committed")
		}
		if commit {
			err = transaction.Commit(ctx)
		} else {
			err = transaction.Rollback(ctx)
		}
		if err != nil {
			t.Fatal(err)
		}
	}
	if continued == 0 {
		t.Fatal("the committed record did not reach the continuation")
	}
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"id": continued})
}

type persistenceInput struct {
	filamentlaravel.FieldBase[*persistenceInput]
}

var _ filamentlaravel.Field = (*persistenceInput)(nil)

func newPersistenceInput(name string) *persistenceInput {
	field := &persistenceInput{}
	field.FieldBase = filamentlaravel.NewFieldBase(field, "text-input", name)
	return field
}

func (p *persistenceInput) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (p *persistenceInput) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"replace": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			record, err := ctx.Record[persistedNote]()
			if err != nil {
				return nil, err
			}
			replacement := *record
			replacement.Body = "Replacement"
			ctx.Set("body", "Browser value")
			return nil, ctx.Rebind(&replacement)
		}),
	}
}

type persistenceLayout struct {
	filamentlaravel.ComponentBase[*persistenceLayout]
}

func newPersistenceLayout() *persistenceLayout {
	component := &persistenceLayout{}
	component.ComponentBase = filamentlaravel.NewComponentBase(component)
	return component
}

func (p *persistenceLayout) Node() filamentlaravel.Node { return filamentlaravel.Node{Type: "section"} }

func TestPersistenceInfersAttributesThroughCustomComponentsAndFillsUnsubmittedFields(t *testing.T) {
	var selected int64
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
		AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		newPersistenceLayout().StatePath("content").Schema([]filamentlaravel.Component{newPersistenceInput("title")}),
		filamentlaravel.NewTextInput("owner").Submitted(false),
	}))
	record := persistedArticle{Title: "Original", Owner: "Protected"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"content.title": "Original", "owner": "Protected"})
	assertSubmitted(t, submit(client, map[string]any{"content.title": "Updated", "owner": "Forged", "id": 900, "content.arbitrary": "forged"}))
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Updated", "owner": "Protected"})
}

func TestPersistenceSnapshotsDynamicSchemasBeforeSubmissionProjectionAndTransforms(t *testing.T) {
	for _, helper := range []bool{false, true} {
		t.Run(fmt.Sprint(helper), func(t *testing.T) {
			driver := filamentlaravel.NewTextInput("title")
			if helper {
				driver.Submitted(false)
			} else {
				driver.SubmitUsing(func(*filamentlaravel.Context, any) (any, error) { return "hidden", nil })
			}
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
				AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).Value("title", "hidden")).Schema([]filamentlaravel.Component{
				driver,
				filamentlaravel.NewSection("").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
					if ctx.Get("title") != "shown" {
						return nil, nil
					}
					return []filamentlaravel.Component{filamentlaravel.NewTextInput("owner")}, nil
				}),
			}))
			assertSubmitted(t, submit(client, map[string]any{"title": "shown", "owner": "Declared"}))
			client.AssertDatabaseHas("persisted_articles", db.Values{"title": "hidden", "owner": "Declared"})
		})
	}
}

type persistenceCollection struct {
	filamentlaravel.FieldBase[*persistenceCollection]
	schema []filamentlaravel.Component
}

var _ filamentlaravel.Field = (*persistenceCollection)(nil)

func newPersistenceCollection(name string, schema []filamentlaravel.Component) *persistenceCollection {
	field := &persistenceCollection{schema: schema}
	field.FieldBase = filamentlaravel.NewFieldBase(field, "repeater", name)
	return field
}

func (p *persistenceCollection) ItemSchema() []filamentlaravel.Component { return p.schema }
func (p *persistenceCollection) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func TestPersistenceScopesCustomRelationshipDescendantsAndSnapshotsEachItem(t *testing.T) {
	var selected int64
	var existingSeen, newSeen bool
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	notes := newPersistenceCollection("notes", []filamentlaravel.Component{
		newPersistenceInput("body").Label(func(ctx *filamentlaravel.Context) (string, error) {
			parent, err := ctx.ParentRecord[persistedArticle]()
			if err != nil || parent == nil || parent.ID != selected {
				return "", fmt.Errorf("wrong parent: %w", err)
			}
			record, err := ctx.Record[persistedNote]()
			if err != nil {
				return "", err
			}
			if record == nil {
				newSeen = true
			} else {
				existingSeen = true
			}
			return "Body", nil
		}),
		filamentlaravel.NewTextInput("driver").Default("hidden").Submitted(false),
		newPersistenceLayout().Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			if ctx.Get("driver") != "shown" {
				return nil, nil
			}
			return []filamentlaravel.Component{
				newPersistenceLayout().StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(allow)).Schema([]filamentlaravel.Component{newPersistenceInput("content")}),
			}, nil
		}),
	}).Relationship[persistedArticle]("Notes", filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(allow))
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{notes}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	note := persistedNote{Body: "Original"}
	if err := model.CreateRelated(client.Context(), &record, "notes", &note); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.schema.0.props.duplicable", false)
	assertSubmitted(t, submit(client, map[string]any{
		"notes": []string{"existing", "new"}, "notes.existing._record": note.ID,
		"notes.existing.body": "Existing", "notes.existing.driver": "shown", "notes.existing.annotation.content": "Owned",
		"notes.new.body": "New", "notes.new.driver": "hidden", "notes.new.annotation.content": "Undeclared",
	}))
	client.AssertDatabaseCount("persisted_notes", 2).AssertDatabaseCount("persisted_annotations", 1).
		AssertDatabaseHas("persisted_annotations", db.Values{"note_id": note.ID, "content": "Owned"})
	if !existingSeen || !newSeen {
		t.Fatalf("related callback scopes: existing=%v new=%v", existingSeen, newSeen)
	}
}

func TestPersistenceFillsNewDynamicFieldsAfterTransformingTheirDriverOnce(t *testing.T) {
	var selected int64
	fills := 0
	callbacks := 0
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
		AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("title").FillUsing(func(*filamentlaravel.Context, any) (any, error) { fills++; return "shown", nil }),
		filamentlaravel.NewSection("").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			callbacks++
			if ctx.Get("title") != "shown" {
				return nil, nil
			}
			return []filamentlaravel.Component{filamentlaravel.NewTextInput("owner")}, nil
		}),
	}))
	if callbacks != 0 || fills != 0 {
		t.Fatal("callbacks ran during startup")
	}
	record := persistedArticle{Title: "raw", Owner: "Original"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"title": "shown", "owner": "Original"})
	if fills != 1 {
		t.Fatalf("got %d fill calls, want 1", fills)
	}
}

func TestPersistenceKeepsRootHelpersAndBrowserKeyScopesForRelatedSchemas(t *testing.T) {
	for _, nativeDriver := range []bool{false, true} {
		t.Run(fmt.Sprintf("native driver=%v", nativeDriver), func(t *testing.T) {
			var selected int64
			var deniedNote int64
			deleteChecks := 0
			driverFills := 0
			driver := filamentlaravel.NewTextInput("driver").Default("SHOWN").Submitted(false).
				FillUsing(func(ctx *filamentlaravel.Context, value any) (any, error) {
					driverFills++
					if nativeDriver && ctx.Get("driver") != value {
						t.Errorf("got driver source %v, want %v", ctx.Get("driver"), value)
					}
					return strings.ToLower(value.(string)), nil
				})
			if nativeDriver {
				driver.Attribute("body")
			}
			allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
			authorizeAnnotation := func(ctx *filamentlaravel.Context, operation filamentlaravel.Operation) error {
				if operation != filamentlaravel.OperationDelete {
					return nil
				}
				deleteChecks++
				record, err := ctx.Record[persistedAnnotation]()
				if err != nil {
					return err
				}
				if record.NoteID == deniedNote {
					return web.Errorf(http.StatusForbidden, "Deleting this annotation is forbidden.")
				}
				return nil
			}
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
				RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("mode").Default("shown").Submitted(false),
				filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(allow)).Schema([]filamentlaravel.Component{
					driver,
					filamentlaravel.NewSection("").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
						if ctx.Get("../../mode") != "shown" {
							return nil, nil
						}
						switch ctx.Get("driver") {
						case "shown", "first", "second", "first edited", "second edited":
						default:
							return nil, nil
						}
						return []filamentlaravel.Component{
							filamentlaravel.NewTextInput("body"),
							filamentlaravel.NewSection("").StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(authorizeAnnotation)).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
						}, nil
					}),
				}),
			}))
			record := persistedArticle{Title: "Article", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			notes := []persistedNote{{Body: "First"}, {Body: "Second"}}
			for index := range notes {
				if err := model.CreateRelated(client.Context(), &record, "notes", &notes[index]); err != nil {
					t.Fatal(err)
				}
				annotation := persistedAnnotation{Content: notes[index].Body}
				if err := model.CreateRelated(client.Context(), &notes[index], "annotation", &annotation); err != nil {
					t.Fatal(err)
				}
			}
			firstDriver, secondDriver := "shown", "shown"
			if nativeDriver {
				firstDriver, secondDriver = "first", "second"
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
				"mode": "shown", "notes": []string{"0", "1"},
				"notes.0._record": notes[0].ID, "notes.0.driver": firstDriver, "notes.0.body": "First", "notes.0.annotation.content": "First",
				"notes.1._record": notes[1].ID, "notes.1.driver": secondDriver, "notes.1.body": "Second", "notes.1.annotation.content": "Second",
			})
			if driverFills != 2 {
				t.Fatalf("got %d normal driver fills, want 2", driverFills)
			}
			assertSubmitted(t, submit(client, map[string]any{
				"mode": "shown", "notes": []string{"second-key", "first-key"},
				"notes.second-key._record": notes[1].ID, "notes.second-key.driver": "shown", "notes.second-key.body": "Second edited", "notes.second-key.annotation.content": "Second annotation",
				"notes.first-key._record": notes[0].ID, "notes.first-key.driver": "shown", "notes.first-key.body": "First edited", "notes.first-key.annotation.content": "First annotation",
			}))
			client.AssertDatabaseHas("persisted_notes", db.Values{"id": notes[0].ID, "body": "First edited"}).
				AssertDatabaseHas("persisted_notes", db.Values{"id": notes[1].ID, "body": "Second edited"}).
				AssertDatabaseHas("persisted_annotations", db.Values{"note_id": notes[0].ID, "content": "First annotation"}).
				AssertDatabaseHas("persisted_annotations", db.Values{"note_id": notes[1].ID, "content": "Second annotation"})
			for _, note := range notes {
				deniedNote = note.ID
				submit(client, map[string]any{"mode": "shown", "notes": []string{}}).AssertStatus(http.StatusForbidden)
				client.AssertDatabaseCount("persisted_notes", 2).AssertDatabaseCount("persisted_annotations", 2)
			}
			deniedNote = 0
			deleteChecks = 0
			assertSubmitted(t, submit(client, map[string]any{"mode": "shown", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
			if deleteChecks != 2 {
				t.Fatalf("got %d descendant delete checks, want 2", deleteChecks)
			}
		})
	}
}

func TestPersistenceBindsRepeaterDeleteGuardsToTheRelatedRecordAndParent(t *testing.T) {
	var selected int64
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(allow)).
			Deletable(func(ctx *filamentlaravel.Context) (bool, error) {
				record, err := ctx.Record[persistedNote]()
				if err != nil {
					return false, err
				}
				parent, err := ctx.ParentRecord[persistedArticle]()
				if err != nil {
					return false, err
				}
				if record == nil || parent == nil || parent.ID != selected || record.ArticleID != parent.ID || parent.Title != "Article" {
					t.Error("delete guard lost the related note or its owning article")
					return false, nil
				}
				return record.Body != "Locked", nil
			}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body")}),
	}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	notes := []persistedNote{{Body: "Locked"}, {Body: "Open"}}
	for index := range notes {
		if err := model.CreateRelated(client.Context(), &record, "notes", &notes[index]); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.props.deletable", false).
		AssertProp("page.schema.0.schema.0.schema.1.props.deletable", true)

	state := map[string]any{
		"notes":                      []string{"open-browser", "locked-browser"},
		"notes.open-browser._record": notes[1].ID, "notes.open-browser.body": "Locked",
		"notes.locked-browser._record": notes[0].ID, "notes.locked-browser.body": "Open",
	}
	client.PostJSON(methodsURL, call("form.notes", "delete", map[string]any{"item": "locked-browser"}, state)).
		AssertOK().AssertJSONMissingPath("state")
	response := client.PostJSON(methodsURL, call("form.notes", "delete", map[string]any{"item": "open-browser"}, state)).
		AssertOK().AssertJSONPath("state", map[string]any{"notes": []string{"locked-browser"}})
	items := renderedNodes(t, response)["form.notes"].(map[string]any)["schema"].([]any)
	if len(items) != 1 {
		t.Fatalf("got %d rendered notes, want 1", len(items))
	}
	assertJSONEqual(t, items[0].(map[string]any)["key"], "form.notes.locked-browser")
	assertJSONEqual(t, items[0].(map[string]any)["props"].(map[string]any)["deletable"], false)
}

func TestPersistenceBoundsProtectedHelperFillsWhenSubmittingUnchangedState(t *testing.T) {
	var selected int64
	fills := 0
	fields := []filamentlaravel.Component{filamentlaravel.NewTextInput("body")}
	for index := range 3 {
		fields = append(fields, filamentlaravel.NewTextInput(fmt.Sprintf("helper_%d", index)).
			Default("YES").Hidden(true).Submitted(false).
			FillUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
				fills++
				return strings.ToLower(value.(string)), nil
			}))
	}
	fields = append(fields, filamentlaravel.NewSection("Annotation").StatePath("annotation").
		Relationship[persistedNote, persistedAnnotation]("Annotation").
		RelationshipCondition(func(ctx *filamentlaravel.Context) (bool, error) {
			for index := range 3 {
				if ctx.String(fmt.Sprintf("helper_%d", index)) != "yes" {
					t.Error("relationship condition lost a transformed protected helper")
					return false, nil
				}
			}
			return true, nil
		}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}))
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
		AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		filamentlaravel.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema(fields),
	}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	state := map[string]any{"notes": []string{"existing-0", "new-0", "existing-1", "new-1"}}
	for index := range 2 {
		note := persistedNote{Body: "Original"}
		if err := model.CreateRelated(client.Context(), &record, "notes", &note); err != nil {
			t.Fatal(err)
		}
		state[fmt.Sprintf("notes.existing-%d._record", index)] = note.ID
		for _, kind := range []string{"existing", "new"} {
			state[fmt.Sprintf("notes.%s-%d.body", kind, index)] = kind
			state[fmt.Sprintf("notes.%s-%d.annotation.content", kind, index)] = fmt.Sprintf("%s %d", kind, index)
		}
	}
	assertSubmitted(t, submit(client, state))
	client.AssertDatabaseCount("persisted_notes", 4).AssertDatabaseCount("persisted_annotations", 4)
	for _, content := range []string{"existing 0", "existing 1", "new 0", "new 1"} {
		client.AssertDatabaseHas("persisted_annotations", db.Values{"content": content})
	}
	// Bound public callback work, without depending on individual internal passes.
	if fills > 6*2*3 {
		t.Fatalf("got %d protected helper fills, want at most 36", fills)
	}
}

func TestPersistenceRejectsRelationshipsInsidePlainCollections(t *testing.T) {
	page := filamentlaravel.NewPage("settings").Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("plain").Schema([]filamentlaravel.Component{
				filamentlaravel.NewSection("").StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]()),
			}),
		}),
	})
	err := startupError(filamentlaravel.NewPanel("admin").Pages(page))
	if err == nil || !strings.Contains(err.Error(), "relationships cannot be nested inside a collection without its own relationship") {
		t.Fatalf("got startup error %v, want a relationship ownership error", err)
	}
}

func TestPersistencePreservesRelatedScopeReplacementsWhenStateChanges(t *testing.T) {
	var selected int64
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(allow)).Schema([]filamentlaravel.Component{
			newPersistenceInput("body").Label(func(ctx *filamentlaravel.Context) (string, error) {
				record, err := ctx.Record[persistedNote]()
				if err != nil || record == nil {
					return "New", err
				}
				return record.Body, nil
			}),
		}),
	}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	note := persistedNote{Body: "Original"}
	if err := model.CreateRelated(client.Context(), &record, "notes", &note); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.notes.browser.body", "method": "replace", "arguments": map[string]any{},
		"state": map[string]any{"notes": []string{"browser"}, "notes.browser._record": note.ID, "notes.browser.body": "Original"},
	}).AssertOK().AssertJSONPath("schema.0.schema.0.schema.0.props.label", "Replacement")
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original"})
}

func TestPersistenceMatchesTransformedRowsByRecordSelectorBeforeUsingDefaults(t *testing.T) {
	for _, prepend := range []bool{true, false} {
		t.Run(fmt.Sprintf("prepend=%v", prepend), func(t *testing.T) {
			var selected int64
			allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
				RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("mode").Default("enabled").Submitted(false),
				filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(allow)).
					SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
						items := value.([]any)
						added := map[string]any{"_record": nil, "body": "Plain", "note": "Injected"}
						if prepend {
							return append([]any{added}, items...), nil
						}
						return append(items, added), nil
					}).Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("kind").Default("PLAIN").Submitted(false).
						FillUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
							return strings.ToLower(value.(string)), nil
						}),
					filamentlaravel.NewSection("").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
						if ctx.Get("../../mode") != "enabled" {
							return nil, nil
						}
						switch ctx.Get("kind") {
						case "alt":
							return []filamentlaravel.Component{filamentlaravel.NewTextInput("note").Attribute("body")}, nil
						case "plain":
							return []filamentlaravel.Component{filamentlaravel.NewTextInput("body")}, nil
						default:
							return nil, nil
						}
					}),
				}),
			}))
			record := persistedArticle{Title: "Article", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &record, "notes", &note); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"mode": "enabled", "notes": []string{"existing"}, "notes.existing._record": note.ID, "notes.existing.kind": "alt", "notes.existing.note": "Updated"}
			if !prepend {
				state["notes"] = []string{"existing", "original-new"}
				state["notes.original-new.kind"] = "alt"
				state["notes.original-new.note"] = "Original new"
			}
			assertSubmitted(t, submit(client, state))
			client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Updated"}).AssertDatabaseHas("persisted_notes", db.Values{"body": "Plain"})
			if prepend {
				client.AssertDatabaseCount("persisted_notes", 2)
			} else {
				client.AssertDatabaseCount("persisted_notes", 3).AssertDatabaseHas("persisted_notes", db.Values{"body": "Original new"})
			}
		})
	}
}
