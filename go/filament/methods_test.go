package filament_test

import (
	"net/http"
	"strings"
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
		filament.NewSelect("city").DependsOn("country").WithOptionsUsing(func(ctx *filament.Context) ([]filament.SelectOption, error) {
			state := ctx.State

			if state["country"] == nil {
				return nil, nil
			}

			return []filament.SelectOption{filament.Option(state.String("country")+"-city", "City")}, nil
		}),
	))
}

// greeter is a custom component whose greet method greets the form's name
// field.
type greeter struct{ key string }

func (g greeter) Node() filament.Node {
	return filament.Node{Type: "greeter", Props: map[string]any{}}
}

func (g greeter) Key() string { return g.key }

func (g greeter) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"greet": filament.NewMethod(func(ctx *filament.Context, arguments struct {
			Greeting string `json:"greeting"`
		},
		) (map[string]string, error) {
			return map[string]string{"text": arguments.Greeting + ", " + ctx.State.String("name")}, nil
		}),
	}
}

func TestTheOptionsMethodLoadsASelectsOptionsForTheState(t *testing.T) {
	client := citiesPage(t)

	client.PostJSON(methodsURL, map[string]any{"component": "form.city", "method": "options", "state": map[string]any{"country": "fr"}}).
		AssertOK().
		AssertExactJSON(map[string]any{"result": []map[string]any{{"value": "fr-city", "label": "City"}}})

	// Without a state, or with a null one, the fields have their defaults.
	client.PostJSON(methodsURL, map[string]any{"component": "form.city", "method": "options", "state": nil}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "-city", "label": "City"}})
	client.PostJSON(methodsURL, map[string]any{"component": "form.city", "method": "options"}).
		AssertOK().
		AssertJSONPath("result", []map[string]any{{"value": "-city", "label": "City"}})
	client.PostJSON(methodsURL, map[string]any{"component": "form.city", "method": "options", "state": map[string]any{"country": nil}}).
		AssertOK().
		AssertExactJSON(map[string]any{"result": []any{}})
}

func TestAMethodNeedsAComponentAtItsAddressThatHasIt(t *testing.T) {
	client := citiesPage(t)

	for name, body := range map[string]map[string]any{
		"an unknown component":         {"component": "form.nope", "method": "options"},
		"a field without methods":      {"component": "form.country", "method": "options"},
		"a field without its form key": {"component": "city", "method": "options"},
		"an unknown method":            {"component": "form.city", "method": "nope"},
		// Only a select that searches the server has a search method.
		"a search without WithSearchUsing": {"component": "form.city", "method": "search", "arguments": map[string]any{"search": "x"}},
	} {
		t.Run(name, func(t *testing.T) {
			client.PostJSON(methodsURL, body).AssertNotFound()
		})
	}
}

func TestACustomComponentsMethodGetsItsArgumentsAndItsFormsState(t *testing.T) {
	client := newPage(t,
		greeter{key: "greeter"},
		filament.NewForm("form").WithSchema(
			filament.NewTextInput("name"),
			filament.NewSection("Inside").WithSchema(greeter{key: "greeter"}),
		),
	)

	client.PostJSON(methodsURL, map[string]any{
		"component": "form.greeter",
		"method":    "greet",
		"arguments": map[string]any{"greeting": "Hello"},
		"state":     map[string]any{"name": "Dan", "other": "dropped"},
	}).AssertOK().AssertExactJSON(map[string]any{"result": map[string]any{"text": "Hello, Dan"}})

	// Outside a form, the state is empty, whatever the browser sends.
	client.PostJSON(methodsURL, map[string]any{
		"component": "greeter",
		"method":    "greet",
		"arguments": map[string]any{"greeting": "Hi"},
		"state":     map[string]any{"name": "Dan"},
	}).AssertOK().AssertExactJSON(map[string]any{"result": map[string]any{"text": "Hi, "}})

	client.PostJSON(methodsURL, map[string]any{"component": "greeter", "method": "greet", "arguments": map[string]any{"greeting": 1}}).
		AssertUnprocessable().
		AssertInvalid("arguments")
}

func TestTheMethodsRouteRejectsABodyOfTheWrongShape(t *testing.T) {
	client := citiesPage(t)

	for name, test := range map[string]struct {
		body  any
		field string
	}{
		"no component":       {map[string]any{"method": "options"}, "component"},
		"an empty component": {map[string]any{"component": "", "method": "options"}, "component"},
		"a numeric method":   {map[string]any{"component": "form.city", "method": 1}, "method"},
		"no method":          {map[string]any{"component": "form.city"}, "method"},
		"a list state":       {map[string]any{"component": "form.city", "method": "options", "state": []string{"fr"}}, "state"},
		"a text state":       {map[string]any{"component": "form.city", "method": "options", "state": "fr"}, "state"},
		"list arguments":     {map[string]any{"component": "form.city", "method": "options", "arguments": []any{1}}, "arguments"},
		// A body that isn't an object reads as an empty one.
		"a list body": {[]any{1}, "component"},
		"a null body": {nil, "component"},
	} {
		t.Run(name, func(t *testing.T) {
			client.PostJSON(methodsURL, test.body).AssertUnprocessable().AssertInvalid(test.field)
		})
	}

	client.WithHeader("Accept", "application/json").PostBody(methodsURL, "application/json", nil).AssertUnprocessable().AssertInvalid("component")
}

func TestFormRoutesNeedAJSONBody(t *testing.T) {
	client := citiesPage(t).WithHeader("Accept", "application/json")

	for _, url := range []string{formAction, methodsURL} {
		client.PostBody(url, "application/x-www-form-urlencoded", []byte("component=form.city")).
			AssertUnsupportedMediaType().
			AssertJSONPath("message", "The request body must be JSON.")
		client.PostBody(url, "application/json", []byte(`{"component": `)).AssertBadRequest()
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
			WithSubmit(func(*filament.Context) error { return err }).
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

func TestAfterStateUpdatedSendsOnlyTheEnabledFieldsItChanged(t *testing.T) {
	client := newPage(t, filament.NewForm("form").
		WithFill(func(*filament.Context) (any, error) { return map[string]any{"locked": "kept"}, nil }).
		WithSchema(
			filament.NewTextInput("title").WithAfterStateUpdated(func(ctx *filament.Context) error {
				title := ctx.State.String("title")

				ctx.State.Set("title", title)
				ctx.State.Set("slug", strings.ToLower(strings.ReplaceAll(title, " ", "-")))
				ctx.State.Set("owner_id", 5)
				ctx.State.Set("locked", "changed")
				ctx.State.Set("is_admin", true)

				// Later reads see the values set before them.
				if ctx.State["owner_id"] != 5 {
					t.Errorf("owner_id is %v after setting it", ctx.State["owner_id"])
				}

				return nil
			}),
			filament.NewTextInput("slug"),
			filament.NewSelect("owner_id").WithOptions(filament.Option("5", "Five")),
			filament.NewTextInput("locked").Disabled().WithAfterStateUpdated(func(*filament.Context) error {
				t.Error("the hook of a disabled field ran")

				return nil
			}),
		))

	client.Get(editPage).
		AssertProp("page.schema.0.schema.0.key", "title").
		// A text input without the hook has no methods, so no key.
		AssertProp("page.schema.0.schema.1", map[string]any{"type": "text-input", "props": map[string]any{
			"name": "slug", "afterStateUpdated": false, "label": "Slug", "type": "text", "placeholder": nil, "helperText": nil,
			"prefix": nil, "suffix": nil, "required": false, "disabled": false, "maxLength": nil,
		}})

	// The title is unchanged, the locked field is disabled, and `is_admin`
	// isn't a field, so only the slug and the owner, as text, come back.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.title",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hello World", "slug": "", "owner_id": nil},
	}).AssertOK().AssertExactJSON(map[string]any{"result": nil, "state": map[string]any{"slug": "hello-world", "owner_id": "5"}})

	// Nothing changed, so there's no state.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.title",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hi", "slug": "hi", "owner_id": "5"},
	}).AssertOK().AssertExactJSON(map[string]any{"result": nil})

	// A field without the hook has no method, and nor does a disabled one,
	// whose hook the user can't trigger.
	client.PostJSON(methodsURL, map[string]any{"component": "form.slug", "method": "afterStateUpdated"}).AssertNotFound()
	client.PostJSON(methodsURL, map[string]any{"component": "form.locked", "method": "afterStateUpdated"}).AssertNotFound()
}
