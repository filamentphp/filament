// Package workspace is the organization panel.
package workspace

import (
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/actions"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/urls"

	"app/models"
)

func Panel() *filament.Panel {
	templates := filament.NewResource[models.ProjectTemplate]().
		ScopeToTenant(false).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})
	projectList := filament.NewResource[models.Project]().
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("name").Sortable(true)).
			EmptyStateHeading("No projects")).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/list").
				Title("Project list").
				NavigationLabel("Project list").
				HeaderActions(actions.NewAction("openEditor").Label("Open project editor").
					URL(func(ctx *filament.Context) (string, error) {
						return urls.Route(ctx, "filament.workspace.pages.projects", "tenant", filament.Tenant[models.Organization](ctx))
					})),
		})

	return filament.NewPanel("workspace").
		BrandName("Workspace").
		Login[models.User]().
		CanAccessPanel(true).
		LoginPage(func(page *filament.LoginPage) {
			page.Email.HelperText("Demo: admin@example.com / password")
		}).
		Tenant[models.Organization]().
		TenantSlugAttribute("slug").
		Resources(projectList, templates).
		Pages(projects(templates))
}
