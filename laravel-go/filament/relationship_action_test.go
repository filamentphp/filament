package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"strconv"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
)

type linkTeam struct {
	ID             int64
	Members        []linkMember     `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id"`
	Memberships    []teamMembership `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id"`
	Editors        []linkMember     `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id,scope=Editors"`
	ActiveMembers  []linkMember     `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id,scope=ActiveMembers"`
	PendingEditors []linkMember     `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id,scope=PendingEditors"`
	Leads          []teamMembership `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id,scope=Leads"`
	Developers     []teamSkills     `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id"`
	Reports        []linkMember     `model:"has_many,foreign_key=team_id"`
}

type LinkMember = linkMember

type teamMembership struct {
	LinkMember
	Join struct {
		ID, TeamID, MemberID int64
		Role                 *string
		Editor               bool
	} `model:"join"`
}

// teamSkills stores a list of languages on each link.
type teamSkills struct {
	LinkMember
	Join struct {
		ID, TeamID, MemberID int64
		Languages            *db.JSON[[]string]
	} `model:"join"`
}

type membershipRole struct {
	view, update func(*filament.Context) error
}

func (a membershipRole) Attribute() *filament.Attribute {
	return filament.NewAttribute("role").Rules([]validation.Rule{rule.Required}).
		Options([]filament.SelectOption{{Value: "manager"}, {Value: "contributor"}, {Value: "owner", Disabled: true}}).
		AuthorizeView(a.view).AuthorizeUpdate(a.update)
}

type linkMember struct {
	ID              int64
	Name            string
	Allowed, Active bool
	TeamID          *int64
	Organization    *organization `model:"belongs_to,foreign_key=team_id"`
	Peers           []linkMember  `model:"belongs_to_many,table=team_links,parent_column=team_id,related_column=member_id"`
}

func (linkMember) Editors(query *model.Builder[linkMember]) *model.Builder[linkMember] {
	return query.WhereEq("team_links.editor", true)
}

func (linkMember) ActiveMembers(query *model.Builder[linkMember]) *model.Builder[linkMember] {
	return query.WhereEq("active", true)
}

func (linkMember) Leads(query *model.Builder[linkMember]) *model.Builder[linkMember] {
	return query.WhereNe("team_links.role", "viewer")
}

func (linkMember) PendingEditors(query *model.Builder[linkMember]) *model.Builder[linkMember] {
	return query.WhereNull("team_links.editor").OrWhereEq("team_links.editor", true)
}

func (m *linkMember) Updating(context.Context, db.Values) error {
	// Only the seeded veto fixture rejects updates, not newly created members that reuse its key.
	if m.ID == 5 && m.Name == "Eva" {
		return filament.ErrActionFailed
	}

	return nil
}

var relationshipActionMigration = db.Migration{Name: "2026_12_28_000000_create_relationship_action_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "link_teams", func(table *schema.Blueprint) { table.ID() }); err != nil {
		return err
	}
	if err := schema.Create(ctx, "link_members", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
		table.Boolean("allowed")
		table.Boolean("active")
		table.Integer("team_id").Nullable()
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "team_links", func(table *schema.Blueprint) {
		table.ID()
		table.Integer("team_id")
		table.Integer("member_id")
		table.String("role").Nullable()
		table.Boolean("editor").Default(false)
		table.Text("languages").Nullable()
	})
}}

type relationshipActionCase struct {
	Heading, Field, Submit, SubmitColor, Another string
	Members                                      []db.Values
	Linked, VisibleButForbidden, Limit           int
	Pages, Invalid                               [][]string
	Valid                                        []string
	Search, Stale                                string
	Pivot                                        struct {
		FirstTeam, SecondTeam map[string]any
		Invalid               []map[string]any
	}
}

func relationshipActionExample(t *testing.T) relationshipActionCase {
	t.Helper()
	data, err := os.ReadFile("../../conformance/relationship-actions.json")
	if err != nil {
		t.Fatal(err)
	}
	var example relationshipActionCase
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}

	return example
}

func (c relationshipActionCase) seed(t *testing.T, client *laraveltest.Client) {
	t.Helper()
	ctx := client.Context()
	if err := db.Table("link_teams").Insert(ctx, db.Values{"id": 1}, db.Values{"id": 2}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("link_members").Insert(ctx, c.Members...); err != nil {
		t.Fatal(err)
	}
	if err := model.AttachTo(ctx, &linkTeam{ID: 1}, "members", c.Linked); err != nil {
		t.Fatal(err)
	}
}

func canLinkMember(ctx *filament.Context, record *linkMember) error {
	parent, err := ctx.Subject[linkTeam]()
	if err != nil {
		return err
	}

	return auth.Allow(parent != nil && record.Allowed)
}

func relationshipRequest(verb, method string, request map[string]any) map[string]any {
	return call("headerActions."+verb, method, map[string]any{"surface": "modal", "key": "modal", "request": request}, nil)
}

func TestRelationshipActionWritesOnlyAllowedPivotAttributesForEachSelectedMember(t *testing.T) {
	example := relationshipActionExample(t)
	role := membershipRole{}
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Memberships", "name").AuthorizeOptionUsing(canLinkMember).
		Multiple(true).AllowPivotAttributes(writeAttribute("editor")).AllowPivotAttributes(role).API(true)
	attach.Schema(filament.NewSchema(attach.GetRecordSelect(), forms.NewSelectFromAttribute(role), forms.NewToggle("editor")))
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach).Attributes([]filament.ResourceAttribute{}).API(true)
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	ctx := client.Context()
	const endpoint = "/api/admin/teams/1/actions/attach"
	client.Do(actionPost(t, endpoint, map[string]any{"input": example.Pivot.Invalid[0]})).AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/meta/input/role")
	example.Pivot.FirstTeam["editor"] = true
	client.Do(actionPost(t, endpoint, map[string]any{"input": example.Pivot.FirstTeam})).AssertOK()
	if _, err := attach.RunRelationship(ctx, teams, 2, example.Pivot.SecondTeam); err != nil {
		t.Fatal(err)
	}
	if _, err := attach.RunRelationship(ctx, teams, 1, example.Pivot.SecondTeam); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want duplicate rejected", err)
	}
	client.AssertDatabaseCount("team_links", 4).
		AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 1, "role": nil}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 4, "role": "manager", "editor": false}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 5, "role": "manager", "editor": false}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 2, "member_id": 4, "role": "contributor"})
}

func TestRelationshipActionRejectsSuppliedPivotInputEvenWhenTheFormHidesIt(t *testing.T) {
	example := relationshipActionExample(t)
	hidden := true
	role := membershipRole{
		view:   func(*filament.Context) error { return auth.Allow(!hidden) },
		update: func(*filament.Context) error { return auth.Allow(hidden) },
	}
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Memberships", "name").AuthorizeOptionUsing(canLinkMember).
		Multiple(true).AllowPivotAttributes(role).API(true)
	attach.Schema(filament.NewSchema(attach.GetRecordSelect(), forms.NewSelectFromAttribute(role)))
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach).Attributes([]filament.ResourceAttribute{}).API(true)
	button, err := actions.Lookup(teams, "attach")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	for _, state := range []string{"hidden", "props.disabled"} {
		hidden = state == "hidden"
		client.Do(actionPost(t, "/api/admin/teams/1/actions/attach", map[string]any{"input": example.Pivot.FirstTeam})).
			AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/meta/input/role")
		if _, err := attach.RunRelationship(client.Context(), teams, 1, example.Pivot.FirstTeam); web.StatusOf(err) != 422 {
			t.Fatalf("got %v, want rejected %s role", err, state)
		}
		url := client.Get("/admin/teams/1").AssertOK().Prop[string]("page.methodsUrl")
		client.PostJSON(url, relationshipRequest("attach", "prepareSurface", nil)).AssertOK().AssertJSONPath("result.schema.0.schema.1."+state, true)
		client.PostJSON(url, relationshipRequest("attach", "applySurface", call("form", "submit", nil, example.Pivot.FirstTeam))).
			AssertOK().AssertJSONPath("result.errors.role", "This action is unauthorized.")
		client.AssertDatabaseCount("team_links", 1)
	}

	// The disabled select may echo its unchanged initial value.
	hidden = false
	url := client.Get("/admin/teams/1").AssertOK().Prop[string]("page.methodsUrl")
	echo := map[string]any{"recordId": example.Valid, "role": nil}
	client.PostJSON(url, relationshipRequest("attach", "applySurface", call("form", "submit", nil, echo))).
		AssertOK().AssertJSONMissingPath("result.errors")
	client.AssertDatabaseCount("team_links", 3).AssertDatabaseHas("team_links", db.Values{"member_id": 4, "role": nil})
}

func TestRelationshipActionValidatesDirectPivotInputWithoutAFormField(t *testing.T) {
	example := relationshipActionExample(t)
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Memberships", "name").AuthorizeOptionUsing(canLinkMember).
		Multiple(true).AllowPivotAttributes(membershipRole{})
	teams := filament.NewResource[linkTeam]().Actions(attach)
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	for _, input := range example.Pivot.Invalid {
		if _, err := attach.RunRelationship(client.Context(), teams, 1, input); web.StatusOf(err) != 422 {
			t.Fatalf("got %v for %v, want invalid role", err, input)
		}
	}
	example.Pivot.SecondTeam["team_id"] = 1
	if _, err := attach.RunRelationship(client.Context(), teams, 2, example.Pivot.SecondTeam); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("team_links", 2).AssertDatabaseHas("team_links", db.Values{"team_id": 2, "member_id": 4, "role": "contributor"})
}

func TestRelationshipActionRechecksPivotAccessAndInputBeforeAnyCustomWrite(t *testing.T) {
	example := relationshipActionExample(t)
	var view, update, revoke error
	role := membershipRole{
		view: func(*filament.Context) error { return view },
		update: func(ctx *filament.Context) error {
			team, err := ctx.Subject[linkTeam]()
			if err != nil {
				return err
			}
			if team.ID == 1 {
				return update
			}

			return nil
		},
	}
	var written []int64
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Memberships", "name").AuthorizeOptionUsing(canLinkMember).
		Multiple(true).AllowPivotAttributes(role).Before(func(ctx *filament.Context) error {
		update = revoke
		ctx.Set("role", "owner")

		return nil
	}).Using(func(ctx *filament.Context, member *linkMember) error {
		if ctx.Get("role") != "manager" || ctx.Get("note") != "invited" {
			t.Error("custom write lost the submitted role or helper field")
		}
		ctx.Set("role", "contributor")
		written = append(written, member.ID)

		return nil
	})
	// The action must enforce the attribute even with ordinary, unconstrained fields.
	attach.Schema(filament.NewSchema(attach.GetRecordSelect(), forms.NewTextInput("role"), forms.NewTextInput("note")))
	teams := filament.NewResource[linkTeam]().Actions(attach)
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	ctx := client.Context()
	for _, input := range example.Pivot.Invalid {
		if _, err := attach.RunRelationship(ctx, teams, 1, input); web.StatusOf(err) != 422 {
			t.Fatalf("got %v for %v, want invalid role", err, input)
		}
	}
	input := example.Pivot.FirstTeam
	input["note"] = "invited"
	view = auth.Allow(false)
	if _, err := attach.RunRelationship(ctx, teams, 1, input); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want denied view", err)
	}
	view, revoke = nil, auth.Deny("Role locked.")
	_, err := attach.RunRelationship(ctx, teams, 1, input)
	if invalid, ok := errors.AsType[*web.InputError](err); !ok || strings.Join(invalid.Fields.Messages("role"), "") != "Role locked." {
		t.Fatalf("got %v, want role denial after Before", err)
	}
	view = errors.New("policy unavailable")
	if _, err := attach.RunRelationship(ctx, teams, 1, input); !errors.Is(err, view) {
		t.Fatalf("got %v, want policy failure", err)
	}
	view = nil
	if _, err := attach.RunRelationship(ctx, teams, 2, input); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, written, []int64{4, 5})
	client.AssertDatabaseCount("team_links", 1)
}

func TestRelationshipActionRejectsKeyDuplicateAndUndeclaredPivotColumns(t *testing.T) {
	for _, name := range []string{"id", "recordId", "team_id", "member_id", "role", "other", "join.role"} {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if err, ok := recover().(error); !ok || !strings.Contains(err.Error(), "AllowPivotAttributes") {
					t.Fatalf("got %v, want invalid pivot column", err)
				}
			}()
			filament.NewResource[linkTeam]().Actions(actions.NewAttachAction().Relationship[linkTeam, linkMember]("Memberships", "name").
				AuthorizeOptionUsing(canLinkMember).AllowPivotAttributes(membershipRole{}, writeAttribute(name)))
		})
	}
}

func TestRelationshipActionPagesOnlyEligibleOptionsAndRechecksEverySubmission(t *testing.T) {
	example := relationshipActionExample(t)
	allowAnother, revoke := true, false
	completed := 0
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember).
		RecordSelectSearchColumns([]string{"id"}).WithoutRecordSelectSearchColumns().
		API(true).Multiple(func(*filament.Context) (bool, error) { return true, nil }).PreloadRecordSelect(true).
		RecordSelectOptionsQuery(func(_ *filament.Context, query *model.Builder[linkMember], _ *string) *model.Builder[linkMember] {
			return query.WhereEq("active", true)
		}).RecordSelect(func(field *forms.Select) *forms.Select { return field.OptionsLimit(example.Limit) }).
		Before(func(ctx *filament.Context) error {
			if !db.InTransaction(ctx) {
				t.Error("before ran outside the transaction")
			}
			if revoke {
				_, err := db.Table("link_members").WhereEq("id", 5).Update(ctx, db.Values{"allowed": false})
				return err
			}

			return nil
		}).After(func(*filament.Context) error { completed++; return nil }).
		AttachAnother(func(*filament.Context) (bool, error) { return allowAnother, nil })
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach).Attributes([]filament.ResourceAttribute{}).API(true)
	button, err := actions.Lookup(teams, "attach")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	ctx := client.Context()
	forbidden, err := model.Find[linkMember](ctx, example.VisibleButForbidden)
	if err != nil {
		t.Fatal(err)
	}
	if err := filament.NewResource[linkMember]().AuthorizeView(ctx, &forbidden); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/1").AssertOK().
		AssertProp("page.headerActions.0.surfaces.modal.props.heading", example.Heading).
		AssertProp("page.headerActions.0.surfaces.modal.props.submitActionLabel", example.Submit).Prop[string]("page.methodsUrl")
	const field = "result.schema.0.schema.0."
	const footer = "result.schema.1.schema."
	client.PostJSON(url, relationshipRequest("attach", "prepareSurface", nil)).AssertOK().
		AssertJSONPath("result.heading", example.Heading).
		AssertJSONPath("result.schema.0.type", "form").AssertJSONPath(field+"type", "select").
		AssertJSONPath(field+"key", "form.recordId").AssertJSONPath(field+"props.label", example.Field).
		AssertJSONPath(field+"props.hiddenLabel", true).AssertJSONPath(field+"props.required", true).
		AssertJSONPath(field+"props.multiple", true).AssertJSONPath(field+"props.searchable", true).
		AssertJSONPath(field+"props.searchesPages", true).
		AssertJSONPath(footer+"0.props.modalLabel", "submit").AssertJSONPath(footer+"0.props.color", example.SubmitColor).
		AssertJSONPath(footer+"1.key", "footer.attachAnother").AssertJSONPath(footer+"1.props.label", example.Another).
		AssertJSONMissingPath(footer + "1.hidden")
	for page, keys := range example.Pages {
		var search any
		if page > 0 {
			search = example.Search
		}
		request := call("form.recordId", "optionsPage", map[string]any{"page": page + 1, "search": search}, map[string]any{"recordId": []string{}})
		client.PostJSON(url, relationshipRequest("attach", "readSurface", request)).AssertOK().AssertJSONPath("result.result.options.0.value", keys[0]).AssertJSONPath("result.result.hasMore", page+1 < len(example.Pages))
	}
	for _, invalid := range append(example.Invalid, []string{"4", "05"}) {
		if _, err := attach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": invalid}); web.StatusOf(err) != 422 {
			t.Fatalf("got %v for %v, want invalid selection", err, invalid)
		}
	}
	const endpoint = "/api/admin/teams/1/actions/attach"
	client.Do(actionPost(t, endpoint, map[string]any{"input": map[string]any{"recordId": example.Invalid[1]}})).AssertStatus(422).AssertJSONPath("errors.0.source.pointer", "/meta/input/recordId")
	data := map[string]any{"recordId": example.Valid}
	other := filament.NewResource[linkTeam]().Actions(attach)
	if _, err := button.RunRelationship(ctx, other, 1, data); err == nil {
		t.Fatal("a placement from another resource ran")
	}
	submit := relationshipRequest("attach", "applySurface", call("form", "submit", map[string]any{"another": true}, data))
	allowAnother = false
	client.PostJSON(url, submit).AssertForbidden()
	allowAnother, revoke = true, true
	client.PostJSON(url, submit).AssertOK().AssertJSONPath("result.errors.recordId", "The selected option is invalid.")
	client.Do(actionPost(t, endpoint, map[string]any{"input": data})).AssertStatus(422)
	if _, err := attach.RunRelationship(ctx, teams, 1, data); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want revoked selection", err)
	}
	client.AssertDatabaseCount("team_links", 1).AssertDatabaseHas("link_members", db.Values{"id": 5, "allowed": true})
	revoke = false
	client.PostJSON(url, submit).AssertOK().AssertJSONMissingPath("result.errors")
	client.AssertDatabaseCount("team_links", 3).AssertDatabaseHas("team_links", db.Values{"member_id": example.Linked})
	client.Do(actionPost(t, "/api/admin/teams/2/actions/attach", map[string]any{"input": data})).AssertOK().AssertJSONPath("meta.outcome", "success")
	client.AssertDatabaseCount("team_links", 5)
	selection := map[string]any{"recordId": []string{"1"}}
	denied := auth.Deny("Read only")
	button.AuthorizeUsing(func(*filament.Context) error { return denied })
	if _, err := button.RunRelationship(ctx, teams, 2, selection); !errors.Is(err, denied) {
		t.Fatalf("expected the button's denial, got %v", err)
	}
	button.AuthorizeUsing(nil)
	if ok, err := button.RunRelationship(ctx, teams, 2, selection); err != nil || !ok {
		t.Fatalf("running the looked-up action: %v, %v", ok, err)
	}
	client.AssertDatabaseHas("team_links", db.Values{"team_id": 2, "member_id": example.Linked})
	if completed != 3 {
		t.Fatalf("got %d after calls, want 3", completed)
	}
}

func TestRelationshipActionLimitsSearchAndLockedSelectionToTheSameDistinctJoinedWindow(t *testing.T) {
	example := relationshipActionExample(t)
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember).
		RecordSelectOptionsQuery(func(_ *filament.Context, query *model.Builder[linkMember], _ *string) *model.Builder[linkMember] {
			return query.LeftJoin("team_links", "team_links.member_id", "=", "id").
				WhereEq("active", true).Distinct().OrderByDesc("allowed").Offset(1).Limit(1)
		})
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach)
	button, err := actions.Lookup(teams, "attach")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	// The first matching member has two join rows but occupies just one position.
	link := db.Values{"team_id": 2, "member_id": 4}
	if err := db.Table("team_links").Insert(client.Context(), link, link); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/1").AssertOK().Prop[string]("page.methodsUrl")
	request := call("form.recordId", "optionsPage", map[string]any{"page": 1, "search": example.Search}, map[string]any{"recordId": nil})
	client.PostJSON(url, relationshipRequest("attach", "readSurface", request)).AssertOK().
		AssertJSONPath("result.result.options.0.value", "5").AssertJSONMissingPath("result.result.options.1")
	forged := call("form", "submit", nil, map[string]any{"recordId": "4"})
	client.PostJSON(url, relationshipRequest("attach", "applySurface", forged)).AssertOK().AssertJSONPath("result.errors.recordId", "The selected option is invalid.")
	valid := call("form", "submit", nil, map[string]any{"recordId": "5"})
	client.PostJSON(url, relationshipRequest("attach", "applySurface", valid)).AssertOK().AssertJSONMissingPath("result.errors")
	client.AssertDatabaseCount("team_links", 4).AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 5})
}

func TestRelationshipActionAPIPreservesReportedFeedbackThroughResultProjection(t *testing.T) {
	fail := func(ctx *filament.Context, _ *linkMember) error {
		ctx.Failure("Not saved")

		return nil
	}
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember).Using(fail).API(true)
	projected := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").Key("projected").AuthorizeOptionUsing(canLinkMember).Using(fail).
		API(func(api *filament.ActionAPI) {
			api.ResultUsing(func(_ *filament.Context, completed bool) (bool, error) { return completed, nil })
		}).After(func(ctx *filament.Context) error {
		ctx.Unknown("Check the link")

		return nil
	})
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach, projected).Attributes([]filament.ResourceAttribute{}).API(true)
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	relationshipActionExample(t).seed(t, client)
	data := map[string]any{"recordId": "4"}
	if completed, err := attach.RunRelationship(client.Context(), teams, 1, data); err != nil || completed {
		t.Fatalf("got %v, %v, want false, nil", completed, err)
	}
	const endpoint = "/api/admin/teams/1/actions/"
	client.Do(actionPost(t, endpoint+"attach", map[string]any{"input": data})).AssertOK().
		AssertJSONPath("meta.outcome", "failure").AssertJSONPath("meta.message", "Not saved").AssertJSONMissingPath("meta.result")
	client.Do(actionPost(t, endpoint+"projected", map[string]any{"input": data})).AssertOK().
		AssertJSONPath("meta.outcome", "unknown").AssertJSONPath("meta.message", "Check the link").AssertJSONPath("meta.result", false)
}

func TestRelationshipActionDefaultsOnlyTheLinkingSubmitButtonsToPrimary(t *testing.T) {
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(
		actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember),
		actions.NewAssociateAction().Relationship[linkTeam, linkMember]("Reports", "name").AuthorizeOptionUsing(canLinkMember),
		actions.NewDetachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember),
		actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").Key("custom").
			Modal(func(modal *filament.Modal) {
				modal.SubmitAction(func(button *filament.Action) *filament.Action { return button.Color(filament.ColorSuccess) })
			}).AuthorizeOptionUsing(canLinkMember),
	)
	var buttons []filament.Component
	for _, name := range []string{"attach", "associate", "detach", "custom"} {
		button, err := actions.Lookup(teams, name)
		if err != nil {
			t.Fatal(err)
		}
		buttons = append(buttons, button)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(filament.NewSchema(buttons...))})
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	relationshipActionExample(t).seed(t, client)
	url := client.Get("/admin/teams/1").AssertOK().AssertProp("page.headerActions.0.props.color", "gray").
		AssertProp("page.headerActions.1.props.color", "gray").AssertProp("page.headerActions.2.props.color", "danger").Prop[string]("page.methodsUrl")
	const footer = "result.schema.1.schema."
	for _, name := range []string{"attach", "associate"} {
		client.PostJSON(url, relationshipRequest(name, "prepareSurface", nil)).AssertOK().
			AssertJSONPath(footer+"0.props.color", "primary").AssertJSONPath(footer+"1.props.color", "gray")
	}
	client.PostJSON(url, relationshipRequest("detach", "prepareSurface", nil)).AssertOK().AssertJSONMissingPath(footer + "0.props.color")
	client.PostJSON(url, relationshipRequest("custom", "prepareSurface", nil)).AssertOK().AssertJSONPath(footer+"0.props.color", "success")
}

func TestRelationshipActionTranslatesThePickerAndStaleFeedbackForEachRequest(t *testing.T) {
	locale := web.MiddlewareFunc(func(request *web.Request, next web.Next) *web.Response {
		return next(request.WithContext(lang.WithLocale(request.Context(), request.Header.Get("X-Locale"))))
	})
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(
		actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember),
		actions.NewDetachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember),
	)
	attach, err := actions.Lookup(teams, "attach")
	if err != nil {
		t.Fatal(err)
	}
	detach, err := actions.Lookup(teams, "detach")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(attach, detach)})
	client := newClient(t, filament.NewPanel("admin").Middleware(locale).Resources(teams)).ActingAs(&projectUser{ID: 1})
	example := relationshipActionExample(t)
	example.seed(t, client)
	for _, test := range []struct{ locale, label, record, stale string }{
		{"ar", "إرفاق", "سجل", "لم يعد هذا السجل مرتبطًا."},
		{"en", "Attach", "Record", example.Stale},
	} {
		request := client.WithHeader("X-Locale", test.locale)
		url := request.Get("/admin/teams/1").AssertOK().
			AssertProp("page.headerActions.0.props.label", test.label).
			AssertProp("page.headerActions.0.surfaces.modal.props.heading", test.label+" Member").
			AssertProp("page.headerActions.0.surfaces.modal.props.submitActionLabel", test.label).Prop[string]("page.methodsUrl")
		request.PostJSON(url, relationshipRequest("attach", "prepareSurface", nil)).AssertOK().AssertJSONPath("result.schema.0.schema.0.props.label", test.record)
		request.PostJSON(url, relationshipRequest("detach", "applySurface", call("form", "submit", nil, map[string]any{"recordId": "4"}))).AssertOK().AssertJSONPath("result.errors.recordId", test.stale)
	}
}

func TestRelationshipActionOnlyAttachesWithinTheRelationshipScope(t *testing.T) {
	editors := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Editors", "name").AuthorizeOptionUsing(canLinkMember)
	active := actions.NewAttachAction().Relationship[linkTeam, linkMember]("ActiveMembers", "name").Key("active").AuthorizeOptionUsing(canLinkMember)
	pending := actions.NewAttachAction().Relationship[linkTeam, linkMember]("PendingEditors", "name").Key("pending").AuthorizeOptionUsing(canLinkMember).AllowDuplicates(true)
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(editors, active, pending)
	button, err := actions.Lookup(teams, "attach")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	relationshipActionExample(t).seed(t, client)
	ctx := client.Context()
	if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": 2, "member_id": 1, "editor": true}); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/1").AssertOK().Prop[string]("page.methodsUrl")
	request := call("form.recordId", "optionsPage", map[string]any{"page": 1, "search": "a"}, map[string]any{"recordId": nil})
	client.PostJSON(url, relationshipRequest("attach", "readSurface", request)).AssertOK().AssertJSONMissingPath("result.result.options.0")
	if _, err := editors.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "1"}); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want no eligible editor without a join row", err)
	}
	if _, err := active.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "3"}); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want an inactive member rejected", err)
	}
	if _, err := active.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "4"}); err != nil {
		t.Fatal(err)
	}
	for _, team := range []int{1, 2} {
		if _, err := pending.RunRelationship(ctx, teams, team, map[string]any{"recordId": "1"}); !errors.Is(err, filament.ErrActionFailed) {
			t.Fatalf("got %v for team %d, want a rollback when the new join defaults to editor=false", err, team)
		}
	}
	client.AssertDatabaseCount("team_links", 3).
		AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 1, "editor": false}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 2, "member_id": 1, "editor": true}).
		AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 4})
}

func TestRelationshipActionDetachesOnlyTheChosenScopedJoinAndNeverDeletesMembers(t *testing.T) {
	example := relationshipActionExample(t)
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember).Multiple(true).Multiple(false).AllowDuplicates(true)
	detach := actions.NewDetachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(func(_ *filament.Context, member *linkMember) error { return auth.Allow(member.ID == 1) }).AllowDuplicates(true)
	editors := actions.NewDetachAction().Relationship[linkTeam, linkMember]("Editors", "name").AuthorizeOptionUsing(canLinkMember).Key("removeEditor")
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach, detach, editors).AuthorizeDeleteUsing(func(context.Context, *linkTeam) error { return auth.Allow(false) })
	button, err := actions.Lookup(teams, "detach")
	if err != nil {
		t.Fatal(err)
	}
	teams.Pages(map[string]*filament.Page{"view": filament.NewResourcePage("/{record}").HeaderActions(button)})
	client := newClient(t, filament.NewPanel("admin").Resources(teams)).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	ctx := client.Context()
	if _, err := attach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "1"}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": 2, "member_id": 1}, db.Values{"team_id": 1, "member_id": 4}); err != nil {
		t.Fatal(err)
	}
	links, err := db.Table("team_links").OrderBy("id").Pluck[string](ctx, "id")
	if err != nil {
		t.Fatal(err)
	}
	url := client.Get("/admin/teams/1").AssertOK().Prop[string]("page.methodsUrl")
	request := call("form.recordId", "optionsPage", map[string]any{"page": 1, "search": "a"}, map[string]any{"recordId": nil})
	client.PostJSON(url, relationshipRequest("detach", "readSurface", request)).AssertOK().AssertJSONPath("result.result.options.0.label", "Ada #"+links[0]).AssertJSONPath("result.result.options.1.label", "Ada #"+links[1]).AssertJSONMissingPath("result.result.options.2")
	for _, key := range []string{links[2], links[3], "0" + links[1]} {
		if _, err := detach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": key}); web.StatusOf(err) != 422 {
			t.Fatalf("got %v for %s, want rejection", err, key)
		}
	}
	if _, err := detach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": links[1]}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(url, relationshipRequest("detach", "applySurface", call("form", "submit", map[string]any{}, map[string]any{"recordId": links[1]}))).AssertOK().AssertJSONPath("result.errors.recordId", example.Stale)
	if err := db.Table("team_links").Insert(ctx, db.Values{"team_id": 1, "member_id": 1, "editor": true}); err != nil {
		t.Fatal(err)
	}
	if _, err := editors.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "1"}); err != nil {
		t.Fatal(err)
	}
	ids, err := db.Table("team_links").OrderBy("id").Pluck[string](ctx, "id")
	if err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, ids, []string{links[0], links[2], links[3]})
	client.AssertDatabaseCount("link_members", len(example.Members))
}

func TestRelationshipActionRollsBackAVetoedBatchAndRejectsStaleDissociation(t *testing.T) {
	example := relationshipActionExample(t)
	associate := actions.NewAssociateAction().Relationship[linkTeam, linkMember]("Reports", "name").AuthorizeOptionUsing(canLinkMember).Multiple(true).AssociateAnother(false)
	dissociate := actions.NewDissociateAction().Relationship[linkTeam, linkMember]("Reports", "name").AuthorizeOptionUsing(canLinkMember)
	teams := filament.NewResource[linkTeam]().Actions(associate, dissociate)
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	ctx := client.Context()
	if _, err := db.Table("link_members").WhereEq("id", 4).Update(ctx, db.Values{"team_id": 2}); err != nil {
		t.Fatal(err)
	}
	if _, err := associate.RunRelationship(ctx, teams, 1, map[string]any{"recordId": example.Valid}); !errors.Is(err, filament.ErrActionFailed) {
		t.Fatalf("got %v, want a veto", err)
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": 4, "team_id": 2})
	if _, err := associate.RunRelationship(ctx, teams, 1, map[string]any{"recordId": []any{"4"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := dissociate.RunRelationship(ctx, teams, 2, map[string]any{"recordId": "4"}); !errors.Is(err, filament.ErrActionFailed) || err.Error() != example.Stale {
		t.Fatalf("got %v, want stale membership", err)
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": 4, "team_id": 1})
	if _, err := dissociate.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "4"}); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("link_members", db.Values{"id": 4, "team_id": nil})
}

func TestRelationshipActionKeepsTheTenantScopeWhenThePickerQueryIsReplaced(t *testing.T) {
	var observed []int64
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember).
		RecordSelectOptionsQuery(func(ctx *filament.Context, query *model.Builder[linkMember], _ *string) *model.Builder[linkMember] {
			var err error
			observed, err = query.WhereIn("id", []int64{4, 5}).OrderBy("id").Pluck[int64](ctx, "id")
			if err != nil {
				t.Fatal(err)
			}

			return model.Query[linkMember]()
		})
	detach := actions.NewDetachAction().Relationship[linkTeam, linkMember]("Members", "name").AuthorizeOptionUsing(canLinkMember)
	teams := filament.NewResource[linkTeam]().ScopeToTenant(false).Actions(attach, detach)
	page := filament.NewPage("links").Content([]filament.Component{
		actions.NewAction("link").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return attach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "5"})
		})),
		actions.NewAction("unlink").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return detach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "5"})
		})),
	})
	client := newClient(t,
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[linkMember]().Resources(teams).Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(teams).Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	example := relationshipActionExample(t)
	for _, member := range example.Members {
		member["team_id"] = nil
	}
	example.Members[3]["team_id"], example.Members[4]["team_id"] = 1, 2
	example.seed(t, client)
	for _, test := range []struct {
		path    string
		visible []int64
	}{{"/app/1/links", []int64{4}}, {"/app/2/links", []int64{5}}, {"/shared/1/links", []int64{4, 5}}} {
		url := client.Get(test.path).AssertOK().Prop[string]("page.methodsUrl")
		observed = nil
		response := client.PostJSON(url, call("link", "action", nil, nil))
		assertJSONEqual(t, observed, test.visible)
		if test.path == "/app/1/links" {
			response.AssertStatus(422)
			client.AssertDatabaseCount("team_links", 1)

			continue
		}
		response.AssertOK()
		client.AssertDatabaseCount("team_links", 2)
		other := client.Get("/app/1/links").AssertOK().Prop[string]("page.methodsUrl")
		client.PostJSON(other, call("unlink", "action", nil, nil)).AssertStatus(422)
		client.AssertDatabaseCount("team_links", 2)
		client.PostJSON(url, call("unlink", "action", nil, nil)).AssertOK()
		client.AssertDatabaseCount("team_links", 1)
	}
}

func TestRelationshipActionRollsBackWhenEitherEndpointLosesTenantOwnership(t *testing.T) {
	dissociate := actions.NewDissociateAction().Relationship[linkTeam, linkMember]("Reports", "name").AuthorizeOptionUsing(canLinkMember)
	teams := filament.NewResource[linkTeam]().ScopeToTenant(false).Actions(dissociate)
	detach := actions.NewDetachAction().Relationship[tenantProject, organization]("Organizations", "slug")
	projects := filament.NewResource[tenantProject]().TenantOwnershipRelationshipName("Organizations").Actions(detach)
	page := filament.NewPage("links").Content([]filament.Component{
		actions.NewAction("removeChild").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return dissociate.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "4"})
		})),
		actions.NewAction("removeParent").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return detach.RunRelationship(ctx, projects, 11, map[string]any{"recordId": "1"})
		})),
	})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		ScopeModelToTenant[linkMember]().Resources(teams, projects).Pages(page)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	data := seedTenants(t, client)
	relationshipActionExample(t).seed(t, client)
	ctx := client.Context()
	if _, err := db.Table("link_members").WhereEq("id", 4).Update(ctx, db.Values{"team_id": 1}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("tenant_projects").Insert(ctx, data.Projects...); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("organization_tenant_project").Insert(ctx, db.Values{"tenant_project_id": 11, "organization_id": 1}); err != nil {
		t.Fatal(err)
	}
	url := client.Get("/app/1/links").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(url, call("removeChild", "action", nil, nil)).AssertNotFound()
	client.PostJSON(url, call("removeParent", "action", nil, nil)).AssertNotFound()
	client.AssertDatabaseHas("link_members", db.Values{"id": 4, "team_id": 1}).AssertDatabaseCount("organization_tenant_project", 1)
}

func TestRelationshipActionValidatesTheCustomizedPickerBeforeCallingUsing(t *testing.T) {
	example := relationshipActionExample(t)
	var called []string
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").
		Key("addMember").Label("Add member").Using(func(_ *filament.Context, member *linkMember) error {
		called = append(called, strconv.FormatInt(member.ID, 10))
		return nil
	}).AuthorizeOptionUsing(canLinkMember).
		Multiple(true).RecordTitle(func(_ *filament.Context, member *linkMember) (string, error) { return "User: " + member.Name, nil }).
		RecordSelect(func(field *forms.Select) {
			field.DisableOptionWhen(func(_ *filament.Context, _, label string) (bool, error) { return label == "User: Eva", nil })
		})
	attach = attach.Schema(filament.NewSchema(attach.GetRecordSelect()))
	teams := filament.NewResource[linkTeam]().Actions(attach)
	client := newClient(t).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	if _, err := attach.RunRelationship(client.Context(), teams, 1, map[string]any{"recordId": example.Valid}); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want disabled option", err)
	}
	if _, err := attach.RunRelationship(client.Context(), teams, 1, map[string]any{"recordId": []any{"4"}}); err != nil {
		t.Fatal(err)
	}
	assertJSONEqual(t, called, []string{"4"})
	client.AssertDatabaseCount("team_links", 1)
}

func TestRelationshipActionKeepsARecordSelectRestrictionAndRequiresEditingTheParent(t *testing.T) {
	example := relationshipActionExample(t)
	attach := actions.NewAttachAction().Relationship[linkTeam, linkMember]("Members", "name").API(true).
		RecordSelect(func(field *forms.Select) { field.AuthorizeOptionUsing(canLinkMember) })
	detach := actions.NewDetachAction().Relationship[linkTeam, linkMember]("Members", "name").API(true)
	teams := filament.NewResource[linkTeam]().Slug("teams").Actions(attach, detach).Attributes([]filament.ResourceAttribute{}).API(true).
		AuthorizeEditUsing(func(_ context.Context, team *linkTeam) error { return auth.Allow(team.ID == 1) })
	panel := filament.NewPanel("admin").Resources(teams)
	client := newClient(t, panel).ActingAs(&projectUser{ID: 1})
	example.seed(t, client)
	ctx := client.Context()
	if _, err := attach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": strconv.Itoa(example.VisibleButForbidden)}); web.StatusOf(err) != 422 {
		t.Fatalf("got %v, want the record select's restriction to reject the member", err)
	}
	if _, err := attach.RunRelationship(ctx, teams, 2, map[string]any{"recordId": "4"}); web.StatusOf(err) != 403 {
		t.Fatalf("got %v, want a caller who can't edit the team to be forbidden", err)
	}
	if _, err := attach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": "4"}); err != nil {
		t.Fatal(err)
	}
	if _, err := detach.RunRelationship(ctx, teams, 1, map[string]any{"recordId": strconv.Itoa(example.Linked)}); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseCount("team_links", 1).AssertDatabaseHas("team_links", db.Values{"team_id": 1, "member_id": 4})
	facts, err := panel.Inspect().Facts(ctx)
	if err != nil {
		t.Fatal(err)
	}
	assertFacts(t, map[string]any{
		"resources.teams.actions.attach.api.policy": map[string]any{"state": "dynamic", "source": "AuthorizeEditUsing() callback and AuthorizeOptionUsing() callback"},
		"resources.teams.actions.detach.api.policy": map[string]any{"state": "dynamic", "source": "AuthorizeEditUsing() callback"},
	}, facts)
}
