package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/web"
)

type articleAttribute string

func (a articleAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).AuthorizeView(func(ctx *filament.Context) error {
		record, err := ctx.Subject[persistedArticle]()
		if err != nil {
			return err
		}

		return auth.Allow(record != nil && record.Title == "Public")
	})
}

func TestViewActionReloadsTheSubjectAndRejectsSubmissionsIncludingRelatedFields(t *testing.T) {
	data, err := os.ReadFile("../../conformance/view-action.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		Label, Heading, Close string
		Denied                int
		Project               struct {
			ID                int64
			Name, Notes, Cost string
		}
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	item := example.Project
	definition := actions.NewViewAction().RequiresConfirmation(true).RequiresConfirmation(false).
		MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) { return data, nil })
	canReadDetails := true
	details := schemas.NewSection("Details").Relationship[persistedArticle, persistedDetails]("details").
		RelationshipPersistence(filament.NewModelPersistence[persistedDetails]().AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
			if operation != filament.PersistenceOperationRead || !canReadDetails {
				return auth.DenyAsNotFound()
			}

			return nil
		})).
		Schema(filament.NewSchema(forms.NewTextInput("summary").SubmittedWhenDisabled(true).Label(func(ctx *filament.Context) (string, error) {
			record, err := ctx.Subject[persistedDetails]()
			if err != nil || record == nil {
				return "No details", err
			}
			article, err := ctx.ParentSubject[persistedArticle]()
			if err != nil || article == nil || article.ID != record.ArticleID {
				t.Fatalf("got %+v, %v, want the owning article", article, err)
			}

			return article.Title + ": " + record.Summary, nil
		})))
	articles := filament.NewResource[persistedArticle]().Actions(definition).
		RecordTitleAttribute("title").Table(tables.NewTable().Columns(tables.NewTextColumn("id"))).
		Relationships(filament.NewRelationship[persistedDetails]("details")).
		Form(filament.NewSchema(
			forms.NewTextInput("name").Attribute("title").Disabled(false).SubmittedWhenDisabled(true),
			forms.NewTextInput("notes").Attribute("subtitle"),
			forms.NewTextInputFromAttribute(articleAttribute("owner")),
			details,
		))
	view, err := actions.Lookup(articles, "view")
	if err != nil {
		t.Fatal(err)
	}
	stale := &persistedArticle{ID: item.ID, Title: "Public"}
	view.Subject(filament.NewSubject[persistedArticle]().ResolveUsing(func(*filament.Context) (*persistedArticle, error) { return stale, nil }))
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	panel := filament.NewPanel("admin").Middleware(locale).Resources(articles).Pages(filament.NewPage("details").Content(filament.NewSchema(view)))
	var detailQueries int
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "persisted_details") {
			detailQueries++
		}
	}, panel).ActingAs(&projectUser{ID: 7})
	ctx := client.Context()
	if err := model.Create(ctx, &persistedArticle{ID: item.ID, Title: item.Name, Subtitle: &item.Notes, Owner: item.Cost}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(ctx, &persistedDetails{ArticleID: item.ID, Summary: "Reviewed"}); err != nil {
		t.Fatal(err)
	}
	const path = "/admin/details"
	open := call("view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.WithHeader("X-Locale", "ar").Get(path).AssertOK().AssertProp("page.schema.0.props.label", "عرض")
	client.WithHeader("X-Locale", "ar").PostJSON(path, open).AssertOK().AssertJSONPath("result.heading", "عرض Atlas").
		AssertJSONPath("result.schema.1.schema.0.props.label", "إغلاق")
	client.WithHeader("X-Locale", "en").Get(path).AssertOK().AssertProp("page.schema.0.props.label", example.Label).AssertProp("page.schema.0.props.color", "gray").
		AssertProp("page.schema.0.surfaces.modal.props.heading", example.Heading).AssertDontSee(item.Notes).AssertDontSee(item.Cost)
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{"name": item.Name, "notes": item.Notes, "details.summary": "Reviewed"}).
		AssertJSONPath("result.schema.0.schema.0.props.disabled", true).AssertJSONPath("result.schema.0.schema.1.props.disabled", true).
		AssertJSONPath("result.schema.0.schema.3.schema.0.props.label", item.Name+": Reviewed").
		AssertJSONPath("result.schema.0.schema.3.schema.0.props.disabled", true).AssertDontSee(item.Cost).
		AssertJSONCount("result.schema.1.schema", 1).AssertJSONPath("result.schema.1.schema.0.props.label", example.Close)
	for _, method := range []string{"applySurface", "surface"} {
		request := call("form", "submit", map[string]any{}, map[string]any{"name": "Forged", "details.summary": "Forged"})
		client.PostJSON(path, call("view", method, map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).AssertForbidden()
	}
	client.PostJSON(path, call("view", "action", nil, nil)).AssertNotFound()
	if _, err := definition.Run(ctx, articles, nil); err == nil {
		t.Fatal("ran a display-only action")
	}
	client.AssertDatabaseHas("persisted_articles", db.Values{"title": item.Name}).AssertDatabaseHas("persisted_details", db.Values{"summary": "Reviewed"})
	canReadDetails = false
	client.PostJSON(path, open).AssertNotFound().AssertDontSee("Reviewed")
	detailQueries = 0
	articles.WithoutRelationships()
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.schema.3.schema.0.props.label", "No details").AssertDontSee("Reviewed")
	articles.Relationships(filament.NewRelationship[persistedDetails]("details")).Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("title"), filament.NewAttribute("details.summary").Readable(false),
	})
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.schema.3.schema.0.props.label", "No details").AssertDontSee("Reviewed")
	articles.Attributes([]filament.ResourceAttribute{
		filament.NewAttribute("title"), filament.NewAttributeFromAttribute(articleAttribute("details.summary")),
	})
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.schema.3.schema.0.props.label", "No details").AssertDontSee("Reviewed")
	if detailQueries != 0 {
		t.Fatalf("got %d queries for disallowed details, want none", detailQueries)
	}
	articles.WithoutAttributes()
	canReadDetails = true
	if _, err := db.Table("persisted_articles").WhereEq("id", item.ID).Update(ctx, db.Values{"title": "Public"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state.owner", item.Cost)
	articles.AuthorizeRecordUsing(func(context.Context, *persistedArticle) error { return auth.Deny("Private") })
	client.PostJSON(path, open).AssertStatus(example.Denied)
	articles.AuthorizeRecordUsing(func(context.Context, *persistedArticle) error { return nil })
	stale.ID = 0
	client.PostJSON(path, open).AssertNotFound()
	stale.ID = item.ID
	articles.ModifyQueryUsing(func(_ context.Context, query *model.Builder[persistedArticle]) *model.Builder[persistedArticle] {
		return query.WhereEq("title", "Archived")
	})
	client.PostJSON(path, open).AssertNotFound()
}

func TestViewActionKeepsTheNativeSubjectForCallbacksAndRestrictsRelationshipOptions(t *testing.T) {
	options, author, _ := relationshipSelects(t)
	author.Label(func(ctx *filament.Context) (string, error) {
		post, err := ctx.Subject[choicePost]()
		if err != nil {
			return "", err
		}

		return post.Title + " author", nil
	})
	posts := filament.NewResource[choicePost]().Slug("posts").Actions(actions.NewViewAction()).
		Form(filament.NewSchema(schemas.NewSection("Details").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			post, err := ctx.Subject[choicePost]()
			if err != nil || post == nil || post.Title != "Draft" {
				t.Fatalf("got %+v, %v, want the saved post", post, err)
			}

			return filament.NewSchema(author), nil
		})))
	view, err := actions.Lookup(posts, "view")
	if err != nil {
		t.Fatal(err)
	}
	posts.Pages(map[string]*filament.Page{"details": filament.NewResourcePage("/{record}").HeaderActions(view)})
	client := newClient(t, filament.NewPanel("app").Resources(posts)).ActingAs(&projectUser{ID: 7})
	options.seed(t, client)
	for _, id := range []int64{1, 3} {
		if err := model.Create(client.Context(), &choicePost{ID: id, Title: "Draft", AuthorID: &id}); err != nil {
			t.Fatal(err)
		}
	}
	open := call("headerActions.view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON("/app/posts/1", open).AssertOK().AssertJSONPath("result.schema.0.props.state.author_id", "1").AssertSee("Draft author").AssertSee("Ada")
	client.PostJSON("/app/posts/3", open).AssertOK().AssertJSONPath("result.schema.0.props.state.author_id", nil).AssertDontSee("Eve")
	posts.Attributes([]filament.ResourceAttribute{filament.NewAttribute("title")})
	client.PostJSON("/app/posts/1", open).AssertOK().AssertJSONPath("result.schema.0.props.state.author_id", nil).AssertDontSee("Ada")
}

func TestViewActionShowsOnlyReadableRelatedRowsAndAuthorizedLinkedOptions(t *testing.T) {
	options, _, tags := relationshipSelects(t)
	policy := filament.NewModelPersistence[choicePost]().AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
		return auth.Allow(operation == filament.PersistenceOperationRead)
	}).ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choicePost]) *model.Builder[choicePost] {
		return query.WhereNe("title", "Filtered")
	})
	replies := forms.NewRepeater("replies").Relationship[choicePost, choicePost]("replies").RelationshipPersistence(policy).
		Schema(filament.NewSchema(
			forms.NewTextInput("name").Attribute("title").Label(func(ctx *filament.Context) (string, error) {
				record, err := ctx.Subject[choicePost]()
				if err != nil || record == nil {
					return "No reply", err
				}

				return "Reply: " + record.Title, nil
			}),
			forms.NewTextInput("author_id"),
		))
	posts := filament.NewResource[choicePost]().Slug("posts").Actions(actions.NewViewAction()).
		Relationships(filament.NewRelationship[choicePost]("replies"), filament.NewRelationship[choiceTag]("tags")).
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("replies.title"), filament.NewAttribute("replies.author_id").Readable(false), filament.NewAttribute("tags.id"),
		})
	view, err := actions.Lookup(posts, "view")
	if err != nil {
		t.Fatal(err)
	}
	view.Schema(filament.NewSchema(schemas.NewSection("Links").Schema(filament.NewSchema(replies, tags))))
	posts.Pages(map[string]*filament.Page{"details": filament.NewResourcePage("/{record}").HeaderActions(view)})
	client := newClient(t, filament.NewPanel("app").Resources(posts)).ActingAs(&projectUser{ID: 7})
	options.seed(t, client)
	for _, post := range []choicePost{
		{ID: 1, Title: "Draft"},
		{ID: 2, Title: "Other"},
		{ID: 47311, Title: "First", ParentID: new(int64(1)), AuthorID: new(int64(98321))},
		{ID: 47312, Title: "Second", ParentID: new(int64(1))},
		{ID: 47313, Title: "Filtered", ParentID: new(int64(1))},
		{ID: 47314, Title: "Unrelated", ParentID: new(int64(2))},
	} {
		if err := model.Create(client.Context(), &post); err != nil {
			t.Fatal(err)
		}
	}
	for _, key := range []int64{1, 2, 4, 5} {
		if err := db.Table("choice_links").Insert(client.Context(), db.Values{"post_id": 1, "tag_id": key}); err != nil {
			t.Fatal(err)
		}
	}
	const path = "/app/posts/1"
	open := call("headerActions.view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{
		"replies": []string{"0", "1"}, "replies.0.name": "First", "replies.1.name": "Second",
		"replies.0.author_id": "", "replies.1.author_id": "", "tags": []string{"1", "2"},
	}).AssertSee("Reply: Second").AssertSee("Amber").AssertSee("Blue").AssertDontSee("Denied").AssertDontSee("Expired").
		AssertDontSee("47311").AssertDontSee("47312").AssertDontSee("98321").AssertDontSee("Filtered").AssertDontSee("Unrelated")
	request := call("form", "submit", map[string]any{}, map[string]any{"replies": []string{"0"}, "replies.0._record": 47311, "replies.0.name": "Forged", "tags": []string{}})
	client.PostJSON(path, call("headerActions.view", "surface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).AssertForbidden()
	client.AssertDatabaseHas("choice_posts", db.Values{"id": 47311, "title": "First"}).AssertDatabaseCount("choice_links", 4)
	posts.Attributes([]filament.ResourceAttribute{filament.NewAttribute("replies.title").Readable(false), filament.NewAttribute("tags.id").AuthorizeView(func(*filament.Context) error { return auth.Allow(false) })})
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{"replies": []string{}, "tags": []string{}}).AssertDontSee("Amber")
	posts.WithoutAttributes().WithoutRelationships()
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{"replies": []string{}, "tags": []string{}})
	posts.Relationships(filament.NewRelationship[choicePost]("replies"))
	client.PostJSON("/app/posts/47311", open).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{"replies": []string{}, "tags": []string{}})
}

func TestViewActionResolvesFillExpressionsAgainstTheOpeningForm(t *testing.T) {
	projects := filament.NewResource[project]().Actions(actions.NewViewAction().FillForm(map[string]any{"name": filament.State("draft")})).
		Form(filament.NewSchema(forms.NewTextInput("name")))
	view, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	form := forms.NewForm("form").Subject(filament.NewSubject[project]().ResolveUsing(func(*filament.Context) (*project, error) {
		return &project{ID: 1}, nil
	})).Schema(filament.NewSchema(forms.NewTextInput("draft"), view))
	client := newClient(t, filament.NewPanel("app").Resources(projects).Pages(filament.NewPage("details").Content(filament.NewSchema(form)))).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Original"}); err != nil {
		t.Fatal(err)
	}
	for _, draft := range []string{"First", "Second"} {
		open := call("form.view", "prepareSurface", map[string]any{"surface": "modal"}, map[string]any{"draft": draft})
		client.PostJSON("/app/details", open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", draft)
	}
}

func TestViewActionRejectsAnOperationOnTheDefinitionOrPlacement(t *testing.T) {
	write := filament.NewWriteMethod(func(*filament.Context, struct{}) (bool, error) { return true, nil })
	for _, placement := range []bool{false, true} {
		definition := actions.NewViewAction()
		if !placement {
			definition.Action(write)
		}
		projects := filament.NewResource[project]().Actions(definition)
		view, err := actions.Lookup(projects, "view")
		if err != nil {
			t.Fatal(err)
		}
		if placement {
			view.Action(write)
		}
		panel := filament.NewPanel("app").Resources(projects).Pages(filament.NewPage("details").Content(filament.NewSchema(view)))
		if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "a view action only displays a record") {
			t.Fatalf("got %v, want an invalid view operation", err)
		}
	}
}

func TestViewActionPrefersEntriesAndOnlyMutatesReadableDataOnOpen(t *testing.T) {
	var mutations int
	view := actions.NewViewAction().MutateRecordDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		mutations++
		assertJSONEqual(t, data, map[string]any{"status": "draft"})
		record, err := ctx.Subject[project]()
		if err != nil || record.Name != "Atlas" {
			t.Fatalf("got %+v, %v, want the fresh project", record, err)
		}
		data["status"] = strings.ToUpper(data["status"].(string))
		data["budget"], data["name"], data["summary"] = "blocked", "blocked", "blocked"

		return data, nil
	})
	edit := actions.NewAction("edit").URL("/editor")
	projects := filament.NewResource[project]().Actions(view, edit).ModelLabel("initiative").RecordTitleAttribute("name").
		Attributes([]filament.ResourceAttribute{
			filament.NewAttribute("status"), filament.NewAttribute("organization_id"),
			filament.NewAttribute("name").AuthorizeView(func(*filament.Context) error { return auth.Allow(false) }),
			filament.NewAttributeGroup("financial").Attributes(filament.NewAttribute("budget")).Readable(false),
		}).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Infolist(filament.NewSchema(infolists.NewTextEntry("status"), infolists.NewTextEntry("name"), infolists.NewTextEntry("budget"), infolists.NewTextEntry("active"), infolists.NewTextEntry("summary")))
	button, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"history": filament.NewResourcePage("/{record}/history").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "draft", OrganizationID: 23456, Active: true, Budget: 99999}); err != nil {
		t.Fatal(err)
	}
	const path = "/app/projects/1/history"
	client.Get(path).AssertOK().AssertProp("page.headerActions.0.surfaces.modal.props.heading", "View Initiative").AssertDontSee("Atlas")
	if mutations != 0 {
		t.Fatal("mutated data before opening the modal")
	}
	open := call("headerActions.view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.type", "text-entry").AssertJSONPath("result.schema.0.props.state", "DRAFT").
		AssertDontSee("blocked").AssertDontSee("Atlas").AssertDontSee("99999").AssertDontSee("23456").AssertDontSee("/editor")
	if mutations != 1 {
		t.Fatalf("got %d mutations, want 1", mutations)
	}
	client.AssertDatabaseHas("projects", db.Values{"status": "draft"})
}

func TestViewActionRendersAnInfolistWithTheRecordAndNoForm(t *testing.T) {
	view := actions.NewViewAction().MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
		data["summary"] = "Project: " + data["name"].(string)
		data["organization_id"], data["team.name"] = "Restored", "Restored"

		return data, nil
	})
	projects := filament.NewResource[project]().Actions(view).Infolist(filament.NewSchema(
		infolists.NewTextEntry("summary").Label(func(ctx *filament.Context) (string, error) {
			record, err := ctx.Subject[project]()
			if err != nil {
				return "", err
			}

			return record.Name + " summary", nil
		}),
		infolists.NewTextEntry("organization_id"), infolists.NewTextEntry("team.name"),
		actions.NewAction("history").URL(func(ctx *filament.Context) (string, error) {
			record, err := ctx.Subject[project]()
			if err != nil {
				return "", err
			}

			return fmt.Sprintf("/history/%d", record.ID), nil
		}),
		actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
			record, err := ctx.Subject[project]()
			if err != nil {
				return "", err
			}

			return record.Name, nil
		})),
	))
	button, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	filled, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	filled.Key("filled").FillForm(map[string]any{"summary": "Replacement", "organization_id": "Restored"})
	projects.Pages(map[string]*filament.Page{"details": filament.NewResourcePage("/{record}").HeaderActions(button, filled)})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", OrganizationID: 23456}); err != nil {
		t.Fatal(err)
	}
	const path = "/app/projects/1"
	for action, summary := range map[string]string{"view": "Project: Atlas", "filled": "Replacement"} {
		open := call("headerActions."+action, "prepareSurface", map[string]any{"surface": "modal"}, nil)
		client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.type", "text-entry").
			AssertJSONPath("result.schema.0.props.state", summary).AssertJSONPath("result.schema.0.props.label", "Atlas summary").
			AssertJSONPath("result.schema.3.props.url", "/history/1").AssertJSONPath("result.schema.5.schema.0.props.label", "Close").
			AssertDontSee(`"type":"form"`).AssertDontSee(`"disabled":true`).AssertDontSee("Restored").AssertDontSee("23456")
	}
	request := call("inspect", "action", map[string]any{}, map[string]any{})
	client.PostJSON(path, call("headerActions.view", "readSurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)).
		AssertOK().AssertJSONPath("result.result", "Atlas")
}

func TestViewActionFooterLinksToTheAuthorizedEditPageFromATableRow(t *testing.T) {
	allowed := true
	projects := filament.NewResource[project]().Actions(actions.NewViewAction(), actions.NewEditAction().CancelParentActions(true)).
		Form(filament.NewSchema(forms.NewTextInput("name")))
	view, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	edit, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	projects.Table(tables.NewTable().Columns(tables.NewTextColumn("name")).RecordActions(view, edit)).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/"),
			"edit":  filament.NewEditRecord("/{record}/change").AuthorizeAccess(func(*filament.Context) error { return auth.Allow(allowed) }),
		})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 1})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	const index = "/app/projects"
	open := call("projects.recordActions-31.view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	open["table"] = map[string]any{"component": "projects", "key": "1"}
	root := client.Get(index).AssertOK().Request.Root()
	client.PostJSON(index, open).AssertOK().AssertJSONPath("result.schema.1.schema.0.props.url", root+index+"/1/change").
		AssertJSONMissingPath("result.schema.1.schema.0.props.cancelParentActions")
	allowed = false
	client.PostJSON(index, open).AssertOK().AssertJSONPath("result.schema.1.schema.0.hidden", true)
}

func TestViewActionOpensTheRegisteredEditorOnlyWithResourceAndActionAccess(t *testing.T) {
	edit := actions.NewEditAction().Label("Edit project").AuthorizeUsing(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}

		return auth.Allow(record.Active)
	})
	projects := filament.NewResource[project]().Actions(actions.NewViewAction(), edit).RecordTitleAttribute("name").
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Infolist(filament.NewSchema(infolists.NewTextEntry("name"))).
		AuthorizeEditUsing(func(ctx context.Context, record *project) error {
			return auth.Authorize(ctx, func(_ context.Context, user *projectUser) error {
				return auth.Allow(user.Editor && record.ID == 1)
			})
		})
	view, err := actions.Lookup(projects, "view")
	if err != nil {
		t.Fatal(err)
	}
	standalone, err := actions.Lookup(projects, "edit")
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{"details": filament.NewResourcePage("/{record}").HeaderActions(view.Key("details"), standalone)})
	client := newClient(t, filament.NewPanel("app").Resources(projects))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Active: true}); err != nil {
		t.Fatal(err)
	}
	const path = "/app/projects/1"
	open := call("headerActions.details", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	request := call("footer.edit", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	openEditor := call("headerActions.details", "readSurface", map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
	editor := &projectUser{ID: 7, Editor: true}
	client.ActingAs(editor).Get(path).AssertOK().AssertProp("page.headerActions.0.surfaces.modal.props.heading", "View Atlas").
		AssertPropMissing("page.headerActions.1.props.cancelParentActions")
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"name": "Revised"}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(editor).PostJSON(path, open).AssertOK().AssertJSONPath("result.heading", "View Revised").
		AssertJSONPath("result.schema.1.schema.0.props.label", "Edit project").AssertJSONPath("result.schema.1.schema.0.key", "footer.edit").
		AssertJSONPath("result.schema.1.schema.0.props.cancelParentActions", "details").AssertJSONMissingPath("result.schema.1.schema.0.props.cancelParentActionsOnClose")
	var baseline string
	client.ActingAs(editor).PostJSON(path, openEditor).AssertOK().AssertJSONPath("result.result.heading", "Edit Revised").
		AssertJSONPath("result.result.schema.0.props.state.name", "Revised").
		AssertJSONPathWhere("result.result.schema.0.props.editBaseline", func(value string) bool {
			baseline = value
			return value != ""
		})
	save := saveEditAction("footer.edit", baseline, map[string]any{"name": "Saved"})
	client.ActingAs(editor).PostJSON(path, call("headerActions.details", "surface", map[string]any{"surface": "modal", "key": "modal", "request": save}, nil)).
		AssertOK().AssertJSONPath("result.result.completion.close", true)
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Saved"})
	client.ActingAs(&projectUser{ID: 8}).PostJSON(path, open).AssertOK().AssertDontSee("Edit project")
	client.ActingAs(&projectUser{ID: 8}).PostJSON(path, openEditor).AssertNotFound()
	if _, err := db.Table("projects").WhereEq("id", 1).Update(client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(editor).PostJSON(path, open).AssertOK().AssertDontSee("Edit project")
	client.ActingAs(editor).PostJSON(path, openEditor).AssertNotFound()
}

func TestViewActionDetectsFieldsInNestedCallbacksAndReadsEntriesFromTheRelatedSubject(t *testing.T) {
	details := schemas.NewSection("Details").Relationship[persistedArticle, persistedDetails]("details").
		Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			record, err := ctx.Subject[persistedDetails]()
			if err != nil || record == nil {
				t.Fatalf("got %+v, %v, want the related details", record, err)
			}
			if record.Summary == "Draft" {
				return filament.NewSchema(forms.NewTextInput("title").Disabled(false)), nil
			}

			return filament.NewSchema(infolists.NewTextEntry("title"), infolists.NewTextEntry("summary")), nil
		})
	articles := filament.NewResource[persistedArticle]().Slug("articles").Actions(actions.NewViewAction()).
		Relationships(filament.NewRelationship[persistedDetails]("details")).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("title"), filament.NewAttribute("details.title"), filament.NewAttribute("details.summary").Readable(false)})
	view, err := actions.Lookup(articles, "view")
	if err != nil {
		t.Fatal(err)
	}
	view.Schema(filament.NewSchema(
		schemas.NewSection("Article").Schema(filament.NewSchema(details)),
		schemas.NewSection("Hidden").Hidden(true).Schema(func(*filament.Context) (*filament.Schema, error) {
			t.Fatal("resolved a hidden section while looking for fields")

			return nil, nil
		}),
	))
	articles.Pages(map[string]*filament.Page{"details": filament.NewResourcePage("/{record}").HeaderActions(view)})
	client := newClient(t, filament.NewPanel("app").Resources(articles)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &persistedArticle{ID: 1, Title: "Root title"}); err != nil {
		t.Fatal(err)
	}
	if err := model.Create(client.Context(), &persistedDetails{ArticleID: 1, Title: new("Related title"), Summary: "Draft"}); err != nil {
		t.Fatal(err)
	}
	const path = "/app/articles/1"
	open := call("headerActions.view", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.type", "form").
		AssertJSONPath("result.schema.0.props.state", map[string]any{"details.title": "Related title"}).
		AssertJSONPath("result.schema.0.schema.0.schema.0.schema.0.props.disabled", true).AssertDontSee("Root title")
	if _, err := db.Table("persisted_details").WhereEq("article_id", 1).Update(client.Context(), db.Values{"summary": "Hidden summary"}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.schema.0.schema.0.type", "text-entry").
		AssertJSONPath("result.schema.0.schema.0.schema.0.props.state", "Related title").
		AssertDontSee(`"type":"form"`).AssertDontSee("Root title").AssertDontSee("Hidden summary")
}

func TestViewActionResolvesSchemaOverridesAndRemovalsWithoutChangingOtherPlacements(t *testing.T) {
	definition := actions.NewViewAction().Key("details").Schema(filament.NewSchema(infolists.NewTextEntryFromAttribute(articleAttribute("owner")))).
		MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
			data["title"] = "Changed"

			return data, nil
		})
	articles := filament.NewResource[persistedArticle]().Slug("articles").Actions(definition).
		Infolist(filament.NewSchema(infolists.NewTextEntry("owner"))).WithoutInfolist().Form(filament.NewSchema(forms.NewTextInput("title")))
	lookup := func() *actions.Action {
		button, err := actions.Lookup(articles, "details")
		if err != nil {
			t.Fatal(err)
		}

		return button
	}
	dynamic := lookup().Key("dynamic").Schema(func(ctx *filament.Context) (*filament.Schema, error) {
		record, err := ctx.Subject[persistedArticle]()

		return filament.NewSchema(infolists.NewTextEntry("title").Label(record.Title)), err
	})
	reset := lookup().Key("reset").WithoutSchema().WithoutMutateRecordDataUsing()
	filled := lookup().Key("filled").WithoutSchema().FillForm(map[string]any{"title": "Replacement"})
	articles.Pages(map[string]*filament.Page{"history": filament.NewResourcePage("/{record}").HeaderActions(lookup(), dynamic, reset, filled)})
	client := newClient(t, filament.NewPanel("app").Resources(articles)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &persistedArticle{ID: 1, Title: "Original", Owner: "Private"}); err != nil {
		t.Fatal(err)
	}
	for _, test := range []struct{ action, path, value string }{
		{"dynamic", "props.state", "Changed"},
		{"reset", "props.state.title", "Original"},
		{"filled", "props.state.title", "Replacement"},
	} {
		request := call("headerActions."+test.action, "prepareSurface", map[string]any{"surface": "modal"}, nil)
		client.PostJSON("/app/articles/1", request).AssertOK().AssertJSONPath("result.schema.0."+test.path, test.value).AssertDontSee("Private")
	}
	open := call("headerActions.details", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	client.PostJSON("/app/articles/1", open).AssertOK().AssertDontSee("Private")
	client.PostJSON("/app/articles/2", open).AssertNotFound()
}

func TestViewActionUsesTheCurrentTenantsRouteAndNeverABrowserSuppliedKey(t *testing.T) {
	resource := func(slug string, scoped bool) *filament.Resource[tenantProject] {
		projects := filament.NewResource[tenantProject]().Slug(slug).ScopeToTenant(scoped).Infolist(filament.NewSchema(infolists.NewTextEntry("id"))).Actions(actions.NewViewAction())
		button, err := actions.Lookup(projects, "view")
		if err != nil {
			t.Fatal(err)
		}

		return projects.Pages(map[string]*filament.Page{"history": filament.NewResourcePage("/{record}").HeaderActions(button)})
	}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(resource("projects", true), resource("catalogue", false))
	client := newClient(t, panel)
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	open := call("headerActions.view", "prepareSurface", map[string]any{"surface": "modal", "mount": map[string]any{"record": 13}}, nil)
	north := member.Get("/app/north/projects/11").AssertOK().Prop[string]("page.methodsUrl")
	south := member.Get("/app/south/projects/12").AssertOK().Prop[string]("page.methodsUrl")
	shared := member.Get("/app/north/catalogue/12").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(north, open).AssertOK().AssertJSONPath("result.schema.0.props.state", 11)
	member.PostJSON(south, open).AssertOK().AssertJSONPath("result.schema.0.props.state", 12)
	member.PostJSON(shared, open).AssertOK().AssertJSONPath("result.schema.0.props.state", 12)
	if _, err := db.Table("tenant_projects").WhereEq("id", 11).Update(client.Context(), db.Values{"organization_id": 2}); err != nil {
		t.Fatal(err)
	}
	member.PostJSON(north, open).AssertNotFound()
	moved := member.Get("/app/south/projects/11").AssertOK().Prop[string]("page.methodsUrl")
	member.PostJSON(moved, open).AssertOK().AssertJSONPath("result.schema.0.props.state", 11)
}
