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

	"app/database/migrations"
	"app/database/schema"
	"app/database/seeders"
	"app/filament/admin"
	apppanel "app/filament/app"
	"app/models"
	"app/resources"
)

func Options() laravel.Options {
	return laravel.Options{
		Packages: []laravel.Package{
			admin.Panel(),
			apppanel.Panel(),
		},
		// The panels register their own routes.
		Routes: laravel.Routes{
			Health: "/up",
		},
		Middleware: func(middleware *laravel.Middleware, _ *config.Config) {
			middleware.Web.Append(auth.Session[models.User]{})

			middleware.Web.Append(inertia.Middleware{})
		},
		Views: resources.Views,

		Drivers:    []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
		Migrations: migrations.All,
		Schema:     schema.Dumps,
		Seeders:    seeders.All,
	}
}
