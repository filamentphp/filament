package bootstrap

import (
	"context"

	"github.com/acme/billing"
	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/history"
	"github.com/filamentphp/filament-laravel-go/realtime"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/inertia"
	"go.laravel.com/middleware"
	"go.laravel.com/routing"
	"go.laravel.com/web"

	"app/database/migrations"
	"app/database/schema"
	"app/database/seeders"
	"app/filament/account"
	"app/filament/admin"
	"app/filament/admin/pages"
	apppanel "app/filament/app"
	"app/filament/workspace"
	"app/lang"
	"app/models"
	"app/resources"
)

func Options() laravel.Options {
	documents := pages.Documents()
	projects := filament.NewPage("projects")
	projectResource := admin.ProjectResource()
	workspaces := workspace.Panel()
	countries := workspace.Countries()
	updates := realtime.New()

	return laravel.Options{
		Configure: func(configuration *config.Config, env *config.Env) {
			// Private demo images, which the images page shows through temporary URLs.
			configuration.Filesystems.Disks["images"] = config.LocalDisk{Root: "resources/images", Mount: "/demo-images"}

			if env.Bool("FILAMENT_DEMO_S3", false) {
				documents.TemporaryDisk("s3").Direct(true).ChunkSize(5 << 10)
			}

			shared := env.Int("FILAMENT_DEMO_SHARED_PROJECT_ID", 0)
			if shared > 0 {
				updates.Observe[models.Project]()
			}
			projects.Content(pages.Projects(shared, projectResource))
		},
		Packages: []laravel.Package{
			updates,
			billing.Package{},
			history.New().Observe(history.NewTracking[models.Project]().Fields("name").
				When(func(_ context.Context, project *models.Project) (bool, error) {
					return project.OrganizationID == nil, nil
				})),
			admin.Panel(documents, projects, projectResource),
			apppanel.Panel(workspaces, countries),
			workspaces,
			account.Panel(),
		},
		// The panels register their own routes, and the browser views read a standalone source.
		Routes: laravel.Routes{
			Health: "/up",
			Web: func(route *routing.Router, _ *config.Config) {
				// Laravel requires this named route. All demo sign-ins use panel challenges.
				route.Get("/two-factor-challenge", func(*web.Request) *web.Response {
					return web.Redirect("/account/login")
				}).Name("two-factor.challenge")
				countries.Register(route.Middleware(auth.Authenticate{}))
			},
		},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			// Only panels accept input here. Let each field decide how to clean it.
			stack.Remove(middleware.TrimStrings{}, middleware.ConvertEmptyStrings{})
			stack.Web.Append(auth.Session[models.User]{})
			stack.Web.Append(inertia.Middleware{})
		},
		Views:        resources.Views,
		Translations: lang.Files,

		Drivers:    []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Migrations: migrations.All,
		Schema:     schema.Dumps,
		Seeders:    seeders.All,
	}
}
