package filament_test

import (
	"fmt"
	"slices"
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestChangesToFieldsWithoutHooksOrThatAreDisabledRunNoHooksAndChangeNothing(t *testing.T) {
	var ran []string

	record := func(name string) func(*filament.Context) error {
		return func(*filament.Context) error {
			ran = append(ran, name)

			return nil
		}
	}

	client := newRawInputPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"locked": "kept", "inner": "kept", "follows": "kept"}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("plain"),
			forms.NewTextInput("locked").Disabled(true).AfterStateUpdated(record("locked")),
			schemas.NewSection("Locks").Disabled(true).AfterStateUpdated(record("section")).Schema([]filament.Component{
				forms.NewTextInput("inner").AfterStateUpdated(record("inner")),
			}),
			forms.NewTextInput("follows").Disabled(filament.State("plain").Is("lock")).AfterStateUpdated(record("follows")),
		}))

	// The browser sends every field it changed, and the server keeps the
	// values it has for the disabled ones.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"plain": "lock", "locked": "changed", "inner": "changed", "follows": "changed"},
		"updated":   []string{"plain", "locked", "inner", "follows"},
	}).AssertOK().AssertJSONMissingPath("state")

	if len(ran) > 0 {
		t.Fatalf("got the hooks %q, want none", ran)
	}
}

func TestValuesAHookSetsAreHeldAsTheBrowserIsToldInTheSameRequest(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("seed").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
			// Go values, which the browser holds as the fields' types.
			ctx.Set("qty", 5)
			ctx.Set("flag", true)
			ctx.Set("tags", []string{"x"})
			ctx.Set("empty", []string{})

			return nil
		}),
		forms.NewTextInput("qty").Required(true),
		forms.NewTextInput("flag"),
		forms.NewSelect("tags").Multiple(true).Required(true).Options([]forms.SelectOption{forms.NewSelectOption("x", "X")}),
		forms.NewSelect("empty").Multiple(true).Options([]forms.SelectOption{forms.NewSelectOption("x", "X")}),
		// Reads the empty list the hook set as blank, as the browser does.
		schemas.NewText("summary").Content(filament.When(filament.State("empty").IsBlank(), "none", "some")),
	}))

	want := map[string]any{"qty": "5", "flag": "true", "tags": []any{"x"}, "empty": []any{}}

	// The submit that runs the hook validates and submits what the browser
	// is told it holds.
	response := client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "submit",
		"state":     map[string]any{"seed": "go", "qty": "", "flag": "", "tags": []any{}, "empty": []any{"x"}},
		"updated":   []string{"seed"},
	})
	assertSubmitted(t, response)
	response.AssertJSONPath("state", want)
	assertJSONEqual(t, submitted, map[string]any{"seed": "go", "qty": "5", "flag": "true", "tags": []any{"x"}, "empty": []any{}})

	client.PostJSON(methodsURL, update("seed", map[string]any{"seed": "go", "qty": "", "flag": "", "tags": []any{}, "empty": []any{"x"}})).
		AssertOK().
		AssertJSONPath("state", want).
		AssertJSONPath("schema.5.props.content", "none")
}

func TestHooksBubbleToEveryComponentAroundAFieldOnceInnermostFirst(t *testing.T) {
	var runs []string

	record := func(name string) func(ctx *filament.Context) error {
		return func(ctx *filament.Context) error {
			runs = append(runs, name)

			// A layout component's hook reads and sets values relative to
			// where it is.
			if name == "section" {
				items, _ := ctx.Get("members").(filament.Items)
				ctx.Set("summary", fmt.Sprintf("%d members", len(items)))
			}

			return nil
		}
	}

	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		schemas.NewSection("Team").
			Schema([]filament.Component{forms.NewRepeater("members").DefaultItems(0).
				Schema([]filament.Component{
					forms.NewTextInput("name").AfterStateUpdated(record("name")),
					forms.NewTextInput("role"),
				}).
				AfterStateUpdated(record("repeater"))}).
			AfterStateUpdated(record("section")),
		forms.NewTextInput("summary"),
	}))
	state := map[string]any{
		"members":        []string{"a", "b"},
		"members.a.name": "Ada",
		"members.a.role": "",
		"members.b.name": "Grace",
		"members.b.role": "",
		"summary":        "",
	}

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     state,
		"updated":   []string{"members.a.name", "members.b.role", "members.b.name"},
	}).AssertOK().AssertJSONPath("state", map[string]any{"summary": "2 members"})

	// Each field's own hook runs, then each component around them once.
	if want := []string{"name", "name", "repeater", "section"}; !slices.Equal(runs, want) {
		t.Fatalf("the hooks ran %v, want %v", runs, want)
	}

	runs = nil

	// A repeater's method runs its own hook and those around it, which may
	// change more than the repeater, so the whole form renders.
	client.PostJSON(methodsURL, call("form.members", "delete", map[string]any{"item": "a"}, state)).
		AssertOK().
		AssertJSONPath("state", map[string]any{"members": []any{"b"}, "summary": "1 members"}).
		AssertJSONPath("schema.0.type", "section")

	if want := []string{"repeater", "section"}; !slices.Equal(runs, want) {
		t.Fatalf("the hooks ran %v, want %v", runs, want)
	}
}

func TestABubbledHookRunsOnWhateverHoldsTheChangedValueAfterEarlierHooks(t *testing.T) {
	var (
		submitted map[string]any
		runs      []string
	)

	record := func(name string) func(*filament.Context) error {
		return func(*filament.Context) error {
			runs = append(runs, name)

			return nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewSelect("type").Options([]forms.SelectOption{forms.NewSelectOption("company", "Company"), forms.NewSelectOption("person", "Person")}),
		schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("type") == "person" {
				return []filament.Component{schemas.NewSection("Person").Schema([]filament.Component{forms.NewTextInput("name")}).AfterStateUpdated(record("person"))}, nil
			}

			return []filament.Component{schemas.NewSection("Company").Schema([]filament.Component{forms.NewTextInput("name")}).AfterStateUpdated(record("company"))}, nil
		}),
		forms.NewTextInput("switch").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("type", "person")

			return nil
		}),
	}))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"type": "company", "name": "Acme", "switch": "x"},
		"updated":   []string{"name", "switch"},
	}).AssertOK()

	// The switch replaced the company section with the person section, which
	// now holds the changed name.
	assertJSONEqual(t, runs, []string{"person"})

	// Nothing inside either section changed.
	runs = nil

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"type": "company", "name": "Acme", "switch": "x"},
		"updated":   []string{"switch"},
	}).AssertOK()

	if len(runs) > 0 {
		t.Fatalf("ran %v", runs)
	}
}

// count returns the number in the form's count field.
func count(ctx *filament.Context) int {
	count, _ := strconv.Atoi(ctx.String("count"))

	return count
}

// increment adds one to the form's count field.
func increment(ctx *filament.Context) error {
	ctx.Set("count", strconv.Itoa(count(ctx)+1))

	return nil
}

func TestABubbledHookRunsOnceWhenHooksMoveItsComponent(t *testing.T) {
	var submitted map[string]any

	runs := 0
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("count"),
		schemas.NewSection("Log").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			schema := []filament.Component{}
			for range count(ctx) {
				schema = append(schema, schemas.NewSection("Entry"))
			}

			// Adds an entry above its own section each time it runs.
			return append(schema, schemas.NewSection("Inner").
				Schema([]filament.Component{forms.NewTextInput("name")}).
				AfterStateUpdated(func(ctx *filament.Context) error {
					runs++

					return increment(ctx)
				})), nil
		}),
	}))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"count": "0", "name": "Ada"},
		"updated":   []string{"name"},
	}).AssertOK().AssertJSONPath("state.count", "1")

	if runs != 1 {
		t.Fatalf("the hook ran %d times", runs)
	}
}

func TestBubbledHooksThatKeepAddingHookedComponentsFailTheRequest(t *testing.T) {
	var submitted map[string]any

	// Each hook wraps the field in one more section with the same hook.
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewTextInput("count"),
		schemas.NewSection("Levels").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			var component filament.Component = forms.NewTextInput("name")

			for range count(ctx) + 1 {
				component = schemas.NewSection("Level").Schema([]filament.Component{component}).AfterStateUpdated(increment)
			}

			return []filament.Component{component}, nil
		}),
	}))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"count": "0", "name": "Ada"},
		"updated":   []string{"name"},
	}).AssertInternalServerError()
}

func TestBubbledHooksAtOneDepthRunInTheOrderOfEachFieldsLastChange(t *testing.T) {
	var (
		submitted map[string]any
		runs      []string
	)

	record := func(name string) func(*filament.Context) error {
		return func(*filament.Context) error {
			runs = append(runs, name)

			return nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		schemas.NewSection("A").Schema([]filament.Component{forms.NewTextInput("a")}).AfterStateUpdated(record("a")),
		schemas.NewSection("B").Schema([]filament.Component{forms.NewTextInput("b")}).AfterStateUpdated(record("b")),
	}))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"a": "1", "b": "2"},
		"updated":   []string{"a", "b", "a"},
	}).AssertOK()

	assertJSONEqual(t, runs, []string{"b", "a"})
}

func TestBubbledHooksRunOnceEachWhenAHookAddsOrRemovesAWrapperWithoutAHook(t *testing.T) {
	for _, test := range []struct{ from, to string }{{"no", "yes"}, {"yes", "no"}} {
		var (
			submitted map[string]any
			runs      []string
		)

		client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
			forms.NewTextInput("wrap"),
			schemas.NewSection("Outer").Schema([]filament.Component{
				schemas.NewSection("Inner").
					Schema(func(ctx *filament.Context) ([]filament.Component, error) {
						if ctx.String("wrap") == "yes" {
							return []filament.Component{schemas.NewSection("Grid").Schema([]filament.Component{forms.NewTextInput("name")})}, nil
						}

						return []filament.Component{forms.NewTextInput("name")}, nil
					}).
					AfterStateUpdated(func(ctx *filament.Context) error {
						runs = append(runs, "inner")
						ctx.Set("wrap", test.to)

						return nil
					}),
			}).AfterStateUpdated(func(*filament.Context) error {
				runs = append(runs, "outer")

				return nil
			}),
		}))

		client.PostJSON(methodsURL, map[string]any{
			"component": "form",
			"method":    "afterStateUpdated",
			"state":     map[string]any{"wrap": test.from, "name": "Ada"},
			"updated":   []string{"name"},
		}).AssertOK()

		assertJSONEqual(t, runs, []string{"inner", "outer"})
	}
}

func TestAHookThatReplacesItsOwnComponentWithOneWithoutAHookStillBubblesOutwards(t *testing.T) {
	var (
		submitted map[string]any
		runs      []string
	)

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filament.Component{
		forms.NewSelect("type").Options([]forms.SelectOption{forms.NewSelectOption("company", "Company"), forms.NewSelectOption("person", "Person")}),
		schemas.NewSection("Outer").Schema([]filament.Component{
			schemas.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("type") == "company" {
					return []filament.Component{schemas.NewSection("Company").
						Schema([]filament.Component{forms.NewTextInput("name")}).
						AfterStateUpdated(func(ctx *filament.Context) error {
							runs = append(runs, "company")
							ctx.Set("type", "person")

							return nil
						})}, nil
				}

				return []filament.Component{schemas.NewSection("Person").Schema([]filament.Component{forms.NewTextInput("name")})}, nil
			}),
		}).AfterStateUpdated(func(*filament.Context) error {
			runs = append(runs, "outer")

			return nil
		}),
	}))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"type": "company", "name": "Acme"},
		"updated":   []string{"name"},
	}).AssertOK()

	assertJSONEqual(t, runs, []string{"company", "outer"})
}

func TestAHookAddedToALaterUpdatedFieldStillRuns(t *testing.T) {
	var ran []string
	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("title").AfterStateUpdated(func(ctx *filament.Context) error {
			ran = append(ran, "title")
			ctx.Set("mode", "on")

			return nil
		}),
		forms.NewTextInput("mode").Default("off"),
		schemas.NewSection("Dynamic").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			extra := forms.NewTextInput("extra")
			if ctx.String("mode") == "on" {
				extra.AfterStateUpdated(func(*filament.Context) error {
					ran = append(ran, "extra")
					return nil
				})
			}

			return []filament.Component{extra}, nil
		}),
	}))
	client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated",
		"state":   map[string]any{"title": "changed", "mode": "off", "extra": "value"},
		"updated": []string{"title", "mode", "extra"},
	}).AssertOK()
	assertJSONEqual(t, ran, []string{"title", "extra"})
}
