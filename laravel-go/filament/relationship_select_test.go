package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/webtest"
)

type choicePost struct {
	ID       int64
	Title    string
	AuthorID *int64
	Author   *choiceUser `model:"belongs_to"`
	ParentID *int64
	Parent   *choicePost  `model:"belongs_to"`
	Replies  []choicePost `model:"has_many,foreign_key=parent_id"`
	Tags     []choiceTag  `model:"belongs_to_many,table=choice_links,parent_column=post_id,related_column=tag_id"`
}

type choiceUser struct {
	ID          int64
	Name, Email string
	Allowed     bool
}

type choiceTag struct {
	ID              int64
	Name            string
	Allowed, Active bool
}

var associationMigration = db.Migration{Name: "2026_12_21_000000_create_choice_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "choice_posts", func(table *schema.Blueprint) {
		table.ID()
		table.String("title")
		table.Integer("author_id").Nullable()
		table.Integer("parent_id").Nullable()
	}); err != nil {
		return err
	}
	for _, name := range []string{"choice_users", "choice_tags"} {
		if err := schema.Create(ctx, name, func(table *schema.Blueprint) {
			id := table.ID()
			table.String("name")
			table.Boolean("allowed")
			if name == "choice_users" {
				// PostgreSQL doesn't advance the sequence for the fixture's explicit IDs 1–3.
				id.StartingValue(4)
				table.String("email")
			} else {
				table.Boolean("active")
			}
		}); err != nil {
			return err
		}
	}

	return schema.Create(ctx, "choice_links", func(table *schema.Blueprint) {
		table.Integer("post_id")
		table.Integer("tag_id")
		table.String("role").Nullable()
		table.Primary("post_id", "tag_id")
	})
}}

type choiceCases struct {
	Users, Tags         []db.Values
	Search              string
	Limit               int
	Preload             []string
	PreloadNextPage     []string
	Results             []forms.SelectOption
	PivotData           db.Values
	OptionForm          struct{ Create, Edit string }
	Create, Edit, Clear map[string]any
	ProtectedTags       []int64
	Invalid             []map[string]any
	Oversized           struct {
		Count, Remaining int
		State            any
		HelperText       string
		Forged           map[string]any
	}
}

func relationshipSelects(t *testing.T) (choiceCases, *forms.Select, *forms.Select) {
	t.Helper()
	data, err := os.ReadFile("../../conformance/relationship-select.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases choiceCases
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	author := forms.NewSelect("author_id").Relationship[choicePost, choiceUser]("Author", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceUser) error { return auth.Allow(record.Allowed) }).
		Searchable([]string{"name", "email"}).
		GetOptionLabelFromRecordUsing(func(_ *filament.Context, record *choiceUser) (string, error) {
			return fmt.Sprintf("%s (%s)", record.Name, record.Email), nil
		})
	tags := forms.NewSelect("tags").Multiple(true).Relationship[choicePost, choiceTag]("Tags", "name").
		RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceTag], _ *string) *model.Builder[choiceTag] {
			return query.WhereEq("active", true).OrderByDesc("name")
		}).AuthorizeOptionUsing(func(_ *filament.Context, record *choiceTag) error { return auth.Allow(record.Allowed) }).
		PivotData(cases.PivotData).Preload(true).OptionsLimit(cases.Limit)

	return cases, author, tags
}

func (c choiceCases) seed(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	if err := db.Table("choice_users").Insert(client.Context(), c.Users...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("choice_tags").Insert(client.Context(), c.Tags...); err != nil {
		t.Fatal(err)
	}
}

func choicePolicy() *filament.ModelPersistence[choicePost] {
	return filament.NewModelPersistence[choicePost]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
}

func choiceEdit(fields ...filament.Component) *forms.Form {
	return forms.NewForm("form").Subject(filament.NewSubject[choicePost]().ResolveUsing(func(ctx *filament.Context) (*choicePost, error) {
		record, err := model.Query[choicePost]().OrderBy("id").First(ctx)

		return &record, err
	})).Persistence(choicePolicy()).Schema(fields)
}

func optionRequest(field, value, name string) map[string]any {
	action, key, method := "createOption", "modal", "prepareSurface"
	if value != "" {
		action, key = "editOption", "editOption:"+value
	}
	arguments := map[string]any{"surface": "modal", "key": key}
	if name != "" {
		method = "applySurface"
		arguments["request"] = call("form", "submit", map[string]any{}, map[string]any{"name": name, "email": "forged"})
	}

	return call("form."+field+".@suffixActions."+action, method, arguments, map[string]any{field: value})
}

func TestRelationshipSelectCreatesFillsAndEditsOnlyEligibleOptionsWithoutSavingTheParent(t *testing.T) {
	cases, author, _ := relationshipSelects(t)
	author.ManageOptionForm([]filament.Component{forms.NewTextInput("name").Required(true)}).
		AuthorizeOptionUsing(func(_ *filament.Context, user *choiceUser) error {
			return auth.Allow(user.ID != 3 && user.Name != "Denied")
		}).
		DisableOptionWhen(func(_ *filament.Context, _, label string) (bool, error) {
			return strings.HasPrefix(label, "Disabled"), nil
		}).
		RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceUser], _ *string) *model.Builder[choiceUser] {
			return query.WhereNe("name", "Filtered")
		}).
		EditOptionAction(func(_ *filament.Context, action *filament.Action, value string) (*filament.Action, error) {
			return action.AuthorizeUsing(func(*filament.Context) error { return auth.Allow(value != "1") }), nil
		})
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema([]filament.Component{author}))
	cases.seed(t, client)
	created := createdOptionKey(t, client.PostJSON(methodsURL, optionRequest("author_id", "", cases.OptionForm.Create)), "author_id")
	client.PostJSON(methodsURL, optionRequest("author_id", created, "")).AssertOK().AssertJSONPath("result.schema.0.props.state.name", cases.OptionForm.Create)
	client.PostJSON(methodsURL, optionRequest("author_id", created, cases.OptionForm.Edit)).AssertOK()
	for _, key := range []string{"1", "3", "0" + created, "99"} {
		client.PostJSON(methodsURL, optionRequest("author_id", key, "")).AssertNotFound()
		client.PostJSON(methodsURL, optionRequest("author_id", key, "Changed")).AssertNotFound()
	}
	for _, name := range []string{"Denied", "Disabled", "Filtered"} {
		client.PostJSON(methodsURL, optionRequest("author_id", "", name)).AssertForbidden()
		client.PostJSON(methodsURL, optionRequest("author_id", created, name)).AssertForbidden()
	}
	client.AssertDatabaseHas("choice_users", db.Values{"id": created, "name": cases.OptionForm.Edit, "email": ""}).
		AssertDatabaseHas("choice_users", db.Values{"id": 1, "name": "Ada"}).
		AssertDatabaseCount("choice_users", 4).AssertDatabaseCount("choice_posts", 0)
}

func TestRelationshipSelectCustomLabelsAndHandlersCannotBypassEligibility(t *testing.T) {
	cases, author, _ := relationshipSelects(t)
	var updated string
	author.EditOptionForm([]filament.Component{forms.NewTextInput("name")}).
		GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
			return []forms.SelectOption{{Value: values[0], Label: "Custom"}}, nil
		}).
		RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceUser], _ *string) *model.Builder[choiceUser] {
			return query.WhereNe("id", 2)
		}).
		FillEditOptionActionFormUsing(func(_ *filament.Context, value string) (map[string]string, error) {
			return map[string]string{"name": "Custom " + value}, nil
		}).
		UpdateOptionUsing(func(_ *filament.Context, value string, data map[string]string) error {
			updated = value + ":" + data["name"]

			return nil
		})
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema([]filament.Component{author}))
	cases.seed(t, client)
	for _, key := range []string{"2", "3", "01", "99"} {
		client.PostJSON(methodsURL, optionRequest("author_id", key, "")).AssertNotFound()
		client.PostJSON(methodsURL, optionRequest("author_id", key, "Changed")).AssertNotFound()
	}
	client.PostJSON(methodsURL, optionRequest("author_id", "1", "")).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Custom 1")
	client.PostJSON(methodsURL, optionRequest("author_id", "1", "Changed")).AssertOK()
	if updated != "1:Changed" {
		t.Fatalf("got %q, want 1:Changed", updated)
	}
	client.AssertDatabaseHas("choice_users", db.Values{"id": 1, "name": "Ada"})
}

func TestRelationshipSelectRollsBackAutomaticSavesWithoutAnEnabledCustomLabel(t *testing.T) {
	_, author, _ := relationshipSelects(t)
	author.ManageOptionForm([]filament.Component{forms.NewTextInput("name")}).
		AuthorizeOptionUsing(func(*filament.Context, *choiceUser) error { return nil }).
		GetOptionLabelsUsing(func(ctx *filament.Context, values []string) ([]forms.SelectOption, error) {
			user, err := model.Find[choiceUser](ctx, values[0])
			if err != nil || user.Name == "Missing" {
				return nil, err
			}

			return []forms.SelectOption{{Value: values[0], Label: user.Name, Disabled: user.Name == "Disabled"}}, nil
		})
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema([]filament.Component{author}))
	created := createdOptionKey(t, client.PostJSON(methodsURL, optionRequest("author_id", "", "Ada")), "author_id")
	for _, name := range []string{"Missing", "Disabled"} {
		client.PostJSON(methodsURL, optionRequest("author_id", "", name)).AssertForbidden()
		client.PostJSON(methodsURL, optionRequest("author_id", created, name)).AssertForbidden()
	}
	client.AssertDatabaseCount("choice_users", 1).AssertDatabaseHas("choice_users", db.Values{"id": created, "name": "Ada"})
}

func TestRelationshipSelectScopesOptionCreationAndEditingToTheActiveTenant(t *testing.T) {
	type task struct {
		ID, ProjectID int64
		Project       *tenantProject `model:"belongs_to"`
	}
	field := forms.NewSelect("project_id").Relationship[task, tenantProject]("Project", "name").
		AuthorizeOptionUsing(func(*filament.Context, *tenantProject) error { return nil }).
		ManageOptionForm([]filament.Component{forms.NewTextInput("name")})
	page := filament.NewPage("tasks").Content([]filament.Component{forms.NewForm("form").Subject(filament.NewSubject[task]()).Schema([]filament.Component{field})})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[tenantProject]().Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	created := map[string]string{}
	for _, tenant := range []string{"1", "2"} {
		methods := client.Get("/app/" + tenant + "/tasks").AssertOK().Prop[string]("page.methodsUrl")
		created[tenant] = createdOptionKey(t, client.PostJSON(methods, optionRequest("project_id", "", "New")), "project_id")
		client.PostJSON(methods, optionRequest("project_id", created[tenant], "Updated")).AssertOK()
		client.AssertDatabaseHas("tenant_projects", db.Values{"id": created[tenant], "organization_id": tenant, "name": "Updated"})
	}
	methods := client.Get("/app/1/tasks").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, optionRequest("project_id", created["2"], "")).AssertNotFound()
	client.PostJSON(methods, optionRequest("project_id", created["2"], "Forged")).AssertNotFound()
	methods = client.Get("/shared/1/tasks").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, optionRequest("project_id", created["2"], "")).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Updated")
}

// createdOptionKey returns the key of the option a request created. PostgreSQL and MySQL don't reuse the keys of
// earlier tests' rolled-back rows, so it isn't predictable.
func createdOptionKey(t *testing.T, response *webtest.Response, name string) string {
	t.Helper()
	key, _ := response.AssertOK().JSON[struct {
		State map[string]any `json:"state"`
	}]().State[name].(string)
	if key == "" {
		t.Fatalf("the response has no created %s", name)
	}

	return key
}

func optionsPage(client *laraveltest.Client, url, component string, search any, page int) *webtest.Response {
	return client.PostJSON(url, map[string]any{"component": component, "method": "optionsPage", "arguments": map[string]any{"search": search, "page": page}}).AssertOK()
}

func optionValues(response *webtest.Response) []string {
	var values []string
	for _, option := range response.JSON[struct {
		Result forms.SelectOptionPage `json:"result"`
	}]().Result.Options {
		values = append(values, option.Value)
	}

	return values
}

func TestRelationshipSelectCreatesFillsReplacesAndClearsOnlyAuthorizedLinks(t *testing.T) {
	cases, author, tags := relationshipSelects(t)
	client := newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("create").Content([]filament.Component{forms.NewForm("form").Persistence(choicePolicy()).Schema([]filament.Component{author, tags})}),
		filament.NewPage("edit").Content([]filament.Component{choiceEdit(author, tags)}),
	))
	cases.seed(t, client)
	page := client.Get("/admin/create").AssertOK().AssertProp("page.schema.0.schema.0.props.options", []any{}).
		AssertProp("page.schema.0.schema.0.props.label", "Author").AssertProp("page.schema.0.schema.1.props.searchesPages", true).
		AssertProp("page.schema.0.schema.1.props.options", []any{})
	methods := page.Prop[string]("page.methodsUrl")
	optionsPage(client, methods, "form.author_id", nil, 1).AssertJSONPath("result", forms.SelectOptionPage{Options: []forms.SelectOption{}})
	assertJSONEqual(t, optionValues(optionsPage(client, methods, "form.tags", nil, 1).AssertJSONPath("result.hasMore", true)), cases.Preload)
	assertJSONEqual(t, optionValues(optionsPage(client, methods, "form.tags", nil, 2).AssertJSONPath("result.hasMore", false)), cases.PreloadNextPage)
	optionsPage(client, methods, "form.author_id", cases.Search, 1).AssertJSONPath("result.options", cases.Results)
	assertSubmitted(t, client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": cases.Create}))
	post, err := model.Query[choicePost]().First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("choice_posts", db.Values{"id": post.ID, "author_id": 1}).AssertDatabaseCount("choice_links", 2)
	for _, key := range cases.ProtectedTags {
		if err := db.Table("choice_links").Insert(client.Context(), db.Values{"post_id": post.ID, "tag_id": key, "role": "reader"}); err != nil {
			t.Fatal(err)
		}
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", cases.Create).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]string{"1": "Ada (ada@example.test)"}).
		AssertProp("page.schema.0.schema.1.props.optionLabels", map[string]string{"1": "Amber", "2": "Blue"})
	for _, invalid := range cases.Invalid {
		path := "author_id"
		if invalid[path] == "2" {
			path = "tags"
		}
		assertErrors(t, submitEdit(client, invalid), path)
		client.AssertDatabaseHas("choice_posts", db.Values{"author_id": 1}).AssertDatabaseCount("choice_links", 4)
	}
	assertSubmitted(t, submitEdit(client, cases.Edit))
	client.AssertDatabaseHas("choice_posts", db.Values{"author_id": 2}).AssertDatabaseCount("choice_links", 4).
		AssertDatabaseHas("choice_links", db.Values{"tag_id": 2, "role": "editor"}).AssertDatabaseHas("choice_links", db.Values{"tag_id": 3, "role": "editor"})
	assertSubmitted(t, submitEdit(client, cases.Clear))
	client.AssertDatabaseHas("choice_posts", db.Values{"author_id": nil}).AssertDatabaseCount("choice_links", 2).
		AssertDatabaseCount("choice_tags", len(cases.Tags)).AssertDatabaseCount("choice_users", len(cases.Users))
	for _, key := range cases.ProtectedTags {
		client.AssertDatabaseHas("choice_links", db.Values{"tag_id": key, "role": "reader"})
	}
}

func (c choiceCases) linkTags(t *testing.T, client *laraveltest.Client, count int) {
	t.Helper()
	c.seed(t, client)
	if err := db.Table("choice_posts").Insert(client.Context(), db.Values{"id": 1, "title": "Original"}); err != nil {
		t.Fatal(err)
	}
	var tags, links []db.Values
	for index := range count {
		id := len(c.Tags) + index + 1
		tags = append(tags, db.Values{"id": id, "name": fmt.Sprintf("Additional tag %d", id), "active": true, "allowed": true})
		links = append(links, db.Values{"post_id": 1, "tag_id": id, "role": "reader"})
	}
	if err := db.Table("choice_tags").Insert(client.Context(), tags...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("choice_links").Insert(client.Context(), links...); err != nil {
		t.Fatal(err)
	}
}

func TestRelationshipSelectWithholdsOversizedSelectionsEvenWhenSubmittedWhenDisabled(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	oversized := cases.Oversized
	locked := filament.State("title").Is("Locked")
	tags.Searchable(false).Required(true).Disabled(locked).SubmittedWhenDisabled(true).
		HelperText(filament.When(locked, "Locked", "Choose tags")).
		FillUsing(func(_ *filament.Context, value any) ([]string, error) {
			assertJSONEqual(t, value, []any{})

			return []string{"1"}, nil
		}).PivotData(func(*filament.Context) (db.Values, error) {
		t.Fatal("attempted to sync an oversized selection")

		return nil, nil
	})
	policy := choicePolicy().SaveUsing(func(ctx *filament.Context, data map[string]any) (*choicePost, error) {
		assertJSONEqual(t, data, map[string]any{"title": "Changed"})
		post, err := ctx.Subject[choicePost]()
		if err != nil {
			return nil, err
		}

		return post, model.Update(ctx, post, db.Values{"title": data["title"]})
	})
	client := newPage(t, choiceEdit(forms.NewTextInput("title"), tags).Persistence(policy))
	cases.linkTags(t, client, oversized.Count)
	const field = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", oversized.State).
		AssertProp(field+"props.disabled", true).AssertProp(field+"props.multiple", true).
		AssertProp(field+"props.helperText", oversized.HelperText).AssertProp(field+"props.optionLabels", map[string]any{}).
		AssertProp(field+"props.options", []any{}).AssertPropMissing(field + "expressions.disabled").AssertPropMissing(field + "expressions.helperText")
	optionsPage(client, methodsURL, "form.tags", nil, 1).AssertJSONPath("result.options", []forms.SelectOption{})
	assertSubmitted(t, submit(client, oversized.Forged).AssertJSONPath("submitted.state.tags", oversized.State))
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Changed"}).AssertDatabaseCount("choice_links", oversized.Count).
		AssertDatabaseMissing("choice_links", db.Values{"tag_id": 1}).AssertDatabaseMissing("choice_links", db.Values{"role": "editor"})
}

func TestRelationshipSelectStopsAfterTheFirst101AuthorizedLinksAcrossBatches(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	checks := 0
	tags.AuthorizeOptionUsing(func(_ *filament.Context, record *choiceTag) error {
		checks++

		return auth.Allow(record.ID >= 26)
	})
	client := newPage(t, choiceEdit(tags)).WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	cases.linkTags(t, client, 200)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", cases.Oversized.State).
		AssertProp("page.schema.0.schema.0.props.helperText", "لا يمكنك تعديل أكثر من 100 رابط هنا. ستبقى هذه الروابط كما هي عند حفظ التغييرات الأخرى.")
	if checks != 121 {
		t.Fatalf("got %d authorization checks, want 121", checks)
	}
}

func TestRelationshipSelectLimitsDistinctManageableLinksAndRejectsOversizedInput(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	tags.RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceTag], _ *string) *model.Builder[choiceTag] {
		return query.WhereEq("active", true).UnionAll(model.Query[choiceTag]().WhereEq("active", true)).OrderBy("id")
	})
	client := newPage(t, choiceEdit(forms.NewTextInput("title"), tags))
	cases.linkTags(t, client, cases.Oversized.Remaining)
	for _, id := range cases.ProtectedTags {
		if err := db.Table("choice_links").Insert(client.Context(), db.Values{"post_id": 1, "tag_id": id, "role": "reader"}); err != nil {
			t.Fatal(err)
		}
	}
	values := client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.disabled", false).Prop[[]string]("page.schema.0.props.state.tags")
	if len(values) != cases.Oversized.Remaining {
		t.Fatalf("got %d choices, want %d", len(values), cases.Oversized.Remaining)
	}
	assertErrors(t, submit(client, map[string]any{"title": "Changed", "tags": append(values, "1")}), "tags")
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Original"}).AssertDatabaseCount("choice_links", len(values)+len(cases.ProtectedTags))
	assertSubmitted(t, submit(client, map[string]any{"title": "Changed", "tags": []string{"6"}}))
	client.AssertDatabaseCount("choice_links", 1+len(cases.ProtectedTags)).AssertDatabaseHas("choice_links", db.Values{"tag_id": 6, "role": "editor"})
	for _, id := range cases.ProtectedTags {
		client.AssertDatabaseHas("choice_links", db.Values{"tag_id": id, "role": "reader"})
	}
}

func TestRelationshipSelectPreservesLinksForAStaleReadOnlyDraftButAllowsAnExplicitClear(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	client := newPage(t, choiceEdit(forms.NewTextInput("title"), tags))
	cases.linkTags(t, client, cases.Oversized.Count)
	draft := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", cases.Oversized.State).Prop[map[string]any]("page.schema.0.props.state")
	if _, err := db.Table("choice_links").WhereEq("tag_id", 6).Delete(client.Context()); err != nil {
		t.Fatal(err)
	}
	draft["title"] = "Changed"
	assertSubmitted(t, submit(client, draft).AssertJSONCount("submitted.state.tags", cases.Oversized.Remaining))
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Changed"}).AssertDatabaseCount("choice_links", cases.Oversized.Remaining).
		AssertDatabaseMissing("choice_links", db.Values{"role": "editor"})
	draft["tags"] = []string{}
	assertSubmitted(t, submit(client, draft))
	client.AssertDatabaseEmpty("choice_links")
}

func TestRelationshipSelectClearsStaleIDsWhenALiveUpdateFindsTooManyLinks(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	client := newPage(t, choiceEdit(forms.NewTextInput("title").Live(true).PartiallyRenderAfterStateUpdated(true), tags))
	cases.linkTags(t, client, cases.Oversized.Remaining-1)
	draft := client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.disabled", false).Prop[map[string]any]("page.schema.0.props.state")
	client.PostJSON(methodsURL, update("title", draft)).AssertOK().AssertJSONMissingPath("schema").AssertJSONCount("nodes", 1)
	if err := db.Table("choice_links").Insert(client.Context(),
		db.Values{"post_id": 1, "tag_id": 1, "role": "reader"},
		db.Values{"post_id": 1, "tag_id": 2, "role": "reader"},
	); err != nil {
		t.Fatal(err)
	}
	draft["title"] = "Changed"
	response := client.PostJSON(methodsURL, update("title", draft)).AssertOK().
		AssertJSONPath("state.tags", nil).AssertJSONPath("schema.1.props.disabled", true).AssertJSONMissingPath("nodes")
	draft = holding(draft, response.JSON[map[string]any]()["state"].(map[string]any))
	if _, err := db.Table("choice_links").WhereEq("tag_id", 2).Delete(client.Context()); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, update("title", draft)).AssertOK().AssertJSONPath("schema.1.props.disabled", false).
		AssertJSONCount("state.tags", cases.Oversized.Remaining).AssertJSONMissingPath("nodes")
	// Saving the read-only draft instead of refreshing it must preserve every link.
	assertSubmitted(t, submit(client, draft))
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Changed"}).AssertDatabaseCount("choice_links", cases.Oversized.Remaining).
		AssertDatabaseHas("choice_links", db.Values{"tag_id": 1, "role": "reader"}).AssertDatabaseMissing("choice_links", db.Values{"role": "editor"})
}

func TestRelationshipSelectRejectsNullForARequiredEmptySelection(t *testing.T) {
	_, _, tags := relationshipSelects(t)
	client := newPage(t, choiceEdit(forms.NewTextInput("title"), tags.Required(true)))
	if err := model.Create(client.Context(), &choicePost{Title: "Original"}); err != nil {
		t.Fatal(err)
	}
	assertErrors(t, submit(client, map[string]any{"title": "Changed", "tags": nil}), "tags")
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Original"})
}

func TestRelationshipSelectRechecksTheLinkLimitAfterSavingTheParent(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	policy := choicePolicy().SaveUsing(func(ctx *filament.Context, data map[string]any) (*choicePost, error) {
		post, err := ctx.Subject[choicePost]()
		if err != nil {
			return nil, err
		}
		if err := model.Update(ctx, post, db.Values{"title": data["title"]}); err != nil {
			return nil, err
		}

		return post, db.Table("choice_links").Insert(ctx, db.Values{"post_id": post.ID, "tag_id": 1, "role": "manager"})
	})
	client := newPage(t, choiceEdit(forms.NewTextInput("title"), tags).Persistence(policy))
	cases.linkTags(t, client, cases.Oversized.Remaining)
	assertSubmitted(t, submit(client, map[string]any{"title": "Changed", "tags": []string{"2", "6"}}).AssertJSONPath("submitted.state.tags", cases.Oversized.State))
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Changed"}).AssertDatabaseCount("choice_links", cases.Oversized.Count).
		AssertDatabaseHas("choice_links", db.Values{"tag_id": 1, "role": "manager"}).AssertDatabaseMissing("choice_links", db.Values{"role": "editor"})
}

func TestRelationshipSelectSearchesWithinTheSameOrderedWindowItSavesAndReloads(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	tags.RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceTag], _ *string) *model.Builder[choiceTag] {
		return query.OrderBy("name").Offset(1).Limit(1)
	})
	client := newPage(t, choiceEdit(tags))
	cases.seed(t, client)
	if err := model.Create(client.Context(), &choicePost{}); err != nil {
		t.Fatal(err)
	}
	optionsPage(client, methodsURL, "form.tags", nil, 1).AssertJSONPath("result.options", []forms.SelectOption{{Value: "2", Label: "Blue"}})
	optionsPage(client, methodsURL, "form.tags", "l", 1).AssertJSONPath("result.options", []forms.SelectOption{{Value: "2", Label: "Blue"}})
	assertErrors(t, submitEdit(client, map[string]any{"tags": []string{"3"}}), "tags")
	assertSubmitted(t, submitEdit(client, map[string]any{"tags": []string{"2"}}))
	client.AssertDatabaseHas("choice_links", db.Values{"tag_id": 2})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", []string{"2"}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]string{"2": "Blue"})
}

func TestRelationshipSelectBatchesLabelsWithoutExposingDeniedOrFilteredRecords(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	queries := 0
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "choice_tags") {
			queries++
		}
	}, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content([]filament.Component{
		forms.NewForm("form").Subject(filament.NewSubject[choicePost]()).Schema([]filament.Component{tags.Preload(false).Default([]string{"1", "2", "3", "4", "5"})}),
	})))
	cases.seed(t, client)
	queries = 0
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]string{"1": "Amber", "2": "Blue", "3": "Coral", "4": "4", "5": "5"})
	if queries != 1 {
		t.Fatalf("got %d queries, want one label lookup", queries)
	}
	queries = 0
	optionsPage(client, methodsURL, "form.tags", "missing", 1).AssertJSONPath("result.options", []forms.SelectOption{})
	if queries != 1 {
		t.Fatalf("got %d queries, want one search without scanning batches of nonmatching tags", queries)
	}
	optionsPage(client, methodsURL, "form.tags", "l", 1).AssertJSONPath("result.options", []forms.SelectOption{{Value: "3", Label: "Coral"}, {Value: "2", Label: "Blue"}})
}

func TestRelationshipSelectRechecksPermissionInTheTransactionAndRollsBackTheParent(t *testing.T) {
	cases, author, tags := relationshipSelects(t)
	revoked := false
	policy := choicePolicy().MutateDataBeforeCreateUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		revoked = true
		_, err := db.Table("choice_tags").WhereEq("id", 2).Update(ctx, db.Values{"allowed": false})

		return data, err
	})
	client := newPage(t, forms.NewForm("form").Persistence(policy).Schema([]filament.Component{author, tags}))
	cases.seed(t, client)
	assertErrors(t, submitEdit(client, cases.Create), "tags")
	if !revoked {
		t.Fatal("did not reach the transaction")
	}
	client.AssertDatabaseEmpty("choice_posts").AssertDatabaseEmpty("choice_links").AssertDatabaseHas("choice_tags", db.Values{"id": 2, "allowed": true})
}

func TestRelationshipSelectKeepsLinksOnTheOwningRepeaterItem(t *testing.T) {
	cases, author, tags := relationshipSelects(t)
	revoke := true
	tags.SubmitUsing(func(_ *filament.Context, value any) (any, error) {
		if revoke {
			return []string{"4"}, nil
		}

		return value, nil
	})
	client := newPage(t, choiceEdit(forms.NewRepeater("replies").Relationship[choicePost, choicePost]("Replies").Schema([]filament.Component{author, tags})))
	cases.seed(t, client)
	if err := db.Table("choice_posts").Insert(client.Context(), db.Values{"id": 1, "title": "Original", "author_id": 1, "parent_id": nil}, db.Values{"id": 2, "title": "Reply", "author_id": 2, "parent_id": 1}); err != nil {
		t.Fatal(err)
	}
	state := client.Get(editPage).AssertOK().Prop[map[string]any]("page.schema.0.props.state")
	item := "replies." + state["replies"].([]any)[0].(string) + "."
	assertJSONEqual(t, state[item+"author_id"], "2")
	state[item+"author_id"] = "1"
	state[item+"tags"] = []string{"1", "2"}
	assertErrors(t, submitEdit(client, state), item+"tags")
	revoke = false
	assertSubmitted(t, submitEdit(client, state))
	client.AssertDatabaseHas("choice_posts", db.Values{"id": 2, "author_id": 1}).AssertDatabaseCount("choice_links", 2).AssertDatabaseMissing("choice_links", db.Values{"post_id": 1})
}

func TestRelationshipSelectDetectsConcurrentChangesToPivotLinks(t *testing.T) {
	cases, _, tags := relationshipSelects(t)
	client := newPage(t, choiceEdit(tags).ProtectAgainstConflicts(true))
	cases.seed(t, client)
	post := choicePost{}
	if err := model.Create(client.Context(), &post); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachTo(client.Context(), &post, "tags", 1); err != nil {
		t.Fatal(err)
	}
	baseline := client.Get(editPage).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	if err := model.AttachTo(client.Context(), &post, "tags", 2); err != nil {
		t.Fatal(err)
	}
	response := client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "editBaseline": baseline, "state": map[string]any{"tags": []string{"3"}}}).AssertOK().JSON[methodConflict]()
	if len(response.Conflict.Fields) != 1 || response.Conflict.Fields[0]["path"] != "tags" {
		t.Fatalf("got %+v, want a conflict on tags", response)
	}
	client.AssertDatabaseCount("choice_links", 2).AssertDatabaseMissing("choice_links", db.Values{"tag_id": 3})
}

type writerInput struct {
	*forms.TextInput
	source *forms.Select
}

var _ filament.Field = (*writerInput)(nil)

func (w *writerInput) Association() *filament.Association { return w.source.Association() }

func (w *writerInput) Props(ctx *filament.Context, field filament.ResolvedField) (any, error) {
	return w.source.Props(ctx, field)
}

func (w *writerInput) Methods() map[string]filament.Method { return w.source.Methods() }

func TestRelationshipSelectCanSupplyAnAssociationToACustomField(t *testing.T) {
	cases, author, _ := relationshipSelects(t)
	client := newPage(t, choiceEdit(&writerInput{forms.NewTextInput("writer"), author.Preload(true)}))
	cases.seed(t, client)
	if err := model.Create(client.Context(), &choicePost{AuthorID: new(int64(1))}); err != nil {
		t.Fatal(err)
	}
	page := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.writer", "1").
		AssertProp("page.schema.0.schema.0.props.optionLabels.1", "Ada (ada@example.test)")
	optionsPage(client, page.Prop[string]("page.methodsUrl"), "form.writer", nil, 1).AssertJSONCount("result.options", 2)
	optionsPage(client, page.Prop[string]("page.methodsUrl"), "form.writer", cases.Search, 1).AssertJSONPath("result.options", cases.Results)
	assertErrors(t, submitEdit(client, map[string]any{"writer": "3"}), "writer")
	assertSubmitted(t, submitEdit(client, map[string]any{"writer": "2"}))
	client.AssertDatabaseHas("choice_posts", db.Values{"author_id": 2})
}

func TestRelationshipSelectDefersToAServerAssignedForeignKey(t *testing.T) {
	cases, author, _ := relationshipSelects(t)
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy().Value("author_id", 1)).Schema([]filament.Component{author}))
	cases.seed(t, client)
	assertSubmitted(t, submitEdit(client, map[string]any{"author_id": "2"}))
	client.AssertDatabaseHas("choice_posts", db.Values{"author_id": 1})
}

func TestRelationshipSelectRefreshesTheSearchModeAndOptionsTogether(t *testing.T) {
	cases, author, _ := relationshipSelects(t)
	author.RelationshipWithoutTitle[choicePost, choiceUser]("Author").Searchable(filament.State("remote").IsTrue())
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[choicePost]()).Schema([]filament.Component{forms.NewCheckbox("remote").Live(true), author}))
	cases.seed(t, client)
	client.Get(editPage).AssertOK().AssertPropMissing("page.schema.0.schema.1.expressions.searchable").AssertProp("page.schema.0.schema.1.props.searchable", false).
		AssertProp("page.schema.0.schema.1.props.searchesPages", true)
	optionsPage(client, methodsURL, "form.author_id", nil, 1).AssertJSONPath("result.options.0.label", "Ada (ada@example.test)")
	client.PostJSON(methodsURL, map[string]any{"component": "form.author_id", "method": "optionsPage", "arguments": map[string]any{"search": "navy", "page": 1}}).AssertStatus(422)
	for _, enabled := range []bool{true, false} {
		client.PostJSON(methodsURL, update("remote", map[string]any{"remote": enabled, "author_id": nil})).AssertOK().
			AssertJSONMissingPath("schema.1.expressions.searchable").AssertJSONPath("schema.1.props.searchable", enabled)
	}
}

func TestRelationshipSelectIsMultipleForABelongsToManyRelationshipUntilMultipleIsSet(t *testing.T) {
	tags := func() *forms.Select {
		return forms.NewSelect("tags").Relationship[choicePost, choiceTag]("Tags", "name").
			AuthorizeOptionUsing(func(_ *filament.Context, record *choiceTag) error { return auth.Allow(record.Allowed) })
	}
	for _, mismatch := range []*forms.Select{
		tags().Multiple(false),
		forms.NewSelect("author_id").Multiple(true).Relationship[choicePost, choiceUser]("Author", "name").
			AuthorizeOptionUsing(func(*filament.Context, *choiceUser) error { return nil }),
	} {
		if err := mismatch.Validate(); err == nil || !strings.Contains(err.Error(), "Multiple must match") {
			t.Errorf("got %v, want a Multiple mismatch", err)
		}
	}
	cases, _, _ := relationshipSelects(t)
	client := newPage(t, choiceEdit(tags()))
	cases.seed(t, client)
	if err := model.Create(client.Context(), &choicePost{Title: "Post"}); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.multiple", true).
		AssertProp("page.schema.0.schema.0.props.searchable", true)
	assertErrors(t, submitEdit(client, map[string]any{"tags": []string{"1", "4"}}), "tags")
	assertSubmitted(t, submitEdit(client, map[string]any{"tags": []string{"1", "2"}}))
	client.AssertDatabaseCount("choice_links", 2)
}

func TestRelationshipSelectPreservesAnInaccessibleAuthorAndExcludedLinks(t *testing.T) {
	cases, author, tags := relationshipSelects(t)
	client := newPage(t, choiceEdit(forms.NewTextInput("title"), author, tags.Submitted(false)))
	cases.seed(t, client)
	post := choicePost{Title: "Original", AuthorID: new(int64(3))}
	if err := model.Create(client.Context(), &post); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachTo(client.Context(), &post, "tags", 1); err != nil {
		t.Fatal(err)
	}
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.author_id", nil)
	assertSubmitted(t, submitEdit(client, map[string]any{"title": "Changed", "author_id": nil, "tags": []string{"2"}}))
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Changed", "author_id": 3}).AssertDatabaseCount("choice_links", 1).AssertDatabaseHas("choice_links", db.Values{"tag_id": 1})
}

func TestRelationshipSelectExcludesTheCurrentRecordAndDisabledOptions(t *testing.T) {
	field := forms.NewSelect("parent_id").Relationship[choicePost, choicePost]("Parent", "title").RelationshipIgnoreRecord(true).
		AuthorizeOptionUsing(func(*filament.Context, *choicePost) error { return nil }).
		DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "3", nil })
	client := newPage(t, choiceEdit(field))
	if err := db.Table("choice_posts").Insert(client.Context(), db.Values{"id": 1, "title": "Child"}, db.Values{"id": 2, "title": "Parent"}, db.Values{"id": 3, "title": "Unavailable"}); err != nil {
		t.Fatal(err)
	}
	optionsPage(client, methodsURL, "form.parent_id", nil, 1).AssertJSONCount("result.options", 2).AssertJSONPath("result.options.0.value", "2")
	for _, invalid := range []string{"1", "3", "02", "not-an-id"} {
		assertErrors(t, submitEdit(client, map[string]any{"parent_id": invalid}), "parent_id")
	}
	assertSubmitted(t, submitEdit(client, map[string]any{"parent_id": "2"}))
	client.AssertDatabaseHas("choice_posts", db.Values{"id": 1, "parent_id": 2})
}

func TestRelationshipSelectSettingsRequireARelationshipWithoutRunningCallbacks(t *testing.T) {
	condition := func(*filament.Context) (bool, error) { panic("unexpected evaluation") }
	label := func(*filament.Context, *choiceUser) (string, error) { panic("unexpected evaluation") }
	for setting, field := range map[string]*forms.Select{
		"Searchable":               forms.NewSelect("author").Searchable([]string{"email"}),
		"RelationshipIgnoreRecord": forms.NewSelect("author").RelationshipIgnoreRecord(true),
		"RelationshipModifyQueryUsing": forms.NewSelect("author").RelationshipModifyQueryUsing(func(*filament.Context, *model.Builder[choiceUser], *string) *model.Builder[choiceUser] {
			panic("unexpected evaluation")
		}),
		"AuthorizeOptionUsing":          forms.NewSelect("author").AuthorizeOptionUsing(func(*filament.Context, *choiceUser) error { panic("unexpected evaluation") }),
		"GetOptionLabelFromRecordUsing": forms.NewSelect("author").GetOptionLabelFromRecordUsing(label),
		"Preload":                       forms.NewSelect("author").Preload(condition),
		"ForceSearchCaseInsensitive":    forms.NewSelect("author").ForceSearchCaseInsensitive(condition),
		"PivotData":                     forms.NewSelect("author").PivotData(func(*filament.Context) (db.Values, error) { panic("unexpected evaluation") }),
	} {
		if err := field.Validate(); err == nil || !strings.Contains(err.Error(), setting) {
			t.Errorf("got %v, want a missing relationship for %s", err, setting)
		}
	}
	custom := forms.NewSelect("author").Searchable([]string{"email"}).Searchable(true).
		Preload(condition).Preload(false).ForceSearchCaseInsensitive(condition).ForceSearchCaseInsensitive(false).
		RelationshipIgnoreRecord(true).RelationshipIgnoreRecord(false).GetOptionLabelFromRecordUsing(label).WithoutGetOptionLabelFromRecordUsing().
		Options(func(*filament.Context, *string) ([]forms.SelectOption, error) { panic("unexpected evaluation") }).
		GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { panic("unexpected evaluation") })
	if err := custom.Validate(); err != nil {
		t.Fatal(err)
	}
}

func TestRelationshipSelectRequiresAuthorizationAndCanRestoreTheDefaultQueryAndLabel(t *testing.T) {
	field := forms.NewSelect("author_id").Relationship[choicePost, choiceUser]("Author", "name")
	if err := field.Validate(); err == nil || !strings.Contains(err.Error(), "AuthorizeOptionUsing") {
		t.Fatalf("got %v, want missing authorization", err)
	}
	cases, author, _ := relationshipSelects(t)
	author.RelationshipWithoutTitle[choicePost, choiceUser]("Author").WithoutGetOptionLabelFromRecordUsing()
	if err := author.Validate(); err == nil || !strings.Contains(err.Error(), "GetOptionLabelFromRecordUsing") {
		t.Fatalf("got %v, want missing record label", err)
	}
	author.Label("Writer").RelationshipModifyQueryUsing(func(_ *filament.Context, _ *model.Builder[choiceUser], _ *string) *model.Builder[choiceUser] {
		t.Fatal("replaced modifier ran")

		return nil
	}).Relationship[choicePost, choiceUser]("Author", func(*filament.Context) (string, error) {
		return "email", nil
	}).ForceSearchCaseInsensitive(false).ForceSearchCaseInsensitive(true)
	var searched string
	author.RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceUser], search *string) *model.Builder[choiceUser] {
		if search != nil {
			searched = *search
		}

		return query
	})
	client := newPage(t, forms.NewForm("form").Subject(filament.NewSubject[choicePost]()).Schema([]filament.Component{author}))
	cases.seed(t, client)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.label", "Writer")
	optionsPage(client, methodsURL, "form.author_id", "NAVY", 1).AssertJSONPath("result.options", []forms.SelectOption{{Value: "2", Label: "navy@example.test"}})
	if searched != "NAVY" {
		t.Fatalf("got search %q, want NAVY", searched)
	}
}

func TestRelationshipSelectScopesTheModifierOptionsAndSubmittedRecordsToTheTenant(t *testing.T) {
	var count int
	field := forms.NewSelect("organization_id").Relationship[tenantProject, organization]("Organization", "slug").
		AuthorizeOptionUsing(func(*filament.Context, *organization) error { return nil }).
		RelationshipModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[organization], _ *string) *model.Builder[organization] {
			var err error
			count, err = query.Count(ctx)
			if err != nil {
				t.Fatal(err)
			}

			return query.WhereEq("id", 1).OrWhereEq("id", 2).Union(model.Query[organization]())
		})
	page := filament.NewPage("projects").Content([]filament.Component{forms.NewForm("form").Persistence(filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{field})})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[organization]().Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	for _, test := range []struct{ path, want, other string }{{"/app/1/projects", "1", "2"}, {"/app/2/projects", "2", "1"}} {
		methods := client.Get(test.path).AssertOK().Prop[string]("page.methodsUrl")
		optionsPage(client, methods, "form.organization_id", nil, 1).AssertJSONCount("result.options", 1).AssertJSONPath("result.options.0.value", test.want)
		if count != 1 {
			t.Fatalf("modifier saw %d records, want 1", count)
		}
		assertErrors(t, client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": map[string]any{"organization_id": test.other}}), "organization_id")
		assertSubmitted(t, client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": map[string]any{"organization_id": test.want}}))
		client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": test.want})
	}
	optionsPage(client, client.Get("/shared/1/projects").AssertOK().Prop[string]("page.methodsUrl"), "form.organization_id", nil, 1).AssertJSONCount("result.options", len(cases.Organizations))
}

func TestRelationshipSelectCannotRemoveTheOwningTenantOnCreateOrEdit(t *testing.T) {
	var hooks int
	after := func(*filament.Context, map[string]any, *tenantProject) error {
		hooks++

		return nil
	}
	policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		AfterCreate(after).AfterUpdate(after)
	fields := []filament.Component{forms.NewTextInput("name"), forms.NewSelect("organizations").Multiple(true).
		Relationship[tenantProject, organization]("Organizations", "slug").AuthorizeOptionUsing(func(*filament.Context, *organization) error { return nil })}
	edit := filament.NewSubject[tenantProject]().ResolveUsing(func(ctx *filament.Context) (*tenantProject, error) {
		project, err := model.Query[tenantProject]().First(ctx)

		return &project, err
	})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		TenantOwnershipRelationship("organizations").ScopeModelToTenant[tenantProject]().Pages(
		filament.NewPage("create").Content([]filament.Component{forms.NewForm("form").Persistence(policy).Schema(fields)}),
		filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Subject(edit).Persistence(policy).Schema(fields)}),
	)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	create := client.Get("/app/1/create").AssertOK().Prop[string]("page.methodsUrl")
	remove := map[string]any{"component": "form", "method": "submit", "state": map[string]any{"name": "Moved", "organizations": []string{"2"}}}
	client.PostJSON(create, remove).AssertNotFound()
	client.AssertDatabaseCount("tenant_projects", 0).AssertDatabaseCount("organization_tenant_project", 0)
	assertSubmitted(t, client.PostJSON(create, map[string]any{"component": "form", "method": "submit", "state": map[string]any{"name": "Pier", "organizations": []string{"1"}}}))
	methods := client.Get("/app/1/edit").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, remove).AssertNotFound()
	client.AssertDatabaseHas("tenant_projects", db.Values{"name": "Pier"}).AssertDatabaseCount("organization_tenant_project", 1).
		AssertDatabaseHas("organization_tenant_project", db.Values{"organization_id": 1})
	if hooks != 1 {
		t.Fatalf("got %d after hooks, want only the successful create", hooks)
	}
}
