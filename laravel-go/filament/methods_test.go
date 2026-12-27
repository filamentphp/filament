package filament_test

import (
	"bytes"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"go.laravel.com/laraveltest"
	"go.laravel.com/validation"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

// citiesPage returns a client for a page whose form has a select of cities
// that depends on a live country.
func citiesPage(t *testing.T) *laraveltest.Client {
	t.Helper()

	return newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("country").Live(true),
		forms.NewSelect("city").Options(func(ctx *filament.Context) ([]forms.SelectOption, error) {
			state := ctx.State

			if state.Get("country") == nil {
				return nil, nil
			}

			return []forms.SelectOption{forms.NewSelectOption(state.String("country")+"-city", "City")}, nil
		}),
	}))
}

// greeter is a custom component whose greet method greets the form's name
// field.
type greeter struct {
	filament.ComponentBase[*greeter]
}

func newGreeter(key string) *greeter {
	component := &greeter{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component.Key(key)
}

func (*greeter) Node() filament.Node {
	return filament.Node{Type: "greeter", Props: map[string]any{}}
}

func (*greeter) Methods() map[string]filament.Method {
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
	update := map[string]any{"component": "form", "method": "afterStateUpdated", "updated": []string{"country"}}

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

// withState returns body with state as its form's state.
func withState(body map[string]any, state any) map[string]any {
	return map[string]any{"component": body["component"], "method": body["method"], "updated": body["updated"], "state": state}
}

func TestAMethodNeedsAComponentAtItsAbsoluteKeyThatHasIt(t *testing.T) {
	client := citiesPage(t)

	for name, body := range map[string]map[string]any{
		"an unknown component":         {"component": "form.nope", "method": "afterStateUpdated"},
		"a field's own change":         {"component": "form.country", "method": "afterStateUpdated", "updated": []string{"country"}},
		"a field without methods":      {"component": "form.city", "method": "afterStateUpdated"},
		"a field without its form key": {"component": "country", "method": "afterStateUpdated"},
		"an unknown method":            {"component": "form.country", "method": "nope"},
		"an unknown form method":       {"component": "form", "method": "nope"},
		// Only a select that searches the server has a search method, and
		// options render with the form instead.
		"a search without remote options": {"component": "form.city", "method": "search", "arguments": map[string]any{"search": "x"}},
		"options":                         {"component": "form.city", "method": "options"},
	} {
		t.Run(name, func(t *testing.T) {
			client.PostJSON(methodsURL, body).AssertNotFound()
		})
	}
}

func TestACustomComponentsMethodGetsItsArgumentsAndItsFormsState(t *testing.T) {
	client := newPage(t,
		newGreeter("greeter"),
		forms.NewForm("form").Schema([]filament.Component{
			forms.NewTextInput("name"),
			schemas.NewSection("Inside").Schema([]filament.Component{newGreeter("greeter")}),
		}),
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

	// What didn't fit describes the method's types, so it isn't sent.
	client.PostJSON(methodsURL, map[string]any{"component": "greeter", "method": "greet", "arguments": map[string]any{"greeting": 1}}).
		AssertUnprocessable().
		AssertJSONPath("errors.arguments.0", "The arguments are invalid.").
		AssertDontSee("unmarshal")
	client.PostJSON(methodsURL, map[string]any{"component": "greeter", "method": "greet"}).
		AssertUnprocessable().
		AssertJSONPath("errors.arguments.0", "The arguments are invalid.")
}

func TestMethodsResolveOnlyTheRequestedFormWhenKeysOverlap(t *testing.T) {
	client := newPage(t,
		forms.NewForm("files").Schema([]filament.Component{
			forms.NewTextInput("name"),
			schemas.NewSection("Tools").Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{newGreeter("archive.dynamic")}, nil
			}),
		}),
		forms.NewForm("files.archive").Schema([]filament.Component{newGreeter("other")}),
		forms.NewForm("file"),
		newGreeter("files.archive.page"),
	)
	request := call("files.archive.dynamic", "greet", map[string]any{"greeting": "Hello"}, map[string]any{"name": "Dan"})
	request["form"] = "files"
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.text", "Hello, Dan")
	for _, form := range []string{"files.archive", "file", "unknown", ""} {
		request["form"] = form
		client.PostJSON(methodsURL, request).AssertNotFound()
	}
	request["component"] = "files.archive.other"
	client.PostJSON(methodsURL, request).AssertOK()
	request["form"] = "files"
	client.PostJSON(methodsURL, request).AssertNotFound()
	request["component"] = "files.archive.page"
	client.PostJSON(methodsURL, request).AssertNotFound()
	request["form"] = "files.archive.page"
	client.PostJSON(methodsURL, request).AssertNotFound()
	delete(request, "form")
	client.PostJSON(methodsURL, request).AssertOK().AssertJSONPath("result.text", "Hello, ")
	assertSubmitted(t, client.PostJSON(methodsURL, map[string]string{"form": "files.archive", "component": "files.archive", "method": "submit"}))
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

	client.PostBody(methodsURL, "application/x-www-form-urlencoded", []byte("component=form.city")).
		AssertUnsupportedMediaType().
		AssertJSONPath("message", "The request body must be JSON.")
	client.PostBody(methodsURL, "application/json", []byte(`{"component": `)).AssertBadRequest()
}

func TestASubmissionWithoutStateUsesTheDefaults(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("name").Required(true)}))

	for _, state := range []any{nil, map[string]any{}, map[string]any{"other": "x"}} {
		errors := assertErrors(t, client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "state": state}), "name")
		assertJSONEqual(t, errors["name"], "The name field is required.")
	}
}

func TestASubmitErrorReachesTheResponse(t *testing.T) {
	failWith := func(err error) *laraveltest.Client {
		return newPage(t, forms.NewForm("form").
			SubmitUsing(func(*filament.Context, map[string]any) error { return err }).
			Schema([]filament.Component{forms.NewTextInput("name")}))
	}

	submit(failWith(web.Errorf(http.StatusConflict, "The post changed.")), map[string]any{"name": "Dan"}).
		AssertStatus(http.StatusConflict)

	var invalid validation.Errors
	invalid.Add("name", "The name is taken.")

	// Its validation errors show under the fields, as the form's do.
	errors := assertErrors(t, submit(failWith(&web.InputError{Fields: invalid}), map[string]any{"name": "Dan"}), "name")
	assertJSONEqual(t, errors["name"], "The name is taken.")
}

func TestAnExcludedRepeaterHasNoSubmittedPositionsEvenWhenAnItemHasANumericKey(t *testing.T) {
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Submitted(false).Schema([]filament.Component{forms.NewTextInput("email")}),
	}).SubmitUsing(func(*filament.Context, map[string]any) error {
		var invalid validation.Errors
		invalid.Add("members.0.email", "No submitted member.")

		return &web.InputError{Fields: invalid}
	}))
	submit(client, map[string]any{"members": []string{"0"}, "members.0.email": "Ada"}).AssertOK().
		AssertExactJSON(map[string]any{"result": nil, "formErrors": []string{"No submitted member."}})
}

func TestRepeatersSharingAPathSubmitOneListAndMapErrorsOnce(t *testing.T) {
	var submitted any
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewRepeater("members").DefaultItems(0).Key("names").Schema([]filament.Component{forms.NewTextInput("name")}),
		forms.NewRepeater("members").DefaultItems(0).Key("emails").Schema([]filament.Component{forms.NewTextInput("email")}),
	}).SubmitUsing(func(_ *filament.Context, values map[string]any) error {
		submitted = values["members"]
		var invalid validation.Errors
		invalid.Add("members.0.email", "Already taken.")

		return &web.InputError{Fields: invalid}
	}))
	submit(client, map[string]any{
		"members":        []string{"1", "0"},
		"members.1.name": "Ada", "members.1.email": "ada@example.com",
		"members.0.name": "Bob", "members.0.email": "bob@example.com",
	}).AssertOK().AssertExactJSON(map[string]any{"result": nil, "errors": map[string]string{"members.1.email": "Already taken."}})
	assertJSONEqual(t, submitted, []any{
		map[string]any{"name": "Ada", "email": "ada@example.com"},
		map[string]any{"name": "Bob", "email": "bob@example.com"},
	})
}

func TestSubmitErrorsFollowSimpleRepeaterItemsUnlessTheTransformChangedTheList(t *testing.T) {
	for _, reorder := range []bool{false, true} {
		t.Run(fmt.Sprintf("reorder=%t", reorder), func(t *testing.T) {
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewRepeater("groups").DefaultItems(0).Simple(forms.NewRepeater("members").DefaultItems(0).Simple(forms.NewTextInput("email").Required(true)).
					SubmitUsing(func(_ *filament.Context, value any) (any, error) {
						if reorder {
							slices.Reverse(value.([]any))
						}

						return value, nil
					})),
			}).SubmitUsing(func(*filament.Context, map[string]any) error {
				var invalid validation.Errors
				invalid.Add("groups.0.1", "Already taken.")

				return &web.InputError{Fields: invalid}
			}))
			state := map[string]any{"groups": []string{"new"}, "groups.new.members": []string{"1", "0"}, "groups.new.members.1.email": "First", "groups.new.members.0.email": "Second"}
			response := submit(client, state).AssertOK()
			if reorder {
				response.AssertExactJSON(map[string]any{"result": nil, "formErrors": []string{"Already taken."}})
			} else {
				response.AssertExactJSON(map[string]any{"result": nil, "errors": map[string]string{"groups.new.members.0.email": "Already taken."}})
			}
			state["groups.new.members.1.email"] = nil
			assertErrors(t, submit(client, state), "groups.new.members.1.email")
		})
	}
}

type unencodableStatus struct{}

func (unencodableStatus) Node() filament.Node {
	return filament.Node{Type: "status", Props: map[string]any{"value": make(chan int)}}
}

func TestASuccessfulSubmitReportsReloadFailuresWithoutReturningState(t *testing.T) {
	for _, stage := range []string{"fill", "render", "panic", "encode"} {
		t.Run(stage, func(t *testing.T) {
			saves := 0
			failure := web.Errorf(http.StatusForbidden, "Private details")
			client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
				forms.NewTextInput("name").Default("Private value").Label(func(*filament.Context) (string, error) {
					if saves > 0 && stage == "render" {
						return "", failure
					}

					return "Name", nil
				}),
				schemas.NewSection("Status").Schema(func(*filament.Context) ([]filament.Component, error) {
					if saves > 0 && stage == "panic" {
						panic(failure)
					}
					if saves > 0 && stage == "encode" {
						return []filament.Component{unencodableStatus{}}, nil
					}

					return nil, nil
				}),
			}).FillUsing(func(*filament.Context) (any, error) {
				if saves > 0 && stage == "fill" {
					return nil, failure
				}

				return map[string]any{}, nil
			}).SubmitUsing(func(ctx *filament.Context, _ map[string]any) error {
				saves++

				return filament.NewNotification().ID("post").Title("Saved").Send(ctx.Request())
			}))
			response := submit(client, map[string]any{}).AssertOK().AssertExactJSON(map[string]any{
				"result": nil, "savedWithoutReload": true,
				"notifications": []map[string]any{{"id": "post", "title": "Saved"}},
			})
			if saves != 1 || len(response.Reported) != 1 {
				t.Fatalf("got %d saves and %d reports, want one each", saves, len(response.Reported))
			}
		})
	}
}

func TestASubmitHandlerReceivesTheValuesDecodedIntoItsType(t *testing.T) {
	type address struct {
		City string `json:"city"`
	}

	type profile struct {
		Name    string  `json:"name"`
		Email   *string `json:"email"`
		Address address `json:"address"`
	}

	var submitted profile

	client := newPage(t, forms.NewForm("form").
		SubmitUsing(func(_ *filament.Context, values profile) error {
			submitted = values

			return nil
		}).
		Schema([]filament.Component{
			forms.NewTextInput("name"),
			forms.NewTextInput("email"),
			schemas.NewSection("Address").StatePath("address").Schema([]filament.Component{forms.NewTextInput("city")}),
		}))

	assertSubmitted(t, submit(client, map[string]any{"name": "Dan", "email": "", "address.city": "York"}))

	// An empty text input submits null, which leaves a pointer nil.
	if submitted.Name != "Dan" || submitted.Email != nil || submitted.Address.City != "York" {
		t.Fatalf("submitted %+v", submitted)
	}

	// A type that doesn't fit the form is the app's bug, not the user's input.
	misfit := newPage(t, forms.NewForm("form").
		SubmitUsing(func(*filament.Context, struct{ Name int }) error { return nil }).
		Schema([]filament.Component{forms.NewTextInput("name")}))

	submit(misfit, map[string]any{"name": "Dan"}).AssertStatus(http.StatusInternalServerError)
}

func TestFieldsThatShareAStatePathActAsTheOneThatShows(t *testing.T) {
	var (
		submitted map[string]any
		hooks     []string
	)

	plan := func(want string) func(ctx *filament.Context) (bool, error) {
		return func(ctx *filament.Context) (bool, error) { return ctx.State.String("plan") == want, nil }
	}
	hook := func(name string) func(ctx *filament.Context) error {
		return func(ctx *filament.Context) error {
			hooks = append(hooks, name)
			ctx.State.Set("note", name)

			return nil
		}
	}

	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"price": "0"}, nil }).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			submitted = values

			return nil
		}).
		Schema([]filament.Component{
			forms.NewSelect("plan").Options([]forms.SelectOption{forms.NewSelectOption("free", "Free"), forms.NewSelectOption("paid", "Paid")}),
			// The free plan shows its price, which the user can't change.
			forms.NewTextInput("price").Key("free_price").Disabled(true).Visible(plan("free")).
				AfterStateUpdated(hook("free")).PartiallyRenderAfterStateUpdated(true),
			forms.NewTextInput("price").Key("paid_price").Required(true).Visible(plan("paid")).
				AfterStateUpdated(hook("paid")).PartiallyRenderAfterStateUpdated(true),
			forms.NewTextInput("note"),
		}))

	// On the paid plan, the price the user typed is kept, and only the shown
	// field's hook runs, but each field at the path renders.
	nodes := renderedNodes(t, client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"plan": "paid", "price": "30"},
		"updated":   []string{"price"},
	}).AssertOK().AssertJSONPath("state", map[string]any{"note": "paid"}))
	assertKeys(t, nodes, "form.free_price", "form.paid_price")

	assertSubmitted(t, submit(client, map[string]any{"plan": "paid", "price": "30"}))

	if submitted["price"] != "30" || !slices.Equal(hooks, []string{"paid"}) {
		t.Fatalf("submitted %v after the hooks %v, want the price 30 after the paid hook", submitted, hooks)
	}

	// On the free plan, the shown field is disabled, so the price keeps its
	// initial value.
	assertSubmitted(t, submit(client, map[string]any{"plan": "free", "price": "30"}))

	if submitted["price"] != nil && submitted["price"] != "" {
		t.Fatalf("submitted %v, want no price, which is disabled", submitted)
	}

	// The form loads again without a plan, which hides both fields by a
	// callback, so the browser gets no price.
	submit(client, map[string]any{"plan": "free", "price": "30"}).AssertJSONMissingPath("submitted.state.price")
}

func TestAHookThatHidesAnotherFieldAtItsStatePathSkipsThatFieldsHook(t *testing.T) {
	var hooks []string

	hook := func(name string, plan string) func(ctx *filament.Context) error {
		return func(ctx *filament.Context) error {
			hooks = append(hooks, name)

			if plan != "" {
				ctx.State.Set("plan", plan)
			}

			return nil
		}
	}

	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("plan"),
		forms.NewTextInput("price").Key("first").
			Disabled(func(*filament.Context) (bool, error) { return false, nil }).
			AfterStateUpdated(hook("first", "free")),
		forms.NewTextInput("price").Key("second").
			Visible(func(ctx *filament.Context) (bool, error) { return ctx.State.String("plan") == "paid", nil }).
			AfterStateUpdated(hook("second", "")),
	}))

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"plan": "paid", "price": "30"},
		"updated":   []string{"price"},
	}).AssertOK().AssertJSONPath("state.plan", "free")

	if diff := gocmp.Diff([]string{"first"}, hooks); diff != "" {
		t.Fatalf("hooks (-want +got):\n%s", diff)
	}
}

func TestAfterStateUpdatedSendsOnlyTheEnabledFieldsItChanged(t *testing.T) {
	client := newPage(t, forms.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) { return map[string]any{"locked": "kept"}, nil }).
		Schema([]filament.Component{
			forms.NewTextInput("title").AfterStateUpdated(func(ctx *filament.Context) error {
				title := ctx.State.String("title")

				ctx.State.Set("title", title)
				ctx.State.Set("slug", strings.ToLower(strings.ReplaceAll(title, " ", "-")))
				ctx.State.Set("owner_id", 5)
				ctx.State.Set("locked", "changed")
				ctx.State.Set("is_admin", true)

				// Later reads see the values set before them.
				if ctx.State.Get("owner_id") != 5 {
					t.Errorf("owner_id is %v after setting it", ctx.State.Get("owner_id"))
				}

				return nil
			}),
			forms.NewTextInput("slug"),
			forms.NewSelect("owner_id").Options([]forms.SelectOption{forms.NewSelectOption("5", "Five")}),
			forms.NewTextInput("locked").Disabled(true).AfterStateUpdated(func(*filament.Context) error {
				t.Error("the hook of a disabled field ran")

				return nil
			}),
		}))

	client.Get(editPage).
		AssertProp("page.schema.0.schema.0.props.live", nil)

	// The title is unchanged, the locked field is disabled, and `is_admin`
	// isn't a field, so only the slug and the owner, as text, come back.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hello World", "slug": "", "owner_id": nil, "locked": "kept"},
		"updated":   []string{"title"},
	}).AssertOK().
		AssertJSONPath("result", nil).
		AssertJSONPath("state", map[string]any{"slug": "hello-world", "owner_id": "5"})

	// Nothing changed, so there's no state, but the title's change renders
	// the form.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hi", "slug": "hi", "owner_id": "5", "locked": "kept"},
		"updated":   []string{"title"},
	}).AssertOK().AssertJSONPath("schema.0.key", "form.title").AssertJSONMissingPath("state")

	// Changes reach the server through the form: fields have no
	// afterStateUpdated of their own.
	for _, field := range []string{"form.title", "form.slug"} {
		client.PostJSON(methodsURL, map[string]any{"component": field, "method": "afterStateUpdated", "updated": []string{"title"}}).AssertNotFound()
	}
}

func TestAfterStateUpdatedRunsTheHooksOfTheChangesItSendsAndOtherMethodsOnlyRead(t *testing.T) {
	var titleRuns atomic.Int32

	panics := func(*filament.Context) error {
		t.Error("the hook of a disabled or hidden field ran")

		return nil
	}

	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("title").AfterStateUpdated(func(ctx *filament.Context) error {
			titleRuns.Add(1)
			ctx.State.Set("slug", strings.ToLower(ctx.State.String("title")))

			return nil
		}),
		// Sees the slug the title's hook set before it.
		forms.NewTextInput("slug").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.State.Set("path", "/"+ctx.State.String("slug"))

			return nil
		}),
		forms.NewTextInput("path"),
		forms.NewTextInput("locked").Disabled(true).AfterStateUpdated(panics),
		forms.NewTextInput("secret").Hidden(true).AfterStateUpdated(panics),
		forms.NewSelect("owner").
			Searchable(true).
			Options(func(ctx *filament.Context, search *string) ([]forms.SelectOption, error) {
				if search == nil {
					return nil, nil
				}
				path := ctx.State.String("path")
				// Dropped: a method only reads.
				ctx.State.Set("title", "changed")

				return []forms.SelectOption{forms.NewSelectOption("1", path)}, nil
			}).
			GetOptionLabelsUsing(func(*filament.Context, []string) ([]forms.SelectOption, error) { return nil, nil }),
	}))

	assertTitleRuns := func(want int32) {
		t.Helper()

		if runs := titleRuns.Load(); runs != want {
			t.Fatalf("the title's hook ran %d times, want %d", runs, want)
		}
	}

	// The hooks run in the order the browser sends.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hello", "slug": "", "path": "", "locked": "", "secret": "", "owner": nil},
		// A field changed twice runs once, in the place of its last change.
		"updated": []string{"title", "slug", "title", "locked", "secret", "nope", "slug"},
	}).AssertOK().
		AssertJSONPath("result", nil).
		AssertJSONPath("state", map[string]any{"slug": "hello", "path": "/hello"}).
		// The changes render the form.
		AssertJSONPath("schema.0.key", "form.title")
	assertTitleRuns(1)

	// Only the changes it sends run.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"title": "Hi", "slug": "typed", "path": "", "locked": "", "secret": "", "owner": nil},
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

func TestKeysAndStatePathsNestAndSubmitRunsHooksValidatesAndSavesInOneRequest(t *testing.T) {
	var submitted map[string]any

	client := newPage(t, forms.NewForm("form").
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			submitted = values

			return nil
		}).
		Schema([]filament.Component{
			// A key nests keys, and a state path nests state, each on its own.
			schemas.NewSection("Billing").Key("billing").StatePath("address").Schema([]filament.Component{
				forms.NewTextInput("city").Required(true).AfterStateUpdated(func(ctx *filament.Context) error {
					city := ctx.State.String("address.city")
					ctx.State.Set("address.postcode", city[:1]+"1")

					return nil
				}),
			}),
			schemas.NewSection("Contact").StatePath("contact").Schema([]filament.Component{
				forms.NewTextInput("email").Required(true),
				forms.NewTextInput("address.postcode").Key("postcode"),
			}),
			forms.NewTextInput("address.postcode"),
		}))

	client.Get(editPage).
		AssertOK().
		AssertProp("page.schema.0.key", "form").
		AssertProp("page.schema.0.schema.0.key", "form.billing").
		AssertProp("page.schema.0.schema.0.schema.0.key", "form.billing.city").
		AssertProp("page.schema.0.schema.0.schema.0.props.name", "address.city").
		// A section without a key adds nothing to the keys inside it.
		AssertProp("page.schema.0.schema.1.schema.0.key", "form.email").
		AssertProp("page.schema.0.schema.1.schema.0.props.name", "contact.email").
		// Key replaces the name in the key, not in the state path.
		AssertProp("page.schema.0.schema.1.schema.1.key", "form.postcode").
		AssertProp("page.schema.0.schema.1.schema.1.props.name", "contact.address.postcode").
		AssertProp("page.schema.0.schema.2.key", "form.address.postcode").
		AssertProp("page.schema.0.props.state", map[string]any{
			"address.city":             "",
			"contact.email":            "",
			"contact.address.postcode": "",
			"address.postcode":         "",
		})

	// The form runs a field's hook, which sets state by state path, and a
	// component is only found at its absolute key.
	empty := map[string]any{"address.city": "", "contact.email": "", "contact.address.postcode": "", "address.postcode": ""}
	response := client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     holding(empty, map[string]any{"address.city": "Leeds"}),
		"updated":   []string{"address.city"},
	}).AssertOK().JSON[map[string]any]()
	assertJSONEqual(t, response["state"], map[string]any{"address.postcode": "L1"})
	client.PostJSON(methodsURL, map[string]any{"component": "form.city", "method": "afterStateUpdated", "updated": []string{"address.city"}}).
		AssertNotFound()

	// Submitting runs the pending hooks first, and returns their changes with
	// the errors, by state path, without saving.
	invalid := submitWith(client, holding(empty, map[string]any{"address.city": "York"}), "address.city")
	errors := assertErrors(t, invalid, "contact.email")
	assertJSONEqual(t, errors["contact.email"], "The email field is required.")
	assertJSONEqual(t, invalid.JSON[map[string]any]()["state"], map[string]any{"address.postcode": "Y1"})

	if submitted != nil {
		t.Fatalf("an invalid submission ran the handler with %v", submitted)
	}

	// A valid submission saves the hooks' values, nested by state path, and
	// the form loads again.
	valid := submitWith(client, map[string]any{"address.city": "York", "contact.email": "ada@example.com"}, "address.city")
	assertSubmitted(t, valid)
	valid.AssertJSONPath("submitted.schema.0.key", "form.billing")

	assertJSONEqual(t, submitted, map[string]any{
		"address": map[string]any{"city": "York", "postcode": "Y1"},
		"contact": map[string]any{"email": "ada@example.com", "address": map[string]any{"postcode": nil}},
	})
}

// submitWith calls the submit method of the form "form" with state, and the
// changes to the fields at the state paths updated not yet sent.
func submitWith(client *laraveltest.Client, state map[string]any, updated ...string) *webtest.Response {
	return client.PostJSON(methodsURL, map[string]any{"component": "form", "method": "submit", "state": state, "updated": updated})
}

// shaped is a custom component whose echo method takes arguments with an
// embedded struct, an optional field and a field of any value.
type shaped struct {
	filament.ComponentBase[*shaped]
}

func newShaped() *shaped {
	component := &shaped{}
	component.ComponentBase = filament.NewComponentBase(component)

	return component.Key("shaped")
}

type shapedBase struct {
	Item string `json:"item"`
}

type untaggedArgument struct {
	Item string
}

type taggedArgument struct {
	Number int `json:"Item"`
}

type aliasedArguments struct {
	Count int            `json:"count"`
	Names []string       `json:"names"`
	Items map[string]int `json:"items,omitempty"`
	Since struct {
		At json.Number `json:"at"`
	} `json:"since"`
}

type rejectedArgument string

func (*rejectedArgument) UnmarshalJSON(raw []byte) error {
	return fmt.Errorf("custom decoder rejected %s", raw)
}

type argumentDecoder struct {
	Internal string `json:"internal"`
}

func (*argumentDecoder) UnmarshalJSON([]byte) error { return nil }

// Exported so `encoding/json` can allocate the embedded pointer.
type OptionalArgumentGroup struct {
	Note string `json:"note"`
}

func (*shaped) Node() filament.Node {
	return filament.Node{Type: "shaped", Props: map[string]any{}}
}

func (*shaped) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"pointer": filament.NewMethod(func(_ *filament.Context, arguments *shapedBase) (*shapedBase, error) {
			return arguments, nil
		}),
		"map": filament.NewMethod(func(_ *filament.Context, arguments map[string]shapedBase) (map[string]shapedBase, error) {
			return arguments, nil
		}),
		"aliases": filament.NewMethod(func(_ *filament.Context, arguments aliasedArguments) (aliasedArguments, error) {
			return arguments, nil
		}),
		"case": filament.NewMethod(func(_ *filament.Context, arguments struct {
			Upper string `json:"WORD"`
			Lower int    `json:"word"`
		},
		) (string, error) {
			return fmt.Sprintf("%s:%d", arguments.Upper, arguments.Lower), nil
		}),
		"dominance": filament.NewMethod(func(_ *filament.Context, arguments struct {
			untaggedArgument
			taggedArgument
			shapedBase
			Item int `json:"item"`
		},
		) (string, error) {
			return fmt.Sprintf("%d:%d", arguments.Number, arguments.Item), nil
		}),
		"custom": filament.NewMethod(func(_ *filament.Context, _ struct {
			Value rejectedArgument `json:"value"`
		},
		) (any, error) {
			return nil, nil
		}),
		"decoded": filament.NewMethod(func(_ *filament.Context, _ struct{ *argumentDecoder }) (string, error) {
			return "decoded", nil
		}),
		"optional": filament.NewMethod(func(_ *filament.Context, arguments struct {
			Count int `json:"count"`
			*OptionalArgumentGroup
		},
		) (bool, error) {
			return arguments.OptionalArgumentGroup != nil, nil
		}),
		"echo": filament.NewMethod(func(_ *filament.Context, arguments struct {
			shapedBase
			Note  *string `json:"note"`
			Value any     `json:"value"`
		},
		) (string, error) {
			return fmt.Sprint(arguments.Item, arguments.Value), nil
		}),
		"nest": filament.NewMethod(func(_ *filament.Context, arguments struct {
			Base  shapedBase   `json:"base"`
			Items []shapedBase `json:"items"`
			When  time.Time    `json:"when"`
		},
		) (int, error) {
			return len(arguments.Items), nil
		}),
	}
}

func TestAMethodNeedsEachRequiredArgumentAsEncodingJSONNamesIt(t *testing.T) {
	client := newPage(t, newShaped())
	call := func(arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "echo", "arguments": arguments})
	}

	// An embedded struct's fields are the arguments' own, an optional one can
	// be left out, and a null is a value only for a pointer or an interface,
	// as only an Option or a serde_json::Value holds one in Rust.
	call(map[string]any{"item": "a", "value": nil}).AssertOK().AssertExactJSON(map[string]any{"result": "a<nil>"})
	call(map[string]any{"ITEM": "a", "value": 1}).AssertOK().AssertExactJSON(map[string]any{"result": "a1"})

	for _, arguments := range []map[string]any{{"value": 1}, {"item": "a"}, {"item": nil, "value": 1}} {
		call(arguments).AssertUnprocessable().AssertJSONPath("errors.arguments.0", "The arguments are invalid.")
	}

	// The same holds at any depth: inside a struct, a list's items, and theirs.
	when := "2026-12-07T00:00:00Z"
	nest := func(arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "nest", "arguments": arguments})
	}

	nest(map[string]any{"base": map[string]any{"item": "a"}, "items": []any{map[string]any{"item": "b"}}, "when": when}).
		AssertOK().
		AssertExactJSON(map[string]any{"result": 1})

	for _, arguments := range []map[string]any{
		{"base": map[string]any{}, "items": []any{}, "when": when},
		{"base": map[string]any{"item": nil}, "items": []any{}, "when": when},
		{"base": map[string]any{"item": "a"}, "items": []any{nil}, "when": when},
		{"base": map[string]any{"item": "a"}, "items": []any{map[string]any{}}, "when": when},
		{"base": map[string]any{"item": "a"}, "items": []any{}, "when": nil},
	} {
		nest(arguments).AssertUnprocessable().AssertJSONPath("errors.arguments.0", "The arguments are invalid.")
	}
}

func TestRequiredFieldsAreCheckedThroughTopLevelPointersAndMaps(t *testing.T) {
	client := newPage(t, newShaped(), forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("row.item"),
	}).SubmitUsing(func(_ *filament.Context, values map[string]shapedBase) error {
		if values["row"].Item != "book" {
			t.Errorf("got %v, want a book", values)
		}

		return nil
	}))
	call := func(method string, arguments map[string]any) *webtest.Response {
		return client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": method, "arguments": arguments})
	}
	for _, invalid := range []map[string]any{{}, {"item": nil}} {
		call("pointer", invalid).AssertUnprocessable().AssertInvalid("arguments")
		call("map", map[string]any{"row": invalid}).AssertUnprocessable().AssertInvalid("arguments")
	}
	item := map[string]any{"item": "book"}
	call("pointer", item).AssertOK().AssertJSONPath("result.item", "book")
	call("map", map[string]any{"row": item}).AssertOK().AssertJSONPath("result.row.item", "book")
	submit(client, map[string]any{"row.item": ""}).AssertInternalServerError()
	assertSubmitted(t, submit(client, map[string]any{"row.item": "book"}))
}

func TestInvalidMethodArgumentValuesStayOutOfDebugLogs(t *testing.T) {
	client := newPage(t, newShaped())
	var output bytes.Buffer
	previous := slog.Default()
	slog.SetDefault(slog.New(slog.NewTextHandler(&output, &slog.HandlerOptions{Level: slog.LevelDebug})))
	t.Cleanup(func() { slog.SetDefault(previous) })

	for _, test := range []struct {
		method    string
		arguments map[string]any
	}{
		{"aliases", map[string]any{"count": 3, "names": []string{}, "since": map[string]any{"at": "private-sentinel"}}},
		{"custom", map[string]any{"value": "private-sentinel"}},
		{"map", map[string]any{"private-sentinel": nil}},
	} {
		output.Reset()
		client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": test.method, "arguments": test.arguments}).
			AssertUnprocessable().AssertJSONPath("errors.arguments.0", "The arguments are invalid.")
		if !strings.Contains(output.String(), "A component method's arguments are invalid.") {
			t.Fatal("the invalid argument event was not logged")
		}
		if strings.Contains(output.String(), "private-sentinel") {
			t.Errorf("the debug log contains the argument value: %s", output.String())
		}
	}
}

func TestEveryArgumentAliasMustIndependentlyFitItsNativeField(t *testing.T) {
	client := newPage(t, newShaped())
	for _, test := range []struct {
		arguments string
		valid     bool
	}{
		{`{"COUNT":3,"since":{"AT":1},"names":[],"unknown":null}`, true},
		{`{"count":3,"since":{"at":1},"NAMES":["a"],"names":[]}`, true},
		{`{"count":3,"since":{"at":1},"NAMES":[],"names":null}`, false},
		{`{"count":3,"since":{"at":1},"NAMES":null,"names":[]}`, false},
		{`{"COUNT":3,"count":null,"since":{"at":1},"names":[]}`, false},
		{`{"count":3,"SINCE":{},"since":{"at":1},"names":[]}`, false},
		{`{"count":3,"since":{"at":1},"names":[],"ITEMS":{"left":null},"items":{"right":2}}`, false},
	} {
		t.Run(test.arguments, func(t *testing.T) {
			for range 12 {
				response := client.WithHeader("Accept", "application/json").PostBody(methodsURL, "application/json", []byte(`{"component":"shaped","method":"aliases","arguments":`+test.arguments+`}`))
				if test.valid {
					response.AssertOK().AssertJSONPath("result.count", 3).AssertJSONPath("result.names", []any{})
				} else {
					response.AssertUnprocessable().AssertJSONPath("errors.arguments.0", "The arguments are invalid.")
				}
			}
		})
	}
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "case", "arguments": map[string]any{"WORD": "upper", "word": 7}}).
		AssertOK().AssertExactJSON(map[string]any{"result": "upper:7"})
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "case", "arguments": map[string]any{"WoRd": "folded", "word": 9}}).
		AssertOK().AssertExactJSON(map[string]any{"result": "folded:9"})
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "dominance", "arguments": map[string]any{"Item": 4, "item": 8}}).
		AssertOK().AssertExactJSON(map[string]any{"result": "4:8"})
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "decoded", "arguments": map[string]any{}}).
		AssertOK().AssertExactJSON(map[string]any{"result": "decoded"})
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "optional", "arguments": map[string]any{"count": 3}}).
		AssertOK().AssertExactJSON(map[string]any{"result": false})
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "optional", "arguments": map[string]any{"count": 3, "note": "present"}}).
		AssertOK().AssertExactJSON(map[string]any{"result": true})
	client.PostJSON(methodsURL, map[string]any{"component": "shaped", "method": "optional", "arguments": map[string]any{"count": 3, "note": nil}}).
		AssertUnprocessable()
}

func TestTypedSubmissionsValidateEveryBoundAlias(t *testing.T) {
	invalid := false
	submissions := 0
	client := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{
		forms.NewTextInput("names").SubmitUsing(func(*filament.Context, any) (any, error) { return []string{}, nil }),
		forms.NewTextInput("NAMES").SubmitUsing(func(*filament.Context, any) (any, error) {
			if invalid {
				return nil, nil
			}

			return []string{"earlier"}, nil
		}),
	}).SubmitUsing(func(_ *filament.Context, arguments struct {
		Names []string `json:"names"`
	},
	) error {
		submissions++
		assertJSONEqual(t, arguments.Names, []string{})

		return nil
	}))
	assertSubmitted(t, submit(client, map[string]any{}))
	invalid = true
	for range 12 {
		submit(client, map[string]any{}).AssertInternalServerError()
	}
	if submissions != 1 {
		t.Fatalf("got %d submissions, want only the valid one", submissions)
	}
}

func TestTypedSubmissionsKeepOptionalEmbeddingsAndCustomDecoders(t *testing.T) {
	submissions := 0
	optional := newRawInputPage(t, forms.NewForm("form").Schema([]filament.Component{forms.NewTextInput("title")}).
		SubmitUsing(func(_ *filament.Context, arguments struct {
			Title string `json:"title"`
			*OptionalArgumentGroup
		},
		) error {
			submissions++
			if arguments.Title != "Submitted" || arguments.OptionalArgumentGroup != nil {
				t.Errorf("got %v, want Submitted with no optional group", arguments)
			}

			return nil
		}))
	assertSubmitted(t, submit(optional, map[string]any{"title": "Submitted"}))
	custom := newRawInputPage(t, forms.NewForm("form").SubmitUsing(func(_ *filament.Context, _ struct{ *argumentDecoder }) error {
		submissions++
		return nil
	}))
	assertSubmitted(t, submit(custom, map[string]any{}))
	if submissions != 2 {
		t.Fatalf("got %d submissions, want 2", submissions)
	}
}
