// Command browserapp serves the pages of the shared browser tests in `conformance/browser/` to
// signed-in admins. Run it from `ui/tests/app`, whose `public/build` holds the frontend build, with
// `APP_KEY` and a SQLite `DATABASE_URL` set, and run `migrate --seed` before `serve`.
package main

import (
	"embed"
	"io/fs"

	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/inertia"

	"github.com/filamentphp/filament-laravel-go"
)

//go:embed views
var files embed.FS

func main() {
	views, err := fs.Sub(files, "views")
	if err != nil {
		panic(err)
	}

	laravel.Run(laravel.Options{
		Packages: []laravel.Package{
			filament.NewPanel("admin").
				Login[user]().
				CanAccessPanel(func(user *user) bool { return user.IsAdmin }).
				Pages(teams()),
		},
		Routes: laravel.Routes{Health: "/up"},
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			stack.Web.Append(auth.Session[user]{})
			stack.Web.Append(inertia.Middleware{})
		},
		Views:      views,
		Drivers:    []db.Driver{sqlite.Driver},
		Migrations: migrations,
		Seeders:    []laravel.Seeder{{Name: "users", Run: seedUsers}},
	})
}
