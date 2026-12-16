package filament_test

import (
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
)

func TestASelectSendsItsProps(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner_id"),
		forms.NewSelect("status").
			Label("Status").
			Placeholder("Pick one").
			HelperText("Where the post is.").
			Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft"), {Value: "archived", Label: "Archived", Disabled: true}}).
			Searchable(true).
			Required(true).
			Disabled(true).
			Prefix("Status").
			SuffixIcon("heroicon-m-flag").
			SuffixIconColor(filament.ColorSuccess),
		forms.NewSelect("tags").Multiple(true),
		forms.NewSelect("locked").Disabled(true).NoOptionsMessage(" ").SearchPrompt("Type a name"),
	}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "select", "key": "form.owner_id", "props": map[string]any{
			"name": "owner_id", "live": nil, "label": "Owner id", "placeholder": "Select an option", "helperText": nil,
			"required": false, "disabled": false, "multiple": false, "searchable": false, "searchesServer": false,
			"options": []any{}, "optionLabels": map[string]any{},
			"selectablePlaceholder": true, "noOptionsMessage": "No options available.", "noSearchResultsMessage": "No options match your search.",
			"searchPrompt": "Start typing to search", "searchingMessage": "Searching...", "maxItemsMessage": "Only :count can be selected.",
			"searchDebounce": 1000, "optionsLimit": 50, "searchLabels": true, "searchValues": false, "wrapOptionLabels": true, "minItems": nil, "maxItems": nil,
			"prefix": nil, "suffix": nil, "prefixIcon": nil, "suffixIcon": nil, "prefixIconColor": "gray", "suffixIconColor": "gray", "inlinePrefix": false, "inlineSuffix": false,
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "status", "live": nil, "label": "Status", "placeholder": "Pick one", "helperText": "Where the post is.",
			"required": true, "disabled": true, "multiple": false, "searchable": true, "searchesServer": false,
			"options": []map[string]any{
				{"value": "draft", "label": "Draft"},
				{"value": "archived", "label": "Archived", "disabled": true},
			},
			"optionLabels":          map[string]any{},
			"selectablePlaceholder": true, "noOptionsMessage": "No options available.", "noSearchResultsMessage": "No options match your search.",
			"searchPrompt": "Start typing to search", "searchingMessage": "Searching...", "maxItemsMessage": "Only :count can be selected.",
			"searchDebounce": 1000, "optionsLimit": 50, "searchLabels": true, "searchValues": false, "wrapOptionLabels": true, "minItems": nil, "maxItems": nil,
			"prefix": "Status", "suffix": nil, "prefixIcon": nil, "suffixIcon": "heroicon-m-flag", "prefixIconColor": "gray", "suffixIconColor": "success", "inlinePrefix": false, "inlineSuffix": false,
		}).
		AssertProp("page.schema.0.schema.2.props.multiple", true).
		AssertProp("page.schema.0.schema.3.props.placeholder", nil).
		AssertProp("page.schema.0.schema.3.props.noOptionsMessage", "No options available.").
		AssertProp("page.schema.0.schema.3.props.searchPrompt", "Type a name")
}

func TestSelectRejectsInvalidFixedSearchDebounceAtStartup(t *testing.T) {
	for _, delay := range []time.Duration{-time.Millisecond, time.Nanosecond} {
		page := filament.NewPage("edit").Content([]filament.Component{
			forms.NewForm("form").Schema([]filament.Component{forms.NewSelect("owner").SearchDebounce(delay)}),
		})
		if err := startupError(filament.NewPanel("admin").Pages(page)); err == nil || !strings.Contains(err.Error(), "SearchDebounce") {
			t.Errorf("got %v for %s, want a SearchDebounce startup error", err, delay)
		}
	}
}

func TestSelectRejectsInvalidSearchDebounceCallbacks(t *testing.T) {
	for _, delay := range []time.Duration{-time.Millisecond, time.Nanosecond} {
		field := forms.NewSelect("owner").SearchDebounce(func(*filament.Context) (time.Duration, error) {
			return delay, nil
		})
		client := newPage(t, forms.NewForm("form").Schema([]filament.Component{field}))
		client.Get(editPage).AssertInternalServerError()
	}
}

func TestSelectRejectsOptionsLimitsBelowOneFromCallbacksAndExpressions(t *testing.T) {
	for _, field := range []*forms.Select{
		forms.NewSelect("owner").OptionsLimit(func(*filament.Context) (int, error) { return 0, nil }),
		forms.NewSelect("owner").OptionsLimit(filament.When(filament.Value(true).IsTrue(), 0, 5)),
	} {
		newPage(t, forms.NewForm("form").Schema([]filament.Component{field})).Get(editPage).AssertInternalServerError()
	}
}

func TestASelectKeepsItsOwnCopyOfItsOptions(t *testing.T) {
	options := []forms.SelectOption{
		forms.NewSelectOption("draft", "Draft"),
		forms.NewSelectOptionGroup("Reviewed", forms.NewSelectOption("published", "Published")),
		forms.NewSelectOptionGroup("Empty"),
	}
	selectField := forms.NewSelect("status").Options(options)
	options[0] = forms.NewSelectOption("changed", "Changed")
	options[1].Options[0].Disabled = true

	newPage(t, forms.NewForm("form").Schema([]filament.Component{selectField})).
		Get(editPage).AssertProp("page.schema.0.schema.0.props.options.0.value", "draft").
		AssertPropMissing("page.schema.0.schema.0.props.options.1.options.0.disabled").
		AssertProp("page.schema.0.schema.0.props.options.2.options", []any{})
	if message := submitSelect(t, selectField, "published"); message != "" {
		t.Errorf("got %q, want the original grouped option to remain enabled", message)
	}
}

// submitSelect posts value as the select's value, and returns the field's
// error message, or "". The app doesn't trim or convert the value first.
func submitSelect(t *testing.T, selectField *forms.Select, value any) string {
	t.Helper()

	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{selectField}))

	errors, _ := submit(client, map[string]any{"status": value}).AssertOK().JSON[map[string]any]()["errors"].(map[string]any)
	message, _ := errors["status"].(string)

	return message
}

func TestASelectAcceptsOnlyItsEnabledOptions(t *testing.T) {
	invalid := "The selected status is invalid."
	required := "The status field is required."

	single := func() *forms.Select {
		return forms.NewSelect("status").
			Options([]forms.SelectOption{forms.NewSelectOption("draft", "Draft"), forms.NewSelectOption("1", "One"), {Value: "archived", Label: "Archived", Disabled: true}})
	}
	multiple := func() *forms.Select { return single().Multiple(true) }

	for _, test := range []struct {
		name        string
		selectField *forms.Select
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

func TestOptionGroupsInAnExpressionAreSentAndValidatedLikeOtherOptions(t *testing.T) {
	grouped := func() *forms.Select {
		return forms.NewSelect("status").Options(filament.When(filament.Value(true).IsTrue(), []forms.SelectOption{
			forms.NewSelectOption("top", "Top"),
			forms.NewSelectOptionGroup("In process", forms.NewSelectOption("draft", "Draft"), forms.SelectOption{Value: "review", Label: "Review", Disabled: true}),
			forms.NewSelectOptionGroup("Empty"),
		}, []forms.SelectOption{}))
	}

	newPage(t, forms.NewForm("form").Schema([]filament.Component{grouped()})).
		Get(editPage).
		AssertProp("page.schema.0.schema.0.props.options", []map[string]any{
			{"value": "top", "label": "Top"},
			{"label": "In process", "options": []map[string]any{{"value": "draft", "label": "Draft"}, {"value": "review", "label": "Review", "disabled": true}}},
			{"label": "Empty", "options": []any{}},
		})

	for value, want := range map[string]string{"draft": "", "top": "", "review": "The selected status is invalid.", "In process": "The selected status is invalid.", "Empty": "The selected status is invalid."} {
		if got := submitSelect(t, grouped(), value); got != want {
			t.Errorf("submitting %q: got %q, want %q", value, got, want)
		}
	}
}

func TestASelectRejectsGroupsInsideGroups(t *testing.T) {
	nested := []forms.SelectOption{forms.NewSelectOptionGroup("Outer", forms.NewSelectOptionGroup("Inner", forms.NewSelectOption("a", "A")))}
	load := func(*filament.Context) ([]forms.SelectOption, error) { return nested, nil }
	label := func(*filament.Context, []string) ([]forms.SelectOption, error) { return nested, nil }

	newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewSelect("status").Options(load)})).
		Get(editPage).AssertInternalServerError()

	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owner").GetSearchResultsUsing(func(*filament.Context, string) ([]forms.SelectOption, error) { return nested, nil }).GetOptionLabelsUsing(label),
	}))
	client.PostJSON(methodsURL, map[string]any{"component": "form.owner", "method": "search", "arguments": map[string]any{"search": "a"}}).
		AssertInternalServerError()
	submit(client, map[string]any{"owner": "a"}).AssertInternalServerError()
}

func TestADependentSelectChecksTheDisabledFieldsFilledValue(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"country": "fr"}, nil }).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			state := values

			submitted = state

			return nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("country").Options([]forms.SelectOption{forms.NewSelectOption("fr", "France"), forms.NewSelectOption("us", "United States")}).Disabled(true),
			forms.NewSelect("city").Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
				state := ctx.State

				if state.String("country") == "fr" {
					return []forms.SelectOption{forms.NewSelectOption("Paris", "Paris")}, nil
				}

				return []forms.SelectOption{forms.NewSelectOption("New York", "New York")}, nil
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
		Schema([]filament.Component{forms.NewSelect("status").Options([]forms.SelectOption{forms.NewSelectOption("a", "A")})}))

	for _, status := range []any{"", nil} {
		assertSubmitted(t, submit(client, map[string]any{"status": status}))
		assertJSONEqual(t, submitted, map[string]any{"status": nil})
	}
}

func TestAMultipleSelectFilledWithRepeatedValuesHoldsEachOnce(t *testing.T) {
	var submitted map[string]any

	client := newRawInputPage(t, recordingForm(&submitted).
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"tags": []any{1, "2", 1, 2}}, nil }).
		Schema([]filament.Component{forms.NewSelect("tags").Multiple(true).Options([]forms.SelectOption{
			forms.NewSelectOption("1", "One"), forms.NewSelectOption("2", "Two"),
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

	vandal := func(ctx *filament.Context) ([]forms.SelectOption, error) {
		state := ctx.State

		seen = append(seen, state.String("country"))
		state.Set("country", "changed")

		return []forms.SelectOption{forms.NewSelectOption("a", "A")}, nil
	}

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"country": "fr", "first": "a", "second": "a"}, nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("country"),
			stateVandal{},
			forms.NewSelect("first").Options(vandal),
			forms.NewSelect("second").Options(vandal),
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
var people = []forms.SelectOption{
	forms.NewSelectOption("1", "Ada Lovelace"),
	forms.NewSelectOption("2", "Alan Turing"),
	forms.NewSelectOption("3", "Grace Hopper"),
}

func searchPeople(_ *filament.Context, search string) ([]forms.SelectOption, error) {
	var matches []forms.SelectOption

	for _, person := range people {
		if strings.Contains(strings.ToLower(person.Label), strings.ToLower(search)) {
			matches = append(matches, person)
		}
	}

	return matches, nil
}

func resolvePeople(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
	var matches []forms.SelectOption
	for _, person := range people {
		if slices.Contains(values, person.Value) {
			matches = append(matches, person)
		}
	}

	return matches, nil
}

func TestASelectThatSearchesTheServerLabelsAndValidatesWithItsCallback(t *testing.T) {
	initial := []forms.SelectOption{forms.NewSelectOption("1", "Ada"), forms.NewSelectOption("9", "Former reviewer")}
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"owner": "3", "reviewers": []any{"1", "9"}}, nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("owner").GetSearchResultsUsing(searchPeople).GetOptionLabelsUsing(resolvePeople),
			forms.NewSelect("reviewers").Multiple(true).
				GetSearchResultsUsing(searchPeople).
				Options(filament.When(filament.State("owner").Is("3"), initial, []forms.SelectOption{})).
				GetOptionLabelsUsing(resolvePeople),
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
		forms.NewSelect("owners").Multiple(true).GetSearchResultsUsing(searchPeople).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				values[0] = "injected"
				return []forms.SelectOption{forms.NewSelectOption("01", "Leading one"), forms.NewSelectOption("1", "One"), forms.NewSelectOption("injected", "Unrequested")}, nil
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

	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewSelect("owners").
			Multiple(true).
			GetSearchResultsUsing(searchPeople).
			GetOptionLabelsUsing(func(_ *filament.Context, values []string) ([]forms.SelectOption, error) {
				lookups++
				options := []forms.SelectOption{}
				for _, value := range values {
					if value != "nope" {
						options = append(options, forms.NewSelectOption(value, "Person "+value))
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
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": "team", "tags": "a"}, nil
		}).
		SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
			submitted = ctx.State.All()

			return nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("plan").Live(true),
			forms.NewSelect("tags").
				Options([]forms.SelectOption{forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B")}).
				Multiple(team).
				Searchable(team),
			forms.NewSelect("role").
				Options([]forms.SelectOption{forms.NewSelectOption("editor", "Editor"), forms.NewSelectOption("viewer", "Viewer")}).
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
	client := newRawInputPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"loaded": ""}, nil }).
		Schema([]filament.Component{
			forms.NewSelect("fixed").Default(""),
			forms.NewSelect("derived").Default(func(*filament.Context) (string, error) { return "", nil }),
			forms.NewSelect("multiple").Multiple(true).Default(""),
			forms.NewSelect("loaded").Default("draft"),
			forms.NewSelect("transformed").Default("").FillUsing(func(_ *filament.Context, value any) (any, error) {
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
			forms.NewSelect("plan").Options([]forms.SelectOption{forms.NewSelectOption("1", "Pro"), forms.NewSelectOption("2", "Solo")}),
			forms.NewSelect("features").
				Options([]forms.SelectOption{forms.NewSelectOption("a", "A"), forms.NewSelectOption("b", "B")}).
				Multiple(multiple),
		}
	}

	// A default the plan gets is what the features see.
	defaulted := fields()
	defaulted[0] = defaulted[0].(*forms.Select).Default("1")
	client := newPage(t, forms.NewForm("form").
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
	client = newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"plan": 1, "features": []any{"a", "b"}}, nil
		}).
		Schema(fields()))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.props.state.plan", "1").
		AssertProp("page.schema.0.props.state.features", []any{"a", "b"})
}
