package filament_test

import (
	"errors"
	"strings"
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/laraveltest"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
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

func search(*filament.Context, string) ([]forms.SelectOption, error) {
	return nil, nil
}

func resolveOptions(*filament.Context, []string) ([]forms.SelectOption, error) {
	return nil, nil
}

// wantStartupError returns the error that laravel-go gives for a panel with
// these problems, one per line.
func wantStartupError(problems ...string) string {
	return "laravel: the package *filament.Panel: " + strings.Join(problems, "\n")
}

func TestAPanelThatCantWorkStopsTheAppWithEveryProblem(t *testing.T) {
	settings := filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewSelect("owner").GetSearchResultsUsing(search),
			forms.NewSelect("city").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"country", "region"}),
			forms.NewTextInput("country"),
			newPreview().Key("owner"),
			newGreeter("country"),
			forms.NewSelect("tags").Multiple(true).Default("news"),
			// An empty default chooses nothing, as with no default.
			forms.NewSelect("labels").Multiple(true).Default(""),
			forms.NewTextInput("owner"),
			forms.NewSelect("status").GetOptionLabelsUsing(resolveOptions),
			forms.NewSelect("narrow").OptionsLimit(0),
			forms.NewSelect("nested").Options([]forms.SelectOption{
				forms.NewSelectOptionGroup("Outer", forms.NewSelectOptionGroup("Inner", forms.NewSelectOption("a", "A"))),
			}),
			forms.NewSelect("fewest").Multiple(true).MinItems(-1).MaxItems(-1),
			forms.NewSelect("crossed").Multiple(true).MinItems(3).MaxItems(2),
			forms.NewTextInput("phone").Tel().TelRegex("("),
			forms.NewTextInput("title").MaxItemsForProcessing(5),
			forms.NewRepeater("members").DefaultItems(0).MaxItemsForProcessing(5),
			forms.NewRepeater("unbounded").DefaultItems(0).MinItems(-1).MaxItems(-1),
			forms.NewRepeater("tangled").DefaultItems(0).MinItems(3).MaxItems(2),
		}),
	})

	err := startupError(filament.NewPanel("admin").Pages(settings))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "owner": it must configure GetSearchResultsUsing and GetOptionLabelsUsing together; the label callback validates chosen values`,
		`panel "admin", page "settings", form "settings", field "city": PartiallyRenderComponentsAfterStateUpdated names "region", which isn't a component in the form`,
		`panel "admin", page "settings", form "settings", field "status": it must configure GetSearchResultsUsing and GetOptionLabelsUsing together; the label callback validates chosen values`,
		`panel "admin", page "settings", form "settings", field "narrow": its OptionsLimit must be a positive integer`,
		`panel "admin", page "settings", form "settings", field "nested": its Options put a group inside a group; groups cannot contain groups`,
		`panel "admin", page "settings", form "settings", field "fewest": its MinItems is negative; use 0 for no minimum`,
		`panel "admin", page "settings", form "settings", field "fewest": its MaxItems is negative; use 0 for no maximum`,
		`panel "admin", page "settings", form "settings", field "crossed": its MinItems is greater than its MaxItems`,
		`panel "admin", page "settings", form "settings", field "phone": its TelRegex isn't a valid RE2 pattern: error parsing regexp: missing closing ): `+"`(`",
		`panel "admin", page "settings", form "settings", field "title": MaxItemsForProcessing only applies to a field with items, such as a repeater`,
		`panel "admin", page "settings", form "settings", field "unbounded": its MinItems is negative; use 0 for no minimum`,
		`panel "admin", page "settings", form "settings", field "unbounded": its MaxItems is negative; use 0 for no maximum`,
		`panel "admin", page "settings", form "settings", field "tangled": its MinItems is greater than its MaxItems`,
		`panel "admin", page "settings": more than one component has the key "settings.owner", so give one of them another Key`,
		`panel "admin", page "settings": more than one component has the key "settings.country", so give one of them another Key`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAFieldCantHoldTheStateOfAnother(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewTextInput("address"),
			schemas.NewSection("Address").Key("billing").StatePath("address").Schema([]filament.Component{forms.NewTextInput("city")}),
			// Fields with different keys may share a state path, and a
			// path that only starts with another's text is its own.
			forms.NewTextInput("address_line"),
			forms.NewTextInput("city").Key("other_city").Visible(func(*filament.Context) (bool, error) { return false, nil }),
			forms.NewTextInput("city"),
		}),
	})))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "address": the field "address.city" is inside its state path, so their values would replace each other`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestASelectsProblemsAreListedInOrder(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewSelect("tags").Multiple(true).Default("news").PartiallyRenderComponentsAfterStateUpdated([]string{"country"}).GetSearchResultsUsing(search),
		}),
	})))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "tags": it must configure GetSearchResultsUsing and GetOptionLabelsUsing together; the label callback validates chosen values`,
		`panel "admin", page "settings", form "settings", field "tags": PartiallyRenderComponentsAfterStateUpdated names "country", which isn't a component in the form`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAComponentWithMethodsNeedsAKeyThatAddressesOnlyIt(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		newGreeter(""),
		// Outside the form, `city` doesn't clash with the form's city.
		newGreeter("city"),
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewSelect("city"),
			schemas.NewSection("Inside").Schema([]filament.Component{newGreeter("city")}),
		}),
		newGreeter("settings.city"),
	})))

	want := wantStartupError(
		`panel "admin", page "settings": a "greeter" component has methods, so it needs a Key from an embedded ComponentBase, which addresses them`,
		`panel "admin", page "settings": more than one component has the key "settings.city", so give one of them another Key`,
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
		form := func() *forms.Form {
			return forms.NewForm("settings").Schema([]filament.Component{forms.NewSelect("owner").GetSearchResultsUsing(search)})
		}

		return filament.NewPage("settings").Content([]filament.Component{form(), form()})
	}

	err := startupError(filament.NewPanel("admin").Pages(settings(), settings(), settings()))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "owner": it must configure GetSearchResultsUsing and GetOptionLabelsUsing together; the label callback validates chosen values`,
		`panel "admin", page "settings": more than one component has the key "settings", so give one of them another Key`,
		`panel "admin", page "settings": another page in the panel has the same slug`,
	)

	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

func TestAPanelThatCanWorkStartsTheApp(t *testing.T) {
	panel := filament.NewPanel("admin").Pages(
		filament.NewPage("settings").Content([]filament.Component{
			forms.NewForm("settings").Schema([]filament.Component{
				forms.NewSelect("owner").GetSearchResultsUsing(search).GetOptionLabelsUsing(resolveOptions),
				forms.NewSelect("country").Default("fr").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{"city", "greeter"}),
				forms.NewSelect("city"),
				newGreeter("greeter"),
			}),
			forms.NewForm("profile").Schema([]filament.Component{forms.NewTextInput("owner")}),
		}),
		filament.NewPage("profile").Content([]filament.Component{forms.NewForm("settings")}),
	)

	if err := startupError(panel); err != nil {
		t.Fatal(err)
	}
}

func TestDuplicateFormKeysInADynamicPageSchemaFailBeforeRenderingOrDispatch(t *testing.T) {
	client := newPage(t, schemas.NewSection("Dynamic").Schema(func(*filament.Context) ([]filament.Component, error) {
		return []filament.Component{
			forms.NewForm("account").SubmitUsing(func(*filament.Context, struct{}) error {
				t.Error("a form with an ambiguous key handled the submission")
				return nil
			}),
			forms.NewForm("account"),
		}, nil
	}))

	client.Get(editPage).AssertInternalServerError()
	client.PostJSON(methodsURL, map[string]any{"component": "account", "method": "submit"}).AssertInternalServerError()
}

func TestPartialRenderTargetsInsideDynamicItemsAreDeferredWithoutRunningCallbacks(t *testing.T) {
	dynamic := func(name string) *forms.Repeater {
		return forms.NewRepeater(name).Schema(func(*filament.Context) ([]filament.Component, error) {
			t.Fatal("item schemas must not run at startup")
			return nil, nil
		})
	}
	for _, scenario := range []struct {
		name     string
		target   string
		repeater *forms.Repeater
	}{
		{"top-level", "rows.stable.name", dynamic("rows")},
		{"simple", "rows.stable.cells.0.name", forms.NewRepeater("rows").DefaultItems(0).Simple(dynamic("cells"))},
		{"schema", "rows.stable.cells.0.name", forms.NewRepeater("rows").DefaultItems(0).Schema([]filament.Component{dynamic("cells")})},
	} {
		t.Run(scenario.name, func(t *testing.T) {
			panel := filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
				forms.NewForm("settings").Schema([]filament.Component{
					forms.NewTextInput("trigger").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{scenario.target}),
					scenario.repeater,
				}),
			}))
			if err := startupError(panel); err != nil {
				t.Fatal(err)
			}
		})
	}
}

func TestDynamicItemsDoNotAllowPartialRenderTargetsOutsideTheirScope(t *testing.T) {
	for _, target := range []string{"rows.stable.cells_extra.0.name", "rows.stable.extra.cells.0.name", "other.stable.cells.0.name"} {
		t.Run(target, func(t *testing.T) {
			panel := filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
				forms.NewForm("settings").Schema([]filament.Component{
					forms.NewTextInput("trigger").Live(true).PartiallyRenderComponentsAfterStateUpdated([]string{target}),
					forms.NewRepeater("rows").DefaultItems(0).Simple(forms.NewRepeater("cells").DefaultItems(0).Schema(func(*filament.Context) ([]filament.Component, error) {
						t.Fatal("item schemas must not run at startup")
						return nil, nil
					})),
				}),
			}))
			if err := startupError(panel); err == nil || !strings.Contains(err.Error(), "PartiallyRenderComponentsAfterStateUpdated names") {
				t.Fatalf("expected an invalid target error, got %v", err)
			}
		})
	}
}

// valueCard embeds ComponentBase but renders as a value, so an app can pass
// it without a pointer.
type valueCard struct {
	filament.ComponentBase[*valueCard]
}

func (valueCard) Node() filament.Node {
	return filament.Node{Type: "value-card", Props: map[string]any{}}
}

func TestAComponentBaseThatIsntAPointerStopsTheApp(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{valueCard{}})))

	if err == nil || !strings.Contains(err.Error(), `a "value-card" component embeds ComponentBase but isn't a pointer, so its settings would be lost; pass a *filament_test.valueCard`) {
		t.Fatalf("got the error: %v", err)
	}
}

func TestSimpleCollectionsWithRecordIdentityStopTheApp(t *testing.T) {
	field := &tags{}
	field.FieldBase = filament.NewFieldBase(field, "tags", "notes")

	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		forms.NewForm("settings").Schema([]filament.Component{
			forms.NewRepeater("emails").DefaultItems(0).Simple(forms.NewTextInput("email")).RecordIdentity(true),
			field.Relationship[persistedArticle, persistedNote]("Notes"),
		}),
	})))

	want := wantStartupError(
		`panel "admin", page "settings", form "settings", field "emails": a simple collection cannot have item identity, which needs items that are maps`,
		`panel "admin", page "settings", form "settings", field "notes": a simple collection cannot have item identity, which needs items that are maps`,
	)
	if err == nil || err.Error() != want {
		t.Fatalf("got the error:\n%v\nwant:\n%s", err, want)
	}
}

// banner is a custom component that checks its own setup, as an app's might.
type banner struct {
	filament.ComponentBase[*banner]
	tone string
}

func newBanner(tone string) *banner {
	component := &banner{tone: tone}
	component.ComponentBase = filament.NewComponentBase(component)

	return component
}

func (b *banner) Node() filament.Node {
	return filament.Node{Type: "banner", Props: map[string]any{"tone": b.tone}}
}

func (b *banner) Validate() error {
	if b.tone == "" {
		return errors.New("its tone is empty")
	}

	return nil
}

func TestACustomComponentsProblemsStopTheAppOrFailTheRequestThatResolvesIt(t *testing.T) {
	err := startupError(filament.NewPanel("admin").Pages(filament.NewPage("settings").Content([]filament.Component{
		newBanner(""),
		newBanner("").Key("keyed"),
		newBanner("info"),
	})))

	want := wantStartupError(
		`panel "admin", page "settings": a "banner" component: its tone is empty`,
		`panel "admin", page "settings", component "keyed": its tone is empty`,
	)
	if err == nil || err.Error() != want {
		t.Fatalf("got %v, want %s", err, want)
	}

	// A Schema callback's components aren't known at startup, so the request fails.
	calls := 0
	newPage(t, schemas.NewSection("Dynamic").Schema(func(*filament.Context) ([]filament.Component, error) {
		calls++

		return []filament.Component{newBanner("")}, nil
	})).Get(editPage).AssertInternalServerError()
	if calls != 1 {
		t.Fatalf("got %d schema calls, want 1", calls)
	}
}
