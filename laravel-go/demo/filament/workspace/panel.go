// Package workspace is the organization panel.
package workspace

import (
	"context"
	"net/url"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"
	"go.laravel.com/str"
	"go.laravel.com/urls"

	"app/models"
)

func Panel() *filament.Panel {
	templates := filament.NewResource[models.ProjectTemplate]().
		ScopeToTenant(false).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
	projectList := filament.NewResource[models.Project]().
		AuthorizeCreateUsing(func(ctx context.Context) error {
			return auth.Allow(models.CurrentUser(ctx).IsAdmin)
		}).
		Form(projectFields()).
		Actions(actions.NewCreateAction().
			MutateDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
				data["owner"] = auth.ID(ctx)
				return data, nil
			}).
			SuccessRedirectURL(func(ctx *filament.Context) (string, error) {
				project, err := ctx.Subject[models.Project]()
				if err != nil {
					return "", err
				}
				link, err := urls.Route(ctx, "filament.workspace.pages.projects", "tenant", filament.Tenant[models.Organization](ctx), "project", project.ID)
				if err != nil {
					return "", err
				}
				editor, err := url.Parse(link)
				if err != nil {
					return "", err
				}

				return editor.RequestURI(), nil
			}).
			PreserveFormDataWhenCreatingAnother([]string{"brief.summary"})).
		Attributes(ProjectAttributes).
		RecordTitleAttribute("name").
		Relationships(filament.NewRelationship[models.ProjectBrief]("brief")).
		Lists(map[string]*filament.RecordList{
			"briefed": filament.NewRecordList().ModifyQueryUsing(func(_ context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
				return query.Has("brief")
			}),
		}).
		DataSource(func(source *filament.DataSource) *filament.DataSource {
			return source.
				Lists("briefed").
				Only("name", "created_at", "brief.summary")
		}).
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name").Sortable(true)).
			EmptyStateHeading("No projects"))
	create, err := actions.Lookup(projectList, "create")
	if err != nil {
		panic(err)
	}
	projectList.Pages(map[string]*filament.Page{
		"index": filament.NewListRecords("/list").
			Title("Project list").
			NavigationLabel("Project list").
			Tabs(
				filament.NewListTab("all").Label("All projects").Icon(filament.HeroiconOutlinedFolder).Badge(),
				filament.NewListTab("briefed").Label("With brief").List("briefed").Icon(filament.HeroiconOutlinedDocumentText).Badge(),
				filament.NewListTab("unbriefed").Label("Without brief").ModifyQueryUsing(func(_ context.Context, query *model.Builder[models.Project]) *model.Builder[models.Project] {
					return query.DoesntHave("brief")
				}).Badge(),
			).
			HeaderActions(create, actions.NewAction("openEditor").Label("Open project editor").Color(filament.ColorGray).
				URL(func(ctx *filament.Context) (string, error) {
					return urls.Route(ctx, "filament.workspace.pages.projects", "tenant", filament.Tenant[models.Organization](ctx))
				})),
		"create": filament.NewCreateRecord("/create"),
	})

	return filament.NewPanel("workspace").
		BrandName("Workspace").
		TopNavigation(true).
		Login[models.User]().
		CanAccessPanel(true).
		MultiFactorAuthentication(filament.NewAppAuthentication[models.User]().Recoverable(true)).
		LoginPage(func(page *filament.LoginPage) {
			page.Email.HelperText("Demo: admin@example.com / password")
		}).
		Tenant[models.Organization]().
		TenantSlugAttribute("slug").
		TenantRegistration(func(page *filament.RegisterTenant[models.Organization]) {
			page.Label("Create workspace").RedirectURL(func(ctx *filament.Context) (string, error) {
				tenant, err := ctx.Subject[models.Organization]()
				if err != nil {
					return "", err
				}

				return projectList.URL().Tenant(tenant).Absolute(false).Build(ctx)
			})
			page.Persistence.
				Value("user_id", func(ctx *filament.Context) (any, error) { return models.CurrentUser(ctx).ID, nil }).
				Value("slug", func(*filament.Context) (any, error) { return str.ULID(), nil })
		}).
		TenantProfile(func(page *filament.EditTenantProfile[models.Organization]) {
			page.Label("Workspace profile")
		}).
		SearchableTenantMenu(true).
		TenantMenuItems(actions.NewAction("workspaces").Icon(filament.HeroiconSquares2x2).URL("/app/organizations").
			Visible(func(ctx *filament.Context) (bool, error) { return models.CurrentUser(ctx).IsAdmin, nil })).
		Resources(projectList, templates).
		Pages(projects(projectList, templates), filament.NewPage("inbox").Content([]filament.Component{
			schemas.NewInbox().Sources(followUpCalls),
		}), filament.NewPage("views").Title("Browser views").Content([]filament.Component{ProjectViews{}}))
}
