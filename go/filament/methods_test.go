package filament_test

import (
	"net/http"
	"strings"
	"sync/atomic"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/validation"
	"go.laravel.com/web"

	"github.com/filamentphp/filament-go"
)

// citiesPage returns a client for a page whose form has a select of cities
// that depends on a live country.
func citiesPage(t *testing.T) *laraveltest.Client {
	t.Helper()

	return newPage(t, filament.NewForm("form").WithSchema(
		filament.NewTextInput("country").Live(),
		filament.NewSelect("city").WithOptionsUsing(func(ctx *filament.Context) ([]filament.SelectOption, error) {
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

func TestALiveFieldRendersItsFormWithTheState(t *testing.T) {
	client := citiesPage(t)
	update := map[string]any{"component": "form.country", "method": "afterStateUpdated", "updated": []string{"country"}}

	client.PostJSON(methodsURL, withState(update, map[string]any{"country": "fr"})).
		AssertOK().
		AssertJSONPath("schema.1.props.options", []map[string]any{{"value": "fr-city", "label": "City"}})

	// Without a state, or with a null one, the fields have their defaults.
	client.PostJSON(methodsURL, withState(update, nil)).
		AssertOK().
		AssertJSONPath("schema.1.props.options", []map[string]any{{"value": "-city", "label": "City"}})
	client.PostJSON(methodsURL, update).
		AssertOK().
		AssertJSONPath("schema.1.props.options", []map[string]any{{"value": "-city", "label": "City"}})
	client.PostJSON(methodsURL, withState(update, map[string]any{"country": nil})).
		AssertOK().
		AssertJSONPath("schema.1.props.options", []any{})
}

// withState returns body with state as its form's values.
func withState(body map[string]any, state any) map[string]any {
	return map[string]any{"component": body["component"], "method": body["method"], "updated": body["updated"], "state": state}
}

func TestAMethodNeedsAComponentAtItsAddressThatHasIt(t *testing.T) {
	client := citiesPage(t)

	for name, body := range map[string]map[string]any{
		"an unknown component":         {"component": "form.nope", "method": "afterStateUpdated"},
		"a field without methods":      {"component": "form.city", "method": "afterStateUpdated"},
		"a field without its form key": {"component": "country", "method": "afterStateUpdated"},
		"an unknown method":            {"component": "form.country", "method": "nope"},
		// Only a select that searches the server has a search method, and
		// options render with the form instead.
		"a search without WithSearchUsing": {"component": "form.city", "method": "search", "arguments": map[string]any{"search": "x"}},
		"options":                          {"component": "form.city", "method": "options"},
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
		"a text updated":     {map[string]any{"component": "form.city", "method": "options", "updated": "country"}, "updated"},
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
		AssertProp("page.schema.0.schema.0.props.afterStateUpdated", true).
		AssertProp("page.schema.0.schema.0.props.live", nil).
		AssertProp("page.schema.0.schema.1.props.afterStateUpdated", false).
		AssertProp("page.schema.0.schema.3.props.afterStateUpdated", false)

	// The title is unchanged, the locked field is disabled, and `is_admin`
	// isn't a field, so only the slug and the owner, as text, come back.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.title",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hello World", "slug": "", "owner_id": nil},
		"updated":   []string{"title"},
	}).AssertOK().
		AssertJSONPath("result", nil).
		AssertJSONPath("state", map[string]any{"slug": "hello-world", "owner_id": "5"})

	// Nothing changed, so there's no state, but the title's change renders
	// the form.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.title",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hi", "slug": "hi", "owner_id": "5"},
		"updated":   []string{"title"},
	}).AssertOK().AssertJSONPath("schema.0.key", "title").AssertJSONMissingPath("state")

	// A field without the hook or Live has no method. A disabled one has,
	// since its change still reaches the server, but its hook doesn't run.
	client.PostJSON(methodsURL, map[string]any{"component": "form.slug", "method": "afterStateUpdated"}).AssertNotFound()
	client.PostJSON(methodsURL, map[string]any{"component": "form.locked", "method": "afterStateUpdated"}).AssertOK()
}

func TestAfterStateUpdatedRunsTheHooksOfTheChangesItSendsAndOtherMethodsOnlyRead(t *testing.T) {
	var titleRuns atomic.Int32

	panics := func(*filament.Context) error {
		t.Error("the hook of a disabled or hidden field ran")

		return nil
	}

	client := newPage(t, filament.NewForm("form").WithSchema(
		filament.NewTextInput("title").WithAfterStateUpdated(func(ctx *filament.Context) error {
			titleRuns.Add(1)
			ctx.State.Set("slug", strings.ToLower(ctx.State.String("title")))

			return nil
		}),
		// Sees the slug the title's hook set before it.
		filament.NewTextInput("slug").WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.State.Set("path", "/"+ctx.State.String("slug"))

			return nil
		}),
		filament.NewTextInput("path"),
		filament.NewTextInput("locked").Disabled().WithAfterStateUpdated(panics),
		filament.NewTextInput("secret").Hidden().WithAfterStateUpdated(panics),
		filament.NewSelect("owner").
			WithSearchUsing(func(ctx *filament.Context, _ string) ([]filament.SelectOption, error) {
				path := ctx.State.String("path")
				// Dropped: a method only reads.
				ctx.State.Set("title", "changed")

				return []filament.SelectOption{filament.Option("1", path)}, nil
			}).
			WithOptionLabelUsing(func(*filament.Context, string) (string, bool, error) { return "", false, nil }),
	))

	assertTitleRuns := func(want int32) {
		t.Helper()

		if runs := titleRuns.Load(); runs != want {
			t.Fatalf("the title's hook ran %d times, want %d", runs, want)
		}
	}

	// The hooks run in the order the browser sends, whichever field's address
	// it calls.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.slug",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hello"},
		// A field changed twice runs once, in the place of its last change.
		"updated": []string{"title", "slug", "title", "locked", "secret", "nope", "slug"},
	}).AssertOK().
		AssertJSONPath("result", nil).
		AssertJSONPath("state", map[string]any{"slug": "hello", "path": "/hello"}).
		// The changes render the form.
		AssertJSONPath("schema.0.key", "title")
	assertTitleRuns(1)

	// Only the changes it sends run: the field it calls isn't one of them by
	// itself.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.title",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hi", "slug": "typed"},
		"updated":   []string{"slug"},
	}).AssertOK().AssertJSONPath("state", map[string]any{"path": "/typed"})
	assertTitleRuns(1)

	// A search sees the browser's values, runs no hook even when it's sent
	// changes, drops its own changes, and renders nothing.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.owner",
		"method":    "search",
		"arguments": map[string]any{"search": "x"},
		"state":     map[string]any{"title": "Hello", "path": "/typed"},
		"updated":   []string{"title", "slug"},
	}).AssertOK().AssertExactJSON(map[string]any{
		"result": []map[string]any{{"value": "1", "label": "/typed"}},
	})
	assertTitleRuns(1)
}
