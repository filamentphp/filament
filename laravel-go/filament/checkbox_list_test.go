package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/webtest"
)

type checkboxMember struct {
	ID     int64
	Name   string
	TeamID *int64
	Team   *checkboxRole  `model:"belongs_to"`
	Roles  []checkboxRole `model:"belongs_to_many,table=checkbox_member_roles,parent_column=member_id,related_column=role_id"`
}

type checkboxRole struct {
	ID              int64
	Name            string
	Description     *string
	Allowed, Active bool
}

var checkboxListMigration = db.Migration{Name: "2026_12_31_000000_create_checkbox_list_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "checkbox_members", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.Integer("team_id").Nullable()
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "checkbox_roles", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.String("description").Nullable()
		table.Boolean("allowed")
		table.Boolean("active")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "checkbox_member_roles", func(table *schema.Blueprint) {
		table.Integer("member_id")
		table.Integer("role_id")
		table.String("source").Nullable()
		table.Primary("member_id", "role_id")
	})
}}

type checkboxListCases struct {
	Roles               []db.Values
	Options             []forms.SelectOption
	PivotData           db.Values
	Create, Edit, Clear map[string]any
	ProtectedRoles      []int64
	Invalid             []map[string]any
	Oversized           struct {
		Count                        int
		State                        any
		HelperText, ArabicHelperText string
		Forged                       map[string]any
	}
}

func relationshipCheckboxList(t *testing.T) (checkboxListCases, *forms.CheckboxList) {
	t.Helper()
	data, err := os.ReadFile("../../conformance/relationship-checkbox-list.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases checkboxListCases
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	roles := forms.NewCheckboxList("roles").Relationship[checkboxMember, checkboxRole]("Roles", "name").
		RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[checkboxRole]) *model.Builder[checkboxRole] {
			return query.WhereEq("active", true)
		}).
		AuthorizeOptionUsing(func(_ *filament.Context, record *checkboxRole) error { return auth.Allow(record.Allowed) }).
		GetOptionDescriptionFromRecordUsing(func(_ *filament.Context, record *checkboxRole) (string, error) {
			if record.Description == nil {
				return "", nil
			}

			return *record.Description, nil
		}).
		PivotData(cases.PivotData)

	return cases, roles
}

func checkboxMemberPolicy() *filament.ModelPersistence[checkboxMember] {
	return filament.NewModelPersistence[checkboxMember]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
}

// checkboxMemberPages returns a client whose /admin/create page creates a
// member and whose /admin/edit page edits the first one, each with fields.
func checkboxMemberPages(t *testing.T, policy *filament.ModelPersistence[checkboxMember], fields ...filament.Component) *laraveltest.Client {
	t.Helper()
	edit := filament.NewSubject[checkboxMember]().ResolveUsing(func(ctx *filament.Context) (*checkboxMember, error) {
		member, err := model.Query[checkboxMember]().OrderBy("id").First(ctx)

		return &member, err
	})

	return newClient(t, filament.NewPanel("admin").Pages(
		filament.NewPage("create").Content([]filament.Component{forms.NewForm("form").Subject(filament.NewSubject[checkboxMember]()).Persistence(policy).Schema(fields)}),
		filament.NewPage("edit").Content([]filament.Component{forms.NewForm("form").Subject(edit).Persistence(policy).Schema(fields)}),
	))
}

func (c checkboxListCases) seed(t *testing.T, client *laraveltest.Client, links map[int64]string) {
	t.Helper()
	if err := db.Table("checkbox_roles").Insert(client.Context(), c.Roles...); err != nil {
		t.Fatal(err)
	}
	if links == nil {
		return
	}
	if err := db.Table("checkbox_members").Insert(client.Context(), db.Values{"id": 1, "name": "Original"}); err != nil {
		t.Fatal(err)
	}
	linkRoles(t, client, links)
}

func linkRoles(t *testing.T, client *laraveltest.Client, links map[int64]string) {
	t.Helper()
	for role, source := range links {
		if err := db.Table("checkbox_member_roles").Insert(client.Context(), db.Values{"member_id": 1, "role_id": role, "source": source}); err != nil {
			t.Fatal(err)
		}
	}
}

// addRoles adds count active roles after the fixture's.
func addRoles(t *testing.T, client *laraveltest.Client, start, count int, allowed bool) {
	t.Helper()
	roles := make([]db.Values, count)
	for index := range roles {
		id := start + index
		roles[index] = db.Values{"id": id, "name": fmt.Sprintf("Role %d", id), "allowed": allowed, "active": true}
	}
	if err := db.Table("checkbox_roles").Insert(client.Context(), roles...); err != nil {
		t.Fatal(err)
	}
}

func memberLinks(t *testing.T, client *laraveltest.Client) map[int64]string {
	t.Helper()
	member, err := model.Query[checkboxMember]().OrderBy("id").First(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	rows, err := db.Table("checkbox_member_roles").WhereEq("member_id", member.ID).Get[struct {
		RoleID int64
		Source *string
	}](client.Context())
	if err != nil {
		t.Fatal(err)
	}
	links := map[int64]string{}
	for _, row := range rows {
		links[row.RoleID] = ""
		if row.Source != nil {
			links[row.RoleID] = *row.Source
		}
	}

	return links
}

func assertLinks(t *testing.T, client *laraveltest.Client, want map[int64]string) {
	t.Helper()
	if diff := gocmp.Diff(want, memberLinks(t, client)); diff != "" {
		t.Fatalf("links (-want +got):\n%s", diff)
	}
}

func submitEditMember(client *laraveltest.Client, state map[string]any) *webtest.Response {
	return client.PostJSON(editPage, map[string]any{"component": "form", "method": "submit", "state": state})
}

func submitNewMember(client *laraveltest.Client, state map[string]any) *webtest.Response {
	return client.PostJSON("/admin/create", map[string]any{"component": "form", "method": "submit", "state": state})
}

type technology string

const (
	technologyTailwind technology = "tailwind"
	technologyLaravel  technology = "laravel"
)

func (t technology) Label() string {
	return map[technology]string{technologyTailwind: "Tailwind CSS", technologyLaravel: "Laravel"}[t]
}

func (t technology) Description() string {
	if t == technologyTailwind {
		return "Utility-first CSS"
	}

	return ""
}

type taskAttribute string

func (a taskAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Label("Task labels").Options([][2]string{{"bug", "Bug"}, {"feature", "Feature"}})
}

func TestCheckboxListSendsOptionsLayoutSearchAndBulkTogglesAndSubmitsTypedValues(t *testing.T) {
	var submitted map[string]any
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"technologies": []any{"laravel", "laravel", "tailwind"}, "stack": []any{technologyLaravel}, "priorities": 2}, nil
	}).Schema([]filament.Component{
		forms.NewCheckboxList("technologies").
			Options([]forms.SelectOption{
				forms.NewSelectOption("tailwind", "Tailwind CSS"),
				forms.NewSelectOption("alpine", "Alpine.js"),
				forms.NewSelectOption("laravel", filament.HTMLString("<strong>Laravel</strong>")),
			}).
			Descriptions(map[string]filament.HTMLString{"alpine": "<em>Composes</em> behavior"}).
			Columns(filament.Columns{"md": 2}).Columns(3).
			GridDirection(filament.GridDirectionRow).
			Searchable(true).
			SearchPrompt("Search technologies").
			NoSearchResultsMessage("No technologies found.").
			BulkToggleable(true).
			MinItems(1).
			MaxItems(2),
		forms.NewCheckboxList("stack").Options(forms.SelectOptions(technologyTailwind, technologyLaravel)),
		forms.NewCheckboxList("priorities").Options([]forms.SelectOption{forms.NewSelectOption(1, "Low"), forms.NewSelectOption(2, "High")}),
		forms.NewCheckboxList("flags").Options([][2]string{{"a", "A"}}).Default([]string{"a"}),
	}).SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
		submitted = ctx.State.All()

		return nil
	}))

	const field = "page.schema.0.schema."
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.props.state", map[string]any{"technologies": []string{"laravel", "tailwind"}, "stack": []string{"laravel"}, "priorities": []string{"2"}, "flags": []string{"a"}}).
		AssertProp(field+"0.type", "checkbox-list").
		AssertProp(field+"0.props.options", []map[string]any{
			{"value": "tailwind", "label": "Tailwind CSS"},
			{"value": "alpine", "label": "Alpine.js"},
			{"value": "laravel", "label": map[string]string{"html": "<strong>Laravel</strong>", "plain": "Laravel"}},
		}).
		AssertProp(field+"0.props.descriptions", map[string]any{"alpine": map[string]string{"html": "<em>Composes</em> behavior", "plain": "Composes behavior"}}).
		AssertProp(field+"0.props.columns", map[string]int{"md": 2, "lg": 3}).
		AssertProp(field+"0.props.gridDirection", "row").
		AssertProp(field+"0.props.searchable", true).
		AssertProp(field+"0.props.searchPrompt", "Search technologies").
		AssertProp(field+"0.props.noSearchResultsMessage", "No technologies found.").
		AssertProp(field+"0.props.bulkToggleable", true).
		AssertProp(field+"0.props.minItems", 1).
		AssertProp(field+"0.props.maxItems", 2).
		AssertProp(field+"1.props.options", []map[string]any{
			{"value": "tailwind", "label": "Tailwind CSS", "description": "Utility-first CSS"},
			{"value": "laravel", "label": "Laravel"},
		}).
		AssertPropMissing(field + "3.props.columns")

	assertSubmitted(t, submit(client, map[string]any{"technologies": []string{"alpine"}, "stack": []string{"tailwind", "laravel"}, "priorities": []string{"2", "1"}, "flags": []string{}}))
	want := map[string]any{"technologies": []any{"alpine"}, "stack": []any{technologyTailwind, technologyLaravel}, "priorities": []any{2, 1}, "flags": []any{}}
	if diff := gocmp.Diff(want, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestCheckboxListResolvesDefaultMessagesAndButtonLabelsInTheRequestLocale(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewCheckboxList("technologies").Options([][2]string{{"a", "A"}}).Searchable(true).SearchPrompt(" ").BulkToggleable(true).
			SelectAllAction(func(action *filament.Action) *filament.Action { return action }).
			DeselectAllAction(func(action *filament.Action) *filament.Action { return action }),
	})).WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })

	const field = "page.schema.0.schema.0."
	client.Get(editPage).AssertOK().
		AssertProp(field+"props.searchPrompt", "ابدأ الكتابة للبحث").
		AssertProp(field+"props.noSearchResultsMessage", "لا توجد خيارات مطابقة لبحثك.").
		AssertProp(field+"schema.0.schema.0.props.label", "تحديد الكل").
		AssertProp(field+"schema.1.schema.0.props.label", "إلغاء تحديد الكل")
}

func TestCheckboxListValidatesEachValueAgainstTheEnabledOptionsAndTheItemLimits(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewCheckboxList("technologies").
			Options([][2]string{{"tailwind", "Tailwind CSS"}, {"alpine", "Alpine.js"}, {"laravel", "Laravel"}, {"livewire", "Livewire"}}).
			DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "livewire", nil }).
			MergeDisableOptionWhen(func(_ *filament.Context, _, label string) (bool, error) { return label == "Laravel", nil }).
			MaxItems(2),
		forms.NewCheckboxList("required").Options([][2]string{{"a", "A"}}).Required(true),
	}))

	for _, value := range []any{[]string{"livewire"}, []string{"laravel"}, []string{"unknown"}, []string{"tailwind", "tailwind"}, "tailwind", map[string]any{"tailwind": "tailwind"}, []any{1}} {
		errors := assertErrors(t, submit(client, map[string]any{"technologies": value, "required": []string{"a"}}), "technologies")
		if errors["technologies"] != "The selected technologies is invalid." {
			t.Errorf("got %v for %v, want the invalid message", errors["technologies"], value)
		}
	}
	errors := assertErrors(t, submit(client, map[string]any{"technologies": []string{"tailwind", "alpine", "laravel"}, "required": []string{}}), "technologies", "required")
	if diff := gocmp.Diff(map[string]any{"technologies": "The selected technologies is invalid.", "required": "The required field is required."}, errors); diff != "" {
		t.Errorf("errors (-want +got):\n%s", diff)
	}
	assertSubmitted(t, submit(client, map[string]any{"technologies": []string{"tailwind", "alpine"}, "required": []string{"a"}}))
}

func TestCheckboxListReadsEnabledOptionsAndReplacesDisablingConditionsUnlessTheyMerge(t *testing.T) {
	field := forms.NewCheckboxList("technologies").
		Options([][2]string{{"tailwind", "Tailwind CSS"}, {"alpine", "Alpine.js"}, {"laravel", "Laravel"}}).
		DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "alpine", nil }).
		DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "laravel", nil })
	field.HelperText(func(ctx *filament.Context) (string, error) {
		enabled, err := field.EnabledOptions(ctx)
		labels := make([]string, 0, len(enabled))
		for _, value := range []string{"tailwind", "alpine", "laravel"} {
			if label, ok := enabled[value]; ok {
				labels = append(labels, label.(string))
			}
		}

		return strings.Join(labels, ", "), err
	})
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{field}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.helperText", "Tailwind CSS, Alpine.js")
	field.MergeDisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "alpine", nil })
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.0.props.helperText", "Tailwind CSS")
}

func TestCheckboxListTakesOptionsAndItsLabelFromAnAttributeWhichSettingsOverride(t *testing.T) {
	const labels taskAttribute = "labels"
	client := newPage(t,
		forms.NewForm("form").Schema([]filament.Component{forms.NewCheckboxListFromAttribute(labels)}),
		forms.NewForm("override").Schema([]filament.Component{forms.NewCheckboxListFromAttribute(labels).Label("Other").Options([][2]string{{"docs", "Docs"}})}),
	)

	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.props.label", "Task labels").
		AssertProp("page.schema.0.schema.0.props.options", []forms.SelectOption{forms.NewSelectOption("bug", "Bug"), forms.NewSelectOption("feature", "Feature")}).
		AssertProp("page.schema.1.schema.0.props.label", "Other").
		AssertProp("page.schema.1.schema.0.props.options", []forms.SelectOption{forms.NewSelectOption("docs", "Docs")})
	client.PostJSON(editPage, map[string]any{"component": "override", "method": "submit", "state": map[string]any{"labels": []string{"bug"}}}).AssertOK().
		AssertJSONPath("errors.labels", "The selected other is invalid.")
}

func TestCheckboxListSendsCustomizedBulkToggleButtonsThatRunInTheBrowser(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewCheckboxList("technologies").Options([][2]string{{"a", "A"}}).BulkToggleable(true).
			SelectAllAction(func(action *filament.Action) *filament.Action { return action.Label("Select every technology") }).
			DeselectAllAction(func(*filament.Action) *filament.Action { return nil }),
		forms.NewCheckboxList("restored").Options([][2]string{{"a", "A"}}).
			SelectAllAction(func(action *filament.Action) *filament.Action { return action.Label("Unused") }).SelectAllAction(true),
	}))

	const field = "page.schema.0.schema.0."
	client.Get(editPage).AssertOK().
		AssertProp(field+"schema.0.key", "form.technologies.@selectAllButton").
		AssertProp(field+"schema.0.schema.0.props.label", "Select every technology").
		AssertProp(field+"schema.0.schema.0.props.trigger", "link").
		AssertProp(field+"schema.0.schema.0.props.size", "sm").
		AssertProp(field+"schema.0.schema.0.props.action.repeaterOperation", "selectAll").
		AssertProp(field+"schema.1.key", "form.technologies.@deselectAllButton").
		AssertProp(field+"schema.1.schema.0.props.label", "Deselect all").
		AssertProp(field+"schema.1.schema.0.props.action.repeaterOperation", "deselectAll").
		AssertPropMissing("page.schema.0.schema.1.schema")
}

func TestCheckboxListRejectsAModalOnACustomizedBulkToggleButton(t *testing.T) {
	field := forms.NewCheckboxList("technologies").Options([][2]string{{"a", "A"}}).BulkToggleable(true).
		SelectAllAction(func(action *filament.Action) *filament.Action {
			return action.Modal(schemas.NewModal().Heading("Confirm"))
		})
	response := newPage(t, forms.NewForm("form").Schema([]filament.Component{field})).Get(editPage).AssertStatus(http.StatusInternalServerError)
	if len(response.Reported) != 1 || !strings.Contains(response.Reported[0].Error(), "the selectAll action runs in the browser, so it can't open a modal") {
		t.Fatalf("got %v, want the modal rejected", response.Reported)
	}
}

func TestCheckboxListDisablesValuesChosenInSiblingRepeaterItems(t *testing.T) {
	client := newPage(t, forms.NewForm("form").FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"members": []any{map[string]any{"roles": []any{"lead"}}, map[string]any{"roles": []any{}}}}, nil
	}).Schema([]filament.Component{
		forms.NewRepeater("members").Schema(filament.NewSchema(
			forms.NewCheckboxList("roles").Options([][2]string{{"lead", "Lead"}, {"reviewer", "Reviewer"}}).DisableOptionsWhenSelectedInSiblingRepeaterItems(),
		)),
	}))

	lead, reviewer := forms.NewSelectOption("lead", "Lead"), forms.NewSelectOption("reviewer", "Reviewer")
	disabled := lead
	disabled.Disabled = true
	client.Get(editPage).AssertOK().
		AssertProp("page.schema.0.schema.0.schema.0.schema.0.props.options", []forms.SelectOption{lead, reviewer}).
		AssertProp("page.schema.0.schema.0.schema.1.schema.0.props.options", []forms.SelectOption{disabled, reviewer})
}

func TestCheckboxListRelationshipSettingsRequireARelationshipAuthorizationAndABelongsToManyRelationship(t *testing.T) {
	describe := func(*filament.Context, *checkboxRole) (string, error) { panic("unexpected evaluation") }
	for setting, field := range map[string]*forms.CheckboxList{
		"PivotData":                           forms.NewCheckboxList("roles").Options([][2]string{{"a", "A"}}).PivotData(db.Values{"source": "form"}),
		"AuthorizeOptionUsing":                forms.NewCheckboxList("roles").AuthorizeOptionUsing(func(*filament.Context, *checkboxRole) error { panic("unexpected evaluation") }),
		"GetOptionDescriptionFromRecordUsing": forms.NewCheckboxList("roles").GetOptionDescriptionFromRecordUsing(describe),
		"RelationshipModifyQueryUsing": forms.NewCheckboxList("roles").RelationshipModifyQueryUsing(func(*filament.Context, *model.Builder[checkboxRole]) *model.Builder[checkboxRole] {
			panic("unexpected evaluation")
		}),
	} {
		if err := field.Validate(); err == nil || !strings.Contains(err.Error(), setting+" requires a Relationship") {
			t.Errorf("got %v, want a missing relationship for %s", err, setting)
		}
	}
	if err := forms.NewCheckboxList("roles").GetOptionDescriptionFromRecordUsing(describe).WithoutGetOptionDescriptionFromRecordUsing().Validate(); err != nil {
		t.Errorf("got %v, want the removed description callback to need no relationship", err)
	}
	if err := forms.NewCheckboxList("roles").Relationship[checkboxMember, checkboxRole]("Roles", "name").Validate(); err == nil || !strings.Contains(err.Error(), "AuthorizeOptionUsing") {
		t.Errorf("got %v, want missing authorization", err)
	}
	team := forms.NewCheckboxList("team").Relationship[checkboxMember, checkboxRole]("Team", "name").
		AuthorizeOptionUsing(func(*filament.Context, *checkboxRole) error { return nil })
	if err := team.Validate(); err == nil || !strings.Contains(err.Error(), "belongs_to_many") {
		t.Errorf("got %v, want a belongs_to relationship rejected", err)
	}
	untitled := forms.NewCheckboxList("roles").RelationshipWithoutTitle[checkboxMember, checkboxRole]("Roles").
		AuthorizeOptionUsing(func(*filament.Context, *checkboxRole) error { return nil })
	if err := untitled.Validate(); err == nil || !strings.Contains(err.Error(), "GetOptionLabelFromRecordUsing") {
		t.Errorf("got %v, want a missing record label", err)
	}
}

func TestRelationshipCheckboxListWritesPivotDataToVisibleLinksOnAnUnchangedSaveAndLeavesOtherLinksAlone(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	client := checkboxMemberPages(t, checkboxMemberPolicy(), forms.NewTextInput("name"), roles)
	cases.seed(t, client, map[int64]string{1: "import", 2: "import", 4: "import", 5: "import"})

	draft := client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.roles", []string{"1", "2"}).Prop[map[string]any]("page.schema.0.props.state")
	draft["name"] = "Changed"
	assertSubmitted(t, submitEditMember(client, draft))
	client.AssertDatabaseHas("checkbox_members", db.Values{"name": "Changed"})
	assertLinks(t, client, map[int64]string{1: "form", 2: "form", 4: "import", 5: "import"})
}

func TestRelationshipCheckboxListRejectsARoleThatDisableOptionWhenDisablesWithoutSavingTheMember(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	client := checkboxMemberPages(t, checkboxMemberPolicy(), forms.NewTextInput("name"),
		roles.DisableOptionWhen(func(_ *filament.Context, value, _ string) (bool, error) { return value == "3", nil }))
	cases.seed(t, client, map[int64]string{1: "import"})

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.schema.1.props.options.2", map[string]any{"value": "3", "label": "Viewer", "disabled": true})
	assertErrors(t, submitEditMember(client, map[string]any{"name": "Changed", "roles": []string{"3"}}), "roles")
	client.AssertDatabaseHas("checkbox_members", db.Values{"name": "Original"})
	assertLinks(t, client, map[int64]string{1: "import"})
}

func TestRelationshipCheckboxListAbove100OptionsNeitherRequiresAValueNorEvaluatesPivotDataAndExplainsTheLimitInArabic(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	oversized := cases.Oversized
	roles.SubmittedWhenDisabled(true).Required(true).PivotData(func(*filament.Context) (db.Values, error) {
		t.Fatal("attempted to sync links the list can't show")

		return nil, nil
	})
	client := checkboxMemberPages(t, checkboxMemberPolicy(), forms.NewTextInput("name"), roles)
	original := map[int64]string{1: "import", 2: "import"}
	cases.seed(t, client, original)
	addRoles(t, client, 6, oversized.Count-3, true)

	const field = "page.schema.0.schema.1."
	page := client.Get(editPage).AssertOK().AssertProp(field+"props.helperText", oversized.HelperText)
	if strings.Contains(page.Body, "Role 9") {
		t.Fatal("the page lists a partial set of options")
	}
	submitEditMember(client, oversized.Forged).AssertOK().AssertJSONMissingPath("errors").AssertJSONPath("submitted.state.roles", oversized.State)
	client.AssertDatabaseHas("checkbox_members", db.Values{"name": "Changed"})
	assertLinks(t, client, original)

	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).Get(editPage).AssertOK().
		AssertProp(field+"props.helperText", oversized.ArabicHelperText)
}

func TestRelationshipCheckboxListWithReplacedOptionsExplainsTheLinkLimitAbove100Links(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	roles.Options([][2]string{{"1", "Admin"}, {"2", "Editor"}}).PivotData(func(*filament.Context) (db.Values, error) {
		t.Fatal("attempted to sync links the field can't edit")

		return nil, nil
	})
	client := checkboxMemberPages(t, checkboxMemberPolicy(), forms.NewTextInput("name"), roles)
	original := map[int64]string{1: "import", 2: "import", 3: "import"}
	cases.seed(t, client, original)
	addRoles(t, client, 6, 98, true)
	added := map[int64]string{}
	for role := int64(6); role < 104; role++ {
		added[role], original[role] = "import", "import"
	}
	linkRoles(t, client, added)

	const field = "page.schema.0.schema.1."
	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.roles", nil).
		AssertProp(field+"props.options", []any{}).AssertProp(field+"props.disabled", true).
		AssertProp(field+"props.helperText", "You can’t edit more than 100 links here. Saving other changes leaves these links unchanged.")
	assertSubmitted(t, submitEditMember(client, map[string]any{"name": "Changed", "roles": []string{"1"}}))
	client.AssertDatabaseHas("checkbox_members", db.Values{"name": "Changed"})
	assertLinks(t, client, original)
}

func TestRelationshipCheckboxListCountsOnlyAuthorizedRecordsTowardsTheLimit(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	client := checkboxMemberPages(t, checkboxMemberPolicy(), roles)
	cases.seed(t, client, nil)
	addRoles(t, client, 6, 97, true)
	addRoles(t, client, 103, 50, false)

	client.Get("/admin/create").AssertOK().AssertPropCount("page.schema.0.schema.0.props.options", 100).
		AssertProp("page.schema.0.schema.0.props.disabled", false)
}

func TestRelationshipCheckboxListRechecksAuthorizationInTheSaveTransaction(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	policy := checkboxMemberPolicy().MutateDataBeforeCreateUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
		_, err := db.Table("checkbox_roles").WhereEq("id", 2).Update(ctx, db.Values{"allowed": false})

		return data, err
	})
	client := checkboxMemberPages(t, policy, forms.NewTextInput("name"), roles)
	cases.seed(t, client, nil)

	assertErrors(t, submitNewMember(client, holding(map[string]any{"name": "Ada"}, cases.Create)), "roles")
	client.AssertDatabaseCount("checkbox_members", 0).AssertDatabaseCount("checkbox_member_roles", 0)
}

func TestRelationshipCheckboxListSubmitsTypedKeysAndUsesRecordLabelsAndDescriptionsFromCallbacks(t *testing.T) {
	cases, roles := relationshipCheckboxList(t)
	var submitted any
	roles.GetOptionLabelFromRecordUsing(func(_ *filament.Context, record *checkboxRole) (filament.HTMLString, error) {
		return filament.HTMLString("<b>" + record.Name + "</b>"), nil
	}).GetOptionDescriptionFromRecordUsing(func(_ *filament.Context, record *checkboxRole) (filament.HTMLString, error) {
		return filament.HTMLString("<i>" + record.Name + "</i>"), nil
	}).SubmitUsing(func(_ *filament.Context, value any) (any, error) {
		submitted = value

		return value, nil
	})
	client := checkboxMemberPages(t, checkboxMemberPolicy(), roles)
	cases.seed(t, client, nil)

	client.Get("/admin/create").AssertOK().
		AssertProp("page.schema.0.schema.0.props.options.0.label", map[string]string{"html": "<b>Admin</b>", "plain": "Admin"}).
		AssertProp("page.schema.0.schema.0.props.options.0.description", map[string]string{"html": "<i>Admin</i>", "plain": "Admin"})
	assertSubmitted(t, submitNewMember(client, map[string]any{"roles": []string{"2"}}))
	if diff := gocmp.Diff([]any{int64(2)}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
	assertLinks(t, client, map[int64]string{2: "form"})
}

func TestRelationshipCheckboxListScopesOptionsAndSubmittedRecordsToTheTenant(t *testing.T) {
	modified := 0
	field := forms.NewCheckboxList("organizations").Relationship[tenantProject, organization]("Organizations", "slug").
		AuthorizeOptionUsing(func(*filament.Context, *organization) error { return nil }).
		RelationshipModifyQueryUsing(func(_ *filament.Context, query *model.Builder[organization]) *model.Builder[organization] {
			modified++

			return query.Union(model.Query[organization]())
		})
	policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
	page := filament.NewPage("projects").Content([]filament.Component{
		forms.NewForm("form").Subject(filament.NewSubject[tenantProject]()).Persistence(policy).Schema([]filament.Component{forms.NewTextInput("name"), field}),
	})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[organization]().Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)

	for _, test := range []struct{ path, want, other string }{{"/app/1/projects", "1", "2"}, {"/app/2/projects", "2", "1"}} {
		modified = 0
		response := client.Get(test.path).AssertOK().AssertPropCount("page.schema.0.schema.1.props.options", 1).
			AssertProp("page.schema.0.schema.1.props.options.0.value", test.want)
		if modified == 0 {
			t.Fatal("the checkbox list skipped the relationship modifier")
		}
		methods := response.Prop[string]("page.methodsUrl")
		state := map[string]any{"name": "Pier " + test.want, "organizations": []string{test.other}}
		assertErrors(t, client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": state}), "organizations")
		state["organizations"] = []string{test.want}
		assertSubmitted(t, client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": state}))
		client.AssertDatabaseHas("organization_tenant_project", db.Values{"organization_id": test.want})
	}
	client.AssertDatabaseCount("organization_tenant_project", 2)
	client.Get("/shared/1/projects").AssertOK().AssertPropCount("page.schema.0.schema.1.props.options", len(cases.Organizations))
}
