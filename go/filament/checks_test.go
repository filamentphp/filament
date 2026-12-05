package filament_test

import (
	"context"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"

	"github.com/filamentphp/filament-go"
)

// startupError returns the error of an app with this panel installed.
func startupError(panel *filament.Panel) error {
	_, err := laravel.New(laravel.Options{
		Config:   laraveltest.Config(),
		Env:      config.NewEnv(nil),
		Packages: []laravel.Package{panel},
	})

	return err
}

func search(context.Context, filament.FormState, string) ([]filament.SelectOption, error) {
	return nil, nil
}

func label(context.Context, filament.FormState, string) (string, bool, error) {
	return "", false, nil
}

// wantStartupError returns the error that laravel-go gives for a panel with
// these problems, one per line.
func wantStartupError(problems ...string) string {
	return "laravel: the package *filament.Panel: " + strings.Join(problems, "\n")
}

func TestAPanelThatCantWorkStopsTheAppWithEveryProblem(t *testing.T) {
	settings := filament.NewPage("settings").WithSchema(
		filament.NewForm("settings").WithSchema(
			filament.NewSelect("owner").WithSearchUsing(search),
			filament.NewSelect("city").DependsOn("country", "region"),
			filament.NewSelect("tags").Multiple().WithDefault("news"),
			filament.NewTextInput("owner"),
			filament.NewSelect("status").WithOptionLabelUsing(label),
		),
	)

	err := startupError(filament.NewPanel("admin").WithPages(settings))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values`,
		`panel "admin", page "settings", form "settings", field "city": DependsOn names "country", which isn't a field in the form`,
		`panel "admin", page "settings", form "settings", field "city": DependsOn names "region", which isn't a field in the form`,
		`panel "admin", page "settings", form "settings", field "tags": it has WithDefault, which a multiple select doesn't support`,
		`panel "admin", page "settings", form "settings", field "owner": another field in the form has the same name`,
		`panel "admin", page "settings", form "settings", field "status": it has WithOptionLabelUsing without WithSearchUsing, which is the only kind of select that uses it`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestASelectsProblemsAreListedInOrder(t *testing.T) {
	err := startupError(filament.NewPanel("admin").WithPages(filament.NewPage("settings").WithSchema(
		filament.NewForm("settings").WithSchema(
			filament.NewSelect("tags").Multiple().WithDefault("news").DependsOn("country").WithSearchUsing(search),
		),
	)))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "tags": it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values`,
		`panel "admin", page "settings", form "settings", field "tags": DependsOn names "country", which isn't a field in the form`,
		`panel "admin", page "settings", form "settings", field "tags": it has WithDefault, which a multiple select doesn't support`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAProblemThatRepeatsIsListedOnce(t *testing.T) {
	// Three pages with the same slug, each with two forms with the same key,
	// each holding the same misconfigured select.
	settings := func() *filament.Page {
		form := func() *filament.Form {
			return filament.NewForm("settings").WithSchema(filament.NewSelect("owner").WithSearchUsing(search))
		}

		return filament.NewPage("settings").WithSchema(form(), form())
	}

	err := startupError(filament.NewPanel("admin").WithPages(settings(), settings(), settings()))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values`,
		`panel "admin", page "settings", form "settings": another form on the page has the same key`,
		`panel "admin", page "settings": another page in the panel has the same slug`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAPanelThatCanWorkStartsTheApp(t *testing.T) {
	panel := filament.NewPanel("admin").WithPages(
		filament.NewPage("settings").WithSchema(
			filament.NewForm("settings").WithSchema(
				filament.NewSelect("owner").WithSearchUsing(search).WithOptionLabelUsing(label),
				filament.NewSelect("country").WithDefault("fr"),
				filament.NewSelect("city").DependsOn("country"),
			),
			filament.NewForm("profile").WithSchema(filament.NewTextInput("owner")),
		),
		filament.NewPage("profile").WithSchema(filament.NewForm("settings")),
	)

	if err := startupError(panel); err != nil {
		t.Fatal(err)
	}
}
