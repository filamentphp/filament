package filament_test

import (
	"context"
	"net/http"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-go"
)

// citiesPage returns a client for a page whose form has a select of cities
// that depends on a country.
func citiesPage(t *testing.T) *laraveltest.Client {
	t.Helper()

	return newPage(t, filament.NewForm("form").WithSchema(
		filament.NewTextInput("country"),
		filament.NewSelect("city").DependsOn("country").WithOptionsUsing(func(_ context.Context, state filament.FormState) ([]filament.SelectOption, error) {
			if state["country"] == nil {
				return nil, nil
			}

			return []filament.SelectOption{filament.Option(state.String("country")+"-city", "City")}, nil
		}),
	))
}

func TestTheOptionsRouteLoadsASelectsOptionsForTheState(t *testing.T) {
	client := citiesPage(t)

	client.PostJSON(optionsURL, map[string]any{"field": "city", "state": map[string]any{"country": "fr"}}).
		AssertOK().
		AssertExactJSON(map[string]any{"options": []map[string]any{{"value": "fr-city", "label": "City"}}})

	// Without a state, or with a null one, the fields have their defaults.
	client.PostJSON(optionsURL, map[string]any{"field": "city", "state": nil}).
		AssertOK().
		AssertJSONPath("options", []map[string]any{{"value": "-city", "label": "City"}})
	client.PostJSON(optionsURL, map[string]any{"field": "city"}).
		AssertOK().
		AssertJSONPath("options", []map[string]any{{"value": "-city", "label": "City"}})
	client.PostJSON(optionsURL, map[string]any{"field": "city", "state": map[string]any{"country": nil}}).
		AssertOK().
		AssertExactJSON(map[string]any{"options": []any{}})
}

func TestTheOptionsRouteNeedsASelect(t *testing.T) {
	client := citiesPage(t)

	client.PostJSON(optionsURL, map[string]any{"field": "nope"}).AssertNotFound()
	client.PostJSON(optionsURL, map[string]any{"field": "country"}).AssertNotFound()
}

func TestTheOptionsRouteRejectsABodyOfTheWrongShape(t *testing.T) {
	client := citiesPage(t)

	for name, test := range map[string]struct {
		body  any
		field string
	}{
		"no field":         {map[string]any{}, "field"},
		"an empty field":   {map[string]any{"field": ""}, "field"},
		"a numeric field":  {map[string]any{"field": 1}, "field"},
		"a numeric search": {map[string]any{"field": "city", "search": 1}, "search"},
		"a list state":     {map[string]any{"field": "city", "state": []string{"fr"}}, "state"},
		"a text state":     {map[string]any{"field": "city", "state": "fr"}, "state"},
		// A body that isn't an object reads as an empty one.
		"a list body": {[]any{1}, "field"},
		"a null body": {nil, "field"},
	} {
		t.Run(name, func(t *testing.T) {
			client.PostJSON(optionsURL, test.body).AssertUnprocessable().AssertInvalid(test.field)
		})
	}

	client.WithHeader("Accept", "application/json").PostBody(optionsURL, "application/json", nil).AssertUnprocessable().AssertInvalid("field")
}

func TestFormRoutesNeedAJSONBody(t *testing.T) {
	client := citiesPage(t).WithHeader("Accept", "application/json")

	for _, url := range []string{formAction, optionsURL} {
		client.PostBody(url, "application/x-www-form-urlencoded", []byte("field=city")).
			AssertUnsupportedMediaType().
			AssertJSONPath("message", "The request body must be JSON.")
		client.PostBody(url, "application/json", []byte(`{"field": `)).AssertBadRequest()
	}
}

func TestASubmissionThatIsntAnObjectReadsAsEmpty(t *testing.T) {
	client := newPage(t, filament.NewForm("form").WithSchema(filament.NewTextInput("name").Required()))

	for _, body := range []string{"null", "[1]", `"x"`, ""} {
		client.WithHeader("Accept", "application/json").PostBody(formAction, "application/json", []byte(body)).AssertUnprocessable().AssertInvalid("name")
	}
}

func TestASubmitErrorReachesTheResponse(t *testing.T) {
	failWith := func(err error) *laraveltest.Client {
		return newPage(t, filament.NewForm("form").
			WithSubmit(func(context.Context, filament.FormState) error { return err }).
			WithSchema(filament.NewTextInput("name")))
	}

	failWith(web.Errorf(http.StatusConflict, "The post changed.")).
		From(editPage).PostJSON(formAction, map[string]any{"name": "Dan"}).
		AssertStatus(http.StatusConflict)

	var invalid validation.Errors
	invalid.Add("name", "The name is taken.")

	failWith(&web.InputError{Fields: invalid}).
		From(editPage).PostJSON(formAction, map[string]any{"name": "Dan"}).
		AssertInvalidMessage("name", "The name is taken.")
}
