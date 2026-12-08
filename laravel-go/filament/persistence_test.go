package filamentlaravel_test

import (
	"context"
	"fmt"
	"net/http"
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
	notes := filamentlaravel.NewPersistence[persistedNote]().Attribute("body", "body").AuthorizeUsing(func(ctx *filamentlaravel.Context, _ filamentlaravel.Operation) error {
		parent, err := ctx.ParentRecord[persistedArticle]()
		if err != nil || parent == nil || parent.ID == 0 {
			return fmt.Errorf("missing persisted parent: %w", err)
		}
		return nil
	}).HasOne("annotation", "annotation", filamentlaravel.NewPersistence[persistedAnnotation]().Attribute("content", "content").AuthorizeUsing(func(ctx *filamentlaravel.Context, operation filamentlaravel.Operation) error {
		parent, err := ctx.ParentRecord[persistedNote]()
		if err != nil || parent == nil || parent.ID == 0 {
			return fmt.Errorf("missing persisted note: %w", err)
		}
		if operation == filamentlaravel.OperationDelete && denyDelete {
			return web.Errorf(http.StatusForbidden, "Deleting this note is forbidden.")
		}

		return nil
	}))
	mapping := func() *filamentlaravel.Persistence[persistedArticle] {
		return filamentlaravel.NewPersistence[persistedArticle]().
			AuthorizeUsing(allow).
			Attribute("headline", "title").
			Value("owner", "server").
			HasOne("details", "details", filamentlaravel.NewPersistence[persistedDetails]().AuthorizeUsing(allow).Attribute("summary", "summary")).
			HasMany("notes", "notes", notes)
	}
	fields := func() []filamentlaravel.Component {
		return []filamentlaravel.Component{
			filamentlaravel.NewTextInput("headline").Required(true),
			filamentlaravel.NewTextInput("details.summary").Disabled(func(*filamentlaravel.Context) (bool, error) { return detailsDisabled, nil }),
			filamentlaravel.NewRepeater("notes").RecordIdentity(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body").Required(true), filamentlaravel.NewTextInput("annotation.content")}),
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
		Attribute("headline", "title").Value("owner", "server").
		AfterSave(func(ctx *filamentlaravel.Context) error {
			record, err := ctx.Record[persistedArticle]()
			if err == nil {
				continued = record.ID
			}
			return err
		})).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("headline")}))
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
