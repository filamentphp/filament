package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"slices"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/actions/exports"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/validation"
	"go.laravel.com/validation/rule"
	"go.laravel.com/webtest"
)

type relationProject struct {
	ID          int64
	Name        string
	Tasks       []relationTask       `model:"has_many,foreign_key=project_id"`
	Links       []relationTask       `model:"belongs_to_many,table=relation_links,parent_column=project_id,related_column=task_id"`
	Assignments []relationAssignment `model:"belongs_to_many,table=relation_links,parent_column=project_id,related_column=task_id"`
}

type RelationTask = relationTask

type relationAssignment struct {
	RelationTask
	Join struct {
		ID   int64
		Role *string
	} `model:"join"`
}

type assignmentRole struct{}

func (assignmentRole) Attribute() *filament.Attribute {
	return filament.NewAttribute("role").Rules([]validation.Rule{rule.Required, rule.String}).
		Options([]filament.SelectOption{filament.NewSelectOption("manager", "Manager"), filament.NewSelectOption("contributor", "Contributor")}).
		AuthorizeView(func(ctx *filament.Context) error {
			project, err := ctx.Subject[relationProject]()
			if err != nil {
				return err
			}

			return auth.Allow(project != nil && project.ID == 1)
		})
}

type relationTask struct {
	ID, ProjectID int64
	Name          string
	Approved      bool
}

var relationManagerMigration = db.Migration{Name: "2026_12_30_000001_create_relation_managers", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "relation_projects", func(table *schema.Blueprint) {
		table.ID()
		table.String("name")
	}); err != nil {
		return err
	}
	if err := schema.Create(ctx, "relation_tasks", func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("project_id")
		table.String("name")
		table.Boolean("approved").Default(false)
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "relation_links", func(table *schema.Blueprint) {
		table.ID()
		table.BigInteger("project_id")
		table.BigInteger("task_id")
		table.String("role").Nullable()
	})
}}

type relationCases struct {
	Projects, Tasks, Links                             []db.Values
	VisibleKeys, DescendingLinks                       []string
	Roles                                              map[string]string
	ViewTab, ArabicViewTab, PageTitle, ArabicPageTitle string
	Denied                                             int
}

func relationClient(t *testing.T, panel *filament.Panel) (*laraveltest.Client, relationCases) {
	t.Helper()
	data, err := os.ReadFile("../../conformance/relation-managers.json")
	if err != nil {
		t.Fatal(err)
	}
	var fixture relationCases
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatal(err)
	}
	client := newClient(t, panel).ActingAs(&projectUser{ID: 1})
	for table, rows := range map[string][]db.Values{"relation_projects": fixture.Projects, "relation_tasks": fixture.Tasks, "relation_links": fixture.Links} {
		if err := db.Table(table).Insert(client.Context(), rows...); err != nil {
			t.Fatal(err)
		}
	}

	return client, fixture
}

func relationResources() (*filament.Resource[relationProject], *filament.Resource[relationTask]) {
	projects := filament.NewResource[relationProject]().Slug("projects").RecordTitleAttribute("name").
		Infolist(filament.NewSchema(infolists.NewTextEntry("name")))
	change := actions.NewAction("change").Action(filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (int64, error) {
		task, err := ctx.Subject[relationTask]()
		if err != nil {
			return 0, err
		}

		return task.ID, nil
	}))
	inspect := actions.NewAction("inspect").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		task, err := ctx.Subject[relationTask]()
		if err != nil {
			return "", err
		}

		return task.Name, nil
	}))
	tasks := filament.NewResource[relationTask]().Slug("tasks").PluralModelLabel("tasks").
		AuthorizeRecordUsing(func(_ context.Context, task *relationTask) error { return auth.Allow(task.Name != "Private") }).
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[relationTask]) *model.Builder[relationTask] {
			return query.WhereNe("name", "Excluded")
		}).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true), tables.NewTextColumn("project_id").Toggleable(true)).
			Filters([]filament.ListFilter{filters.NewTextFilter("name")}).PersistFiltersInSession(true).
			RecordActions(change, inspect))

	return projects, tasks
}

func relationAction(component, key, action string) map[string]any {
	request := call(fmt.Sprintf("%s.recordActions-%x.%s", component, key, action), "action", nil, nil)
	request["table"] = map[string]any{"component": component, "key": key}

	return request
}

func TestRelationManagersLoadOnlyAuthorizedGroupsAndRecheckBothResources(t *testing.T) {
	projects, tasks := relationResources()
	reads := 0
	work := filament.NewRelationManager[relationProject, relationTask]("tasks").RelatedResource(tasks).
		Table(func(table *tables.Table) *tables.Table {
			return table.ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[relationTask]) *model.Builder[relationTask] {
				reads++
				owner, err := ctx.Subject[relationProject]()
				if err != nil || owner.Name != "Atlas" {
					t.Fatalf("got owner %v, %v, want Atlas", owner, err)
				}

				return query.WhereEq("name", "Review").OrWhereEq("name", "Release")
			})
		})
	badge := func(tab *filament.Tab) *filament.Tab {
		return tab.Badge(func(ctx *filament.Context) (string, error) {
			owner, err := ctx.Subject[relationProject]()
			if err != nil {
				return "", err
			}

			return owner.Name, nil
		}).BadgeColor(filament.ColorSuccess).LazyLoadedBadge(true)
	}
	projects.Relations(
		filament.NewRelationGroup("Work", work).Key("work").Tab(badge),
		filament.NewRelationGroup("Empty", filament.NewRelationManager[relationProject, relationTask]("links").Visible(false)).
			Tab(func(tab *filament.Tab) *filament.Tab {
				return tab.Badge(func(*filament.Context) (int, error) { t.Fatal("loaded a hidden badge"); return 0, nil })
			}),
		filament.NewRelationManager[relationProject, relationTask]("links").Key("7").RelatedResource(tasks).Title("Links").Tab(badge),
	).Pages(map[string]*filament.Page{
		"view":  filament.NewViewRecord("/{record}").CombinedRelationManagerTabsWithContent(true).RelationManagerTabsInQueryString("tab", true),
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("tasks").RelatedResource(tasks),
	})
	client, fixture := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1"
	const group = "relationManagerTabs.work.relation-work-0"
	client.Get(path).AssertOK().AssertProp("page.schema.0.schema.0.props.label", fixture.ViewTab).
		AssertProp("page.schema.0.props.tabQueryStringKey", "tab").AssertProp("page.schema.0.props.tabQueryStringHistory", true).
		AssertProp("page.schema.0.schema.1.props.lazyLoadedBadge", true).AssertPropMissing("page.schema.0.schema.1.props.badge").
		AssertProp("page.schema.0.schema.2.props.lazyLoadedBadge", true).AssertPropMissing("page.schema.0.schema.2.props.badge").
		AssertProp("page.schema.0.schema.2.key", "relationManagerTabs.7").AssertPropMissing("page.schema.0.schema.3").AssertDontSee("Review")
	for _, tab := range []string{"relationManagerTabs.work", "relationManagerTabs.7"} {
		client.PostJSON(path, call(tab, "getBadge", nil, nil)).AssertOK().AssertJSONPath("result.props.badge", "Atlas")
	}
	client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") }).Get(path).AssertOK().AssertProp("page.schema.0.schema.0.props.label", fixture.ArabicViewTab)
	if reads != 0 {
		t.Fatalf("got %d table reads before loading", reads)
	}
	load := call(group, "filament:load", nil, nil)
	load["form"] = ""
	client.PostJSON(path, load).AssertOK().AssertJSONPath("result.schema.0.props.total", 1).AssertSee("Review").AssertSee("inspect").AssertDontSee("change").AssertDontSee("Release")
	client.PostJSON(path, relationAction(group+".tasks", "11", "inspect")).AssertOK().AssertJSONPath("result", "Review")
	client.PostJSON(path, relationAction(group+".tasks", "11", "change")).AssertNotFound()
	client.PostJSON(path, relationAction(group+".tasks", "12", "inspect")).AssertNotFound()
	if _, err := db.Table("relation_tasks").WhereEq("id", 11).Update(client.Context(), db.Values{"project_id": 2}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(path, relationAction(group+".tasks", "11", "inspect")).AssertNotFound()
	tasks.AuthorizeResourceUsing(func(context.Context) error { return auth.Allow(false) })
	client.PostJSON(path, load).AssertNotFound()
	client.PostJSON(path, call("relationManagerTabs.work", "getBadge", nil, nil)).AssertNotFound()
	client.Get(path + "/tasks").AssertForbidden()
	tasks.AuthorizeResourceUsing(func(context.Context) error { return nil })
	projects.AuthorizeRecordUsing(func(context.Context, *relationProject) error { return auth.Allow(false) })
	client.PostJSON(path, load).AssertStatus(fixture.Denied)
	client.Get(path + "/tasks").AssertNotFound()
}

func TestRelationManagersUseTheRelatedResourcesTenantScopeOrTheStandaloneModelDefault(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("id"))
	var matches []int64
	sponsoredTable := tables.NewTable().Columns(tables.NewTextColumn("id")).
		ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			keys, err := query.Pluck[int64](ctx, "id")
			if err != nil {
				t.Fatal(err)
			}
			matches = keys

			return query.OrWhereEq("id", 13)
		})
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Table(table)
	sponsored := filament.NewResource[tenantProject]().Slug("sponsored").TenantOwnershipRelationshipName("Sponsor").Table(sponsoredTable)
	organizations := filament.NewResource[organization]().Slug("organizations").ScopeToTenant(false).
		Infolist(filament.NewSchema(infolists.NewTextEntry("slug"))).
		Relations(filament.NewRelationGroup("Projects",
			filament.NewRelationManager[organization, tenantProject]("projects").RelatedResource(shared).LazyLoaded(false),
			filament.NewRelationManager[organization, tenantProject]("projects").RelatedResource(sponsored).LazyLoaded(false),
			filament.NewRelationManager[organization, tenantProject]("projects").Table(table).LazyLoaded(false),
		)).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(organizations, shared, sponsored)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}

	const catalogue = "page.schema.1.schema.0.props."
	const sponsor = "page.schema.2.schema.0.props."
	const standalone = "page.schema.3.schema.0.props."
	client.Get("/app/south/organizations/1").AssertOK().
		AssertProp(catalogue+"total", 2).AssertProp(catalogue+"records.0.key", "11").AssertProp(catalogue+"records.1.key", "13").
		AssertProp(sponsor+"total", 1).AssertProp(sponsor+"records.0.key", "11").
		AssertProp(standalone+"total", 0)
	assertJSONEqual(t, matches, []int64{11})
	client.Get("/app/north/organizations/1").AssertOK().
		AssertProp(catalogue+"total", 2).AssertProp(sponsor+"total", 0).
		AssertProp(standalone+"total", 2).AssertProp(standalone+"records.0.key", "11").AssertProp(standalone+"records.1.key", "13")
	if len(matches) != 0 {
		t.Fatalf("got sponsored projects %v in the modifier, want none", matches)
	}
}

func TestRelationManagersCustomizeAndResetTheLazyLoadingPlaceholder(t *testing.T) {
	projects, tasks := relationResources()
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").RelatedResource(tasks).
		LoadingPlaceholder(filament.HTMLString("<span>Tasks</span>"))
	projects.Relations(manager).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1"
	const loading = "page.schema.1.lazyLoaded."
	client.Get(path).AssertOK().AssertProp(loading+"placeholder", "<span>Tasks</span>").AssertDontSee("Review")
	manager.LoadingPlaceholder(func(ctx *filament.Context) (*filament.HTMLString, error) {
		project, err := ctx.Subject[relationProject]()
		if err != nil || project == nil || project.ID != 1 {
			return nil, err
		}

		return new(filament.HTMLString("<span>Atlas tasks</span>")), nil
	})
	client.Get(path).AssertOK().AssertProp(loading+"placeholder", "<span>Atlas tasks</span>")
	client.Get("/app/projects/2").AssertOK().AssertPropMissing(loading + "placeholder")
	manager.WithoutLoadingPlaceholder()
	client.Get(path).AssertOK().AssertProp(loading+"target", "schema").AssertPropMissing(loading + "placeholder")
	manager.LazyLoaded(false).LoadingPlaceholder(func(*filament.Context) (filament.HTMLString, error) {
		panic("resolved the placeholder for an eager manager")
	})
	client.Get(path).AssertOK().AssertPropMissing("page.schema.1.lazyLoaded").AssertSee("Review")
}

func TestRelationManagersKeepTheEditFormAndItsRefreshTargetOnTheContentTab(t *testing.T) {
	projects, _ := relationResources()
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").Key("work").LazyLoaded(false).
		Table(tables.NewTable().Columns(tables.NewTextColumn("name")).HeaderActions(
			actions.NewAction("summary").Label(func(ctx *filament.Context) (string, error) {
				if ctx.SubjectType() != nil {
					t.Fatal("table header inherited the owner as its record")
				}

				return "Task summary", nil
			}),
		))
	projects.Form(filament.NewSchema(forms.NewTextInput("name"))).Actions(actions.NewEditAction()).
		Pages(map[string]*filament.Page{
			"edit": filament.NewEditRecord("/{record}/edit").RelationManagers(manager).
				CombinedRelationManagerTabsWithContent(true).ContentTabPosition(filament.ContentTabPositionAfter).
				HeaderActions(actions.NewAction("refresh").RefreshForm("edit")),
		})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects))
	const path = "/app/projects/1/edit"
	const form = "page.schema.0.schema.1.schema.0"
	page := client.Get(path).AssertOK().AssertSee("Task summary").AssertProp(form+".props.state.name", "Atlas")
	page.AssertProp("page.schema.0.props.tabQueryStringKey", "relation").AssertPropMissing("page.schema.0.props.tabQueryStringHistory")
	const key = "edit"
	page.AssertProp(form+".key", key)
	page.AssertProp("page.headerActions.0.props.refreshForm.form", key)
	request := call(key, "submit", nil, map[string]any{"name": "Updated"})
	request["editBaseline"] = page.Prop[string](form + ".props.editBaseline")
	client.PostJSON(path, request).AssertOK().AssertJSONMissingPath("errors")
	client.AssertDatabaseHas("relation_projects", db.Values{"id": 1, "name": "Updated"})
	client.AssertDatabaseHas("relation_tasks", db.Values{"id": 11, "name": "Review"})
}

func TestRelationManagersCanKeepTheSelectedTabOutOfTheURL(t *testing.T) {
	projects, tasks := relationResources()
	projects.Relations(
		filament.NewRelationManager[relationProject, relationTask]("tasks").RelatedResource(tasks),
		filament.NewRelationManager[relationProject, relationTask]("links").RelatedResource(tasks),
	).Pages(map[string]*filament.Page{
		"view": filament.NewViewRecord("/{record}"),
		"other": filament.NewViewRecord("/{record}/other").RelationManagerTabsInQueryString("tab", true).
			WithoutRelationManagerTabsInQueryString(),
	})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	client.Get("/app/projects/1").AssertOK().AssertProp("page.schema.1.props.tabQueryStringKey", "relation").
		AssertPropMissing("page.schema.1.props.tabQueryStringHistory")
	client.Get("/app/projects/1/other").AssertOK().AssertProp("page.schema.1.key", "relationManagerTabs").
		AssertPropMissing("page.schema.1.props.tabQueryStringKey").AssertPropMissing("page.schema.1.props.tabQueryStringHistory")
}

func TestRelationManagersKeepCustomContentTabsWhenAllManagersAreHidden(t *testing.T) {
	projects, _ := relationResources()
	projects.Relations(filament.NewRelationManager[relationProject, relationTask]("tasks").Visible(false)).
		Pages(map[string]*filament.Page{
			"view": filament.NewViewRecord("/{record}").CombinedRelationManagerTabsWithContent(true).
				TabComponents(func(_ *filament.Context, tabs []*filament.Tab) ([]*filament.Tab, error) {
					return append(tabs, filament.NewTab("Summary").Key("summary").Schema([]filament.Component{infolists.NewTextEntry("name")})), nil
				}),
		})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects))
	client.Get("/app/projects/1").AssertOK().AssertProp("page.schema.0.schema.1.props.label", "Summary").AssertPropMissing("page.schema.0.schema.2")
}

func TestRelationManagersCanOverrideReadOnlyModeOnThePanelOrManager(t *testing.T) {
	projects, tasks := relationResources()
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").RelatedResource(tasks).LazyLoaded(false)
	projects.Relations(manager).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	panel := filament.NewPanel("app").Resources(projects, tasks).ReadOnlyRelationManagersOnResourceViewPagesByDefault(func(ctx *filament.Context) (bool, error) {
		project, err := ctx.Subject[relationProject]()
		return project.ID != 1, err
	})
	client, _ := relationClient(t, panel)
	const path = "/app/projects/1"
	client.Get(path).AssertOK().AssertSee("change")
	client.Get("/app/projects/2").AssertOK().AssertDontSee("change")
	manager.ReadOnly(true)
	client.Get(path).AssertOK().AssertDontSee("change")
	manager.ReadOnly(false)
	panel.ReadOnlyRelationManagersOnResourceViewPagesByDefault(true)
	client.Get(path).AssertOK().AssertSee("change")
}

func TestRelationManagersSupplyTheOwnerAndRowToIndependentActions(t *testing.T) {
	for _, host := range []string{"standalone", "resource"} {
		t.Run(host, func(t *testing.T) {
			projects, tasks := relationResources()
			panel := filament.NewPanel("app")
			manager := filament.NewRelationManager[relationProject, relationTask]("tasks").Key("work")
			schema := filament.NewSchema(forms.NewTextInput("name"))
			create := actions.NewCreateAction()
			edit := actions.NewEditAction().Record[relationTask](&relationTask{ID: 12})
			if host == "resource" {
				panel.Resources(tasks.Form(schema))
				manager.RelatedResource(tasks)
			} else {
				create.Schema(schema)
				edit.Schema(schema)
			}
			other := actions.NewCreateAction().Key("other").Schema(schema).Relationship[relationProject]("tasks", &relationProject{ID: 2})
			manager.Table(tables.NewTable().Key("tasks").Columns(tables.NewTextColumn("name")).HeaderActions(create, other).RecordActions(edit))
			projects.Relations(manager).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
			client, _ := relationClient(t, panel.Resources(projects))
			const path = "/app/projects/1"
			const component = "relation-work.tasks"
			open := relationAction(component, "11", "edit")
			open["method"], open["arguments"] = "prepareSurface", map[string]any{"surface": "modal"}
			client.PostJSON(path, open).AssertNotFound()
			manager.ReadOnly(false)
			baseline := editActionBaseline(t, client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state.name", "Review"))
			save := saveEditAction(open["component"].(string), baseline, map[string]any{"name": "Revised"})
			save["table"] = open["table"]
			client.PostJSON(path, save).AssertOK().AssertJSONPath("result.completion.close", true)
			client.AssertDatabaseHas("relation_tasks", db.Values{"id": 11, "name": "Revised", "project_id": 1})
			client.AssertDatabaseHas("relation_tasks", db.Values{"id": 12, "name": "Release", "project_id": 2})
			for action, owner := range map[string]int{"create": 1, "other": 2} {
				submit := call("form", "submit", nil, map[string]any{"name": action, "project_id": 99})
				request := call(component+".headerActions."+action, "applySurface", map[string]any{"surface": "modal", "key": "modal", "request": submit}, nil)
				request["table"] = map[string]any{"component": component}
				client.PostJSON(path, request).AssertOK().AssertJSONPath("result.completion.close", true)
				client.AssertDatabaseHas("relation_tasks", db.Values{"name": action, "project_id": owner})
			}
		})
	}
}

func TestRelationManagersCountScopedLinksInListTabBadges(t *testing.T) {
	projects, tasks := relationResources()
	table := tables.NewTable().Key("links").Columns(tables.NewTextColumn("name")).AllowDuplicates(true).
		ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[relationTask]) *model.Builder[relationTask] {
			return query.WhereNe("name", "Draft")
		}).ListTabs("all", filament.NewListTab("all").Badge(), filament.NewListTab("review").Badge().
		ModifyQueryUsing(func(_ context.Context, query *model.Builder[relationTask]) *model.Builder[relationTask] {
			return query.WhereEq("name", "Review")
		}))
	projects.Pages(map[string]*filament.Page{
		"standalone": filament.NewManageRelatedRecords("/{record}/standalone").Relationship[relationProject, relationTask]("links").Table(table),
		"resource":   filament.NewManageRelatedRecords("/{record}/resource").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).Table(table),
	})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	if err := db.Table("relation_links").Insert(client.Context(),
		db.Values{"id": 33, "project_id": 1, "task_id": 14},
		db.Values{"id": 34, "project_id": 1, "task_id": 15},
	); err != nil {
		t.Fatal(err)
	}
	badges := call("links", "getTabBadges", nil, nil)
	for host, total := range map[string]string{"standalone": "5", "resource": "4"} {
		client.PostJSON("/app/projects/1/"+host, badges).AssertOK().AssertJSONPath("result", map[string]string{"all": total, "review": "3"})
		client.PostJSON("/app/projects/2/"+host, badges).AssertOK().AssertJSONPath("result", map[string]string{"all": "1", "review": "1"})
	}
}

func TestRelationManagersIsolateFiltersAndColumnsByOwnerAndReusePoliciesOnRelatedPages(t *testing.T) {
	projects, tasks := relationResources()
	tasks.Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").Key("tasks").RelatedResource(tasks).LazyLoaded(false).
		Table(func(table *tables.Table) *tables.Table { return table.RecordAction("inspect") })
	projects.Relations(manager).Pages(map[string]*filament.Page{
		"view":  filament.NewViewRecord("/{record}"),
		"other": filament.NewViewRecord("/{record}/other").RelationManagers(),
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("tasks").RelatedResource(tasks),
	})
	client, fixture := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1"
	client.Get(path+"/tasks").AssertOK().AssertProp("page.title", fixture.PageTitle).AssertProp("page.schema.0.props.total", len(fixture.VisibleKeys)).AssertSee("change")
	client.Get(path + "/other").AssertOK().AssertPropMissing("page.schema.1")
	client.PostJSON(path, call("relation-tasks.tasks", "getRecords", map[string]any{
		"filters":       map[string]string{"name": "Review"},
		"columnManager": map[string]any{"reordered": false, "columns": []map[string]any{{"name": "project_id", "visible": false}}},
	}, nil)).AssertOK().AssertJSONPath("result.total", 1).AssertJSONCount("result.columns", 1)
	client.Get("/app/projects/2").AssertOK().AssertSee("Release").AssertDontSee("Review").AssertProp("page.schema.1.schema.0.props.columns.1.name", "project_id")
	client.Get(path).AssertOK().AssertSee("Review").AssertProp("page.schema.1.schema.0.props.total", 1).AssertPropMissing("page.schema.1.schema.0.props.columns.1")
	client.PostJSON(path, call("relation-tasks.tasks", "getRecords", map[string]any{"page": 1}, nil)).AssertOK().AssertJSONPath("result.total", len(fixture.VisibleKeys)).
		AssertJSONPath("result.records.0.recordAction", "relation-tasks.tasks.recordActions-3131.inspect").
		AssertJSONPath("result.records.2.key", "14").AssertJSONPath("result.records.2.cells.0.props.state", "Private").
		AssertJSONMissingPath("result.records.2.recordActions").AssertJSONMissingPath("result.records.2.recordAction")
	client.PostJSON(path, relationAction("relation-tasks.tasks", "14", "inspect")).AssertNotFound()
	client.Get(path).AssertOK().AssertProp("page.schema.1.schema.0.props.total", len(fixture.VisibleKeys))
	arabic := client.WithContext(func(ctx context.Context) context.Context { return lang.WithLocale(ctx, "ar") })
	page := arabic.Get(path+"/tasks").AssertOK().AssertProp("page.title", fixture.ArabicPageTitle)
	for index, key := range fixture.VisibleKeys {
		page.AssertProp(fmt.Sprintf("page.schema.0.props.records.%d.key", index), key)
	}
	page.AssertProp("page.schema.0.props.records.0.hasRecordUrl", true).AssertPropMissing("page.schema.0.props.records.2.hasRecordUrl").
		AssertPropMissing("page.schema.0.props.records.2.recordActions")
	client.PostJSON(path+"/tasks", call("tasks", "openRecord", map[string]any{"key": "11"}, nil)).AssertOK().AssertJSONPath("result", "http://example.com/app/tasks/11")
	client.PostJSON(path+"/tasks", call("tasks", "openRecord", map[string]any{"key": "14"}, nil)).AssertNotFound()
	client.PostJSON(path+"/tasks", relationAction("tasks", "14", "inspect")).AssertNotFound()
	client.PostJSON(path+"/tasks", relationAction("tasks", "14", "change")).AssertNotFound()
	client.PostJSON(path+"/tasks", relationAction("tasks", "15", "inspect")).AssertNotFound()
}

func TestRelationManagersCheckViewOnlyForTheCurrentPageBeforeOfferingCustomURLs(t *testing.T) {
	projects, tasks := relationResources()
	var checked []int64
	tasks.AuthorizeRecordUsing(func(_ context.Context, task *relationTask) error {
		checked = append(checked, task.ID)

		return auth.Allow(task.Name != "Private")
	})
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").Key("work").RelatedResource(tasks).
		Table(func(table *tables.Table) *tables.Table {
			return table.RecordActions().RecordURL("/custom").Paginated(1)
		})
	projects.Relations(manager).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1"
	const component = "relation-work.tasks"
	client.PostJSON(path, call(component, "getRecords", map[string]any{"page": 3}, nil)).AssertOK().
		AssertJSONPath("result.total", 3).AssertJSONPath("result.records.0.key", "14").
		AssertJSONPath("result.hasRecordUrl", false).AssertJSONMissingPath("result.records.0.hasRecordUrl")
	assertJSONEqual(t, checked, []int64{14})
	client.PostJSON(path, call(component, "openRecord", map[string]any{"page": 3, "key": "14"}, nil)).AssertNotFound()
	client.PostJSON(path, call(component, "openRecord", map[string]any{"key": "11"}, nil)).AssertOK().AssertJSONPath("result", "/custom")
}

func TestRelationManagersAuthorizeDuplicateLinksByTheRelatedModelForURLsAndActions(t *testing.T) {
	projects, tasks := relationResources()
	tasks.List(filament.NewRecordList().Only("name", "approved"))
	opened := 0
	projects.Pages(map[string]*filament.Page{
		"links": filament.NewManageRelatedRecords("/{record}/links").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).
			Table(func(table *tables.Table) *tables.Table {
				table.Columns(tables.NewTextColumn("name"), tables.NewCheckboxColumn("approved"))

				return table.AllowDuplicates(true).RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
					opened++

					return fmt.Sprintf("/custom/%d", record.Key), nil
				})
			}),
	})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1/links"
	const records = "page.schema.0.props.records."
	client.Get(path).AssertOK().AssertProp(records+"3.key", "21").AssertProp(records+"3.hasRecordUrl", true)
	tasks.AuthorizeRecordUsing(func(_ context.Context, task *relationTask) error { return auth.Allow(task.ID != 13) })
	page := client.Get(path).AssertOK().AssertProp("page.schema.0.props.total", 5).AssertProp("page.schema.0.props.hasRecordUrl", false).
		AssertProp(records+"0.key", "25").AssertProp(records+"0.hasRecordUrl", true)
	for index, key := range []string{"21", "23"} {
		row := fmt.Sprintf("%s%d.", records, index+3)
		page.AssertProp(row+"key", key).AssertProp(row+"cells.0.props.state", "Draft").
			AssertPropMissing(row + "hasRecordUrl").AssertPropMissing(row + "recordActions")
		client.PostJSON(path, call("tasks", "openRecord", map[string]any{"key": key}, nil)).AssertNotFound()
		client.PostJSON(path, relationAction("tasks", key, "inspect")).AssertNotFound()
		client.PostJSON(path, relationAction("tasks", key, "change")).AssertNotFound()
	}
	client.PostJSON(path, call("tasks", "openRecord", map[string]any{"key": "25"}, nil)).AssertOK().AssertJSONPath("result", "/custom/11")
	client.PostJSON(path, relationAction("tasks", "25", "change")).AssertOK().AssertJSONPath("result", 11)
	client.PostJSON(path, call("tasks", "updateTableColumnState", map[string]any{"key": "31", "column": "approved", "input": true}, nil)).
		AssertOK().AssertJSONPath("result.reload", true).AssertJSONPath("result.record.key", "31")
	client.Get(path).AssertOK().AssertProp(records+"0.key", "25").AssertProp(records+"0.cells.1.props.state", true)
	if opened != 1 {
		t.Fatalf("got %d URL callbacks, want 1", opened)
	}
}

func TestRelationManagersRecheckTheRelationshipAndTableScopeForEachBulkTarget(t *testing.T) {
	for _, restriction := range []string{"detached", "excluded"} {
		t.Run(restriction, func(t *testing.T) {
			projects, tasks := relationResources()
			excluded := int64(0)
			var handled []int64
			archive := actions.NewAction("archive").RecordHandler(func(ctx context.Context, task *relationTask) (int64, error) {
				handled = append(handled, task.ID)
				if task.ID == 11 {
					if restriction == "detached" {
						if _, err := db.Table("relation_links").WhereEq("project_id", 1).WhereEq("task_id", 13).Delete(ctx); err != nil {
							return 0, err
						}
					} else {
						excluded = 13
					}
				}

				return task.ID, nil
			})
			tasks.Actions(archive)
			projects.Pages(map[string]*filament.Page{
				"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).
					Table(func(table *tables.Table) *tables.Table {
						return table.ToolbarActions(actions.NewBulkAction(archive)).DeselectAllRecordsWhenFiltered(false).
							ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[relationTask]) *model.Builder[relationTask] {
								owner, err := ctx.Subject[relationProject]()
								if err != nil || owner == nil || owner.ID != 1 {
									t.Fatalf("got owner %v, %v, want project 1", owner, err)
								}

								return query.WhereNe("id", excluded)
							})
					}),
			})
			client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
			if err := db.Table("relation_links").Insert(client.Context(), db.Values{"id": 33, "project_id": 1, "task_id": 14}); err != nil {
				t.Fatal(err)
			}
			const path = "/app/projects/1/tasks"
			token := client.PostJSON(path, call("tasks", "getRecords", map[string]any{"selectAll": true}, nil)).AssertOK().
				AssertJSONPath("result.total", 3).AssertJSONPath("result.records.2.key", "14").AssertJSONPath("result.records.2.selectable", false).
				AssertJSONPath("result.recordSelection.count", 2).JSON[selectionResponse]().Result.RecordSelection.Token
			request := call("tasks.toolbarActions.archive", "action", nil, nil)
			request["table"] = map[string]any{"component": "tasks", "selection": token}
			client.PostJSON(path, request).AssertOK().AssertJSONPath("result.bulkResults", []filament.BulkActionResult{
				{Key: "11", Status: "completed"}, {Key: "13", Status: "rejected"},
			})
			assertJSONEqual(t, handled, []int64{11})
		})
	}
}

func TestRelationManagersDiscardOnlyInvalidRestoredFilterFormData(t *testing.T) {
	projects, tasks := relationResources()
	limit := 12
	name := filters.NewFilter("task").Form([]filament.Component{
		forms.NewTextInput("name").MaxLength(func(*filament.Context) (int, error) { return limit, nil }),
	}).Query[relationTask](func(_ context.Context, query *model.Builder[relationTask], data map[string]any) *model.Builder[relationTask] {
		return query.WhereEq("name", data["name"])
	})
	projects.Pages(map[string]*filament.Page{
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("tasks").RelatedResource(tasks).
			Table(func(table *tables.Table) *tables.Table { return table.Filters([]filament.ListFilter{name}) }),
	})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1/tasks"
	request := call("tasks", "getRecords", map[string]any{"filters": map[string]any{"task": map[string]any{"name": "Review"}}}, nil)
	client.PostJSON(path, request).AssertOK().AssertJSONPath("result.total", 1)
	client.Get(path).AssertOK().AssertProp("page.schema.0.props.total", 1)
	limit = 3
	client.PostJSON(path, request).AssertUnprocessable().AssertInvalid("arguments.filters.task.name")
	client.Get(path).AssertOK().AssertProp("page.schema.0.props.total", 3)
	limit = 12
	client.Get(path).AssertOK().AssertProp("page.schema.0.props.total", 3)
}

func TestRelationManagersKeepNestedModalWritesOutOfReadOnlyViewPages(t *testing.T) {
	projects, tasks := relationResources()
	writes := 0
	change := actions.NewAction("change").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (int, error) {
		writes++

		return writes, nil
	}))
	inspect := actions.NewAction("inspect").Modal(schemas.NewModal().Schema(filament.NewSchema(schemas.NewText("Details"), change)))
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").Key("work").RelatedResource(tasks).
		Table(func(table *tables.Table) *tables.Table { return table.RecordActions(inspect) })
	projects.Relations(manager).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1"
	request := relationAction("relation-work.tasks", "11", "inspect")
	request["method"] = "prepareSurface"
	request["arguments"] = map[string]any{"surface": "modal"}
	client.PostJSON(path, request).AssertOK().AssertSee("Details").AssertDontSee("change")
	request["arguments"] = map[string]any{"surface": "modal", "key": "modal", "request": call("change", "action", map[string]any{}, map[string]any{})}
	request["method"] = "readSurface"
	client.PostJSON(path, request).AssertNotFound()
	for _, method := range []string{"applySurface", "surface"} {
		request["method"] = method
		client.PostJSON(path, request).AssertForbidden()
	}
	if writes != 0 {
		t.Fatalf("got %d writes, want none", writes)
	}
	manager.ReadOnly(false)
	client.PostJSON(path, request).AssertOK().AssertJSONPath("result.result", 1)
}

func TestRelationManagersLeaveWritingCellActionsOutOfReadOnlyViewPagesWithoutShiftingOthers(t *testing.T) {
	projects, tasks := relationResources()
	rename := actions.NewAction("rename").Action(filament.NewWriteMethod(func(*filament.Context, struct{}) (string, error) {
		return "Renamed", nil
	}))
	peek := actions.NewAction("peek").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (string, error) {
		task, err := ctx.Subject[relationTask]()
		if err != nil {
			return "", err
		}

		return "Peek " + task.Name, nil
	}))
	manager := filament.NewRelationManager[relationProject, relationTask]("tasks").Key("work").RelatedResource(tasks).
		Table(func(table *tables.Table) *tables.Table {
			return table.Columns(tables.NewTextColumn("name").Action(rename), tables.NewTextColumn("project_id").Action(peek))
		})
	projects.Relations(manager).Pages(map[string]*filament.Page{"view": filament.NewViewRecord("/{record}")})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1"
	client.PostJSON(path, call("relation-work.tasks", "getRecords", nil, nil)).AssertOK().
		AssertJSONMissingPath("result.records.0.cellTargets.name").
		AssertJSONPath("result.records.0.cellTargets.project_id.action.key", fmt.Sprintf("relation-work.tasks.recordActions-%x.peek", "11"))
	client.PostJSON(path, relationAction("relation-work.tasks", "11", "peek")).AssertOK().AssertJSONPath("result", "Peek Review")
	client.PostJSON(path, relationAction("relation-work.tasks", "11", "rename")).AssertNotFound()
}

func TestRelationManagersDisableBulkActionsAndReorderingOnlyForLinkKeys(t *testing.T) {
	projects, tasks := relationResources()
	archive := actions.NewAction("archive").RecordHandler(func(_ context.Context, task *relationTask) (int64, error) {
		return task.ID, nil
	})
	tasks.Actions(archive, actions.NewExportBulkAction().Exporter(exportColumns{exports.NewExportColumn("name")}))
	export, err := actions.Lookup(tasks, "exportSelected")
	if err != nil {
		t.Fatal(err)
	}
	configure := func(table *tables.Table) *tables.Table {
		return table.AllowDuplicates(func(ctx *filament.Context) (bool, error) {
			owner, err := ctx.Subject[relationProject]()

			return owner != nil && owner.ID == 1, err
		}).Reorderable("project_id").ToolbarActions(
			actions.NewActionGroup("tools").Actions([]filament.Component{actions.NewBulkAction(archive)}), export,
		)
	}
	projects.Pages(map[string]*filament.Page{
		"links": filament.NewManageRelatedRecords("/{record}/links").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).Table(configure),
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("tasks").RelatedResource(tasks).Table(configure),
	})
	client, _ := relationClient(t, filament.NewPanel("app").CanAccessPanel[projectUser](true).Resources(projects, tasks))
	const path = "/app/projects/1/links"
	client.Get(path).AssertOK().AssertSee("inspect").AssertDontSee("archive").AssertDontSee("exportSelected").
		AssertPropMissing("page.schema.0.props.reorderRecordsTriggerAction").AssertPropMissing("page.schema.0.props.records.0.selectable")
	client.PostJSON(path, relationAction("tasks", "31", "inspect")).AssertOK().AssertJSONPath("result", "Review")
	client.PostJSON(path, call("tasks", "getRecords", map[string]any{"selectAll": true, "reordering": true}, nil)).AssertOK().
		AssertJSONMissingPath("result.recordSelection").AssertJSONMissingPath("result.records.0.selectable").AssertJSONMissingPath("result.reorderToken")
	client.PostJSON(path, call("tasks", "reorderTable", nil, nil)).AssertNotFound()

	for _, normal := range []string{"/app/projects/2/links", "/app/projects/1/tasks"} {
		client.Get(normal).AssertOK().AssertSee("archive").AssertSee("exportSelected").
			AssertProp("page.schema.0.props.reorderRecordsTriggerAction.key", "tasks.reorderRecords").AssertProp("page.schema.0.props.records.0.selectable", true)
	}
	const normal = "/app/projects/2/links"
	token := client.PostJSON(normal, call("tasks", "getRecords", map[string]any{"selectAll": true}, nil)).AssertOK().
		AssertJSONPath("result.recordSelection.count", 1).JSON[selectionResponse]().Result.RecordSelection.Token
	bulk := call("tasks.toolbarActions.tools.archive", "action", nil, nil)
	bulk["table"] = map[string]any{"component": "tasks", "selection": token}
	client.PostJSON(path, bulk).AssertNotFound()
	prepare := call("tasks.toolbarActions.exportSelected", "prepareSurface", map[string]any{"surface": "modal"}, nil)
	prepare["table"] = bulk["table"]
	client.PostJSON(path, prepare).AssertNotFound()
	client.PostJSON(normal, bulk).AssertOK().AssertJSONPath("result.bulkResults.0.status", "completed")
}

func TestRelationManagersSummarizeScopedLinksAndUseRelatedModelsForGroupTitles(t *testing.T) {
	projects, tasks := relationResources()
	group := filament.NewGroup("name").GetTitleFromRecordUsing(func(_ context.Context, record filament.Record) (string, error) {
		return fmt.Sprintf("Task %d", record.Key), nil
	})
	tasks.List(filament.NewRecordList().DefaultGroup(group).DefaultGroupDirection(db.Desc).Summarize("name", filament.NewCount()))
	projects.Pages(map[string]*filament.Page{
		"links": filament.NewManageRelatedRecords("/{record}/links").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).
			Table(func(table *tables.Table) *tables.Table { return table.AllowDuplicates(true).Paginated(2) }),
		"groups": filament.NewManageRelatedRecords("/{record}/groups").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).
			Table(func(table *tables.Table) *tables.Table {
				return table.AllowDuplicates(true).Paginated(1).GroupsOnly(true)
			}),
	})
	client, _ := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
	const path = "/app/projects/1/links"
	const count = ".columns.name.0.state"
	// Review's third link is on the next page, so its group summary belongs there.
	client.PostJSON(path, call("tasks", "getRecords", nil, nil)).AssertOK().AssertJSONPath("result.total", 5).
		AssertJSONPath("result.records.0.group.title", "Task 11").AssertJSONPath("result.records.1.group.title", "Task 11").
		AssertJSONPath("result.summaries.all"+count, "5").AssertJSONPath("result.summaries.page"+count, "2").
		AssertJSONCount("result.groupSummaries", 0)
	client.PostJSON(path, call("tasks", "getRecords", map[string]any{"page": 2}, nil)).AssertOK().
		AssertJSONPath("result.summaries.page"+count, "2").AssertJSONCount("result.groupSummaries", 1).
		AssertJSONPath("result.groupSummaries.0.key", "Review").AssertJSONPath("result.groupSummaries.0"+count, "3")
	client.PostJSON(path, call("tasks", "getRecords", map[string]any{"page": 3}, nil)).AssertOK().
		AssertJSONPath("result.summaries.page"+count, "1").AssertJSONPath("result.groupSummaries.0.key", "Draft").
		AssertJSONPath("result.groupSummaries.0"+count, "2")
	for index, test := range []struct{ heading, count string }{{"Task 11", "3"}, {"Task 13", "2"}} {
		client.PostJSON("/app/projects/1/groups", call("tasks", "getRecords", map[string]any{"page": index + 1}, nil)).AssertOK().
			AssertJSONPath("result.groupsOnly", true).AssertJSONPath("result.total", 2).AssertJSONCount("result.records", 0).
			AssertJSONPath("result.summaries.all"+count, "5").AssertJSONPath("result.groupSummaries.0.heading", test.heading).
			AssertJSONPath("result.groupSummaries.0"+count, test.count)
	}
}

func TestRelationManagersPageThroughTiedLinksOnceInEitherDirection(t *testing.T) {
	for _, mode := range []filament.PaginationMode{filament.PaginationModeDefault, filament.PaginationModeSimple, filament.PaginationModeCursor} {
		t.Run(string(mode), func(t *testing.T) {
			projects, tasks := relationResources()
			tasks.List(filament.NewRecordList().Summarize("name", filament.NewCount()))
			projects.Pages(map[string]*filament.Page{
				"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("links").RelatedResource(tasks).
					Table(func(table *tables.Table) *tables.Table {
						return table.AllowDuplicates(true).PaginationMode(mode).Paginated(2)
					}),
			})
			client, fixture := relationClient(t, filament.NewPanel("app").Resources(projects, tasks))
			const path = "/app/projects/1/tasks"
			client.PostJSON(path, call("tasks", "getRecord", map[string]any{
				"linked": true, "key": "23", "sort": "name", "direction": "desc", "perPage": 2,
			}, nil)).AssertOK().AssertJSONPath("result.record.key", "23").AssertJSONPath("result.record.cells.0.props.state", "Draft")
			for _, link := range []string{"31", "27"} {
				request := relationAction("tasks", link, "inspect")
				request["table"] = holding(request["table"].(map[string]any), map[string]any{"sort": "name", "direction": "desc", "perPage": 2})
				if link == "31" {
					client.PostJSON(path, request).AssertOK().AssertJSONPath("result", "Review")
				} else {
					client.PostJSON(path, request).AssertNotFound()
				}
			}
			for _, direction := range []string{"desc", "asc"} {
				read := func(number int, cursor string) (keys []string, next, previous string) {
					t.Helper()
					args := map[string]any{"sort": "name", "direction": direction, "perPage": 2}
					if mode != filament.PaginationModeCursor {
						args["page"] = number
					} else if cursor != "" {
						args["cursor"] = cursor
					}
					response := client.PostJSON(path, call("tasks", "getRecords", args, nil)).AssertOK()
					result := response.JSON[struct {
						Result struct {
							Records []struct {
								Key string `json:"key"`
							} `json:"records"`
							NextCursor     string `json:"nextCursor"`
							PreviousCursor string `json:"previousCursor"`
						} `json:"result"`
					}]().Result
					for _, row := range result.Records {
						keys = append(keys, row.Key)
					}
					response.AssertJSONPath("result.summaries.page.columns.name.0.state", fmt.Sprint(len(keys)))

					return keys, result.NextCursor, result.PreviousCursor
				}
				first, next, _ := read(1, "")
				second, next, _ := read(2, next)
				third, _, previous := read(3, next)
				want := slices.Clone(fixture.DescendingLinks)
				if direction == "asc" {
					slices.Reverse(want)
				}
				assertJSONEqual(t, slices.Concat(first, second, third), want)
				back, _, previous := read(2, previous)
				assertJSONEqual(t, back, second)
				back, _, _ = read(1, previous)
				assertJSONEqual(t, back, first)
				if mode == filament.PaginationModeCursor && direction == "asc" {
					// The boundary record moved to a later sort value. Its links now belong to that range only.
					if _, err := db.Table("relation_tasks").WhereEq("id", 11).Update(client.Context(), db.Values{"name": "Updated"}); err != nil {
						t.Fatal(err)
					}
					moved, _, _ := read(3, next)
					assertJSONEqual(t, moved, []string{"25", "29"})
				}
			}
		})
	}
}

func assignRoles(t *testing.T, client *laraveltest.Client, fixture relationCases) {
	t.Helper()
	for link, role := range fixture.Roles {
		if _, err := db.Table("relation_links").WhereEq("id", link).Update(client.Context(), db.Values{"role": role}); err != nil {
			t.Fatal(err)
		}
	}
}

func cellStates(t *testing.T, response *webtest.Response, path string) (columns []string, records map[string][]any) {
	t.Helper()
	var table struct {
		Columns []struct {
			Name string `json:"name"`
		} `json:"columns"`
		Records []struct {
			Key   string `json:"key"`
			Cells []struct {
				Props map[string]any `json:"props"`
			} `json:"cells"`
		} `json:"records"`
	}
	encoded, err := json.Marshal(response.AssertOK().Prop[map[string]any](path))
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(encoded, &table); err != nil {
		t.Fatal(err)
	}
	for _, column := range table.Columns {
		columns = append(columns, column.Name)
	}
	records = map[string][]any{}
	for _, record := range table.Records {
		for _, cell := range record.Cells {
			records[record.Key] = append(records[record.Key], cell.Props["state"])
		}
	}

	return columns, records
}

func assignmentsPage(columns func(*tables.Table) *tables.Table) *filament.Panel {
	projects, tasks := relationResources()
	projects.Pages(map[string]*filament.Page{
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[relationProject, relationTask]("assignments").RelatedResource(tasks).Table(columns),
	})

	return filament.NewPanel("app").Resources(projects, tasks)
}

func TestRelationManagersShowTheRoleOfEachLinkOnlyWhenTheOwnerAllowsIt(t *testing.T) {
	panel := assignmentsPage(func(table *tables.Table) *tables.Table {
		return table.AllowDuplicates(true).Columns(
			tables.NewTextColumn("name"),
			tables.NewTextColumnFromPivotAttribute(assignmentRole{}).Sortable(true).Searchable(true),
		)
	})
	client, fixture := relationClient(t, panel)
	assignRoles(t, client, fixture)
	read := func(project int, arguments map[string]any) *webtest.Response {
		return client.PostJSON(fmt.Sprintf("/app/projects/%d/tasks", project), call("tasks", "getRecords", arguments, nil))
	}
	keys := func(response *webtest.Response) []string {
		var found []string
		for _, record := range response.AssertOK().JSON[struct {
			Result struct {
				Records []struct {
					Key string `json:"key"`
				} `json:"records"`
			} `json:"result"`
		}]().Result.Records {
			found = append(found, record.Key)
		}

		return found
	}
	columns, records := cellStates(t, client.Get("/app/projects/1/tasks"), "page.schema.0.props")
	assertJSONEqual(t, columns, []string{"name", "pivot.role"})
	if len(records) != 5 {
		t.Fatalf("got %v, want each of Atlas's links", records)
	}
	for link, cells := range records {
		if len(cells) != 2 || cells[1] != fixture.Roles[link] {
			t.Fatalf("got %v for link %s, want %s", cells, link, fixture.Roles[link])
		}
	}
	assertJSONEqual(t, keys(read(1, map[string]any{"sort": "pivot.role", "direction": "desc"})), []string{"23", "31", "29", "21", "25"})
	assertJSONEqual(t, keys(read(1, map[string]any{"search": "contrib"})), []string{"25", "21"})

	orion := client.Get("/app/projects/2/tasks").AssertOK().AssertDontSee("ontributor")
	columns, records = cellStates(t, orion, "page.schema.0.props")
	assertJSONEqual(t, columns, []string{"name"})
	for _, cells := range records {
		if len(cells) != 1 {
			t.Fatalf("got %v, want only the name", cells)
		}
	}
	read(2, map[string]any{"sort": "pivot.role"}).AssertStatus(422)
	read(2, map[string]any{"search": "contrib"}).AssertStatus(422)
}

func TestRelationManagersShowTheFirstLinksRoleWhenATaskAppearsOnce(t *testing.T) {
	panel := assignmentsPage(func(table *tables.Table) *tables.Table {
		return table.Columns(tables.NewTextColumn("name"), tables.NewTextColumnFromPivotAttribute(assignmentRole{}))
	})
	client, fixture := relationClient(t, panel)
	assignRoles(t, client, fixture)
	_, records := cellStates(t, client.Get("/app/projects/1/tasks"), "page.schema.0.props")
	assertJSONEqual(t, records, map[string][]any{"11": {"Review", fixture.Roles["25"]}, "13": {"Draft", fixture.Roles["21"]}})
}

func TestRelationManagersEditTheRoleOnTheLinkOfADuplicateRowAndRefuseAnAmbiguousLink(t *testing.T) {
	edit := actions.NewEditAction().AllowPivotAttributes(assignmentRole{}).
		Schema(filament.NewSchema(forms.NewTextInput("name").Required(true), forms.NewSelectFromPivotAttribute(assignmentRole{})))
	panel := assignmentsPage(func(table *tables.Table) *tables.Table {
		return table.AllowDuplicates(true).RecordActions(edit)
	})
	client, fixture := relationClient(t, panel)
	assignRoles(t, client, fixture)
	const path = "/app/projects/1/tasks"
	open := relationAction("tasks", "29", "edit")
	open["method"], open["arguments"] = "prepareSurface", map[string]any{"surface": "modal"}
	response := client.PostJSON(path, open).AssertOK().AssertJSONPath("result.schema.0.props.state", map[string]any{"name": "Review", "pivot.role": fixture.Roles["29"]})
	save := saveEditAction(open["component"].(string), editActionBaseline(t, response), map[string]any{"name": "Reviewed", "pivot.role": "contributor"})
	save["table"] = open["table"]
	client.PostJSON(path, save).AssertOK().AssertJSONPath("result.completion.close", true)
	roles := func() map[string]string {
		rows, err := db.Table("relation_links").WhereEq("task_id", 11).Select("id", "role").Get[struct {
			ID   int64
			Role string
		}](client.Context())
		if err != nil {
			t.Fatal(err)
		}
		found := map[string]string{}
		for _, row := range rows {
			found[fmt.Sprint(row.ID)] = row.Role
		}

		return found
	}
	want := map[string]string{"25": "contributor", "27": "contributor", "29": "contributor", "31": "manager"}
	assertJSONEqual(t, roles(), want)
	client.AssertDatabaseHas("relation_tasks", db.Values{"id": 11, "name": "Reviewed"})

	standalone := actions.NewEditAction().Relationship[relationProject]("assignments", &relationProject{ID: 1}).Record[relationTask](&relationTask{ID: 11}).
		AllowPivotAttributes(assignmentRole{}).
		Schema(filament.NewSchema(forms.NewTextInput("name")))
	ctx := client.Context()
	if _, err := standalone.RunRecord[relationTask](ctx, map[string]any{"name": "Ambiguous", "pivot.role": "manager"}); !errors.Is(err, filament.ErrActionFailed) {
		t.Fatalf("got %v, want an ambiguous link refused", err)
	}
	client.AssertDatabaseHas("relation_tasks", db.Values{"id": 11, "name": "Reviewed"})
	if _, err := standalone.RunRecord[relationTask](ctx, map[string]any{"name": "Renamed"}); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("relation_tasks", db.Values{"id": 11, "name": "Renamed"})
	assertJSONEqual(t, roles(), want)
}
