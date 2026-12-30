package filament_test

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

type persistedArticle struct {
	ID       int64             `json:"id"`
	Title    string            `json:"title"`
	Subtitle *string           `json:"subtitle"`
	Owner    string            `json:"owner"`
	Details  *persistedDetails `json:"details,omitzero" model:"has_one,foreign_key=article_id"`
	Note     *persistedNote    `json:"note,omitzero" model:"has_one,foreign_key=article_id"`
	Notes    []persistedNote   `json:"notes,omitzero" model:"has_many,foreign_key=article_id"`
}

type persistedDetails struct {
	ID        int64   `json:"id"`
	ArticleID int64   `json:"article_id"`
	Summary   string  `json:"summary"`
	Title     *string `json:"title"`
}

type persistedNote struct {
	ID         int64                `json:"id"`
	ArticleID  int64                `json:"article_id"`
	Body       string               `json:"body"`
	Position   int64                `json:"position"`
	Annotation *persistedAnnotation `json:"annotation,omitzero" model:"has_one,foreign_key=note_id"`
}

type persistedAnnotation struct {
	ID          int64                 `json:"id"`
	NoteID      int64                 `json:"note_id"`
	Content     string                `json:"content"`
	Attachments []persistedAttachment `json:"attachments,omitzero" model:"has_many,foreign_key=annotation_id"`
}

type persistedAttachment struct {
	ID           int64  `json:"id"`
	AnnotationID int64  `json:"annotation_id"`
	Name         string `json:"name"`
}

func (persistedArticle) TableName() string    { return "persisted_articles" }
func (persistedDetails) TableName() string    { return "persisted_details" }
func (persistedNote) TableName() string       { return "persisted_notes" }
func (persistedAnnotation) TableName() string { return "persisted_annotations" }
func (persistedAttachment) TableName() string { return "persisted_attachments" }

// MySQL and MariaDB commit DDL, so create tables before the test transaction.
// Every app in this test binary needs the same migrations for `RefreshDatabase`.
var persistenceMigrations = []db.Migration{{Name: "2026_12_08_000000_create_persistence_tables", Run: func(ctx context.Context) error {
	for _, table := range []string{"persisted_articles", "persisted_details", "persisted_notes"} {
		if err := schema.Create(ctx, table, func(columns *schema.Blueprint) {
			columns.ID()
			if table == "persisted_articles" {
				columns.String("title")
				columns.String("subtitle").Nullable()
				columns.String("owner")
			} else {
				columns.ForeignID("article_id").References("persisted_articles", "id")
				if table == "persisted_details" {
					columns.String("summary")
					columns.String("title").Nullable()
				} else {
					columns.String("body")
					columns.Integer("position").Default(0)
				}
			}
		}); err != nil {
			return err
		}
	}

	if err := schema.Create(ctx, "persisted_annotations", func(columns *schema.Blueprint) {
		columns.ID()
		columns.ForeignID("note_id").References("persisted_notes", "id")
		columns.String("content")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "persisted_attachments", func(columns *schema.Blueprint) {
		columns.ID()
		columns.ForeignID("annotation_id").References("persisted_annotations", "id")
		columns.String("name")
	})
}}}

func TestPersistenceLoadsAndSavesSeparateAttributesWithTheSameNameInFormSlots(t *testing.T) {
	article := persistedArticle{Title: "Original", Subtitle: new("Summary"), Owner: "Trusted"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
		Header([]filament.Component{forms.NewTextInput("text").Attribute("title").Required(true)}).
		Footer([]filament.Component{forms.NewTextInput("text").Attribute("subtitle").Required(true)}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"header.text": "Original", "footer.text": "Summary",
	})
	assertSubmitted(t, submitEdit(client, map[string]any{"header.text": "Changed", "footer.text": "New summary"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{
		"id": article.ID, "title": "Changed", "subtitle": "New summary", "owner": "Trusted",
	})
}

func TestPersistenceLoadsAndWritesFieldsInRootAndRelatedSectionSlots(t *testing.T) {
	var selected int64
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(allow)).Schema([]filament.Component{
		schemas.NewSection("Billing").Key("billing").
			AfterHeader([]filament.Component{forms.NewTextInput("headline").Attribute("title").Required(true)}).
			Footer([]filament.Component{
				schemas.NewSection("Details").Key("details").StatePath("details").
					Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow)).
					AfterHeader([]filament.Component{forms.NewTextInput("summary").Required(true)}),
			}),
	}))
	ctx := client.Context()
	article := persistedArticle{Title: "Original", Owner: "Trusted"}
	if err := model.Create(ctx, &article); err != nil {
		t.Fatal(err)
	}
	selected = article.ID
	details := persistedDetails{ArticleID: selected, Summary: "Original summary"}
	if err := model.Create(ctx, &details); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"afterHeader.headline": "Original", "footer.details.afterHeader.summary": "Original summary"})
	assertSubmitted(t, submitEdit(client, map[string]any{"afterHeader.headline": "Changed", "footer.details.afterHeader.summary": "Changed summary"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Changed", "owner": "Trusted"}).
		AssertDatabaseHas("persisted_details", db.Values{"article_id": selected, "summary": "Changed summary"})
}

func TestPersistenceLoadsAndSavesRepeaterSlotFieldsOnTheParentRecord(t *testing.T) {
	article := persistedArticle{Title: "Original", Subtitle: new("Summary"), Owner: "Editor"}
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	notes := filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow).
		MutateDataBeforeFillUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			if fmt.Sprint(data["position"]) == "2" {
				data["position"] = 12
			}

			return data, nil
		})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &article, nil
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(notes).
			Schema([]filament.Component{forms.NewTextInput("body").BelowContent(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("body") == "" {
					return nil, nil
				}

				return []filament.Component{
					forms.NewTextInput("position").Integer(),
					schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content")}),
				}, nil
			})}).
			AboveContent([]filament.Component{forms.NewTextInput("title")}).
			BelowContent(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{forms.NewTextInput("subtitle")}, nil
			}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	note := persistedNote{Body: "Note", Position: 2}
	if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	annotation := persistedAnnotation{Content: "Original annotation"}
	if err := model.CreateRelated(client.Context(), &note, &annotation, "annotation"); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{
		"title": "Original", "subtitle": "Summary", "notes": []string{"0"},
		"notes.0._record": note.ID, "notes.0.body": "Note", "notes.0.position": 12, "notes.0.annotation.content": "Original annotation",
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state)
	state["title"], state["subtitle"], state["notes.0.position"] = "Changed", "New summary", 3
	state["notes.0.annotation.content"] = "Updated annotation"
	assertSubmitted(t, submitEdit(client, state))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Changed", "subtitle": "New summary", "owner": "Editor"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Note", "position": 3}).
		AssertDatabaseHas("persisted_annotations", db.Values{"note_id": note.ID, "content": "Updated annotation"})
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Changed", "subtitle": "New summary", "notes": []string{}}))
	client.AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
}

func TestPersistenceLoadsFixedHiddenSlotsWithoutResolvingDynamicSlotsAcrossRelationships(t *testing.T) {
	var selected int64
	witnesses := 0
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	dynamic := func(*filament.Context) ([]filament.Component, error) {
		t.Error("a hidden dynamic slot ran")
		return nil, nil
	}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(allow)).Schema([]filament.Component{
		schemas.NewSection("Billing").Key("billing").Hidden(true).
			AfterHeader([]filament.Component{forms.NewTextInput("headline").Attribute("title").SubmittedWhenHidden(true)}).
			Footer(dynamic).Schema([]filament.Component{
			schemas.NewSection("Details").Key("details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
				AfterHeader([]filament.Component{forms.NewTextInput("summary").SubmittedWhenHidden(true)}).Footer(dynamic),
		}),
		schemas.NewText("Witness").Content(func(ctx *filament.Context) (string, error) {
			if ctx.Get("afterHeader.headline") != "Trusted title" || ctx.Get("details.afterHeader.summary") != "Trusted summary" {
				t.Errorf("fixed hidden slot values were not loaded: %v", ctx.State.All())
			}
			witnesses++

			return "Loaded", nil
		}),
	}))
	article := persistedArticle{Title: "Trusted title", Owner: "Trusted"}
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	selected = article.ID
	details := persistedDetails{ArticleID: selected, Summary: "Trusted summary"}
	if err := model.Create(client.Context(), &details); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{})
	assertSubmitted(t, submitEdit(client, map[string]any{"afterHeader.headline": "Forged title", "details.afterHeader.summary": "Forged summary"}))
	if witnesses == 0 {
		t.Error("the loading witness did not run")
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Trusted title"}).
		AssertDatabaseHas("persisted_details", db.Values{"id": details.ID, "summary": "Trusted summary"})
}

func TestPersistenceIsolatesFormsAndAtomicallySavesTheirOwnedTrees(t *testing.T) {
	var selected int64
	denyDelete := false
	detailsDisabled := false
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	notes := filament.NewModelPersistence[persistedNote]().AuthorizeUsing(func(ctx *filament.Context, _ filament.PersistenceOperation) error {
		parent, err := ctx.ParentSubject[persistedArticle]()
		if err != nil || parent == nil || parent.ID == 0 {
			return fmt.Errorf("missing persisted parent: %w", err)
		}

		return nil
	})
	annotation := filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
		parent, err := ctx.ParentSubject[persistedNote]()
		if err != nil || parent == nil || parent.ID == 0 {
			return fmt.Errorf("missing persisted note: %w", err)
		}
		if operation == filament.PersistenceOperationDelete && denyDelete {
			return web.Errorf(http.StatusForbidden, "Deleting this note is forbidden.")
		}

		return nil
	})
	mapping := func() *filament.ModelPersistence[persistedArticle] {
		return filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(allow).
			Value("owner", "server")
	}
	fields := func() []filament.Component {
		return []filament.Component{
			forms.NewTextInput("headline").Attribute("title").Required(true),
			schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow)).Schema([]filament.Component{
				forms.NewTextInput("summary").Disabled(func(*filament.Context) (bool, error) { return detailsDisabled, nil }),
			}),
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(notes).Schema([]filament.Component{
				forms.NewTextInput("body").Required(true),
				schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(annotation).Schema([]filament.Component{forms.NewTextInput("content")}),
			}),
		}
	}
	client := newPage(t,
		forms.NewForm("create").Persistence(mapping().AfterSave(func(ctx *filament.Context) error {
			record, err := ctx.Subject[persistedArticle]()
			if err == nil {
				selected = record.ID
			}

			return err
		})).Schema(fields()),
		forms.NewForm("edit").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)

			return &record, err
		})).Persistence(mapping()).Schema(fields()),
		forms.NewForm("sibling").Persistence(mapping()).Schema(fields()),
		forms.NewForm("data").Schema([]filament.Component{forms.NewTextInput("headline")}),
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

func TestPersistenceClonesOwnedItemsAndTheirChildrenThroughAuthorizedCreates(t *testing.T) {
	for _, customSave := range []bool{false, true} {
		t.Run(fmt.Sprintf("customSave=%t", customSave), func(t *testing.T) {
			deny := true
			policy := filament.NewModelPersistence[conditionalNote]().
				AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
					if deny && operation == filament.PersistenceOperationCreate {
						return web.Errorf(http.StatusForbidden, "Cannot create")
					}

					return nil
				}).
				MutateDataBeforeCreateUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
					data["body"] = data["body"].(string) + " copy"

					return data, nil
				})
			customCreates := 0
			if customSave {
				policy.SaveUsing(func(ctx *filament.Context, data map[string]any) (*conditionalNote, error) {
					record, err := ctx.Subject[conditionalNote]()
					if err != nil {
						return nil, err
					}
					if record != nil {
						return record, model.Update(ctx, record, db.Values{"body": data["body"]})
					}
					parent, err := ctx.ParentSubject[conditionalCollectionArticle]()
					if err != nil {
						return nil, err
					}
					customCreates++
					record = &conditionalNote{Body: data["body"].(string)}

					return record, model.CreateRelated(ctx, parent, record, "notes")
				})
			}
			article := conditionalCollectionArticle{Title: "Original", Owner: "Editor"}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(ctx *filament.Context) (*conditionalCollectionArticle, error) {
				record, err := model.Find[conditionalCollectionArticle](ctx, article.ID)

				return &record, err
			})).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				forms.NewTextInput("title"),
				forms.NewRepeater("notes").Relationship[conditionalCollectionArticle, conditionalNote]("Notes").
					RelationshipPersistence(policy).Addable(false).Cloneable(true).Schema([]filament.Component{
					forms.NewTextInput("body"),
					forms.NewRepeater("annotations").Relationship[conditionalNote, persistedAnnotation]("Annotations").Schema([]filament.Component{
						forms.NewTextInput("content"),
					}),
				}),
			}))
			ctx := client.Context()
			other := conditionalCollectionArticle{Title: "Other", Owner: "Other"}
			if err := model.Create(ctx, &article); err != nil {
				t.Fatal(err)
			}
			if err := model.Create(ctx, &other); err != nil {
				t.Fatal(err)
			}
			note := conditionalNote{Body: "First"}
			foreign := conditionalNote{Body: "Foreign"}
			annotation := persistedAnnotation{Content: "Nested"}
			if err := model.CreateRelated(ctx, &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			if err := model.CreateRelated(ctx, &other, &foreign, "notes"); err != nil {
				t.Fatal(err)
			}
			if err := model.CreateRelated(ctx, &note, &annotation, "annotations"); err != nil {
				t.Fatal(err)
			}

			state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
			clone := func(state map[string]any) *webtest.Response {
				return client.PostJSON(methodsURL, call("form.notes", "clone", map[string]any{"item": "0"}, state))
			}
			clone(holding(state, map[string]any{"notes.0._record": foreign.ID})).AssertStatus(http.StatusNotFound)
			changes := clone(state).AssertOK().JSON[map[string]any]()["state"].(map[string]any)
			copied := changes["notes"].([]any)[1].(string)
			children := "notes." + copied + ".annotations"
			child := changes[children].([]any)[0].(string)
			if copied == "0" || child == "0" || changes["notes."+copied+"._record"] != nil || changes[children+"."+child+"._record"] != nil {
				t.Fatalf("expected fresh item keys and no record selectors, got %v", changes)
			}
			assertJSONEqual(t, changes[children+"."+child+".content"], "Nested")

			state = holding(state, changes)
			state["title"] = "Saved"
			submitEdit(client, state).AssertStatus(http.StatusForbidden)
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Original"}).
				AssertDatabaseCount("persisted_notes", 2).AssertDatabaseCount("persisted_annotations", 1)

			deny = false
			assertSubmitted(t, submitEdit(client, state))
			created, err := model.Related[conditionalNote](&article, "notes").Where("body", "=", "First copy").First(ctx)
			if err != nil {
				t.Fatal(err)
			}
			client.AssertDatabaseCount("persisted_notes", 3).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "First"}).
				AssertDatabaseCount("persisted_annotations", 2).AssertDatabaseHas("persisted_annotations", db.Values{"id": annotation.ID, "note_id": note.ID}).
				AssertDatabaseHas("persisted_annotations", db.Values{"note_id": created.ID, "content": "Nested"})
			if customSave && customCreates != 1 {
				t.Fatalf("got %d custom creates, want 1", customCreates)
			}
		})
	}
}

func TestPersistenceRetainsRelatedRowOrderAndRollsItBackOnDenial(t *testing.T) {
	for _, customSave := range []bool{false, true} {
		t.Run(fmt.Sprintf("customSave=%t", customSave), func(t *testing.T) {
			var selected int64
			denyDelete := false
			policy := filament.NewModelPersistence[persistedNote]().Value("position", int64(999)).
				AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
					if denyDelete && operation == filament.PersistenceOperationDelete {
						return web.Errorf(http.StatusForbidden, "Cannot delete")
					}

					return nil
				})
			if customSave {
				policy.SaveUsing(func(ctx *filament.Context, input struct {
					Body string `json:"body"`
				},
				) (*persistedNote, error) {
					record, err := ctx.Subject[persistedNote]()
					if err != nil {
						return nil, err
					}
					if record != nil {
						err = model.Update(ctx, record, db.Values{"body": input.Body})
					} else {
						parent, parentError := ctx.ParentSubject[persistedArticle]()
						if parentError != nil {
							return nil, parentError
						}
						record = &persistedNote{Body: input.Body}
						err = model.CreateRelated(ctx, parent, record, "notes")
					}

					return record, err
				})
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				forms.NewTextInput("title"),
				// RelationshipPersistence may come before Relationship.
				forms.NewRepeater("notes").DefaultItems(0).RelationshipPersistence(policy).Relationship[persistedArticle, persistedNote]("Notes").OrderColumn("position").
					SubmitUsing(func(_ *filament.Context, value any) (any, error) {
						slices.Reverse(value.([]any))
						return value, nil
					}).
					Schema([]filament.Component{forms.NewTextInput("body")}),
			}))
			ctx := client.Context()
			article := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(ctx, &article); err != nil {
				t.Fatal(err)
			}
			selected = article.ID
			first := persistedNote{ArticleID: article.ID, Body: "First", Position: 30}
			second := persistedNote{ArticleID: article.ID, Body: "Second", Position: 10}
			removed := persistedNote{ArticleID: article.ID, Body: "Removed", Position: 20}
			for _, record := range []*persistedNote{&first, &second, &removed} {
				if err := model.Create(ctx, record); err != nil {
					t.Fatal(err)
				}
			}
			state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
			if fmt.Sprint(state["notes.0._record"]) != fmt.Sprint(second.ID) || fmt.Sprint(state["notes.2._record"]) != fmt.Sprint(first.ID) {
				t.Fatalf("unexpected loaded order: %+v", state)
			}
			assertSubmitted(t, submitEdit(client, map[string]any{
				"title": "Saved", "notes": []string{"second", "new", "first"},
				"notes.first._record": first.ID, "notes.first.body": "First edited", "notes.first.position": "99",
				"notes.new.body": "New", "notes.new.position": "88",
				"notes.second._record": second.ID, "notes.second.body": "Second", "notes.second.position": "77",
			}))
			client.AssertDatabaseMissing("persisted_notes", db.Values{"id": removed.ID})
			state = client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
			if state["notes.0.body"] != "First edited" || state["notes.1.body"] != "New" || state["notes.2.body"] != "Second" {
				t.Fatalf("unexpected reloaded order: %+v", state)
			}
			denyDelete = true
			submitEdit(client, map[string]any{
				"title": "Must roll back", "notes": []string{"second", "first"},
				"notes.second._record": second.ID, "notes.second.body": "Second", "notes.second.position": "66",
				"notes.first._record": first.ID, "notes.first.body": "First", "notes.first.position": "55",
			}).AssertStatus(http.StatusForbidden)
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Saved"})
			records, err := model.Related[persistedNote](&article, "notes").OrderBy("position").Get(ctx)
			if err != nil {
				t.Fatal(err)
			}
			if len(records) != 3 || records[0].Body != "First edited" || records[1].Body != "New" || records[2].Body != "Second" || records[0].Position != 1 || records[1].Position != 2 || records[2].Position != 3 {
				t.Fatalf("unexpected persisted order: %+v", records)
			}
		})
	}
}

func TestPersistenceRejectsPrimaryKeyOrderColumns(t *testing.T) {
	client := newPage(t, forms.NewForm("form").
		Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "server")).
		Schema([]filament.Component{forms.NewTextInput("title"), forms.NewRepeater("notes").DefaultItems(0).
			OrderColumn("id").
			Relationship[persistedArticle, persistedNote]("Notes").
			Schema([]filament.Component{forms.NewTextInput("body")})}))
	article := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &persistedNote{ArticleID: article.ID, Body: "Original"}); err != nil {
		t.Fatal(err)
	}
	submit(client, map[string]any{"title": "Invalid", "notes": []string{"new"}, "notes.new.body": "Invalid"}).AssertStatus(http.StatusInternalServerError)
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseCount("persisted_notes", 1).
		AssertDatabaseHas("persisted_notes", db.Values{"body": "Original"})
}

func TestAnOrderColumnWithoutARelationshipStopsTheApp(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(
		filament.NewPage("settings").Content([]filament.Component{forms.NewForm("settings").Schema([]filament.Component{
			forms.NewRepeater("notes").DefaultItems(0).OrderColumn("position").Schema([]filament.Component{forms.NewTextInput("body")}),
		})}),
	))

	want := wantStartupError(`panel "admin", page "settings", form "settings", field "notes": it has OrderColumn without Relationship`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

func TestAKeyValueFieldWithARelationshipStopsTheApp(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(
		filament.NewPage("settings").Content([]filament.Component{forms.NewForm("settings").Schema([]filament.Component{
			forms.NewKeyValue("notes").Relationship[persistedArticle, persistedNote]("Notes"),
		})}),
	))

	want := wantStartupError(`panel "admin", page "settings", form "settings", field "notes": it has Relationship, which it doesn't support; use a Repeater to edit related records`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

func TestASingularRelationshipRejectsQueryAndRecordModifiers(t *testing.T) {
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	for name, details := range map[string]*filament.ModelPersistence[persistedDetails]{
		"query": filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow).
			ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedDetails]) *model.Builder[persistedDetails] {
				return query
			}),
		"records": filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow).
			ModifyRecordsUsing(func(_ *filament.Context, records []persistedDetails) ([]persistedDetails, error) { return records, nil }),
	} {
		t.Run(name, func(t *testing.T) {
			err := startupError(filament.NewPanel("admin").Pages(
				filament.NewPage("settings").Content([]filament.Component{forms.NewForm("settings").Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
					schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(details).Schema([]filament.Component{forms.NewTextInput("summary")}),
				})}),
			))

			if err == nil || !strings.Contains(err.Error(), "a singular relationship doesn't support ModifyQueryUsing() or ModifyRecordsUsing()") {
				t.Fatalf("got %v", err)
			}
		})
	}
}

type encryptedArticle struct {
	ID    int64
	Title string
	Owner crypt.Encrypted[string] `json:"-" db:"owner"`
}

func (encryptedArticle) TableName() string { return "persisted_articles" }

func TestPersistenceWritesNativeServerValuesWithoutEncodingThemAsJSON(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[encryptedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		Value("owner", func(*filament.Context) (crypt.Encrypted[string], error) { return crypt.NewEncrypted("server"), nil })).
		Schema([]filament.Component{forms.NewTextInput("title")}))
	assertSubmitted(t, submit(client, map[string]any{"title": "New", "owner": "browser"}))
	article, err := model.Query[encryptedArticle]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if article.Owner.Value != "server" {
		t.Fatal("the encrypted column did not round-trip")
	}
}

func TestPersistenceRejectsInvalidValueCallbacksWhenConfigured(t *testing.T) {
	for name, callback := range map[string]any{
		"nil":    (func(*filament.Context) (int64, error))(nil),
		"input":  func() (int64, error) { return 0, nil },
		"output": func(*filament.Context) int64 { return 0 },
	} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recovered := recover(); !strings.Contains(fmt.Sprint(recovered), "owner") {
					t.Fatalf("got %v, want a configuration error naming owner", recovered)
				}
			}()
			filament.NewModelPersistence[persistedArticle]().Value("owner", callback)
		})
	}
}

func TestPersistenceReplacesValuesForTheSameColumnWithoutRunningReplacedCallbacks(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		Value("owner", func(*filament.Context) (any, error) {
			return nil, errors.New("replaced value callback")
		}).
		Value("title", "Superseded title").
		Value("owner", "server").
		Value("title", func(*filament.Context) (string, error) { return "Server title", nil })).
		Schema([]filament.Component{forms.NewTextInput("headline").Attribute("title")}))

	assertSubmitted(t, submit(client, map[string]any{"headline": "Browser title", "owner": "forged"}))
	client.AssertDatabaseCount("persisted_articles", 1).
		AssertDatabaseHas("persisted_articles", db.Values{"owner": "server", "title": "Server title"})
}

func TestPersistenceValueReplacementPreservesPreviouslyConfiguredForms(t *testing.T) {
	mapping := filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		Value("owner", "first")
	first := forms.NewForm("first").Persistence(mapping).
		Schema([]filament.Component{forms.NewTextInput("headline").Attribute("title")})
	mapping.Value("owner", "second")
	client := newPage(t, first, forms.NewForm("second").Persistence(mapping).
		Schema([]filament.Component{forms.NewTextInput("headline").Attribute("title")}))

	for _, form := range []string{"first", "second"} {
		assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{
			"component": form, "method": "submit", "state": map[string]any{"headline": form},
		}))
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": form, "owner": form})
	}
	client.AssertDatabaseCount("persisted_articles", 2)
}

func TestPersistenceCreateUsingReplacesOnlyTheInsertAndReceivesTheMappedColumns(t *testing.T) {
	var received db.Values
	var created int64
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		Value("owner", "server").
		CreateUsing(func(ctx *filament.Context, article *persistedArticle, attributes db.Values) error {
			received = attributes
			if article.Title != "New" || article.Owner != "server" {
				return errors.New("the new record lacks its mapped attributes")
			}
			article.Title = "Created"

			return model.Create(ctx, article)
		}).
		AfterCreate(func(_ *filament.Context, _ map[string]any, article *persistedArticle) error {
			created = article.ID

			return nil
		})).
		Schema([]filament.Component{forms.NewTextInput("headline").Attribute("title")}))

	assertSubmitted(t, submit(client, map[string]any{"headline": "New"}))
	if diff := gocmp.Diff(db.Values{"title": "New", "owner": "server"}, received); diff != "" {
		t.Fatalf("CreateUsing attributes (-want +got):\n%s", diff)
	}
	client.AssertDatabaseCount("persisted_articles", 1).
		AssertDatabaseHas("persisted_articles", db.Values{"id": created, "title": "Created", "owner": "server"})
}

func TestPersistenceRejectsCreateUsingOnARelatedMapping(t *testing.T) {
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	details := filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow).
		CreateUsing(func(ctx *filament.Context, details *persistedDetails, _ db.Values) error {
			return model.Create(ctx, details)
		})
	err := startupError(filament.NewPanel("admin").Pages(
		filament.NewPage("settings").Content([]filament.Component{forms.NewForm("settings").Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
			schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(details).Schema([]filament.Component{forms.NewTextInput("summary")}),
		})}),
	))

	if err == nil || !strings.Contains(err.Error(), "related persistence cannot configure a CreateUsing hook") {
		t.Fatalf("got %v, want the CreateUsing configuration error", err)
	}
}

func TestPersistenceSaveUsingTakesPrecedenceOverCreateUsing(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		CreateUsing(func(*filament.Context, *persistedArticle, db.Values) error { return errors.New("replaced insert") }).
		SaveUsing(func(ctx *filament.Context, input struct {
			Title string `json:"title"`
		},
		) (*persistedArticle, error) {
			article := &persistedArticle{Title: input.Title, Owner: "custom"}

			return article, model.Create(ctx, article)
		})).
		Schema([]filament.Component{forms.NewTextInput("title")}))

	assertSubmitted(t, submit(client, map[string]any{"title": "New"}))
	client.AssertDatabaseCount("persisted_articles", 1).
		AssertDatabaseHas("persisted_articles", db.Values{"title": "New", "owner": "custom"})
}

func TestOnlyPostCommitFailuresReturnASuccessfulOrdinarySubmission(t *testing.T) {
	for _, stage := range []string{"before", "after", "after panic"} {
		t.Run(stage, func(t *testing.T) {
			failure := fmt.Errorf("failed %s commit", stage)
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
				Value("owner", func(*filament.Context) (any, error) {
					if stage == "before" {
						return nil, failure
					}

					return "server", nil
				}).AfterSave(func(*filament.Context) error {
				if stage == "after panic" {
					panic(failure)
				}

				return failure
			})).Schema([]filament.Component{forms.NewTextInput("title")}))
			response := submit(client, map[string]any{"title": "Article"})
			if stage == "before" {
				response.AssertStatus(http.StatusInternalServerError)
				client.AssertDatabaseCount("persisted_articles", 0)

				return
			}
			client.AssertDatabaseCount("persisted_articles", 1)
			assertSubmitted(t, response)
			if len(response.Reported) != 1 {
				t.Errorf("got %d reports, want one", len(response.Reported))
			}
		})
	}
}

func TestDirectFormsReturnAServerErrorForFailedButNotDeferredContinuations(t *testing.T) {
	client := newPage(t, forms.NewForm("form").SubmitDirectly(true).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		Value("owner", "server").
		AfterSave(func(*filament.Context) error {
			return &web.InputError{}
		})).Schema([]filament.Component{forms.NewTextInput("title")})).WithoutRedirects().WithHeader("X-Filament-Form", "form")
	ctx := client.Context()
	transaction, err := db.From(ctx).Begin(ctx)
	if err != nil {
		t.Fatal(err)
	}
	within := client.WithContext(func(request context.Context) context.Context { return transaction.Context(request) })
	within.PostJSON(editPage, map[string]any{"title": "Deferred"}).AssertRedirect(editPage)
	if err := transaction.Rollback(ctx); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("persisted_articles", 0)
	client.PostJSON(editPage, map[string]any{"title": "Committed"}).AssertInternalServerError()
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Committed"})
}

func TestPersistenceDefersContinuationUntilTheOutermostCommit(t *testing.T) {
	var continued int64
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		Value("owner", "server").
		AfterSave(func(ctx *filament.Context) error {
			record, err := ctx.Subject[persistedArticle]()
			if err == nil {
				continued = record.ID
			}

			return err
		})).Schema([]filament.Component{forms.NewTextInput("headline").Attribute("title")}))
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
	filament.FieldBase[*persistenceInput]
}

var _ filament.Field = (*persistenceInput)(nil)

func newPersistenceInput(name string) *persistenceInput {
	field := &persistenceInput{}
	field.FieldBase = filament.NewFieldBase(field, "text-input", name)

	return field
}

func (p *persistenceInput) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (p *persistenceInput) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"replace": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			record, err := ctx.Subject[persistedNote]()
			if err != nil {
				return nil, err
			}
			replacement := *record
			replacement.Body = "Replacement"
			ctx.Set("body", "Browser value")

			return nil, ctx.ReplaceSubject(&replacement)
		}),
	}
}

type persistenceLayout struct {
	filament.ComponentBase[*persistenceLayout]
}

func newPersistenceLayout() *persistenceLayout {
	component := &persistenceLayout{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component
}

func (p *persistenceLayout) Node() filament.Node { return filament.Node{Type: "section"} }

func TestPersistenceInfersAttributesThroughCustomComponentsAndFillsUnsubmittedFields(t *testing.T) {
	var selected int64
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		newPersistenceLayout().StatePath("content").Schema([]filament.Component{newPersistenceInput("title")}),
		forms.NewTextInput("owner").Submitted(false),
	}))
	record := persistedArticle{Title: "Original", Owner: "Protected"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"content.title": "Original", "owner": "Protected"})
	assertSubmitted(t, submitEdit(client, map[string]any{"content.title": "Updated", "owner": "Forged", "id": 900, "content.arbitrary": "forged"}))
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Updated", "owner": "Protected"})
}

func TestPersistenceSnapshotsDynamicSchemasBeforeSubmissionProjectionAndTransforms(t *testing.T) {
	for _, helper := range []bool{false, true} {
		t.Run(fmt.Sprint(helper), func(t *testing.T) {
			driver := forms.NewTextInput("title")
			if helper {
				driver.Submitted(false)
			} else {
				driver.SubmitUsing(func(*filament.Context, any) (any, error) { return "hidden", nil })
			}
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("title", "hidden")).Schema([]filament.Component{
				driver,
				schemas.NewSection("").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.Get("title") != "shown" {
						return nil, nil
					}

					return []filament.Component{forms.NewTextInput("owner")}, nil
				}),
			}))
			assertSubmitted(t, submit(client, map[string]any{"title": "shown", "owner": "Declared"}))
			client.AssertDatabaseHas("persisted_articles", db.Values{"title": "hidden", "owner": "Declared"})
		})
	}
}

type persistenceCollection struct {
	filament.FieldBase[*persistenceCollection]
	schema []filament.Component
}

var _ filament.Field = (*persistenceCollection)(nil)

func newPersistenceCollection(name string, schema []filament.Component) *persistenceCollection {
	field := &persistenceCollection{schema: schema}
	field.FieldBase = filament.NewFieldBase(field, "notes", name)

	return field
}

func (p *persistenceCollection) ItemSchema() *filament.Prop[*filament.Schema] {
	schema := filament.NewProp[*filament.Schema](filament.NewSchema(p.schema...))
	return &schema
}

func (p *persistenceCollection) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func TestPersistenceScopesCustomRelationshipDescendantsAndSnapshotsEachItem(t *testing.T) {
	var selected int64
	var existingSeen, newSeen bool
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	notes := newPersistenceCollection("notes", []filament.Component{
		newPersistenceInput("body").Label(func(ctx *filament.Context) (string, error) {
			parent, err := ctx.ParentSubject[persistedArticle]()
			if err != nil || parent == nil || parent.ID != selected {
				return "", fmt.Errorf("wrong parent: %w", err)
			}
			record, err := ctx.Subject[persistedNote]()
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
		forms.NewTextInput("driver").Default("hidden").Submitted(false),
		newPersistenceLayout().Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.Get("driver") != "shown" {
				return nil, nil
			}

			return []filament.Component{
				newPersistenceLayout().StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(allow)).Schema([]filament.Component{newPersistenceInput("content")}),
			}, nil
		}),
	}).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow))
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{notes}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	note := persistedNote{Body: "Original"}
	if err := model.CreateRelated(client.Context(), &record, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.itemIdentity", "_record").
		AssertProp("page.schema.0.schema.0.schema.0.type", "collection-item").
		AssertProp("page.schema.0.schema.0.schema.0.props", map[string]any{"item": "0"})
	assertSubmitted(t, submitEdit(client, map[string]any{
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
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("title").FillUsing(func(*filament.Context, any) (any, error) { fills++; return "shown", nil }),
		schemas.NewSection("").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			callbacks++
			if ctx.Get("title") != "shown" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("owner")}, nil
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

func TestRevealedFieldsFillFromTheirRecordsBeforeDefaultsOnLiveUpdatesAndDirectSave(t *testing.T) {
	article := persistedArticle{Title: "Stored", Owner: "Editor"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("show").Live(true).Submitted(false),
		schemas.NewSection("Fields").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") != "yes" {
				return nil, nil
			}

			return []filament.Component{
				forms.NewTextInput("headline").Attribute("title").Default("Fallback"),
				forms.NewTextInput("subtitle").Default("Fallback"),
				forms.NewTextInput("owner").Submitted(false).FillUsing(func(_ *filament.Context, value any) (any, error) {
					return fmt.Sprintf("By %v", value), nil
				}),
				schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
					Schema([]filament.Component{forms.NewTextInput("summary").Default("Fallback")}),
			}, nil
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	details := persistedDetails{ArticleID: article.ID, Summary: "Summary"}
	if err := model.Create(client.Context(), &details); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"show": ""})
	state := map[string]any{"show": "yes"}
	reveal := revealEdit(client, "show", state).AssertJSONPath("state", map[string]any{
		"headline": "Stored", "subtitle": nil, "owner": "By Editor", "details.summary": "Summary",
	})
	assertSubmitted(t, submitRevealed(client, reveal, state, "show"))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Stored", "subtitle": nil}).
		AssertDatabaseHas("persisted_details", db.Values{"id": details.ID, "summary": "Summary"})
}

func TestAHookReopeningFieldsKeepsBrowserEditsUnlessItWritesThem(t *testing.T) {
	subtitle := "Original"
	article := persistedArticle{Title: "Stored", Subtitle: &subtitle, Owner: "Editor"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("show").Live(true).Submitted(false),
		forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("show", "yes")
			if ctx.String("trigger") == "replace" {
				ctx.Set("title", "From hook")
			}

			return nil
		}),
		schemas.NewSection("Fields").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") != "yes" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("title"), forms.NewTextInput("subtitle").Default("Fallback")}, nil
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"show": "no", "trigger": "open", "title": "Edited", "subtitle": nil}
	client.PostJSON(methodsURL, update("show", state)).AssertOK().AssertJSONMissingPath("state")
	reveal := revealEdit(client, "trigger", state).AssertJSONPath("state", map[string]any{"show": "yes"})
	assertSubmitted(t, submitRevealed(client, reveal, state, "trigger"))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Edited", "subtitle": nil})
	state["trigger"] = "replace"
	assertSubmitted(t, submitRevealed(client, revealEdit(client, "trigger", state), state, "trigger"))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "From hook", "subtitle": nil})
}

func TestAWritingMethodRevealingAFieldThroughASiblingDefaultKeepsRetainedEdits(t *testing.T) {
	article := persistedArticle{Title: "Stored", Owner: "Editor"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		newConformanceTool("tool"),
		forms.NewTextInput("name").Submitted(false),
		schemas.NewSection("Switch").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("name") != "Filled" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("show").Default("yes").Submitted(false)}, nil
		}),
		schemas.NewSection("Fields").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") != "yes" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("title").Default("Fallback")}, nil
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"name": ""}
	client.PostJSON(methodsURL, call("form.tool", "fill", nil, state)).AssertOK().
		AssertJSONPath("state", map[string]any{"name": "Filled", "show": "yes", "title": "Stored"})
	state["title"] = "Edited"
	client.PostJSON(methodsURL, call("form.tool", "fill", nil, state)).AssertOK().
		AssertJSONPath("state", map[string]any{"name": "Filled", "show": "yes"})
}

func TestRevealedItemFieldsUseTheSelectedRecordAndDefaultOnlyForNewRows(t *testing.T) {
	article := persistedArticle{Title: "Article", Owner: "Editor"}
	first, second := persistedNote{Body: "First"}, persistedNote{Body: "Second"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("show").Live(true).Submitted(false),
		forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("show", "yes")
			if ctx.String("trigger") == "replace" {
				ctx.Set("notes", map[string]any{"0": map[string]any{"_record": first.ID}})
			}

			return nil
		}),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("/show") != "yes" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("body").Default("New")}, nil
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	for _, note := range []*persistedNote{&first, &second} {
		if err := model.CreateRelated(client.Context(), &article, note, "notes"); err != nil {
			t.Fatal(err)
		}
	}
	state := map[string]any{
		"show": "yes", "trigger": "open", "notes": []string{"0", "1", "new"},
		"notes.0._record": second.ID, "notes.1._record": first.ID, "notes.new._record": nil,
	}
	client.PostJSON(methodsURL, update("show", state)).AssertOK().AssertJSONPath("state", map[string]any{
		"notes.0.body": "Second", "notes.1.body": "First", "notes.new.body": "New",
	})
	state["show"] = "no"
	state["notes.0.body"] = "Edited"
	client.PostJSON(methodsURL, update("show", state)).AssertOK().AssertJSONMissingPath("state")
	assertSubmitted(t, submitEdit(client, state, "trigger"))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": second.ID, "body": "Edited"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": first.ID, "body": "First"}).
		AssertDatabaseHas("persisted_notes", db.Values{"body": "New"})

	// Reusing the browser key for another record must not move the edit with it.
	state["trigger"] = "replace"
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{
		"show": "yes", "notes": []string{"0"}, "notes.0._record": first.ID, "notes.0.body": "First",
	})
}

func TestPersistenceKeepsRootHelpersAndBrowserKeyScopesForRelatedSchemas(t *testing.T) {
	for _, nativeDriver := range []bool{false, true} {
		t.Run(fmt.Sprintf("native driver=%v", nativeDriver), func(t *testing.T) {
			var selected int64
			var deniedNote int64
			deleteChecks := 0
			driverFills := 0
			driver := forms.NewTextInput("driver").Default("SHOWN").Submitted(false).
				FillUsing(func(ctx *filament.Context, value any) (any, error) {
					driverFills++
					if nativeDriver && ctx.Get("driver") != value {
						t.Errorf("got driver source %v, want %v", ctx.Get("driver"), value)
					}

					return strings.ToLower(value.(string)), nil
				})
			if nativeDriver {
				driver.Attribute("body")
			}
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			authorizeAnnotation := func(ctx *filament.Context, operation filament.PersistenceOperation) error {
				if operation != filament.PersistenceOperationDelete {
					return nil
				}
				deleteChecks++
				record, err := ctx.Subject[persistedAnnotation]()
				if err != nil {
					return err
				}
				if record.NoteID == deniedNote {
					return web.Errorf(http.StatusForbidden, "Deleting this annotation is forbidden.")
				}

				return nil
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
				forms.NewTextInput("mode").Default("shown").Submitted(false),
				forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow)).Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if _, err := ctx.Subject[persistedNote](); err != nil {
						return nil, err
					}
					components := []filament.Component{driver}
					if ctx.Get("../../mode") != "shown" {
						return components, nil
					}
					switch ctx.Get("driver") {
					case "shown", "first", "second", "first edited", "second edited":
					default:
						return components, nil
					}

					return append(components,
						forms.NewTextInput("body"),
						schemas.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(authorizeAnnotation)).Schema([]filament.Component{forms.NewTextInput("content")}),
					), nil
				}),
			}))
			record := persistedArticle{Title: "Article", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			notes := []persistedNote{{Body: "First"}, {Body: "Second"}}
			for index := range notes {
				if err := model.CreateRelated(client.Context(), &record, &notes[index], "notes"); err != nil {
					t.Fatal(err)
				}
				annotation := persistedAnnotation{Content: notes[index].Body}
				if err := model.CreateRelated(client.Context(), &notes[index], &annotation, "annotation"); err != nil {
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
			assertSubmitted(t, submitEdit(client, map[string]any{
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
				submitEdit(client, map[string]any{"mode": "shown", "notes": []string{}}).AssertStatus(http.StatusForbidden)
				client.AssertDatabaseCount("persisted_notes", 2).AssertDatabaseCount("persisted_annotations", 2)
			}
			deniedNote = 0
			deleteChecks = 0
			assertSubmitted(t, submitEdit(client, map[string]any{"mode": "shown", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
			if deleteChecks != 2 {
				t.Fatalf("got %d descendant delete checks, want 2", deleteChecks)
			}
		})
	}
}

func TestPersistenceBindsRepeaterDeleteGuardsToTheRelatedRecordAndParent(t *testing.T) {
	var selected int64
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow)).
			Deletable(func(ctx *filament.Context) (bool, error) {
				record, err := ctx.Subject[persistedNote]()
				if err != nil {
					return false, err
				}
				parent, err := ctx.ParentSubject[persistedArticle]()
				if err != nil {
					return false, err
				}
				if record == nil || parent == nil || parent.ID != selected || record.ArticleID != parent.ID || parent.Title != "Article" {
					t.Error("delete guard lost the related note or its owning article")
					return false, nil
				}

				return record.Body != "Locked", nil
			}).Schema([]filament.Component{forms.NewTextInput("body")}),
	}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	notes := []persistedNote{{Body: "Locked"}, {Body: "Open"}}
	for index := range notes {
		if err := model.CreateRelated(client.Context(), &record, &notes[index], "notes"); err != nil {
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

func TestPersistenceRejectsASubmissionThatDropsAProtectedItemOrReordersPastReorderableFalse(t *testing.T) {
	var selected int64
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").OrderColumn("position").
			Deletable(func(ctx *filament.Context) (bool, error) { return ctx.String("body") != "locked", nil }).
			Reorderable(false).
			Schema([]filament.Component{forms.NewTextInput("body")}),
	}))
	ctx := client.Context()
	article := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(ctx, &article); err != nil {
		t.Fatal(err)
	}
	selected = article.ID
	notes := []persistedNote{{Body: "locked", Position: 1}, {Body: "first", Position: 2}, {Body: "second", Position: 3}}
	for index := range notes {
		if err := model.CreateRelated(ctx, &article, &notes[index], "notes"); err != nil {
			t.Fatal(err)
		}
	}
	locked, first, second := notes[0], notes[1], notes[2]
	submit := func(records ...persistedNote) *webtest.Response {
		state := map[string]any{}
		keys := []string{}
		for index, record := range records {
			key := strconv.Itoa(index)
			keys = append(keys, key)
			state["notes."+key+"._record"], state["notes."+key+".body"] = record.ID, record.Body
		}
		state["notes"] = keys

		return submitEdit(client, state)
	}
	bodies := func() []string {
		records, err := model.Related[persistedNote](&article, "notes").OrderBy("position").Get(ctx)
		if err != nil {
			t.Fatal(err)
		}
		bodies := []string{}
		for _, record := range records {
			bodies = append(bodies, record.Body)
		}

		return bodies
	}

	assertJSONEqual(t, assertErrors(t, submit(first, second), "notes")["notes"], "The items cannot be deleted.")
	assertJSONEqual(t, assertErrors(t, submit(locked, second, first), "notes")["notes"], "The items cannot be reordered.")
	if got := bodies(); !slices.Equal(got, []string{"locked", "first", "second"}) {
		t.Fatalf("got the notes %q, want them unchanged", got)
	}

	assertSubmitted(t, submit(locked, second))
	if got := bodies(); !slices.Equal(got, []string{"locked", "second"}) {
		t.Fatalf("got the notes %q, want the deletable note deleted", got)
	}
}

func TestPersistenceBoundsProtectedHelperFillsWhenSubmittingUnchangedState(t *testing.T) {
	var selected int64
	fills := 0
	fields := []filament.Component{forms.NewTextInput("body")}
	for index := range 3 {
		fields = append(fields, forms.NewTextInput(fmt.Sprintf("helper_%d", index)).
			Default("YES").Hidden(true).Submitted(false).
			FillUsing(func(_ *filament.Context, value any) (any, error) {
				fills++
				return strings.ToLower(value.(string)), nil
			}))
	}
	fields = append(fields, schemas.NewSection("Annotation").StatePath("annotation").
		Relationship[persistedNote, persistedAnnotation]("Annotation").
		RelationshipCondition(func(ctx *filament.Context) (bool, error) {
			for index := range 3 {
				if ctx.String(fmt.Sprintf("helper_%d", index)) != "yes" {
					t.Error("relationship condition lost a transformed protected helper")
					return false, nil
				}
			}

			return true, nil
		}).Schema([]filament.Component{forms.NewTextInput("content")}))
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema(fields),
	}))
	record := persistedArticle{Title: "Article", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	state := map[string]any{"notes": []string{"existing-0", "new-0", "existing-1", "new-1"}}
	for index := range 2 {
		note := persistedNote{Body: "Original"}
		if err := model.CreateRelated(client.Context(), &record, &note, "notes"); err != nil {
			t.Fatal(err)
		}
		state[fmt.Sprintf("notes.existing-%d._record", index)] = note.ID
		for _, kind := range []string{"existing", "new"} {
			state[fmt.Sprintf("notes.%s-%d.body", kind, index)] = kind
			state[fmt.Sprintf("notes.%s-%d.annotation.content", kind, index)] = fmt.Sprintf("%s %d", kind, index)
		}
	}
	client.Get(editPage).AssertOK()
	fills = 0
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
	page := filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("form").Schema([]filament.Component{
			forms.NewRepeater("plain").DefaultItems(0).Schema([]filament.Component{
				schemas.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]()),
			}),
		}),
	})
	err := startupError(filament.NewPanel("admin").Pages(page))
	if err == nil || !strings.Contains(err.Error(), "relationships cannot be nested inside a collection without its own relationship") {
		t.Fatalf("got startup error %v, want a relationship ownership error", err)
	}
}

func TestPersistencePreservesRelatedScopeReplacementsWhenStateChanges(t *testing.T) {
	var selected int64
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow)).Schema([]filament.Component{
			newPersistenceInput("body").Label(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[persistedNote]()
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
	if err := model.CreateRelated(client.Context(), &record, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.notes.browser.body", "method": "replace", "arguments": map[string]any{},
		"state": map[string]any{"notes": []string{"browser"}, "notes.browser._record": note.ID, "notes.browser.body": "Original"},
	}).AssertOK().AssertJSONPath("schema.0.schema.0.schema.0.props.label", "Replacement").
		AssertJSONPath("state", map[string]any{"notes.browser.body": "Browser value"})
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original"})
}

func TestPersistenceMatchesTransformedRowsByRecordSelectorBeforeUsingDefaults(t *testing.T) {
	for _, prepend := range []bool{true, false} {
		t.Run(fmt.Sprintf("prepend=%v", prepend), func(t *testing.T) {
			var selected int64
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
				forms.NewTextInput("mode").Default("enabled").Submitted(false),
				forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow)).
					SubmitUsing(func(_ *filament.Context, value any) (any, error) {
						items := value.([]any)
						added := map[string]any{"_record": nil, "body": "Plain", "note": "Injected"}
						if prepend {
							return append([]any{added}, items...), nil
						}

						return append(items, added), nil
					}).Schema([]filament.Component{
					forms.NewTextInput("kind").Default("PLAIN").Submitted(false).
						FillUsing(func(_ *filament.Context, value any) (any, error) {
							return strings.ToLower(value.(string)), nil
						}),
					schemas.NewSection("").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
						if ctx.Get("../../mode") != "enabled" {
							return nil, nil
						}
						switch ctx.Get("kind") {
						case "alt":
							return []filament.Component{forms.NewTextInput("note").Attribute("body")}, nil
						case "plain":
							return []filament.Component{forms.NewTextInput("body")}, nil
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
			if err := model.CreateRelated(client.Context(), &record, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"mode": "enabled", "notes": []string{"existing"}, "notes.existing._record": note.ID, "notes.existing.kind": "alt", "notes.existing.note": "Updated"}
			if !prepend {
				state["notes"] = []string{"existing", "original-new"}
				state["notes.original-new.kind"] = "alt"
				state["notes.original-new.note"] = "Original new"
			}
			assertSubmitted(t, submitEdit(client, state))
			client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Updated"}).AssertDatabaseHas("persisted_notes", db.Values{"body": "Plain"})
			if prepend {
				client.AssertDatabaseCount("persisted_notes", 2)
			} else {
				client.AssertDatabaseCount("persisted_notes", 3).AssertDatabaseHas("persisted_notes", db.Values{"body": "Original new"})
			}
		})
	}
}

func TestAPersistentFormTakesItsRootRecordFromItsSubjectAndAuthorizesReadingIt(t *testing.T) {
	var selected int64
	var reads []int64
	denyRead := false
	mapping := func() *filament.ModelPersistence[persistedArticle] {
		return filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
				record, err := ctx.Subject[persistedArticle]()
				if err != nil {
					return err
				}
				if operation == filament.PersistenceOperationRead {
					reads = append(reads, record.ID)
					if denyRead {
						return web.Errorf(http.StatusForbidden, "Reading this article is forbidden.")
					}
				}

				return nil
			}).
			Value("owner", "server")
	}
	fields := []filament.Component{forms.NewTextInput("title")}
	client := newPage(t,
		forms.NewForm("edit").
			Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)

				return &record, err
			})).
			Persistence(mapping()).
			Schema(fields),
		forms.NewForm("create").Subject(filament.NewSubject[persistedArticle]()).Persistence(mapping()).Schema(fields),
	)
	record := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	write := func(form string, title string) *webtest.Response {
		return client.PostJSON(methodsURL, map[string]any{"component": form, "method": "submit", "state": map[string]any{"title": title}})
	}

	assertSubmitted(t, write("edit", "Edited"))
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"id": record.ID, "title": "Edited"})
	if !slices.Contains(reads, record.ID) {
		t.Fatalf("got reads of %v, want a read of %d", reads, record.ID)
	}

	// A denied record keeps its status and never becomes a new record.
	denyRead = true
	write("edit", "Denied").AssertStatus(http.StatusForbidden)
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"id": record.ID, "title": "Edited"})
	denyRead = false

	// A type-only subject creates a record.
	assertSubmitted(t, write("create", "Created"))
	client.AssertDatabaseCount("persisted_articles", 2).AssertDatabaseHas("persisted_articles", db.Values{"title": "Created", "owner": "server"})
}

func TestAPersistentFormsSubjectMustResolveASavedRecord(t *testing.T) {
	client := newPage(t, forms.NewForm("form").
		Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
			return &persistedArticle{Title: "Unsaved", Owner: "server"}, nil
		})).
		Persistence(filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
		Schema([]filament.Component{forms.NewTextInput("title")}))

	// An unsaved record isn't shown as one to edit.
	client.Get(editPage).AssertStatus(http.StatusInternalServerError)
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "state": map[string]any{"title": "Created"}}).
		AssertStatus(http.StatusInternalServerError)
	client.AssertDatabaseCount("persisted_articles", 0)
}

func TestAPersistentFormsSubjectMustHaveItsModelsType(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("posts").Content([]filament.Component{
		forms.NewForm("post").
			Subject(filament.NewSubject[persistedNote]()).
			Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
			Schema([]filament.Component{forms.NewTextInput("title")}),
	})))

	want := wantStartupError(`panel "admin", page "posts", form "post": its Subject() doesn't have its Persistence() model's type`)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}
}

func TestAPersistenceValueCanBeAnExpressionTheServerEvaluatesWhenSaving(t *testing.T) {
	client := newPage(t, forms.NewForm("form").
		Persistence(filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
			Value("owner", filament.When(filament.State("title").Is("Secret"), "vault", "server"))).
		Schema([]filament.Component{forms.NewTextInput("title")}))

	assertSubmitted(t, submit(client, map[string]any{"title": "Secret"}))
	assertSubmitted(t, submit(client, map[string]any{"title": "Public", "owner": "forged"}))
	client.AssertDatabaseCount("persisted_articles", 2).
		AssertDatabaseHas("persisted_articles", db.Values{"title": "Secret", "owner": "vault"}).
		AssertDatabaseHas("persisted_articles", db.Values{"title": "Public", "owner": "server"})
}

func detailsRelationship[Self filament.Component](base *filament.ComponentBase[Self], order string) filament.Component {
	if order == "before" {
		base.StatePath("extra")
	}
	details := base.Relationship[persistedArticle, persistedDetails]("Details")
	if order == "after" {
		base.StatePath("extra")
	}

	return details
}

func TestAHasOneRelationshipLayoutDefaultsItsStatePathToTheRelationshipsName(t *testing.T) {
	for _, layout := range []string{"section", "fieldset", "group", "grid"} {
		t.Run(layout, func(t *testing.T) {
			var selected int64
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			details := func(order string) filament.Component {
				fields := []filament.Component{forms.NewTextInput("summary")}
				switch layout {
				case "fieldset":
					return detailsRelationship(&schemas.NewFieldset("Details").Schema(fields).ComponentBase, order)
				case "group":
					return detailsRelationship(&schemas.NewGroup(fields).ComponentBase, order)
				case "grid":
					return detailsRelationship(&schemas.NewGrid().Schema(fields).ComponentBase, order)
				default:
					return detailsRelationship(&schemas.NewSection("Details").Schema(fields).ComponentBase, order)
				}
			}
			form := func(key string, details filament.Component) *forms.Form {
				return forms.NewForm(key).
					Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
						record, err := model.Find[persistedArticle](ctx, selected)

						return &record, err
					})).
					Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).
					Schema([]filament.Component{forms.NewTextInput("title"), details})
			}
			client := newPage(t,
				form("form", details("")),
				// An explicit state path wins, whichever is called first.
				form("before", details("before")),
				form("after", details("after")),
			)
			record := persistedArticle{Title: "Launch", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			if err := model.CreateRelated(client.Context(), &record, &persistedDetails{Summary: "Original"}, "details"); err != nil {
				t.Fatal(err)
			}

			client.Get(editPage).AssertOK().
				AssertProp("page.schema.0.props.state", map[string]any{"title": "Launch", "details.summary": "Original"}).
				AssertProp("page.schema.0.schema.1.schema.0.key", "form.summary").
				AssertProp("page.schema.0.schema.1.schema.0.props.name", "details.summary").
				AssertProp("page.schema.1.props.state", map[string]any{"title": "Launch", "extra.summary": "Original"}).
				AssertProp("page.schema.2.props.state", map[string]any{"title": "Launch", "extra.summary": "Original"})

			assertSubmitted(t, submitEdit(client, map[string]any{"title": "Launch", "details.summary": "Edited"}))
			client.AssertDatabaseCount("persisted_details", 1).AssertDatabaseHas("persisted_details", db.Values{"article_id": record.ID, "summary": "Edited"})
		})
	}
}

func TestFilteredSiblingRepeatersOnlyDeleteOriginallyMatchingRecords(t *testing.T) {
	for _, reverse := range []bool{false, true} {
		t.Run(fmt.Sprintf("reverse=%t", reverse), func(t *testing.T) {
			article := persistedArticle{Title: "Original", Owner: "server"}
			notes := func(path, operator string) filament.Component {
				mapping := filament.NewModelPersistence[persistedNote]().ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedNote]) *model.Builder[persistedNote] {
					return query.Where("body", operator, "Draft")
				})

				return forms.NewRepeater(path).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(mapping).
					Schema([]filament.Component{forms.NewTextInput("body")})
			}
			fields := []filament.Component{notes("drafts", "="), notes("published", "!=")}
			if reverse {
				slices.Reverse(fields)
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
				return &article, nil
			})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema(fields))
			ctx := client.Context()
			if err := model.Create(ctx, &article); err != nil {
				t.Fatal(err)
			}
			draft := persistedNote{ArticleID: article.ID, Body: "Draft"}
			if err := model.Create(ctx, &draft); err != nil {
				t.Fatal(err)
			}
			if err := model.Create(ctx, &persistedNote{ArticleID: article.ID, Body: "Removed"}); err != nil {
				t.Fatal(err)
			}
			assertSubmitted(t, submitEdit(client, map[string]any{
				"drafts": []string{"old", "new"}, "drafts.old._record": draft.ID,
				"drafts.old.body": "Moved", "drafts.new.body": "New", "published": []string{},
			}))
			client.AssertDatabaseCount("persisted_notes", 2).
				AssertDatabaseHas("persisted_notes", db.Values{"id": draft.ID, "body": "Moved"}).
				AssertDatabaseHas("persisted_notes", db.Values{"article_id": article.ID, "body": "New"})
		})
	}
}

func TestRelatedHooksAndEarlierWritesRollBackWithoutAfterSave(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "Editor"}
	var failure string
	var events []string
	hook := func(ctx *filament.Context, event string) error {
		events = append(events, event)
		if err := model.Create(ctx, &persistedArticle{Title: event, Owner: "Audit"}); err != nil {
			return err
		}
		if failure == event {
			return errors.New("hook failed")
		}

		return nil
	}
	notes := filament.NewModelPersistence[persistedNote]().
		AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
			if failure == "later write" && operation == filament.PersistenceOperationDelete {
				return web.Errorf(http.StatusForbidden, "Cannot delete")
			}

			return nil
		}).
		AfterUpdate(func(ctx *filament.Context, _ map[string]any, _ *persistedNote) error {
			return hook(ctx, "update")
		}).
		AfterCreate(func(ctx *filament.Context, _ map[string]any, _ *persistedNote) error {
			return hook(ctx, "create")
		}).
		AfterDelete(func(ctx *filament.Context, _ *persistedNote) error {
			return hook(ctx, "delete")
		})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)

		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		AfterSave(func(ctx *filament.Context) error { return hook(ctx, "save") })).Schema([]filament.Component{
		forms.NewTextInput("title"),
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(notes).
			Schema([]filament.Component{forms.NewTextInput("body")}),
	}))
	ctx := client.Context()
	if err := model.Create(ctx, &article); err != nil {
		t.Fatal(err)
	}
	kept := persistedNote{Body: "Keep"}
	removed := persistedNote{Body: "Remove"}
	for _, note := range []*persistedNote{&kept, &removed} {
		if err := model.CreateRelated(ctx, &article, note, "notes"); err != nil {
			t.Fatal(err)
		}
	}
	state := map[string]any{
		"title": "Changed", "notes": []string{"kept", "new"}, "notes.kept._record": kept.ID,
		"notes.kept.body": "Updated", "notes.new.body": "New",
	}
	for _, test := range []struct {
		failure string
		status  int
		events  []string
	}{
		{"update", http.StatusInternalServerError, []string{"update"}},
		{"create", http.StatusInternalServerError, []string{"update", "create"}},
		{"delete", http.StatusInternalServerError, []string{"update", "create", "delete"}},
		{"later write", http.StatusForbidden, []string{"update", "create"}},
	} {
		failure, events = test.failure, nil
		submitEdit(client, state).AssertStatus(test.status)
		if diff := gocmp.Diff(test.events, events); diff != "" {
			t.Fatalf("hooks before %s failure differ (-want +got):\n%s", failure, diff)
		}
		client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).
			AssertDatabaseCount("persisted_notes", 2).AssertDatabaseHas("persisted_notes", db.Values{"id": kept.ID, "body": "Keep"}).
			AssertDatabaseHas("persisted_notes", db.Values{"id": removed.ID, "body": "Remove"})
	}
	failure, events = "", nil
	assertSubmitted(t, submitEdit(client, state))
	if diff := gocmp.Diff([]string{"update", "create", "delete", "save"}, events); diff != "" {
		t.Fatalf("hooks on success differ (-want +got):\n%s", diff)
	}
	client.AssertDatabaseCount("persisted_articles", 5)
}

func TestPersistenceRunsRelationshipDataQueryAndRecordHooksForARepeaterAndASection(t *testing.T) {
	var selected int64
	var events []string
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	notes := filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow).
		ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedNote]) *model.Builder[persistedNote] {
			return query.Where("body", "!=", "hidden")
		}).
		ModifyRecordsUsing(func(_ *filament.Context, records []persistedNote) ([]persistedNote, error) {
			slices.Reverse(records)

			return slices.DeleteFunc(records, func(record persistedNote) bool { return record.Body == "skipped" }), nil
		}).
		MutateDataBeforeFillUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["body"] = strings.ToUpper(data["body"].(string))

			return data, nil
		}).
		MutateDataBeforeCreateUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["body"] = data["body"].(string) + " (new)"

			return data, nil
		}).
		MutateDataBeforeSaveUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["body"] = data["body"].(string) + " (edited)"

			return data, nil
		}).
		AfterCreate(func(_ *filament.Context, _ map[string]any, record *persistedNote) error {
			events = append(events, "created "+record.Body)

			return nil
		}).
		AfterUpdate(func(_ *filament.Context, data map[string]any, record *persistedNote) error {
			events = append(events, "updated "+record.Body+" from "+data["body"].(string))

			return nil
		}).
		AfterDelete(func(_ *filament.Context, record *persistedNote) error {
			events = append(events, "deleted "+record.Body)

			return nil
		})
	details := filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow).
		MutateDataBeforeCreateUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["summary"] = strings.TrimSpace(data["summary"].(string))

			return data, nil
		}).
		AfterCreate(func(_ *filament.Context, _ map[string]any, record *persistedDetails) error {
			events = append(events, "created "+record.Summary)

			return nil
		})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewTextInput("title"),
		schemas.NewSection("Details").Key("details").StatePath("details").
			Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(details).
			Schema([]filament.Component{forms.NewTextInput("summary")}),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(notes).
			Schema([]filament.Component{forms.NewTextInput("body")}),
	}))
	ctx := client.Context()
	article := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(ctx, &article); err != nil {
		t.Fatal(err)
	}
	selected = article.ID
	records := map[string]*persistedNote{}
	for _, body := range []string{"first", "hidden", "removed", "skipped"} {
		records[body] = &persistedNote{ArticleID: article.ID, Body: body}
		if err := model.Create(ctx, records[body]); err != nil {
			t.Fatal(err)
		}
	}

	state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
	assertJSONEqual(t, []any{state["notes"], state["notes.0._record"], state["notes.0.body"], state["notes.1._record"], state["notes.1.body"]},
		[]any{[]any{"0", "1"}, records["removed"].ID, "REMOVED", records["first"].ID, "FIRST"})

	submitEdit(client, map[string]any{
		"title": "Forged", "details.summary": "Forged", "notes": []string{"forged"}, "notes.forged._record": records["skipped"].ID, "notes.forged.body": "Stolen",
	}).AssertStatus(http.StatusNotFound).AssertJSONPath("message", "db: no row in persisted_notes matched the query")
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": records["skipped"].ID, "body": "skipped"}).
		AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Original"}).AssertDatabaseCount("persisted_details", 0)
	// The details hook runs before the notes reject the selector and roll back the save.
	assertJSONEqual(t, events, []string{"created Forged"})
	events = nil

	assertSubmitted(t, submitEdit(client, map[string]any{
		"title": "Saved", "details.summary": " Summary ", "notes": []string{"first", "new"},
		"notes.first._record": records["first"].ID, "notes.first.body": "First", "notes.new.body": "Second",
	}))

	saved, err := model.Related[persistedNote](&article, "notes").OrderBy("id").Get(ctx)
	if err != nil {
		t.Fatal(err)
	}
	var bodies []string
	for _, record := range saved {
		bodies = append(bodies, record.Body)
	}
	if diff := gocmp.Diff([]string{"First (edited)", "hidden", "skipped", "Second (new)"}, bodies); diff != "" {
		t.Fatalf("the saved notes differ (-want +got):\n%s", diff)
	}
	client.AssertDatabaseHas("persisted_details", db.Values{"article_id": article.ID, "summary": "Summary"})
	slices.Sort(events)
	if diff := gocmp.Diff([]string{"created Second (new)", "created Summary", "deleted removed", "updated First (edited) from First (edited)"}, events); diff != "" {
		t.Fatalf("the hooks differ (-want +got):\n%s", diff)
	}
}
