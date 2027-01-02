package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/pagination"
	"go.laravel.com/schema"
	"go.laravel.com/web"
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
	Picker struct {
		Initial, Choose   []string
		Page              int
		Search            string
		ColumnSearches    map[string]string
		Review, Confirmed []map[string]string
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

func TestModalTableSelectKeepsChoicesAcrossPagesSearchesAndFiltersAndRechecksLinksOnSave(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	picker := cases.Picker
	tags := forms.NewModalTableSelect("tags").Relationship[choicePost, choiceTag]("Tags", "name").
		RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[choiceTag], _ *string) *model.Builder[choiceTag] {
			return query.WhereEq("active", true)
		}).AuthorizeOptionUsing(func(_ *filament.Context, record *choiceTag) error { return auth.Allow(record.Allowed) }).
		TableArguments(func(*filament.Context) (map[string]any, error) { return map[string]any{"limit": cases.Limit}, nil }).
		TableConfiguration(func(ctx *filament.Context) (*filament.Table, error) {
			return tables.NewTable().Columns(tables.NewTextColumn("name").Searchable(true).SearchableIsIndividual(true).Sortable(true)).
				Filters([]filament.ListFilter{filters.NewFilter("blue").Query[choiceTag](func(_ context.Context, query *model.Builder[choiceTag]) *model.Builder[choiceTag] {
					return query.WhereEq("name", "Blue")
				})}).DefaultSort("name").Paginated(ctx.TableArguments()["limit"].(int)), nil
		}).SelectAction(func(action *filament.Action) *filament.Action {
		return action.Label("Choose tags").Modal(func(modal *schemas.Modal) { modal.Heading("Tags available").SlideOver(false) })
	}).MaxItems(2).Badge(false).WithoutBadge().BadgeColor(filament.ColorSuccess).PivotData(cases.PivotData)
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema(filament.NewSchema(tags))).ActingAs(&projectUser{ID: 1})
	cases.seed(t, client)
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.type", "modalTableSelect").
		AssertPropMissing("page.schema.0.schema.0.props.selectAction.trigger").
		AssertProp("page.schema.0.schema.0.props.selectAction.label", "Choose tags").AssertProp("page.schema.0.schema.0.props.modal.heading", "Tags available").
		AssertProp("page.schema.0.schema.0.props.modal.slideOver", false).AssertProp("page.schema.0.schema.0.props.badge", true).
		AssertProp("page.schema.0.schema.0.props.badgeColor", "success")
	read := func(arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("form.tags", "getRecords", arguments, map[string]any{"tags": picker.Initial}))
	}
	initial := read(map[string]any{"initialize": true}).AssertOK().AssertJSONPath("result.records.0.selected", true).
		AssertJSONPath("result.maxSelectableRecords", 2).AssertJSONPath("result.total", 3).JSON[selectionResponse]().Result.RecordSelection.Token
	read(map[string]any{"search": "Denied"}).AssertOK().AssertJSONCount("result.records", 0).AssertJSONPath("result.total", 0)
	read(map[string]any{"sort": "name", "direction": "desc"}).AssertOK().AssertJSONPath("result.total", 3).
		AssertJSONCount("result.records", 2).AssertJSONPath("result.records.0.key", "3").AssertJSONPath("result.records.1.key", "2")
	token := read(map[string]any{"selection": initial, "page": picker.Page, "select": picker.Choose}).AssertOK().
		AssertJSONCount("result.records", 1).AssertJSONPath("result.selectedOptions", picker.Review).JSON[selectionResponse]().Result.RecordSelection.Token
	filtered := read(map[string]any{"selection": token, "search": picker.Search, "columnSearches": picker.ColumnSearches}).AssertOK().
		AssertJSONPath("result.records.0.key", "2").AssertJSONPath("result.selectedOptions", picker.Review).JSON[selectionResponse]().Result.RecordSelection.Token
	read(map[string]any{"selection": filtered, "select": []string{"2"}}).AssertUnprocessable()
	remaining := read(map[string]any{"selection": filtered, "filters": map[string]any{"blue": true}, "deselect": picker.Initial}).AssertOK().
		AssertJSONCount("result.records", 1).AssertJSONPath("result.records.0.key", "2").JSON[selectionResponse]().Result.RecordSelection.Token
	confirm := map[string]any{"selection": remaining, "confirm": true}
	read(confirm).AssertOK().AssertJSONPath("result.selectedOptions", picker.Confirmed).AssertJSONMissingPath("result.records")
	read(map[string]any{"page": picker.Page, "select": []string{"4"}}).AssertUnprocessable()
	read(map[string]any{"select": picker.Choose}).AssertUnprocessable()
	client.AssertDatabaseCount("choice_links", 0)
	assertSubmitted(t, submit(client, map[string]any{"tags": picker.Choose}))
	if _, err := db.Table("choice_tags").WhereEq("id", 3).Update(client.Context(), db.Values{"allowed": false}); err != nil {
		t.Fatal(err)
	}
	read(confirm).AssertUnprocessable()
	assertErrors(t, submit(client, map[string]any{"tags": []string{"2", "3"}}), "tags")
	client.AssertDatabaseCount("choice_links", 1).AssertDatabaseHas("choice_links", db.Values{"tag_id": 3, "role": "editor"})
}

func TestModalTableSelectReusesResourceTablesReadOnlyAndReplacesOneChoice(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	users := filament.NewResource[choiceUser]().Table(tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true), tables.NewCheckboxColumn("allowed")).
		RecordURL("/edit").RecordActions(filament.NewAction("edit")).ToolbarActions(filament.NewAction("export")).Reorderable("id"))
	author := forms.NewModalTableSelect("author_id").Relationship[choicePost, choiceUser]("Author", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceUser) error { return auth.Allow(record.Allowed) }).
		GetOptionLabelFromRecordUsing(func(_ *filament.Context, record *choiceUser) (string, error) { return record.Email, nil }).
		TableConfiguration(users.GetTable())
	page := filament.NewPage("edit").Content(filament.NewSchema(forms.NewForm("form").Persistence(choicePolicy()).Schema(filament.NewSchema(author))))
	client := newClient(t, filament.NewPanel("admin").Resources(users).Pages(page)).ActingAs(&projectUser{ID: 1})
	cases.seed(t, client)
	read := func(arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("form.author_id", "getRecords", arguments, map[string]any{"author_id": "1"}))
	}
	initial := read(map[string]any{"initialize": true, "sort": "name", "direction": "desc"}).AssertOK().
		AssertJSONCount("result.records", 2).AssertJSONPath("result.records.0.key", "2").AssertJSONPath("result.records.1.selected", true).
		AssertJSONPath("result.records.0.cells.1.props.disabled", true).AssertJSONMissingPath("result.records.0.recordActions").
		AssertJSONMissingPath("result.layoutSlots").AssertJSONMissingPath("result.reorderRecordsTriggerAction").
		AssertJSONPath("result.hasRecordUrl", false).JSON[selectionResponse]().Result.RecordSelection.Token
	token := read(map[string]any{"selection": initial, "select": []string{"2"}}).AssertOK().
		AssertJSONPath("result.selectedOptions", []map[string]string{{"value": "2", "label": "navy@example.test"}}).JSON[selectionResponse]().Result.RecordSelection.Token
	read(map[string]any{"select": []string{"1", "2"}}).AssertUnprocessable()
	read(map[string]any{"selectAll": true}).AssertUnprocessable()
	read(map[string]any{"select": []string{"3"}}).AssertUnprocessable()
	client.PostJSON(methodsURL, call("form.author_id", "openRecord", map[string]any{"key": "1"}, nil)).AssertNotFound()
	assertSubmitted(t, submit(client, map[string]any{"author_id": "2"}))
	assertErrors(t, submit(client, map[string]any{"author_id": "3"}), "author_id")
	client.AssertDatabaseCount("choice_posts", 1).AssertDatabaseHas("choice_posts", db.Values{"author_id": 2})
	client = client.ActingAs(&projectUser{ID: 2})
	read(map[string]any{"selection": token, "confirm": true}).AssertUnprocessable()
}

func TestModalTableSelectUsesOrdinaryOptionsAndRestrictsDraftsToTheirOwnEnabledField(t *testing.T) {
	definition := tables.NewTable().Columns(tables.NewTextColumn("name")).Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) {
		return []filament.Record{{Key: "a"}, {Key: "b"}, {Key: "c"}}, nil
	})
	field := func(name string) *forms.ModalTableSelect {
		return forms.NewModalTableSelect(name).TableConfiguration(definition).Options([][2]string{{"a", "Amber"}, {"b", "Blue"}}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "b", nil })
	}
	form := forms.NewForm("form").Schema(filament.NewSchema(field("first"),
		field("second").SelectAction(func(action *filament.Action) *filament.Action { return action.Button() }), field("disabled").Disabled(true),
		field("blocked").SelectAction(func(action *filament.Action) *filament.Action { return action.Disabled(true) })))
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), "ar")))
	})
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Pages(filament.NewPage("edit").Content(filament.NewSchema(form)))).ActingAs(&projectUser{ID: 1})
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.selectAction.label", "تحديد").
		AssertPropMissing("page.schema.0.schema.0.props.selectAction.trigger").AssertProp("page.schema.0.schema.1.props.selectAction.trigger", "button").
		AssertProp("page.schema.0.schema.0.props.modal.submitActionLabel", "تحديد").AssertPropMissing("page.schema.0.schema.2.props.selectAction")
	token := client.PostJSON(methodsURL, call("form.first", "getRecords", map[string]any{"select": []string{"a"}}, nil)).AssertOK().
		AssertJSONCount("result.records", 1).AssertJSONPath("result.total", 1).AssertJSONPath("result.selectedOptions.0.label", "Amber").JSON[selectionResponse]().Result.RecordSelection.Token
	client.PostJSON(methodsURL, call("form.second", "getRecords", map[string]any{"selection": token, "confirm": true}, nil)).AssertUnprocessable()
	for _, name := range []string{"disabled", "blocked"} {
		client.PostJSON(methodsURL, call("form."+name, "getRecords", map[string]any{}, nil)).AssertForbidden()
	}
}

func TestModalTableSelectPagesOnlyEligibleModelsAndCustomRecords(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	author := forms.NewModalTableSelect("author_id").Relationship[choicePost, choiceUser]("Author", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceUser) error { return auth.Allow(record.Allowed) }).
		TableConfiguration(tables.NewTable().Columns(tables.NewTextColumn("name")).Paginated(1).PaginationMode(filament.PaginationModeCursor))
	colors := []filament.Record{{Key: "a"}, {Key: "b"}, {Key: "c"}}
	var blocked string
	color := forms.NewModalTableSelect("color").Options([][2]string{{"b", "Blue"}, {"c", "Coral"}}).
		TableConfiguration(tables.NewTable().Columns(tables.NewTextColumn("name").Searchable(true)).Paginated(2).
			CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) { return record.Key != blocked, nil }).
			Records(func(_ *filament.Context, options filament.ListOptions) (*pagination.Paginator[filament.Record], error) {
				start := (options.Page - 1) * options.PerPage
				page := pagination.Page{Number: options.Page, Size: options.PerPage}
				if options.Search != nil {
					return pagination.New(colors[1:2], 1, page), nil
				}

				return pagination.New(colors[start:min(start+options.PerPage, len(colors))], len(colors), page), nil
			}))
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema(filament.NewSchema(author, color))).ActingAs(&projectUser{ID: 1})
	cases.seed(t, client)
	read := func(field string, arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("form."+field, "getRecords", arguments, nil)).AssertOK()
	}
	next := read("author_id", map[string]any{}).AssertJSONPath("result.records.0.key", "1").JSON[selectionResponse]().Result.NextCursor
	previous := read("author_id", map[string]any{"cursor": next}).AssertJSONPath("result.records.0.key", "2").AssertJSONPath("result.nextCursor", nil).
		JSON[selectionResponse]().Result.PreviousCursor
	read("author_id", map[string]any{"cursor": previous}).AssertJSONPath("result.records.0.key", "1")
	read("color", map[string]any{}).AssertJSONPath("result.total", 2).AssertJSONCount("result.records", 2).
		AssertJSONPath("result.records.0.key", "b").AssertJSONPath("result.records.1.key", "c")
	initial := call("form.color", "getRecords", map[string]any{"initialize": true, "search": "Blue"}, map[string]any{"color": "c"})
	token := client.PostJSON(methodsURL, initial).AssertOK().AssertJSONCount("result.records", 1).
		AssertJSONPath("result.selectedOptions.0.label", "Coral").JSON[selectionResponse]().Result.RecordSelection.Token
	confirm := call("form.color", "getRecords", map[string]any{"selection": token, "confirm": true, "search": "Blue"}, nil)
	client.PostJSON(methodsURL, confirm).AssertOK().AssertJSONPath("result.selectedOptions.0.value", "c")
	blocked = "c"
	client.PostJSON(methodsURL, confirm).AssertUnprocessable()
	client.PostJSON(methodsURL, initial).AssertUnprocessable()
	blocked, colors = "", colors[:2]
	client.PostJSON(methodsURL, confirm).AssertUnprocessable()
	client.PostJSON(methodsURL, initial).AssertUnprocessable()
}

func TestModalTableSelectRechecksFixedListRestrictionsWithoutTheSearch(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	excluded := int64(2)
	list := filament.NewRecordList().Where("active", true).ModifyQueryUsing(func(_ context.Context, query *model.Builder[choiceTag]) *model.Builder[choiceTag] {
		return query.WhereNe("id", excluded)
	})
	tags := forms.NewModalTableSelect("tags").Relationship[choicePost, choiceTag]("Tags", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceTag) error { return auth.Allow(record.Allowed) }).
		TableConfiguration(tables.NewTable().List(list).Columns(tables.NewTextColumn("name").Searchable(true)))
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema(filament.NewSchema(tags))).ActingAs(&projectUser{ID: 1})
	cases.seed(t, client)
	initial := call("form.tags", "getRecords", map[string]any{"initialize": true, "search": "Coral"}, map[string]any{"tags": []string{"1"}})
	token := client.PostJSON(methodsURL, initial).AssertOK().AssertJSONCount("result.records", 1).
		AssertJSONPath("result.selectedOptions.0.label", "Amber").JSON[selectionResponse]().Result.RecordSelection.Token
	confirm := call("form.tags", "getRecords", map[string]any{"selection": token, "confirm": true, "search": "Coral"}, nil)
	client.PostJSON(methodsURL, confirm).AssertOK().AssertJSONPath("result.selectedOptions.0.value", "1")
	excluded = 1
	client.PostJSON(methodsURL, confirm).AssertUnprocessable()
	client.PostJSON(methodsURL, initial).AssertUnprocessable()
	excluded = 2
	if _, err := db.Table("choice_tags").WhereEq("id", 1).Update(client.Context(), db.Values{"active": false}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methodsURL, confirm).AssertUnprocessable()
	client.PostJSON(methodsURL, initial).AssertUnprocessable()
}

func TestModalTableSelectRechecksStandaloneQueryAndSelectabilityOnConfirmation(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	excluded, blocked := int64(3), int64(2)
	table := tables.NewTable().Columns(tables.NewTextColumn("name")).
		Query[choiceUser](func(ctx *filament.Context) (*model.Builder[choiceUser], error) {
		query, err := ctx.NewQuery[choiceUser]()
		if err != nil {
			return nil, err
		}

		return query.WhereNe("id", excluded), nil
	}).CheckIfRecordIsSelectableUsing(func(_ *filament.Context, record filament.Record) (bool, error) {
		return record.Key != blocked, nil
	})
	author := forms.NewModalTableSelect("author_id").Relationship[choicePost, choiceUser]("Author", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceUser) error { return auth.Allow(record.Allowed) }).TableConfiguration(table)
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema(filament.NewSchema(author))).ActingAs(&projectUser{ID: 1})
	cases.seed(t, client)
	read := func(arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, call("form.author_id", "getRecords", arguments, nil))
	}
	read(map[string]any{"select": []string{"2"}}).AssertUnprocessable()
	token := read(map[string]any{"select": []string{"1"}}).AssertOK().AssertJSONCount("result.records", 1).JSON[selectionResponse]().Result.RecordSelection.Token
	confirm := map[string]any{"selection": token, "confirm": true}
	read(confirm).AssertOK()
	blocked = 1
	read(confirm).AssertUnprocessable()
	blocked, excluded = 2, 1
	read(confirm).AssertUnprocessable()
}

func TestModalTableSelectFollowsMultipleAndLimitsOnlyChoicesThatNeedLookups(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	values := make([]string, 101)
	options := make([]forms.SelectOption, len(values))
	for index := range values {
		values[index] = fmt.Sprint(index + 1)
		options[index] = forms.NewSelectOption(values[index], "Tag "+values[index])
	}
	definition := tables.NewTable().Columns(tables.NewTextColumn("name"))
	local := forms.NewModalTableSelect("local").Multiple(filament.State("mode").Is("many")).Options(options).Default(values).
		TableConfiguration(definition.Records(func(*filament.Context, filament.ListOptions) ([]filament.Record, error) { return nil, nil }))
	tags := forms.NewModalTableSelect("tags").Relationship[choicePost, choiceTag]("Tags", "name").
		AuthorizeOptionUsing(func(_ *filament.Context, record *choiceTag) error { return auth.Allow(record.Allowed) }).
		Options(options).MaxItems(150).TableConfiguration(tables.NewTable().Columns(tables.NewTextColumn("name")))
	client := newPage(t, forms.NewForm("form").Persistence(choicePolicy()).Schema(filament.NewSchema(
		forms.NewTextInput("mode").Default("many"), local, tags,
	))).ActingAs(&projectUser{ID: 1})
	cases.seed(t, client)
	const root = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().AssertProp(root+"expressions.multiple.eq.0.state", "mode").
		AssertProp(root+"expressions.badge.eq.0.state", "mode").AssertProp(root+"props.optionLabels.101", "Tag 101")
	client.PostJSON(methodsURL, call("form.tags", "getRecords", map[string]any{}, nil)).AssertOK().AssertJSONPath("result.maxSelectableRecords", 100)
	client.PostJSON(methodsURL, call("form.tags", "getRecords", map[string]any{"initialize": true}, map[string]any{"tags": values})).AssertUnprocessable()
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
		WithoutAuthorizeOptionUsing().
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
		forms.NewSelect("author_id").Multiple(true).Relationship[choicePost, choiceUser]("Author", "name"),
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

func TestRelationshipSelectOffersAndSavesEveryRelatedRecordWithoutAuthorizeOptionUsing(t *testing.T) {
	cases, _, _ := relationshipSelects(t)
	client := newPage(t, choiceEdit(forms.NewSelect("author_id").Relationship[choicePost, choiceUser]("Author", "name")))
	cases.seed(t, client)
	if err := model.Create(client.Context(), &choicePost{Title: "Post"}); err != nil {
		t.Fatal(err)
	}
	optionsPage(client, methodsURL, "form.author_id", nil, 1).
		AssertJSONPath("result.options", []forms.SelectOption{{Value: "1", Label: "Ada"}, {Value: "3", Label: "Eve"}, {Value: "2", Label: "Grace"}})
	assertErrors(t, submitEdit(client, map[string]any{"author_id": "4"}), "author_id")
	assertSubmitted(t, submitEdit(client, map[string]any{"author_id": "3"}))
	client.AssertDatabaseHas("choice_posts", db.Values{"title": "Post", "author_id": 3})
}

func TestRelationshipSelectCanRestoreTheDefaultQueryAndLabel(t *testing.T) {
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
	wantCount, calls := 1, 0
	modify := func(ctx *filament.Context, query *model.Builder[organization], _ *string) *model.Builder[organization] {
		calls++
		count, err := query.Count(ctx)
		if err != nil {
			t.Fatal(err)
		}
		if count != wantCount {
			t.Fatalf("modifier saw %d records, want %d", count, wantCount)
		}

		return query.WhereEq("id", 1).OrWhereEq("id", 2).Union(model.Query[organization]())
	}
	field := forms.NewSelect("organization_id").Relationship[tenantProject, organization]("Organization", "slug").
		RelationshipModifyQueryUsing(modify)
	picker := forms.NewModalTableSelect("organization_id").Relationship[tenantProject, organization]("Organization", "slug").
		RelationshipModifyQueryUsing(modify).TableConfiguration(tables.NewTable().Columns(tables.NewTextColumn("slug")))
	policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
	page := filament.NewPage("projects").Content([]filament.Component{
		forms.NewForm("form").Persistence(policy).Schema(filament.NewSchema(field)),
		forms.NewForm("picker").Persistence(policy).Schema(filament.NewSchema(picker)),
	})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[organization]().Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	read := func(methods string, arguments map[string]any) *webtest.Response {
		calls = 0
		response := client.PostJSON(methods, call("picker.organization_id", "getRecords", arguments, nil))
		if calls == 0 {
			t.Fatal("picker skipped the relationship modifier")
		}

		return response
	}
	for _, test := range []struct{ path, want, other string }{{"/app/1/projects", "1", "2"}, {"/app/2/projects", "2", "1"}} {
		methods := client.Get(test.path).AssertOK().Prop[string]("page.methodsUrl")
		calls = 0
		optionsPage(client, methods, "form.organization_id", nil, 1).AssertJSONCount("result.options", 1).AssertJSONPath("result.options.0.value", test.want)
		if calls == 0 {
			t.Fatal("select skipped the relationship modifier")
		}
		token := read(methods, map[string]any{"select": []string{test.want}}).AssertOK().AssertJSONCount("result.records", 1).
			AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", test.want).JSON[selectionResponse]().Result.RecordSelection.Token
		read(methods, map[string]any{"selection": token, "confirm": true}).AssertOK().AssertJSONPath("result.selectedOptions.0.value", test.want)
		read(methods, map[string]any{"select": []string{test.other}}).AssertUnprocessable()
		for _, component := range []string{"form", "picker"} {
			assertErrors(t, client.PostJSON(methods, map[string]any{"component": component, "method": "submit", "state": map[string]any{"organization_id": test.other}}), "organization_id")
			assertSubmitted(t, client.PostJSON(methods, map[string]any{"component": component, "method": "submit", "state": map[string]any{"organization_id": test.want}}))
		}
		client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": test.want})
	}
	client.AssertDatabaseCount("tenant_projects", 4)
	wantCount = len(cases.Organizations)
	methods := client.Get("/shared/1/projects").AssertOK().Prop[string]("page.methodsUrl")
	optionsPage(client, methods, "form.organization_id", nil, 1).AssertJSONCount("result.options", wantCount)
	read(methods, map[string]any{}).AssertOK().AssertJSONCount("result.records", wantCount).AssertJSONPath("result.total", wantCount)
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
		Relationship[tenantProject, organization]("Organizations", "slug")}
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
