package filament

import (
	"context"
	"fmt"
	"reflect"
	"testing"
)

func TestADisabledFieldKeepsItsFilledValueAndUnknownKeysAreDropped(t *testing.T) {
	var submitted FormState

	form := NewForm("settings").
		WithFill(func(context.Context) (any, error) { return map[string]any{"country": "fr"}, nil }).
		WithSubmit(func(_ context.Context, state FormState) error {
			submitted = state

			return nil
		}).
		WithSchema(
			NewSelect("country").WithOptions(Option("fr", "France"), Option("us", "United States")).Disabled(),
			NewSelect("city").DependsOn("country").WithOptionsUsing(func(_ context.Context, state FormState) ([]SelectOption, error) {
				if state.String("country") == "fr" {
					return []SelectOption{Option("Paris", "Paris")}, nil
				}

				return []SelectOption{Option("New York", "New York")}, nil
			}),
		)

	// The city is checked against the filled country, not the one the request claims.
	forged := map[string]any{"country": "us", "city": "New York"}

	invalid, err := form.handleSubmit(t.Context(), forged)
	if err != nil || len(invalid) == 0 || submitted != nil {
		t.Fatalf("forged country: invalid = %v, err = %v, submitted = %v", invalid, err, submitted)
	}

	options, _, err := form.options(t.Context(), "city", nil, forged)
	if err != nil || !reflect.DeepEqual(options, []SelectOption{Option("Paris", "Paris")}) {
		t.Fatalf("options = %v, err = %v", options, err)
	}

	invalid, err = form.handleSubmit(t.Context(), map[string]any{"country": "us", "city": "Paris", "is_admin": true})
	if err != nil || len(invalid) > 0 {
		t.Fatalf("valid submission: invalid = %v, err = %v", invalid, err)
	}

	if want := (FormState{"city": "Paris"}); !reflect.DeepEqual(submitted, want) {
		t.Fatalf("submitted = %v, want %v", submitted, want)
	}
}

func TestOnlyASelectThatSearchesTheServerUsesItsLabelCallback(t *testing.T) {
	selectField := NewSelect("status").
		WithOptions(Option("draft", "Draft"), SelectOption{Value: "archived", Label: "Archived", Disabled: true}).
		WithOptionLabelUsing(func(_ context.Context, _ FormState, value string) (string, bool, error) {
			return value, true, nil
		})

	if selectField.misconfiguration() == "" {
		t.Fatal("a label callback without a search isn't reported")
	}

	for value, wantValid := range map[string]bool{"draft": true, "archived": false, "other": false} {
		message, err := selectField.validate(t.Context(), value, FormState{})
		if err != nil || (message == "") != wantValid {
			t.Errorf("validate(%q) = %q, %v; want valid %v", value, message, err, wantValid)
		}
	}
}

func TestAMultipleSelectStopsLookingUpLabelsAtTheFirstInvalidValue(t *testing.T) {
	lookups := 0
	selectField := NewSelect("owners").
		Multiple().
		WithSearchUsing(func(context.Context, FormState, string) ([]SelectOption, error) { return nil, nil }).
		WithOptionLabelUsing(func(_ context.Context, _ FormState, value string) (string, bool, error) {
			lookups++

			return "Person " + value, value != "nope", nil
		})

	duplicates := make([]any, 1000)
	for index := range duplicates {
		duplicates[index] = "1"
	}

	if message, _ := selectField.validate(t.Context(), duplicates, FormState{}); message == "" || lookups != 0 {
		t.Fatalf("duplicates: message = %q, lookups = %d", message, lookups)
	}

	values := []any{"1", "nope"}
	for id := 2; id < 1000; id++ {
		values = append(values, fmt.Sprint(id))
	}

	if message, _ := selectField.validate(t.Context(), values, FormState{}); message == "" || lookups != 2 {
		t.Fatalf("invalid value: message = %q, lookups = %d", message, lookups)
	}

	if message, err := selectField.validate(t.Context(), []any{"1", "2"}, FormState{}); message != "" || err != nil {
		t.Fatalf("valid values: message = %q, err = %v", message, err)
	}
}

// card is a custom container, as an app might write.
type card struct{ schema []Component }

func (c card) Node() Node              { return Node{Type: "card", Props: map[string]any{}} }
func (c card) Components() []Component { return c.schema }

func TestFieldsInsideACustomContainerRenderAndSubmit(t *testing.T) {
	var submitted FormState

	form := NewForm("profile").
		WithSubmit(func(_ context.Context, state FormState) error {
			submitted = state

			return nil
		}).
		WithSchema(card{schema: []Component{NewTextInput("name").Required()}})
	page := NewPage("profile").WithSchema(card{schema: []Component{form}})

	if forms := page.forms(); len(forms) != 1 {
		t.Fatalf("page.forms() found %d forms", len(forms))
	}

	props, err := page.props(t.Context(), "/admin/profile")
	if err != nil {
		t.Fatal(err)
	}

	if field := props.Schema[0].Schema[0].Schema[0].Schema[0]; field.Type != "text-input" {
		t.Fatalf("rendered %+v", props.Schema)
	}

	invalid, err := form.handleSubmit(t.Context(), map[string]any{})
	if err != nil || len(invalid) != 1 {
		t.Fatalf("missing name: invalid = %v, err = %v", invalid, err)
	}

	if _, err := form.handleSubmit(t.Context(), map[string]any{"name": "Dan"}); err != nil || submitted["name"] != "Dan" {
		t.Fatalf("submitted = %v, err = %v", submitted, err)
	}
}
