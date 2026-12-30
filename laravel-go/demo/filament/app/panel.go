// Package app is the app panel, which only logged-in users can open.
package app

import (
	"context"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/tables"
	"go.laravel.com/auth"
	"go.laravel.com/model"

	"app/models"
)

func Panel(workspaces *filament.Panel, countries *filament.DataSource) *filament.Panel {
	templates := filament.NewResource[models.ProjectTemplate]().
		Table(tables.NewTable().Columns(tables.NewTextColumn("name").Sortable(true)).DefaultSort("name")).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Subheading("These templates are shared across all workspaces."),
		})
	organizations := filament.NewResource[models.Organization]().
		ModelLabel("workspace").
		AuthorizeResourceUsing(func(ctx context.Context) error {
			return auth.Allow(models.CurrentUser(ctx).IsAdmin)
		}).
		ModifyQueryUsing(func(ctx context.Context, query *model.Builder[models.Organization]) *model.Builder[models.Organization] {
			return query.WhereBelongsTo(models.CurrentUser(ctx), "user")
		}).
		Table(tables.NewTable().
			Columns(tables.NewTextColumn("slug").Label("Workspace").Sortable(true)).
			DefaultSort("slug").
			RecordURL(func(ctx *filament.Context, record filament.Record) (string, error) {
				projects, err := workspaces.Resource("projects")
				if err != nil {
					return "", err
				}

				return projects.URL().Tenant(models.Organization{Slug: record.Attributes["slug"].(string)}).Build(ctx)
			})).
		Pages(map[string]*filament.Page{
			"index": filament.NewListRecords("/").Subheading("Select a workspace to view its projects."),
		})

	return filament.NewPanel("app").
		BrandName("App").
		SidebarFullyCollapsibleOnDesktop(true).
		Middleware(auth.Authenticate{}).
		Resources(templates, organizations, filament.NewResourceFromSource(countries).
			Table(tables.NewTable().
				Columns(tables.NewTextColumn("name"), tables.NewTextColumn("region")).
				Poll(10*time.Second)).
			Pages(map[string]*filament.Page{"index": filament.NewListRecords("/")})).
		Pages(filament.NewPage("dashboard"), posts())
}
