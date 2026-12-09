package filamentlaravel_test

import (
	"fmt"
	"net/http"
	"slices"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/db"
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

func TestPersistenceRejectsDuplicateRelationshipPathsRegardlessOfSchemaOrder(t *testing.T) {
	for _, reversed := range []bool{false, true} {
		t.Run(fmt.Sprint(reversed), func(t *testing.T) {
			var selected int64
			allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
			sections := []filamentlaravel.Component{
				filamentlaravel.NewSection("First").Key("first").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
					RelationshipCondition(false).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary")}),
				filamentlaravel.NewSection("Second").Key("second").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
					Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary")}),
			}
			if reversed {
				slices.Reverse(sections)
			}
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
				AuthorizeUsing(allow).RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
				record, err := model.Find[persistedArticle](ctx, selected)
				return &record, err
			})).Schema(sections))
			record := persistedArticle{Title: "Original", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			details := persistedDetails{Summary: "Original"}
			if err := model.CreateRelated(client.Context(), &record, "details", &details); err != nil {
				t.Fatal(err)
			}
			submit(client, map[string]any{"details.summary": "Typed"}).AssertInternalServerError()
			client.AssertDatabaseCount("persisted_details", 1).
				AssertDatabaseHas("persisted_details", db.Values{"id": details.ID, "summary": "Original"})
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
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[conditionalArticle]().AuthorizeUsing(allow).
		RecordUsing(func(ctx *filamentlaravel.Context) (*conditionalArticle, error) {
			record, err := model.Find[conditionalArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("mode").Default("off").Submitted(false),
		filamentlaravel.NewTextInput("title").SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
			transformed = true
			return value, nil
		}),
		newPersistenceLayout().StatePath("note").Relationship[conditionalArticle]("Note", filamentlaravel.NewPersistence[persistedNote]().
			AuthorizeUsing(func(_ *filamentlaravel.Context, operation filamentlaravel.Operation) error {
				if operation == filamentlaravel.OperationCreate {
					creates++
				}
				return nil
			})).RelationshipCondition(func(ctx *filamentlaravel.Context) (bool, error) {
			checks++
			if transformed {
				t.Error("condition ran after a field submit transformation")
			}
			if _, err := ctx.Record[persistedNote](); err != nil {
				return false, err
			}
			parent, err := ctx.ParentRecord[conditionalArticle]()
			if err != nil || parent == nil || parent.ID != selected {
				return false, fmt.Errorf("incorrect condition parent: %v: %w", parent, err)
			}
			if ctx.Get("mode") == "error" {
				return false, web.Errorf(http.StatusForbidden, "Cannot evaluate this condition.")
			}
			return ctx.Get("mode") == "on", nil
		}).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("body").Required(true),
			filamentlaravel.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().
				AuthorizeUsing(func(_ *filamentlaravel.Context, operation filamentlaravel.Operation) error {
					if operation == filamentlaravel.OperationDelete {
						deleteChecks++
						if denyDeletion {
							return web.Errorf(http.StatusForbidden, "Cannot delete this annotation.")
						}
					}
					return nil
				})).RelationshipCondition(func(ctx *filamentlaravel.Context) (bool, error) {
				if ctx.Get("../mode") != "on" {
					return false, fmt.Errorf("descendant condition ran below a false parent condition")
				}
				return false, nil
			}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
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
	if err := model.CreateRelated(client.Context(), &record, "note", &note); err != nil {
		t.Fatal(err)
	}
	annotation := persistedAnnotation{Content: "Owned descendant"}
	if err := model.CreateRelated(client.Context(), &note, "annotation", &annotation); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"mode": "off", "title": "Original", "note.body": "Original body", "note.annotation.content": "Owned descendant",
	})
	if checks != 0 {
		t.Fatal("condition ran during loading")
	}
	submit(client, map[string]any{"mode": "off", "title": "Invalid", "note.body": ""}).AssertOK().AssertJSONMissingPath("submitted")
	if checks != 0 || transformed {
		t.Fatal("a condition or transformation ran before successful validation")
	}
	submit(client, map[string]any{"mode": "error", "title": "Rejected", "note.body": "Rejected"}).AssertStatus(http.StatusForbidden)
	if transformed || deleteChecks != 0 {
		t.Fatal("a condition error did not stop transformations and persistence")
	}
	submit(client, map[string]any{"mode": "off", "title": "Must roll back", "note.body": "Submitted"}).AssertStatus(http.StatusForbidden)
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "Original"}).
		AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original body"}).AssertDatabaseCount("persisted_annotations", 1)
	denyDeletion = false
	transformed = false
	assertSubmitted(t, submit(client, map[string]any{"mode": "off", "title": "Deleted", "note.body": "Submitted"}))
	client.AssertDatabaseCount("persisted_notes", 0).AssertDatabaseCount("persisted_annotations", 0)
	if deleteChecks != 2 {
		t.Fatalf("got %d descendant delete checks, want 2", deleteChecks)
	}
	transformed = false
	assertSubmitted(t, submit(client, map[string]any{"mode": "off", "title": "Skipped", "note.body": "Do not create"}))
	client.AssertDatabaseCount("persisted_notes", 0)
	if creates != 0 {
		t.Fatalf("got %d child creates for false conditions, want 0", creates)
	}
	for _, body := range []string{"Created", "Updated"} {
		transformed = false
		assertSubmitted(t, submit(client, map[string]any{"mode": "on", "title": body, "note.body": body}))
		client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"article_id": selected, "body": body})
	}
	if creates != 1 || checks != 6 {
		t.Fatalf("got %d creates and %d conditions, want 1 and 6", creates, checks)
	}
}

func TestRelationshipConditionsUseGenericPropsAndLeaveExcludedPathsUnchanged(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*filamentlaravel.Section) *filamentlaravel.Section
		summary   string
	}{
		{"default", func(section *filamentlaravel.Section) *filamentlaravel.Section { return section }, "Submitted"},
		{"fixed false", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.RelationshipCondition(false)
		}, ""},
		{"expression true", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.RelationshipCondition(filamentlaravel.State("mode").Is("on"))
		}, "Submitted"},
		{"expression false", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.RelationshipCondition(filamentlaravel.State("mode").Is("off"))
		}, ""},
		{"replacement", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.RelationshipCondition(func(*filamentlaravel.Context) (bool, error) {
				t.Error("replaced callback ran")
				return false, nil
			}).RelationshipCondition(true)
		}, "Submitted"},
		{"hidden", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.Hidden(true).RelationshipCondition(false)
		}, "Original"},
		{"disabled", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.Disabled(true).RelationshipCondition(false)
		}, "Original"},
		{"unsubmitted", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.RelationshipCondition(false).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary").Submitted(false)})
		}, "Original"},
		{"absent", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.Schema([]filamentlaravel.Component{}).RelationshipCondition(func(*filamentlaravel.Context) (bool, error) {
				t.Error("absent relationship condition ran")
				return false, nil
			})
		}, "Original"},
		{"excluded callback", func(section *filamentlaravel.Section) *filamentlaravel.Section {
			return section.Hidden(true).RelationshipCondition(func(*filamentlaravel.Context) (bool, error) {
				t.Error("excluded relationship condition ran")
				return false, nil
			})
		}, "Original"},
	} {
		t.Run(test.name, func(t *testing.T) {
			var selected int64
			allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
			section := test.configure(filamentlaravel.NewSection("Details").StatePath("details").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary")})).
				Relationship[persistedArticle]("Details", filamentlaravel.NewPersistence[persistedDetails]().AuthorizeUsing(allow))
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
				RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
					record, err := model.Find[persistedArticle](ctx, selected)
					return &record, err
				})).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("mode").Submitted(false), section}))
			record := persistedArticle{Title: "Article", Owner: "Owner"}
			if err := model.Create(client.Context(), &record); err != nil {
				t.Fatal(err)
			}
			selected = record.ID
			details := persistedDetails{Summary: "Original"}
			if err := model.CreateRelated(client.Context(), &record, "details", &details); err != nil {
				t.Fatal(err)
			}
			assertSubmitted(t, submit(client, map[string]any{"mode": "on", "details.summary": "Submitted"}))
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
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().AuthorizeUsing(allow).
		RecordUsing(func(ctx *filamentlaravel.Context) (*persistedArticle, error) {
			record, err := model.Find[persistedArticle](ctx, selected)
			return &record, err
		})).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("mode").Submitted(false),
		filamentlaravel.NewRepeater("notes").Relationship[persistedArticle]("Notes", filamentlaravel.NewPersistence[persistedNote]().AuthorizeUsing(allow)).
			SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
				transformed = true
				items := value.([]any)
				slices.Reverse(items)
				return append([]any{map[string]any{"_record": nil, "body": "Extra", "annotation": map[string]any{"content": "Do not create"}}}, items...), nil
			}).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("driver").Default("drop").Submitted(false),
			filamentlaravel.NewTextInput("body"),
			newPersistenceLayout().StatePath("annotation").Relationship[persistedNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(allow)).
				RelationshipCondition(func(ctx *filamentlaravel.Context) (bool, error) {
					checks++
					record, err := ctx.Record[persistedAnnotation]()
					if err != nil {
						return false, err
					}
					parent, err := ctx.ParentRecord[persistedNote]()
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
				}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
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
	assertSubmitted(t, submit(client, map[string]any{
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
			section := filamentlaravel.NewSection("Details").StatePath("details").
				RelationshipCondition(filamentlaravel.State("mode").Is("on")).
				Relationship[persistedArticle]("Details", filamentlaravel.NewPersistence[persistedDetails]().
				AuthorizeUsing(func(ctx *filamentlaravel.Context, operation filamentlaravel.Operation) error {
					if operation == filamentlaravel.OperationCreate {
						creates++
						parent, err := ctx.ParentRecord[persistedArticle]()
						if err != nil || parent == nil || parent.ID == 0 {
							return fmt.Errorf("write authorization lost its saved parent: %w", err)
						}
					}
					return nil
				})).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("summary")})
			if callback {
				section.RelationshipCondition(func(ctx *filamentlaravel.Context) (bool, error) {
					checks++
					parent, err := ctx.ParentRecord[persistedArticle]()
					if err != nil || parent != nil {
						return false, fmt.Errorf("condition did not retain its unsaved owner: %w", err)
					}
					return ctx.Get("mode") == "on", nil
				})
			}
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[persistedArticle]().
				AuthorizeUsing(func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }).Value("owner", "Owner")).
				Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("title"),
					filamentlaravel.NewTextInput("mode").Default("on").Hidden(true).Submitted(false),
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

func TestTransformCreatedRowsExcludeUnsubmittedAttributesAndRelationshipCollections(t *testing.T) {
	allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
	client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[conditionalCollectionArticle]().AuthorizeUsing(allow).Value("owner", "Owner")).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("title"),
			filamentlaravel.NewRepeater("notes").Relationship[conditionalCollectionArticle]("Notes", filamentlaravel.NewPersistence[conditionalNote]().AuthorizeUsing(allow)).
				SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{
						"body": "Allowed", "driver": "Do not write",
						"annotation":  map[string]any{"content": "Do not create"},
						"annotations": []any{map[string]any{"content": "Do not create"}},
					}), nil
				}).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("body"),
				filamentlaravel.NewTextInput("driver").Attribute("body").Submitted(false),
				filamentlaravel.NewSection("Annotation").StatePath("annotation").Relationship[conditionalNote]("Annotation", filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(allow)).
					RelationshipCondition(func(*filamentlaravel.Context) (bool, error) {
						return false, fmt.Errorf("excluded relationship condition ran")
					}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content").Submitted(false)}),
				filamentlaravel.NewRepeater("annotations").Relationship[conditionalNote]("Annotations", filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(allow)).Submitted(false).
					Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
			}),
		}))
	assertSubmitted(t, submit(client, map[string]any{"title": "Created", "notes": []string{}}))
	client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": "Allowed"}).AssertDatabaseCount("persisted_annotations", 0)
}

func TestTransformCreatedRowsRespectFieldAndLayoutParticipation(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*filamentlaravel.TextInput, *filamentlaravel.Section)
		outer     bool
		body      string
	}{
		{"hidden field", func(field *filamentlaravel.TextInput, _ *filamentlaravel.Section) { field.Hidden(true) }, false, ""},
		{"disabled field", func(field *filamentlaravel.TextInput, _ *filamentlaravel.Section) { field.Disabled(true) }, false, ""},
		{"hidden layout", func(_ *filamentlaravel.TextInput, layout *filamentlaravel.Section) { layout.Hidden(true) }, false, ""},
		{"disabled layout", func(_ *filamentlaravel.TextInput, layout *filamentlaravel.Section) { layout.Disabled(true) }, false, ""},
		{"hidden field opt-in", func(field *filamentlaravel.TextInput, _ *filamentlaravel.Section) {
			field.Hidden(true).SubmittedWhenHidden(true)
		}, false, "Injected"},
		{"disabled field opt-in", func(field *filamentlaravel.TextInput, _ *filamentlaravel.Section) {
			field.Disabled(true).SubmittedWhenDisabled(true)
		}, false, "Injected"},
		{"layout opt-in", func(field *filamentlaravel.TextInput, layout *filamentlaravel.Section) {
			layout.Hidden(true).Disabled(true)
			field.SubmittedWhenHidden(true).SubmittedWhenDisabled(true)
		}, false, "Injected"},
		{"outer opt-in does not cross rebuilt boundary", func(field *filamentlaravel.TextInput, _ *filamentlaravel.Section) { field.Hidden(true) }, true, ""},
	} {
		t.Run(test.name, func(t *testing.T) {
			allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
			field := filamentlaravel.NewTextInput("body")
			layout := filamentlaravel.NewSection("Fields").Schema([]filamentlaravel.Component{field})
			test.configure(field, layout)
			notes := filamentlaravel.NewRepeater("notes").Relationship[conditionalCollectionArticle]("Notes", filamentlaravel.NewPersistence[conditionalNote]().AuthorizeUsing(allow)).
				SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
					return append(value.([]any), map[string]any{"body": "Injected"}), nil
				}).Schema([]filamentlaravel.Component{layout})
			if test.outer {
				notes.Hidden(true).SubmittedWhenHidden(true)
			}
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[conditionalCollectionArticle]().AuthorizeUsing(allow).Value("owner", "Owner")).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("title"), notes}))
			assertSubmitted(t, submit(client, map[string]any{"title": "Created", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseHas("persisted_notes", db.Values{"body": test.body})
		})
	}
}

func TestTransformCreatedRowsRespectNestedRelationshipCollectionParticipation(t *testing.T) {
	for _, test := range []struct {
		name      string
		configure func(*filamentlaravel.Repeater, *filamentlaravel.Section)
		count     int
	}{
		{"hidden", func(repeater *filamentlaravel.Repeater, _ *filamentlaravel.Section) { repeater.Hidden(true) }, 0},
		{"disabled", func(repeater *filamentlaravel.Repeater, _ *filamentlaravel.Section) { repeater.Disabled(true) }, 0},
		{"hidden layout", func(_ *filamentlaravel.Repeater, layout *filamentlaravel.Section) { layout.Hidden(true) }, 0},
		{"disabled layout", func(_ *filamentlaravel.Repeater, layout *filamentlaravel.Section) { layout.Disabled(true) }, 0},
		{"hidden opt-in", func(repeater *filamentlaravel.Repeater, _ *filamentlaravel.Section) {
			repeater.Hidden(true).SubmittedWhenHidden(true)
		}, 1},
		{"disabled opt-in", func(repeater *filamentlaravel.Repeater, _ *filamentlaravel.Section) {
			repeater.Disabled(true).SubmittedWhenDisabled(true)
		}, 1},
		{"layout opt-ins inherited by descendants", func(repeater *filamentlaravel.Repeater, layout *filamentlaravel.Section) {
			layout.Hidden(true).Disabled(true)
			repeater.SubmittedWhenHidden(true).SubmittedWhenDisabled(true)
		}, 1},
		{"unsubmitted shared-path sibling first", func(repeater *filamentlaravel.Repeater, layout *filamentlaravel.Section) {
			layout.Schema([]filamentlaravel.Component{
				filamentlaravel.NewRepeater("annotations").Key("plain").Submitted(false).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}), repeater,
			})
		}, 1},
		{"unsubmitted shared-path sibling last", func(repeater *filamentlaravel.Repeater, layout *filamentlaravel.Section) {
			layout.Schema([]filamentlaravel.Component{
				repeater, filamentlaravel.NewRepeater("annotations").Key("plain").Submitted(false).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")}),
			})
		}, 1},
	} {
		t.Run(test.name, func(t *testing.T) {
			allow := func(*filamentlaravel.Context, filamentlaravel.Operation) error { return nil }
			annotations := filamentlaravel.NewRepeater("annotations").Relationship[conditionalNote]("Annotations", filamentlaravel.NewPersistence[persistedAnnotation]().AuthorizeUsing(allow)).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("content")})
			layout := filamentlaravel.NewSection("Annotations").Schema([]filamentlaravel.Component{annotations})
			test.configure(annotations, layout)
			client := newPage(t, filamentlaravel.NewForm("form").Persistence(filamentlaravel.NewPersistence[conditionalCollectionArticle]().AuthorizeUsing(allow).Value("owner", "Owner")).
				Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("title"),
					filamentlaravel.NewRepeater("notes").Relationship[conditionalCollectionArticle]("Notes", filamentlaravel.NewPersistence[conditionalNote]().AuthorizeUsing(allow)).
						SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
							return append(value.([]any), map[string]any{"body": "Created", "annotations": []any{map[string]any{"content": "Injected"}}}), nil
						}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body"), layout}),
				}))
			assertSubmitted(t, submit(client, map[string]any{"title": "Created", "notes": []string{}}))
			client.AssertDatabaseCount("persisted_notes", 1).AssertDatabaseCount("persisted_annotations", test.count)
			if test.count != 0 {
				client.AssertDatabaseHas("persisted_annotations", db.Values{"content": "Injected"})
			}
		})
	}
}
