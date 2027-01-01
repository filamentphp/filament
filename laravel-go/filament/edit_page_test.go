package filament_test

import (
	"cmp"
	"context"
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	gocmp "github.com/google/go-cmp/cmp"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

// MySQL cannot read a temporary table twice in the scoped record query.
var editPageMigration = db.Migration{Name: "2026_12_31_000000_create_contact_projects", Run: func(ctx context.Context) error {
	return schema.Create(ctx, "contact_projects", func(table *schema.Blueprint) {
		table.ID()
		table.Integer("organization_id")
		table.String("name")
		table.String("owner")
	})
}}

func TestEditPageBindsTheScopedRecordAndRechecksAccessOnEveryRequest(t *testing.T) {
	data, err := os.ReadFile("../../conformance/edit-page.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		List, Edit, Original, Title, Draft, Concurrent, UpdatedTitle, Notification string
		Missing                                                                    []string
		Denied                                                                     int
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	blocked := ""
	name := func(ctx *filament.Context) (string, error) {
		record, err := ctx.Subject[tenantProject]()
		if err != nil || record == nil {
			t.Fatalf("got subject %+v, %v, want the current project", record, err)
		}

		return record.Name, nil
	}
	inspect := actions.NewAction("inspect").Label(name).Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		return name(ctx)
	}))
	edit := actions.NewEditAction().AuthorizeUsing(func(*filament.Context) error { return auth.Allow(blocked != "action") }).
		SuccessNotificationTitle(func(ctx *filament.Context) (string, error) {
			saved, err := name(ctx)
			return "Saved " + saved, err
		})
	projects := filament.NewResource[tenantProject]().Slug("projects").RecordTitleAttribute("name").
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.Where("id", "!=", 13)
		}).
		AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(blocked != "viewAny") }).
		AuthorizeRecordUsing(func(context.Context, *tenantProject) error { return auth.Allow(blocked != "view") }).
		AuthorizeEditUsing(func(context.Context, *tenantProject) error { return auth.Allow(blocked != "update") }).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true))).Actions(edit).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Content([]string{"Projects"}),
			"edit": filament.NewEditRecord("/{record}/edit").HeaderActions(inspect).
				AuthorizeAccess(func(*filament.Context) error { return auth.Allow(blocked != "page") }),
		})
	panel := filament.NewPanel("app").Middleware(web.MiddlewareFunc(requestLocale)).CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
	client := newClient(t, panel)
	tenants := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), tenants.Projects...); err != nil {
		t.Fatal(err)
	}
	project := db.Table("tenant_projects").WhereEq("id", 11)
	if _, err := project.Update(client.Context(), db.Values{"name": example.Original}); err != nil {
		t.Fatal(err)
	}
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	for _, path := range example.Missing {
		member.GetJSON(path).AssertNotFound()
	}
	const cancel = "page.schema.0.schema.1.schema.0.props."
	const submitButton = "page.schema.0.schema.2.schema.0.props."
	member.WithHeader("X-Locale", "ar").Get(example.Edit).AssertOK().AssertProp("page.title", "تعديل "+example.Original).
		AssertProp("page.breadcrumbs.1.label", "تعديل").AssertProp(cancel+"label", "إلغاء").AssertProp(submitButton+"label", "حفظ التغييرات")
	page := member.Get(example.Edit).AssertOK().AssertProp("page.title", example.Title).AssertProp("page.heading", example.Title).
		AssertProp("page.breadcrumbs.0.url", example.List).AssertProp("page.breadcrumbs.1.label", "Edit").
		AssertProp("page.schema.0.props.state.name", example.Original).AssertProp("page.schema.0.props.refreshPage", true).
		AssertProp(submitButton+"label", "Save changes").AssertProp(submitButton+"keyBindings.0", "mod+s")
	methods := page.AssertProp(cancel+"label", "Cancel").AssertProp(cancel+"url", page.Request.Root()+example.List).Prop[string]("page.methodsUrl")
	header := call("headerActions.inspect", "action", nil, nil)
	draft := map[string]any{"name": example.Draft}
	save := call("edit", "submit", map[string]any{"record": 12}, draft)
	save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	for _, policy := range []string{"viewAny", "view", "update", "action", "page"} {
		blocked = policy
		member.GetJSON(example.Edit).AssertStatus(example.Denied)
		member.PostJSON(methods, header).AssertStatus(example.Denied)
		member.PostJSON(methods, save).AssertStatus(example.Denied)
	}
	uploadFile(member, methods, "edit.file", webtest.FakeImage("file", "cover.png", 8, 8)).AssertStatus(example.Denied)
	blocked = ""
	invalid := call("edit", "submit", nil, map[string]any{"name": ""})
	invalid["editBaseline"] = save["editBaseline"]
	assertErrors(t, member.PostJSON(methods, invalid).AssertOK().AssertJSONMissingPath("notifications"), "name")
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "name": example.Original})

	if _, err := project.Update(client.Context(), db.Values{"name": example.Concurrent}); err != nil {
		t.Fatal(err)
	}
	member.PostJSON(methods, header).AssertOK().AssertJSONPath("result", example.Concurrent)
	refresh := call("edit", "filament:refreshForm", nil, draft)
	refresh["editBaseline"] = save["editBaseline"]
	member.PostJSON(methods, refresh).AssertOK().AssertJSONPath("state.name", example.Draft)
	member.PostJSON(methods, save).AssertOK().AssertJSONPath("conflict.fields.0.saved", example.Concurrent).AssertJSONMissingPath("notifications")
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "name": example.Concurrent})

	save["editBaseline"] = member.Get(example.Edit).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	member.PostJSON(methods, save).AssertOK().AssertJSONPath("notifications.0.title", example.Notification).AssertJSONMissingPath("actionSuccess.redirectUrl")
	member.Get(example.Edit).AssertOK().AssertProp("page.title", example.UpdatedTitle).AssertProp("page.headerActions.0.props.label", example.Draft)
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "name": example.Draft}).AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "name": ""})

	if _, err := project.Update(client.Context(), db.Values{"organization_id": 2}); err != nil {
		t.Fatal(err)
	}
	member.PostJSON(methods, header).AssertNotFound()
	member.PostJSON(methods, save).AssertNotFound()
}

func TestRecordPagesScopeTheRecordAndASecondEditPageSavesOnlyItsOwnFields(t *testing.T) {
	data, err := os.ReadFile("../../conformance/record-pages.json")
	if err != nil {
		t.Fatal(err)
	}
	type projectValues struct{ Name, Owner string }
	var example struct {
		List, Statement, Contact, Details, StatementTitle, StatementText, ContactTitle, DetailsTitle, Locked, LockedOwner string
		ConcurrentName, ConcurrentOwner, Notification                                                                     string
		Missing                                                                                                           []string
		Original, Draft, Saved                                                                                            projectValues
		Denied                                                                                                            int
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	type contactProject struct {
		ID             int64
		OrganizationID int64
		Name, Owner    string
		Organization   *organization `model:"belongs_to"`
	}
	name := func(ctx *filament.Context) (string, error) {
		record, err := ctx.Subject[contactProject]()
		if err != nil || record == nil {
			t.Fatalf("got subject %+v, %v, want the current project", record, err)
		}

		return record.Name, nil
	}
	unlocked := func(ctx *filament.Context) error {
		record, err := name(ctx)

		return cmp.Or(err, auth.Allow(record != example.Locked))
	}
	projects := filament.NewResource[contactProject]().Slug("projects").RecordTitleAttribute("name").
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[contactProject]) *model.Builder[contactProject] {
			return query.Where("id", "!=", 13)
		}).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewTextInput("owner"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Content([]string{"Projects"}),
			"edit":  filament.NewEditRecord("/{record}/edit"),
			"view":  filament.NewViewRecord("/{record}"),
			"contact": filament.NewEditRecord("/{record}/edit/contact").
				Form(filament.NewSchema(forms.NewTextInput("owner"))).
				HeaderActions(actions.NewEditAction()).
				AuthorizeAccess(unlocked),
			"details": filament.NewViewRecord("/{record}/details").AuthorizeAccess(unlocked).
				HeaderActions(actions.NewViewAction()).
				Content(filament.NewSchema(infolists.NewTextEntry("owner"))),
			"statement": filament.NewRecordPage("/{record}/statement").
				AuthorizeAccess(unlocked).
				HeaderActions(actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
					return name(ctx)
				}))).
				Content(filament.NewSchema(schemas.NewText(func(ctx *filament.Context) (string, error) {
					record, err := name(ctx)

					return "Statement for " + record, err
				}))),
		})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
	client := newClient(t, panel)
	ctx := client.Context()
	tenants := seedTenants(t, client)
	for _, values := range tenants.Projects {
		if err := db.Table("contact_projects").Insert(ctx, db.Values{"id": values["id"], "organization_id": values["organization_id"], "name": "", "owner": ""}); err != nil {
			t.Fatal(err)
		}
	}
	update := func(values db.Values) {
		t.Helper()
		if _, err := db.Table("contact_projects").WhereEq("id", 11).Update(ctx, values); err != nil {
			t.Fatal(err)
		}
	}
	update(db.Values{"name": example.Original.Name, "owner": example.Original.Owner})
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})

	north := &organization{ID: 1, Slug: "north"}
	for _, test := range []struct {
		page, want string
		record     any
	}{{"statement", example.Statement, 11}, {"contact", example.Contact, &contactProject{ID: 11}}} {
		got, err := projects.URL().Page(test.page).Record(test.record).Tenant(north).Absolute(false).Build(ctx)
		if err != nil || got != test.want {
			t.Fatalf("got %q, %v, want %q", got, err, test.want)
		}
	}
	for _, path := range example.Missing {
		member.GetJSON(path).AssertNotFound()
	}

	statement := member.Get(example.Statement).AssertOK().AssertProp("page.title", example.StatementTitle).
		AssertProp("page.breadcrumbs.0.url", example.List).AssertProp("page.breadcrumbs.1.label", example.Original.Name).
		AssertProp("page.breadcrumbs.2.label", example.StatementTitle).AssertProp("page.schema.0.props.content", example.StatementText)
	member.Get(example.Details).AssertOK().AssertProp("page.title", example.DetailsTitle).
		AssertProp("page.headerActions.0.props.surface", "modal").
		AssertPropCount("page.schema", 1).AssertProp("page.schema.0.props.state", example.Original.Owner)
	statementMethods := statement.Prop[string]("page.methodsUrl")
	inspect := call("headerActions.inspect", "action", nil, nil)
	member.PostJSON(statementMethods, inspect).AssertOK().AssertJSONPath("result", example.Original.Name)

	contact := member.Get(example.Contact).AssertOK().AssertProp("page.title", example.ContactTitle).
		AssertProp("page.headerActions.0.props.surface", "modal").
		AssertProp("page.schema.0.props.state", map[string]any{"owner": example.Original.Owner})
	contactMethods := contact.Prop[string]("page.methodsUrl")
	save := call("edit", "submit", nil, map[string]any{"name": example.Draft.Name, "owner": example.Draft.Owner})
	save["editBaseline"] = contact.Prop[string]("page.schema.0.props.editBaseline")

	update(db.Values{"owner": example.ConcurrentOwner})
	member.PostJSON(contactMethods, save).AssertOK().AssertJSONPath("conflict.fields.0.saved", example.ConcurrentOwner)

	update(db.Values{"owner": example.Original.Owner})
	save["editBaseline"] = member.Get(example.Contact).AssertOK().Prop[string]("page.schema.0.props.editBaseline")
	update(db.Values{"name": example.ConcurrentName})
	member.PostJSON(contactMethods, save).AssertOK().AssertJSONPath("notifications.0.title", example.Notification)
	client.AssertDatabaseHas("contact_projects", db.Values{"id": 11, "name": example.ConcurrentName, "owner": example.Saved.Owner})

	update(db.Values{"name": example.Locked})
	member.GetJSON(example.Statement).AssertStatus(example.Denied)
	member.PostJSON(statementMethods, inspect).AssertStatus(example.Denied)
	member.GetJSON(example.Contact).AssertStatus(example.Denied)
	member.GetJSON(example.Details).AssertStatus(example.Denied)
	save["state"] = map[string]any{"name": example.Draft.Name, "owner": example.LockedOwner}
	member.PostJSON(contactMethods, save).AssertStatus(example.Denied)
	client.AssertDatabaseHas("contact_projects", db.Values{"id": 11, "owner": example.Saved.Owner})

	update(db.Values{"organization_id": 2})
	member.PostJSON(statementMethods, inspect).AssertNotFound()
	member.PostJSON(contactMethods, save).AssertNotFound()
}

func TestRecordSubNavigationLinksTheRecordsAccessiblePagesOnEachRequest(t *testing.T) {
	data, err := os.ReadFile("../../conformance/record-sub-navigation.json")
	if err != nil {
		t.Fatal(err)
	}
	var example struct {
		View, Contact, ViewPosition, ContactPosition, Locked, Solo string
		Original                                                   struct{ Name, Owner string }
		Entries                                                    []map[string]any
		LockedLabels                                               []string
	}
	if err := json.Unmarshal(data, &example); err != nil {
		t.Fatal(err)
	}
	type subNavigationProject struct {
		ID             int64
		OrganizationID int64
		Name, Owner    string
		Organization   *organization `model:"belongs_to"`
	}
	current := func(ctx *filament.Context) (*subNavigationProject, error) {
		record, err := ctx.Subject[subNavigationProject]()
		if err != nil || record == nil {
			t.Fatalf("got subject %+v, %v, want the current project", record, err)
		}

		return record, nil
	}
	hidden := func(ctx *filament.Context) error {
		record, err := current(ctx)

		return cmp.Or(err, auth.Allow(record.Name != example.Locked && record.Name != example.Solo))
	}
	projects := filament.NewResource[subNavigationProject]().Slug("projects").RecordTitleAttribute("name").
		Form(filament.NewSchema(forms.NewTextInput("name"), forms.NewTextInput("owner"))).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Content([]string{"Projects"}),
			"view":  filament.NewViewRecord("/{record}").Content([]string{"Overview"}),
			"edit": filament.NewEditRecord("/{record}/edit").RegisterNavigation(func(ctx *filament.Context) (bool, error) {
				record, err := current(ctx)

				return record.Name != example.Solo, err
			}),
			"contact": filament.NewEditRecord("/{record}/edit/contact").
				Form(filament.NewSchema(forms.NewTextInput("owner"))).
				NavigationLabel("Contact").
				NavigationIcon(filament.HeroiconOutlinedPhone).
				NavigationSort(1).
				SubNavigationPosition(filament.SubNavigationPositionTop).
				AuthorizeAccess(hidden),
			"statement": filament.NewRecordPage("/{record}/statement").
				NavigationBadge(func(ctx *filament.Context) (string, error) {
					record, err := current(ctx)

					return record.Owner, err
				}).
				AuthorizeAccess(hidden),
		}).
		RecordSubNavigation(func(_ *filament.Context, record *subNavigationProject) ([]any, error) {
			if record.Name == example.Solo {
				return []any{"view", "edit", "statement", "contact"}, nil
			}

			return []any{
				"view",
				"edit",
				"statement",
				filament.NewNavigationItem("Website").URL("https://example.com/" + strings.ToLower(record.Name)),
				"contact",
			}, nil
		}).
		SubNavigationPosition(filament.SubNavigationPositionEnd)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects)
	client := newClient(t, panel)
	ctx := client.Context()
	if err := schema.Create(ctx, "sub_navigation_projects", func(table *schema.Blueprint) {
		table.Temporary()
		table.ID()
		table.Integer("organization_id")
		table.String("name")
		table.String("owner")
	}); err != nil {
		t.Fatal(err)
	}
	for _, values := range seedTenants(t, client).Projects {
		if err := db.Table("sub_navigation_projects").Insert(ctx, db.Values{"id": values["id"], "organization_id": values["organization_id"], "name": "", "owner": ""}); err != nil {
			t.Fatal(err)
		}
	}
	update := func(values db.Values) {
		t.Helper()
		if _, err := db.Table("sub_navigation_projects").WhereEq("id", 11).Update(ctx, values); err != nil {
			t.Fatal(err)
		}
	}
	update(db.Values{"name": example.Original.Name, "owner": example.Original.Owner})
	member := client.ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	active := func(items []map[string]any) []bool {
		flags := make([]bool, len(items))
		for index, item := range items {
			flags[index], _ = item["active"].(bool)
		}

		return flags
	}

	view := member.Get(example.View).AssertOK().AssertProp("page.subNavigationPosition", example.ViewPosition).
		AssertPropCount("page.subNavigation", 1).Prop[[]map[string]any]("page.subNavigation.0.items")
	entries := make([]map[string]any, len(view))
	for index, item := range view {
		entries[index] = map[string]any{}
		for _, key := range []string{"label", "url", "icon", "badge"} {
			if value, ok := item[key]; ok {
				entries[index][key] = value
			}
		}
	}
	if diff := gocmp.Diff(example.Entries, entries); diff != "" {
		t.Fatalf("sub-navigation entries (-want +got):\n%s", diff)
	}
	if diff := gocmp.Diff([]bool{true, false, false, false, false}, active(view)); diff != "" {
		t.Fatalf("active view entries (-want +got):\n%s", diff)
	}

	contact := member.Get(example.Contact).AssertOK().AssertProp("page.subNavigationPosition", example.ContactPosition).
		Prop[[]map[string]any]("page.subNavigation.0.items")
	if diff := gocmp.Diff([]bool{false, false, false, false, true}, active(contact)); diff != "" {
		t.Fatalf("active contact entries (-want +got):\n%s", diff)
	}

	update(db.Values{"name": example.Locked})
	var labels []string
	for _, item := range member.Get(example.View).AssertOK().Prop[[]map[string]any]("page.subNavigation.0.items") {
		labels = append(labels, item["label"].(string))
	}
	if diff := gocmp.Diff(example.LockedLabels, labels); diff != "" {
		t.Fatalf("locked entries (-want +got):\n%s", diff)
	}

	update(db.Values{"name": example.Solo})
	member.Get(example.View).AssertOK().AssertPropMissing("page.subNavigation").AssertPropMissing("page.subNavigationPosition")
}

func TestRecordSubNavigationGroupsFollowThePanelsCollapsibleGroups(t *testing.T) {
	projects := filament.NewResource[project]().
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Content([]string{"Projects"}),
			"view":  filament.NewViewRecord("/{record}").Content([]string{"Overview"}),
			"edit":  filament.NewEditRecord("/{record}/edit").NavigationGroup("Settings"),
		}).
		RecordSubNavigation("view", "edit")
	client := newClient(t, filament.NewPanel("app").CollapsibleNavigationGroups(false).Resources(projects))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	client.ActingAs(&projectUser{ID: 7}).Get("/app/projects/1/edit").AssertOK().
		AssertPropMissing("page.subNavigation.0.collapsible").
		AssertProp("page.subNavigation.1.label", "Settings").
		AssertProp("page.subNavigation.1.collapsible", false)
}

func TestEditPageUsesTheRegisteredFormInCustomContentWithoutExposingRestrictedTitles(t *testing.T) {
	projects := filament.NewResource[project]().RecordTitleAttribute("status").
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("status").Readable(false)}).
		Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewEditAction().SuccessRedirectURL("/done").WithoutSuccessNotificationTitle().
			MutateDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
				data["name"] = strings.ToUpper(data["name"].(string))
				return data, nil
			}))
	form, err := projects.GetEditFormContentComponent()
	if err != nil {
		t.Fatal(err)
	}
	projects.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/").Content([]string{"Projects"}).AuthorizeAccess(auth.DenyAsNotFound()),
		"edit":  filament.NewEditRecord("/{record}/edit").Content(filament.NewSchema(schemas.NewText("Projects"), form)),
	})
	client := newClient(t, filament.NewPanel("app").Resources(projects))
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas", Status: "Secret"}); err != nil {
		t.Fatal(err)
	}
	const path = "/app/projects/1/edit"
	client.GetJSON(path).AssertUnauthorized()
	client.PostJSON(path, call("edit", "submit", nil, nil)).AssertUnauthorized()
	user := client.ActingAs(&projectUser{ID: 7})
	page := user.Get(path).AssertOK().AssertProp("page.title", "Edit Project").AssertPropMissing("page.breadcrumbs.0.url").
		AssertProp("page.schema.1.schema.1.schema.0.hidden", true).AssertProp("page.schema.1.props.state.name", "Atlas")
	save := call("edit", "submit", nil, map[string]any{"name": "Beacon"})
	save["editBaseline"] = page.Prop[string]("page.schema.1.props.editBaseline")
	user.PostJSON(path, save).AssertOK().AssertJSONPath("actionSuccess.redirectUrl", "/done").AssertJSONMissingPath("notifications")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "BEACON", "status": "Secret"})
}

func TestEditPageDoesNotRefillAfterSavingRemovesAccess(t *testing.T) {
	for _, test := range []struct {
		policy, name, redirect string
		denyIndex              bool
	}{
		{"update denied", "Locked", "", false},
		{"outside query", "Excluded", "", false},
		{"custom redirect", "Locked", "/done", false},
		{"index denied", "Locked", "", true},
	} {
		t.Run(test.policy, func(t *testing.T) {
			edit := actions.NewEditAction()
			if test.redirect != "" {
				edit.SuccessRedirectURL(test.redirect)
			}
			projects := filament.NewResource[project]().
				ModifyQueryUsing(func(_ context.Context, query *model.Builder[project]) *model.Builder[project] {
					return query.Where("name", "!=", "Excluded")
				}).
				AuthorizeEditUsing(func(_ context.Context, record *project) error { return auth.Allow(record.Name != "Locked") }).
				Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(edit).
				Pages(map[string]*filament.Page{
					"index": filament.NewListRecords("/").Content([]string{"Projects"}).AuthorizeAccess(func(ctx *filament.Context) error {
						return auth.Allow(!test.denyIndex && ctx.Request().PathValue("record") == "")
					}),
					"edit": filament.NewEditRecord("/{record}/edit"),
				})
			client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
			if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
				t.Fatal(err)
			}
			page := client.Get("/app/projects/1/edit").AssertOK()
			save := call("edit", "submit", nil, map[string]any{"name": test.name})
			save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
			response := client.PostJSON(page.Prop[string]("page.methodsUrl"), save).AssertOK()
			client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": test.name})
			if test.denyIndex {
				response.AssertJSONPath("savedWithoutReload", true).AssertJSONMissingPath("submitted").AssertJSONMissingPath("actionSuccess")

				return
			}
			redirect := test.redirect
			if redirect == "" {
				redirect = page.Request.Root() + "/app/projects"
			}
			response.AssertJSONPath("actionSuccess.redirectUrl", redirect).AssertJSONPath("notifications.0.title", "Saved").
				AssertJSONCount("submitted.state", 0).AssertJSONCount("submitted.schema", 0).AssertJSONMissingPath("submitted.editBaseline")
		})
	}
}

func TestEditPageRechecksTheActionOnTheLockedRecordBeforeComparingDrafts(t *testing.T) {
	lockAfterBinding := false
	edit := actions.NewEditAction().AuthorizeUsing(func(ctx *filament.Context) error {
		record, err := ctx.Subject[project]()
		if err != nil {
			return err
		}
		if lockAfterBinding {
			lockAfterBinding = false
			if _, err := db.Table("projects").WhereEq("id", record.ID).Update(ctx, db.Values{"name": "Locked"}); err != nil {
				return err
			}
		}

		return auth.Allow(record.Name != "Locked")
	})
	projects := filament.NewResource[project]().Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(edit).
		Pages(map[string]*filament.Page{"edit": filament.NewEditRecord("/{record}/edit")})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
	if err := model.Create(client.Context(), &project{ID: 1, Name: "Atlas"}); err != nil {
		t.Fatal(err)
	}
	page := client.Get("/app/projects/1/edit").AssertOK()
	save := call("edit", "submit", nil, map[string]any{"name": "Beacon"})
	save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	lockAfterBinding = true
	client.PostJSON(page.Prop[string]("page.methodsUrl"), save).AssertForbidden().AssertJSONMissingPath("conflict")
	client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": "Locked"})
}

func TestEditPageFollowsTheSavedRouteKeyUnlessSavingOnlyASection(t *testing.T) {
	for _, test := range []struct {
		name, next, destination string
		section                 bool
	}{
		{"same URL with query", "atlas", "", false},
		{"rename", "beacon", "/app/projects/beacon/edit", false},
		{"custom redirect", "custom", "/done", false},
		{"denied after rename", "private", "/app/projects", false},
		{"section rename", "beacon", "", true},
		{"section loses access", "private", "", true},
	} {
		t.Run(test.name, func(t *testing.T) {
			edit := actions.NewEditAction()
			if test.destination == "/done" {
				edit.SuccessRedirectURL("/done")
			}
			projects := filament.NewResource[namedProject]().Slug("projects").Form(filament.NewSchema(
				schemas.NewSection("Details").Key("details").Schema(filament.NewSchema(forms.NewTextInput("name"))).
					Footer([]filament.Component{actions.NewAction("save").SaveFormComponentOnly("details")}),
				forms.NewTextInput("status"),
			)).Actions(edit).Pages(map[string]*filament.Page{
				"index": filament.NewListRecords("/").Content([]string{"Projects"}),
				"edit": filament.NewEditRecord("/{record}/edit").AuthorizeAccess(func(ctx *filament.Context) error {
					key := ctx.Request().PathValue("record")

					return auth.Allow((key != "atlas" && key != "private") || ctx.Request().URL.Query().Get("mode") == "manage")
				}),
			})
			client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7})
			if err := model.Create(client.Context(), &namedProject{ID: 1, Name: "atlas", Status: "Original"}); err != nil {
				t.Fatal(err)
			}
			const path = "/app/projects/atlas/edit?mode=manage"
			page := client.Get(path).AssertOK()
			state := map[string]any{"name": test.next, "status": "Draft"}
			save := call("edit", "submit", nil, state)
			if test.section {
				save = call("edit.details.footer.save", "action", nil, state)
			}
			save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
			response := client.PostJSON(page.Prop[string]("page.methodsUrl"), save).AssertOK()
			if test.section {
				response.AssertExactJSON(map[string]any{"result": nil, "savedWithoutReload": true})
				client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": test.next, "status": "Original"})

				return
			}
			if test.destination == "" {
				response.AssertJSONMissingPath("actionSuccess.redirectUrl").AssertJSONPath("submitted.state.status", "Draft")

				return
			}
			response.AssertJSONCount("submitted.state", 0).AssertJSONCount("submitted.schema", 0)
			if test.destination == "/done" {
				response.AssertJSONPath("actionSuccess.redirectUrl", test.destination)

				return
			}
			response.AssertJSONPath("actionSuccess.redirectUrl", page.Request.Root()+test.destination)
			client.GetJSON(path).AssertNotFound()
			if test.next == "private" {
				return
			}
			page = client.Get(test.destination).AssertOK().AssertProp("page.schema.0.props.state.name", test.next)
			save = call("edit", "submit", nil, map[string]any{"name": test.next, "status": "Saved again"})
			save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
			client.PostJSON(page.Prop[string]("page.methodsUrl"), save).AssertOK().AssertJSONMissingPath("actionSuccess.redirectUrl").
				AssertJSONPath("submitted.state.status", "Saved again")
			client.AssertDatabaseHas("projects", db.Values{"id": 1, "name": test.next, "status": "Saved again"})
		})
	}
}

func TestEditPageUsesThePersistedRouteKeyAndViewerHeadersAfterCreateAndEditHooks(t *testing.T) {
	rename := func(ctx *filament.Context) error {
		record, err := ctx.Subject[namedProject]()
		if err != nil {
			return err
		}
		_, err = db.Table("projects").WhereEq("id", record.ID).Update(ctx, db.Values{"name": strings.ToLower(record.Name)})

		return err
	}
	projects := filament.NewResource[namedProject]().Slug("projects").Form(filament.NewSchema(forms.NewTextInput("name"))).
		Actions(actions.NewCreateAction().After(rename), actions.NewEditAction().After(rename)).
		Pages(map[string]*filament.Page{
			"create": filament.NewCreateRecord("/new"),
			"edit": filament.NewEditRecord("/{record}/edit").AuthorizeAccess(func(ctx *filament.Context) error {
				request := ctx.Request()

				return auth.Allow(request.Header.Get("X-Gateway") == "verified" && request.URL.RawQuery == "" &&
					(request.Method != "GET" || request.ContentLength == 0 && request.Header.Get("Content-Type") == ""))
			}),
		})
	client := newClient(t, filament.NewPanel("app").Resources(projects)).ActingAs(&projectUser{ID: 7}).WithHeader("X-Gateway", "verified")
	page := client.Get("/app/projects/new?source=list").AssertOK()
	create := call("create", "submit", map[string]any{"requestId": "first"}, map[string]any{"name": "Atlas"})
	client.PostJSON(page.Prop[string]("page.methodsUrl"), create).AssertOK().AssertJSONPath("actionSuccess.redirectUrl", page.Request.Root()+"/app/projects/atlas/edit")
	page = client.Get("/app/projects/atlas/edit").AssertOK()
	save := call("edit", "submit", nil, map[string]any{"name": "Beacon"})
	save["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	client.PostJSON(page.Prop[string]("page.methodsUrl"), save).AssertOK().AssertJSONPath("actionSuccess.redirectUrl", page.Request.Root()+"/app/projects/beacon/edit")
	client.Get("/app/projects/beacon/edit").AssertOK().AssertProp("page.schema.0.props.state.name", "beacon")
}

func TestEditPageRequiresARecordPathAndRejectsAnIncompatibleRegisteredActionEvenWithCustomContent(t *testing.T) {
	for _, test := range []struct{ path, want string }{{"/edit", "{record}"}, {"/{record}/edit", "NewEditAction"}} {
		projects := filament.NewResource[project]().Actions(actions.NewAction("edit")).Pages(map[string]*filament.Page{
			"edit": filament.NewEditRecord(test.path).Content([]string{"Custom editor"}),
		})
		if err := startupError(filament.NewPanel("app").Resources(projects)); err == nil || !strings.Contains(err.Error(), test.want) {
			t.Fatalf("got %v, want error containing %q", err, test.want)
		}
	}
}
