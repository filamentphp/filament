package filament_test

import (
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

func search(*filament.Context, string) ([]filament.SelectOption, error) {
	return nil, nil
}

func label(*filament.Context, string) (string, bool, error) {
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
			filament.NewSelect("city").Live().RendersOnly("country", "region"),
			filament.NewTextInput("country"),
			preview{key: "owner"},
			greeter{key: "country"},
			filament.NewSelect("tags").Multiple().WithDefault("news"),
			// Even an empty default is one.
			filament.NewSelect("labels").Multiple().WithDefault(""),
			filament.NewTextInput("owner"),
			filament.NewSelect("status").WithOptionLabelUsing(label),
		),
	)

	err := startupError(filament.NewPanel("admin").WithPages(settings))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values`,
		`panel "admin", page "settings", form "settings", field "city": RendersOnly names "region", which isn't a component in the form`,
		`panel "admin", page "settings", form "settings", field "tags": it has WithDefault, which a multiple select doesn't support`,
		`panel "admin", page "settings", form "settings", field "labels": it has WithDefault, which a multiple select doesn't support`,
		`panel "admin", page "settings", form "settings", field "status": it has WithOptionLabelUsing without WithSearchUsing, which is the only kind of select that uses it`,
		`panel "admin", page "settings": more than one component has the key "settings.owner", so give one of them another WithKey`,
		`panel "admin", page "settings": more than one component has the key "settings.country", so give one of them another WithKey`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAFieldCantHoldTheStateOfAnother(t *testing.T) {
	err := startupError(filament.NewPanel("admin").WithPages(filament.NewPage("settings").WithSchema(
		filament.NewForm("settings").WithSchema(
			filament.NewTextInput("address"),
			filament.NewSection("Address").WithKey("billing").WithStatePath("address").WithSchema(filament.NewTextInput("city")),
			// Fields with different keys may share a state path, and a
			// path that only starts with another's text is its own.
			filament.NewTextInput("address_line"),
			filament.NewTextInput("city").WithKey("other_city").WithVisibleUsing(func(*filament.Context) (bool, error) { return false, nil }),
			filament.NewTextInput("city"),
		),
	)))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "address": the field "address.city" is inside its state path, so their values would replace each other`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestASelectsProblemsAreListedInOrder(t *testing.T) {
	err := startupError(filament.NewPanel("admin").WithPages(filament.NewPage("settings").WithSchema(
		filament.NewForm("settings").WithSchema(
			filament.NewSelect("tags").Multiple().WithDefault("news").RendersOnly("country").WithSearchUsing(search),
		),
	)))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "tags": it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values`,
		`panel "admin", page "settings", form "settings", field "tags": it has WithDefault, which a multiple select doesn't support`,
		`panel "admin", page "settings", form "settings", field "tags": RendersOnly names "country", which isn't a component in the form`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAComponentWithMethodsNeedsAKeyThatAddressesOnlyIt(t *testing.T) {
	err := startupError(filament.NewPanel("admin").WithPages(filament.NewPage("settings").WithSchema(
		greeter{},
		// Outside the form, `city` doesn't clash with the form's city.
		greeter{key: "city"},
		filament.NewForm("settings").WithSchema(
			filament.NewSelect("city"),
			filament.NewSection("Inside").WithSchema(greeter{key: "city"}),
		),
		greeter{key: "settings.city"},
	)))

	want := wantStartupError(
		`panel "admin", page "settings": a "greeter" component has methods, so it needs WithKey, which addresses them`,
		`panel "admin", page "settings": more than one component has the key "settings.city", so give one of them another WithKey`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAProblemThatRepeatsIsListedOnce(t *testing.T) {
	// Three pages with the same slug, each with two forms with the same key,
	// each holding the same misconfigured select, whose key repeats with its
	// form's, so only the form's is reported.
	settings := func() *filament.Page {
		form := func() *filament.Form {
			return filament.NewForm("settings").WithSchema(filament.NewSelect("owner").WithSearchUsing(search))
		}

		return filament.NewPage("settings").WithSchema(form(), form())
	}

	err := startupError(filament.NewPanel("admin").WithPages(settings(), settings(), settings()))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "owner": it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values`,
		`panel "admin", page "settings": more than one component has the key "settings", so give one of them another WithKey`,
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
				filament.NewSelect("country").WithDefault("fr").Live().RendersOnly("city", "greeter"),
				filament.NewSelect("city"),
				greeter{key: "greeter"},
			),
			filament.NewForm("profile").WithSchema(filament.NewTextInput("owner")),
		),
		filament.NewPage("profile").WithSchema(filament.NewForm("settings")),
	)

	if err := startupError(panel); err != nil {
		t.Fatal(err)
	}
}
