package filamentlaravel_test

import (
	"fmt"
	"slices"
	"strconv"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestChangesToFieldsWithoutHooksOrThatAreDisabledRunNoHooksAndChangeNothing(t *testing.T) {
	var ran []string

	record := func(name string) func(*filamentlaravel.Context) error {
		return func(*filamentlaravel.Context) error {
			ran = append(ran, name)

			return nil
		}
	}

	client := newRawInputPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"locked": "kept", "inner": "kept", "follows": "kept"}, nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("plain"),
			filamentlaravel.NewTextInput("locked").Disabled(true).AfterStateUpdated(record("locked")),
			filamentlaravel.NewSection("Locks").Disabled(true).AfterStateUpdated(record("section")).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("inner").AfterStateUpdated(record("inner")),
			}),
			filamentlaravel.NewTextInput("follows").Disabled(filamentlaravel.State("plain").Is("lock")).AfterStateUpdated(record("follows")),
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
	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("seed").Live(true).AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			// Go values, which the browser holds as the fields' types.
			ctx.Set("qty", 5)
			ctx.Set("flag", true)
			ctx.Set("tags", []string{"x"})
			ctx.Set("empty", []string{})

			return nil
		}),
		filamentlaravel.NewTextInput("qty").Required(true),
		filamentlaravel.NewTextInput("flag"),
		filamentlaravel.NewSelect("tags").Multiple(true).Required(true).Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("x", "X")}),
		filamentlaravel.NewSelect("empty").Multiple(true).Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("x", "X")}),
		// Reads the empty list the hook set as blank, as the browser does.
		filamentlaravel.NewText("summary").Content(filamentlaravel.When(filamentlaravel.State("empty").IsBlank(), "none", "some")),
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

	record := func(name string) func(ctx *filamentlaravel.Context) error {
		return func(ctx *filamentlaravel.Context) error {
			runs = append(runs, name)

			// A layout component's hook reads and sets values relative to
			// where it is.
			if name == "section" {
				items, _ := ctx.Get("members").(filamentlaravel.Items)
				ctx.Set("summary", fmt.Sprintf("%d members", len(items)))
			}

			return nil
		}
	}

	var submitted filamentlaravel.FormState

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("Team").
			Schema([]filamentlaravel.Component{filamentlaravel.NewRepeater("members").
				Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("name").AfterStateUpdated(record("name")),
					filamentlaravel.NewTextInput("role"),
				}).
				AfterStateUpdated(record("repeater"))}).
			AfterStateUpdated(record("section")),
		filamentlaravel.NewTextInput("summary"),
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
		submitted filamentlaravel.FormState
		runs      []string
	)

	record := func(name string) func(*filamentlaravel.Context) error {
		return func(*filamentlaravel.Context) error {
			runs = append(runs, name)

			return nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewSelect("type").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("company", "Company"), filamentlaravel.NewSelectOption("person", "Person")}),
		filamentlaravel.NewSection("Details").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			if ctx.String("type") == "person" {
				return []filamentlaravel.Component{filamentlaravel.NewSection("Person").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}).AfterStateUpdated(record("person"))}, nil
			}

			return []filamentlaravel.Component{filamentlaravel.NewSection("Company").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}).AfterStateUpdated(record("company"))}, nil
		}),
		filamentlaravel.NewTextInput("switch").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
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
func count(ctx *filamentlaravel.Context) int {
	count, _ := strconv.Atoi(ctx.String("count"))

	return count
}

// increment adds one to the form's count field.
func increment(ctx *filamentlaravel.Context) error {
	ctx.Set("count", strconv.Itoa(count(ctx)+1))

	return nil
}

func TestABubbledHookRunsOnceWhenHooksMoveItsComponent(t *testing.T) {
	var submitted filamentlaravel.FormState

	runs := 0
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("count"),
		filamentlaravel.NewSection("Log").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			schema := []filamentlaravel.Component{}
			for range count(ctx) {
				schema = append(schema, filamentlaravel.NewSection("Entry"))
			}

			// Adds an entry above its own section each time it runs.
			return append(schema, filamentlaravel.NewSection("Inner").
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}).
				AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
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
	var submitted filamentlaravel.FormState

	// Each hook wraps the field in one more section with the same hook.
	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("count"),
		filamentlaravel.NewSection("Levels").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			var component filamentlaravel.Component = filamentlaravel.NewTextInput("name")

			for range count(ctx) + 1 {
				component = filamentlaravel.NewSection("Level").Schema([]filamentlaravel.Component{component}).AfterStateUpdated(increment)
			}

			return []filamentlaravel.Component{component}, nil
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
		submitted filamentlaravel.FormState
		runs      []string
	)

	record := func(name string) func(*filamentlaravel.Context) error {
		return func(*filamentlaravel.Context) error {
			runs = append(runs, name)

			return nil
		}
	}

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("A").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("a")}).AfterStateUpdated(record("a")),
		filamentlaravel.NewSection("B").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("b")}).AfterStateUpdated(record("b")),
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
			submitted filamentlaravel.FormState
			runs      []string
		)

		client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("wrap"),
			filamentlaravel.NewSection("Outer").Schema([]filamentlaravel.Component{
				filamentlaravel.NewSection("Inner").
					Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
						if ctx.String("wrap") == "yes" {
							return []filamentlaravel.Component{filamentlaravel.NewSection("Grid").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")})}, nil
						}

						return []filamentlaravel.Component{filamentlaravel.NewTextInput("name")}, nil
					}).
					AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
						runs = append(runs, "inner")
						ctx.Set("wrap", test.to)

						return nil
					}),
			}).AfterStateUpdated(func(*filamentlaravel.Context) error {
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
		submitted filamentlaravel.FormState
		runs      []string
	)

	client := newRawInputPage(t, recordingForm(&submitted).Schema([]filamentlaravel.Component{
		filamentlaravel.NewSelect("type").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("company", "Company"), filamentlaravel.NewSelectOption("person", "Person")}),
		filamentlaravel.NewSection("Outer").Schema([]filamentlaravel.Component{
			filamentlaravel.NewSection("Details").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
				if ctx.String("type") == "company" {
					return []filamentlaravel.Component{filamentlaravel.NewSection("Company").
						Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}).
						AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
							runs = append(runs, "company")
							ctx.Set("type", "person")

							return nil
						})}, nil
				}

				return []filamentlaravel.Component{filamentlaravel.NewSection("Person").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")})}, nil
			}),
		}).AfterStateUpdated(func(*filamentlaravel.Context) error {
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
