package filament_test

import (
	"cmp"
	"fmt"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"

	"github.com/filamentphp/filament-go"
)

func cities(ctx *filament.Context) ([]filament.SelectOption, error) {
	switch ctx.State.String("country") {
	case "fr":
		return []filament.SelectOption{filament.NewSelectOption("paris", "Paris")}, nil
	case "us":
		return []filament.SelectOption{filament.NewSelectOption("nyc", "New York")}, nil
	default:
		return nil, nil
	}
}

// liveCountry returns a live select of countries that clears the city.
func liveCountry() *filament.Select {
	return filament.NewSelect("country").
		WithOptions(filament.NewSelectOption("fr", "France"), filament.NewSelectOption("us", "United States")).
		Live().
		WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.State.Set("city", nil)

			return nil
		})
}

// update returns the request that sends the change to the field at the
// state path name to the form "form".
func update(name string, state map[string]any) map[string]any {
	return map[string]any{"component": "form", "method": "afterStateUpdated", "state": state, "updated": []string{name}}
}

func TestALiveFieldRendersTheFormAgainWithTheStateItsHookSet(t *testing.T) {
	// The label reads the country only some of the time, as a callback that
	// also depends on the time or the database would, so it renders right
	// only if every callback runs again.
	var readsCountry atomic.Bool

	client := newPage(t, filament.NewForm("form").WithSchema(
		liveCountry(),
		filament.NewSection("Address").WithSchema(
			filament.NewSelect("city").WithOptionsUsing(cities).WithLabelUsing(func(ctx *filament.Context) (string, error) {
				switch {
				case !readsCountry.Load():
					return "City", nil
				case ctx.State.String("city") != "":
					return "City (" + ctx.State.String("city") + ")", nil
				default:
					return "City in " + ctx.State.String("country"), nil
				}
			}),
		),
	))

	client.Get(editPage).
		AssertProp("page.schema.0.schema.0.props.runsHooks", true).
		AssertProp("page.schema.0.schema.0.props.live", map[string]any{"onBlur": false, "debounce": nil}).
		AssertProp("page.schema.0.schema.1.schema.0.props.label", "City").
		AssertProp("page.schema.0.schema.1.schema.0.props.options", []any{})

	readsCountry.Store(true)

	client.PostJSON(methodsURL, update("country", map[string]any{"country": "us", "city": "paris"})).
		AssertOK().
		AssertJSONPath("result", nil).
		// The hook cleared the city, and the form renders with that.
		AssertJSONPath("state", map[string]any{"city": nil}).
		AssertJSONPath("schema.1.schema.0.key", "form.city").
		AssertJSONPath("schema.1.schema.0.props.label", "City in us").
		AssertJSONPath("schema.1.schema.0.props.options", []map[string]any{{"value": "nyc", "label": "New York"}}).
		AssertJSONMissingPath("nodes")
}

// preview is a custom component that shows the form's country.
type preview struct{ key string }

func (preview) Node() filament.Node { return filament.Node{Type: "preview", Props: map[string]any{}} }

func (preview) Render(ctx *filament.Context) (filament.Node, error) {
	return filament.Node{Type: "preview", Props: map[string]any{"country": ctx.State["country"]}}, nil
}

func (p preview) Key() string { return cmp.Or(p.key, "preview") }

func (preview) Methods() map[string]filament.Method { return nil }

func TestALiveFieldCanRenderOnlySomeComponentsAgain(t *testing.T) {
	client := newPage(t, filament.NewForm("form").WithSchema(
		liveCountry().RendersOnly("city", "preview"),
		filament.NewSection("Address").WithSchema(filament.NewSelect("city").WithOptionsUsing(cities), preview{}),
		filament.NewSelect("region").
			WithOptions(filament.NewSelectOption("north", "North")).
			Live().
			RendersOnlyItself().
			WithHelperTextUsing(func(ctx *filament.Context) (string, error) {
				if region := ctx.State.String("region"); region != "" {
					return "In " + region, nil
				}

				return "", nil
			}),
		filament.NewTextInput("name"),
	))

	client.Get(editPage).AssertProp("page.schema.0.schema.1.schema.1.key", "form.preview")

	// Nodes are keyed by their absolute keys, which a section without a key
	// doesn't change.
	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("country", map[string]any{"country": "fr"})).
		AssertOK().
		AssertJSONMissingPath("schema"))
	assertKeys(t, nodes, "form.city", "form.preview")
	assertJSONEqual(t, nodes["form.city"].(map[string]any)["props"].(map[string]any)["options"], []map[string]any{{"value": "paris", "label": "Paris"}})
	assertJSONEqual(t, nodes["form.preview"].(map[string]any)["props"], map[string]any{"country": "fr"})

	nodes = renderedNodes(t, client.PostJSON(methodsURL, update("region", map[string]any{"region": "north"})).AssertOK())
	assertKeys(t, nodes, "form.region")
	assertJSONEqual(t, nodes["form.region"].(map[string]any)["props"].(map[string]any)["helperText"], "In north")

	// A request renders the keys that every field changed in it asks for, and
	// the whole form when one of them doesn't render partially.
	nodes = renderedNodes(t, client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"country": "fr", "region": "north"},
		"updated":   []string{"country", "region"},
	}).AssertOK())
	assertKeys(t, nodes, "form.city", "form.preview", "form.region")

	for key, node := range nodes {
		assertJSONEqual(t, node.(map[string]any)["key"], key)
	}

	client.PostJSON(methodsURL, map[string]any{
		"component": "form",
		"method":    "afterStateUpdated",
		"state":     map[string]any{"region": "north"},
		"updated":   []string{"name"},
	}).AssertOK().AssertJSONPath("schema.0.key", "form.country")
}

// contact returns a contact field whose settings follow the contact method.
func contact() *filament.TextInput {
	method := func(ctx *filament.Context) string { return ctx.State.String("method") }

	return filament.NewTextInput("contact").
		LiveOnBlur().
		WithLabelUsing(func(ctx *filament.Context) (string, error) {
			if method(ctx) == "email" {
				return "Email address", nil
			}

			return "Phone number", nil
		}).
		WithInputTypeUsing(func(ctx *filament.Context) (filament.InputType, error) {
			if method(ctx) == "email" {
				return filament.InputTypeEmail, nil
			}

			return filament.InputTypeText, nil
		}).
		WithRequiredUsing(func(ctx *filament.Context) (bool, error) { return method(ctx) != "", nil }).
		WithPlaceholderUsing(func(ctx *filament.Context) (string, error) { return method(ctx), nil }).
		WithPrefixUsing(func(ctx *filament.Context) (string, error) {
			if method(ctx) == "phone" {
				return "+", nil
			}

			return "", nil
		}).
		WithSuffixUsing(func(*filament.Context) (string, error) { return "", nil }).
		WithMaxLengthUsing(func(ctx *filament.Context) (int, error) {
			if method(ctx) == "phone" {
				return 5, nil
			}

			return 0, nil
		})
}

func TestWhetherAFieldIsLiveAndWhatItRendersCanComeFromCallbacks(t *testing.T) {
	client := newPage(t, filament.NewForm("form").WithSchema(
		filament.NewTextInput("mode"),
		filament.NewTextInput("title").
			WithLiveUsing(func(ctx *filament.Context) (*filament.Live, error) {
				switch ctx.String("mode") {
				case "blur":
					return &filament.Live{OnBlur: true}, nil
				case "slow":
					return &filament.Live{OnBlur: true, Debounce: 900 * time.Millisecond}, nil
				case "off":
					return nil, nil
				default:
					return &filament.Live{}, nil
				}
			}).
			WithRendersOnlyUsing(func(ctx *filament.Context) ([]string, error) {
				if ctx.String("title") == "all" {
					return nil, nil
				}

				return []string{"slug"}, nil
			}),
		filament.NewTextInput("slug"),
	))

	client.Get(editPage).AssertProp("page.schema.0.schema.1.props.live", map[string]any{"onBlur": false, "debounce": nil})

	for mode, live := range map[string]any{
		"blur": map[string]any{"onBlur": true, "debounce": nil},
		"slow": map[string]any{"onBlur": true, "debounce": 900},
		"off":  nil,
	} {
		client.PostJSON(methodsURL, update("mode", map[string]any{"mode": mode, "title": "", "slug": ""})).
			AssertOK().
			AssertJSONPath("schema.1.props.live", live)
	}

	// The keys follow the state after the request's hooks.
	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("title", map[string]any{"mode": "", "title": "one", "slug": ""})).
		AssertOK().
		AssertJSONMissingPath("schema"))
	assertKeys(t, nodes, "form.slug")

	client.PostJSON(methodsURL, update("title", map[string]any{"mode": "", "title": "all", "slug": ""})).
		AssertOK().
		AssertJSONMissingPath("nodes")
}

func TestAFieldsSettingsCanReadTheFormsState(t *testing.T) {
	var submitted filament.FormState

	client := newPage(t, filament.NewForm("form").
		WithFillUsing(func(*filament.Context) (any, error) { return map[string]any{"method": "email"}, nil }).
		WithSubmit(func(_ *filament.Context, values filament.FormState) error {
			submitted = values

			return nil
		}).
		WithSchema(
			filament.NewSelect("method").
				WithOptions(filament.NewSelectOption("email", "Email"), filament.NewSelectOption("phone", "Phone")).
				LiveDebounce(500*time.Millisecond).
				WithPlaceholderUsing(func(*filament.Context) (string, error) { return "Choose", nil }),
			contact(),
			filament.NewTextInput("vat_number").Required().WithVisibleUsing(func(ctx *filament.Context) (bool, error) {
				return ctx.State.String("method") == "phone", nil
			}),
		))

	client.Get(editPage).
		AssertProp("page.schema.0.schema.0.props.live", map[string]any{"onBlur": false, "debounce": 500}).
		AssertProp("page.schema.0.schema.0.props.placeholder", "Choose").
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "contact", "label": "Email address", "type": "email", "placeholder": "email", "helperText": nil,
			"prefix": nil, "suffix": nil, "required": true, "disabled": false, "maxLength": nil,
			"runsHooks": false, "live": map[string]any{"onBlur": true, "debounce": nil},
		}).
		// A hidden field keeps its place, without props.
		AssertProp("page.schema.0.schema.2", map[string]any{"type": "text-input", "key": "form.vat_number", "hidden": true, "props": map[string]any{}})

	// Email validation follows the method, and the hidden VAT number isn't
	// required or submitted.
	assertErrors(t, submit(client, map[string]any{"method": "email", "contact": "12345", "vat_number": "ignored"}), "contact")
	assertSubmitted(t, submit(client, map[string]any{"method": "email", "contact": "dan@example.com", "vat_number": "ignored"}))

	if diff := gocmp.Diff(filament.FormState{"method": "email", "contact": "dan@example.com"}, submitted); diff != "" {
		t.Fatalf("submitted (-want +got):\n%s", diff)
	}

	// A phone number has a limit, and shows the VAT number, which is then
	// required.
	assertErrors(t, submit(client, map[string]any{"method": "phone", "contact": "123456"}), "contact", "vat_number")

	// Without a method, the contact isn't required.
	assertSubmitted(t, submit(client, map[string]any{"method": nil, "contact": ""}))

	client.PostJSON(methodsURL, update("method", map[string]any{"method": "phone"})).
		AssertOK().
		AssertJSONPath("schema.1.props.label", "Phone number").
		AssertJSONPath("schema.1.props.type", "text").
		AssertJSONPath("schema.1.props.prefix", "+").
		AssertJSONPath("schema.1.props.maxLength", 5).
		AssertJSONPath("schema.2.props.name", "vat_number").
		AssertJSONPath("schema.2.props.required", true)
}

// unpaid disables a field unless the plan is paid.
func unpaid(ctx *filament.Context) (bool, error) { return ctx.State.String("plan") != "paid", nil }

func TestAFieldDisabledOrHiddenByTheStateKeepsItsValueAndSkipsItsHook(t *testing.T) {
	var submitted filament.FormState

	note := func(text string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			ctx.State.Set("note", text)

			return nil
		}
	}

	client := newPage(t, filament.NewForm("form").
		WithFillUsing(func(*filament.Context) (any, error) { return map[string]any{"price": "10"}, nil }).
		WithSubmit(func(_ *filament.Context, values filament.FormState) error {
			submitted = values

			return nil
		}).
		WithSchema(
			filament.NewSelect("plan").WithOptions(filament.NewSelectOption("free", "Free"), filament.NewSelectOption("paid", "Paid")),
			filament.NewTextInput("price").WithDisabledUsing(unpaid).WithAfterStateUpdated(note("price")),
			filament.NewTextInput("coupon").WithHiddenUsing(unpaid).WithAfterStateUpdated(note("coupon")),
			filament.NewTextInput("note"),
			// Hooks that disable and enable the price as they set it.
			filament.NewTextInput("downgrade").WithAfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("plan", "free")
				ctx.State.Set("price", "0")

				return nil
			}),
			filament.NewTextInput("upgrade").WithAfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("plan", "paid")
				ctx.State.Set("price", "25")

				return nil
			}),
		))

	updateHolding := func(name string, state map[string]any) map[string]any {
		all := map[string]any{"plan": "free", "price": "", "coupon": "", "note": "", "downgrade": "", "upgrade": ""}

		return update(name, holding(all, state))
	}

	assertSubmitted(t, submit(client, map[string]any{"plan": "free", "price": "0", "coupon": "FREE"}))

	if _, ok := submitted["price"]; ok {
		t.Fatalf("submitted the disabled price: %#v", submitted)
	}

	if _, ok := submitted["coupon"]; ok {
		t.Fatalf("submitted the hidden coupon: %#v", submitted)
	}

	assertSubmitted(t, submit(client, map[string]any{"plan": "paid", "price": "0", "coupon": "FREE"}))

	if submitted["price"] != "0" || submitted["coupon"] != "FREE" {
		t.Fatalf("submitted %#v, want the price and the coupon", submitted)
	}

	// The hooks of a disabled or hidden field don't run, but its change still
	// reaches the server.
	for _, name := range []string{"price", "coupon"} {
		client.PostJSON(methodsURL, updateHolding(name, map[string]any{"plan": "free"})).AssertOK().AssertJSONMissingPath("state")
	}

	client.PostJSON(methodsURL, updateHolding("price", map[string]any{"plan": "paid"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"note": "price"})

	// A value set on a field that a hook disables is dropped, since
	// submitting keeps its initial value, and one set on a field that a hook
	// enables is kept.
	client.PostJSON(methodsURL, updateHolding("downgrade", map[string]any{"plan": "paid", "price": "30"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"plan": "free"})
	client.PostJSON(methodsURL, updateHolding("upgrade", map[string]any{"plan": "free"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"plan": "paid", "price": "25"})
}

func TestAFieldDisabledByAnotherDisabledFieldKeepsItsValue(t *testing.T) {
	client := newPage(t, filament.NewForm("form").
		WithFillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "free", "price": "10"}, nil }).
		WithSchema(
			filament.NewSelect("plan").WithOptions(filament.NewSelectOption("free", "Free"), filament.NewSelectOption("paid", "Paid")).Disabled(),
			filament.NewTextInput("price").WithDisabledUsing(unpaid),
			filament.NewSelect("owner").
				WithSearchUsing(func(ctx *filament.Context, _ string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{filament.NewSelectOption("1", ctx.State.String("price"))}, nil
				}).
				WithOptionLabelUsing(func(*filament.Context, string) (string, bool, error) { return "", false, nil }),
		))

	// The request claims the paid plan, which would enable the price, but the
	// plan is disabled, so it's free and the price keeps its value too.
	client.PostJSON(methodsURL, map[string]any{
		"component": "form.owner",
		"method":    "search",
		"arguments": map[string]any{"search": "x"},
		"state":     map[string]any{"plan": "paid", "price": "0"},
	}).AssertOK().AssertJSONPath("result.0.label", "10")
}

func TestAHookGetsItsFieldsOldValue(t *testing.T) {
	slug := func(title string) string { return strings.ReplaceAll(strings.ToLower(title), " ", "-") }

	client := newPage(t, filament.NewForm("form").WithSchema(
		filament.NewTextInput("title").WithAfterStateUpdated(func(ctx *filament.Context) error {
			old, _ := ctx.Old.(string)

			// A slug the user edited keeps its value.
			if ctx.State.String("slug") == slug(old) {
				ctx.State.Set("slug", slug(ctx.State.String("title")))
			}

			return nil
		}),
		filament.NewTextInput("slug"),
		// Echoes its old value, in the type its own values have.
		filament.NewTextInput("code").WithAfterStateUpdated(func(ctx *filament.Context) error {
			ctx.State.Set("echo", ctx.Old)

			return nil
		}),
		filament.NewTextInput("echo"),
		filament.NewSelect("status").
			WithOptions(filament.NewSelectOption("5", "Five"), filament.NewSelectOption("6", "Six")).
			// Says whether its old value is the text an option holds.
			WithAfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("echo", fmt.Sprint(ctx.Old == "5"))

				return nil
			}),
		// Describes its old value as text.
		filament.NewSelect("tags").
			Multiple().
			WithOptions(filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B")).
			WithAfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("echo", fmt.Sprint(ctx.Old))

				return nil
			}),
	))

	send := func(state map[string]any, updated []string, old map[string]any) map[string]any {
		all := map[string]any{"title": "", "slug": "", "code": "", "echo": "", "status": nil, "tags": []string{}}

		return map[string]any{
			"component": "form",
			"method":    "afterStateUpdated",
			"state":     holding(all, state),
			"updated":   updated,
			"old":       old,
		}
	}

	client.PostJSON(methodsURL, send(
		map[string]any{"title": "Hi there", "slug": "hello-world"},
		[]string{"title"},
		map[string]any{"title": "Hello World"},
	)).AssertOK().AssertJSONPath("state", map[string]any{"slug": "hi-there"})
	client.PostJSON(methodsURL, send(
		map[string]any{"title": "Hi there", "slug": "custom"},
		[]string{"title"},
		map[string]any{"title": "Hello World"},
	)).AssertOK().AssertJSONMissingPath("state")

	// Each hook gets its own field's old value, a number as the text a text
	// input holds, and nil without one.
	client.PostJSON(methodsURL, send(map[string]any{"code": "6"}, []string{"code"}, map[string]any{"code": 5, "title": "x"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"echo": "5"})
	// A select's old number is the text it holds, as a filled number is.
	client.PostJSON(methodsURL, send(map[string]any{"status": "6"}, []string{"status"}, map[string]any{"status": 5})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"echo": "true"})
	client.PostJSON(methodsURL, send(map[string]any{"code": "6", "echo": "x"}, []string{"code"}, map[string]any{})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"echo": nil})

	// A multiple select's old value is its list, and nil without one, not an
	// empty list.
	for _, test := range []struct {
		old  map[string]any
		echo string
	}{
		{map[string]any{"tags": []string{"a"}}, "[a]"},
		{map[string]any{}, "<nil>"},
		{map[string]any{"tags": nil}, "<nil>"},
	} {
		client.PostJSON(methodsURL, send(map[string]any{"tags": []string{"a", "b"}}, []string{"tags"}, test.old)).
			AssertOK().
			AssertJSONPath("state", map[string]any{"echo": test.echo})
	}
}
