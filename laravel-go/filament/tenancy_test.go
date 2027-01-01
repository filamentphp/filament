package filament_test

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"os"
	"slices"
	"strconv"
	"strings"
	"testing"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/agents"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/realtime"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/laraveltest"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
	"go.laravel.com/webtest"
)

type organization struct {
	ID       int64
	Slug     string
	Projects []tenantProject `model:"has_many,foreign_key=organization_id"`
}

// Organization lets the join-row wrapper embed an exported model.
type Organization = organization

type projectMembership struct {
	Organization
	Join struct{ OrganizationID int64 } `model:"join"`
}

type projectSponsor struct {
	ID       int64
	Slug     string
	Projects []tenantProject `model:"has_many,foreign_key=sponsor_id"`
	Featured *tenantProject  `model:"has_one,foreign_key=sponsor_id"`
}

func (projectSponsor) TableName() string { return "organizations" }

type tenantProject struct {
	ID             int64
	Name           string
	Position       int64
	OrganizationID int64
	SponsorID      int64
	OwnerID        int64
	OwnerType      string
	Owner          any                 `model:"morph_to"`
	Organizations  []organization      `model:"belongs_to_many"`
	Memberships    []projectMembership `model:"belongs_to_many"`
	Organization   *organization       `model:"belongs_to"`
	Sponsor        *organization       `model:"belongs_to"`
	Subprojects    []tenantProject     `model:"has_many,foreign_key=owner_id"`
	Featured       *tenantProject      `model:"has_one,foreign_key=owner_id"`
}

func (*tenantProject) Updating(_ context.Context, values db.Values) error {
	if _, ordering := values["position"]; ordering {
		values["organization_id"] = 2
	}

	return nil
}

type hookedTenantProject tenantProject

var _ model.CreatingHook = (*hookedTenantProject)(nil)

func (hookedTenantProject) TableName() string { return "tenant_projects" }

func (p *hookedTenantProject) Creating(ctx context.Context) error {
	return filament.AssociateWithTenant(ctx, p)
}

type tenantMember struct {
	ID          int64
	Memberships []int64
	Preferred   *organization
}

func (m tenantMember) AuthIdentifier() string {
	return strconv.FormatInt(m.ID, 10)
}

func (tenantMember) AuthPassword() string {
	return ""
}

func (tenantMember) AuthRememberToken() string {
	return ""
}

var (
	_ filament.HasTenants[organization]       = (*tenantMember)(nil)
	_ filament.HasDefaultTenant[organization] = (*tenantMember)(nil)
)

func (m *tenantMember) GetTenants(ctx context.Context, _ *filament.Panel) ([]organization, error) {
	return model.Query[organization]().WhereIn("id", m.Memberships).OrderBy("id").Get(ctx)
}

func (m *tenantMember) GetDefaultTenant(context.Context, *filament.Panel) (*organization, error) {
	return m.Preferred, nil
}

func (m *tenantMember) CanAccessTenant(_ context.Context, tenant *organization) (bool, error) {
	return slices.Contains(m.Memberships, tenant.ID), nil
}

var tenancyMigration = db.Migration{Name: "2026_12_17_000000_create_tenancy_tables", Run: func(ctx context.Context) error {
	if err := schema.Create(ctx, "organizations", func(table *schema.Blueprint) {
		table.ID()
		table.String("slug").Unique()
	}); err != nil {
		return err
	}

	if err := schema.Create(ctx, "tenant_projects", func(table *schema.Blueprint) {
		table.ID()
		table.String("name").Default("")
		table.Integer("position").Default(0)
		table.Integer("organization_id").Default(0)
		table.Integer("sponsor_id").Default(0)
		table.Integer("owner_id").Default(0)
		table.String("owner_type").Default("")
	}); err != nil {
		return err
	}

	return schema.Create(ctx, "organization_tenant_project", func(table *schema.Blueprint) {
		table.Integer("tenant_project_id")
		table.Integer("organization_id")
	})
}}

type tenancyCases struct {
	Organizations, Projects []db.Values
	Visits                  []struct {
		Path                string
		Status              int
		Projects, Sponsored []int64
		ModifierMatches     []int64
		Catalogue           int
		Lookup12            *int64
	}
	EagerLoads []struct {
		Path                   string
		ProjectsByOrganization [][]int64
	}
	PageTables []struct {
		Path   string
		Values []string
	}
}

func seedTenants(t *testing.T, client *laraveltest.Client) tenancyCases {
	t.Helper()
	data, err := os.ReadFile("../../conformance/tenancy.json")
	if err != nil {
		t.Fatal(err)
	}
	var cases tenancyCases
	if err := json.Unmarshal(data, &cases); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("organizations").Insert(client.Context(), cases.Organizations...); err != nil {
		t.Fatal(err)
	}

	return cases
}

func TestPageTableQueryCountsOnlyTheTenantsRecordsAndEveryRecordInTheSharedCatalogue(t *testing.T) {
	count := func(table string) func(ctx *filament.Context) (int, error) {
		return func(ctx *filament.Context) (int, error) {
			query, err := ctx.PageTableQueryFor[tenantProject](table)
			if err != nil {
				return 0, err
			}

			return query.Count(ctx)
		}
	}
	table := tables.NewTable().Columns(tables.NewTextColumn("sponsor_id"))
	projects := filament.NewResource[tenantProject]().Slug("projects").Table(table)
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Table(table)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects, shared).Pages(filament.NewPage("work").Content([]filament.Component{
		schemas.NewStat("Owned", count("projects")),
		schemas.NewStat("Shared", count("catalogue")),
		projects.GetTable(),
		shared.GetTable(),
	}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}

	for _, visit := range cases.PageTables {
		response := client.Get(visit.Path).AssertOK()
		var rendered []string
		for index := range 2 {
			rendered = append(rendered, response.Prop[string](fmt.Sprintf("page.schema.%d.props.value", index)))
		}
		if diff := gocmp.Diff(visit.Values, rendered); diff != "" {
			t.Errorf("%s: first render values (-want +got):\n%s", visit.Path, diff)
		}

		body := call("owned::stat", "filament:refresh", map[string]any{"components": []any{"owned::stat", "shared::stat"}}, nil)
		body["pageTables"] = map[string]any{"projects": map[string]any{}, "catalogue": map[string]any{}}
		var refreshed []string
		for _, result := range client.PostJSON(response.Prop[string]("page.methodsUrl"), body).AssertOK().JSON[map[string]any]()["result"].([]any) {
			value, _ := result.(map[string]any)["result"].(map[string]any)["props"].(map[string]any)["value"].(string)
			refreshed = append(refreshed, value)
		}
		if diff := gocmp.Diff(visit.Values, refreshed); diff != "" {
			t.Errorf("%s: refreshed values (-want +got):\n%s", visit.Path, diff)
		}
	}
}

func TestTenantResourcesScopeReadsBeforeCountingAndOpeningRecords(t *testing.T) {
	var viewed []int64
	var resourceMatches, listMatches [][]int64
	observe := func(ctx context.Context, query *model.Builder[tenantProject]) []int64 {
		matches, err := query.WhereGroup(func(group *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return group.WhereEq("id", 11).OrWhereEq("id", 12)
		}).OrderBy("id").Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}

		return matches
	}
	projectList := filament.NewRecordList().ModifyQueryUsing(func(ctx context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		listMatches = append(listMatches, observe(ctx, query))

		return query
	})
	projects := filament.NewResource[tenantProject]().List(projectList).ModifyQueryUsing(func(ctx context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		resourceMatches = append(resourceMatches, observe(ctx, query))

		return model.Query[tenantProject]().WhereEq("id", 11).OrWhere("id", ">", 11)
	}).AuthorizeRecordUsing(func(_ context.Context, record *tenantProject) error {
		viewed = append(viewed, record.ID)

		return nil
	})
	sponsored := filament.NewResource[tenantProject]().Slug("sponsored").TenantOwnershipRelationshipName("Sponsor")
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false)
	tenants := filament.NewResource[organization]()
	list := func(resource filament.ResourceReader) filament.Component {
		return schemas.NewText(func(ctx *filament.Context) (string, error) {
			page, err := resource.Paginate(ctx)
			if err != nil {
				return "", err
			}
			var keys []any
			for _, item := range page.Items() {
				keys = append(keys, item.Key)
			}

			total, _ := page.Total()

			return fmt.Sprintf("%d: %v", total, keys), nil
		})
	}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).
		Resources(projects, sponsored, shared, tenants).Tenant[organization]().TenantSlugAttribute("slug").
		Pages(filament.NewPage("projects").Content([]filament.Component{
			list(projects), list(sponsored), list(shared), list(tenants),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				record, err := projects.Find(ctx, 12)
				if err != nil || record == nil {
					return "absent", err
				}

				return fmt.Sprint(record.Key), nil
			}),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				count, err := model.Query[tenantProject]().Count(ctx)

				return fmt.Sprint(count), err
			}),
			schemas.NewText(func(ctx *filament.Context) (string, error) {
				query, err := ctx.NewQuery[tenantProject]()
				if err != nil {
					return "", err
				}
				keys, err := query.OrderBy("id").Pluck[int64](ctx, "id")

				return fmt.Sprint(keys), err
			}),
		}))
	staff := filament.NewPanel("staff").Tenant[organization]().WithoutTenant().Resources(projects).
		Pages(filament.NewPage("projects").Content([]filament.Component{list(projects)}))
	client := newClient(t, panel, staff).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	if _, err := projects.Paginate(client.Context()); err == nil {
		t.Fatal("listed tenant records without a verified tenant")
	}
	if _, err := projects.Find(client.Context(), 12); err == nil {
		t.Fatal("opened a tenant record without a verified tenant")
	}
	client.Get("/staff/projects").AssertOK().AssertProp("page.schema.0.props.content", "3: [11 12 13]").AssertProp("page.methodsUrl", "/staff/projects")
	for _, visit := range cases.Visits {
		resourceMatches, listMatches = nil, nil
		response := client.Get(visit.Path).AssertStatus(visit.Status)
		if visit.Status != 200 {
			continue
		}
		assertJSONEqual(t, resourceMatches, [][]int64{visit.ModifierMatches, visit.ModifierMatches})
		assertJSONEqual(t, listMatches, [][]int64{visit.ModifierMatches})
		lookup := "absent"
		if visit.Lookup12 != nil {
			lookup = fmt.Sprint(*visit.Lookup12)
		}
		var tenantID any
		for _, tenant := range cases.Organizations {
			if strings.Contains(visit.Path, "/"+tenant["slug"].(string)+"/") {
				tenantID = tenant["id"]
			}
		}
		response.AssertProp("page.schema.0.props.content", fmt.Sprintf("%d: %v", len(visit.Projects), visit.Projects)).
			AssertProp("page.schema.1.props.content", fmt.Sprintf("%d: %v", len(visit.Sponsored), visit.Sponsored)).
			AssertProp("page.schema.2.props.content", fmt.Sprintf("%d: [11 12 13]", visit.Catalogue)).
			AssertProp("page.schema.3.props.content", fmt.Sprintf("1: [%v]", tenantID)).
			AssertProp("page.schema.4.props.content", lookup).
			AssertProp("page.schema.5.props.content", fmt.Sprint(len(cases.Projects))).
			AssertProp("page.schema.6.props.content", fmt.Sprint(visit.Projects))
	}
	if _, err := db.Table("tenant_projects").WhereEq("id", 12).Update(client.Context(), db.Values{"organization_id": 1}); err != nil {
		t.Fatal(err)
	}
	client.Get("/app/south/projects").AssertOK().AssertProp("page.schema.0.props.content", "0: []").AssertProp("page.schema.4.props.content", "absent")
	assertJSONEqual(t, viewed, []int64{12})
}

func TestSharedRecordActionsRequireTheResourcesVerifiedTenantWithoutRunningReadPolicies(t *testing.T) {
	open := actions.NewAction("open").RecordHandler(func(_ context.Context, record *tenantProject) (int64, error) {
		return record.ID, nil
	})
	projects := filament.NewResource[tenantProject]().Actions(open).
		AuthorizeResourceUsing(func(context.Context) error { panic("read policy ran") })
	sponsored := filament.NewResource[tenantProject]().Slug("sponsored").TenantOwnershipRelationshipName("Sponsor").Actions(open)
	shared := filament.NewResource[tenantProject]().Slug("shared").ScopeToTenant(false).Actions(open)
	lookup := func(resource *filament.Resource[tenantProject]) filament.Component {
		return schemas.NewText(func(ctx *filament.Context) (string, error) {
			key, err := open.Run(ctx, resource, "12")
			if db.IsNotFound(err) {
				return "absent", nil
			}

			return fmt.Sprint(key), err
		})
	}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().Resources(projects, sponsored, shared).
		Pages(filament.NewPage("projects").Content([]filament.Component{lookup(projects), lookup(sponsored), lookup(shared)}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	if _, err := open.Run(client.Context(), projects, 12); web.StatusOf(err) != 403 {
		t.Fatalf("got %v, want a verified tenant requirement", err)
	}
	client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "absent").
		AssertProp("page.schema.1.props.content", "12").AssertProp("page.schema.2.props.content", "12")
	client.Get("/app/2/projects").AssertOK().AssertProp("page.schema.0.props.content", "12").
		AssertProp("page.schema.1.props.content", "absent").AssertProp("page.schema.2.props.content", "12")
}

func TestTenantQueriesBindTheRequestedOwnerWithoutChangingTheCurrentTenant(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		ScopeModelToTenantOwnershipRelationship[tenantProject]("sponsor")
	var current *model.Builder[tenantProject]
	panel.Pages(filament.NewPage("projects").Content([]filament.Component{
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			query, err := panel.NewQueryForTenant[tenantProject](&organization{ID: 2})
			if err != nil {
				return "", err
			}
			project, err := query.Sole(ctx)
			if err != nil {
				return "", err
			}
			current, err = ctx.NewQuery[tenantProject]()

			return fmt.Sprint(project.ID), err
		}),
	}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "11")
	client.Get("/app/2/projects").AssertNotFound()
	project, err := current.Sole(client.Context())
	if err != nil || project.ID != 12 {
		t.Fatalf("got project %d, %v, want the original tenant's sponsored project 12", project.ID, err)
	}

	jobPanel := filament.NewPanel("jobs").Tenant[organization]().TenantOwnershipRelationship("Sponsor")
	query, err := jobPanel.NewQueryForTenant[tenantProject](&organization{ID: 1})
	if err != nil {
		t.Fatal(err)
	}
	project, err = query.Sole(client.Context())
	if err != nil || project.ID != 12 {
		t.Fatalf("got project %d, %v, want project 12 without model registration", project.ID, err)
	}
	ctx := &filament.Context{Context: client.Context()}
	plain, err := ctx.NewQuery[tenantProject]()
	if err != nil {
		t.Fatal(err)
	}
	if count, err := plain.Count(ctx); err != nil || count != len(cases.Projects) {
		t.Fatalf("got %d projects, %v, want all projects outside the panel", count, err)
	}
}

func TestScopedUniqueAndExistsQueryOnlyTheCurrentTenantsRecords(t *testing.T) {
	const harbour = 21
	accept := func(*filament.Context, map[string]any) error { return nil }
	// Without grouping, the OR would match the other tenant's "Quay".
	widen := func(_ *filament.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		return query.WhereEq("position", 99).OrWhereEq("name", "Quay")
	}
	union := func(_ *filament.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		return query.Union(model.Query[tenantProject]())
	}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		ScopeModelToTenantOwnershipRelationship[tenantProject]("organization")
	panel.Pages(filament.NewPage("projects").Content([]filament.Component{
		forms.NewForm("project").SubmitDirectly(true).SubmitUsing(accept).Schema([]filament.Component{
			forms.NewTextInput("scoped").UniqueColumn("name").ScopedUnique[tenantProject](),
			forms.NewTextInput("global").UniqueColumn("name").Unique[tenantProject](),
			forms.NewTextInput("existing").ExistsColumn("name").ScopedExists[tenantProject](),
			forms.NewTextInput("widened").UniqueColumn("name").ScopedUnique[tenantProject]().ScopedUniqueModifyQueryUsing(widen),
			forms.NewTextInput("widened_existing").ExistsColumn("name").ScopedExists[tenantProject]().ScopedExistsModifyQueryUsing(widen),
			forms.NewTextInput("unioned").UniqueColumn("name").ScopedUnique[tenantProject]().ScopedUniqueModifyQueryUsing(union),
			forms.NewTextInput("unioned_existing").ExistsColumn("name").ScopedExists[tenantProject]().ScopedExistsModifyQueryUsing(union),
			forms.NewTextInput("broken").UniqueColumn("name").ScopedUnique[tenantProject]().
				ScopedUniqueModifyQueryUsing(func(*filament.Context, *model.Builder[tenantProject]) *model.Builder[tenantProject] { return nil }),
		}),
		forms.NewForm("edit").SubmitDirectly(true).SubmitUsing(accept).
			Subject(filament.NewSubject[tenantProject]().ResolveUsing(func(ctx *filament.Context) (*tenantProject, error) {
				query, err := ctx.NewQuery[tenantProject]()
				if err != nil {
					return nil, err
				}
				project, err := query.Find(ctx, harbour)

				return &project, err
			})).
			Schema([]filament.Component{forms.NewTextInput("name").ScopedUnique[tenantProject]()}),
	}))
	client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(),
		db.Values{"id": harbour, "name": "Harbour", "organization_id": 1},
		db.Values{"id": 22, "name": "Pier", "organization_id": 1},
		db.Values{"id": 23, "name": "Quay", "organization_id": 2},
	); err != nil {
		t.Fatal(err)
	}
	methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
	post := func(form string, values map[string]any) *webtest.Response {
		return client.WithHeader("X-Filament-Form", form).PostJSON(methods, values)
	}

	post("project", map[string]any{"scoped": "Quay", "existing": "Harbour", "widened": "Quay", "unioned": "Quay", "unioned_existing": "Pier"}).AssertRedirect("/app/1/projects")
	post("project", map[string]any{"scoped": "Harbour", "global": "Quay", "existing": "Quay", "widened_existing": "Quay", "unioned": "Pier", "unioned_existing": "Quay"}).
		AssertInvalidMessage("scoped", "The scoped has already been taken.").
		AssertInvalidMessage("global", "The global has already been taken.").
		AssertInvalidMessage("existing", "The selected existing is invalid.").
		AssertInvalidMessage("widened_existing", "The selected widened existing is invalid.").
		AssertInvalidMessage("unioned", "The unioned has already been taken.").
		AssertInvalidMessage("unioned_existing", "The selected unioned existing is invalid.")
	post("project", map[string]any{"broken": "Harbour"}).AssertInternalServerError()

	// The subject's own record is ignored, but not its tenant's other records.
	post("edit", map[string]any{"name": "Harbour"}).AssertRedirect("/app/1/projects")
	post("edit", map[string]any{"name": "Pier"}).AssertInvalidMessage("name", "The name has already been taken.")
}

func TestTenantCreateUsingReceivesTheTenantColumnAndCannotClaimAnotherTenantsRecord(t *testing.T) {
	for _, test := range []struct {
		relationship string
		status       int
	}{
		{relationship: "organization", status: 404},
		// A link after insertion would claim the returned row, so the hook is refused.
		{relationship: "organizations", status: 500},
	} {
		t.Run(test.relationship, func(t *testing.T) {
			var received db.Values
			reuse := true
			policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
				CreateUsing(func(ctx *filament.Context, project *tenantProject, attributes db.Values) error {
					received = attributes
					if !reuse {
						return model.Create(ctx, project)
					}
					existing, err := model.Find[tenantProject](ctx, 12)
					*project = existing

					return err
				})
			panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
				TenantOwnershipRelationship(test.relationship).ScopeModelToTenant[tenantProject]().
				Pages(filament.NewPage("projects").Content([]filament.Component{
					forms.NewForm("project").SubmitDirectly(true).Persistence(policy).Schema([]filament.Component{forms.NewTextInput("name")}),
				}))
			client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
			cases := seedTenants(t, client)
			if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
				t.Fatal(err)
			}
			// Explicit fixture keys do not advance PostgreSQL's sequence for the later create.
			if db.From(client.Context()).Dialect() == db.Postgres {
				if _, err := db.Exec(client.Context(), "select setval(pg_get_serial_sequence('tenant_projects', 'id'), (select max(id) from tenant_projects))"); err != nil {
					t.Fatal(err)
				}
			}
			methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
			post := client.WithHeader("X-Filament-Form", "project")

			post.PostJSON(methods, map[string]any{"name": "Harbour"}).AssertStatus(test.status)
			client.AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "name": "", "organization_id": 2}).
				AssertDatabaseCount("organization_tenant_project", 0).
				AssertDatabaseCount("tenant_projects", len(cases.Projects))
			if test.status == 500 {
				if received != nil {
					t.Fatal("the custom insert ran for a relationship that links records after insertion")
				}

				return
			}
			if diff := gocmp.Diff(db.Values{"name": "Harbour", "organization_id": int64(1)}, received); diff != "" {
				t.Fatalf("CreateUsing attributes (-want +got):\n%s", diff)
			}

			reuse = false
			post.PostJSON(methods, map[string]any{"name": "Harbour"}).AssertRedirect("/app/1/projects")
			client.AssertDatabaseHas("tenant_projects", db.Values{"name": "Harbour", "organization_id": 1})
		})
	}
}

func TestEagerLoadingKeepsEachParentsProjectsScopedToTheCurrentSponsor(t *testing.T) {
	page := filament.NewPage("projects").Content([]filament.Component{
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			query, err := ctx.NewQuery[organization]()
			if err != nil {
				return "", err
			}
			scope, err := ctx.TenantScope[tenantProject]()
			if err != nil {
				return "", err
			}
			organizations, err := query.WithWhere("projects", scope).OrderBy("id").Get(ctx)
			if err != nil {
				return "", err
			}

			projects := make([][]int64, len(organizations))
			for index, organization := range organizations {
				for _, project := range organization.Projects {
					projects[index] = append(projects[index], project.ID)
				}
				slices.Sort(projects[index])
			}

			return fmt.Sprint(projects), nil
		}),
	})
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page)
	}
	client := newClient(t,
		panel("app").TenantSlugAttribute("slug").ScopeModelToTenantOwnershipRelationship[tenantProject]("sponsor"),
		panel("shared"),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, visit := range cases.EagerLoads {
		client.Get(visit.Path).AssertOK().AssertProp("page.schema.0.props.content", fmt.Sprint(visit.ProjectsByOrganization))
	}
}

func TestTenantQueriesRequireTheConfiguredTenantAndRelationship(t *testing.T) {
	panel := filament.NewPanel("app").Tenant[organization]()
	for _, tenant := range []*organization{nil, {}} {
		if _, err := panel.NewQueryForTenant[tenantProject](tenant); err == nil {
			t.Fatalf("accepted a tenant without a key: %v", tenant)
		}
	}
	if _, err := panel.NewQueryForTenant[tenantProject](&tenantProject{ID: 1}); err == nil {
		t.Fatal("accepted a project as the tenant")
	}
	if _, err := panel.NewQueryForTenant[tenantMember](&organization{ID: 1}); err == nil {
		t.Fatal("returned a query without an ownership relationship")
	}
	if _, err := panel.WithoutTenant().NewQueryForTenant[tenantProject](&organization{ID: 1}); err == nil {
		t.Fatal("returned a tenant query without a configured tenant model")
	}
}

func TestTenantCreatingHooksUseOnlyTheCurrentPanelsScopedRelationship(t *testing.T) {
	page := filament.NewPage("projects").Content([]filament.Component{
		schemas.NewText(func(ctx *filament.Context) (string, error) {
			query, err := ctx.NewQuery[hookedTenantProject]()
			if err != nil {
				return "", err
			}
			count, err := query.Count(ctx)

			return fmt.Sprint(count), err
		}),
		actions.NewAction("add").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			return nil, model.Create(ctx, &hookedTenantProject{OrganizationID: 3, SponsorID: 3})
		})),
	})
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page)
	}
	client := newClient(t,
		panel("app").Resources(filament.NewResource[hookedTenantProject]().TenantOwnershipRelationshipName("sponsor")),
		panel("partners").ScopeModelToTenantOwnershipRelationship[hookedTenantProject]("sponsor"),
		panel("shared").Resources(filament.NewResource[hookedTenantProject]().ScopeToTenant(false)),
		panel("owners").TenantOwnershipRelationship("owner").ScopeModelToTenant[hookedTenantProject](),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	for _, path := range []string{"/app/1/projects", "/partners/2/projects", "/shared/1/projects", "/owners/1/projects"} {
		methods := client.Get(path).AssertOK().Prop[string]("page.methodsUrl")
		client.PostJSON(methods, call("add", "action", nil, nil)).AssertOK()
	}
	client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": 1, "sponsor_id": 3})
	client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": 3, "sponsor_id": 2})
	client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": 3, "sponsor_id": 3, "owner_id": 0})
	client.AssertDatabaseHas("tenant_projects", db.Values{"owner_id": 1, "owner_type": model.MorphName[organization]()})
	client.Get("/partners/2/projects").AssertOK().AssertProp("page.schema.0.props.content", "1")
	client.Get("/shared/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "4")
	if err := model.Create(client.Context(), &hookedTenantProject{OrganizationID: 2}); err != nil {
		t.Fatal(err)
	}
	client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": 2, "sponsor_id": 0})
}

func TestTenantCreatingHooksRejectRelationshipsThatNeedAnInsertFirst(t *testing.T) {
	var createErr error
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		ScopeModelToTenantOwnershipRelationship[hookedTenantProject]("organizations").
		Pages(filament.NewPage("projects").Content([]filament.Component{
			actions.NewAction("add").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				createErr = model.Create(ctx, &hookedTenantProject{})

				return nil, nil
			})),
		}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	seedTenants(t, client)
	methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, call("add", "action", nil, nil)).AssertOK()
	if createErr == nil || !strings.Contains(createErr.Error(), "belongs_to or morph_to") {
		t.Fatalf("got %v, want an unsupported ownership error", createErr)
	}
	client.AssertDatabaseCount("tenant_projects", 0)
}

func TestTenantMethodsKeepTheOriginalCallerQueryAndTenantAcrossTabs(t *testing.T) {
	var saved []string
	panel := filament.NewPanel("app").Middleware(auth.Session[tenantMember]{}).Login[tenantMember]().CanAccessPanel(true).
		Tenant[organization]().TenantSlugAttribute("slug").
		TenantMiddleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
			if filament.Tenant[organization](r) == nil {
				t.Error("tenant middleware ran without a tenant")
			}

			return next(r)
		})).Pages(filament.NewPage("projects").Content([]filament.Component{
		schemas.NewText(func(ctx *filament.Context) (string, error) { return filament.Tenant[organization](ctx).Slug, nil }),
		forms.NewForm("brief").SubmitDirectly(true).SubmitUsing(func(ctx *filament.Context, _ struct{}) error {
			saved = append(saved, filament.Tenant[organization](ctx).Slug+":"+ctx.Request().URL.RawQuery)

			return nil
		}),
	}), filament.NewPage("tasks"))
	guest := newClient(t, panel).WithoutRedirects()
	seedTenants(t, guest)
	guest.Get("/app/login").AssertOK().AssertProp("page.methodsUrl", "/app/login")
	guest.Get("/app/north/projects").AssertRedirect("/app/login")
	member := tenantMember{ID: 7, Memberships: []int64{1, 2}}
	client := guest.ActingAs(&member)
	client.Get("/app").AssertRedirect("/app/north/projects")
	client.Get("/app/north").AssertRedirect("/app/north/projects")
	preferred := member
	preferred.Preferred = &organization{ID: 2, Slug: "south"}
	guest.ActingAs(&preferred).Get("/app").AssertRedirect("/app/south/projects")
	const query = "project=42&filter=two%20words&archived=&label=one&label=two"
	const path = "/app/north/projects?" + query
	methods := client.Get(path).AssertOK().AssertProp("panel.path", "/app/north").
		AssertProp("panel.navigation.0.items.1.url", "/app/north/tasks").
		AssertProp("page.schema.0.props.content", "north").Prop[string]("page.methodsUrl")
	if !strings.HasPrefix(methods, path+"&_filament=") {
		t.Fatalf("got methods URL %q, want the original path and query", methods)
	}
	client.Get("/app/south/projects").AssertOK().AssertProp("page.schema.0.props.content", "south")
	post := client.WithHeader("X-Filament-Form", "brief")
	post.PostJSON(methods, nil).AssertRedirect(path)
	post.PostJSON(path, nil).AssertNotFound()
	post.PostJSON(strings.Replace(methods, "archived=&", "", 1), nil).AssertNotFound()
	post.PostJSON(strings.Replace(methods, "42", "43", 1), nil).AssertNotFound()
	post.PostJSON(strings.Replace(methods, "north", "south", 1), nil).AssertNotFound()
	post.ActingAs(&tenantMember{ID: 8, Memberships: member.Memberships}).PostJSON(methods, nil).AssertNotFound()
	revoked := post.ActingAs(&tenantMember{ID: 7, Memberships: []int64{2}})
	revoked.Get(path).AssertNotFound()
	revoked.PostJSON(methods, nil).AssertNotFound()
	if _, err := db.Table("organizations").WhereEq("id", 1).Update(client.Context(), db.Values{"slug": "other"}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Table("organizations").WhereEq("id", 2).Update(client.Context(), db.Values{"slug": "north"}); err != nil {
		t.Fatal(err)
	}
	post.PostJSON(methods, nil).AssertNotFound()
	assertJSONEqual(t, saved, []string{"north:" + query})
}

func TestTenantRefreshesAndEditsStayWithTheOriginalAccountAndTenantWhenASlugIsReused(t *testing.T) {
	configureReverb(t)
	// Both tenants can see the same subject and channel.
	project := manualProject{ID: "shared", Headline: "Original", Summary: "Initial"}
	form := manualEditor(&project).Realtime(true).AfterStateUpdated(func(*filament.Context) error {
		t.Error("an old draft ran hooks")

		return nil
	}).SubmitUsing(func(*filament.Context, manualProject) error {
		t.Error("an old draft was submitted")

		return nil
	})
	summary := schemas.NewText("Summary").Key("summary").Subject(filament.NewSubject[manualProject]().ResolveUsing(func(*filament.Context) (*manualProject, error) {
		return &project, nil
	})).SubjectKey(project.ID).Realtime(true)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Pages(filament.NewPage("projects").Content([]filament.Component{form, summary}))
	client := newClient(t, realtime.New(), panel)
	seedTenants(t, client)
	member := tenantMember{ID: 7, Memberships: []int64{1, 2}}
	reader := client.ActingAs(&member)
	const path = "/app/north/projects?tab=edit"
	page := reader.Get(path).AssertOK()
	methods := page.Prop[string]("page.methodsUrl")
	state := page.Prop[map[string]any]("page.schema.0.props.state")
	baseline := page.Prop[string]("page.schema.0.props.editBaseline")
	formArgs := map[string]any{"scope": page.Prop[string]("page.schema.0.props.realtime.scope"), "socketId": "12.34"}
	summaryArgs := map[string]any{"scope": page.Prop[string]("page.schema.1.realtime.scope"), "socketId": "12.34"}
	refresh := call("form", "filament:refreshForm", formArgs, state)
	refresh["editBaseline"] = baseline
	realtimeCalls := []map[string]any{
		refresh, call("form", "filament:authorizeForm", formArgs, nil),
		call("summary", "filament:refreshSubject", summaryArgs, nil), call("summary", "filament:authorizeRealtime", summaryArgs, nil),
	}
	project.Headline = "Current"
	reader.PostJSON(methods, refresh).AssertOK().AssertJSONPath("state.headline", "Current")
	for _, request := range realtimeCalls[1:] {
		reader.PostJSON(methods, request).AssertOK()
	}
	checkReplaced := func(other *laraveltest.Client) {
		t.Helper()
		fresh := other.Get(path).AssertOK().Prop[string]("page.methodsUrl")
		for _, request := range realtimeCalls {
			other.PostJSON(methods, request).AssertNotFound()
			other.PostJSON(fresh, request).AssertNotFound()
		}
		for _, request := range []map[string]any{call("form", "filament:refreshForm", nil, state), update("headline", state), call("form", "submit", nil, state)} {
			request["editBaseline"] = baseline
			other.PostJSON(fresh, request).AssertOK().AssertJSONPath("conflict.reason", "unavailable").AssertJSONMissingPath("state")
		}
	}
	checkReplaced(client.ActingAs(&tenantMember{ID: 8, Memberships: member.Memberships}))
	if _, err := db.Table("organizations").WhereEq("id", 1).Update(client.Context(), db.Values{"slug": "other"}); err != nil {
		t.Fatal(err)
	}
	if _, err := db.Table("organizations").WhereEq("id", 2).Update(client.Context(), db.Values{"slug": "north"}); err != nil {
		t.Fatal(err)
	}
	checkReplaced(client.ActingAs(&member))
}

func TestTenantUploadsStayWithTheOriginalOrganizationAndUserEvenWithASharedPolicyScope(t *testing.T) {
	panel := uploadPanel("app", documents()).CanAccessPanel[tenantMember](true).Tenant[organization]().TenantRoutePrefix("org")
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	north := client.Get("/app/org/1/edit").AssertOK().Prop[string]("page.methodsUrl")
	south := client.Get("/app/org/2/edit").AssertOK().Prop[string]("page.methodsUrl")
	image := webtest.FakeImage("file", "receipt.png", 8, 8)
	file := uploadFile(client, north, "form.reference", image).AssertCreated().JSON[filament.UploadFile]()
	metadata(client, north, "form.reference", file.Reference).AssertOK()
	metadata(client, south, "form.reference", file.Reference).AssertNotFound()
	other := client.ActingAs(&tenantMember{ID: 8, Memberships: []int64{1}})
	methods := other.Get("/app/org/1/edit").AssertOK().Prop[string]("page.methodsUrl")
	metadata(other, methods, "form.reference", file.Reference).AssertNotFound()
}

func resolveOrganizationSlug(ctx context.Context, key string) (*organization, error) {
	record, err := model.Query[organization]().WhereEq("slug", strings.ToLower(key)).First(ctx)

	return &record, err
}

func TestTenantEditsAndRealtimeRefreshesKeepTheServedURLWhenTheResolverNormalizesTheSlug(t *testing.T) {
	configureReverb(t)
	project := manualProject{ID: "one", Headline: "Original", Summary: "Initial"}
	editor := manualEditor(&project).Realtime(true).SubmitUsing(func(_ *filament.Context, data manualProject) error {
		project.Headline = data.Headline

		return nil
	})
	panel := filament.NewPanel("custom").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		ResolveTenantUsing(resolveOrganizationSlug).Pages(filament.NewPage("projects").Content(filament.NewSchema(editor)))
	client := newClient(t, realtime.New(), panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	seedTenants(t, client)
	const path = "/custom/NORTH/projects?tab=two%20words&project=1"
	page := client.Get(path).AssertOK().AssertProp("panel.navigation.0.items.0.url", "/custom/north/projects")
	methods := page.Prop[string]("page.methodsUrl")
	if !strings.HasPrefix(methods, path+"&_filament=") {
		t.Fatalf("got methods URL %q, want the original path and query", methods)
	}
	arguments := map[string]any{"scope": page.Prop[string]("page.schema.0.props.realtime.scope"), "socketId": "12.34"}
	client.PostJSON(methods, call("form", "filament:authorizeForm", arguments, nil)).AssertOK()
	refresh := call("form", "filament:refreshForm", arguments, page.Prop[map[string]any]("page.schema.0.props.state"))
	refresh["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
	project.Summary = "Current"
	updated := client.PostJSON(methods, refresh).AssertOK().AssertJSONPath("state.summary", "Current")
	write := call("form", "submit", nil, map[string]any{"headline": "Edited", "summary": "Current"})
	write["editBaseline"] = updated.JSON[map[string]any]()["editBaseline"]
	assertSubmitted(t, client.PostJSON(methods, write))
	if project.Headline != "Edited" {
		t.Fatalf("got headline %q, want Edited", project.Headline)
	}
}

func TestTenantRoutesResolveKeysPrefixesAndDomainsWithoutFallback(t *testing.T) {
	panel := func(id string) *filament.Panel {
		return filament.NewPanel(id).CanAccessPanel[tenantMember](true).Tenant[organization]()
	}
	client := newClient(t, panel("workspace").TenantRoutePrefix("org").TenantSlugAttribute("slug").Tenant[organization](),
		panel("custom").TenantSlugAttribute("slug").ResolveTenantUsing(resolveOrganizationSlug),
		panel("domain").TenantDomain("{tenant:slug}.example.com"),
		panel("plain").TenantSlugAttribute("slug").WithoutTenantSlugAttribute().TenantDomain("{tenant:slug}").WithoutTenantDomain().
			TenantRoutePrefix("org").WithoutTenantRoutePrefix().ResolveTenantUsing(func(context.Context, string) (*organization, error) {
			return nil, nil
		}).WithoutResolveTenantUsing(),
	).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	north := &organization{ID: 1, Slug: "north"}
	for name, want := range map[string]string{
		"filament.workspace.pages.dashboard":      "/workspace/org/1/dashboard",
		"filament.custom.tenant":                  "/custom/north",
		"filament.custom.pages.dashboard":         "/custom/north/dashboard",
		"filament.custom.pages.dashboard.methods": "/custom/north/dashboard",
	} {
		if url := client.Route(name, "tenant", north); url != want && url != "http://localhost"+want {
			t.Errorf("route %q is %q, want %q", name, url, want)
		}
	}
	client.Get("/plain/1/dashboard").AssertOK()
	client.Get("/workspace").AssertRedirect("/workspace/org/1/dashboard")
	client.Get("/workspace/org/3/dashboard").AssertNotFound()
	client.Get("/workspace/org/north/dashboard").AssertNotFound()
	client.Get("/custom/NORTH").AssertRedirect("/custom/north/dashboard")
	client.Get("/custom/absent").AssertNotFound()
	client.Get("http://example.com/domain").AssertRedirect("http://north.example.com/domain/dashboard")
	client.WithHeader("X-Inertia", "true").Get("http://example.com/domain").AssertStatus(409).
		AssertHeader("X-Inertia-Location", "http://north.example.com/domain/dashboard")
	client.Get("http://south.example.com/domain").AssertRedirect("/domain/dashboard")
	client.Get("http://south.example.com/domain/dashboard").AssertOK().AssertProp("panel.path", "/domain")
	client.Get("http://west.example.com/domain/dashboard").AssertNotFound()
	client.ActingAs(&tenantMember{ID: 7}).Get("/workspace").AssertNotFound()
}

func TestTenantFullDomainBindsSubmissionsToTheOriginalHost(t *testing.T) {
	var opened []int64
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantDomain("{tenant:slug}").
		Pages(filament.NewPage("dashboard").Content([]filament.Component{
			actions.NewAction("open").Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				opened = append(opened, filament.Tenant[organization](ctx).ID)

				return nil, nil
			})),
		}))
	client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	for id, domain := range map[int]string{1: "office.example.org", 2: "studio.example.org"} {
		if _, err := db.Table("organizations").WhereEq("id", id).Update(client.Context(), db.Values{"slug": domain}); err != nil {
			t.Fatal(err)
		}
	}
	client.Get("http://office.example.org/app").AssertRedirect("/app/dashboard")
	methods := client.Get("http://office.example.org/app/dashboard").AssertOK().Prop[string]("page.methodsUrl")
	if !strings.HasPrefix(methods, "/app/dashboard?") {
		t.Fatalf("got %q, want a relative methods URL", methods)
	}
	action := call("open", "action", nil, nil)
	client.PostJSON("http://office.example.org"+methods, action).AssertOK()
	client.PostJSON("http://studio.example.org"+methods, action).AssertNotFound()
	client.Get("http://unknown.example.org/app/dashboard").AssertNotFound()
	assertJSONEqual(t, opened, []int64{1})
}

func TestTenantActionsRecheckMembershipMiddlewareAndRecordAccess(t *testing.T) {
	projects := filament.NewResource[tenantProject]()
	allowed := true
	var opened []any
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(projects).
		TenantMiddleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
			if filament.Tenant[organization](r).Slug != "north" {
				return web.Abort(403)
			}

			return next(r)
		})).Pages(filament.NewPage("projects").Content([]filament.Component{
		actions.NewAction("open").AuthorizeUsing(func(*filament.Context) error { return auth.Allow(allowed) }).
			Action(filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				record, err := projects.Find(ctx, ctx.Request().URL.Query().Get("project"))
				if err != nil {
					return nil, err
				}
				if record == nil {
					return nil, auth.DenyAsNotFound()
				}
				opened = append(opened, record.Key)

				return nil, nil
			})),
	}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	client.Get("/app/south/projects").AssertForbidden()
	client.Get("/app/west/projects").AssertNotFound()
	methods := client.Get("/app/north/projects?project=11").AssertOK().Prop[string]("page.methodsUrl")
	action := call("open", "action", nil, nil)
	client.PostJSON(methods, action).AssertOK()
	client.PostJSON(strings.Replace(methods, "project=11", "project=12", 1), action).AssertNotFound()
	allowed = false
	client.PostJSON(methods, action).AssertNotFound()
	allowed = true
	if _, err := db.Table("tenant_projects").WhereEq("id", 11).Update(client.Context(), db.Values{"organization_id": 2}); err != nil {
		t.Fatal(err)
	}
	client.PostJSON(methods, action).AssertNotFound()
	client.ActingAs(&tenantMember{ID: 7}).PostJSON(methods, action).AssertNotFound()
	assertJSONEqual(t, opened, []int64{11})
}

func TestTenantApprovalRequestsStayInTheTenantThatMadeThemEvenForASharedRecord(t *testing.T) {
	catalogue := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false)
	catalogue.Actions(actions.NewAction("mark").
		Schema([]filament.Component{forms.NewTextInput("note")}).
		RequiresApproval(actions.NewApproval().
			AuthorizeRequestUsing(func(context.Context, *tenantProject, actions.ApprovalTarget) error { return nil }).
			AuthorizeDecisionUsing(func(context.Context, *tenantProject, actions.ApprovalTarget) error { return nil })).
		Handler(func(_ context.Context, project *tenantProject, _ map[string]any) (*tenantProject, error) {
			return project, nil
		}))
	project := func() *filament.Subject {
		return filament.NewSubject[tenantProject]().ResolveUsing(func(ctx *filament.Context) (*tenantProject, error) {
			record, err := model.Find[tenantProject](ctx, 12)
			return &record, err
		})
	}
	mark, err := actions.Lookup(catalogue, "mark")
	if err != nil {
		t.Fatal(err)
	}
	mark.Subject(project())
	timeline := schemas.NewTimeline().Subject(project()).Sources([]filament.TimelineSource{actions.ApprovalsForRecord(catalogue)})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Resources(catalogue).
		Pages(filament.NewPage("review").Content([]filament.Component{mark, timeline}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	methods := func(tenant string) string {
		return client.Get("/app/" + tenant + "/review").AssertOK().Prop[string]("page.methodsUrl")
	}

	client.PostJSON(methods("north"), call("mark", "applySurface", map[string]any{
		"surface": "modal", "key": "modal", "mount": map[string]any{},
		"request": call("form", "submit", map[string]any{}, map[string]any{"note": "Recount"}),
	}, nil)).AssertOK().AssertJSONPath("result.outcome", "cancel")
	ids, err := db.Table("filament_approval_rounds").Pluck[string](client.Context(), "id")
	if err != nil || len(ids) != 1 {
		t.Fatalf("got the rounds %v (%v), want one", ids, err)
	}
	getTimeline := call("timeline", "getTimeline", nil, nil)
	client.PostJSON(methods("north"), getTimeline).AssertOK().AssertJSONCount("result.sources.0.entries", 1)
	client.PostJSON(methods("south"), getTimeline).AssertOK().AssertJSONCount("result.sources.0.entries", 0)
	client.PostJSON(methods("south"), call("timeline", "approvals:decide", map[string]any{"id": ids[0], "decision": "approve"}, nil)).
		AssertNotFound()
	if decisions, err := db.Table("filament_approval_rounds").WhereNotNull("decision").Count(client.Context()); err != nil || decisions != 0 {
		t.Fatalf("got %d decisions (%v), want the request still pending", decisions, err)
	}
}

func tenantRecordCount(resource filament.ResourceReader) filament.Component {
	return schemas.NewText(func(ctx *filament.Context) (string, error) {
		page, err := resource.Paginate(ctx)
		if err != nil {
			return "", err
		}

		total, _ := page.Total()

		return fmt.Sprint(total), nil
	})
}

func TestTenantResourceOverridesStayLocalWhenAStandaloneFormSavesTheSameModel(t *testing.T) {
	for _, test := range []struct {
		name, other               string
		organizationID, sponsorID int64
	}{
		{name: "inferred ownership", other: "sponsor", organizationID: 1},
		{name: "explicit ownership", other: "organization", sponsorID: 1},
	} {
		t.Run(test.name, func(t *testing.T) {
			projects := filament.NewResource[tenantProject]()
			other := filament.NewResource[tenantProject]().Slug("other").TenantOwnershipRelationshipName(test.other)
			shared := filament.NewResource[tenantProject]().Slug("shared").ScopeToTenant(false)
			panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]()
			if test.sponsorID != 0 {
				panel.ScopeModelToTenantOwnershipRelationship[tenantProject]("sponsor")
			}
			policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
			panel.Resources(other, shared, projects).Pages(filament.NewPage("projects").Content([]filament.Component{
				tenantRecordCount(projects), tenantRecordCount(other), tenantRecordCount(shared),
				forms.NewForm("project").SubmitDirectly(true).Persistence(policy),
			}))
			client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
			seedTenants(t, client)
			methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
			client.WithHeader("X-Filament-Form", "project").PostJSON(methods, nil).AssertRedirect("/app/1/projects")
			client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": test.organizationID, "sponsor_id": test.sponsorID})
			client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "1").
				AssertProp("page.schema.1.props.content", "0").AssertProp("page.schema.2.props.content", "1")
			client.Get("/app/2/projects").AssertOK().AssertProp("page.schema.0.props.content", "0").
				AssertProp("page.schema.1.props.content", "0").AssertProp("page.schema.2.props.content", "1")
		})
	}
}

func TestTenantModelRegistrationUsesOnlyScopedResourcesAndIgnoresTheirLocalRelationship(t *testing.T) {
	for _, test := range []struct {
		name           string
		scoped         bool
		organizationID int64
	}{
		{name: "local override", scoped: true, organizationID: 1},
		{name: "shared resource only"},
	} {
		t.Run(test.name, func(t *testing.T) {
			projects := filament.NewResource[tenantProject]().TenantOwnershipRelationshipName("sponsor")
			policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
			panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Resources(projects).Tenant[organization]().
				Pages(filament.NewPage("projects").Content([]filament.Component{forms.NewForm("project").SubmitDirectly(true).Persistence(policy)}))
			projects.ScopeToTenant(test.scoped)
			client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
			seedTenants(t, client)
			methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
			client.WithHeader("X-Filament-Form", "project").PostJSON(methods, nil).AssertRedirect("/app/1/projects")
			client.AssertDatabaseHas("tenant_projects", db.Values{"organization_id": test.organizationID, "sponsor_id": 0})
		})
	}
}

func TestTenantPersistenceCreatesAndReadsThroughTheSameRelationship(t *testing.T) {
	for _, relationship := range []string{"owner", "organizations", "memberships"} {
		t.Run(relationship, func(t *testing.T) {
			projects := filament.NewResource[tenantProject]().TenantOwnershipRelationshipName("sponsor").WithoutTenantOwnershipRelationshipName()
			policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })
			panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantOwnershipRelationship(relationship).
				Resources(projects).Pages(filament.NewPage("projects").Content([]filament.Component{
				tenantRecordCount(projects),
				forms.NewForm("project").SubmitDirectly(true).Persistence(policy).Schema([]filament.Component{forms.NewTextInput("name")}),
			}))
			client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
			seedTenants(t, client)
			methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
			client.WithHeader("X-Filament-Form", "project").PostJSON(methods, map[string]any{"name": "Harbour"}).AssertRedirect("/app/1/projects")
			client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.content", "1")
			client.Get("/app/2/projects").AssertOK().AssertProp("page.schema.0.props.content", "0")
		})
	}
}

func TestTenantRepeatersFilterChildrenOfASharedParentBeforeCallbacksAndWrites(t *testing.T) {
	var counts []int
	var observed [][]any
	var replace bool
	projects := filament.NewModelPersistence[tenantProject]().
		ModifyQueryUsing(func(ctx *filament.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			count, err := query.Count(ctx)
			if err != nil {
				t.Error(err)
			}
			counts = append(counts, count)

			return model.Query[tenantProject]().WhereEq("name", "Pier").OrWhereEq("name", "Station")
		}).
		ModifyRecordsUsing(func(_ *filament.Context, records []tenantProject) ([]tenantProject, error) {
			observed = append(observed, model.Keys(records))
			if replace && len(records) > 0 {
				records[0].ID = 12
			}

			return records, nil
		})
	page := filament.NewPage("projects").Content([]filament.Component{
		forms.NewForm("form").Subject(filament.NewSubject[projectSponsor]().ResolveUsing(func(ctx *filament.Context) (*projectSponsor, error) {
			record, err := model.Find[projectSponsor](ctx, 3)

			return &record, err
		})).Persistence(filament.NewModelPersistence[projectSponsor]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
			forms.NewRepeater("projects").Relationship[projectSponsor, tenantProject]("Projects").RelationshipPersistence(projects).
				Schema([]filament.Component{forms.NewTextInput("name").Label(func(ctx *filament.Context) (string, error) {
					_, err := ctx.Subject[tenantProject]()

					return "Name", err
				})}),
		}),
	})
	var queries int
	client := newAppWithQueryListener(t, false, func(_ context.Context, query db.ExecutedQuery) {
		if strings.Contains(query.SQL, "tenant_projects") {
			queries++
		}
	},
		filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[tenantProject]().Pages(page),
		filament.NewPanel("shared").CanAccessPanel[tenantMember](true).Tenant[organization]().Pages(page),
	).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(),
		db.Values{"id": 11, "organization_id": 1, "sponsor_id": 3, "name": "Pier"},
		db.Values{"id": 13, "organization_id": 1, "sponsor_id": 3, "name": "Station"},
	); err != nil {
		t.Fatal(err)
	}
	queries = 0
	client.Get("/shared/1/projects").AssertOK()
	baseline := queries
	if err := db.Table("tenant_projects").Insert(client.Context(),
		db.Values{"id": 12, "organization_id": 2, "sponsor_id": 3, "name": "Pier"},
		db.Values{"id": 14, "organization_id": 1, "sponsor_id": 2, "name": "Station"},
	); err != nil {
		t.Fatal(err)
	}
	queries, counts, observed = 0, nil, nil
	methods := client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"projects": []string{"0", "1"}, "projects.0._record": 11, "projects.0.name": "Pier", "projects.1._record": 13, "projects.1.name": "Station",
	}).Prop[string]("page.methodsUrl")
	if queries != baseline || baseline == 0 {
		t.Fatalf("got %d project queries, want the same %d as the unscoped repeater", queries, baseline)
	}
	if len(counts) == 0 || len(observed) == 0 {
		t.Fatal("load did not run both relationship modifiers")
	}
	for _, count := range counts {
		if count != 2 {
			t.Fatalf("query modifier counted %d projects, want 2 for the current tenant and sponsor", count)
		}
	}
	for _, keys := range observed {
		assertJSONEqual(t, keys, []int64{11, 13})
	}
	observed = nil
	save := func(id int) *webtest.Response {
		return client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": map[string]any{
			"projects": []string{"first"}, "projects.first._record": id, "projects.first.name": "Station",
		}})
	}
	save(12).AssertNotFound()
	assertSubmitted(t, save(11))
	if len(observed) == 0 {
		t.Fatal("save did not run the record modifier")
	}
	for _, keys := range observed {
		if slices.Contains(keys, any(int64(12))) || slices.Contains(keys, any(int64(14))) {
			t.Fatalf("record modifier received unrelated projects: %v", keys)
		}
	}
	client.AssertDatabaseCount("tenant_projects", 3).
		AssertDatabaseHas("tenant_projects", db.Values{"id": 11, "name": "Station"}).
		AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "name": "Pier"}).
		AssertDatabaseHas("tenant_projects", db.Values{"id": 14, "name": "Station"})
	replace = true
	client.Get("/app/1/projects").AssertNotFound()
}

func TestTenantSingularRelationshipsFilterBeforeSelectingTheFirstRecord(t *testing.T) {
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[tenantProject]().
		Pages(filament.NewPage("projects").Content([]filament.Component{
			forms.NewForm("form").Subject(filament.NewSubject[projectSponsor]().ResolveUsing(func(*filament.Context) (*projectSponsor, error) {
				return &projectSponsor{ID: 3}, nil
			})).Persistence(filament.NewModelPersistence[projectSponsor]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
				schemas.NewSection("Featured").StatePath("featured").Relationship[projectSponsor, tenantProject]("Featured").Schema([]filament.Component{forms.NewTextInput("name")}),
			}),
		}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	if err := model.CreateMany(client.Context(), []tenantProject{{OrganizationID: 1, SponsorID: 3, Name: "Pier"}, {OrganizationID: 2, SponsorID: 3, Name: "Station"}}); err != nil {
		t.Fatal(err)
	}
	client.Get("/app/1/projects").AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"featured.name": "Pier"})
	client.Get("/app/2/projects").AssertOK().AssertProp("page.schema.0.props.state", map[string]any{"featured.name": "Station"})
}

func TestTenantRecursiveDeletionIgnoresRepeaterFiltersButKeepsOtherTenantsRecords(t *testing.T) {
	for name, child := range map[string]filament.Component{
		"has one": schemas.NewSection("Featured").Key("featured").StatePath("featured").Relationship[tenantProject, tenantProject]("Featured").Schema([]filament.Component{forms.NewTextInput("name")}),
		"has many": forms.NewRepeater("subprojects").Relationship[tenantProject, tenantProject]("Subprojects").
			RelationshipPersistence(filament.NewModelPersistence[tenantProject]().ModifyQueryUsing(func(_ *filament.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
				return query.WhereEq("name", "Published")
			})).Schema([]filament.Component{forms.NewTextInput("name")}),
	} {
		for _, protected := range []bool{false, true} {
			t.Run(fmt.Sprintf("%s/protected=%t", name, protected), func(t *testing.T) {
				form := forms.NewForm("form").ProtectAgainstConflicts(protected).Subject(filament.NewSubject[projectSponsor]().ResolveUsing(func(ctx *filament.Context) (*projectSponsor, error) {
					record, err := model.Find[projectSponsor](ctx, 3)

					return &record, err
				})).Persistence(filament.NewModelPersistence[projectSponsor]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
					forms.NewRepeater("projects").Relationship[projectSponsor, tenantProject]("Projects").Schema([]filament.Component{forms.NewTextInput("name"), child}),
				})
				panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[tenantProject]().
					Pages(filament.NewPage("projects").Content([]filament.Component{form}))
				client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
				seedTenants(t, client)
				if err := db.Table("tenant_projects").Insert(client.Context(),
					db.Values{"id": 11, "organization_id": 1, "sponsor_id": 3, "owner_id": 0, "name": "Parent"},
					db.Values{"id": 12, "organization_id": 2, "sponsor_id": 0, "owner_id": 11, "name": "South project"},
					db.Values{"id": 13, "organization_id": 1, "sponsor_id": 0, "owner_id": 11, "name": "Draft"},
				); err != nil {
					t.Fatal(err)
				}
				page := client.Get("/app/1/projects").AssertOK().AssertDontSee("South project")
				request := call("form", "submit", nil, map[string]any{"projects": []string{}})
				if protected {
					request["editBaseline"] = page.Prop[string]("page.schema.0.props.editBaseline")
				}
				// Changes to a different tenant's descendants cannot conflict with this deletion.
				if _, err := db.Table("tenant_projects").WhereEq("id", 12).Update(client.Context(), db.Values{"name": "Revised"}); err != nil {
					t.Fatal(err)
				}
				assertSubmitted(t, client.PostJSON(page.Prop[string]("page.methodsUrl"), request))
				client.AssertDatabaseCount("tenant_projects", 1).AssertDatabaseHas("tenant_projects", db.Values{"id": 12, "name": "Revised"})
			})
		}
	}
}

func TestTenantPersistenceAssociatesWritesAndRechecksOwnershipBeforeAuthorization(t *testing.T) {
	allowed := true
	policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(_ *filament.Context, operation filament.PersistenceOperation) error {
		return auth.Allow(operation == filament.PersistenceOperationRead || allowed)
	})
	form := func(subject *filament.Subject) *forms.Form {
		return forms.NewForm("project").SubmitDirectly(true).Subject(subject).Persistence(policy).
			Schema([]filament.Component{forms.NewTextInput("name"), forms.NewTextInput("sponsor_id")})
	}
	edit := filament.NewSubject[tenantProject]().ResolveUsing(func(ctx *filament.Context) (*tenantProject, error) {
		record, err := model.Find[tenantProject](ctx, ctx.Request().URL.Query().Get("id"))

		return &record, err
	})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		ScopeModelToTenantOwnershipRelationship[tenantProject]("sponsor").
		Pages(filament.NewPage("create").Content([]filament.Component{form(filament.NewSubject[tenantProject]())}),
			filament.NewPage("edit").Content([]filament.Component{form(edit)}))
	client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	methods := client.Get("/app/north/create").AssertOK().Prop[string]("page.methodsUrl")
	client.Get("/app/south/create").AssertOK()
	post := client.WithHeader("X-Filament-Form", "project")
	post.PostJSON(methods, map[string]any{"name": "Harbour", "sponsor_id": "2"}).AssertRedirect("/app/north/create")
	project, err := model.Query[tenantProject]().Sole(client.Context())
	if err != nil {
		t.Fatal(err)
	}
	if project.SponsorID != 1 || project.Name != "Harbour" {
		t.Fatalf("got %+v, want Harbour for the original tenant", project)
	}
	query := fmt.Sprintf("/edit?id=%d", project.ID)
	client.Get("/app/south" + query).AssertNotFound()
	methods = client.Get("/app/north" + query).AssertOK().Prop[string]("page.methodsUrl")
	allowed = false
	post.PostJSON(methods, map[string]any{"name": "Denied"}).AssertForbidden()
	allowed = true
	post.PostJSON(methods, map[string]any{"name": "North Pier", "sponsor_id": "2"}).AssertRedirect("/app/north" + query)
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": project.ID, "name": "North Pier", "sponsor_id": 1})
	if err := model.Update(client.Context(), &project, db.Values{"sponsor_id": 2}); err != nil {
		t.Fatal(err)
	}
	post.PostJSON(methods, map[string]any{"name": "Moved"}).AssertNotFound()
	client.AssertDatabaseHas("tenant_projects", db.Values{"id": project.ID, "name": "North Pier", "sponsor_id": 2})
}

func TestTenantPersistenceChecksReorderedRecordsBeforeRunningAfterCreate(t *testing.T) {
	called := false
	projects := filament.NewModelPersistence[tenantProject]().SaveUsing(func(ctx *filament.Context, _ struct{}) (*tenantProject, error) {
		record := &tenantProject{OrganizationID: 1, SponsorID: 3}

		return record, model.Create(ctx, record)
	}).AfterCreate(func(*filament.Context, map[string]any, *tenantProject) error {
		called = true

		return nil
	})
	form := forms.NewForm("form").Subject(filament.NewSubject[projectSponsor]().ResolveUsing(func(*filament.Context) (*projectSponsor, error) {
		return &projectSponsor{ID: 3}, nil
	})).Persistence(filament.NewModelPersistence[projectSponsor]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil })).Schema([]filament.Component{
		forms.NewRepeater("projects").Relationship[projectSponsor, tenantProject]("Projects").RelationshipPersistence(projects).
			OrderColumn("position").Schema([]filament.Component{forms.NewTextInput("name")}),
	})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().ScopeModelToTenant[tenantProject]().
		Pages(filament.NewPage("projects").Content([]filament.Component{form}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1}})
	seedTenants(t, client)
	methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
	client.PostJSON(methods, map[string]any{"component": "form", "method": "submit", "state": map[string]any{
		"projects": []string{"first"}, "projects.first.name": "Station",
	}}).AssertNotFound()
	client.AssertDatabaseCount("tenant_projects", 0)
	if called {
		t.Fatal("AfterCreate ran after the ordering hook moved the record to another tenant")
	}
}

func TestTenantPersistenceRollsBackACustomSaveOutsideTheTenant(t *testing.T) {
	policy := filament.NewModelPersistence[tenantProject]().AuthorizeUsing(func(*filament.Context, filament.PersistenceOperation) error { return nil }).
		SaveUsing(func(ctx *filament.Context, _ struct{}) (*tenantProject, error) {
			record := &tenantProject{OrganizationID: 2, SponsorID: 1}

			return record, model.Create(ctx, record)
		})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		ScopeModelToTenantOwnershipRelationship[tenantProject]("sponsor").
		ScopeModelToTenant[tenantProject]().Pages(filament.NewPage("projects").Content([]filament.Component{
		forms.NewForm("project").SubmitDirectly(true).Persistence(policy),
	}))
	client := newClient(t, panel).WithoutRedirects().ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	methods := client.Get("/app/1/projects").AssertOK().Prop[string]("page.methodsUrl")
	client.WithHeader("X-Filament-Form", "project").PostJSON(methods, nil).AssertNotFound()
	client.AssertDatabaseCount("tenant_projects", 0)
}

func TestTenantResourceTablesAndDataSourcesScopeRecordsUnlessTheResourceOptsOut(t *testing.T) {
	table := tables.NewTable().Columns(tables.NewTextColumn("id")).RecordURL(func(_ *filament.Context, record filament.Record) (string, error) {
		return fmt.Sprint("/projects/", record.Key), nil
	})
	projects := filament.NewResource[tenantProject]().Slug("projects").Table(table).DataSource(true)
	sponsored := filament.NewResource[tenantProject]().Slug("sponsored").TenantOwnershipRelationshipName("Sponsor").Table(table)
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Table(table)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).
		Resources(projects, sponsored, shared).Tenant[organization]().TenantSlugAttribute("slug").
		Pages(filament.NewPage("projects").Content([]filament.Component{projects.GetTable(), sponsored.GetTable(), shared.GetTable()}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	type read struct {
		Result struct {
			Records []struct {
				Key string `json:"key"`
			} `json:"records"`
		} `json:"result"`
	}
	for _, visit := range cases.Visits {
		data := strings.TrimSuffix(visit.Path, "/projects") + "/_data/projects"
		response := client.PostJSON(data, map[string]any{}).AssertStatus(visit.Status)
		if visit.Status != 200 {
			continue
		}
		var got []string
		for _, record := range response.JSON[struct {
			Records []struct {
				Key string `json:"key"`
			} `json:"records"`
		}]().Records {
			got = append(got, record.Key)
		}
		if diff := gocmp.Diff(tenantKeys(visit.Projects), got); diff != "" {
			t.Errorf("%s data source (-want +got):\n%s", data, diff)
		}
		client.PostJSON(data, map[string]any{"key": fmt.Sprint(visit.Sponsored[0])}).AssertNotFound()

		methods := client.Get(visit.Path).AssertOK().Prop[string]("page.methodsUrl")
		keys := func(component string) []string {
			page := client.PostJSON(methods, call(component, "getRecords", map[string]any{"page": 1}, nil)).AssertOK().JSON[read]()
			var keys []string
			for _, record := range page.Result.Records {
				keys = append(keys, record.Key)
			}

			return keys
		}
		if diff := gocmp.Diff(tenantKeys(visit.Projects), keys("projects")); diff != "" {
			t.Errorf("%s projects (-want +got):\n%s", visit.Path, diff)
		}
		if diff := gocmp.Diff(tenantKeys(visit.Sponsored), keys("sponsored")); diff != "" {
			t.Errorf("%s sponsored (-want +got):\n%s", visit.Path, diff)
		}
		if got := len(keys("catalogue")); got != visit.Catalogue {
			t.Errorf("%s: got %d catalogue records, want %d", visit.Path, got, visit.Catalogue)
		}
		client.PostJSON(methods, call("projects", "openRecord", map[string]any{"key": fmt.Sprint(visit.Projects[0])}, nil)).AssertOK()
		client.PostJSON(methods, call("projects", "openRecord", map[string]any{"key": fmt.Sprint(visit.Sponsored[0])}, nil)).AssertNotFound()
		for _, slug := range []string{"projects", "sponsored", "catalogue"} {
			path := strings.TrimSuffix(visit.Path, "/projects") + "/_schemas/resources/" + slug
			embed := client.GetJSON(path).AssertOK().JSON[struct {
				MethodsURL string `json:"methodsUrl"`
				Schema     []struct {
					Props struct {
						Records []map[string]any `json:"records"`
					} `json:"props"`
				} `json:"schema"`
			}]()
			request := call(slug, "getRecords", nil, nil)
			client.PostJSON(path, request).AssertNotFound()
			result := client.PostJSON(embed.MethodsURL, request).AssertOK().AssertJSONPath("result.records", embed.Schema[0].Props.Records).JSON[read]()
			var got []string
			for _, record := range result.Result.Records {
				got = append(got, record.Key)
			}
			if diff := gocmp.Diff(keys(slug), got); diff != "" {
				t.Errorf("%s embedded records (-want +got):\n%s", path, diff)
			}
		}
	}
}

func TestColumnSortsReceiveTheFilteredTenantQueryAndCannotReplaceIt(t *testing.T) {
	var seen []int64
	var widen func(*model.Builder[tenantProject]) *model.Builder[tenantProject]
	bySponsor := func(ctx context.Context, query *model.Builder[tenantProject], direction db.Direction) *model.Builder[tenantProject] {
		var err error
		seen, err = query.OrderBy("id").Pluck[int64](ctx, "id")
		if err != nil {
			t.Fatal(err)
		}
		if widen != nil {
			query = widen(query)
		}

		return query.OrderByDirection("sponsor_id", direction)
	}
	table := tables.NewTable().Columns(tables.NewTextColumn("sponsor_id").SortableQuery(bySponsor)).
		Filters([]filament.ListFilter{filters.NewTextFilter("sponsor_id")}).DefaultSort("sponsor_id").DefaultSortDirection(db.Desc)
	projects := filament.NewResource[tenantProject]().Slug("projects").Table(table)
	shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Table(table)
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").
		Resources(projects, shared).Pages(filament.NewPage("projects").Content([]filament.Component{projects.GetTable(), shared.GetTable()}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	for _, visit := range cases.Visits {
		if visit.Status != 200 {
			continue
		}
		methods := client.Get(visit.Path).AssertOK().Prop[string]("page.methodsUrl")
		ordered := slices.Clone(visit.Projects)
		slices.Reverse(ordered)
		for _, test := range []struct {
			component string
			matches   []int64
			ordered   []int64
		}{
			{"projects", visit.Projects, ordered},
			{"catalogue", []int64{11, 12, 13}, []int64{13, 11, 12}},
		} {
			seen = nil
			response := client.PostJSON(methods, call(test.component, "getRecords", nil, nil)).AssertOK().
				AssertJSONMissingPath("result.sorts").AssertJSONPath("result.total", len(test.matches))
			if !slices.Equal(seen, test.matches) {
				t.Fatalf("got %v in the sort query, want %v", seen, test.matches)
			}
			for index, key := range test.ordered {
				response.AssertJSONPath(fmt.Sprintf("result.records.%d.key", index), fmt.Sprint(key))
			}
		}
		filtered := call("catalogue", "getRecords", map[string]any{"filters": map[string]string{"sponsor_id": "2"}}, nil)
		client.PostJSON(methods, filtered).AssertOK().AssertJSONPath("result.total", 1).AssertJSONPath("result.records.0.key", "11")
		if !slices.Equal(seen, []int64{11}) {
			t.Fatalf("got %v in the filtered sort query, want [11]", seen)
		}
		widen = func(query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
			return query.OrWhere("id", ">", 0)
		}
		client.PostJSON(methods, filtered).AssertInternalServerError()
		widen = func(*model.Builder[tenantProject]) *model.Builder[tenantProject] { return model.Query[tenantProject]() }
		client.PostJSON(methods, call("projects", "getRecords", nil, nil)).AssertInternalServerError()
		widen = nil
	}
}

func TestTenantAndResourceRestrictionsStayOutsideFilterBaseQueryAndQuery(t *testing.T) {
	// A new builder drops every condition on the one the callback receives.
	escape := func(_ context.Context, _ *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		return model.Query[tenantProject]().WhereEq("id", 11).OrWhere("id", ">", 11)
	}
	published := func(_ context.Context, query *model.Builder[tenantProject]) *model.Builder[tenantProject] {
		return query.Where("id", "!=", 13)
	}
	for method, filter := range map[string]*filters.Filter{
		"BaseQuery": filters.NewFilter("all").BaseQuery[tenantProject](escape),
		"Query":     filters.NewFilter("all").Query[tenantProject](escape),
	} {
		t.Run(method, func(t *testing.T) {
			list := filament.NewRecordList().Filters([]filament.ListFilter{filter})
			projects := filament.NewResource[tenantProject]().Slug("projects").List(list).ModifyQueryUsing(published)
			shared := filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).List(list).ModifyQueryUsing(published)
			keys := func(resource filament.ResourceReader) filament.Component {
				return schemas.NewText(func(ctx *filament.Context) (string, error) {
					page, err := resource.Paginate(ctx, filament.ListOptions{Filters: map[string]any{"all": true}})
					if err != nil {
						return "", err
					}
					var keys []any
					for _, item := range page.Items() {
						keys = append(keys, item.Key)
					}

					return fmt.Sprint(keys), nil
				})
			}
			panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).
				Resources(projects, shared).Tenant[organization]().TenantSlugAttribute("slug").
				Pages(filament.NewPage("projects").Content([]filament.Component{keys(projects), keys(shared)}))
			client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
			cases := seedTenants(t, client)
			if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
				t.Fatal(err)
			}
			client.Get("/app/north/projects").AssertOK().
				AssertProp("page.schema.0.props.content", "[11]").
				AssertProp("page.schema.1.props.content", "[11 12]")
		})
	}
}

func TestTenantResourceAPIAndOpenAPIDocumentUseTheTenantRoute(t *testing.T) {
	attributes := []filament.ResourceAttribute{filament.NewAttribute("sponsor_id")}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").OpenAPI(true).
		Resources(
			filament.NewResource[tenantProject]().Slug("projects").Attributes(attributes).API(true),
			filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Attributes(attributes).API(true),
		)
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}}).WithHeader("Accept", apiMediaType)
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	type document struct {
		Data []struct {
			ID string `json:"id"`
		} `json:"data"`
	}
	ids := func(path string) []string {
		var ids []string
		for _, resource := range client.Get(path).AssertOK().JSON[document]().Data {
			ids = append(ids, resource.ID)
		}

		return ids
	}
	for _, visit := range cases.Visits {
		tenant := strings.Split(visit.Path, "/")[2]
		response := client.Get("/api/app/" + tenant + "/projects").AssertStatus(visit.Status)
		if visit.Status != 200 {
			continue
		}
		var got []string
		for _, resource := range response.JSON[document]().Data {
			got = append(got, resource.ID)
		}
		if diff := gocmp.Diff(tenantKeys(visit.Projects), got); diff != "" {
			t.Errorf("%s (-want +got):\n%s", tenant, diff)
		}
		if got := len(ids("/api/app/" + tenant + "/catalogue")); got != visit.Catalogue {
			t.Errorf("%s: got %d catalogue records, want %d", tenant, got, visit.Catalogue)
		}
		client.Get(fmt.Sprint("/api/app/", tenant, "/projects/", visit.Projects[0])).AssertOK()
		client.Get(fmt.Sprint("/api/app/", tenant, "/projects/", visit.Sponsored[0])).AssertNotFound()
	}
	client.Get("/api/app/projects").AssertNotFound()
	openAPI := client.WithHeader("Accept", "application/json").Get("/api/app/north/openapi.json").AssertOK().
		AssertJSONPath("paths./api/app/{tenant}/projects.get.parameters.0", map[string]any{
			"name": "tenant", "in": "path", "required": true, "schema": map[string]any{"type": "string"},
		})
	paths := openAPI.JSON[struct {
		Paths map[string]any `json:"paths"`
	}]().Paths
	for _, path := range []string{"/api/app/{tenant}/projects", "/api/app/{tenant}/projects/{key}"} {
		if paths[path] == nil {
			t.Errorf("got paths %v, want %s", slices.Collect(maps.Keys(paths)), path)
		}
	}
}

func tenantKeys(keys []int64) []string {
	texts := make([]string, len(keys))
	for index, key := range keys {
		texts[index] = fmt.Sprint(key)
	}

	return texts
}

func TestResourceToolsCarryTheTenantIntoEveryCallWithoutPages(t *testing.T) {
	attributes := []filament.ResourceAttribute{filament.NewAttribute("sponsor_id"), filament.NewAttribute("name")}
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().TenantSlugAttribute("slug").Pages().
		Resources(
			filament.NewResource[tenantProject]().Slug("projects").Attributes(attributes).Actions(actions.NewCreateAction(), actions.NewEditAction()),
			filament.NewResource[tenantProject]().Slug("catalogue").ScopeToTenant(false).Attributes(attributes),
		)
	client := newClient(t, panel)
	cases := seedTenants(t, client)
	if err := db.Table("tenant_projects").Insert(client.Context(), cases.Projects...); err != nil {
		t.Fatal(err)
	}
	runner := newToolRunner(client)
	ctx := auth.WithUser(client.Context(), &tenantMember{ID: 7, Memberships: []int64{1, 2}})
	resources := agents.NewResourceTools().Resource("projects", "read", "list", "create", "update").Resource("catalogue", "list")
	tenant := func(slug string) *organization {
		found, err := model.Query[organization]().WhereEq("slug", slug).Get(ctx)
		if err != nil {
			t.Fatal(err)
		}
		if len(found) == 0 {
			return nil
		}

		return &found[0]
	}
	call := func(tenant *organization, name string, arguments map[string]any) map[string]any {
		t.Helper()
		tools, err := resources.TenantTools(ctx, "app", tenant)
		if err != nil {
			t.Fatal(err)
		}
		output, failed := runner.run(ctx, t, tools, name, arguments)
		if failed {
			t.Fatalf("%s failed: %v", name, output)
		}

		return output
	}
	ids := func(document map[string]any) []string {
		var ids []string
		for _, record := range document["data"].([]any) {
			ids = append(ids, record.(map[string]any)["id"].(string))
		}

		return ids
	}
	status := func(document map[string]any) any {
		problems, _ := document["errors"].([]any)
		if len(problems) == 0 {
			return nil
		}

		return problems[0].(map[string]any)["status"]
	}

	for _, visit := range cases.Visits {
		organization := tenant(strings.Split(visit.Path, "/")[2])
		if visit.Status != 200 {
			if organization == nil {
				continue
			}
			if _, err := resources.TenantTools(ctx, "app", organization); web.StatusOf(err) != http.StatusNotFound {
				t.Errorf("%s: got %v, want a tenant the user can't access not to be found", visit.Path, err)
			}

			continue
		}
		if diff := gocmp.Diff(tenantKeys(visit.Projects), ids(call(organization, "projects_list", map[string]any{}))); diff != "" {
			t.Errorf("%s (-want +got):\n%s", visit.Path, diff)
		}
		if got := len(ids(call(organization, "catalogue_list", map[string]any{}))); got != visit.Catalogue {
			t.Errorf("%s: got %d catalogue records, want %d", visit.Path, got, visit.Catalogue)
		}
		if read := call(organization, "projects_read", map[string]any{"key": fmt.Sprint(visit.Projects[0])}); read["data"] == nil {
			t.Errorf("%s: got %v, want the tenant's project", visit.Path, read)
		}
		if got := status(call(organization, "projects_read", map[string]any{"key": fmt.Sprint(visit.Sponsored[0])})); got != "404" {
			t.Errorf("%s: got %v reading another tenant's project, want 404", visit.Path, got)
		}
	}

	north, south := tenant("north"), tenant("south")
	if created := call(north, "projects_create", map[string]any{"attributes": map[string]any{"name": "Atlas"}}); factAt(created, "meta.outcome") != "success" {
		t.Fatalf("got %v, want a created project", created)
	}
	client.AssertDatabaseHas("tenant_projects", db.Values{"name": "Atlas", "organization_id": 1})
	if got := status(call(south, "projects_update", map[string]any{"key": "11", "attributes": map[string]any{"name": "Orion"}})); got != "404" {
		t.Fatalf("got %v updating another tenant's project, want 404", got)
	}
	client.AssertDatabaseMissing("tenant_projects", db.Values{"name": "Orion"})
	if _, err := resources.Tools(ctx, "app"); err == nil || !strings.Contains(err.Error(), "pass the tenant") {
		t.Fatalf("got %v, want an error asking for the tenant", err)
	}
}

func TestPagelessResourceToolsRunTheTenantRouteStackOnEveryCall(t *testing.T) {
	failure := errors.New("the ledger store at 10.0.0.7 is down")
	access, stopPanel, refuseTenant := true, false, false
	var tenantRuns []string
	attributes := []filament.ResourceAttribute{filament.NewAttribute("sponsor_id"), filament.NewAttribute("name")}
	ledgers := filament.NewDataSource().Name("ledgers").Attributes(dataCountryAttributes).
		Records(func(*filament.Context, filament.DataSourceOptions) ([]filament.Record, error) { return nil, failure })
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](func(*tenantMember) bool { return access }).
		Tenant[organization]().TenantSlugAttribute("slug").Pages().
		Middleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
			// Stops the call without running it or refusing it.
			if stopPanel {
				return web.NoContent()
			}

			return next(r)
		})).
		TenantMiddleware(web.MiddlewareFunc(func(r *web.Request, next web.Next) *web.Response {
			tenantRuns = append(tenantRuns, filament.Tenant[organization](r).Slug)
			if refuseTenant {
				return web.Fail(auth.Allow(false))
			}

			return next(r)
		})).
		Resources(
			filament.NewResource[tenantProject]().Slug("projects").Attributes(attributes),
			filament.NewResourceFromSource(ledgers),
		)
	client := newClient(t, panel)
	seedTenants(t, client)
	member := &tenantMember{ID: 7, Memberships: []int64{1, 2}}
	ctx := auth.WithUser(client.Context(), member)
	north, err := model.Query[organization]().WhereEq("slug", "north").First(ctx)
	if err != nil {
		t.Fatal(err)
	}
	tools, err := agents.NewResourceTools().Resource("projects", "list").Resource("ledgers", "list").TenantTools(ctx, "app", &north)
	if err != nil {
		t.Fatal(err)
	}
	runner := newToolRunner(client)
	status := func(name string) any {
		t.Helper()
		output, rejected := runner.run(ctx, t, tools, name, map[string]any{})
		if rejected {
			t.Fatalf("%s was rejected: %v", name, output)
		}
		problems, _ := output["errors"].([]any)
		if len(problems) == 0 {
			return nil
		}
		if strings.Contains(fmt.Sprint(output), "10.0.0.7") {
			t.Errorf("%s: the model received the failure: %v", name, output)
		}

		return problems[0].(map[string]any)["status"]
	}

	if got := status("projects_list"); got != nil {
		t.Fatalf("got %v, want the tenant's projects", got)
	}
	// A server error reaches the model as the API's generic document.
	if got := status("ledgers_list"); got != "500" {
		t.Fatalf("got %v, want a server error", got)
	}
	client.AssertReported(failure)
	if !slices.Equal(tenantRuns, []string{"north", "north", "north"}) {
		t.Fatalf("got tenant middleware runs %q, want one when resolving and one for each call", tenantRuns)
	}

	stopPanel = true
	if got := status("projects_list"); got != "403" {
		t.Errorf("got %v when panel middleware stopped the call, want 403", got)
	}
	stopPanel = false
	refuseTenant = true
	if got := status("projects_list"); got != "403" {
		t.Errorf("got %v when tenant middleware refused the call, want 403", got)
	}
	refuseTenant = false
	// The guard hands out shallow copies of the user, which share this slice.
	member.Memberships[0] = 3
	// As on the API's tenant route, a tenant the user no longer belongs to isn't found.
	if got := status("projects_list"); got != "404" {
		t.Errorf("got %v after the membership was revoked, want 404", got)
	}
	member.Memberships[0] = 1
	access = false
	if got := status("projects_list"); got != "403" {
		t.Errorf("got %v after panel access was revoked, want 403", got)
	}
	// Neither the stopped call nor the revoked membership reached the tenant middleware.
	if !slices.Equal(tenantRuns, []string{"north", "north", "north", "north"}) {
		t.Errorf("got tenant middleware runs %q", tenantRuns)
	}
	access = true
	if got := status("projects_list"); got != nil {
		t.Errorf("got %v once access returned, want the tenant's projects", got)
	}
}

type tenantTask struct {
	ID        int64
	ProjectID *int64
	Project   *tenantProject `model:"belongs_to,foreign_key=project_id"`
}

func TestSelectFilterRelationshipMatchesOnlyTheTenantsRelatedRecords(t *testing.T) {
	table := tables.NewTable().Query[tenantTask](model.Query[tenantTask]()).Key("tasks").Columns(tables.NewTextColumn("id")).
		Filters([]filament.ListFilter{filters.NewSelectFilter("project").Multiple(true).
			Relationship[tenantTask, tenantProject]("Project", "name").
			AuthorizeOptionUsing(func(*filament.Context, *tenantProject) error { return nil }).
			EmptyRelationshipOption(true)})
	panel := filament.NewPanel("app").CanAccessPanel[tenantMember](true).Tenant[organization]().
		ScopeModelToTenantOwnershipRelationship[tenantProject]("organization").
		Pages(filament.NewPage("tasks").Content([]filament.Component{table}))
	client := newClient(t, panel).ActingAs(&tenantMember{ID: 7, Memberships: []int64{1, 2}})
	seedTenants(t, client)
	ctx := client.Context()
	if err := schema.Create(ctx, "tenant_tasks", func(table *schema.Blueprint) {
		table.ID()
		table.Integer("project_id").Nullable()
	}); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("tenant_projects").Insert(ctx,
		db.Values{"id": 11, "name": "Oak", "organization_id": 1},
		db.Values{"id": 12, "name": "Ash", "organization_id": 2},
	); err != nil {
		t.Fatal(err)
	}
	if err := db.Table("tenant_tasks").Insert(ctx, db.Values{"id": 1, "project_id": 11}, db.Values{"id": 2, "project_id": 12}, db.Values{"id": 3, "project_id": nil}); err != nil {
		t.Fatal(err)
	}
	methods := client.Get("/app/1/tasks").AssertOK().Prop[string]("page.methodsUrl")
	read := func(project ...string) *webtest.Response {
		return client.PostJSON(methods, call("tasks", "getRecords", map[string]any{"filters": map[string]any{"project": project}}, nil))
	}

	assertRecordKeys(t, read("11").AssertOK(), "1")
	// Another tenant's project counts as no project.
	assertRecordKeys(t, read("__empty").AssertOK(), "2", "3")
	read("12").AssertStatus(422)
}
