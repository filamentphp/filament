package filament_test

import (
	"errors"
	"fmt"
	"net/http"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/validation"
	"go.laravel.com/web"
)

func TestOmittedRootAndOwnedFieldsStillPersistTheirDefaults(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("owner"),
		forms.NewTextInput("title").Default("Draft"),
		schemas.NewSection("Details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{
			forms.NewTextInput("summary").Default("Summary"),
		}),
	}))
	assertSubmitted(t, submit(client, map[string]any{"owner": "Editor"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"owner": "Editor", "title": "Draft"}).
		AssertDatabaseHas("persisted_details", db.Values{"summary": "Summary"})
}

func TestRootAuthorizationAllowsOrdinaryOwnedRelationshipsAndTheirDescendants(t *testing.T) {
	var selected int64
	keepDetails := true
	fields := []filament.Component{
		forms.NewTextInput("title"),
		newPersistenceLayout().StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipCondition(func(*filament.Context) (bool, error) { return keepDetails, nil }).Schema([]filament.Component{
			newPersistenceInput("summary"),
		}),
		newPersistenceCollection("notes", []filament.Component{
			newPersistenceInput("body"),
			newPersistenceLayout().StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{
				newPersistenceInput("content"),
			}),
		}).Relationship[persistedArticle, persistedNote]("Notes"),
	}
	root := filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "server")
	create := forms.NewForm("create").Persistence(root.AfterSave(func(ctx *filament.Context) error {
		record, err := ctx.Subject[persistedArticle]()
		if err == nil {
			selected = record.ID
		}

		return err
	})).Schema(fields)
	edit := forms.NewForm("edit").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(root).Schema(fields)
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
	}}).AssertJSONFragment(map[string]any{"details.summary": "Updated details", "notes.0.annotation.content": "Updated annotation"}))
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

func TestPersistentModalBaselinesBelongToTheirFullSurfacePath(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "server"}
	editor := articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"))
	modal := schemas.NewModal().Key("shared").Lazy(false).Schema([]filament.Component{editor})
	details := forms.NewForm("details").Surface("edit", modal).Surface("review", modal)
	outer := schemas.NewModal().Lazy(false).Schema([]filament.Component{details, forms.NewForm("summary").Surface("edit", modal)})
	client := newPage(t, actions.NewAction("first").Modal(outer), actions.NewAction("second").Modal(outer))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.surfaces.modal.content.schema.0.surfaces.edit.content.schema.0.props.editBaseline")
	save := func(action, owner, surface string) map[string]any {
		child := call("form", "submit", map[string]any{}, map[string]any{"title": "Edited"})
		child["editBaseline"] = baseline
		request := call(owner, "surface", map[string]any{"surface": surface, "key": "shared", "request": child}, map[string]any{})

		return call(action, "surface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
	}
	client.PostJSON(methodsURL, save("second", "details", "edit")).AssertOK().AssertJSONPath("result.result.conflict.reason", "reload")
	client.PostJSON(methodsURL, save("first", "summary", "edit")).AssertOK().AssertJSONPath("result.result.conflict.reason", "reload")
	client.PostJSON(methodsURL, save("first", "details", "review")).AssertOK().AssertJSONPath("result.result.conflict.reason", "reload")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"})
	client.PostJSON(methodsURL, save("first", "details", "edit")).AssertOK().AssertJSONPath("result.result.submitted.state.title", "Edited")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited"})
}

func TestAnOpenPersistentEditorReloadsRelatedSelectorsForItsNextSave(t *testing.T) {
	article := persistedArticle{Title: "Draft", Owner: "server"}
	editor := forms.NewForm("editor").ProtectAgainstConflicts(true).Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)

		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body")}),
	})
	client := newPage(t, actions.NewAction("open").Modal(schemas.NewModal().CloseAfterSubmit(false).Schema([]filament.Component{editor})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	child := call("editor", "submit", map[string]any{}, map[string]any{"notes": []string{"new"}, "notes.new.body": "First"})
	prepared := client.PostJSON(methodsURL, call("open", "prepareSurface", map[string]any{"surface": "modal"}, nil)).AssertOK().JSON[map[string]any]()
	child["editBaseline"] = prepared["result"].(map[string]any)["schema"].([]any)[0].(map[string]any)["props"].(map[string]any)["editBaseline"]
	request := call("open", "surface", map[string]any{"surface": "modal", "key": "modal", "request": child}, nil)
	response := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.completion.close", false).JSON[struct {
		Result struct {
			Submitted struct {
				State        map[string]any `json:"state"`
				EditBaseline string         `json:"editBaseline"`
			} `json:"submitted"`
		} `json:"result"`
	}]()
	note, err := model.Query[persistedNote]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	state := response.Result.Submitted.State
	if state["notes.0._record"] == nil {
		t.Fatalf("missing saved selector in %v", state)
	}
	state["notes.0.body"] = "Second"
	child["state"] = state
	child["editBaseline"] = response.Result.Submitted.EditBaseline
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.completion.close", false)
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Second"})
}

func TestARejectedHandoffAfterCreationReportsTheSaveInsteadOfValidationErrors(t *testing.T) {
	editor := forms.NewForm("editor").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "server")).
		Schema([]filament.Component{forms.NewTextInput("title")})
	var invalid validation.Errors
	invalid.Add("title", "Rejected")
	rejected := &web.InputError{Fields: invalid}
	modal := schemas.NewModal().Schema([]filament.Component{editor}).ApplyUsing("editor", func(*filament.Context, map[string]string, any) (any, error) {
		return nil, rejected
	})
	client := newPage(t, actions.NewAction("create").Modal(modal))
	child := call("editor", "submit", map[string]any{}, map[string]any{"title": "Private"})
	client.PostJSON(methodsURL, call("create", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": child}, nil)).
		AssertOK().AssertReported(rejected).AssertExactJSON(map[string]any{"result": map[string]any{"result": nil, "savedWithoutReload": true}})
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"title": "Private"})
}

func TestAReadDeniedAfterCreationReportsTheSaveWithoutExposingTheRecord(t *testing.T) {
	denied := web.Errorf(http.StatusForbidden, "Cannot read the article")
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
			if operation == filament.PersistenceOperationRead {
				return denied
			}

			return nil
		}).Value("owner", "server")).Schema([]filament.Component{forms.NewTextInput("title")}))
	submit(client, map[string]any{"title": "Private"}).AssertOK().AssertReported(denied).
		AssertExactJSON(map[string]any{"result": nil, "savedWithoutReload": true})
	client.AssertDatabaseCount("persisted_articles", 1).AssertDatabaseHas("persisted_articles", db.Values{"title": "Private"})
}

func TestRootDenialProtectsCustomAndPermissiveChildPersistence(t *testing.T) {
	for _, operation := range []filament.PersistenceOperation{filament.PersistenceOperationRead, filament.PersistenceOperationCreate, filament.PersistenceOperationUpdate} {
		t.Run(string(operation), func(t *testing.T) {
			var selected int64
			childSaves := 0
			rootSaves := 0
			child := filament.NewModelPersistence[persistedNote]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
				SaveUsing(func(ctx *filament.Context, _ struct{ Body string }) (*persistedNote, error) {
					childSaves++
					return nil, errors.New("child save must not run")
				})
			root := filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(_ *filament.Context, requested filament.PersistenceOperation) error {
				if requested == operation {
					return web.Errorf(http.StatusForbidden, "Root denied.")
				}

				return nil
			}).SaveUsing(func(*filament.Context, struct{ Title string }) (*persistedArticle, error) {
				rootSaves++
				return nil, errors.New("root save must not run")
			})
			subject := filament.NewSubject[persistedArticle]()
			if operation != filament.PersistenceOperationCreate {
				subject.ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})
			}
			client := newPage(t, forms.NewForm("form").Subject(subject).Persistence(root).Schema([]filament.Component{
				forms.NewTextInput("title"),
				forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(child).Schema([]filament.Component{
					forms.NewTextInput("body"),
					schemas.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content")}),
				}),
			}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &record, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			for _, state := range []map[string]any{
				{"title": "Forbidden", "notes": []string{"new"}, "notes.new.body": "Forbidden", "notes.new.annotation.content": "Forbidden"},
				{"title": "Forbidden", "notes": []string{"existing"}, "notes.existing._record": note.ID, "notes.existing.body": "Forbidden"},
				{"title": "Forbidden", "notes": []string{}},
			} {
				if operation == filament.PersistenceOperationUpdate {
					submitEdit(client, state).AssertStatus(http.StatusForbidden).AssertHeaderMissing("X-Filament-Edit-Refusal")
				} else {
					submit(client, state).AssertStatus(http.StatusForbidden)
				}
			}
			if operation == filament.PersistenceOperationRead {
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
	for _, denied := range []filament.PersistenceOperation{filament.PersistenceOperationRead, filament.PersistenceOperationCreate, filament.PersistenceOperationUpdate, filament.PersistenceOperationDelete} {
		t.Run(string(denied), func(t *testing.T) {
			var selected int64
			var revoked bool
			client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				forms.NewTextInput("title"),
				schemas.NewSection("").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{forms.NewTextInput("summary")}),
				forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
					forms.NewTextInput("body"),
					schemas.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").
						RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().
							AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
								if revoked && operation == denied {
									return web.Errorf(http.StatusForbidden, "Child denied.")
								}

								return nil
							})).Schema([]filament.Component{forms.NewTextInput("content")}),
				}),
			}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			details := persistedDetails{Summary: "Original"}
			if err := model.CreateRelated(client.Context(), &record, &details, "details"); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &record, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			annotation := persistedAnnotation{Content: "Original"}
			if err := model.CreateRelated(client.Context(), &note, &annotation, "annotation"); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"title": "Must roll back", "details.summary": "Must roll back", "notes": []string{"row"}, "notes.row._record": note.ID, "notes.row.body": "Must roll back", "notes.row.annotation.content": "Must roll back"}
			switch denied {
			case filament.PersistenceOperationCreate:
				delete(state, "notes.row._record")
			case filament.PersistenceOperationDelete:
				state["notes"] = []string{}
			}
			baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
			revoked = true
			response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}).AssertStatus(http.StatusForbidden)
			if denied == filament.PersistenceOperationRead {
				response.AssertHeaderMissing("X-Filament-Edit-Refusal")
				client.Get(editPage).AssertStatus(http.StatusForbidden)
			} else {
				response.AssertHeader("X-Filament-Edit-Refusal", "operation")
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
	child := filament.NewModelPersistence[persistedNote]().SaveUsing(func(ctx *filament.Context, input struct{ Body string }) (*persistedNote, error) {
		saves++
		parent, err := ctx.ParentSubject[persistedArticle]()
		if err != nil || parent == nil || parent.ID != selected {
			return nil, fmt.Errorf("wrong owner: %v: %w", parent, err)
		}
		record, err := ctx.Subject[persistedNote]()
		if err != nil {
			return nil, err
		}
		if record == nil {
			record = &persistedNote{Body: "Custom " + input.Body}
			return record, model.CreateRelated(ctx, parent, record, "notes")
		}

		return record, model.Update(ctx, record, db.Values{"body": "Custom " + input.Body})
	})
	client := newPage(t,
		forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Persistence(filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(child).Schema([]filament.Component{
				forms.NewTextInput("body"),
				schemas.NewSection("").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().Value("content", "Server")).Schema([]filament.Component{forms.NewTextInput("content")}),
			}),
		}),
	)
	record := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	assertSubmitted(t, submitEdit(client, map[string]any{"notes": []string{"row"}, "notes.row.body": "create", "notes.row.annotation.content": "Forged"}))
	note, err := model.Query[persistedNote]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("persisted_notes", db.Values{"body": "Custom create"}).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Server"})
	assertSubmitted(t, submitEdit(client, map[string]any{"notes": []string{"row"}, "notes.row._record": note.ID, "notes.row.body": "update", "notes.row.annotation.content": "Forged"}))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Custom update"})
	invalid := newPage(t,
		forms.NewForm("reused").Subject(filament.NewSubject[persistedNote]().ResolveUsing(func(ctx *filament.Context) (*persistedNote, error) {
			rootResolutions++
			record, err := model.Query[persistedNote]().First(ctx)

			return &record, err
		})).Persistence(child).Schema([]filament.Component{forms.NewTextInput("body")}),
		forms.NewForm("missing").Persistence(filament.NewModelPersistence[persistedNote]()).Schema([]filament.Component{forms.NewTextInput("body")}),
	)
	for _, form := range []string{"reused", "missing"} {
		invalid.PostJSON(methodsURL, map[string]any{"component": form, "method": "submit", "state": map[string]any{"body": "Forbidden"}}).AssertStatus(http.StatusInternalServerError)
	}
	if saves != 2 {
		t.Fatalf("got %d custom saves, want 2", saves)
	}
	if rootResolutions != 0 {
		t.Fatalf("got %d root resolutions without explicit root authorization, want 0", rootResolutions)
	}
	client.AssertDatabaseCount("persisted_notes", 1)
}

func TestPassiveSubjectsScopeRelationshipsWithoutAutomaticallyFillingOrWritingThem(t *testing.T) {
	for _, childChecks := range []bool{false, true} {
		t.Run(fmt.Sprintf("child checks=%v", childChecks), func(t *testing.T) {
			var selected int64
			deny := false
			rootAllowed := true
			details := schemas.NewSection("").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details")
			if childChecks {
				details.Relationship[persistedArticle, persistedDetails]("Details").
					RelationshipPersistence(filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error {
						if deny {
							return web.Errorf(http.StatusForbidden, "Child denied.")
						}

						return nil
					}))
			}
			details.Schema([]filament.Component{forms.NewTextInput("summary").Label(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[persistedDetails]()
				if err != nil || record == nil || record.ArticleID != selected {
					return "", fmt.Errorf("incorrect owned record: %v: %w", record, err)
				}

				return record.Summary, nil
			})})
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().
				ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
					if !rootAllowed {
						return nil, web.Errorf(http.StatusForbidden, "Root denied by application resolver.")
					}
					record, err := model.Find[persistedArticle](ctx, selected)

					return &record, err
				})).Schema([]filament.Component{details}))
			record := persistedArticle{Title: "Original", Owner: "server"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			related := persistedDetails{Summary: "Protected"}
			if err := model.CreateRelated(client.Context(), &record, &related, "details"); err != nil {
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
	for name, component := range map[string]filament.Component{
		"singular collection": schemas.NewSection("").StatePath("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body")}),
		"collection singular": forms.NewRepeater("details").DefaultItems(0).Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{forms.NewTextInput("summary")}),
		"wrong related type":  schemas.NewSection("").StatePath("details").Relationship[persistedArticle, persistedAnnotation]("Details").Schema([]filament.Component{forms.NewTextInput("content")}),
	} {
		t.Run(name, func(t *testing.T) {
			var selected int64
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{component}))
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

func TestAMismatchedNilOrUnboundRelationshipPersistenceStopsTheApp(t *testing.T) {
	for name, want := range map[string]string{
		"nil":        "its RelationshipPersistence is nil",
		"mismatched": "its RelationshipPersistence is a *filament.ModelPersistence[github.com/filamentphp/filament-laravel-go_test.persistedAnnotation], but its Relationship needs a *filament.ModelPersistence[github.com/filamentphp/filament-laravel-go_test.persistedNote]",
		"unbound":    "it has RelationshipPersistence without Relationship",
	} {
		for _, collection := range []bool{false, true} {
			t.Run(fmt.Sprintf("%s collection=%v", name, collection), func(t *testing.T) {
				section := schemas.NewSection("").StatePath("notes")
				repeater := forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")})
				switch name {
				case "nil":
					section.RelationshipPersistence((*filament.ModelPersistence[persistedNote])(nil)).Relationship[persistedArticle, persistedNote]("Notes")
					repeater.Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence((*filament.ModelPersistence[persistedNote])(nil))
				case "mismatched":
					section.RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]()).Relationship[persistedArticle, persistedNote]("Notes")
					repeater.Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]())
				default:
					section.RelationshipPersistence(filament.NewModelPersistence[persistedNote]())
					repeater.RelationshipPersistence(filament.NewModelPersistence[persistedNote]())
				}
				var component filament.Component = section
				at := `a "section" component: `
				if collection {
					component, at = repeater, `field "notes": `
				}
				err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Schema([]filament.Component{component})})))
				if err == nil || !strings.Contains(err.Error(), at+want) {
					t.Fatalf("got %v, want %s%s", err, at, want)
				}
			})
		}
	}
}
