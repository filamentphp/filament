package filament_test

import (
	"errors"
	"fmt"
	"net/http"
	"reflect"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type conditionalArticle struct {
	ID    int64          `json:"id"`
	Title string         `json:"title"`
	Owner string         `json:"owner"`
	Note  *persistedNote `json:"note,omitzero" model:"has_one,foreign_key=article_id"`
}

func (conditionalArticle) TableName() string { return "persisted_articles" }

func TestRemovedRowsAuthorizeDynamicDescendantsWithTheirBoundSubject(t *testing.T) {
	for _, conditional := range []bool{false, true} {
		t.Run(fmt.Sprintf("conditional=%v", conditional), func(t *testing.T) {
			var selected int64
			deleteChecks := 0
			allowed := false
			bound := filament.NewSubject[persistedNote]().ResolveUsing(func(ctx *filament.Context) (*persistedNote, error) {
				note, err := ctx.Subject[persistedNote]()
				if err != nil {
					return nil, err
				}
				if note == nil {
					return nil, errors.New("missing owning note")
				}
				marked := *note
				marked.Body = "bound-marker"

				return &marked, nil
			})
			section := schemas.NewSection("Bound").Subject(bound).Hidden(true).AfterHeader(func(ctx *filament.Context) ([]filament.Component, error) {
				note, err := ctx.Subject[persistedNote]()
				if err != nil {
					return nil, err
				}
				if conditional && (note == nil || note.Body != "bound-marker") {
					return nil, nil
				}

				return []filament.Component{
					schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").
						RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().
							AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
								if operation == filament.PersistenceOperationDelete {
									deleteChecks++
									if !allowed {
										return web.Errorf(http.StatusForbidden, "Annotation deletion denied.")
									}
								}

								return nil
							})).Schema([]filament.Component{forms.NewTextInput("content")}),
				}, nil
			})
			client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				forms.NewTextInput("title"),
				forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body"), section}),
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
			annotation := persistedAnnotation{Content: "Original"}
			if err := model.CreateRelated(client.Context(), &note, &annotation, "annotation"); err != nil {
				t.Fatal(err)
			}
			clear := map[string]any{"title": "Changed", "notes": []string{}}
			submitEdit(client, clear).AssertForbidden()
			if deleteChecks != 1 {
				t.Errorf("got %d descendant delete checks, want 1", deleteChecks)
			}
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": record.ID, "title": "Original"}).
				AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original"}).
				AssertDatabaseHas("persisted_annotations", db.Values{"id": annotation.ID, "content": "Original"})

			allowed = true
			baseline := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
				"title": record.Title, "notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": note.Body,
			}).Prop[string]("page.schema.0.props.editBaseline")
			if err := model.Update(client.Context(), &annotation, db.Values{"content": "Concurrent edit"}); err != nil {
				t.Fatal(err)
			}
			client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": clear}).
				AssertOK().AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("submitted")
			if deleteChecks != 1 {
				t.Errorf("got %d descendant delete checks after stale clear, want 1", deleteChecks)
			}
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": record.ID, "title": "Original"}).
				AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original"}).
				AssertDatabaseHas("persisted_annotations", db.Values{"id": annotation.ID, "content": "Concurrent edit"})

			assertSubmitted(t, submitEdit(client, clear))
			if deleteChecks != 2 {
				t.Errorf("got %d descendant delete checks after fresh clear, want 2", deleteChecks)
			}
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": record.ID, "title": "Changed"}).
				AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
		})
	}
}

func TestLayoutSubjectsAffectCallbacksWithoutSupplyingPersistedAttributes(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "Trusted"}
	other := filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &persistedArticle{Title: "Other"}, nil
	})
	otherDetails := filament.NewSubject[persistedDetails]().ResolveUsing(func(*filament.Context) (*persistedDetails, error) {
		return &persistedDetails{Summary: "Other summary"}, nil
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		schemas.NewSection("Root").Subject(other).Schema([]filament.Component{
			forms.NewTextInput("title").Disabled(true).SubmittedWhenDisabled(true),
			forms.NewTextInput("helper").Submitted(func(ctx *filament.Context) (bool, error) {
				subject, err := ctx.Subject[persistedArticle]()
				if err != nil || subject == nil || subject.Title != "Other" {
					return false, errors.New("the helper lost its callback subject")
				}

				return false, nil
			}),
		}),
		schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{
			schemas.NewSection("Inner").Subject(otherDetails).Schema([]filament.Component{
				forms.NewTextInput("summary").Disabled(true).SubmittedWhenDisabled(true),
			}),
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(client.Context(), &article, &persistedDetails{Summary: "Saved"}, "details"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"title": "Original", "helper": "", "details.summary": "Saved",
	})
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Edited", "details.summary": "Edited"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Original"}).
		AssertDatabaseHas("persisted_details", db.Values{"article_id": article.ID, "summary": "Saved"})
}

func TestALayoutSubjectCannotRedirectOwnedRelationshipLookups(t *testing.T) {
	var article persistedArticle
	var note persistedNote
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		schemas.NewSection("Outer").Subject(filament.NewSubject[subjectPost]()).Schema([]filament.Component{
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
				forms.NewTextInput("body"),
				schemas.NewSection("Inner").WithoutSubject().Schema([]filament.Component{
					schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{
						forms.NewTextInput("content").Label(func(ctx *filament.Context) (string, error) {
							owner, err := ctx.ParentSubject[persistedNote]()
							if err != nil || owner == nil || owner.ID != note.ID {
								return "", errors.New("annotation lost its owning note")
							}
							annotation, err := ctx.Subject[persistedAnnotation]()
							if err != nil || annotation == nil || annotation.NoteID != note.ID {
								return "", errors.New("annotation was not resolved")
							}

							return annotation.Content, nil
						}),
					}),
				}),
			}),
		}),
	}))
	article = persistedArticle{Title: "Article", Owner: "Trusted"}
	note = persistedNote{Body: "Note"}
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(client.Context(), &note, &persistedAnnotation{Content: "Original"}, "annotation"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK()
	assertSubmitted(t, submitEdit(client, map[string]any{
		"notes": []string{"row"}, "notes.row._record": note.ID, "notes.row.body": "Note", "notes.row.annotation.content": "Changed",
	}))
	client.AssertDatabaseHas("persisted_annotations", db.Values{"note_id": note.ID, "content": "Changed"})
}

func TestPersistenceCallbacksKeepExplicitInheritedAndClearedSubjects(t *testing.T) {
	var selected int64
	seen := map[string]int{}
	check := func(name, expected string) func(*filament.Context) (bool, error) {
		return func(ctx *filament.Context) (bool, error) {
			seen[name]++
			switch expected {
			case "note":
				note, err := ctx.Subject[persistedNote]()
				if err != nil || note == nil || note.Body != "Original" {
					t.Errorf("%s lost its owning note: %v, %v", name, note, err)
				}
			case "none":
				if ctx.SubjectType() != nil {
					t.Errorf("%s inherited a cleared subject", name)
				}
			default:
				post, err := ctx.Subject[subjectPost]()
				if err != nil || post == nil || post.ID != "bound" {
					t.Errorf("%s lost its bound subject: %v, %v", name, post, err)
				}
			}

			return false, nil
		}
	}
	helper := func(name, expected string) *forms.TextInput {
		return forms.NewTextInput(name).Submitted(check(name+".submitted", expected)).
			Default(func(ctx *filament.Context) (string, error) {
				_, err := check(name+".default", expected)(ctx)
				return "helper", err
			})
	}
	bound := filament.NewSubject[subjectPost]().ResolveUsing(func(*filament.Context) (*subjectPost, error) {
		return &subjectPost{ID: "bound"}, nil
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Hidden(func(ctx *filament.Context) (bool, error) {
			if ctx.SubjectType() != reflect.TypeFor[persistedArticle]() {
				return false, errors.New("the collection visibility callback lost its owning subject")
			}
			_, err := ctx.Subject[persistedArticle]()

			return false, err
		}).Schema([]filament.Component{
			forms.NewTextInput("body"),
			schemas.NewSection("Bound").Subject(bound).Schema([]filament.Component{
				helper("bound", "bound"),
				schemas.NewSection("Cleared").WithoutSubject().Schema([]filament.Component{helper("cleared", "none")}),
				helper("afterCleared", "bound"),
			}),
			helper("sibling", "note"),
			helper("own", "bound").Subject(bound),
		}),
	}))
	record := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	if err := model.CreateRelated(client.Context(), &record, &persistedNote{Body: "Original"}, "notes"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK()
	clear(seen)
	assertSubmitted(t, submitEdit(client, map[string]any{"notes": []string{}}))
	client.AssertDatabaseCount("persisted_notes", 0)
	for _, name := range []string{"bound", "cleared", "afterCleared", "sibling", "own"} {
		for _, callback := range []string{"submitted", "default"} {
			if seen[name+"."+callback] == 0 {
				t.Errorf("%s.%s did not run for the removed row", name, callback)
			}
		}
	}
}

func TestPersistenceKeepsTheSubjectResolvedBeforeSubmissionProjection(t *testing.T) {
	var selected int64
	bound := filament.NewSubject[subjectPost]().ResolveUsing(func(ctx *filament.Context) (*subjectPost, error) {
		if ctx.String("title") == "Changed" && ctx.String("helper") != "kept" {
			return nil, errors.New("the subject resolver lost its unsubmitted helper")
		}

		return &subjectPost{ID: ctx.String("helper")}, nil
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("helper").Default("kept").Submitted(false),
		schemas.NewSection("Bound").Subject(bound).Hidden(func(ctx *filament.Context) (bool, error) {
			if ctx.String("helper") != "kept" {
				return false, errors.New("the visibility callback lost its unsubmitted helper")
			}

			return false, nil
		}).Schema([]filament.Component{forms.NewTextInput("title")}),
	}))
	record := persistedArticle{Title: "Original", Owner: "server"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Changed", "helper": "kept"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Changed", "owner": "server"})
}

func TestIndependentPersistenceFormsDoNotShareTypeOnlySubjectParents(t *testing.T) {
	var selected [2]int64
	components := make([]filament.Component, 0, 2)
	for index, expected := range []string{"First", "Second"} {
		components = append(components, forms.NewForm(fmt.Sprintf("form%d", index)).Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected[index])
			return &record, err
		})).Persistence(filament.NewModelPersistence[persistedArticle]().
			AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
				forms.NewTextInput("body"),
				schemas.NewSection("Type only").Subject(filament.NewSubject[subjectPost]()).Schema([]filament.Component{
					forms.NewTextInput("helper").Submitted(false).Default(func(ctx *filament.Context) (string, error) {
						note, err := ctx.ParentSubject[persistedNote]()
						if err != nil {
							return "", err
						}
						if note == nil || note.Body != expected {
							t.Errorf("%s form received parent %v", expected, note)
						}

						return "helper", nil
					}),
				}),
			}),
		}))
	}
	client := newPage(t, components...)
	for index, title := range []string{"First", "Second"} {
		record := persistedArticle{Title: title, Owner: "server"}
		if err := model.Create(client.Context(), &record); err != nil {
			t.Fatal(err)
		}
		selected[index] = record.ID
		if err := model.CreateRelated(client.Context(), &record, &persistedNote{Body: title}, "notes"); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK()
}

func TestPersistenceRejectsDuplicateRelationshipPathsRegardlessOfSchemaOrder(t *testing.T) {
	for _, reversed := range []bool{false, true} {
		t.Run(fmt.Sprint(reversed), func(t *testing.T) {
			var selected int64
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			sections := []filament.Component{
				schemas.NewSection("First").Key("first").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
					RelationshipCondition(false).Schema([]filament.Component{forms.NewTextInput("summary")}),
				schemas.NewSection("Second").Key("second").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
					Schema([]filament.Component{forms.NewTextInput("summary")}),
			}
			if reversed {
				slices.Reverse(sections)
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(allow)).Schema(sections))
			record := persistedArticle{Title: "Original", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			details := persistedDetails{Summary: "Original"}
			if err := model.CreateRelated(client.Context(), &record, &details, "details"); err != nil {
				t.Fatal(err)
			}
			submitEdit(client, map[string]any{"details.summary": "Typed"}).AssertInternalServerError()
			client.AssertDatabaseCount("persisted_details", 1).
				AssertDatabaseHas("persisted_details", db.Values{"id": details.ID, "summary": "Original"})
		})
	}
}

func TestRelationshipLayoutsInheritDistinctStatePathsFromTheirContainers(t *testing.T) {
	section := func(path string) *schemas.Section {
		return schemas.NewSection(path).Key(path).StatePath(path).Schema([]filament.Component{
			schemas.NewSection("Details").Relationship[persistedArticle, persistedDetails]("Details").
				Schema([]filament.Component{forms.NewTextInput("summary").Submitted(false)}),
		})
	}
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "Owner")).
		Schema([]filament.Component{forms.NewTextInput("title"), section("first"), section("second")}))
	assertSubmitted(t, submit(client, map[string]any{"title": "New", "first.summary": "Ignored", "second.summary": "Ignored"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "New"}).AssertDatabaseCount("persisted_details", 0)
}

func TestPersistenceRejectsExcludedRelationshipPathCollisionsBeforeWriting(t *testing.T) {
	for _, reconstructed := range []bool{false, true} {
		t.Run(fmt.Sprintf("reconstructed=%t", reconstructed), func(t *testing.T) {
			annotations := func(key string) *forms.Repeater {
				return forms.NewRepeater("annotations").DefaultItems(0).Key(key).Relationship[conditionalNote, persistedAnnotation]("Annotations").
					Schema([]filament.Component{forms.NewTextInput("content")})
			}
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema([]filament.Component{
				forms.NewTextInput("body"),
				annotations("first").Submitted(false),
				schemas.NewSection("Other").Schema([]filament.Component{annotations("second")}),
			})
			state := map[string]any{"title": "New", "notes": []string{"row"}, "notes.row.body": "Note", "notes.row.annotations": []string{}}
			if reconstructed {
				state = map[string]any{"title": "New", "notes": []string{}}
				notes.SubmitUsing(func(*filament.Context, any) (any, error) {
					return []any{map[string]any{"body": "Note", "annotations": []any{}}}, nil
				})
			}
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "Owner")).
				Schema([]filament.Component{forms.NewTextInput("title"), notes}))
			submit(client, state).AssertInternalServerError()
			client.AssertDatabaseCount("persisted_articles", 0).AssertDatabaseCount("persisted_notes", 0)
		})
	}
}

func TestRelationshipConditionsFreezeValidatedStateAndAuthorizeRecursiveDeletion(t *testing.T) {
	var selected int64
	checks := 0
	deleteChecks := 0
	creates := 0
	transformed := false
	denyDeletion := true
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalArticle]().ResolveUsing(func(ctx *filament.Context) (*conditionalArticle, error) {
		record, err := model.Find[conditionalArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[conditionalArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewTextInput("mode").Default("off").Submitted(false),
		forms.NewTextInput("title").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			transformed = true
			return value, nil
		}),
		newPersistenceLayout().StatePath("note").Relationship[conditionalArticle, persistedNote]("Note").
			RelationshipPersistence(filament.NewModelPersistence[persistedNote]().
				AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
					if operation == filament.PersistenceOperationCreate {
						creates++
					}

					return nil
				})).RelationshipCondition(func(ctx *filament.Context) (bool, error) {
			checks++
			if transformed {
				t.Error("condition ran after a field submit transformation")
			}
			if _, err := ctx.Subject[persistedNote](); err != nil {
				return false, err
			}
			parent, err := ctx.ParentSubject[conditionalArticle]()
			if err != nil || parent == nil || parent.ID != selected {
				return false, fmt.Errorf("incorrect condition parent: %v: %w", parent, err)
			}
			if ctx.Get("mode") == "error" {
				return false, web.Errorf(http.StatusForbidden, "Cannot evaluate this condition.")
			}

			return ctx.Get("mode") == "on", nil
		}).Schema([]filament.Component{
			forms.NewTextInput("body").Required(true),
			schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").
				RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().
					AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
						if operation == filament.PersistenceOperationDelete {
							deleteChecks++
							if denyDeletion {
								return web.Errorf(http.StatusForbidden, "Cannot delete this annotation.")
							}
						}

						return nil
					})).RelationshipCondition(func(ctx *filament.Context) (bool, error) {
				if ctx.Get("../mode") != "on" {
					return false, errors.New("descendant condition ran below a false parent condition")
				}

				return false, nil
			}).Schema([]filament.Component{forms.NewTextInput("content")}),
		}),
	}))
	if checks != 0 {
		t.Fatal("condition ran during startup")
	}
	record := conditionalArticle{Title: "Original", Owner: "Owner"}
	if err := model.Create(client.Context(), &record); err != nil {
		t.Fatal(err)
	}
	selected = record.ID
	note := persistedNote{Body: "Original body"}
	if err := model.CreateRelated(client.Context(), &record, &note, "note"); err != nil {
		t.Fatal(err)
	}
	annotation := persistedAnnotation{Content: "Owned descendant"}
	if err := model.CreateRelated(client.Context(), &note, &annotation, "annotation"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"mode": "off", "title": "Original", "note.body": "Original body", "note.annotation.content": "Owned descendant",
	})
	if checks != 0 {
		t.Fatal("condition ran during loading")
	}
	submitEdit(client, map[string]any{"mode": "off", "title": "Invalid", "note.body": ""}).AssertOK().AssertJSONMissingPath("submitted")
	if checks != 0 || transformed {
		t.Fatal("a condition or transformation ran before successful validation")
	}
	submitEdit(client, map[string]any{"mode": "error", "title": "Rejected", "note.body": "Rejected"}).AssertStatus(http.StatusForbidden)
	if transformed || deleteChecks != 0 {
		t.Fatal("a condition error did not stop transformations and persistence")
	}
	submitEdit(client, map[string]any{"mode": "off", "title": "Must roll back", "note.body": "Submitted"}).AssertStatus(http.StatusForbidden)
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Original"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original body"}).AssertDatabaseCount("persisted_annotations", 1)
	denyDeletion = false
	transformed = false
	assertSubmitted(t, submitEdit(client, map[string]any{"mode": "off", "title": "Deleted", "note.body": "Submitted"}))
	client.AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
	if deleteChecks != 2 {
		t.Fatalf("got %d descendant delete checks, want 2", deleteChecks)
	}
	transformed = false
	assertSubmitted(t, submitEdit(client, map[string]any{"mode": "off", "title": "Skipped", "note.body": "Do not create"}))
	client.AssertDatabaseCount("persisted_notes", 0)
	if creates != 0 {
		t.Fatalf("got %d child creates for false conditions, want 0", creates)
	}
	for _, body := range []string{"Created", "Updated"} {
		transformed = false
		assertSubmitted(t, submitEdit(client, map[string]any{"mode": "on", "title": body, "note.body": body}))
		client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"article_id": selected, "body": body})
	}
	if creates != 1 || checks != 6 {
		t.Fatalf("got %d creates and %d conditions, want 1 and 6", creates, checks)
	}
}

func TestRelationshipConditionsUseGenericPropsAndLeaveExcludedPathsUnchanged(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*schemas.Section) *schemas.Section
		summary   string
	}{
		{"default", func(section *schemas.Section) *schemas.Section { return section }, "Submitted"},
		{"fixed false", func(section *schemas.Section) *schemas.Section {
			return section.RelationshipCondition(false)
		}, ""},
		{"expression true", func(section *schemas.Section) *schemas.Section {
			return section.RelationshipCondition(filament.State("mode").Is("on"))
		}, "Submitted"},
		{"expression false", func(section *schemas.Section) *schemas.Section {
			return section.RelationshipCondition(filament.State("mode").Is("off"))
		}, ""},
		{"replacement", func(section *schemas.Section) *schemas.Section {
			return section.RelationshipCondition(func(*filament.Context) (bool, error) {
				t.Error("replaced callback ran")
				return false, nil
			}).RelationshipCondition(true)
		}, "Submitted"},
		{"hidden", func(section *schemas.Section) *schemas.Section {
			return section.Hidden(true).RelationshipCondition(false)
		}, "Original"},
		{"disabled", func(section *schemas.Section) *schemas.Section {
			return section.Disabled(true).RelationshipCondition(false)
		}, "Original"},
		{"unsubmitted", func(section *schemas.Section) *schemas.Section {
			return section.RelationshipCondition(false).Schema([]filament.Component{forms.NewTextInput("summary").Submitted(false)})
		}, "Original"},
		{"absent", func(section *schemas.Section) *schemas.Section {
			return section.Schema([]filament.Component{}).RelationshipCondition(func(*filament.Context) (bool, error) {
				t.Error("absent relationship condition ran")
				return false, nil
			})
		}, "Original"},
		{"excluded callback", func(section *schemas.Section) *schemas.Section {
			return section.Hidden(true).RelationshipCondition(func(*filament.Context) (bool, error) {
				t.Error("excluded relationship condition ran")
				return false, nil
			})
		}, "Original"},
	} {
		t.Run(test.name, func(t *testing.T) {
			var selected int64
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			section := test.configure(schemas.NewSection("Details").StatePath("details").Schema([]filament.Component{forms.NewTextInput("summary")})).
				Relationship[persistedArticle, persistedDetails]("Details").RelationshipPersistence(filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(allow))
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
				forms.NewTextInput("mode").Submitted(false),
				// A sibling writing under the same path does not submit the relationship.
				schemas.NewSection("Article").StatePath("details").Schema([]filament.Component{forms.NewTextInput("title")}),
				section,
			}))
			record := persistedArticle{Title: "Article", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			details := persistedDetails{Summary: "Original"}
			if err := model.CreateRelated(client.Context(), &record, &details, "details"); err != nil {
				t.Fatal(err)
			}
			assertSubmitted(t, submitEdit(client, map[string]any{"mode": "on", "details.title": "Edited", "details.summary": "Submitted"}))
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Edited"})
			count := 0
			if test.summary != "" {
				count = 1
				client.AssertDatabaseHas("persisted_details", db.Values{"id": details.ID, "summary": test.summary})
			}
			client.AssertDatabaseCount("persisted_details", count)
		})
	}
}

func TestRelationshipConditionsKeepRelatedScopesAndOriginalItemContainersAcrossTransforms(t *testing.T) {
	var selected int64
	checks := 0
	transformed := false
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(allow)).Schema([]filament.Component{
		forms.NewTextInput("mode").Submitted(false),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[persistedNote]().AuthorizeUsing(allow)).
			SubmitUsing(func(_ *filament.Context, value any) (any, error) {
				transformed = true
				items := value.([]any)
				slices.Reverse(items)

				return append([]any{map[string]any{"_record": nil, "body": "Extra", "annotation": map[string]any{"content": "Do not create"}}}, items...), nil
			}).Schema([]filament.Component{
			forms.NewTextInput("driver").Default("drop").Submitted(false),
			forms.NewTextInput("body"),
			newPersistenceLayout().StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(allow)).
				RelationshipCondition(func(ctx *filament.Context) (bool, error) {
					checks++
					record, err := ctx.Subject[persistedAnnotation]()
					if err != nil {
						return false, err
					}
					parent, err := ctx.ParentSubject[persistedNote]()
					if err != nil {
						return false, err
					}
					if parent != nil && (record == nil || record.NoteID != parent.ID || transformed) {
						t.Error("condition lost its original native scope or ran after transformation")
					}
					if ctx.Get("../../mode") != "enabled" {
						t.Error("condition lost its root source state")
					}

					return ctx.Get("driver") == "keep", nil
				}).Schema([]filament.Component{forms.NewTextInput("content")}),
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
	assertSubmitted(t, submitEdit(client, map[string]any{
		"mode": "enabled", "notes": []string{"second-key", "first-key"},
		"notes.second-key._record": notes[1].ID, "notes.second-key.driver": "drop", "notes.second-key.body": "Second updated", "notes.second-key.annotation.content": "Delete",
		"notes.first-key._record": notes[0].ID, "notes.first-key.driver": "keep", "notes.first-key.body": "First updated", "notes.first-key.annotation.content": "Updated",
	}))
	client.AssertDatabaseCount("persisted_notes", 3).AssertDatabaseCount("persisted_annotations", 1).
		AssertDatabaseHas("persisted_annotations", db.Values{"note_id": notes[0].ID, "content": "Updated"})
	if checks != 3 {
		t.Fatalf("got %d conditions, want 3", checks)
	}
}

func TestRelationshipConditionsReadServerOnlyHelpersBeforeCreatingTheirOwner(t *testing.T) {
	for _, callback := range []bool{false, true} {
		t.Run(fmt.Sprintf("callback=%v", callback), func(t *testing.T) {
			checks := 0
			creates := 0
			section := schemas.NewSection("Details").StatePath("details").
				RelationshipCondition(filament.State("mode").Is("on")).
				Relationship[persistedArticle, persistedDetails]("Details").
				RelationshipPersistence(filament.NewModelPersistence[persistedDetails]().
					AuthorizeUsing(func(ctx *filament.Context, operation filament.PersistenceOperation) error {
						if operation == filament.PersistenceOperationCreate {
							creates++
							parent, err := ctx.ParentSubject[persistedArticle]()
							if err != nil || parent == nil || parent.ID == 0 {
								return fmt.Errorf("write authorization lost its saved parent: %w", err)
							}
						}

						return nil
					})).Schema([]filament.Component{forms.NewTextInput("summary")})
			if callback {
				section.RelationshipCondition(func(ctx *filament.Context) (bool, error) {
					checks++
					parent, err := ctx.ParentSubject[persistedArticle]()
					if err != nil || parent != nil {
						return false, fmt.Errorf("condition did not retain its unsaved owner: %w", err)
					}

					return ctx.Get("mode") == "on", nil
				})
			}
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "Owner")).
				Schema([]filament.Component{
					forms.NewTextInput("title"),
					forms.NewTextInput("mode").Default("on").Hidden(true).Submitted(false),
					section,
				}))
			assertSubmitted(t, submit(client, map[string]any{"title": "Created", "mode": "forged", "details.summary": "Owned"}))
			count := 0
			if callback {
				count = 1
			}
			client.AssertDatabaseCount("persisted_details", count)
			if creates != count || checks != count {
				t.Fatalf("got %d creates and %d callbacks, want %d each", creates, checks, count)
			}
		})
	}
}

type conditionalCollectionArticle struct {
	ID    int64             `json:"id"`
	Title string            `json:"title"`
	Owner string            `json:"owner"`
	Notes []conditionalNote `json:"notes,omitzero" model:"has_many,foreign_key=article_id"`
}

func (conditionalCollectionArticle) TableName() string { return "persisted_articles" }

type conditionalNote struct {
	ID          int64                 `json:"id"`
	ArticleID   int64                 `json:"article_id"`
	Body        string                `json:"body"`
	Annotation  *persistedAnnotation  `json:"annotation,omitzero" model:"has_one,foreign_key=note_id"`
	Annotations []persistedAnnotation `json:"annotations,omitzero" model:"has_many,foreign_key=note_id"`
}

func (conditionalNote) TableName() string { return "persisted_notes" }

func TestNestedCollectionVisibilityKeepsItsOwningSubject(t *testing.T) {
	var selected int64
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(ctx *filament.Context) (*conditionalCollectionArticle, error) {
		record, err := model.Find[conditionalCollectionArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema([]filament.Component{
			forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").Hidden(func(ctx *filament.Context) (bool, error) {
				_, err := ctx.Subject[conditionalNote]()
				return false, err
			}).Schema([]filament.Component{forms.NewTextInput("content")}),
		}),
	}))
	article := conditionalCollectionArticle{Title: "Root", Owner: "Trusted"}
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	selected = article.ID
	note := conditionalNote{Body: "Owner"}
	if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	annotation := persistedAnnotation{Content: "Child"}
	if err := model.CreateRelated(client.Context(), &note, &annotation, "annotations"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertSee("Child")
}

func TestRelationshipItemsPreviewFieldsOnlyAfterResolvingSubjectsVisibilityAndSchemas(t *testing.T) {
	article := persistedArticle{Title: "Article", Owner: "Editor"}
	title := infolists.NewTextEntry("/title").Default("Pending")
	check := func(ctx *filament.Context, phase string) {
		t.Helper()
		if value, err := title.ResolveState(ctx); err != nil || value != "Pending" {
			t.Errorf("got %s preview %v, %v, want Pending, nil", phase, value, err)
		}
		if value := ctx.Get("/title"); value != article.Title {
			t.Errorf("got %s root title %v, want %q", phase, value, article.Title)
		}
	}
	details := schemas.NewSection("Details").
		Subject(filament.NewSubject[map[string]any]().ResolveUsing(func(ctx *filament.Context) (*map[string]any, error) {
			check(ctx, "subject")
			note, err := ctx.Subject[persistedNote]()
			if err != nil || note == nil {
				return nil, err
			}

			return &map[string]any{"/title": note.Body}, nil
		})).
		Hidden(func(ctx *filament.Context) (bool, error) {
			check(ctx, "visibility")
			subject, err := ctx.Subject[map[string]any]()

			return subject == nil || (*subject)["/title"] != "Note", err
		}).
		Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			check(ctx, "schema")

			return []filament.Component{title}, nil
		})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
		Schema(filament.NewSchema(
			forms.NewTextInput("title"),
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{details}),
		).FromState(true)))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(client.Context(), &article, &persistedNote{Body: "Note"}, "notes"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.schema.0.schema.0.schema.0.props.state", article.Title)
}

func TestRelationshipItemSelectorsAreOnlyAvailableToTheItemSchemaAndItsSubject(t *testing.T) {
	for _, dynamic := range []bool{false, true} {
		t.Run(fmt.Sprintf("dynamic=%t", dynamic), func(t *testing.T) {
			article := conditionalCollectionArticle{Title: "Article", Owner: "Editor"}
			details := filament.NewSchema(infolists.NewTextEntry("name")).
				Subject(filament.NewSubject[map[string]any]().ResolveUsing(func(ctx *filament.Context) (*map[string]any, error) {
					if ctx.ItemKey() != "" || ctx.ItemIndex() != -1 {
						t.Errorf("got descendant item selectors %q, %d, want none", ctx.ItemKey(), ctx.ItemIndex())
					}
					if body, want := ctx.String("body"), ctx.State.String("notes.0.body"); body != want {
						t.Errorf("got sibling body %q, want %q", body, want)
					}

					return ctx.Subject[map[string]any]()
				}))
			item := filament.NewSchema(
				forms.NewTextInput("body"),
				schemas.NewSection("Details").Schema(details),
				forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").
					Hidden(func(ctx *filament.Context) (bool, error) {
						return ctx.ItemKey() == "" && ctx.ItemIndex() == -1, nil
					}).
					Schema(func(*filament.Context) ([]filament.Component, error) {
						return nil, errors.New("the hidden annotation schema was evaluated")
					}),
			).Subject(filament.NewSubject[map[string]any]().ResolveUsing(func(ctx *filament.Context) (*map[string]any, error) {
				if ctx.ItemKey() != "0" || ctx.ItemIndex() != 0 {
					t.Errorf("got item subject selectors %q, %d, want 0, 0", ctx.ItemKey(), ctx.ItemIndex())
				}
				note, err := ctx.Subject[conditionalNote]()
				if err != nil || note == nil {
					return nil, err
				}

				return &map[string]any{"name": note.Body}, nil
			}))
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema(item)
			if dynamic {
				notes.Schema(func(ctx *filament.Context) (*filament.Schema, error) {
					if ctx.ItemKey() != "0" || ctx.ItemIndex() != 0 {
						t.Errorf("got item schema selectors %q, %d, want 0, 0", ctx.ItemKey(), ctx.ItemIndex())
					}

					return item, nil
				})
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{notes}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := conditionalNote{Body: "Note"}
			if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			annotation := persistedAnnotation{Content: "Child"}
			if err := model.CreateRelated(client.Context(), &note, &annotation, "annotations"); err != nil {
				t.Fatal(err)
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.schema.0.schema.1.schema.0.props.state", "Note")
		})
	}
}

func TestHiddenRelationshipsKeepRowsButSkipDynamicItemSchemasOnlyWhenHiddenOnTheServer(t *testing.T) {
	for _, expression := range []bool{false, true} {
		t.Run(fmt.Sprintf("expression=%t", expression), func(t *testing.T) {
			article := persistedArticle{Title: "Draft", Owner: "Editor"}
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").
				Schema(func(*filament.Context) ([]filament.Component, error) {
					if !expression {
						return nil, errors.New("the hidden note schema was evaluated")
					}

					return []filament.Component{forms.NewTextInput("body")}, nil
				})
			section := schemas.NewSection("Details").Hidden(true).Schema([]filament.Component{notes})
			if expression {
				section.Hidden(filament.State("title").Is("Draft"))
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				forms.NewTextInput("title"), section,
				infolists.NewTextEntry("first_note").State(func(ctx *filament.Context) (any, error) {
					return ctx.Get("notes.0._record"), nil
				}),
			}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Note"}
			if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"title": "Draft"}
			if expression {
				state["notes"] = []string{"0"}
				state["notes.0._record"] = note.ID
				state["notes.0.body"] = note.Body
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", state).
				AssertProp("page.schema.0.schema.2.props.state", note.ID)
		})
	}
}

func TestHiddenRelationshipsFillWithStoredValuesForPossibleSubmission(t *testing.T) {
	for _, inherited := range []bool{false, true} {
		t.Run(fmt.Sprintf("inherited=%t", inherited), func(t *testing.T) {
			article := conditionalCollectionArticle{Title: "Draft", Owner: "Editor"}
			annotations := forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{forms.NewTextInput("content")}, nil
				})
			fields := []filament.Component{
				forms.NewTextInput("body"),
				schemas.NewSection("Annotations").Schema([]filament.Component{annotations}),
				schemas.NewSection("Details").Schema(func(*filament.Context) ([]filament.Component, error) {
					return nil, errors.New("the hidden section schema was evaluated")
				}),
			}
			var loaded any
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Hidden(true).
				FillUsing(func(_ *filament.Context, value any) (any, error) {
					loaded = value

					return value, nil
				})
			if inherited {
				notes.SubmittedWhenHidden(func(*filament.Context) (bool, error) { return false, nil }).
					Schema(func(*filament.Context) ([]filament.Component, error) { return fields, nil })
			} else {
				notes.Schema(fields)
				annotations.SubmittedWhenHidden(true)
			}
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
				Schema([]filament.Component{forms.NewTextInput("title"), notes}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := conditionalNote{Body: "Stored note"}
			if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			annotation := persistedAnnotation{Content: "Stored annotation"}
			if err := model.CreateRelated(client.Context(), &note, &annotation, "annotations"); err != nil {
				t.Fatal(err)
			}

			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"title": article.Title}).
				AssertDontSee(note.Body).AssertDontSee(annotation.Content)
			assertJSONEqual(t, loaded, []any{map[string]any{
				"_record": note.ID, "body": note.Body,
				"annotations": []any{map[string]any{"_record": annotation.ID, "content": annotation.Content}},
			}})
		})
	}
}

func TestAProtectedFieldRevealedInsideAnItemRestoresTheSelectedRecord(t *testing.T) {
	article := persistedArticle{Title: "Article", Owner: "Trusted"}
	notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
		forms.NewTextInput("showBody").Live(true).Submitted(false),
		schemas.NewSection("Body").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("showBody") != "yes" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("body").Default("Fallback").Disabled(true).SubmittedWhenDisabled(true)}, nil
		}),
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("show").Live(true).Submitted(false),
		schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") != "yes" {
				return nil, nil
			}

			return []filament.Component{notes}, nil
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	first, second := persistedNote{Body: "First"}, persistedNote{Body: "Second"}
	for _, note := range []*persistedNote{&first, &second} {
		if err := model.CreateRelated(client.Context(), &article, note, "notes"); err != nil {
			t.Fatal(err)
		}
	}
	reveal := revealEdit(client, "show", map[string]any{"show": "yes"})
	state := map[string]any{
		"show": "yes", "notes": []string{"0", "1"},
		"notes.0._record": second.ID, "notes.0.showBody": "yes",
		"notes.1._record": first.ID, "notes.1.showBody": "yes",
	}
	client.PostJSON(methodsURL, update("notes.0.showBody", state)).AssertOK().
		AssertJSONPath("state", map[string]any{"notes.0.body": "Second", "notes.1.body": "First"})
	state["notes.0.body"] = "Changed"
	assertSubmitted(t, submitRevealed(client, reveal, state))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": first.ID, "body": "First"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": second.ID, "body": "Second"})
}

func TestRepeatersSharingACollectionPathPreserveMappedRowsInEitherOrder(t *testing.T) {
	for _, test := range []struct{ mappedFirst, submitBoth bool }{
		{true, false}, {false, false}, {true, true}, {false, true},
	} {
		t.Run(fmt.Sprintf("mappedFirst=%t/submitBoth=%t", test.mappedFirst, test.submitBoth), func(t *testing.T) {
			article := persistedArticle{Title: "Article", Owner: "Trusted"}
			mapped := forms.NewRepeater("notes").DefaultItems(0).Key("mapped").Relationship[persistedArticle, persistedNote]("Notes").
				Schema([]filament.Component{forms.NewTextInput("body")})
			plain := forms.NewRepeater("notes").DefaultItems(0).Key("plain").Submitted(test.submitBoth).
				Schema([]filament.Component{forms.NewTextInput("body")})
			fields := []filament.Component{mapped, plain}
			if !test.mappedFirst {
				slices.Reverse(fields)
			}
			policy := filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
			if test.submitBoth {
				// The plain repeater also supplies a root attribute through a custom write.
				plain.Attribute("title")
				type formInput struct {
					Notes []struct {
						Body string `json:"body"`
					} `json:"notes"`
				}
				policy.SaveUsing(func(ctx *filament.Context, input formInput) (*persistedArticle, error) {
					return &article, model.Update(ctx, &article, db.Values{"title": input.Notes[0].Body})
				})
			}
			subject := filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })
			client := newPage(t, forms.NewForm("form").Subject(subject).Persistence(policy).Schema([]filament.Component{
				forms.NewTextInput("show").Live(true).Submitted(false),
				schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("show") != "yes" {
						return nil, nil
					}

					return fields, nil
				}),
			}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Saved"}
			if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"show": "yes"}
			response := revealEdit(client, "show", state).AssertJSONPath("state", map[string]any{
				"notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": "Saved",
			})
			state = holding(state, response.JSON[map[string]any]()["state"].(map[string]any))
			state["notes.0.body"] = "Edited"
			assertSubmitted(t, submitRevealed(client, response, state))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Edited"})
			if test.submitBoth {
				client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Edited"})
			}
			state["notes"] = []string{"bad.key"}
			submitEdit(client, state).AssertUnprocessable().AssertInvalid("notes")
		})
	}
}

func hiddenNotesHelper() *forms.Repeater {
	return forms.NewRepeater("notes").DefaultItems(0).Key("helper").Hidden(true).Submitted(false).
		Schema([]filament.Component{forms.NewTextInput("body")})
}

func newNotesPage(t *testing.T, form *forms.Form, mappedFirst bool, mapped *forms.Repeater, extra ...filament.Component) (*laraveltest.Client, *persistedArticle) {
	t.Helper()

	article := persistedArticle{Title: "Article", Owner: "Trusted"}
	mapped.Key("mapped").Relationship[persistedArticle, persistedNote]("Notes")
	dynamic := schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
		if ctx.String("show") != "yes" {
			return nil, nil
		}

		return []filament.Component{mapped}, nil
	})
	fields := []filament.Component{forms.NewTextInput("show").Default("no").Live(true).Submitted(false), dynamic}
	fields = append(fields, extra...)
	if !mappedFirst {
		slices.Reverse(fields[1:])
	}
	client := newPage(t, form.Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema(fields))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}

	return client, &article
}

func TestRevealingACollectionSharingAPathWithAHiddenRepeaterKeepsExistingRows(t *testing.T) {
	for _, test := range []struct {
		name        string
		mappedFirst bool
		lockList    bool
		lockBody    bool
	}{
		{name: "helper first"},
		{name: "relationship first", mappedFirst: true},
		{name: "disabled collection", lockList: true},
		{name: "disabled body", lockBody: true},
	} {
		t.Run(test.name, func(t *testing.T) {
			mapped := forms.NewRepeater("notes").DefaultItems(0).Disabled(test.lockList).SubmittedWhenDisabled(true).
				Schema([]filament.Component{forms.NewTextInput("body").Disabled(test.lockBody).SubmittedWhenDisabled(true)})
			client, article := newNotesPage(t, forms.NewForm("form").MaxItemsForProcessing(1), test.mappedFirst, mapped, hiddenNotesHelper())
			note := persistedNote{Body: "Saved"}
			if err := model.CreateRelated(client.Context(), article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"show": "no"})
			state := map[string]any{"show": "yes"}
			response := revealEdit(client, "show", state).AssertJSONPath("state", map[string]any{
				"notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": "Saved",
			})
			state = holding(state, response.JSON[map[string]any]()["state"].(map[string]any))
			assertSubmitted(t, submitRevealed(client, response, state))
			client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Saved"})

			delete(state, "notes.0.body")
			client.PostJSON(methodsURL, update("show", state)).AssertOK().AssertJSONPath("state", map[string]any{"notes.0.body": "Saved"})

			state["notes.0.body"] = "Edited"
			assertSubmitted(t, submitRevealed(client, response, state))
			if test.lockList || test.lockBody {
				client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Saved"})
				return
			}
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Edited"})

			state["notes"] = []string{"bad.key"}
			submitEdit(client, state).AssertUnprocessable().AssertInvalid("notes")
			assertSubmitted(t, submitRevealed(client, revealEdit(client, "show", map[string]any{"show": "yes"}), map[string]any{"show": "yes", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 0)
		})
	}
}

func TestAnActionRevealingRelatedRowsDoesNotCopyValuesFromAHiddenRepeaterWithTheSameItemKeys(t *testing.T) {
	for _, test := range []struct {
		name  string
		write any
		want  string
	}{
		{"untouched", nil, "Saved"},
		{"same value", "42", "42"},
		{"same after conversion", 42, "42"},
		{"different value", "Edited", "Edited"},
	} {
		t.Run(test.name, func(t *testing.T) {
			helper := hiddenNotesHelper().FillUsing(func(*filament.Context, any) (any, error) {
				return []any{map[string]any{"body": "42"}, map[string]any{"body": "Template"}}, nil
			})
			reveal := actions.NewAction("reveal").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
				ctx.Set("show", "yes")
				if test.write != nil {
					ctx.Set("notes.0.body", test.write)
				}

				return ctx.String("notes.1.body"), nil
			}))
			mapped := forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")})
			client, article := newNotesPage(t, forms.NewForm("form").MaxItemsForProcessing(2), false, mapped, helper, reveal)
			note := persistedNote{Body: "Saved"}
			if err := model.CreateRelated(client.Context(), article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			client.PostJSON(methodsURL, call("form.reveal", "action", nil, map[string]any{"show": "no"})).AssertOK().
				AssertJSONPath("result", "Template").AssertJSONPath("state", map[string]any{
				"show": "yes", "notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": test.want,
			})
		})
	}
}

func TestAHookRevealingACollectionKeepsSubmittedAndHookSuppliedRows(t *testing.T) {
	for _, withHelper := range []bool{false, true} {
		t.Run(fmt.Sprintf("withHelper=%t", withHelper), func(t *testing.T) {
			note := persistedNote{Body: "Saved"}
			trigger := forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("show", "yes")
				switch ctx.String("trigger") {
				case "same":
					ctx.Set("notes", map[string]any{"mine": map[string]any{"_record": note.ID}})
				case "seed":
					ctx.Set("notes", map[string]any{"new": map[string]any{"body": "Draft"}})
				}

				return nil
			})
			fields := []filament.Component{trigger}
			if withHelper {
				fields = append(fields, hiddenNotesHelper())
			}
			client, article := newNotesPage(t, forms.NewForm("form").MaxItemsForProcessing(1), true, forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")}), fields...)
			if err := model.CreateRelated(client.Context(), article, &note, "notes"); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"show": "no", "trigger": "first"}
			response := revealEdit(client, "trigger", state).AssertJSONPath("state", map[string]any{
				"show": "yes", "notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": "Saved",
			})
			reveal := response
			state = holding(state, response.JSON[map[string]any]()["state"].(map[string]any))
			state["notes.0.body"] = "Edited"
			state["show"] = "no"
			client.PostJSON(methodsURL, update("show", state)).AssertOK().AssertJSONMissingPath("state")
			state["trigger"] = "again"
			response = client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{"show": "yes"})
			assertSubmitted(t, submitRevealed(client, reveal, holding(state, response.JSON[map[string]any]()["state"].(map[string]any))))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Edited"})

			state["notes"] = []string{"bad.key"}
			client.PostJSON(methodsURL, update("trigger", state)).AssertUnprocessable().AssertInvalid("notes")
			client.PostJSON(methodsURL, update("trigger", map[string]any{
				"show": "no", "trigger": "again", "notes": []string{"kept"}, "notes.kept._record": note.ID, "notes.kept.body": "Edited",
			})).AssertOK().AssertJSONPath("schema.1.schema.0.schema.0.key", "form.mapped.kept")
			client.PostJSON(methodsURL, update("trigger", map[string]any{"show": "no", "trigger": "seed"})).AssertOK().
				AssertJSONPath("state", map[string]any{"show": "yes", "notes": []string{"new"}, "notes.new._record": nil, "notes.new.body": "Draft"})

			retained := map[string]any{
				"show": "no", "trigger": "same", "notes": []string{"mine"}, "notes.mine._record": note.ID, "notes.mine.body": nil,
			}
			reveal = revealEdit(client, "trigger", retained).AssertJSONPath("state", map[string]any{"show": "yes"})
			retained["notes.mine.body"] = "Draft"
			assertSubmitted(t, submitRevealed(client, reveal, retained, "trigger"))
			client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Draft"})

			state["notes"] = []string{}
			reveal = revealEdit(client, "show", map[string]any{"show": "yes"})
			response = client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{"show": "yes"}).
				AssertJSONMissingPath("schema.1.schema.0.schema.0")
			assertSubmitted(t, submitRevealed(client, reveal, holding(state, response.JSON[map[string]any]()["state"].(map[string]any))))
			client.AssertDatabaseCount("persisted_notes", 0)
		})
	}
}

func TestAHookCanEditOrReplaceOneLoadedItemOnFirstReveal(t *testing.T) {
	trigger := forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("show", "yes")
		if ctx.String("trigger") == "replace" {
			ctx.Set("notes.1", map[string]any{"body": "Fresh"})
		} else {
			ctx.Set("notes.1.body", "Hook")
		}

		return nil
	})
	client, article := newNotesPage(t, forms.NewForm("form").MaxItemsForProcessing(2), true, forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")}), trigger)
	first, second := persistedNote{Body: "First"}, persistedNote{Body: "Second"}
	for _, note := range []*persistedNote{&first, &second} {
		if err := model.CreateRelated(client.Context(), article, note, "notes"); err != nil {
			t.Fatal(err)
		}
	}
	state := map[string]any{"show": "no", "trigger": "open"}
	assertSubmitted(t, submitRevealed(client, revealEdit(client, "show", map[string]any{"show": "yes"}), state, "trigger"))
	client.AssertDatabaseCount("persisted_notes", 2).AssertDatabaseHas("persisted_notes", db.Values{"id": second.ID, "body": "Second"})
	response := revealEdit(client, "trigger", state).AssertJSONPath("state", map[string]any{
		"show": "yes", "notes": []string{"0", "1"},
		"notes.0._record": first.ID, "notes.0.body": "First",
		"notes.1._record": second.ID, "notes.1.body": "Hook",
	})
	assertSubmitted(t, submitRevealed(client, response, holding(state, response.JSON[map[string]any]()["state"].(map[string]any))))
	client.AssertDatabaseCount("persisted_notes", 2).
		AssertDatabaseHas("persisted_notes", db.Values{"id": first.ID, "body": "First"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": second.ID, "body": "Hook"})

	state["trigger"] = "replace"
	reveal := revealEdit(client, "show", map[string]any{"show": "yes"})
	response = client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{
		"show": "yes", "notes": []string{"0", "1"},
		"notes.0._record": first.ID, "notes.0.body": "First",
		"notes.1._record": nil, "notes.1.body": "Fresh",
	})
	assertSubmitted(t, submitRevealed(client, reveal, holding(state, response.JSON[map[string]any]()["state"].(map[string]any))))
	client.AssertDatabaseCount("persisted_notes", 2).
		AssertDatabaseHas("persisted_notes", db.Values{"id": first.ID, "body": "First"}).
		AssertDatabaseMissing("persisted_notes", db.Values{"id": second.ID}).
		AssertDatabaseHas("persisted_notes", db.Values{"body": "Fresh"})
}

func TestOnlyWritingTheWholeReopenedCollectionCanRemoveItsOtherRows(t *testing.T) {
	for _, test := range []struct {
		write   string
		changes map[string]any
		count   int
		body    string
	}{
		{"field", map[string]any{"show": "yes", "notes.mine.body": "Hook"}, 2, "Hook"},
		{"item", map[string]any{"show": "yes"}, 2, "Draft"},
		{"replace", map[string]any{"show": "yes", "notes.mine._record": nil, "notes.mine.body": "Fresh"}, 2, "Fresh"},
		{"list", map[string]any{"show": "yes", "notes": []string{"mine"}}, 1, "Draft"},
		{"clear", map[string]any{"show": "yes", "notes": []string{}}, 0, ""},
	} {
		t.Run(test.write, func(t *testing.T) {
			first, second := persistedNote{Body: "First"}, persistedNote{Body: "Second"}
			trigger := forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("show", "yes")
				switch test.write {
				case "field":
					ctx.Set("notes.mine.body", "Hook")
				case "item":
					ctx.State.Set("notes.mine", map[string]any{"_record": first.ID})
				case "replace":
					ctx.Set("notes.mine", map[string]any{"body": "Fresh"})
				case "list":
					ctx.Set("notes", map[string]any{"mine": map[string]any{"_record": first.ID}})
				case "clear":
					ctx.Set("notes", []any{})
				}

				return nil
			})
			client, article := newNotesPage(t, forms.NewForm("form").MaxItemsForProcessing(2), true, forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")}), trigger)
			for _, note := range []*persistedNote{&first, &second} {
				if err := model.CreateRelated(client.Context(), article, note, "notes"); err != nil {
					t.Fatal(err)
				}
			}
			state := map[string]any{
				"show": "no", "trigger": "open", "notes": []string{"other", "mine"},
				"notes.mine._record": first.ID, "notes.mine.body": "Draft",
				"notes.other._record": second.ID, "notes.other.body": "Other draft",
			}
			reveal := revealEdit(client, "show", map[string]any{"show": "yes"})
			client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", test.changes)
			assertSubmitted(t, submitRevealed(client, reveal, state, "trigger"))
			client.AssertDatabaseCount("persisted_notes", test.count)
			if test.write == "replace" {
				client.AssertDatabaseMissing("persisted_notes", db.Values{"id": first.ID}).
					AssertDatabaseHas("persisted_notes", db.Values{"body": test.body})
			} else if test.count > 0 {
				client.AssertDatabaseHas("persisted_notes", db.Values{"id": first.ID, "body": test.body})
			}
			if test.count == 2 {
				client.AssertDatabaseHas("persisted_notes", db.Values{"id": second.ID, "body": "Other draft"})
			}
		})
	}
}

func newNestedNotesPage(t *testing.T, first, second *conditionalNote, trigger filament.Component) *laraveltest.Client {
	t.Helper()

	article := conditionalCollectionArticle{Title: "Article", Owner: "Editor"}
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("show").Submitted(false),
		trigger,
		schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") != "yes" {
				return nil, nil
			}

			return []filament.Component{forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema([]filament.Component{
				forms.NewTextInput("body").Default("Default"),
				forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").Schema([]filament.Component{forms.NewTextInput("content")}),
			})}, nil
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	for _, note := range []*conditionalNote{first, second} {
		if err := model.CreateRelated(client.Context(), &article, note, "notes"); err != nil {
			t.Fatal(err)
		}
	}

	return client
}

func TestAHookRevealingRowsRetainsNestedDraftsOnlyUnderTheSameRecord(t *testing.T) {
	first, second := conditionalNote{Body: "First"}, conditionalNote{Body: "Second"}
	trigger := forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("show", "yes")
		row := map[string]any{"_record": first.ID}
		switch ctx.String("trigger") {
		case "replace":
			row["_record"] = second.ID
		case "new":
			row["_record"] = nil
		case "write":
			row["body"] = "Written"
		}
		ctx.Set("notes", map[string]any{"mine": row})
		if ctx.String("trigger") == "write" {
			ctx.Set("notes.mine.annotations.extra.content", "Added")
		}

		return nil
	})
	client := newNestedNotesPage(t, &first, &second, trigger)
	annotation := persistedAnnotation{Content: "Second's own annotation"}
	if err := model.CreateRelated(client.Context(), &second, &annotation, "annotations"); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{
		"show": "no", "trigger": "same", "notes": []string{"mine"}, "notes.mine._record": first.ID, "notes.mine.body": "Draft",
		"notes.mine.annotations": []string{"draft"}, "notes.mine.annotations.draft._record": nil, "notes.mine.annotations.draft.content": "First's draft",
	}
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{"show": "yes"})
	state["trigger"] = "replace"
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{
		"show": "yes", "notes.mine._record": second.ID, "notes.mine.body": "Second",
		"notes.mine.annotations": []string{"0"}, "notes.mine.annotations.0._record": annotation.ID, "notes.mine.annotations.0.content": annotation.Content,
	})
	state["trigger"] = "new"
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{
		"show": "yes", "notes.mine._record": nil, "notes.mine.body": "Default", "notes.mine.annotations": []string{},
	})
	state["trigger"] = "write"
	visible := holding(state, map[string]any{"show": "yes"})
	reveal := revealEdit(client, "show", map[string]any{"show": "yes"})
	client.PostJSON(methodsURL, update("trigger", visible)).AssertOK().AssertJSONPath("state", map[string]any{
		"notes.mine.body": "Written", "notes.mine.annotations": []string{"draft", "extra"},
		"notes.mine.annotations.extra._record": nil, "notes.mine.annotations.extra.content": "Added",
	})
	assertSubmitted(t, submitRevealed(client, reveal, state, "trigger"))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": first.ID, "body": "Written"}).
		AssertDatabaseHas("persisted_annotations", db.Values{"note_id": first.ID, "content": "Added"}).
		AssertDatabaseHas("persisted_annotations", db.Values{"note_id": first.ID, "content": "First's draft"})
}

func TestAHookEditingANestedFieldAfterChangingOwnersKeepsTheNewOwnersRows(t *testing.T) {
	first, second := conditionalNote{Body: "First"}, conditionalNote{Body: "Second"}
	trigger := forms.NewTextInput("trigger").Live(true).Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
		ctx.Set("show", "yes")
		ctx.Set("notes.mine", map[string]any{"_record": second.ID})
		ctx.Set("notes.mine.annotations.0.content", "Hook")
		replacement := map[string]any{"0": map[string]any{"content": "Hook"}}
		switch ctx.String("trigger") {
		case "replace list":
			ctx.Set("notes.mine.annotations", replacement)
		case "replace parent":
			ctx.Set("notes.mine", map[string]any{"_record": second.ID, "annotations": replacement})
		}

		return nil
	})
	client := newNestedNotesPage(t, &first, &second, trigger)
	alpha, beta := persistedAnnotation{Content: "Alpha"}, persistedAnnotation{Content: "Beta"}
	for _, annotation := range []*persistedAnnotation{&alpha, &beta} {
		if err := model.CreateRelated(client.Context(), &second, annotation, "annotations"); err != nil {
			t.Fatal(err)
		}
	}
	state := map[string]any{
		"show": "no", "trigger": "edit", "notes": []string{"mine"}, "notes.mine._record": first.ID, "notes.mine.body": "Old body",
		"notes.mine.annotations": []string{"1"}, "notes.mine.annotations.1._record": nil, "notes.mine.annotations.1.content": "Old draft",
	}
	reveal := revealEdit(client, "show", map[string]any{"show": "yes"})
	client.PostJSON(methodsURL, update("trigger", state)).AssertOK().AssertJSONPath("state", map[string]any{
		"show": "yes", "notes.mine._record": second.ID, "notes.mine.body": "Second", "notes.mine.annotations": []string{"0", "1"},
		"notes.mine.annotations.0._record": alpha.ID, "notes.mine.annotations.0.content": "Hook",
		"notes.mine.annotations.1._record": beta.ID, "notes.mine.annotations.1.content": "Beta",
	})
	for _, action := range []string{"replace list", "replace parent"} {
		client.PostJSON(methodsURL, update("trigger", holding(state, map[string]any{"trigger": action}))).AssertOK().AssertJSONPath("state", map[string]any{
			"show": "yes", "notes.mine._record": second.ID, "notes.mine.body": "Second", "notes.mine.annotations": []string{"0"},
			"notes.mine.annotations.0._record": nil, "notes.mine.annotations.0.content": "Hook",
		})
	}
	assertSubmitted(t, submitRevealed(client, reveal, state, "trigger"))
	client.AssertDatabaseCount("persisted_annotations", 2).
		AssertDatabaseHas("persisted_annotations", db.Values{"id": alpha.ID, "note_id": second.ID, "content": "Hook"}).
		AssertDatabaseHas("persisted_annotations", db.Values{"id": beta.ID, "note_id": second.ID, "content": "Beta"})
}

func TestAddingToACollectionCountsItsSharedPathOnceTowardsTheFormLimit(t *testing.T) {
	client, _ := newNotesPage(t, forms.NewForm("form").MaxItemsForProcessing(1), false, forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")}), hiddenNotesHelper())
	state := map[string]any{"show": "yes", "notes": []string{}}
	response := client.PostJSON(methodsURL, call("form.mapped", "add", map[string]any{}, state)).AssertOK().JSON[map[string]any]()
	changes, _ := response["state"].(map[string]any)
	keys, _ := changes["notes"].([]any)
	if len(keys) != 1 {
		t.Fatalf("got %v, want one new note", changes)
	}
	state = holding(state, changes)
	client.PostJSON(methodsURL, call("form.mapped", "add", map[string]any{}, state)).AssertOK().AssertJSONMissingPath("state")
	state["notes."+keys[0].(string)+".body"] = "First"
	assertSubmitted(t, submitEdit(client, state))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "First"})
}

func TestRevealingAnOwnedCollectionLoadsAuthorizedRowsAndOnlyWritesSubmittedCollections(t *testing.T) {
	var selected int64
	var writes int
	var denyRead bool
	annotations := forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").
		RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().
			AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
				if operation == filament.PersistenceOperationRead && denyRead {
					return web.Errorf(http.StatusForbidden, "Cannot read annotations")
				}
				if operation != filament.PersistenceOperationRead {
					writes++
				}

				return nil
			})).Schema([]filament.Component{forms.NewTextInput("content")})
	notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").
		RelationshipPersistence(filament.NewModelPersistence[conditionalNote]().
			AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
				if operation != filament.PersistenceOperationRead {
					writes++
				}

				return nil
			})).Schema([]filament.Component{
		forms.NewTextInput("body"),
		forms.NewTextInput("original").Attribute("body").Disabled(true).Submitted(false),
		schemas.NewSection("Annotations").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("/show") != "all" {
				return nil, nil
			}

			return []filament.Component{annotations}, nil
		}),
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(ctx *filament.Context) (*conditionalCollectionArticle, error) {
		record, err := model.Find[conditionalCollectionArticle](ctx, selected)
		return &record, err
	})).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewTextInput("title"),
		forms.NewTextInput("show").Default("none").Live(true).Submitted(false),
		schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("show") == "none" || ctx.String("show") == "" {
				return nil, nil
			}

			return []filament.Component{notes}, nil
		}),
	}))
	article := conditionalCollectionArticle{Title: "Original", Owner: "Owner"}
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	selected = article.ID
	note := conditionalNote{Body: "Saved"}
	if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
		t.Fatal(err)
	}
	annotation := persistedAnnotation{Content: "Child"}
	if err := model.CreateRelated(client.Context(), &note, &annotation, "annotations"); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"show": "none", "title": "Original"})
	state := map[string]any{"title": "Edited", "show": "all"}
	assertSubmitted(t, submitEdit(client, state, "show"))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited"}).AssertDatabaseCount("persisted_notes", 1).AssertDatabaseCount("persisted_annotations", 1)
	for _, malformed := range []any{nil, "", map[string]any{}, []any{nil}, []string{"bad.key"}, []string{"kept", "kept"}, []any{"kept", nil}} {
		input := map[string]any{"title": "Invalid", "show": "all", "notes": malformed, "notes.kept._record": note.ID}
		client.PostJSON(methodsURL, update("show", input)).AssertUnprocessable().AssertInvalid("notes")
		submitEdit(client, input).AssertUnprocessable().AssertInvalid("notes")
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited"})
		client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseCount("persisted_annotations", 1)
	}
	if writes != 0 {
		t.Fatalf("got %d writes to unsubmitted relationships, want none", writes)
	}

	denyRead = true
	client.PostJSON(methodsURL, update("show", state)).AssertForbidden()
	denyRead = false
	state["show"] = "notes"
	reveal := revealEdit(client, "show", state).AssertJSONPath("state", map[string]any{
		"notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.body": "Saved", "notes.0.original": "Saved",
	})

	// A later reveal must use the retained parent's selector, not its item key.
	state = map[string]any{"title": "Edited", "show": "all", "notes": []string{"kept"}, "notes.kept._record": note.ID, "notes.kept.body": "Changed", "notes.kept.original": "Saved"}
	assertSubmitted(t, submitRevealed(client, reveal, state, "show"))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Changed"}).AssertDatabaseCount("persisted_annotations", 1)
	state["notes.kept.body"] = "Typed"
	response := revealEdit(client, "show", state)
	response.AssertJSONPath("state", map[string]any{"notes.kept.annotations": []string{"0"}, "notes.kept.annotations.0._record": annotation.ID, "notes.kept.annotations.0.content": "Child"})
	state = holding(state, response.JSON[map[string]any]()["state"].(map[string]any))
	assertSubmitted(t, submitRevealed(client, response, state))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Typed"}).AssertDatabaseHas("persisted_annotations", db.Values{"id": annotation.ID, "content": "Child"})
	state["notes.kept.annotations"] = []string{}
	assertSubmitted(t, submitRevealed(client, revealEdit(client, "show", map[string]any{"show": "all"}), state))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseCount("persisted_annotations", 0)
	state["notes"] = []string{}
	assertSubmitted(t, submitRevealed(client, revealEdit(client, "show", map[string]any{"show": "all"}), state))
	client.AssertDatabaseCount("persisted_notes", 0)
}

func TestTransformCreatedRowsDoNotPassItemSelectorsToDescendants(t *testing.T) {
	details := filament.NewSchema(forms.NewTextInput("body")).
		Subject(filament.NewSubject[persistedNote]().ResolveUsing(func(ctx *filament.Context) (*persistedNote, error) {
			if ctx.ItemKey() != "" || ctx.ItemIndex() != -1 {
				t.Errorf("got descendant item selectors %q, %d, want none", ctx.ItemKey(), ctx.ItemIndex())
			}

			return &persistedNote{}, nil
		}))
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "Editor")).
		Schema([]filament.Component{
			forms.NewTextInput("title"),
			forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").
				Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.ItemKey() == "" || ctx.ItemIndex() != 0 {
						t.Errorf("got item schema selectors %q, %d, want a key and index 0", ctx.ItemKey(), ctx.ItemIndex())
					}

					return []filament.Component{schemas.NewSection("Details").Schema(details)}, nil
				}).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"body": "Created"}), nil
				}),
		}))
	assertSubmitted(t, submit(client, map[string]any{"title": "Article", "notes": []string{}}))
	client.AssertDatabaseHas("persisted_notes", db.Values{"body": "Created"})
}

func TestTransformCreatedRowsInHiddenDynamicRelationshipsRequireFieldOptIns(t *testing.T) {
	for _, submitBody := range []bool{false, true} {
		t.Run(fmt.Sprintf("submitBody=%t", submitBody), func(t *testing.T) {
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").
				Hidden(true).SubmittedWhenHidden(true).
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{
						forms.NewTextInput("body").SubmittedWhenHidden(submitBody),
						schemas.NewSection("Details").Schema(func(*filament.Context) ([]filament.Component, error) {
							return nil, errors.New("the hidden section schema was evaluated")
						}),
					}, nil
				}).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"body": "Created"}), nil
				})
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[persistedArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).Value("owner", "Editor")).
				Schema([]filament.Component{forms.NewTextInput("title"), notes}))
			assertSubmitted(t, submit(client, map[string]any{"title": "Article", "notes": []string{}}))
			body := ""
			if submitBody {
				body = "Created"
			}
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": body})
		})
	}
}

func TestTransformCreatedRowsUnderMatchedParentsKeepInheritedSchemaVisibilityButRequireFieldOptIns(t *testing.T) {
	for _, test := range []struct {
		name          string
		hideParent    bool
		submitContent bool
		content       string
	}{
		{"hidden child", false, true, "Created"},
		{"hidden parent", true, true, "Created"},
		{"hidden parent without field opt-in", true, false, ""},
	} {
		t.Run(test.name, func(t *testing.T) {
			article := conditionalCollectionArticle{Title: "Article", Owner: "Editor"}
			annotations := forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").
				Hidden(!test.hideParent).
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{forms.NewTextInput("content").SubmittedWhenHidden(test.submitContent)}, nil
				}).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"content": "Created"}), nil
				})
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").
				Hidden(test.hideParent).SubmittedWhenHidden(true).Schema([]filament.Component{annotations})
			client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) { return &article, nil })).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().
				AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).
				Schema([]filament.Component{forms.NewTextInput("title"), notes}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := conditionalNote{Body: "Stored"}
			if err := model.CreateRelated(client.Context(), &article, &note, "notes"); err != nil {
				t.Fatal(err)
			}

			assertSubmitted(t, submitEdit(client, map[string]any{
				"title": article.Title, "notes": []string{"0"}, "notes.0._record": note.ID, "notes.0.annotations": []string{},
			}))
			client.AssertDatabaseCount("persisted_annotations", 1).
				AssertDatabaseHas("persisted_annotations", db.Values{"note_id": note.ID, "content": test.content})
		})
	}
}

func TestTransformCreatedRowsExcludeUnsubmittedAttributesAndRelationshipCollections(t *testing.T) {
	allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
	client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().AuthorizeUsing(allow).Value("owner", "Owner")).
		Schema([]filament.Component{
			forms.NewTextInput("title"),
			forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[conditionalNote]().AuthorizeUsing(allow)).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{
						"body": "Allowed", "driver": "Do not write",
						"annotation":  map[string]any{"content": "Do not create"},
						"annotations": []any{map[string]any{"content": "Do not create"}},
					}), nil
				}).Schema([]filament.Component{
				forms.NewTextInput("body"),
				forms.NewTextInput("driver").Attribute("body").Submitted(false),
				schemas.NewSection("Annotation").StatePath("annotation").Relationship[conditionalNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(allow)).
					RelationshipCondition(func(*filament.Context) (bool, error) {
						return false, errors.New("excluded relationship condition ran")
					}).Schema([]filament.Component{forms.NewTextInput("content").Submitted(false)}),
				forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(allow)).Submitted(false).
					Schema([]filament.Component{forms.NewTextInput("content")}),
			}),
		}))
	assertSubmitted(t, submit(client, map[string]any{"title": "Created", "notes": []string{}}))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "Allowed"}).AssertDatabaseCount("persisted_annotations", 0)
}

func TestTransformCreatedRowsRespectFieldAndLayoutParticipation(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*forms.TextInput, *schemas.Section)
		outer     bool
		body      string
	}{
		{"hidden field", func(field *forms.TextInput, _ *schemas.Section) { field.Hidden(true) }, false, ""},
		{"disabled field", func(field *forms.TextInput, _ *schemas.Section) { field.Disabled(true) }, false, ""},
		{"hidden layout", func(_ *forms.TextInput, layout *schemas.Section) { layout.Hidden(true) }, false, ""},
		{"disabled layout", func(_ *forms.TextInput, layout *schemas.Section) { layout.Disabled(true) }, false, ""},
		{"hidden field opt-in", func(field *forms.TextInput, _ *schemas.Section) {
			field.Hidden(true).SubmittedWhenHidden(true)
		}, false, "Injected"},
		{"disabled field opt-in", func(field *forms.TextInput, _ *schemas.Section) {
			field.Disabled(true).SubmittedWhenDisabled(true)
		}, false, "Injected"},
		{"layout opt-in", func(field *forms.TextInput, layout *schemas.Section) {
			layout.Hidden(true).Disabled(true)
			field.SubmittedWhenHidden(true).SubmittedWhenDisabled(true)
		}, false, "Injected"},
		{"outer opt-in does not cross rebuilt boundary", func(field *forms.TextInput, _ *schemas.Section) { field.Hidden(true) }, true, ""},
	} {
		t.Run(test.name, func(t *testing.T) {
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			field := forms.NewTextInput("body")
			layout := schemas.NewSection("Fields").Schema([]filament.Component{field})
			test.configure(field, layout)
			notes := forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[conditionalNote]().AuthorizeUsing(allow)).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"body": "Injected"}), nil
				}).Schema([]filament.Component{layout})
			if test.outer {
				notes.Hidden(true).SubmittedWhenHidden(true)
			}
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().AuthorizeUsing(allow).Value("owner", "Owner")).
				Schema([]filament.Component{forms.NewTextInput("title"), notes}))
			assertSubmitted(t, submit(client, map[string]any{"title": "Created", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": test.body})
		})
	}
}

func TestTransformCreatedRowsRespectNestedRelationshipCollectionParticipation(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*forms.Repeater, *schemas.Section)
		count     int
	}{
		{"hidden", func(repeater *forms.Repeater, _ *schemas.Section) { repeater.Hidden(true) }, 0},
		{"disabled", func(repeater *forms.Repeater, _ *schemas.Section) { repeater.Disabled(true) }, 0},
		{"hidden layout", func(_ *forms.Repeater, layout *schemas.Section) { layout.Hidden(true) }, 0},
		{"disabled layout", func(_ *forms.Repeater, layout *schemas.Section) { layout.Disabled(true) }, 0},
		{"hidden opt-in", func(repeater *forms.Repeater, _ *schemas.Section) {
			repeater.Hidden(true).SubmittedWhenHidden(true)
		}, 1},
		{"disabled opt-in", func(repeater *forms.Repeater, _ *schemas.Section) {
			repeater.Disabled(true).SubmittedWhenDisabled(true)
		}, 1},
		{"layout opt-ins inherited by descendants", func(repeater *forms.Repeater, layout *schemas.Section) {
			layout.Hidden(true).Disabled(true)
			repeater.SubmittedWhenHidden(true).SubmittedWhenDisabled(true)
		}, 1},
		{"unsubmitted shared-path sibling first", func(repeater *forms.Repeater, layout *schemas.Section) {
			layout.Schema([]filament.Component{
				forms.NewRepeater("annotations").DefaultItems(0).Key("plain").Submitted(false).Schema([]filament.Component{forms.NewTextInput("content")}), repeater,
			})
		}, 1},
		{"unsubmitted shared-path sibling last", func(repeater *forms.Repeater, layout *schemas.Section) {
			layout.Schema([]filament.Component{
				repeater, forms.NewRepeater("annotations").DefaultItems(0).Key("plain").Submitted(false).Schema([]filament.Component{forms.NewTextInput("content")}),
			})
		}, 1},
	} {
		t.Run(test.name, func(t *testing.T) {
			allow := func(*filament.Context, filament.PersistenceOperation) error { return nil }
			annotations := forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().AuthorizeUsing(allow)).
				Schema([]filament.Component{forms.NewTextInput("content")})
			layout := schemas.NewSection("Annotations").Schema([]filament.Component{annotations})
			test.configure(annotations, layout)
			client := newPage(t, forms.NewForm("form").Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().AuthorizeUsing(allow).Value("owner", "Owner")).
				Schema([]filament.Component{
					forms.NewTextInput("title"),
					forms.NewRepeater("notes").DefaultItems(0).Relationship[conditionalCollectionArticle, conditionalNote]("Notes").RelationshipPersistence(filament.NewModelPersistence[conditionalNote]().AuthorizeUsing(allow)).
						SubmitUsing(func(_ *filament.Context, value any) (any, error) {
							return append(value.([]any), map[string]any{"body": "Created", "annotations": []any{map[string]any{"content": "Injected"}}}), nil
						}).Schema([]filament.Component{forms.NewTextInput("body"), layout}),
				}))
			assertSubmitted(t, submit(client, map[string]any{"title": "Created", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseCount("persisted_annotations", test.count)
			if test.count != 0 {
				client.AssertDatabaseHas("persisted_annotations", db.Values{"content": "Injected"})
			}
		})
	}
}
