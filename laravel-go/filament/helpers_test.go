package filament_test

import (
	"cmp"
	"encoding/json"
	"fmt"
	"maps"
	"os"
	"slices"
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
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/history"
)

// rootView is the app's resources/views/app.html.
const rootView = `<!DOCTYPE html>
<html>
<head>{{.Head}}</head>
<body>{{.Body}}</body>
</html>`

func recordTotal(t testing.TB, page *filament.RecordPage) int {
	t.Helper()
	total, counted := page.Total()
	if !counted {
		t.Fatal("want a counted page")
	}

	return total
}

// newClient returns a test client for an app with these packages installed.
func newClient(t testing.TB, packages ...laravel.Package) *laraveltest.Client {
	t.Helper()

	return newApp(t, false, packages...)
}

// newApp returns a test client for an app with these packages installed. With
// rawInput, the app has no middleware that trims strings or converts empty
// ones to null, so tests see Filament's own handling of text. Each test gets a
// fresh copy of the database DATABASE_URL names, or an in-memory SQLite
// database when it's unset.
func newApp(t testing.TB, rawInput bool, packages ...laravel.Package) *laraveltest.Client {
	t.Helper()

	return newAppWithQueryListener(t, rawInput, nil, packages...)
}

func newAppWithQueryListener(t testing.TB, rawInput bool, listener db.Listener, packages ...laravel.Package) *laraveltest.Client {
	t.Helper()

	// RefreshDatabase runs migrations only for the first app on a shared database.
	if !slices.ContainsFunc(packages, func(app laravel.Package) bool {
		_, registered := app.(*history.History)
		return registered
	}) {
		packages = append(packages, history.New())
	}

	return laraveltest.New(t, laravel.Options{
		Packages:      packages,
		Morphs:        []any{choiceUser{}, choiceTag{}, choicePost{}},
		Migrations:    append(persistenceMigrations, userMigration, resourceMigration, paginationMigration, tenancyMigration, notificationsMigration, associationMigration, checkboxListMigration, memberRolesMigration, relationshipActionMigration, replicaMigration, receiptMigration, acceptedActionMigration, filament.ApprovalRoundsMigration(), approvalMigration, reviewMigration, accessOrderMigration, discussionMigration, schemaReadsMigration, discussionOriginsMigration, recoveryMigration, exportMigration, linkedLayoutMigration, importMigration, relationManagerMigration, nestedResourceMigration, ownedMorphRecordMigration, editPageMigration, dateConstraintMigration, numberConstraintMigration, pageTablesMigration, booleanConstraintMigration, selectColumnMigration, colorColumnMigration, ternaryFilterMigration),
		QueryListener: listener,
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
		laraveltest.FakeDisk("local", "public"),
		laraveltest.RefreshDatabase,
	)
}

// newPage returns a client for an app with one "admin" panel whose only
// page, /admin/edit, holds these components.
func newPage(t testing.TB, components ...filament.Component) *laraveltest.Client {
	t.Helper()

	return newClient(t, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(components)))
}

// newRawInputPage works like newPage, for an app without the middleware that
// trims strings and converts empty ones to null.
func newRawInputPage(t testing.TB, components ...filament.Component) *laraveltest.Client {
	t.Helper()

	return newApp(t, true, filament.NewPanel("admin").Pages(filament.NewPage("edit").Content(components)))
}

const (
	editPage   = "/admin/edit"
	methodsURL = editPage
)

// submit calls the submit method of the form "form" with state, keyed by
// state path, as the browser does when the user saves.
func submit(client *laraveltest.Client, state map[string]any) *webtest.Response {
	return client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "state": state})
}

// assertSubmitted fails the test unless response is from a submission that succeeded.
func assertSubmitted(t testing.TB, response *webtest.Response) {
	t.Helper()

	body := response.AssertOK().JSON[map[string]any]()
	if _, invalid := body["errors"]; invalid {
		t.Fatalf("the submission failed validation with %v", body["errors"])
	}

	if _, submitted := body["submitted"]; !submitted {
		t.Fatalf("the submission returned no submitted: %v", body)
	}
}

// assertErrors fails the test unless response is from a submission that
// didn't save because of validation errors for exactly the fields at these
// state paths, and returns the errors.
func assertErrors(t testing.TB, response *webtest.Response, paths ...string) map[string]any {
	t.Helper()

	body := response.AssertOK().JSON[map[string]any]()
	if _, submitted := body["submitted"]; submitted {
		t.Fatalf("the submission succeeded, want errors for %q", paths)
	}

	errors, _ := body["errors"].(map[string]any)

	got := slices.Sorted(maps.Keys(errors))
	if want := slices.Sorted(slices.Values(paths)); !slices.Equal(got, want) {
		t.Fatalf("the submission has errors for %q, want %q: %v", got, want, errors)
	}

	return errors
}

// renderedNodes returns the nodes that response rendered again, by absolute
// key, which JSON paths can't name since they hold dots.
func renderedNodes(t testing.TB, response *webtest.Response) map[string]any {
	t.Helper()

	nodes, ok := response.JSON[map[string]any]()["nodes"].(map[string]any)
	if !ok {
		t.Fatalf("the response rendered no nodes")
	}

	return nodes
}

// assertKeys fails the test unless values has exactly these keys.
func assertKeys(t testing.TB, values map[string]any, keys ...string) {
	t.Helper()

	if got, want := slices.Sorted(maps.Keys(values)), slices.Sorted(slices.Values(keys)); !slices.Equal(got, want) {
		t.Fatalf("got the keys %q, want %q", got, want)
	}
}

// assertJSONEqual fails the test unless got and want encode to the same JSON.
func assertJSONEqual(t testing.TB, got, want any) {
	t.Helper()

	gotJSON, _ := json.Marshal(got)
	wantJSON, _ := json.Marshal(want)

	if string(gotJSON) != string(wantJSON) {
		t.Fatalf("got %s, want %s", gotJSON, wantJSON)
	}
}

// holding returns state with the values in all that it doesn't have, as the
// browser sends every field it holds.
func holding(all, state map[string]any) map[string]any {
	held := maps.Clone(all)
	maps.Copy(held, state)

	return held
}

// call returns the body of a request that calls method on the component at
// component with state as the form's state.
func call(component, method string, arguments, state map[string]any) map[string]any {
	return map[string]any{"component": component, "method": method, "arguments": arguments, "state": state}
}

// recordingForm returns the form "form", which keeps each valid submission's
// values in submitted, as ctx.State holds them, without decoding them.
func recordingForm(submitted *map[string]any) *forms.Form {
	return forms.NewForm("form").SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
		*submitted = ctx.State.All()

		return nil
	})
}

// assertNotified visits path and checks the popups it delivers, as "status: title".
// The visit takes them from the session, so the next check sees only newer ones.
func assertNotified(t testing.TB, client *laraveltest.Client, path string, want ...string) {
	t.Helper()
	var got []string
	for _, popup := range client.Get(path).AssertOK().Flash[[]map[string]any]("filamentNotifications") {
		got = append(got, fmt.Sprintf("%v: %v", popup["status"], popup["title"]))
	}
	if !slices.Equal(got, want) {
		t.Errorf("popups on %s = %q, want %q", path, got, want)
	}
}
