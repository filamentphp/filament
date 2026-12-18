// Package workspace is the organization panel.
package workspace

import (
	"github.com/filamentphp/filament-laravel-go"

	"app/models"
)

func Panel() *filament.Panel {
	templates := filament.NewResource[models.ProjectTemplate]().
		ScopeToTenant(false).
		Attributes([]filament.ResourceAttribute{filament.NewAttribute("name")})

	return filament.NewPanel("workspace").
		BrandName("Workspace").
		Login[models.User]().
		CanAccessPanel(true).
		LoginPage(func(page *filament.LoginPage) {
			page.Email.HelperText("Demo: admin@example.com / password")
		}).
		Tenant[models.Organization]().
		TenantSlugAttribute("slug").
		Resources(filament.NewResource[models.Project](), templates).
		Pages(projects(templates))
}
