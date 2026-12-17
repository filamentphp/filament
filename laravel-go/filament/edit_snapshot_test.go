package filament_test

import (
	"errors"
	"fmt"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/webtest"
)

type methodConflict struct {
	Conflict struct {
		Fields []map[string]any `json:"fields"`
	} `json:"conflict"`
}

func postEdit(client *laraveltest.Client, request map[string]any) *webtest.Response {
	props := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props")
	if baseline, ok := props["editBaseline"]; ok {
		request["editBaseline"] = baseline
	}

	return client.PostJSON(methodsURL, request)
}

func submitEdit(client *laraveltest.Client, state map[string]any, updated ...string) *webtest.Response {
	return postEdit(client, map[string]any{"component": "form", "method": "submit", "state": state, "updated": updated})
}

func revealEdit(client *laraveltest.Client, driver string, state map[string]any) *webtest.Response {
	return postEdit(client, update(driver, state)).AssertOK()
}

func submitRevealed(client *laraveltest.Client, reveal *webtest.Response, state map[string]any, updated ...string) *webtest.Response {
	request := map[string]any{"component": "form", "method": "submit", "state": state, "updated": updated}
	if baseline, ok := reveal.JSON[map[string]any]()["editBaseline"]; ok {
		request["editBaseline"] = baseline
	}

	return client.PostJSON(methodsURL, request)
}

type manualProject struct {
	ID       string `json:"-"`
	Version  int    `json:"-"`
	Headline string `json:"headline"`
	Summary  string `json:"summary"`
}

func manualEditor(project *manualProject) *forms.Form {
	return forms.NewForm("form").ProtectAgainstConflicts(true).
		Subject(filament.NewSubject[manualProject]().ResolveUsing(func(*filament.Context) (*manualProject, error) {
			return new(*project), nil
		})).
		SubjectKey(func(ctx *filament.Context) (string, error) {
			current, err := ctx.Subject[manualProject]()
			if err != nil {
				return "", err
			}

			return current.ID, nil
		}).
		FillUsing(func(ctx *filament.Context) (*manualProject, error) { return ctx.Subject[manualProject]() }).
		Schema([]filament.Component{forms.NewTextInput("headline"), forms.NewTextInput("summary").Required(true)})
}

func TestConflictProtectionRequiresPersistenceOrAManualEditor(t *testing.T) {
	configured := func() *forms.Form {
		return manualEditor(nil).SubmitUsing(func(*filament.Context, manualProject) error { return nil })
	}
	for _, test := range []struct {
		form *forms.Form
		want string
	}{
		{forms.NewForm("form").ProtectAgainstConflicts(true), "ProtectAgainstConflicts requires model persistence"},
		{configured().Subject(filament.NewSubject[manualProject]()), "ResolveUsing"},
		{configured().Subject(filament.NewMapSubject(map[string]any{})), "ResolveUsing"},
		{configured().WithoutSubjectKey(), "SubjectKey"},
		{configured().SubjectKey(" \t"), "blank"},
		{configured().FillUsing[any](nil), "FillUsing"},
		{manualEditor(nil), "SubmitUsing"},
		{configured().SubmitDirectly(true), "SubmitDirectly"},
	} {
		panel := filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(filament.NewSchema(test.form)))
		if err := startupError(panel); err == nil || !strings.Contains(err.Error(), test.want) {
			t.Fatalf("got %v, want error containing %q", err, test.want)
		}
	}
}

func TestManualEditsCheckTheResolvedKeyAndValidateTheMergedValuesBeforeSaving(t *testing.T) {
	project := manualProject{ID: "first", Headline: "Original", Summary: "Initial"}
	client := newPage(t, manualEditor(&project).SubmitUsing(func(*filament.Context, manualProject) error {
		t.Error("unexpected save")

		return nil
	}))
	request := call("form", "submit", nil, map[string]any{"headline": "Draft", "summary": "Initial"})
	request["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	project.ID = "second"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "reload").AssertJSONMissingPath("submitted")
	project.ID = " "
	client.Get(editPage).AssertInternalServerError()
	project.ID, project.Summary = "first", ""
	assertErrors(t, client.PostJSON(methodsURL, request), "summary")
}

func TestManualEditsReportTheSaveWithoutReloadingADifferentSubject(t *testing.T) {
	for _, source := range []string{"resolver", "replacement"} {
		t.Run(source, func(t *testing.T) {
			project := manualProject{ID: "one", Headline: "Original", Summary: "Initial"}
			other := manualProject{ID: "two", Headline: "Different", Summary: "Private"}
			keys, saves := 0, 0
			editor := manualEditor(&project).SubjectKey(func(ctx *filament.Context) (string, error) {
				keys++
				current, err := ctx.Subject[manualProject]()
				if err != nil {
					return "", err
				}

				return current.ID, nil
			}).SubmitUsing(func(ctx *filament.Context, _ manualProject) error {
				saves++
				if source == "replacement" {
					return ctx.ReplaceSubject(&other)
				}
				project = other

				return nil
			})
			submitEdit(newPage(t, editor), map[string]any{"headline": "Draft", "summary": "Initial"}).
				AssertOK().AssertExactJSON(map[string]any{"result": nil, "savedWithoutReload": true})
			if saves != 1 || keys != 3 {
				t.Fatalf("got %d saves and %d key resolutions, want one save and one key per initial, comparison and refill snapshot", saves, keys)
			}
		})
	}
}

func TestManualEditsCompareTheOriginalDraftAfterARejectedWriteWithoutReplayingOrApplyingIt(t *testing.T) {
	project := manualProject{ID: "one", Version: 1, Headline: "Original", Summary: "Initial"}
	saves, handoffs := 0, 0
	var filled *manualProject
	editor := manualEditor(&project).FillUsing(func(ctx *filament.Context) (*manualProject, error) {
		var err error
		filled, err = ctx.Subject[manualProject]()

		return filled, err
	}).SubmitResultUsing(func(ctx *filament.Context, data manualProject) (string, error) {
		saves++
		current, err := ctx.Subject[manualProject]()
		if err != nil {
			return "", err
		}
		if current != filled || current.Version != project.Version || data.Headline != "Draft" || data.Summary != project.Summary {
			t.Errorf("got subject %+v and data %+v, want the filled subject and merged draft for %+v", current, data, project)
		}
		project.Version++
		if saves == 1 {
			project.Headline, project.Summary = "Published", "Latest"

			return "", fmt.Errorf("stale version: %w", filament.ErrEditConflict)
		}
		project.Headline = "Saved"

		return "success", nil
	})
	modal := schemas.NewModal().Lazy(false).CloseAfterSubmit(false).Schema([]filament.Component{editor}).
		ApplyUsing("form", func(_ *filament.Context, data manualProject, result any) (any, error) {
			handoffs++
			if data.Summary != "Latest" || result != "success" {
				t.Errorf("unexpected handoff: %+v, %v", data, result)
			}

			return result, nil
		})
	client := newPage(t, actions.NewAction("open").Modal(modal))
	child := call("form", "submit", map[string]any{}, map[string]any{"headline": "Draft", "summary": "Initial"})
	child["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.surfaces.modal.content.schema.0.props.editBaseline")
	request := call("open", "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": child}, nil)
	project.Summary, project.Version = "Updated", 2
	conflict := client.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("result.submitted").AssertJSONMissingPath("result.completion").
		AssertJSONPath("result.conflict.fields.0.draft", "Draft").AssertJSONPath("result.conflict.fields.0.saved", "Published").
		JSON[struct {
		Result methodConflict `json:"result"`
	}]().Result.Conflict
	if saves != 1 || handoffs != 0 || len(conflict.Fields) != 1 {
		t.Fatalf("got %d saves, %d handoffs and %v, want one attempt and only the headline conflict", saves, handoffs, conflict.Fields)
	}
	child["resolutions"] = map[string]any{"headline": map[string]any{"token": conflict.Fields[0]["token"], "choice": "draft"}}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.completion.close", false).
		AssertJSONPath("result.submitted.state.headline", "Saved").AssertJSONPath("result.submitted.state.summary", "Latest").AssertJSONPath("result.result", "success")
	if saves != 2 || handoffs != 1 {
		t.Fatalf("got %d saves and %d handoffs, want two attempts and one handoff", saves, handoffs)
	}
}

func TestManualEditsAskToSaveAgainAfterANonOverlappingRejectionAndHonorTheReplacement(t *testing.T) {
	project := manualProject{ID: "one", Headline: "Original", Summary: "Initial"}
	saves := 0
	client := newPage(t, manualEditor(&project).SubmitUsing(func(ctx *filament.Context, data manualProject) error {
		saves++
		if saves == 1 {
			project.Summary = "Latest"

			return filament.ErrEditConflict
		}
		data.ID, data.Headline = project.ID, "Replacement"

		return ctx.ReplaceSubject(&data)
	}))
	request := call("form", "submit", nil, map[string]any{"headline": "Draft", "summary": "Initial"})
	request["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields", []any{}).AssertJSONMissingPath("conflict.reason").AssertJSONMissingPath("submitted")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("submitted.state.headline", "Replacement").AssertJSONPath("submitted.state.summary", "Latest")
	if saves != 2 {
		t.Fatalf("got %d saves, want 2", saves)
	}
}

func TestManualEditsRefuseConcurrentChangesToDifferentRowsOfTheSameCollection(t *testing.T) {
	rows := []string{"One", "Two"}
	editor := manualEditor(&manualProject{ID: "one"}).FillUsing(func(*filament.Context) (map[string]any, error) {
		return map[string]any{"rows": rows}, nil
	}).Schema([]filament.Component{forms.NewRepeater("rows").Simple(forms.NewTextInput("name"))}).
		SubmitUsing(func(*filament.Context, map[string]any) error {
			t.Error("unexpected collection write")

			return nil
		})
	client := newPage(t, editor)
	request := call("form", "submit", nil, map[string]any{"rows": []string{"0", "1"}, "rows.0.name": "Draft", "rows.1.name": "Two"})
	request["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	rows[1] = "Changed"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("submitted")
}

func TestManualEditsCompareNestedListsByOrderedValuesWithoutDiscardingObjectKeys(t *testing.T) {
	metadata := map[string]any{"0": "value"}
	rows := []map[string]any{
		{"labels": []string{"Removed"}},
		{"labels": []string{"A", "B", "C"}, "metadata": metadata},
	}
	var submitted map[string]any
	editor := manualEditor(&manualProject{ID: "one"}).FillUsing(func(*filament.Context) (map[string]any, error) {
		return map[string]any{"rows": rows}, nil
	}).Schema([]filament.Component{
		forms.NewRepeater("rows").Schema([]filament.Component{
			forms.NewRepeater("labels").Simple(forms.NewTextInput("name")),
			forms.NewHidden("metadata"),
		}),
	}).SubmitUsing(func(_ *filament.Context, data map[string]any) error {
		submitted = data

		return nil
	})
	client := newPage(t, editor)
	state := map[string]any{
		"rows": []string{"1"}, "rows.1.metadata": metadata,
		"rows.1.labels": []string{"2", "1"}, "rows.1.labels.1.name": "B", "rows.1.labels.2.name": "C",
	}
	request := call("form", "submit", nil, state)
	request["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	rows = rows[1:]
	rows[0]["labels"] = []string{"B", "C"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	state["rows.1.labels"], state["rows.1.metadata"] = []string{"1", "2"}, map[string]any{"1": "value"}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	state["rows.1.metadata"] = metadata
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	assertJSONEqual(t, submitted["rows"], rows)
}

func TestManualEditsOnlyInterpretTheSubmitHandlersExplicitRejectionAsAConflict(t *testing.T) {
	for _, failFill := range []bool{true, false} {
		project := manualProject{ID: "one", Headline: "Original", Summary: "Initial"}
		editor := manualEditor(&project).FillUsing(func(ctx *filament.Context) (*manualProject, error) {
			if failFill && ctx.Request().Method == "POST" {
				return nil, filament.ErrEditConflict
			}

			return ctx.Subject[manualProject]()
		}).SubmitUsing(func(*filament.Context, manualProject) error {
			return errors.New("unknown write outcome")
		})
		client := newPage(t, editor)
		submitEdit(client, map[string]any{"headline": "Draft", "summary": "Initial"}).AssertInternalServerError()
	}
}

func TestPersistentFormsOnlyRequireAndIssueBaselinesWhenConflictProtectionIsEnabled(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "server"}
	subject := filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, article.ID)

		return &record, err
	})
	policy := filament.NewModelPersistence[persistedArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
	editor := func(key string) *forms.Form {
		return forms.NewForm(key).Subject(subject).Persistence(policy).Schema([]filament.Component{forms.NewTextInput("title")})
	}
	client := newPage(t,
		editor("ordinary"),
		editor("disabled").ProtectAgainstConflicts(true).ProtectAgainstConflicts(false),
		editor("protected").ProtectAgainstConflicts(false).ProtectAgainstConflicts(true),
	)
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.props.editBaseline").
		AssertPropMissing("page.schema.1.props.editBaseline").Prop[string]("page.schema.2.props.editBaseline")
	state := map[string]any{"title": "Rejected"}
	client.PostJSON(methodsURL, map[string]any{"component": "protected", "method": "submit", "state": state}).
		AssertOK().AssertJSONPath("conflict.reason", "reload").AssertJSONMissingPath("submitted")
	for _, method := range []string{"afterStateUpdated", "submit"} {
		client.PostJSON(methodsURL, map[string]any{"component": "disabled", "method": method, "editBaseline": baseline, "state": state}).
			AssertOK().AssertJSONPath("conflict.reason", "reload").AssertJSONMissingPath("submitted")
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Original"})

	for _, key := range []string{"ordinary", "disabled"} {
		response := client.PostJSON(methodsURL, map[string]any{"component": key, "method": "submit", "state": map[string]any{"title": key}})
		assertSubmitted(t, response.AssertJSONMissingPath("submitted.editBaseline"))
		client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": key})
	}
}

func TestEditBaselineHasRoomWithoutIncreasingTheFormDataLimit(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("title"), forms.NewTextInput("owner").Submitted(false)))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"title": "Published"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"title": "Draft", "owner": strings.Repeat("x", (512<<10)-176)}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}
	response := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.saved", "Published")
	fields := response.JSON[methodConflict]().Conflict.Fields
	request["resolutions"] = map[string]any{"title": map[string]any{"token": fields[0]["token"], "choice": "draft"}}
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	state["owner"] = strings.Repeat("x", 512<<10)
	submitEdit(client, state).AssertStatus(413)
}

func TestConcurrentEditsExtendOnlyNewFieldsWhenALiveDriverRevealsMappedAttributes(t *testing.T) {
	article := persistedArticle{Title: "Stored", Subtitle: new("Original"), Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("subtitle"), forms.NewTextInput("mode").Default("closed").Live(true).Submitted(false),
		schemas.NewSection("Fields").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "open" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("headline").Attribute("title")}, nil
		})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"mode": "open", "subtitle": "Draft"}
	request := update("mode", state)
	request["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"subtitle": "Revised"}); err != nil {
		t.Fatal(err)
	}
	reveal := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("state.headline", "Stored")
	if err := model.Update(client.Context(), &article, db.Values{"title": "Published"}); err != nil {
		t.Fatal(err)
	}
	state["headline"] = "Mine"
	submitRevealed(client, reveal, state).AssertOK().AssertJSONPath("conflict.fields.0.saved", "Revised").AssertJSONPath("conflict.fields.1.saved", "Published")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Published", "subtitle": "Revised"})
}

func TestConcurrentEditsRequireARevealedBaselineBeforeRemovingExistingChildren(t *testing.T) {
	client, article := newNotesPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).MaxItemsForProcessing(2), false, forms.NewRepeater("notes").DefaultItems(0).Schema([]filament.Component{forms.NewTextInput("body")}))
	note := persistedNote{Body: "Saved"}
	if err := model.CreateRelated(client.Context(), article, "notes", &note); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"show": "yes", "notes": []string{}}
	revealEdit(client, "show", state).AssertJSONMissingPath("editBaseline")
	submitEdit(client, state).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseCount("persisted_notes", 1)
	reveal := revealEdit(client, "show", map[string]any{"show": "yes"})
	if err := model.Update(client.Context(), &note, db.Values{"body": "Published"}); err != nil {
		t.Fatal(err)
	}
	submitRevealed(client, reveal, state).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Published"})
	reveal = revealEdit(client, "show", map[string]any{"show": "yes"})
	assertSubmitted(t, submitRevealed(client, reveal, state))
	client.AssertDatabaseCount("persisted_notes", 0)
}

func TestLiveRevealCannotCertifyANewChildUnderALocallyRemovedParent(t *testing.T) {
	for _, scenario := range []string{"collection", "singular", "filtered", "empty", "later"} {
		t.Run(scenario, func(t *testing.T) {
			article := conditionalCollectionArticle{Title: "Original", Owner: "private"}
			relation := "annotations"
			if scenario == "singular" {
				relation = "annotation"
			}
			details := schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("/mode") != "advanced" {
					return nil, nil
				}
				if relation == "annotation" {
					return []filament.Component{schemas.NewSection("Annotation").StatePath("annotation").Relationship[conditionalNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content").Default("New")})}, nil
				}

				annotations := forms.NewRepeater("annotations").DefaultItems(0).Relationship[conditionalNote, persistedAnnotation]("Annotations").Schema([]filament.Component{forms.NewTextInput("content")})
				if scenario != "collection" {
					annotations.RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedAnnotation]) *model.Builder[persistedAnnotation] {
						return query.Where("content", "!=", "Remote")
					}))
				}

				return []filament.Component{annotations}, nil
			})
			client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) {
				return &article, nil
			})).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				forms.NewTextInput("mode").Live(true).Submitted(false),
				forms.NewRepeater("notes").Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body"), details}),
			}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			kept, removed := conditionalNote{Body: "A"}, conditionalNote{Body: "B"}
			for _, note := range []*conditionalNote{&kept, &removed} {
				if err := model.CreateRelated(client.Context(), &article, "notes", note); err != nil {
					t.Fatal(err)
				}
			}
			baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
			state := map[string]any{"mode": "advanced", "notes": []string{"a"}, "notes.a._record": kept.ID, "notes.a.body": "A"}
			annotation := persistedAnnotation{Content: "Remote"}
			insert := func() {
				if err := model.CreateRelated(client.Context(), &removed, relation, &annotation); err != nil {
					t.Fatal(err)
				}
			}
			if scenario != "empty" && scenario != "later" {
				insert()
			}
			request := update("mode", state)
			request["editBaseline"] = baseline
			reveal := client.PostJSON(methodsURL, request).AssertOK()
			switch scenario {
			case "empty":
				assertSubmitted(t, submitRevealed(client, reveal, state))
				client.AssertDatabaseCount("persisted_notes", 1)

				return
			case "later":
				insert()
				submitRevealed(client, reveal, state).AssertOK().AssertJSONPath("conflict.reason", "structure")
			default:
				reveal.AssertJSONMissingPath("editBaseline")
				client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}).AssertOK().AssertJSONPath("conflict.reason", "structure")
			}
			client.AssertDatabaseHas("persisted_annotations", db.Values{"id": annotation.ID, "content": "Remote"})
		})
	}
}

func TestConcurrentEditsRecheckChoicesBeforeCallingTheCustomSaver(t *testing.T) {
	article := persistedArticle{Title: "Original", Subtitle: new("Overview"), Owner: "private"}
	saves := 0
	policy := filament.NewModelPersistence[persistedArticle]().
		AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		GenerationUsing(func(_ *filament.Context, article *persistedArticle) (string, error) { return article.Owner, nil }).
		SaveUsing(func(ctx *filament.Context, input struct{ Title, Subtitle string }) (*persistedArticle, error) {
			saves++
			record, err := ctx.Subject[persistedArticle]()
			if err != nil {
				return nil, err
			}
			if record.Subtitle == nil || *record.Subtitle != "Published" {
				t.Fatal("the custom saver didn't receive the freshly locked subject")
			}

			return record, model.Update(ctx, record, db.Values{"title": input.Title, "subtitle": input.Subtitle})
		})
	client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) {
		return &article, nil
	})).Persistence(policy).Schema([]filament.Component{forms.NewTextInput("title").Required(true), forms.NewTextInput("subtitle").Required(true)}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	choices := map[string]map[string]any{}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"title": "Mine", "subtitle": nil}, "resolutions": choices}
	remote := article
	update := func(values db.Values) {
		t.Helper()
		if err := model.Update(client.Context(), &remote, values); err != nil {
			t.Fatal(err)
		}
	}
	update(db.Values{"title": "Theirs", "subtitle": "Published"})
	fields := client.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("submitted").AssertJSONPath("conflict.fields.1.draft", nil).JSON[methodConflict]().Conflict.Fields
	for _, field := range fields {
		choices[field["path"].(string)] = map[string]any{"token": field["token"], "choice": "draft"}
	}
	assertErrors(t, client.PostJSON(methodsURL, request), "subtitle")
	choices["subtitle"]["choice"] = "saved"
	for _, title := range []string{"Third", "Original"} {
		update(db.Values{"title": title})
		fields = client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.saved", title).JSON[methodConflict]().Conflict.Fields
		choices["title"]["token"] = fields[0]["token"]
	}
	if saves != 0 {
		t.Fatalf("got %d saves before resolution, want 0", saves)
	}
	assertSubmitted(t, client.PostJSON(methodsURL, request).AssertJSONPath("submitted.state", map[string]any{"title": "Mine", "subtitle": "Published"}))
	update(db.Values{"owner": "generation 2"})
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "reload")
	if saves != 1 {
		t.Fatalf("got %d saves, want 1", saves)
	}
}

func TestConcurrentEditsRejectConflictRetriesByAnotherAuthorizedUser(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	updates := 0
	form := articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title").AfterStateUpdated(func(*filament.Context) error {
		updates++

		return nil
	}), forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body")}))
	client := newClient(t, loginPanel("admin").CanAccessPanel(true).Pages(filament.NewPage("edit").Content([]filament.Component{form})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	editor := client.ActingAs(&panelUser{ID: 1})
	baseline := editor.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"title": "Published"}); err != nil {
		t.Fatal(err)
	}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"title": "Mine"}}
	fields := editor.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.saved", "Published").JSON[methodConflict]().Conflict.Fields
	request["resolutions"] = map[string]any{"title": map[string]any{"token": fields[0]["token"], "choice": "draft"}}
	request["updated"] = []string{"title"}

	other := client.ActingAs(&panelUser{ID: 2})
	other.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.title", "Published")
	live := update("title", map[string]any{"title": "Mine"})
	live["editBaseline"] = baseline
	other.PostJSON(methodsURL, live).AssertOK().AssertJSONPath("conflict.reason", "unavailable").AssertJSONMissingPath("state")
	add := call("form.notes", "add", map[string]any{}, map[string]any{"title": "Mine", "notes": []string{}})
	add["editBaseline"], add["updated"] = baseline, []string{"title"}
	other.PostJSON(methodsURL, add).AssertOK().AssertJSONPath("conflict.reason", "unavailable").AssertJSONMissingPath("state")
	other.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("submitted").AssertJSONPath("conflict.reason", "unavailable").AssertJSONPath("conflict.fields", []any{})
	if updates != 0 {
		t.Fatalf("got %d draft updates for another user, want 0", updates)
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Published"})

	assertSubmitted(t, editor.PostJSON(methodsURL, request))
	if updates != 1 {
		t.Fatalf("got %d draft updates for the original user, want 1", updates)
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "title": "Mine"})
}

func TestConcurrentEditsLockAfterDraftHooksAndReleaseBeforeRenderingConflicts(t *testing.T) {
	var connection *db.DB
	var tree recoveryTree
	title := forms.NewTextInput("title").AfterStateUpdated(func(ctx *filament.Context) error {
		if db.From(ctx) != connection {
			t.Error("the draft hook ran inside the edit transaction")
		}
		if err := model.Update(ctx, &tree.article, db.Values{"title": "Published"}); err != nil {
			return err
		}

		return model.Update(ctx, &tree.details, db.Values{"summary": "Revised"})
	}).Placeholder(func(ctx *filament.Context) (string, error) {
		if db.From(ctx) != connection {
			t.Error("the conflict rendered inside the edit transaction")
		}

		return "Title", nil
	})
	client := newPage(t, articleEditor(&tree.article.ID, filament.NewModelPersistence[persistedArticle](), title,
		schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{forms.NewTextInput("summary")})))
	connection = db.From(client.Context())
	tree = seedRecoveryTree(client.Context(), t, "Original")
	submitEdit(client, map[string]any{"title": "Mine", "details.summary": "Draft"}, "title").AssertOK().
		AssertJSONPath("conflict.fields.0.saved", "Published").AssertJSONPath("conflict.fields.1.saved", "Revised").AssertJSONPath("schema.0.props.placeholder", "Title")
}

func articleEditor(selected *int64, policy *filament.ModelPersistence[persistedArticle], fields ...filament.Component) *forms.Form {
	return forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(ctx *filament.Context) (*persistedArticle, error) {
		record, err := model.Find[persistedArticle](ctx, *selected)

		return &record, err
	})).Persistence(policy.AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema(fields)
}

type editableProject struct {
	ID   projectID
	Name string
}

func (editableProject) TableName() string { return "projects" }

func TestConcurrentEditsDistinguishModelKeysWithTheSameDisplayLabel(t *testing.T) {
	selected := projectID(1)
	client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[editableProject]().ResolveUsing(func(ctx *filament.Context) (*editableProject, error) {
		record, err := model.Find[editableProject](ctx, selected)

		return &record, err
	})).Persistence(filament.NewModelPersistence[editableProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{forms.NewTextInput("name")}))
	for _, id := range []int64{1, 2} {
		if err := model.Create(client.Context(), &project{ID: id, Name: "Oak"}); err != nil {
			t.Fatal(err)
		}
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	selected = 2
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"name": "Mine"}}).
		AssertOK().AssertJSONMissingPath("submitted").AssertJSONPath("conflict.reason", "reload")
	client.AssertDatabaseHas("projects", db.Values{"id": 2, "name": "Oak"})
}

func TestConcurrentEditsCheckEveryWriterSharingAStatePath(t *testing.T) {
	for _, test := range []struct {
		name   string
		copy   *forms.TextInput
		column string
	}{
		{"display copy", forms.NewTextInput("title").Key("copy").Submitted(false), "title"},
		{"conditional copy", forms.NewTextInput("title").Key("copy").Submitted(filament.State("title").Is("other")), "title"},
		{"other column", forms.NewTextInput("title").Key("copy").Attribute("subtitle"), "subtitle"},
	} {
		t.Run(test.name, func(t *testing.T) {
			article := persistedArticle{Title: "Original", Subtitle: new("Original"), Owner: "private"}
			client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"), test.copy))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
			if err := model.Update(client.Context(), &article, db.Values{test.column: "Remote"}); err != nil {
				t.Fatal(err)
			}
			response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"title": "Mine"}}).AssertOK().AssertJSONMissingPath("submitted")
			if test.column == "title" {
				response.AssertJSONPath("conflict.fields.0.path", "title").AssertJSONPath("conflict.fields.0.saved", "Remote").AssertJSONMissingPath("conflict.fields.1")
			} else {
				response.AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("conflict.fields.0")
			}
			client.AssertDatabaseHas("persisted_articles", db.Values{test.column: "Remote"})
		})
	}
}

func TestConcurrentEditsCheckTheExcludedBindingThatFillsASharedPath(t *testing.T) {
	article := persistedArticle{Title: "Original", Subtitle: new("Original"), Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("title").Key("copy").Attribute("subtitle").Submitted(false), forms.NewTextInput("title")))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"title": "Theirs", "subtitle": "Mine"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"title": "Mine"}}).
		AssertOK().AssertJSONMissingPath("submitted").AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("conflict.fields.0")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Theirs", "subtitle": "Mine"})

	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Edited"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited", "subtitle": "Mine"})
}

func TestConcurrentEditsDistinguishOwnersOfTheSameColumnAtASharedPath(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{forms.NewTextInput("title").Key("copy").Submitted(false)}),
		schemas.NewSection("Article").StatePath("details").Schema([]filament.Component{forms.NewTextInput("title")})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	details := persistedDetails{Summary: "Overview", Title: new("Original")}
	if err := model.CreateRelated(client.Context(), &article, "details", &details); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &details, db.Values{"title": "Mine"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"details.title": "Mine"}}).
		AssertOK().AssertJSONMissingPath("submitted").AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("conflict.fields.0")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"})

	assertSubmitted(t, submitEdit(client, map[string]any{"details.title": "Edited"}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited"}).AssertDatabaseHas("persisted_details", db.Values{"title": "Mine"})
}

func TestConcurrentEditsWithholdComparisonsWhenTheSavedFieldIsHiddenOrDisabled(t *testing.T) {
	for _, test := range []struct {
		name  string
		field *forms.TextInput
	}{
		{"hidden", forms.NewTextInput("title").Hidden(filament.State("subtitle").Is("locked"))},
		{"disabled", forms.NewTextInput("title").Disabled(filament.State("subtitle").Is("locked"))},
	} {
		t.Run(test.name, func(t *testing.T) {
			article := persistedArticle{Title: "Original", Subtitle: new("open"), Owner: "private"}
			client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), test.field, forms.NewTextInput("subtitle")))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
			if err := model.Update(client.Context(), &article, db.Values{"title": "Withheld", "subtitle": "locked"}); err != nil {
				t.Fatal(err)
			}
			state := map[string]any{"title": "Mine", "subtitle": "editing"}
			client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}).AssertOK().AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("conflict.fields.0").AssertDontSee("Withheld")
			client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Withheld", "subtitle": "locked"})
		})
	}
}

func TestConcurrentEditsCannotDeleteASingularChildRevealedByARemoteDriver(t *testing.T) {
	var selected int64
	client := newPage(t, articleEditor(&selected, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"),
		schemas.NewSection("More").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("title") != "published" {
				return nil, nil
			}

			return []filament.Component{schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").RelationshipCondition(false).Schema([]filament.Component{forms.NewTextInput("summary")})}, nil
		})))
	tree := seedRecoveryTree(client.Context(), t, "draft")
	selected = tree.article.ID
	page := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"title": "draft"})
	if err := model.Update(client.Context(), &tree.article, db.Values{"title": "published"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": page.Prop[map[string]any]("page.schema.0.props.state")}).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_details", db.Values{"id": tree.details.ID, "summary": tree.details.Summary})
}

func TestConcurrentEditsKeepRawAttributesAndSingularBindingsRevealedByDefaults(t *testing.T) {
	var selected int64
	client := newPage(t, articleEditor(&selected, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("mode").Default("edit").Submitted(false),
		schemas.NewSection("Editor").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "edit" {
				return nil, nil
			}

			return []filament.Component{
				forms.NewTextInput("title").FillUsing(func(_ *filament.Context, value any) (string, error) {
					return strings.ToUpper(value.(string)), nil
				}),
				schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").Schema([]filament.Component{forms.NewTextInput("summary")}),
			}, nil
		}),
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
			forms.NewTextInput("mode").Default("edit").Submitted(false),
			schemas.NewSection("Editor").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("mode") != "edit" {
					return nil, nil
				}

				return []filament.Component{schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content")})}, nil
			}),
		})))
	tree := seedRecoveryTree(client.Context(), t, "Example")
	selected = tree.article.ID
	page := client.Get(editPage).AssertOK()
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	if state["title"] != "EXAMPLE" || state["details.summary"] != "Example" || state["notes.0.annotation.content"] != "Example" {
		t.Fatalf("got filled state %v, want the uppercase title and both original summaries", state)
	}
	state["details.summary"], state["notes.0.annotation.content"] = "Updated", "Edited"
	if err := model.Update(client.Context(), &tree.article, db.Values{"title": "example"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"id": selected, "title": "example"}).
		AssertDatabaseCount("persisted_details", 1).AssertDatabaseHas("persisted_details", db.Values{"id": tree.details.ID, "summary": "Updated"}).
		AssertDatabaseCount("persisted_annotations", len(tree.annotations)).AssertDatabaseHas("persisted_annotations", db.Values{"id": tree.annotations[0].ID, "content": "Edited"})
}

func TestConcurrentEditsKeepStoredValuesThroughLossyFillsAndWithholdPasswords(t *testing.T) {
	article := persistedArticle{Title: "Example", Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("headline").Attribute("title").Password().FillUsing(func(_ *filament.Context, value any) (string, error) {
			return strings.ToUpper(value.(string)), nil
		}), forms.NewTextInput("subtitle")))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	for _, draft := range []string{"EXAMPLE", "Mine"} {
		page := client.Get(editPage).AssertOK()
		request := map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": map[string]any{"headline": draft, "subtitle": draft}}
		saved := "example"
		if draft == "Mine" {
			saved = "exAmple"
		}
		if err := model.Update(client.Context(), &article, db.Values{"title": saved}); err != nil {
			t.Fatal(err)
		}
		if draft == "Mine" {
			fields := client.PostJSON(methodsURL, request).AssertOK().AssertJSONMissingPath("conflict.fields.0.draft").AssertJSONMissingPath("conflict.fields.0.saved").JSON[methodConflict]().Conflict.Fields
			request["resolutions"] = map[string]any{"headline": map[string]any{"token": fields[0]["token"], "choice": "saved"}}
		}
		assertSubmitted(t, client.PostJSON(methodsURL, request))
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": saved, "subtitle": draft})
	}
}

func TestConcurrentEditsProtectSingularMembershipAndCheckRemovalAfterValidation(t *testing.T) {
	var selected int64
	policy := filament.NewModelPersistence[persistedArticle]().SaveUsing(func(*filament.Context, map[string]any) (*persistedArticle, error) {
		t.Fatal("a conflicting edit ran the saver")

		return nil, nil
	})
	client := newPage(t, articleEditor(&selected, policy, forms.NewTextInput("title").Required(true), forms.NewTextInput("mode").Submitted(false),
		schemas.NewSection("Details").StatePath("details").Relationship[persistedArticle, persistedDetails]("Details").
			RelationshipCondition(filament.State("mode").Is("keep")).Schema([]filament.Component{forms.NewTextInput("summary")})))
	tree := seedRecoveryTree(client.Context(), t, "Original")
	selected = tree.article.ID
	page := client.Get(editPage).AssertOK()
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}
	if err := model.Update(client.Context(), &tree.details, db.Values{"summary": "Published"}); err != nil {
		t.Fatal(err)
	}
	state["title"], state["mode"] = nil, "remove"
	assertErrors(t, client.PostJSON(methodsURL, request), "title")
	state["title"] = "Mine"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_details", db.Values{"summary": "Published"})
	if err := model.Delete(client.Context(), &tree.details); err != nil {
		t.Fatal(err)
	}
	state["mode"] = "keep"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseCount("persisted_details", 0)
}

func newOverlappingRelationshipsPage(t *testing.T, live bool) (*laraveltest.Client, *persistedArticle) {
	t.Helper()
	article := persistedArticle{Title: "Article", Owner: "private"}
	details := schemas.NewSection("Article").Key("article").StatePath("details").Schema([]filament.Component{
		schemas.NewSection("Details").StatePath("content").Relationship[persistedArticle, persistedDetails]("Details").RelationshipCondition(false).Schema([]filament.Component{forms.NewTextInput("summary")}),
	})
	fields := []filament.Component{details}
	if live {
		fields = []filament.Component{
			forms.NewTextInput("mode").Default("closed").Live(true).Submitted(false),
			schemas.NewSection("More").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("mode") != "open" {
					return nil, nil
				}

				return []filament.Component{details}, nil
			}),
		}
	}
	fields = append(fields,
		schemas.NewSection("Note").Key("note").StatePath("details").Relationship[persistedArticle, persistedNote]("Note").Schema([]filament.Component{
			schemas.NewSection("Annotation").StatePath("content").Relationship[persistedNote, persistedAnnotation]("Annotation").
				RelationshipCondition(func(ctx *filament.Context) (bool, error) { return ctx.String("/mode") != "closed", nil }).Schema([]filament.Component{
				forms.NewTextInput("content"),
				forms.NewRepeater("attachments").DefaultItems(0).Relationship[persistedAnnotation, persistedAttachment]("Attachments").Schema([]filament.Component{forms.NewTextInput("name")}),
			}),
		}))
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), fields...))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	note := persistedNote{Body: "Note"}
	if err := model.CreateRelated(client.Context(), &article, "note", &note); err != nil {
		t.Fatal(err)
	}
	annotation := persistedAnnotation{Content: "Original"}
	if err := model.CreateRelated(client.Context(), &note, "annotation", &annotation); err != nil {
		t.Fatal(err)
	}

	return client, &article
}

func TestConcurrentEditsKeepBothSingularRelationshipsAtASharedAbsolutePath(t *testing.T) {
	client, article := newOverlappingRelationshipsPage(t, false)
	state := map[string]any{"details.content.summary": "Summary", "details.content.content": "Edited"}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline"), "state": state}
	details := persistedDetails{Summary: "Summary"}
	if err := model.CreateRelated(client.Context(), article, "details", &details); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseCount("persisted_details", 1)

	request["editBaseline"] = client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &details, db.Values{"title": "Changed outside the form"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_details", db.Values{"title": "Changed outside the form"}).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Original"})

	assertSubmitted(t, submitEdit(client, state))
	client.AssertDatabaseCount("persisted_details", 0).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Edited"})
}

func TestConcurrentEditsCertifyARevealedRelationshipAtAnExistingPathIndependently(t *testing.T) {
	client, article := newOverlappingRelationshipsPage(t, true)
	details := persistedDetails{Summary: "Summary"}
	if err := model.CreateRelated(client.Context(), article, "details", &details); err != nil {
		t.Fatal(err)
	}
	draft := map[string]any{"mode": "open", "details.content.content": "Edited"}
	state := map[string]any{"mode": "open", "details.content.content": "Edited", "details.content.summary": "Summary"}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"mode": "closed", "details.content.content": "Original", "details.content.attachments": []string{}})
	reveal := revealEdit(client, "mode", draft)
	if err := model.Update(client.Context(), &details, db.Values{"title": "Changed outside the form"}); err != nil {
		t.Fatal(err)
	}
	submitRevealed(client, reveal, state).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_details", db.Values{"title": "Changed outside the form"}).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Original"})

	assertSubmitted(t, submitRevealed(client, revealEdit(client, "mode", draft), state))
	client.AssertDatabaseCount("persisted_details", 0).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Edited"})
}

func TestConcurrentEditsDeleteOnlyTheActiveRelationshipAfterHidingASharedPath(t *testing.T) {
	client, article := newOverlappingRelationshipsPage(t, true)
	details := persistedDetails{Summary: "Summary"}
	if err := model.CreateRelated(client.Context(), article, "details", &details); err != nil {
		t.Fatal(err)
	}
	open := map[string]any{"mode": "open", "details.content.content": "Original", "details.content.attachments": []string{}}
	closed := map[string]any{"mode": "closed", "details.content.content": "Original", "details.content.attachments": []string{}}
	reveal := revealEdit(client, "mode", open)
	hide := update("mode", closed)
	hide["editBaseline"] = reveal.JSON[map[string]any]()["editBaseline"]
	client.PostJSON(methodsURL, hide).AssertOK().AssertJSONMissingPath("editBaseline")
	if err := model.Update(client.Context(), &details, db.Values{"title": "Changed while hidden"}); err != nil {
		t.Fatal(err)
	}
	reopen := update("mode", open)
	reopen["editBaseline"] = hide["editBaseline"]
	client.PostJSON(methodsURL, reopen).AssertOK().AssertJSONMissingPath("editBaseline")
	open["details.content.summary"] = "Summary"
	submitRevealed(client, reveal, open).AssertOK().AssertJSONPath("conflict.reason", "structure")

	annotation, err := model.Query[persistedAnnotation]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	attachment := persistedAttachment{Name: "Added"}
	if err := model.CreateRelated(client.Context(), &annotation, "attachments", &attachment); err != nil {
		t.Fatal(err)
	}
	submitRevealed(client, reveal, closed).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseCount("persisted_annotations", 1).AssertDatabaseCount("persisted_attachments", 1)
	if err := model.Delete(client.Context(), &attachment); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, submitRevealed(client, reveal, closed))
	client.AssertDatabaseCount("persisted_annotations", 0).AssertDatabaseHas("persisted_details", db.Values{"title": "Changed while hidden"})
	submitRevealed(client, reveal, closed).AssertOK().AssertJSONPath("conflict.reason", "structure")
}

func TestConcurrentEditsMatchRowsAcrossReorderingAndAdditionsAndRejectDestructiveClears(t *testing.T) {
	var selected int64
	client := newPage(t, articleEditor(&selected, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").OrderColumn("position").Schema([]filament.Component{
			forms.NewTextInput("body"),
			schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content")}),
		})))
	tree := seedRecoveryTree(client.Context(), t, "Original")
	selected = tree.article.ID
	page := client.Get(editPage).AssertOK()
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}
	state["notes.0.annotation.content"] = "Revised"
	if err := model.Update(client.Context(), &tree.notes[0], db.Values{"position": 2}); err != nil {
		t.Fatal(err)
	}
	if err := model.Update(client.Context(), &tree.notes[1], db.Values{"body": "Published"}); err != nil {
		t.Fatal(err)
	}
	added := persistedNote{Body: "Added", Position: 3}
	if err := model.CreateRelated(client.Context(), &tree.article, "notes", &added); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(client.Context(), &added, "annotation", &persistedAnnotation{Content: "New"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	client.AssertDatabaseCount("persisted_notes", 3).AssertDatabaseHas("persisted_notes", db.Values{"id": tree.notes[1].ID, "body": "Published", "position": 1}).
		AssertDatabaseHas("persisted_annotations", db.Values{"id": tree.annotations[0].ID, "content": "Revised"})
	page = client.Get(editPage).AssertOK()
	request["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	request["state"] = map[string]any{"title": "Mine", "notes": []string{}}
	if err := model.Update(client.Context(), &tree.annotations[0], db.Values{"content": "Newer"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	if err := model.Delete(client.Context(), &tree.annotations[1]); err != nil {
		t.Fatal(err)
	}
	if err := model.Delete(client.Context(), &tree.notes[1]); err != nil {
		t.Fatal(err)
	}
	request["state"] = page.Prop[map[string]any]("page.schema.0.props.state")
	request["method"] = "afterStateUpdated"
	client.PostJSON(methodsURL, request).AssertNotFound()
	request["method"] = "submit"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Original"}).AssertDatabaseCount("persisted_notes", 2)
}

func TestConcurrentEditsRecognizeMissingRowsOnlyUnderTheirOriginalParent(t *testing.T) {
	var selected int64
	client := newPage(t, articleEditor(&selected, filament.NewModelPersistence[persistedArticle](),
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{
			schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{
				forms.NewRepeater("attachments").DefaultItems(0).Relationship[persistedAnnotation, persistedAttachment]("Attachments").Schema([]filament.Component{forms.NewTextInput("name")}),
			}),
		})))
	tree := seedRecoveryTree(client.Context(), t, "Original")
	selected = tree.article.ID
	attachment := persistedAttachment{Name: "Original"}
	if err := model.CreateRelated(client.Context(), &tree.annotations[0], "attachments", &attachment); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	state := map[string]any{"notes": []string{"row"}, "notes.row._record": tree.notes[1].ID, "notes.row.annotation.attachments": []string{"file"}, "notes.row.annotation.attachments.file._record": attachment.ID}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}
	client.PostJSON(methodsURL, request).AssertNotFound()
	state["notes.row._record"] = tree.notes[0].ID
	if err := model.Delete(client.Context(), &attachment); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
}

func TestConcurrentEditsCannotDeleteThePreviousFiltersRowsAfterSwitchingFilters(t *testing.T) {
	article := persistedArticle{Title: "Draft", Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"),
		schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			title := ctx.String("title")
			policy := filament.NewModelPersistence[persistedNote]().ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedNote]) *model.Builder[persistedNote] {
				return query.Where("body", "=", title)
			})

			return []filament.Component{forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(policy).Schema([]filament.Component{forms.NewTextInput("body")})}, nil
		})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	for _, body := range []string{"Draft", "Published"} {
		if err := model.CreateRelated(client.Context(), &article, "notes", &persistedNote{Body: body}); err != nil {
			t.Fatal(err)
		}
	}
	submitEdit(client, map[string]any{"title": "Published", "notes": []string{}}).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Draft"}).AssertDatabaseCount("persisted_notes", 2)
}

type listArticle struct {
	ID       int64
	Title    string
	Subtitle db.JSON[[]map[string]any]
	Owner    string
	Notes    []persistedNote `model:"has_many,foreign_key=article_id"`
}

func (listArticle) TableName() string { return "persisted_articles" }

func TestConcurrentEditsCheckTheJSONAttributeSharingARepeaterPathOnlyWhenItSubmits(t *testing.T) {
	for _, test := range []struct {
		name         string
		reveal, both bool
	}{
		{"both from opening", false, true},
		{"both after reveal", true, true},
		{"relationship from opening", false, false},
		{"relationship after reveal", true, false},
	} {
		t.Run(test.name, func(t *testing.T) {
			article := persistedArticle{Title: "Original", Subtitle: new("[]"), Owner: "private"}
			subject := filament.NewSubject[listArticle]().ResolveUsing(func(ctx *filament.Context) (*listArticle, error) {
				record, err := model.Find[listArticle](ctx, article.ID)

				return &record, err
			})
			policy := filament.NewModelPersistence[listArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
			client := newPage(t, forms.NewForm("form").Subject(subject).Persistence(policy).ProtectAgainstConflicts(true).Schema([]filament.Component{
				forms.NewTextInput("show").Submitted(false).Live(true),
				schemas.NewSection("Notes").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if test.reveal && ctx.String("show") != "yes" {
						return nil, nil
					}

					return []filament.Component{
						forms.NewRepeater("notes").Key("attribute").Attribute("subtitle").Submitted(test.both).Schema([]filament.Component{forms.NewTextInput("body")}),
						forms.NewRepeater("notes").Key("mapped").Relationship[listArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body")}),
					}, nil
				}),
			}))
			if err := model.Create(client.Context(), &article); err != nil {
				t.Fatal(err)
			}
			note := persistedNote{Body: "Original"}
			if err := model.CreateRelated(client.Context(), &article, "notes", &note); err != nil {
				t.Fatal(err)
			}
			page := client.Get(editPage).AssertOK()
			baseline := page.Prop[string]("page.schema.0.props.editBaseline")
			state := page.Prop[map[string]any]("page.schema.0.props.state")
			if test.reveal {
				state["show"] = "yes"
				request := update("show", state)
				request["editBaseline"] = baseline
				reveal := client.PostJSON(methodsURL, request).AssertOK().JSON[map[string]any]()
				state = holding(state, reveal["state"].(map[string]any))
				baseline = reveal["editBaseline"].(string)
			}
			state["notes.0.body"] = "Edited"
			const remote = `[{"body":"Remote"}]`
			if err := model.Update(client.Context(), &article, db.Values{"subtitle": remote}); err != nil {
				t.Fatal(err)
			}
			response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state})
			if test.both {
				response.AssertOK().AssertJSONPath("conflict.reason", "structure").AssertJSONMissingPath("submitted")
				client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Original"})
			} else {
				assertSubmitted(t, response)
				client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Edited"})
			}
			client.AssertDatabaseHas("persisted_articles", db.Values{"id": article.ID, "subtitle": remote})
		})
	}
}

func TestConcurrentEditsIgnoreDivergentFieldsInsideExcludedRepeaters(t *testing.T) {
	var selected int64
	client := newPage(t, articleEditor(&selected, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"),
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Submitted(false).Schema([]filament.Component{forms.NewTextInput("body")})))
	tree := seedRecoveryTree(client.Context(), t, "Original")
	selected = tree.article.ID
	page := client.Get(editPage).AssertOK()
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	state["title"], state["notes.0.body"] = "Edited", "Draft"
	if err := model.Update(client.Context(), &tree.notes[0], db.Values{"body": "Published"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited"}).AssertDatabaseHas("persisted_notes", db.Values{"id": tree.notes[0].ID, "body": "Published"})

	page = client.Get(editPage).AssertOK()
	if err := model.Update(client.Context(), &tree.notes[0], db.Values{"body": "Revised"}); err != nil {
		t.Fatal(err)
	}
	state = map[string]any{"title": "Updated", "notes": []string{}}
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Updated"}).AssertDatabaseHas("persisted_notes", db.Values{"id": tree.notes[0].ID, "body": "Revised"})

	page = client.Get(editPage).AssertOK()
	added := persistedNote{Body: "Added"}
	if err := model.CreateRelated(client.Context(), &tree.article, "notes", &added); err != nil {
		t.Fatal(err)
	}
	state["title"] = "Final"
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Final"}).AssertDatabaseCount("persisted_notes", len(tree.notes)+1).
		AssertDatabaseHas("persisted_notes", db.Values{"id": added.ID, "body": "Added"})
}

func TestConcurrentEditsCheckDestructiveClearsAfterMergingTheSubmissionDriver(t *testing.T) {
	var selected int64
	client := newPage(t, articleEditor(&selected, filament.NewModelPersistence[persistedArticle](),
		forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Submitted(filament.State("owner").Is("server")).Schema([]filament.Component{
			forms.NewTextInput("body"),
			schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").Schema([]filament.Component{forms.NewTextInput("content").Submitted(false)}),
		}),
		forms.NewTextInput("title"), forms.NewTextInput("owner")))
	tree := seedRecoveryTree(client.Context(), t, "Original")
	selected = tree.article.ID
	for _, test := range []struct{ before, after, title, content string }{
		{"server", "private", "Edited", "Remote"},
		{"private", "server", "Blocked", "Newer"},
	} {
		baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
		if err := model.Update(client.Context(), &tree.article, db.Values{"owner": test.after}); err != nil {
			t.Fatal(err)
		}
		if err := model.Update(client.Context(), &tree.annotations[0], db.Values{"content": test.content}); err != nil {
			t.Fatal(err)
		}
		state := map[string]any{"title": test.title, "owner": test.before, "notes": []string{}}
		response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state})
		if test.after == "server" {
			response.AssertOK().AssertJSONPath("conflict.reason", "structure")
		} else {
			assertSubmitted(t, response)
		}
		client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Edited", "owner": test.after}).
			AssertDatabaseHas("persisted_notes", db.Values{"id": tree.notes[0].ID}).
			AssertDatabaseHas("persisted_annotations", db.Values{"id": tree.annotations[0].ID, "content": test.content})
	}
}

func TestConcurrentEditsAdoptLaterDriversBeforeCheckingSubmissionAndPreserveNativeValues(t *testing.T) {
	article := persistedArticle{Title: "draft", Subtitle: new("Original"), Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("subtitle").Submitted(filament.State("title").Is("published")).FillUsing(func(_ *filament.Context, value any) (string, error) {
			return strings.ToUpper(value.(string)), nil
		}), forms.NewTextInput("title")))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK()
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}
	if err := model.Update(client.Context(), &article, db.Values{"title": "published", "subtitle": "Remote"}); err != nil {
		t.Fatal(err)
	}
	state["subtitle"] = "Mine"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.saved", "REMOTE")
	state["subtitle"] = "ORIGINAL"
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "published", "subtitle": "Remote"})
}

func TestConcurrentEditsTransformPreservedFieldsForTypedCustomSavers(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	var length int
	policy := filament.NewModelPersistence[persistedArticle]().SaveUsing(func(ctx *filament.Context, input struct{ Title int }) (*persistedArticle, error) {
		length = input.Title

		return ctx.Subject[persistedArticle]()
	})
	client := newPage(t, articleEditor(&article.ID, policy, forms.NewTextInput("title").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
		return len(value.(string)), nil
	})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"title": "Remote"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"title": "Original"}}))
	if length != len("Remote") {
		t.Fatalf("got transformed title length %d, want %d", length, len("Remote"))
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Remote"})
}

func TestSavedChoicesSurviveARevealAndDetermineWhichOtherFieldsNeedReview(t *testing.T) {
	article := persistedArticle{Title: "draft", Subtitle: new("Original"), Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("subtitle").Submitted(filament.State("title").Is("published")), forms.NewTextInput("title"),
		forms.NewTextInput("mode").Live(true).Submitted(false),
		schemas.NewSection("More").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("mode") != "open" {
				return nil, nil
			}

			return []filament.Component{forms.NewTextInput("extra").Submitted(false)}, nil
		})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"title": "published", "subtitle": "Remote"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"title": "archived", "subtitle": "Mine"}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}
	first := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.path", "title").JSON[methodConflict]().Conflict.Fields
	state["mode"] = "open"
	hook := update("mode", state)
	hook["editBaseline"] = baseline
	request["editBaseline"] = client.PostJSON(methodsURL, hook).AssertOK().JSON[map[string]any]()["editBaseline"]
	choices := map[string]map[string]any{"title": {"token": first[0]["token"], "choice": "saved"}}
	request["resolutions"] = choices
	second := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.path", "subtitle").AssertJSONMissingPath("conflict.fields.1").JSON[methodConflict]().Conflict.Fields
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "published", "subtitle": "Remote"})
	choices["subtitle"] = map[string]any{"token": second[0]["token"], "choice": "draft"}
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "published", "subtitle": "Mine"})
}

func TestResolvingADriverCannotRemapAnExistingDraftToAnotherColumn(t *testing.T) {
	article := persistedArticle{Title: "draft", Subtitle: new("Original"), Owner: "private"}
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](),
		forms.NewTextInput("title"), forms.NewTextInput("mode").Submitted(false),
		schemas.NewSection("More").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			column := "subtitle"
			if ctx.String("title") == "published" && ctx.String("mode") == "open" {
				column = "owner"
			}

			return []filament.Component{forms.NewTextInput("copy").Attribute(column)}, nil
		})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.Update(client.Context(), &article, db.Values{"title": "published"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"title": "archived", "mode": "open", "copy": "Mine"}
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": state}
	first := client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.fields.0.path", "title").JSON[methodConflict]().Conflict.Fields
	request["resolutions"] = map[string]map[string]any{"title": {"token": first[0]["token"], "choice": "saved"}}
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_articles", db.Values{"owner": "private", "subtitle": "Original"})
}

func TestRemotelyAddedItemsAndTheirDescendantsKeepNativeValuesThroughLossyFills(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	upper := func(_ *filament.Context, value any) (string, error) { return strings.ToUpper(value.(string)), nil }
	var body, nested string
	root := filament.NewModelPersistence[persistedArticle]().SaveUsing(func(ctx *filament.Context, input struct {
		Title string
		Notes []struct {
			Body       string
			Annotation struct{ Content string }
		}
	},
	) (*persistedArticle, error) {
		body, nested = input.Notes[0].Body, input.Notes[0].Annotation.Content
		record, err := ctx.Subject[persistedArticle]()
		if err != nil {
			return nil, err
		}

		return record, model.Update(ctx, record, db.Values{"title": input.Title})
	})
	writes := 0
	policy := filament.NewModelPersistence[persistedNote]().MutateDataBeforeSaveUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		writes++

		return data, nil
	}).SaveUsing(func(ctx *filament.Context, _ struct{}) (*persistedNote, error) {
		writes++

		return ctx.Subject[persistedNote]()
	})
	client := newPage(t, articleEditor(&article.ID, root, forms.NewTextInput("title"),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(policy).Schema([]filament.Component{
			forms.NewTextInput("body").FillUsing(upper),
			schemas.NewSection("Annotation").StatePath("annotation").Relationship[persistedNote, persistedAnnotation]("Annotation").RelationshipPersistence(filament.NewModelPersistence[persistedAnnotation]().Value("content", "Overwrite")).Schema([]filament.Component{forms.NewTextInput("content").FillUsing(upper)}),
		})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	note := persistedNote{Body: "From elsewhere"}
	if err := model.CreateRelated(client.Context(), &article, "notes", &note); err != nil {
		t.Fatal(err)
	}
	if err := model.CreateRelated(client.Context(), &note, "annotation", &persistedAnnotation{Content: "Mixed case"}); err != nil {
		t.Fatal(err)
	}
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"title": "Mine", "notes": []string{}}}))
	if body != "FROM ELSEWHERE" || nested != "MIXED CASE" || writes != 0 {
		t.Fatalf("custom saver received %q and %q with %d child writes, want transformed values and no child writes", body, nested, writes)
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": "Mine"}).AssertDatabaseHas("persisted_notes", db.Values{"body": "From elsewhere"}).AssertDatabaseHas("persisted_annotations", db.Values{"content": "Mixed case"})
}

func TestMutatingAChangedCollectionCannotDropItsRowsBeforeSaving(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	saves := 0
	root := filament.NewModelPersistence[persistedArticle]().MutateDataBeforeSaveUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["notes"] = []any{}

		return data, nil
	}).SaveUsing(func(ctx *filament.Context, _ struct{}) (*persistedArticle, error) {
		saves++

		return ctx.Subject[persistedArticle]()
	})
	client := newPage(t, articleEditor(&article.ID, root, forms.NewRepeater("notes").Relationship[persistedArticle, persistedNote]("Notes").Schema([]filament.Component{forms.NewTextInput("body")})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	note := persistedNote{Body: "Original"}
	if err := model.CreateRelated(client.Context(), &article, "notes", &note); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK()
	if err := model.Update(client.Context(), &note, db.Values{"body": "Revised"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": page.Prop[map[string]any]("page.schema.0.props.state")}).AssertOK().AssertJSONPath("conflict.reason", "structure")
	if saves != 0 {
		t.Fatalf("got %d saves before rejecting the mutated relationship, want 0", saves)
	}
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Revised"})
}

func TestLiveRevealCertifiesOnlyTheRowsThatItDisplayed(t *testing.T) {
	var article *persistedArticle
	note := persistedNote{Body: "Inserted while revealing"}
	policy := filament.NewModelPersistence[persistedNote]().ModifyRecordsUsing(func(ctx *filament.Context, records []persistedNote) ([]persistedNote, error) {
		if note.ID == 0 {
			return records, model.CreateRelated(ctx, article, "notes", &note)
		}

		return records, nil
	})
	client, article := newNotesPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).MaxItemsForProcessing(2), false, forms.NewRepeater("notes").DefaultItems(0).RelationshipPersistence(policy).Schema([]filament.Component{forms.NewTextInput("body")}))
	reveal := revealEdit(client, "show", map[string]any{"show": "yes"}).AssertJSONPath("state.notes", []string{})
	assertSubmitted(t, submitRevealed(client, reveal, map[string]any{"show": "yes", "notes": []string{}}))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": note.ID, "body": "Inserted while revealing"})
}

func TestConcurrentEditsOnlyCertifyFilledRowsAndRejectTransformsDroppingChanges(t *testing.T) {
	article := persistedArticle{Title: "Original", Owner: "private"}
	added := persistedNote{Body: "Added"}
	remove := false
	policy := filament.NewModelPersistence[persistedNote]().ModifyRecordsUsing(func(ctx *filament.Context, records []persistedNote) ([]persistedNote, error) {
		if added.ID == 0 {
			return records, model.CreateRelated(ctx, &article, "notes", &added)
		}

		return records, nil
	})
	client := newPage(t, articleEditor(&article.ID, filament.NewModelPersistence[persistedArticle](), forms.NewTextInput("title"),
		forms.NewRepeater("notes").DefaultItems(0).Relationship[persistedArticle, persistedNote]("Notes").RelationshipPersistence(policy).
			Schema([]filament.Component{forms.NewTextInput("body")}).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			if remove {
				return []any{}, nil
			}

			return value, nil
		})))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.notes", []string{})
	request := map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": map[string]any{"notes": []string{}, "title": "Mine"}}
	assertSubmitted(t, client.PostJSON(methodsURL, request))
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": added.ID, "body": "Added"})
	page = client.Get(editPage).AssertOK()
	request["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	request["state"] = page.Prop[map[string]any]("page.schema.0.props.state")
	if err := model.Update(client.Context(), &added, db.Values{"body": "Published"}); err != nil {
		t.Fatal(err)
	}
	remove = true
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseHas("persisted_notes", db.Values{"id": added.ID, "body": "Published"})
}

func TestConcurrentEditsCheckFilteredDescendantsBeforeDeletingTheirParent(t *testing.T) {
	article := conditionalCollectionArticle{Title: "Original", Owner: "private"}
	policy := filament.NewModelPersistence[persistedAnnotation]().ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedAnnotation]) *model.Builder[persistedAnnotation] {
		return query.Where("content", "!=", "Hidden")
	})
	client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) {
		return &article, nil
	})).Persistence(filament.NewModelPersistence[conditionalCollectionArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewRepeater("notes").Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema([]filament.Component{
			forms.NewTextInput("body"),
			forms.NewRepeater("annotations").Relationship[conditionalNote, persistedAnnotation]("Annotations").RelationshipPersistence(policy).Schema([]filament.Component{forms.NewTextInput("content")}),
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	note := conditionalNote{Body: "Keep"}
	if err := model.CreateRelated(client.Context(), &article, "notes", &note); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK()
	if err := model.CreateRelated(client.Context(), &note, "annotations", &persistedAnnotation{Content: "Hidden"}); err != nil {
		t.Fatal(err)
	}
	state := map[string]any{"notes": []string{}}
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": page.Prop[string]("page.schema.0.props.editBaseline"), "state": state}).AssertOK().AssertJSONPath("conflict.reason", "structure")
	client.AssertDatabaseCount("persisted_annotations", 1)
	assertSubmitted(t, submitEdit(client, state))
	client.AssertDatabaseCount("persisted_annotations", 0).AssertDatabaseCount("persisted_notes", 0)
}

func TestRemovingAParentWithUnverifiedFilteredGrandchildrenRefusesBeforeSaving(t *testing.T) {
	policy := filament.NewModelPersistence[persistedAnnotation]().ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[persistedAnnotation]) *model.Builder[persistedAnnotation] {
		return query.Where("content", "!=", "Hidden")
	})
	assertUnverifiedRemovalRefused(t, forms.NewRepeater("annotations").Relationship[conditionalNote, persistedAnnotation]("Annotations").RelationshipPersistence(policy).Schema([]filament.Component{
		forms.NewTextInput("content"), forms.NewRepeater("attachments").Relationship[persistedAnnotation, persistedAttachment]("Attachments").Schema([]filament.Component{forms.NewTextInput("name")}),
	}))
}

func TestRemovingAParentWithAHiddenDynamicItemSchemaRefusesBeforeSaving(t *testing.T) {
	for _, placement := range []string{"item", "nested layout"} {
		t.Run(placement, func(t *testing.T) {
			calls := 0
			schema := func(*filament.Context) ([]filament.Component, error) {
				calls++

				return []filament.Component{forms.NewRepeater("attachments").Relationship[persistedAnnotation, persistedAttachment]("Attachments").Schema([]filament.Component{forms.NewTextInput("name")})}, nil
			}
			annotations := forms.NewRepeater("annotations").Relationship[conditionalNote, persistedAnnotation]("Annotations").Hidden(true)
			if placement == "item" {
				annotations.Schema(schema)
			} else {
				annotations.Schema([]filament.Component{schemas.NewSection("Details").Schema(schema)})
			}
			assertUnverifiedRemovalRefused(t, annotations)
			if calls != 0 {
				t.Fatalf("got %d hidden schema calls, want 0", calls)
			}
		})
	}
}

func assertUnverifiedRemovalRefused(t *testing.T, annotations filament.Component) {
	t.Helper()
	article := conditionalCollectionArticle{Title: "Original", Owner: "private"}
	saves := 0
	root := filament.NewModelPersistence[conditionalCollectionArticle]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).SaveUsing(func(ctx *filament.Context, _ struct{}) (*conditionalCollectionArticle, error) {
		saves++

		return ctx.Subject[conditionalCollectionArticle]()
	})
	client := newPage(t, forms.NewForm("form").ProtectAgainstConflicts(true).Subject(filament.NewSubject[conditionalCollectionArticle]().ResolveUsing(func(*filament.Context) (*conditionalCollectionArticle, error) {
		return &article, nil
	})).Persistence(root).Schema([]filament.Component{
		forms.NewRepeater("notes").Relationship[conditionalCollectionArticle, conditionalNote]("Notes").Schema([]filament.Component{
			forms.NewTextInput("body"), annotations,
		}),
	}))
	if err := model.Create(client.Context(), &article); err != nil {
		t.Fatal(err)
	}
	note := conditionalNote{Body: "Keep"}
	if err := model.CreateRelated(client.Context(), &article, "notes", &note); err != nil {
		t.Fatal(err)
	}
	hidden := persistedAnnotation{Content: "Hidden"}
	if err := model.CreateRelated(client.Context(), &note, "annotations", &hidden); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.CreateRelated(client.Context(), &hidden, "attachments", &persistedAttachment{Name: "Keep"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"notes": []string{}}}).AssertOK().AssertJSONPath("conflict.reason", "structure")
	if saves != 0 {
		t.Fatalf("got %d saves before detecting an unverified removal, want 0", saves)
	}
	client.AssertDatabaseCount("persisted_attachments", 1).AssertDatabaseCount("persisted_annotations", 1).AssertDatabaseCount("persisted_notes", 1)
}
