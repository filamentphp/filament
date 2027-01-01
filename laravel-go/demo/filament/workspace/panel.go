// Package workspace is the organization panel.
package workspace

import (
	"context"
	"fmt"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/filters"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/infolists"
	"github.com/filamentphp/filament-laravel-go/schemas"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/lang"
	"go.laravel.com/model"
	"go.laravel.com/str"
	"go.laravel.com/urls"

	"app/models"
)

func Panel() *filament.Panel {
	templates := sharedTemplates()
	tasks := tables.NewTable().Columns(tables.NewTextColumn("position").Sortable(true), tables.NewTextColumn("name").Sortable(true)).
		Filters([]filament.ListFilter{filters.NewTextFilter("name")}).PersistFiltersInSession(true)
	projectList := filament.NewResource[models.Project]().
		Relations(
			filament.NewRelationManager[models.Project, models.Task]("tasks").Key("tasks").Table(tasks),
			filament.NewRelationManager[models.Project, models.ProjectTemplate]("templates").Key("templates").RelatedResource(templates),
		).
		AuthorizeCreateUsing(func(ctx context.Context) error {
			return auth.Allow(models.CurrentUser(ctx).IsAdmin)
		}).
		AuthorizeEditUsing(func(ctx context.Context, _ *models.Project) error {
			return auth.Allow(models.CurrentUser(ctx).IsAdmin)
		}).
		Infolist(filament.NewSchema(
			schemas.NewSection("Project details").Schema(filament.NewSchema(
				infolists.NewTextEntryFromAttribute(ProjectName),
				infolists.NewTextEntryFromAttribute(ProjectCreatedAt).DateTime(),
			)).Columns(2),
		)).
		Form(projectFields()).
		Actions(
			actions.NewCreateAction().
				MutateDataUsing(func(ctx *filament.Context, data map[string]any) (map[string]any, error) {
					data["owner"] = auth.ID(ctx)
					return data, nil
				}).
				PreserveFormDataWhenCreatingAnother([]string{"brief.summary"}),
			actions.NewEditAction(),
		).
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
		})
	projectList.Table(tables.NewTable().
		Columns(tables.NewTextColumn("name").Sortable(true)).
		Filters([]filament.ListFilter{
			// Templates are shared across all workspaces, so every member may filter by any of them.
			filters.NewSelectFilter("templates").
				Relationship[models.Project, models.ProjectTemplate]("Templates", "name").
				AuthorizeOptionUsing(func(*filament.Context, *models.ProjectTemplate) error { return nil }).
				EmptyRelationshipOption(true).
				EmptyRelationshipOptionLabel(func(ctx context.Context) (string, error) { return lang.Get(ctx, "No template"), nil }).
				Multiple(true).
				Searchable(true).
				Preload(true),
		}).
		EmptyStateHeading("No projects"))
	create, err := actions.Lookup(projectList, "create")
	if err != nil {
		panic(err)
	}
	// Tasks reach the workspace through their project. The project's tasks page lists them, and each task opens under its project.
	taskResource := filament.NewResource[models.Task]().
		ParentResource(projectList).
		ScopeToTenant(false).
		RecordTitleAttribute("name").
		Table(tasks).
		Form(filament.NewSchema(forms.NewTextInput("name").Label("Task name").Required(true).MaxLength(100))).
		Actions(actions.NewCreateAction(), actions.NewEditAction()).
		Pages(map[string]*filament.Page{
			"create": filament.NewCreateRecord("/create"),
			"edit":   filament.NewEditRecord("/{record}/edit"),
		})
	// The tasks table appears on a project's pages, so each link stays under that project.
	tasks.RecordURL(func(ctx *filament.Context, record filament.Record) (string, error) {
		return taskResource.URL().Page("edit").Record(record).Build(ctx)
	})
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
		"view":   filament.NewViewRecord("/{record}").CombinedRelationManagerTabsWithContent(true),
		"tasks": filament.NewManageRelatedRecords("/{record}/tasks").Relationship[models.Project, models.Task]("tasks").RelatedResource(taskResource).
			HeaderActions(actions.NewAction("createTask").Label("New task").
				URL(func(ctx *filament.Context) (string, error) {
					project, err := ctx.Subject[models.Project]()
					if err != nil {
						return "", err
					}

					return taskResource.URL().Page("create").Parent("project", project).Build(ctx)
				})),
		"edit": filament.NewEditRecord("/{record}/edit").HeaderActions(
			actions.NewReplicateAction().Color(filament.ColorGray).
				Schema(projectFields()).
				MutateRecordDataUsing(func(_ *filament.Context, data map[string]any) (map[string]any, error) {
					data["name"] = fmt.Sprint(data["name"], " (copy)")
					return data, nil
				}),
			actions.NewAction("refresh").Label("Refresh").Color(filament.ColorGray).RefreshForm("edit"),
			actions.NewAction("summary").Label("Summary").Color(filament.ColorGray).URL(projectPageURL(projectList, "summary")),
			actions.NewAction("tasks").Label("View tasks").Color(filament.ColorGray).
				Visible(func(ctx *filament.Context) (bool, error) {
					project, err := ctx.Subject[models.Project]()
					if err != nil {
						return false, err
					}

					return projectList.CanAccessRecordPage(ctx, "tasks", project)
				}).
				URL(projectPageURL(projectList, "tasks")),
		),
		"brief": filament.NewEditRecord("/{record}/edit/brief").
			NavigationLabel("Brief").
			NavigationIcon(filament.HeroiconOutlinedDocumentText).
			Form(filament.NewSchema(briefSection())),
		"summary": filament.NewRecordPage("/{record}/summary").
			NavigationIcon(filament.HeroiconOutlinedClipboardDocumentList).
			HeaderActions(actions.NewAction("editBrief").Label("Edit brief").
				Visible(func(ctx *filament.Context) (bool, error) {
					project, err := ctx.Subject[models.Project]()
					if err != nil {
						return false, err
					}

					return projectList.CanEdit(ctx, project)
				}).
				URL(projectPageURL(projectList, "brief"))).
			Content(filament.NewSchema(schemas.NewText(briefSummary))),
	}).
		RecordSubNavigation("view", "edit", "brief", "summary", "tasks").
		SubNavigationPosition(filament.SubNavigationPositionTop)

	return filament.NewPanel("workspace").
		BrandName("Workspace").
		TopNavigation(true).
		UnsavedChangesAlerts(true).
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
		Resources(projectList, taskResource, templates).
		Pages(projects(projectList, templates), filament.NewPage("inbox").Content([]filament.Component{
			schemas.NewInbox().Sources(followUpCalls),
		}), filament.NewPage("views").Title("Browser views").Content([]filament.Component{ProjectViews{}}))
}

// sharedTemplates opens a view dialog when a row is clicked, and Edit links admins to the full edit page.
func sharedTemplates() *filament.Resource[models.ProjectTemplate] {
	templates := filament.NewResource[models.ProjectTemplate]().
		ScopeToTenant(false).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name"), filament.NewAttribute("created_at")}).
		RecordTitleAttribute("name").
		AuthorizeEditUsing(func(ctx context.Context, _ *models.ProjectTemplate) error {
			return auth.Allow(models.CurrentUser(ctx).IsAdmin)
		}).
		Form(filament.NewSchema(forms.NewTextInput("name").Required(true).MaxLength(100))).
		Infolist(filament.NewSchema(
			infolists.NewTextEntry("name"),
			infolists.NewTextEntry("created_at").Label("Created").DateTime(),
		)).
		Actions(actions.NewViewAction(), actions.NewEditAction())
	view, err := actions.Lookup(templates, "view")
	if err != nil {
		panic(err)
	}

	edit, err := actions.Lookup(templates, "edit")
	if err != nil {
		panic(err)
	}

	return templates.
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name").Sortable(true)).
			RecordActions(view, edit)).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Subheading("Templates are shared across all workspaces."),
			"edit":  filament.NewEditRecord("/{record}/edit"),
		})
}
