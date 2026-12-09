package filamentlaravel_test

import (
	"fmt"
	"net/http"
	"strings"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

func TestRootAuthorizationAllowsOrdinaryOwnedRelationshipsAndTheirDescendants(t *testing.T) {
	var selected int64
	keepDetails := true
	fields := []filamentlaravel.Component{
		filamentlaravel.NewTextInput("title"),
		newPersistenceLayout().StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipCondition(func(*filamentlaravel.Context) (bool, error) { return keepDetails, nil }).Schema([]filamentlaravel.Component{
			newPersistenceInput("summary"),
		}),
		newPersistenceCollection("notes", []filamentlaravel.Component{
			newPersistenceInput("body"),
			newPersistenceLayout().StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filamentlaravel.Component{
				newPersistenceInput("content"),
			}),
		}).Relationship[persistedArticle, persistedNote]("Notes"),
	}
	root := filamentlaravel.NewPersistence[persistedArticle]().
		AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).Value("owner", "server")
	create := filamentlaravel.NewForm("create").Persistence(root.AfterSave(func(ctx *filamentlaravel.Context) error {
		record, err := ctx.Record[persistedArticle]()
		if err == nil {
			selected = record.ID
		}
		return err
	})).Schema(fields)
	edit := filamentlaravel.NewForm("edit").Persistence(root.RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Schema(fields)
	client := newPage(t, create, edit)
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "create", "method": "submit", "state": map[string]any{
		"title": "Created", "details.summary": "Details", "notes": []string{"new"},
		"notes.new.body": "Note", "notes.new.annotation.content": "Annotation",
	}}))
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseCount("persisted_details", 1).
		AssertDatabaseCount("persisted_notes", 1).AssertDatabaseCount("persisted_annotations", 1)
	if selected == 0 {
		t.Fatal("root was not saved")
	}

	note, err := model.Query[persistedNote]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.1.props.state", map[string]any{
		"title": "Created", "details.summary": "Details", "notes": []string{"0"}, "notes.0._record": note.ID,
		"notes.0.body": "Note", "notes.0.annotation.content": "Annotation",
	})
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "edit", "method": "submit", "state": map[string]any{
		"title": "Updated", "details.summary": "Updated details", "notes": []string{"existing"},
		"notes.existing._record": note.ID, "notes.existing.body": "Updated note", "notes.existing.annotation.content": "Updated annotation",
	}}))
	client.AssertDatabaseHas("persisted_details", db.Values{"summary": "Updated details"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Updated note"}).
		AssertDatabaseHas("persisted_annotations", db.Values{"note_id": note.ID, "content": "Updated annotation"})
	keepDetails = false
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "edit", "method": "submit", "state": map[string]any{
		"title": "Final", "details.summary": "Deleted", "notes": []string{},
	}}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Final"}).
		AssertDatabaseCount("persisted_details", 0).AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
}

func TestRootDenialProtectsCustomAndPermissiveChildPersistence(t *testing.T) {
	for _, operation := range []filamentlaravel.Operation{filamentlaravel.OperationRead, filamentlaravel.OperationCreate, filamentlaravel.OperationUpdate} {
		t.Run(string(operation), func(t *testing.T) {
			var selected int64
			childSaves := 0
			rootSaves := 0
			child := filamentlaravel.NewPersistence[persistedNote]().
				AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
				Save(func(ctx *filamentlaravel.Context, _ struct{ Body string }) (*persistedNote, error) {
					childSaves++
					return nil, fmt.Errorf("child save must not run")
				})
			root := filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(func(_ *filamentlaravel.Context, requested filamentlaravel.Operation) error {
				if requested == operation {
					return web.Errorf(http.StatusForbidden, "Root denied.")
				}
				return nil
			}).Save(func(*filamentlaravel.Context, struct{ Title string }) (*persistedArticle, error) {
				rootSaves++
				return nil, fmt.Errorf("root save must not run")
			})
			if operation != filamentlaravel.OperationCreate {
				root.RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})
			}
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(root).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("title"),
				filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", child).Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("body"),
					filamentlaravel.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
				}),
			}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &record, "notes", &note); err != nil {
				t.Fatal(err)
			}
			for _, state := range []map[string]any{
				{"title": "Forbidden", "notes": []string{"new"}, "notes.new.body": "Forbidden", "notes.new.annotation.content": "Forbidden"},
				{"title": "Forbidden", "notes": []string{"existing"}, "notes.existing._record": note.ID, "notes.existing.body": "Forbidden"},
				{"title": "Forbidden", "notes": []string{}},
			} {
				submit(client, state).AssertStatus(http.StatusForbidden)
			}
			if operation == filamentlaravel.OperationRead {
				client.Get(editPage).AssertStatus(http.StatusForbidden)
			}
			client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).
				AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "Original"}).
				AssertDatabaseCount("persisted_annotations", 0)
			if childSaves != 0 || rootSaves != 0 {
				t.Fatalf("denied root reached saves: root=%d child=%d", rootSaves, childSaves)
			}
		})
	}
}

func TestOptionalChildDenialsRollBackTheWholeOwnedTree(t *testing.T) {
	for _, denied := range []filamentlaravel.Operation{filamentlaravel.OperationRead, filamentlaravel.OperationCreate, filamentlaravel.OperationUpdate, filamentlaravel.OperationDelete} {
		t.Run(string(denied), func(t *testing.T) {
			var selected int64
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
				AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
				RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("title"),
				filamentlaravel.NewSection("").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary")}),
				filamentlaravel.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("body"),
					filamentlaravel.NewSection("").StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().
						AuthorizeUsing(func(_ *filamentlaravel.Context, operation filamentlaravel.Operation) error {
							if operation == denied {
								return web.Errorf(http.StatusForbidden, "Child denied.")
							}
							return nil
						})).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
				}),
			}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			details := persistedDetails{Summary: "Original"}
			if err := model.CreateRelated(client.Context(), &record, "details", &details); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &record, "notes", &note); err != nil {
				t.Fatal(err)
			}
			annotation := persistedAnnotation{Content: "Original"}
			if err := model.CreateRelated(client.Context(), &note, "annotation", &annotation); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"title": "Must roll back", "details.summary": "Must roll back", "notes": []string{"row"}, "notes.row._record": note.ID, "notes.row.body": "Must roll back", "notes.row.annotation.content": "Must roll back"}
			switch denied {
			case filamentlaravel.OperationCreate:
				delete(state, "notes.row._record")
			case filamentlaravel.OperationDelete:
				state["notes"] = []string{}
			}
			submit(client, state).AssertStatus(http.StatusForbidden)
			if denied == filamentlaravel.OperationRead {
				client.Get(editPage).AssertStatus(http.StatusForbidden)
			}
			client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).
				AssertDatabaseCount("persisted_details", 1).AssertDatabaseHas("persisted_details", db.Values{"summary": "Original"}).
				AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "Original"}).
				AssertDatabaseCount("persisted_annotations", 1).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Original"})
		})
	}
}

func TestChildCustomSavesNeedNoAuthorizerAndDoNotAuthorizeAReusedRootPolicy(t *testing.T) {
	var selected int64
	saves := 0
	rootResolutions := 0
	child := filamentlaravel.NewPersistence[persistedNote]().Save(func(ctx *filamentlaravel.Context, input struct{ Body string }) (*persistedNote, error) {
		saves++
		parent, err := ctx.ParentRecord[persistedArticle]()
		if err != nil || parent == nil || parent.ID != selected {
			return nil, fmt.Errorf("wrong owner: %v: %w", parent, err)
		}
		record, err := ctx.Record[persistedNote]()
		if err != nil {
			return nil, err
		}
		if record == nil {
			record = &persistedNote{Body: "Custom " + input.Body}
			return record, model.CreateRelated(ctx, parent, "notes", record)
		}
		return record, model.Update(ctx, record, db.Values{"body": "Custom " + input.Body})
	})
	client := newPage(t,
		filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
			AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
			RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", child).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("body"),
				filamentlaravel.NewSection("").StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().Value("content", "Server")).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
			}),
		}),
		filamentlaravel.NewForm("reused").Persistence(child.RecordUsing(func(ctx *filamentlaravel.Context) (*persistedNote, error) {
			rootResolutions++
			record, err := model.Query[persistedNote]().First(ctx)
			return &record, err
		})).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body")}),
		filamentlaravel.NewForm("missing").Persistence(filamentlaravel.NewPersistence[persistedNote]()).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body")}),
	)
	record := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	assertSubmitted(t, submit(client, map[string]any{"notes": []string{"row"}, "notes.row.body": "create", "notes.row.annotation.content": "Forged"}))
	note, err := model.Query[persistedNote]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("persisted_notes", db.Values{"body": "Custom create"}).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Server"})
	assertSubmitted(t, submit(client, map[string]any{"notes": []string{"row"}, "notes.row._record": note.ID, "notes.row.body": "update", "notes.row.annotation.content": "Forged"}))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Custom update"})
	for _, form := range []string{"reused", "missing"} {
		client.PostJSON(methodsURL, map[string]any{"component": form, "method": "submit", "state": map[string]any{"body": "Forbidden"}}).AssertStatus(http.StatusInternalServerError)
	}
	if saves != 2 {
		t.Fatalf("got %d custom saves, want 2", saves)
	}
	if rootResolutions != 0 {
		t.Fatalf("got %d root resolutions without explicit root authorization, want 0", rootResolutions)
	}
	client.AssertDatabaseCount("persisted_notes", 1)
}

func TestPassiveBindingsScopeRelationshipsWithoutAutomaticallyFillingOrWritingThem(t *testing.T) {
	for _, childChecks := range []bool{false, true} {
		t.Run(fmt.Sprintf("child checks=%v", childChecks), func(t *testing.T) {
			var selected int64
			deny := false
			rootAllowed := true
			details := filamentlaravel.NewSection("").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details")
			if childChecks {
				details.Relationship[persistedArticle]("Details", filamentlaravel.NewPersistence[persistedDetails]().AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error {
					if deny {
						return web.Errorf(http.StatusForbidden, "Child denied.")
					}
					return nil
				}))
			}
			details.Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary").Label(func(ctx *filamentlaravel.Context) (string, error) {
				record, err := ctx.Record[persistedDetails]()
				if err != nil || record == nil || record.ArticleID != selected {
					return "", fmt.Errorf("incorrect owned record: %v: %w", record, err)
				}
				return record.Summary, nil
			})})
			client := newPage(t, filamentlaravel.NewForm("form").Binding(filamentlaravel.NewBinding[persistedArticle]().
				RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					if !rootAllowed {
						return nil, web.Errorf(http.StatusForbidden, "Root denied by application resolver.")
					}
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).Schema([]filamentlaravel.Component{details}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			related := persistedDetails{Summary: "Protected"}
			if err := model.CreateRelated(client.Context(), &record, "details", &related); err != nil {
				t.Fatal(err)
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"details.summary": ""}).
				AssertProp("page.schema.0.schema.0.schema.0.props.label", "Protected")
			assertSubmitted(t, submit(client, map[string]any{"details.summary": "Browser edit"}))
			client.AssertDatabaseHas("persisted_details", db.Values{"id": related.ID, "summary": "Protected"})
			if childChecks {
				deny = true
				client.Get(editPage).AssertStatus(http.StatusForbidden)
			}
			deny = false
			rootAllowed = false
			client.Get(editPage).AssertStatus(http.StatusForbidden)
		})
	}
}

func TestOrdinaryRelationshipsRetainNativeCardinalityAndRelatedTypeChecks(t *testing.T) {
	for name, component := range map[string]filamentlaravel.Component{
		"singular collection": filamentlaravel.NewSection("").StatePath("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body")}),
		"collection singular": filamentlaravel.NewRepeater("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary")}),
		"wrong related type":  filamentlaravel.NewSection("").StatePath("details").Relationship[persistedArticle, persistedAnnotation]("Details").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
	} {
		t.Run(name, func(t *testing.T) {
			var selected int64
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
				AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).
				RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).Schema([]filamentlaravel.Component{component}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			client.Get(editPage).AssertStatus(http.StatusInternalServerError)
			client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseCount("persisted_details", 0).
				AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
		})
	}
}

func TestRelationshipPoliciesRejectNilOrMultipleArguments(t *testing.T) {
	for _, collection := range []bool{false, true} {
		for _, policies := range [][]*filamentlaravel.Persistence[persistedNote]{
			{nil},
			{filamentlaravel.NewPersistence[persistedNote](), filamentlaravel.NewPersistence[persistedNote]()},
		} {
			t.Run(fmt.Sprintf("collection=%v policies=%d", collection, len(policies)), func(t *testing.T) {
				var component filamentlaravel.Component = filamentlaravel.NewSection("").StatePath("notes").Relationship[persistedArticle]("Notes", policies...)
				if collection {
					component = filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", policies...).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body")})
				}
				err := startupError(filamentlaravel.NewPanel("admin").Pages(filamentlaravel.NewPage("edit").Schema([]filamentlaravel.Component{filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{component})})))
				if err == nil || !strings.Contains(err.Error(), "zero or one non-nil persistence policy") {
					t.Fatalf("got %v, want invalid relationship policy configuration", err)
				}
			})
		}
	}
}
