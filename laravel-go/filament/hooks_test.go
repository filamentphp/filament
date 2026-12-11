package filament_test

import (
	"fmt"
	"slices"
	"strconv"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
)

func TestChangesToFieldsWithoutHooksOrThatAreDisabledRunNoHooksAndChangeNothing(t *testing.T) {
	var ran []string

	record := func(name string) func(*filament.Context) error {
		return func(*filament.Context) error {
			ran = append(ran, name)

			return nil
		}
	}

	client := newRawInputPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"locked": "kept", "inner": "kept", "follows": "kept"}, nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("plain"),
			filament.NewTextInput("locked").Disabled(true).AfterStateUpdated(record("locked")),
			filament.NewSection("Locks").Disabled(true).AfterStateUpdated(record("section")).Schema([]filament.Component{
				filament.NewTextInput("inner").AfterStateUpdated(record("inner")),
			}),
			filament.NewTextInput("follows").Disabled(filament.State("plain").Is("lock")).AfterStateUpdated(record("follows")),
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
		filament.NewTextInput("seed").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
			// Go values, which the browser holds as the fields' types.
			ctx.Set("qty", 5)
			ctx.Set("flag", true)
			ctx.Set("tags", []string{"x"})
			ctx.Set("empty", []string{})

			return nil
		}),
		filament.NewTextInput("qty").Required(true),
		filament.NewTextInput("flag"),
		filament.NewSelect("tags").Multiple(true).Required(true).Options([]filament.SelectOption{filament.NewSelectOption("x", "X")}),
		filament.NewSelect("empty").Multiple(true).Options([]filament.SelectOption{filament.NewSelectOption("x", "X")}),
		// Reads the empty list the hook set as blank, as the browser does.
		filament.NewText("summary").Content(filament.When(filament.State("empty").IsBlank(), "none", "some")),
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
		filament.NewSection("Team").
			Schema([]filament.Component{filament.NewRepeater("members").
				Schema([]filament.Component{
					filament.NewTextInput("name").AfterStateUpdated(record("name")),
					filament.NewTextInput("role"),
				}).
				AfterStateUpdated(record("repeater"))}).
			AfterStateUpdated(record("section")),
		filament.NewTextInput("summary"),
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
		filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("company", "Company"), filament.NewSelectOption("person", "Person")}),
		filament.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("type") == "person" {
				return []filament.Component{filament.NewSection("Person").Schema([]filament.Component{filament.NewTextInput("name")}).AfterStateUpdated(record("person"))}, nil
			}

			return []filament.Component{filament.NewSection("Company").Schema([]filament.Component{filament.NewTextInput("name")}).AfterStateUpdated(record("company"))}, nil
		}),
		filament.NewTextInput("switch").AfterStateUpdated(func(ctx *filament.Context) error {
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
		filament.NewTextInput("count"),
		filament.NewSection("Log").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			schema := []filament.Component{}
			for range count(ctx) {
				schema = append(schema, filament.NewSection("Entry"))
			}

			// Adds an entry above its own section each time it runs.
			return append(schema, filament.NewSection("Inner").
				Schema([]filament.Component{filament.NewTextInput("name")}).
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
		filament.NewTextInput("count"),
		filament.NewSection("Levels").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			var component filament.Component = filament.NewTextInput("name")

			for range count(ctx) + 1 {
				component = filament.NewSection("Level").Schema([]filament.Component{component}).AfterStateUpdated(increment)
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
		filament.NewSection("A").Schema([]filament.Component{filament.NewTextInput("a")}).AfterStateUpdated(record("a")),
		filament.NewSection("B").Schema([]filament.Component{filament.NewTextInput("b")}).AfterStateUpdated(record("b")),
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
			filament.NewTextInput("wrap"),
			filament.NewSection("Outer").Schema([]filament.Component{
				filament.NewSection("Inner").
					Schema(func(ctx *filament.Context) ([]filament.Component, error) {
						if ctx.String("wrap") == "yes" {
							return []filament.Component{filament.NewSection("Grid").Schema([]filament.Component{filament.NewTextInput("name")})}, nil
						}

						return []filament.Component{filament.NewTextInput("name")}, nil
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
		filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("company", "Company"), filament.NewSelectOption("person", "Person")}),
		filament.NewSection("Outer").Schema([]filament.Component{
			filament.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("type") == "company" {
					return []filament.Component{filament.NewSection("Company").
						Schema([]filament.Component{filament.NewTextInput("name")}).
						AfterStateUpdated(func(ctx *filament.Context) error {
							runs = append(runs, "company")
							ctx.Set("type", "person")

							return nil
						})}, nil
				}

				return []filament.Component{filament.NewSection("Person").Schema([]filament.Component{filament.NewTextInput("name")})}, nil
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
	client := newRawInputPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewTextInput("title").AfterStateUpdated(func(ctx *filament.Context) error {
			ran = append(ran, "title")
			ctx.Set("mode", "on")

			return nil
		}),
		filament.NewTextInput("mode").Default("off"),
		filament.NewSection("Dynamic").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
			extra := filament.NewTextInput("extra")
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
