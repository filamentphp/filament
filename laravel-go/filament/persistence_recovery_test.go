package filament_test

import (
	"context"
	"errors"
	"net/http"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
)

type recoveryTree struct {
	article     persistedArticle
	details     persistedDetails
	notes       [2]persistedNote
	annotations [2]persistedAnnotation
}

func seedRecoveryTree(ctx context.Context, t *testing.T, title string) recoveryTree {
	t.Helper()
	tree := recoveryTree{article: persistedArticle{Title: title, Owner: "server"}, details: persistedDetails{Summary: title}}
	if err := model.Create(ctx, &tree.article); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(ctx, &tree.article, "details", &tree.details); err != nil {
		t.Fatal(err)
	}
	for index := range tree.notes {
		tree.notes[index].Body = title
		if err := model.CreateRelated(ctx, &tree.article, "notes", &tree.notes[index]); err != nil {
			t.Fatal(err)
		}
		tree.annotations[index].Content = title
		if err := model.CreateRelated(ctx, &tree.notes[index], "annotation", &tree.annotations[index]); err != nil {
			t.Fatal(err)
		}
	}

	return tree
}

func assertRecoveryTree(t *testing.T, client *laraveltest.Client, tree recoveryTree) {
	t.Helper()
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": tree.article.ID, "title": tree.article.Title, "owner": tree.article.Owner}).
		AssertDatabaseHas("persisted_details", db.Values{"id": tree.details.ID, "article_id": tree.article.ID, "summary": tree.details.Summary})
	for index, note := range tree.notes {
		client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "article_id": tree.article.ID, "body": note.Body}).
			AssertDatabaseHas("persisted_annotations", db.Values{"id": tree.annotations[index].ID, "note_id": note.ID, "content": tree.annotations[index].Content})
	}
}

func recoveryFields(details *filament.ModelPersistence[persistedDetails]) []filament.Component {
	return []filament.Component{
		forms.NewTextInput("title"),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
			forms.NewTextInput("body"),
			schemas.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content")}),
		}),
		schemas.NewSection("").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(details).Schema([]filament.Component{forms.NewTextInput("summary")}),
	}
}

func assertPendingRecoveryWrites(ctx context.Context, t *testing.T, selected int64) {
	t.Helper()
	record, err := model.Find[persistedArticle](ctx, selected)
	if err != nil {
		t.Fatal(err)
	}
	if record.Title != "Updated" {
		t.Errorf("got root title %q before failure, want Updated", record.Title)
	}
	notes, err := model.Related[persistedNote](&record, "notes").Get(ctx)
	if err != nil {
		t.Fatal(err)
	}
	bodies := map[string]bool{}
	for _, note := range notes {
		bodies[note.Body] = true
	}
	if len(notes) != 2 || !bodies["Updated"] || !bodies["Created"] {
		t.Errorf("got notes %v before failure, want one updated and one created", notes)
	}
	annotations, err := model.Query[persistedAnnotation]().Get(ctx)
	if err != nil {
		t.Fatal(err)
	}
	contents := map[string]bool{}
	for _, annotation := range annotations {
		contents[annotation.Content] = true
	}
	if len(annotations) != 2 || !contents["Updated"] || !contents["Created"] {
		t.Errorf("got annotations %v before failure, want one updated and one created", annotations)
	}
}

func TestPersistenceRollsBackLateDatabaseAndCustomSaveFailuresAndAllowsCorrectedRetry(t *testing.T) {
	for _, failure := range []string{"database", "custom save"} {
		t.Run(failure, func(t *testing.T) {
			var selected int64
			fail := true
			afterSave := 0
			details := filament.NewModelPersistence[persistedDetails]()
			if failure == "database" {
				details.Value("article_id", func(ctx *filament.Context) (any, error) {
					assertPendingRecoveryWrites(ctx, t, selected)
					if fail {
						return int64(999999), nil
					}

					return selected, nil
				})
			} else {
				details.SaveUsing(func(ctx *filament.Context, input struct{ Summary string }) (*persistedDetails, error) {
					assertPendingRecoveryWrites(ctx, t, selected)
					record, err := ctx.Subject[persistedDetails]()
					if err != nil {
						return nil, err
					}
					if err := model.Update(ctx, record, db.Values{"summary": input.Summary}); err != nil {
						return nil, err
					}
					if fail {
						return nil, errors.New("custom details save failed after writing")
					}

					return record, nil
				})
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).AfterSave(func(*filament.Context) error { afterSave++; return nil })).Schema(recoveryFields(details)))
			tree := seedRecoveryTree(client.Context(), t, "Original")
			selected = tree.article.ID
			state := map[string]any{
				"title": "Updated", "details.summary": "Updated", "notes": []string{"keep", "new"},
				"notes.keep._record": tree.notes[0].ID, "notes.keep.body": "Updated", "notes.keep.annotation.content": "Updated",
				"notes.new.body": "Created", "notes.new.annotation.content": "Created",
			}
			submitEdit(client, state).AssertStatus(http.StatusInternalServerError).AssertJSONMissingPath("submitted")
			if afterSave != 0 {
				t.Fatalf("got %d continuations after a failed write, want 0", afterSave)
			}
			assertRecoveryTree(t, client, tree)
			client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseCount("persisted_details", 1).
				AssertDatabaseCount("persisted_notes", 2).AssertDatabaseCount("persisted_annotations", 2)
			fail = false
			assertSubmitted(t, submitEdit(client, state))
			if afterSave != 1 {
				t.Fatalf("got %d continuations after retry, want 1", afterSave)
			}
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Updated"}).
				AssertDatabaseHas("persisted_details", db.Values{"id": tree.details.ID, "article_id": selected, "summary": "Updated"}).
				AssertDatabaseCount("persisted_notes", 2).AssertDatabaseCount("persisted_annotations", 2).
				AssertDatabaseHas("persisted_notes", db.Values{"id": tree.notes[0].ID, "article_id": selected, "body": "Updated"}).
				AssertDatabaseHas("persisted_annotations", db.Values{"id": tree.annotations[0].ID, "note_id": tree.notes[0].ID, "content": "Updated"}).
				AssertDatabaseMissing("persisted_notes", db.Values{"id": tree.notes[1].ID}).
				AssertDatabaseMissing("persisted_annotations", db.Values{"id": tree.annotations[1].ID})
			created, err := model.Query[persistedNote]().Where("body", "=", "Created").First(client.Context())
			if err != nil {
				t.Fatal(err)
			}
			client.AssertDatabaseHas("persisted_notes", db.Values{"id": created.ID, "article_id": selected}).
				AssertDatabaseHas("persisted_annotations", db.Values{"note_id": created.ID, "content": "Created"})
		})
	}
}

func TestReusedPersistentFormRejectsStaleRelatedSelectorsAfterSwitchingExistingRoots(t *testing.T) {
	var selected int64
	afterSave := 0
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).AfterSave(func(*filament.Context) error { afterSave++; return nil })).Schema(recoveryFields(filament.NewModelPersistence[persistedDetails]())))
	first := seedRecoveryTree(client.Context(), t, "A")
	second := seedRecoveryTree(client.Context(), t, "B")
	for index, tree := range []recoveryTree{first, second} {
		selected = tree.article.ID
		client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
			"title": tree.article.Title, "details.summary": tree.details.Summary, "notes": []string{"0", "1"},
			"notes.0._record": tree.notes[0].ID, "notes.0.body": tree.notes[0].Body, "notes.0.annotation.content": tree.annotations[0].Content,
			"notes.1._record": tree.notes[1].ID, "notes.1.body": tree.notes[1].Body, "notes.1.annotation.content": tree.annotations[1].Content,
		})
		if index == 0 {
			assertSubmitted(t, submitEdit(client, map[string]any{
				"title": "A", "details.summary": "A", "notes": []string{"first", "second"},
				"notes.first._record": tree.notes[0].ID, "notes.first.body": "A", "notes.first.annotation.content": "A",
				"notes.second._record": tree.notes[1].ID, "notes.second.body": "A", "notes.second.annotation.content": "A",
			}))
		}
	}
	if afterSave != 1 {
		t.Fatalf("got %d continuations after editing A, want 1", afterSave)
	}
	state := map[string]any{
		"title": "Invalid", "details.summary": "Invalid", "notes": []string{"stale"},
		"notes.stale._record": first.notes[0].ID, "notes.stale.body": "Stolen", "notes.stale.annotation.content": "Stolen",
	}
	submitEdit(client, state).AssertStatus(http.StatusNotFound).AssertJSONMissingPath("submitted")
	if afterSave != 1 {
		t.Fatalf("got %d continuations after a stale selector, want the previous 1", afterSave)
	}
	assertRecoveryTree(t, client, first)
	assertRecoveryTree(t, client, second)
	client.AssertDatabaseCount("persisted_articles", 2).AssertDatabaseCount("persisted_details", 2).
		AssertDatabaseCount("persisted_notes", 4).AssertDatabaseCount("persisted_annotations", 4)
	state["title"] = "B updated"
	state["details.summary"] = "B updated"
	state["notes.stale._record"] = second.notes[0].ID
	state["notes.stale.body"] = "B updated"
	state["notes.stale.annotation.content"] = "B updated"
	assertSubmitted(t, submitEdit(client, state))
	if afterSave != 2 {
		t.Fatalf("got %d continuations after the legitimate B submission, want 2", afterSave)
	}
	assertRecoveryTree(t, client, first)
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": second.article.ID, "title": "B updated"}).
		AssertDatabaseHas("persisted_details", db.Values{"id": second.details.ID, "article_id": second.article.ID, "summary": "B updated"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": second.notes[0].ID, "article_id": second.article.ID, "body": "B updated"}).
		AssertDatabaseHas("persisted_annotations", db.Values{"id": second.annotations[0].ID, "note_id": second.notes[0].ID, "content": "B updated"}).
		AssertDatabaseMissing("persisted_notes", db.Values{"id": second.notes[1].ID}).
		AssertDatabaseMissing("persisted_annotations", db.Values{"id": second.annotations[1].ID}).
		AssertDatabaseCount("persisted_articles", 2).AssertDatabaseCount("persisted_details", 2).
		AssertDatabaseCount("persisted_notes", 3).AssertDatabaseCount("persisted_annotations", 3)
}
