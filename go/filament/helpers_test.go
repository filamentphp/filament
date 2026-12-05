package filament_test

import (
	"cmp"
	"os"
	"reflect"
	"testing"
	"testing/fstest"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/db"
	"go.laravel.com/db/mysql"
	"go.laravel.com/db/postgres"
	"go.laravel.com/db/sqlite"
	"go.laravel.com/inertia"
	"go.laravel.com/laraveltest"
	"go.laravel.com/middleware"

	"github.com/filamentphp/filament-go"
)

// rootView shows the view data that panel pages pass to the root view, as an
// app's resources/views/app.html reads it.
const rootView = `<!DOCTYPE html>
<html>
<head>{{.Head}}</head>
<body data-theme="{{.Data.filament.theme}}" data-page-component="{{.Data.filament.page}}">{{.Body}}</body>
</html>`

// newClient returns a test client for an app with these panels installed.
func newClient(t testing.TB, panels ...*filament.Panel) *laraveltest.Client {
	t.Helper()

	return newApp(t, false, panels...)
}

// newApp returns a test client for an app with these panels installed. With
// rawInput, the app has no middleware that trims strings or converts empty
// ones to null, so tests see Filament's own handling of text. Each test gets a
// fresh copy of the database DATABASE_URL names, or an in-memory SQLite
// database when it's unset.
func newApp(t testing.TB, rawInput bool, panels ...*filament.Panel) *laraveltest.Client {
	t.Helper()

	packages := make([]laravel.Package, 0, len(panels))
	for _, panel := range panels {
		packages = append(packages, panel)
	}

	return laraveltest.New(t, laravel.Options{
		Packages: packages,
		Middleware: func(stack *laravel.Middleware, _ *config.Config) {
			stack.Web.Append(inertia.Middleware{})

			if rawInput {
				stack.Remove(middleware.TrimStrings{}, middleware.ConvertEmptyStrings{})
			}
		},
		Views:   fstest.MapFS{"app.html": {Data: []byte(rootView)}},
		Drivers: []db.Driver{sqlite.Driver, mysql.Driver, postgres.Driver},
	},
		laraveltest.Env(map[string]string{
			"DATABASE_URL": cmp.Or(os.Getenv("DATABASE_URL"), "sqlite::memory:"),
		}),
		laraveltest.RefreshDatabase,
	)
}

// newPage returns a client for an app with one "admin" panel whose only
// page, /admin/edit, holds these components.
func newPage(t testing.TB, components ...filament.Component) *laraveltest.Client {
	t.Helper()

	return newClient(t, filament.NewPanel("admin").WithPages(filament.NewPage("edit").WithSchema(components...)))
}

// newRawInputPage works like newPage, for an app without the middleware that
// trims strings and converts empty ones to null.
func newRawInputPage(t testing.TB, components ...filament.Component) *laraveltest.Client {
	t.Helper()

	return newApp(t, true, filament.NewPanel("admin").WithPages(filament.NewPage("edit").WithSchema(components...)))
}

const (
	editPage   = "/admin/edit"
	formAction = "/admin/edit/forms/form"
	optionsURL = formAction + "/options"
)

// equalState reports whether a submitted state holds exactly want.
func equalState(state, want filament.FormState) bool {
	return reflect.DeepEqual(state, want)
}
