package filament_test

import (
	"fmt"
	"strings"
	"testing"

	"github.com/filamentphp/filament-go"
)

func TestASelectSendsItsProps(t *testing.T) {
	client := newPage(t, filament.NewForm("form").WithSchema(
		filament.NewSelect("owner_id"),
		filament.NewSelect("status").
			WithLabel("Status").
			WithPlaceholder("Pick one").
			WithHelperText("Where the post is.").
			WithOptions(filament.Option("draft", "Draft"), filament.DisabledOption("archived", "Archived")).
			Searchable().
			Required().
			Disabled(),
		filament.NewSelect("tags").Multiple().DependsOn("status").DependsOn("owner_id", "status"),
	))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0", map[string]any{"type": "select", "key": "owner_id", "props": map[string]any{
			"name": "owner_id", "afterStateUpdated": false, "label": "Owner id", "placeholder": nil, "helperText": nil,
			"required": false, "disabled": false, "multiple": false, "searchable": false, "searchesServer": false,
			"dependsOn": []any{}, "options": []any{}, "optionLabels": map[string]any{},
		}}).
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "status", "afterStateUpdated": false, "label": "Status", "placeholder": "Pick one", "helperText": "Where the post is.",
			"required": true, "disabled": true, "multiple": false, "searchable": true, "searchesServer": false,
			"dependsOn": []any{},
			"options": []map[string]any{
				{"value": "draft", "label": "Draft"},
				{"value": "archived", "label": "Archived", "disabled": true},
			},
			"optionLabels": map[string]any{},
		}).
		AssertProp("page.schema.0.schema.2.props.multiple", true).
		AssertProp("page.schema.0.schema.2.props.dependsOn", []string{"status", "owner_id", "status"})
}

func TestASelectKeepsItsOwnCopyOfItsOptions(t *testing.T) {
	options := []filament.SelectOption{filament.Option("draft", "Draft")}
	selectField := filament.NewSelect("status").WithOptions(options...)
	options[0] = filament.Option("changed", "Changed")

	newPage(t, filament.NewForm("form").WithSchema(selectField)).
		Get(editPage).AssertProp("page.schema.0.schema.0.props.options.0.value", "draft")
}

// submitSelect posts value as the select's value, and returns the field's
// error message, or "". The app doesn't trim or convert the value first.
func submitSelect(t *testing.T, selectField *filament.Select, value any) string {
	t.Helper()

	client := newRawInputPage(t, filament.NewForm("form").WithSchema(selectField))

	response := client.From(editPage).PostJSON(formAction, map[string]any{"status": value})
	if response.Status < 400 {
		return ""
	}

	return response.AssertUnprocessable().JSON[map[string]any]()["errors"].(map[string]any)["status"].([]any)[0].(string)
}

func TestASelectAcceptsOnlyItsEnabledOptions(t *testing.T) {
	invalid := "The selected status is invalid."
	required := "The status field is required."

	single := func() *filament.Select {
		return filament.NewSelect("status").
			WithOptions(filament.Option("draft", "Draft"), filament.Option("1", "One"), filament.DisabledOption("archived", "Archived"))
	}
	multiple := func() *filament.Select { return single().Multiple() }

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
		{"nothing when required", single().Required(), nil, required},
		{"empty when required", single().Required(), "", required},
		{"a number", single(), 1, invalid},
		{"a list for one", single(), []string{"draft"}, invalid},
		{"an object", single(), map[string]any{"value": "draft"}, invalid},
		{"options", multiple(), []string{"draft", "1"}, ""},
		{"no options", multiple(), []string{}, ""},
		{"no options when required", multiple().Required(), []string{}, required},
		{"null for several", multiple(), nil, invalid},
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
	var submitted filament.FormState

	client := newPage(t, filament.NewForm("form").
		WithFill(func(*filament.Context) (any, error) { return map[string]any{"country": "fr"}, nil }).
		WithSubmit(func(ctx *filament.Context) error {
			state := ctx.State

			submitted = state

			return nil
		}).
		WithSchema(
			filament.NewSelect("country").WithOptions(filament.Option("fr", "France"), filament.Option("us", "United States")).Disabled(),
			filament.NewSelect("city").DependsOn("country").WithOptionsUsing(func(ctx *filament.Context) ([]filament.SelectOption, error) {
				state := ctx.State

				if state.String("country") == "fr" {
					return []filament.SelectOption{filament.Option("Paris", "Paris")}, nil
				}

				return []filament.SelectOption{filament.Option("New York", "New York")}, nil
			}),
		))

	client.Get(editPage).AssertProp("page.schema.0.schema.1.props.options", []map[string]any{{"value": "Paris", "label": "Paris"}})

	// The city is checked against the filled country, not the one the
	// request claims.
	forged := map[string]any{"country": "us", "city": "New York"}
	client.From(editPage).PostJSON(formAction, forged).AssertInvalid("city")
	client.PostJSON(methodsURL, map[string]any{"component": "form.city", "method": "options", "state": forged}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "Paris", "label": "Paris"}})

	// Keys that aren't fields are dropped, and the disabled field isn't
	// submitted.
	client.From(editPage).PostJSON(formAction, map[string]any{"country": "us", "city": "Paris", "is_admin": true}).AssertRedirectBack()

	if want := (filament.FormState{"city": "Paris"}); !equalState(submitted, want) {
		t.Fatalf("submitted %#v, want %#v", submitted, want)
	}
}

func TestEachCallbackGetsItsOwnCopyOfTheState(t *testing.T) {
	var seen []string

	vandal := func(ctx *filament.Context) ([]filament.SelectOption, error) {
		state := ctx.State

		seen = append(seen, state.String("country"))
		state["country"] = "changed"

		return []filament.SelectOption{filament.Option("a", "A")}, nil
	}

	client := newPage(t, filament.NewForm("form").
		WithFill(func(*filament.Context) (any, error) {
			return map[string]any{"country": "fr", "first": "a", "second": "a"}, nil
		}).
		WithSchema(
			filament.NewTextInput("country"),
			stateVandal{},
			filament.NewSelect("first").WithOptionsUsing(vandal),
			filament.NewSelect("second").WithOptionsUsing(vandal),
		))

	client.Get(editPage).AssertOK().AssertProp("page.schema.0.props.state.country", "fr")
	client.From(editPage).PostJSON(formAction, map[string]any{"country": "fr", "first": "a", "second": "a"}).AssertRedirectBack()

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

func (vandal stateVandal) Render(ctx *filament.Context) (filament.Node, error) {
	state := ctx.State

	state["country"] = "changed"

	return vandal.Node(), nil
}

// people are the records that searchPeople finds.
var people = []filament.SelectOption{
	filament.Option("1", "Ada Lovelace"),
	filament.Option("2", "Alan Turing"),
	filament.Option("3", "Grace Hopper"),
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

func personLabel(_ *filament.Context, id string) (string, bool, error) {
	for _, person := range people {
		if person.Value == id {
			return person.Label, true, nil
		}
	}

	return "", false, nil
}

func TestASelectThatSearchesTheServerLabelsAndValidatesWithItsCallback(t *testing.T) {
	client := newPage(t, filament.NewForm("form").
		WithFill(func(*filament.Context) (any, error) {
			return map[string]any{"owner": "3", "reviewers": []any{"1", "9"}}, nil
		}).
		WithSchema(
			filament.NewSelect("owner").WithSearchUsing(searchPeople).WithOptionLabelUsing(personLabel),
			filament.NewSelect("reviewers").Multiple().WithSearchUsing(searchPeople).WithOptionLabelUsing(personLabel),
		))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.schema.0.props.searchable", true).
		AssertProp("page.schema.0.schema.0.props.searchesServer", true).
		AssertProp("page.schema.0.schema.0.props.options", []any{}).
		AssertProp("page.schema.0.schema.0.props.optionLabels", map[string]any{"3": "Grace Hopper"}).
		// A value without a label is left out.
		AssertProp("page.schema.0.schema.1.props.optionLabels", map[string]any{"1": "Ada Lovelace"})

	client.PostJSON(methodsURL, map[string]any{"component": "form.owner", "method": "search", "arguments": map[string]any{"search": "AL"}}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "2", "label": "Alan Turing"}})

	client.From(editPage).PostJSON(formAction, map[string]any{"owner": "2", "reviewers": []string{"1", "3"}}).AssertRedirectBack()
	client.From(editPage).PostJSON(formAction, map[string]any{"owner": "9", "reviewers": []string{"1", "9"}}).AssertInvalid("owner", "reviewers")
}

func TestAMultipleSelectStopsLookingUpLabelsAtTheFirstInvalidValue(t *testing.T) {
	lookups := 0

	client := newPage(t, filament.NewForm("form").WithSchema(
		filament.NewSelect("owners").
			Multiple().
			WithSearchUsing(searchPeople).
			WithOptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
				lookups++

				return "Person " + value, value != "nope", nil
			}),
	))

	// laravel-go allows 1000 fields in a request.
	duplicates := make([]string, 500)
	for index := range duplicates {
		duplicates[index] = "1"
	}

	client.From(editPage).PostJSON(formAction, map[string]any{"owners": duplicates}).AssertInvalid("owners")

	if lookups != 0 {
		t.Fatalf("duplicates looked up %d labels, want none", lookups)
	}

	values := []string{"1", "nope"}
	for id := 2; id < 500; id++ {
		values = append(values, fmt.Sprint(id))
	}

	client.From(editPage).PostJSON(formAction, map[string]any{"owners": values}).AssertInvalid("owners")

	if lookups != 2 {
		t.Fatalf("an invalid value looked up %d labels, want 2", lookups)
	}

	client.From(editPage).PostJSON(formAction, map[string]any{"owners": []string{"1", "2"}}).AssertRedirectBack()
}
