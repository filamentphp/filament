package bootstrap

import (
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/inertia"
	"go.laravel.com/middleware"

	"app/database/migrations"
	"app/database/schema"
	"app/database/seeders"
	"app/filament/account"
	"app/filament/admin"
	"app/filament/admin/pages"
	apppanel "app/filament/app"
	"app/models"
	"app/resources"
)

func Options() laravel.Options {
	documents := pages.Documents()

	return laravel.Options{
		Configure: func(_ *config.Config, env *config.Env) {
			if env.Bool("FILAMENT_DEMO_S3", false) {
				documents.TemporaryDisk("s3").Direct(true).ChunkSize(5 << 10)
			}
		},
		Packages: []laravel.Package{
			admin.Panel(documents),
			apppanel.Panel(),
			account.Panel(),
		},
		// The panels register their own routes.
		Routes: laravel.Routes{
			Health: "/up",
		},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			// Only panels accept input here. Let each field decide how to clean it.
			stack.Remove(middleware.TrimStrings{}, middleware.ConvertEmptyStrings{})
			stack.Web.Append(auth.Session[models.User]{})
			stack.Web.Append(inertia.Middleware{})
		},
		Views: resources.Views,

		Drivers:    []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Migrations: migrations.All,
		Schema:     schema.Dumps,
		Seeders:    seeders.All,
	}
}
