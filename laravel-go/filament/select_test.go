package filament_test

import (
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
)

func TestASelectSendsItsProps(t *testing.T) {
	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewSelect("owner_id"),
		filament.NewSelect("status").
			Label("Status").
			Placeholder("Pick one").
			HelperText("Where the post is.").
			Options([]filament.SelectOption{filament.NewSelectOption("draft", "Draft"), {Value: "archived", Label: "Archived", Disabled: true}}).
			Searchable(true).
			Required(true).
			Disabled(true),
		filament.NewSelect("tags").Multiple(true),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "select", "key": "form.owner_id", "props": map[string]any{
			"name": "owner_id", "live": nil, "label": "Owner id", "placeholder": nil, "helperText": nil,
			"required": false, "disabled": false, "multiple": false, "searchable": false, "searchesServer": false,
			"options": []any{}, "optionLabels": map[string]any{},
			"clearable": true, "noOptionsMessage": nil, "noSearchResultsMessage": nil, "searchPrompt": nil,
			"searchingMessage": nil, "searchFailedMessage": nil, "searchResultsMessage": nil, "searchPlaceholder": nil,
			"searchInputLabel": nil, "removeOptionActionLabel": nil, "clearActionLabel": nil,
			"searchDebounce": 300, "optionsLimit": nil, "caseSensitiveSearch": false, "minItems": nil, "maxItems": nil, "maxItemsMessage": nil,
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "status", "live": nil, "label": "Status", "placeholder": "Pick one", "helperText": "Where the post is.",
			"required": true, "disabled": true, "multiple": false, "searchable": true, "searchesServer": false,
			"options": []map[string]any{
				{"value": "draft", "label": "Draft"},
				{"value": "archived", "label": "Archived", "disabled": true},
			},
			"optionLabels": map[string]any{},
			"clearable":    true, "noOptionsMessage": nil, "noSearchResultsMessage": nil, "searchPrompt": nil,
			"searchingMessage": nil, "searchFailedMessage": nil, "searchResultsMessage": nil, "searchPlaceholder": nil,
			"searchInputLabel": nil, "removeOptionActionLabel": nil, "clearActionLabel": nil,
			"searchDebounce": 300, "optionsLimit": nil, "caseSensitiveSearch": false, "minItems": nil, "maxItems": nil, "maxItemsMessage": nil,
		}).
		AssertProp("page.schema.0.schema.2.props.multiple", true)
}

func TestSelectRejectsInvalidSearchDebounceCallbacks(t *testing.T) {
	for _, delay := range []time.Duration{-time.Millisecond, time.Nanosecond} {
		field := filament.NewSelect("owner").SearchDebounce(func(*filament.Context) (time.Duration, error) {
			return delay, nil
		})
		client := newPage(t, filament.NewForm("form").Schema([]filament.Component{field}))
		client.Get(editPage).AssertInternalServerError()
	}
}

func TestASelectKeepsItsOwnCopyOfItsOptions(t *testing.T) {
	options := []filament.SelectOption{filament.NewSelectOption("draft", "Draft")}
	selectField := filament.NewSelect("status").Options(options)
	options[0] = filament.NewSelectOption("changed", "Changed")

	newPage(t, filament.NewForm("form").Schema([]filament.Component{selectField})).
		Get(editPage).AssertProp("page.schema.0.schema.0.props.options.0.value", "draft")
}

// submitSelect posts value as the select's value, and returns the field's
// error message, or "". The app doesn't trim or convert the value first.
func submitSelect(t *testing.T, selectField *filament.Select, value any) string {
	t.Helper()

	client := newRawInputPage(t, filament.NewForm("form").Schema([]filament.Component{selectField}))

	errors, _ := submit(client, map[string]any{"status": value}).AssertOK().JSON[map[string]any]()["errors"].(map[string]any)
	message, _ := errors["status"].(string)

	return message
}

func TestASelectAcceptsOnlyItsEnabledOptions(t *testing.T) {
	invalid := "The selected status is invalid."
	required := "The status field is required."

	single := func() *filament.Select {
		return filament.NewSelect("status").
			Options([]filament.SelectOption{filament.NewSelectOption("draft", "Draft"), filament.NewSelectOption("1", "One"), {Value: "archived", Label: "Archived", Disabled: true}})
	}
	multiple := func() *filament.Select { return single().Multiple(true) }

	for _, test := range []struct {
		name        string
		selectField *filament.Select
		value       any
		want        string
	}{
		{"an option", single(), "draft", ""},
		{"a disabled option", single(), "archived", invalid},
		{"another value", single(), "published", invalid},
		{"nothing", single(), nil, ""},
		{"empty", single(), "", ""},
		{"nothing when required", single().Required(true), nil, required},
		{"empty when required", single().Required(true), "", required},
		{"a number", single(), 1, invalid},
		{"a list for one", single(), []string{"draft"}, invalid},
		{"an object", single(), map[string]any{"value": "draft"}, invalid},
		{"options", multiple(), []string{"draft", "1"}, ""},
		{"no options", multiple(), []string{}, ""},
		{"no options when required", multiple().Required(true), []string{}, required},
		{"null for several", multiple(), nil, ""},
		{"null for several when required", multiple().Required(true), nil, required},
		{"one value for several", multiple(), "draft", invalid},
		{"a number in the list", multiple(), []any{"draft", 1}, invalid},
		{"a disabled option in the list", multiple(), []string{"draft", "archived"}, invalid},
		{"a duplicate", multiple(), []string{"draft", "draft"}, invalid},
	} {
		t.Run(test.name, func(t *testing.T) {
			if got := submitSelect(t, test.selectField, test.value); got != test.want {
				t.Errorf("got %q, want %q", got, test.want)
			}
		})
	}
}

func TestADependentSelectChecksTheDisabledFieldsFilledValue(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"country": "fr"}, nil }).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filament.Component{
			filament.NewSelect("country").Options([]filament.SelectOption{filament.NewSelectOption("fr", "France"), filament.NewSelectOption("us", "United States")}).Disabled(true),
			filament.NewSelect("city").Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
				state := ctx.State

				if state.String("country") == "fr" {
					return []filament.SelectOption{filament.NewSelectOption("Paris", "Paris")}, nil
				}

				return []filament.SelectOption{filament.NewSelectOption("New York", "New York")}, nil
			}),
		}))

	client.Get(editPage).AssertProp("page.schema.0.schema.1.props.options", []map[string]any{{"value": "Paris", "label": "Paris"}})

	// The city is checked against the filled country, not the one the
	// request claims.
	forged := map[string]any{"country": "us", "city": "New York"}
	assertErrors(t, submit(client, forged), "city")

	// Keys that aren't fields are dropped, and the disabled field isn't
	// submitted.
	assertSubmitted(t, submit(client, map[string]any{"country": "us", "city": "Paris", "is_admin": true}))

	if diff := gocmp.Diff(map[string]any{"city": "Paris"}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}
}

func TestAnEmptySingleSelectSubmitsNull(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		Schema([]filament.Component{filament.NewSelect("status").Options([]filament.SelectOption{filament.NewSelectOption("a", "A")})}))

	for _, status := range []any{"", nil} {
		assertSubmitted(t, submit(client, map[string]any{"status": status}))
		assertJSONEqual(t, submitted, map[string]any{"status": nil})
	}
}

func TestAMultipleSelectFilledWithRepeatedValuesHoldsEachOnce(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"tags": []any{1, "2", 1, 2}}, nil }).
		Schema([]filament.Component{filament.NewSelect("tags").Multiple(true).Options([]filament.SelectOption{
			filament.NewSelectOption("1", "One"), filament.NewSelectOption("2", "Two"),
		})}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.tags", []any{"1", "2"})

	assertSubmitted(t, submit(client, map[string]any{"tags": []any{"1", "2"}}))
	assertJSONEqual(t, submitted, map[string]any{"tags": []any{"1", "2"}})

	// The browser can't choose a value twice, so a request that does is
	// invalid.
	assertErrors(t, submit(client, map[string]any{"tags": []any{"1", "1"}}), "tags")
}

func TestEachCallbackGetsItsOwnCopyOfTheState(t *testing.T) {
	var seen []string

	vandal := func(ctx *filament.Context) ([]filament.SelectOption, error) {
		state := ctx.State

		seen = append(seen, state.String("country"))
		state.Set("country", "changed")

		return []filament.SelectOption{filament.NewSelectOption("a", "A")}, nil
	}

	client := newPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"country": "fr", "first": "a", "second": "a"}, nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("country"),
			stateVandal{},
			filament.NewSelect("first").Options(vandal),
			filament.NewSelect("second").Options(vandal),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.country", "fr")
	assertSubmitted(t, submit(client, map[string]any{"country": "fr", "first": "a", "second": "a"}))

	for _, country := range seen {
		if country != "fr" {
			t.Fatalf("callbacks saw %v, want each to see fr", seen)
		}
	}
}

// stateVandal is a custom component that changes the state it renders with.
type stateVandal struct{}

func (stateVandal) Node() filament.Node {
	return filament.Node{Type: "vandal", Props: map[string]any{}}
}

func (v stateVandal) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	state.Set("country", "changed")

	return v.Node(), nil
}

// people are the records that searchPeople finds.
var people = []filament.SelectOption{
	filament.NewSelectOption("1", "Ada Lovelace"),
	filament.NewSelectOption("2", "Alan Turing"),
	filament.NewSelectOption("3", "Grace Hopper"),
}

func searchPeople(_ *filament.Context, search string) ([]filament.SelectOption, error) {
	var matches []filament.SelectOption

	for _, person := range people {
		if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
			matches = append(matches, person)
		}
	}

	return matches, nil
}

func resolvePeople(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
	var matches []filament.SelectOption
	for _, person := range people {
		if slices.Contains(values, person.Value) {
			matches = append(matches, person)
		}
	}

	return matches, nil
}

func TestASelectThatSearchesTheServerLabelsAndValidatesWithItsCallback(t *testing.T) {
	initial := []filament.SelectOption{filament.NewSelectOption("1", "Ada"), filament.NewSelectOption("9", "Former reviewer")}
	client := newPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"owner": "3", "reviewers": []any{"1", "9"}}, nil
		}).
		Schema([]filament.Component{
			filament.NewSelect("owner").SearchOptionsUsing(searchPeople).ResolveOptionsUsing(resolvePeople),
			filament.NewSelect("reviewers").Multiple(true).
				SearchOptionsUsing(searchPeople).
				Options(filament.When(filament.State("owner").Is("3"), initial, []filament.SelectOption{})).
				ResolveOptionsUsing(resolvePeople),
		}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0.props.searchable", true).
		AssertProp("page.schema.0.schema.0.props.searchesServer", true).
		AssertProp("page.schema.0.schema.0.props.options", []any{}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]any{"3": "Grace Hopper"}).
		AssertProp("page.schema.0.schema.1.props.options", initial).
		AssertProp("page.schema.0.schema.1.expressions.options.if.0.eq.0.state", "owner").
		// Only the resolver can label a selection, even when it appears in the initial options.
		AssertProp("page.schema.0.schema.1.props.optionLabels", map[string]any{"1": "Ada Lovelace", "9": "9"})

	client.PostJSON(methodsURL, map[string]any{"component": "form.owner", "method": "search", "arguments": map[string]any{"search": "AL"}}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "2", "label": "Alan Turing"}})

	assertSubmitted(t, submit(client, map[string]any{"owner": "2", "reviewers": []string{"1", "3"}}))
	assertErrors(t, submit(client, map[string]any{"owner": "3", "reviewers": []string{"1", "9"}}), "reviewers")
	assertErrors(t, submit(client, map[string]any{"owner": "9", "reviewers": []string{"1", "9"}}), "owner", "reviewers")
}

func TestARemoteResolverCannotMutateTheExpectedIDsOrTheirOrder(t *testing.T) {
	var resolved []string
	var submitted map[string]any
	client := newPage(t, recordingForm(&submitted).Schema([]filament.Component{
		filament.NewSelect("owners").Multiple(true).SearchOptionsUsing(searchPeople).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				values[0] = "injected"
				return []filament.SelectOption{filament.NewSelectOption("01", "Leading one"), filament.NewSelectOption("1", "One"), filament.NewSelectOption("injected", "Unrequested")}, nil
			}).DisableOptionWhen(func(_ *filament.Context, value, label string) (bool, error) {
			resolved = append(resolved, value)
			return false, nil
		}),
	}))
	assertSubmitted(t, submit(client, map[string]any{"owners": []string{"1", "01"}}))
	assertJSONEqual(t, submitted, map[string]any{"owners": []string{"1", "01"}})
	if diff := gocmp.Diff([]string{"1", "01"}, resolved); diff != "" {
		t.Fatalf("predicate values (-want +got):\n%s", diff)
	}
}

func TestAMultipleSelectBoundsResolutionBatches(t *testing.T) {
	lookups := 0

	client := newPage(t, filament.NewForm("form").Schema([]filament.Component{
		filament.NewSelect("owners").
			Multiple(true).
			SearchOptionsUsing(searchPeople).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				lookups++
				options := []filament.SelectOption{}
				for _, value := range values {
					if value != "nope" {
						options = append(options, filament.NewSelectOption(value, "Person "+value))
					}
				}

				return options, nil
			}),
	}))

	client.Get(editPage).AssertOK()
	assertSubmitted(t, submit(client, map[string]any{"owners": []string{}}))
	if lookups != 0 {
		t.Fatalf("empty selections ran %d resolvers, want none", lookups)
	}

	// laravel-go allows 1000 fields in a request.
	duplicates := make([]string, 500)
	for index := range duplicates {
		duplicates[index] = "1"
	}

	assertErrors(t, submit(client, map[string]any{"owners": duplicates}), "owners")

	if lookups != 0 {
		t.Fatalf("duplicates looked up %d labels, want none", lookups)
	}

	values := []string{"1", "nope"}
	for id := 2; id < 100; id++ {
		values = append(values, fmt.Sprint(id))
	}

	assertErrors(t, submit(client, map[string]any{"owners": values}), "owners")

	if lookups != 1 {
		t.Fatalf("an invalid batch ran %d resolvers, want 1", lookups)
	}

	// It accepts as many values as it labels when it renders, and more fail
	// without a lookup.
	values = values[:0]
	for id := 1; id <= 101; id++ {
		values = append(values, fmt.Sprint(id))
	}

	lookups = 0
	assertSubmitted(t, submit(client, map[string]any{"owners": values[:100]}))
	assertErrors(t, submit(client, map[string]any{"owners": values}), "owners")

	if lookups != 1 {
		t.Fatalf("100 and 101 values ran %d resolvers, want 1", lookups)
	}

	// Rendering labels each value the browser holds once, and only the first
	// ones.
	lookups = 0
	many := make([]string, 0, 398)
	for id := 2; id < 400; id++ {
		many = append(many, fmt.Sprint(id))
	}

	repeated := append(slices.Clone(duplicates[:300]), many...)

	client.PostJSON(methodsURL, update("owners", map[string]any{"owners": repeated})).AssertOK()

	if lookups != 1 {
		t.Fatalf("rendering ran %d resolvers, want 1", lookups)
	}

	assertSubmitted(t, submit(client, map[string]any{"owners": []string{"1", "2"}}))
}

func TestASelectsMultipleSearchableAndDefaultCanComeFromCallbacks(t *testing.T) {
	var submitted map[string]any

	team := func(ctx *filament.Context) (bool, error) { return ctx.String("plan") == "team", nil }
	client := newPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": "team", "tags": "a"}, nil
		}).
		SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
			submitted = ctx.State.All()

			return nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("plan").Live(true),
			filament.NewSelect("tags").
				Options([]filament.SelectOption{filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B")}).
				Multiple(team).
				Searchable(team),
			filament.NewSelect("role").
				Options([]filament.SelectOption{filament.NewSelectOption("editor", "Editor"), filament.NewSelectOption("viewer", "Viewer")}).
				Default(func(*filament.Context) (string, error) { return "editor", nil }),
		}))

	// A filled value of the other shape becomes this one's.
	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.tags", []any{"a"}).
		AssertProp("page.schema.0.props.state.role", "editor").
		AssertProp("page.schema.0.schema.1.props.multiple", true).
		AssertProp("page.schema.0.schema.1.props.searchable", true)

	// When the plan changes, the browser gets the value in the new shape and
	// the new props.
	client.PostJSON(methodsURL, update("plan", map[string]any{"plan": "solo", "tags": []any{"b", "a"}, "role": "viewer"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"tags": "b"}).
		AssertJSONPath("schema.1.props.multiple", false).
		AssertJSONPath("schema.1.props.searchable", false)

	assertErrors(t, submit(client, map[string]any{"plan": "team", "tags": "a", "role": "viewer"}), "tags")
	assertSubmitted(t, submit(client, map[string]any{"plan": "solo", "tags": "a", "role": "viewer"}))
	assertJSONEqual(t, submitted, map[string]any{"plan": "solo", "role": "viewer", "tags": "a"})
}

func TestAnEmptyScalarDefaultMeansNoSelectionInTheCurrentMode(t *testing.T) {
	client := newRawInputPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"loaded": ""}, nil }).
		Schema([]filament.Component{
			filament.NewSelect("fixed").Default(""),
			filament.NewSelect("derived").Default(func(*filament.Context) (string, error) { return "", nil }),
			filament.NewSelect("multiple").Multiple(true).Default(""),
			filament.NewSelect("loaded").Default("draft"),
			filament.NewSelect("transformed").Default("").FillUsing(func(_ *filament.Context, value any) (any, error) {
				if value == "" {
					return "draft", nil
				}

				return value, nil
			}),
		}))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state", map[string]any{
		"fixed": nil, "derived": nil, "multiple": []any{}, "loaded": "", "transformed": "draft",
	})
}

func TestASelectsConversionAndDefaultReadEarlierFieldsAsConvertedOrDefaulted(t *testing.T) {
	var submitted map[string]any

	multiple := func(ctx *filament.Context) (bool, error) { return ctx.String("plan") == "1", nil }
	fields := func() []filament.Component {
		return []filament.Component{
			filament.NewSelect("plan").Options([]filament.SelectOption{filament.NewSelectOption("1", "Pro"), filament.NewSelectOption("2", "Solo")}),
			filament.NewSelect("features").
				Options([]filament.SelectOption{filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B")}).
				Multiple(multiple),
		}
	}

	// A default the plan gets is what the features see.
	defaulted := fields()
	defaulted[0] = defaulted[0].(*filament.Select).Default("1")
	client := newPage(t, filament.NewForm("form").
		SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
			submitted = ctx.State.All()

			return nil
		}).
		Schema(defaulted))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.features", []any{}).
		AssertProp("page.schema.0.schema.1.props.multiple", true)

	// A browser that still holds a multiple select as nil submits it empty.
	assertSubmitted(t, submit(client, map[string]any{"plan": "1", "features": nil}))
	assertJSONEqual(t, submitted, map[string]any{"plan": "1", "features": []any{}})

	// A filled number the plan converts to text is what the features see, so
	// they keep both.
	client = newPage(t, filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": 1, "features": []any{"a", "b"}}, nil
		}).
		Schema(fields()))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.plan", "1").
		AssertProp("page.schema.0.props.state.features", []any{"a", "b"})
}
