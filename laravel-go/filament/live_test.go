package filamentlaravel_test

import (
	"fmt"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	gocmp "github.com/google/go-cmp/cmp"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func cities(ctx *filamentlaravel.Context) ([]filamentlaravel.SelectOption, error) {
	switch ctx.State.String("country") {
	case "fr":
		return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("paris", "Paris")}, nil
	case "us":
		return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("nyc", "New York")}, nil
	default:
		return nil, nil
	}
}

// liveCountry returns a live select of countries that clears the city.
func liveCountry() *filamentlaravel.Select {
	return filamentlaravel.NewSelect("country").
		Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("fr", "France"), filamentlaravel.NewSelectOption("us", "United States")}).
		Live(true).
		AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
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

	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		liveCountry(),
		filamentlaravel.NewSection("Address").Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("city").Options(cities).Label(func(ctx *filamentlaravel.Context) (string, error) {
				switch {
				case !readsCountry.Load():
					return "City", nil
				case ctx.State.String("city") != "":
					return "City (" + ctx.State.String("city") + ")", nil
				default:
					return "City in " + ctx.State.String("country"), nil
				}
			}),
		}),
	}))

	client.Get(editPage).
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
type preview struct {
	filamentlaravel.ComponentBase[*preview]
}

func newPreview() *preview {
	component := &preview{}
	component.ComponentBase = filamentlaravel.NewComponentBase(component)

	return component.Key("preview")
}

func (*preview) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "preview", Props: map[string]any{}}
}

func (*preview) Render(ctx *filamentlaravel.Context) (filamentlaravel.Node, error) {
	return filamentlaravel.Node{Type: "preview", Props: map[string]any{"country": ctx.State["country"]}}, nil
}

func TestALiveFieldCanRenderOnlySomeComponentsAgain(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		liveCountry().RendersOnly([]string{"city", "preview"}),
		filamentlaravel.NewSection("Address").Schema([]filamentlaravel.Component{filamentlaravel.NewSelect("city").Options(cities), newPreview()}),
		filamentlaravel.NewSelect("region").
			Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("north", "North")}).
			Live(true).
			RendersOnlyItself(true).
			HelperText(func(ctx *filamentlaravel.Context) (string, error) {
				if region := ctx.State.String("region"); region != "" {
					return "In " + region, nil
				}

				return "", nil
			}),
		filamentlaravel.NewTextInput("name"),
	}))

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
func contact() *filamentlaravel.TextInput {
	method := func(ctx *filamentlaravel.Context) string { return ctx.State.String("method") }

	return filamentlaravel.NewTextInput("contact").
		LiveOnBlur().
		Label(func(ctx *filamentlaravel.Context) (string, error) {
			if method(ctx) == "email" {
				return "Email address", nil
			}

			return "Phone number", nil
		}).
		InputType(func(ctx *filamentlaravel.Context) (filamentlaravel.InputType, error) {
			if method(ctx) == "email" {
				return filamentlaravel.InputTypeEmail, nil
			}

			return filamentlaravel.InputTypeText, nil
		}).
		Required(func(ctx *filamentlaravel.Context) (bool, error) { return method(ctx) != "", nil }).
		Placeholder(func(ctx *filamentlaravel.Context) (string, error) { return method(ctx), nil }).
		Prefix(func(ctx *filamentlaravel.Context) (string, error) {
			if method(ctx) == "phone" {
				return "+", nil
			}

			return "", nil
		}).
		Suffix(func(*filamentlaravel.Context) (string, error) { return "", nil }).
		MaxLength(func(ctx *filamentlaravel.Context) (int, error) {
			if method(ctx) == "phone" {
				return 5, nil
			}

			return 0, nil
		})
}

func TestWhetherAFieldIsLiveAndWhatItRendersCanComeFromCallbacks(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("mode"),
		filamentlaravel.NewTextInput("title").
			Live(func(ctx *filamentlaravel.Context) (*filamentlaravel.Live, error) {
				switch ctx.String("mode") {
				case "blur":
					return &filamentlaravel.Live{OnBlur: true}, nil
				case "slow":
					return &filamentlaravel.Live{OnBlur: true, Debounce: 900 * time.Millisecond}, nil
				case "off":
					return nil, nil
				default:
					return &filamentlaravel.Live{}, nil
				}
			}).
			RendersOnly(func(ctx *filamentlaravel.Context) ([]string, error) {
				if ctx.String("title") == "all" {
					return nil, nil
				}

				return []string{"slug"}, nil
			}),
		filamentlaravel.NewTextInput("slug"),
	}))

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

func TestOneSetterTakesEachFormOfLiveAndItsKeys(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("off").Live(false),
		filamentlaravel.NewTextInput("blur").Live(filamentlaravel.Live{OnBlur: true}),
		// The setter replaces what a shortcut set.
		filamentlaravel.NewTextInput("reset").LiveOnBlur().Live(false),
		filamentlaravel.NewTextInput("title").
			Live(true).
			RendersOnlyItself(true).
			RendersOnly(filamentlaravel.When(filamentlaravel.State("title").Is("wide"), []string{"slug", "summary"}, []string{"slug"})),
		filamentlaravel.NewTextInput("slug"),
		filamentlaravel.NewTextInput("summary"),
	}))

	page := client.Get(editPage)
	for index, live := range []any{nil, map[string]any{"onBlur": true, "debounce": nil}, nil, map[string]any{"onBlur": false, "debounce": nil}} {
		page.AssertProp(fmt.Sprintf("page.schema.0.schema.%d.props.live", index), live)
	}

	// RendersOnlyItself combines with keys that an expression works out on the
	// server.
	for title, keys := range map[string][]string{
		"one":  {"form.slug", "form.title"},
		"wide": {"form.slug", "form.summary", "form.title"},
	} {
		nodes := renderedNodes(t, client.PostJSON(methodsURL, update("title", map[string]any{
			"off": "", "blur": "", "reset": "", "title": title, "slug": "", "summary": "",
		})).AssertOK())
		assertKeys(t, nodes, keys...)
	}
}

func TestRendersOnlyItselfTakesFalseOrACallbackThatReadsTheValuesAfterTheHooks(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("whole").Live(true).RendersOnlyItself(false),
		filamentlaravel.NewTextInput("title").
			Live(true).
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.Set("slug", ctx.String("title"))

				return nil
			}).
			RendersOnlyItself(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("slug") == "alone", nil }),
		filamentlaravel.NewTextInput("slug"),
	}))

	state := map[string]any{"whole": "", "title": "", "slug": ""}

	client.PostJSON(methodsURL, update("whole", holding(state, map[string]any{"whole": "x"}))).
		AssertOK().
		AssertJSONMissingPath("nodes")

	nodes := renderedNodes(t, client.PostJSON(methodsURL, update("title", holding(state, map[string]any{"title": "alone"}))).AssertOK())
	assertKeys(t, nodes, "form.title")

	client.PostJSON(methodsURL, update("title", holding(state, map[string]any{"title": "together"}))).
		AssertOK().
		AssertJSONMissingPath("nodes")
}

// tagBadge is a custom component whose label follows an expression. It keeps
// one map of props, which every render returns.
type tagBadge struct{ props map[string]any }

func (tagBadge) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "badge", Props: map[string]any{}}
}

func (b tagBadge) Render(*filamentlaravel.Context) (filamentlaravel.Node, error) {
	return filamentlaravel.Node{Type: "badge", Props: b.props}, nil
}

func TestExpressionsReadNumbersAHookSetAndCustomComponentsSendThem(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("trigger").Live(true).AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			// Go numbers, which expressions compare as the browser's JSON
			// numbers, inside a list as on their own.
			ctx.State.Set("tags", []any{1, 2})

			return nil
		}),
		filamentlaravel.NewTextInput("tags"),
		filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("tags").IsIn(1), "yes", "no")),
		tagBadge{map[string]any{"label": filamentlaravel.NewProp[string](filamentlaravel.When(filamentlaravel.State("tags").IsIn(1), "one", "other"))}},
	}))

	client.PostJSON(methodsURL, update("trigger", map[string]any{"trigger": "go", "tags": nil})).
		AssertOK().
		AssertJSONPath("schema.2.props.content", "yes").
		AssertJSONPath("schema.3.props.label", "one").
		AssertJSONPath("schema.3.expressions.label.if.0.in.0.state", "tags")

	// The component's own map keeps its Prop, so the next render works it
	// out again.
	client.PostJSON(methodsURL, update("tags", map[string]any{"trigger": "", "tags": "3"})).
		AssertOK().
		AssertJSONPath("schema.3.props.label", "other").
		AssertJSONPath("schema.3.expressions.label.if.0.in.0.state", "tags")
}

func TestExpressionsReadANumberTooLargeForAFloatAsInfinity(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("amount").Live(true),
		filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("amount").IsGreaterThan(0), "positive", "not positive")),
		filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("amount").IsLessThan(0), "negative", "not negative")),
	}))

	huge := "1" + strings.Repeat("0", 399)

	client.PostJSON(methodsURL, update("amount", map[string]any{"amount": huge})).
		AssertOK().
		AssertJSONPath("schema.1.props.content", "positive").
		AssertJSONPath("schema.2.props.content", "not negative")

	client.PostJSON(methodsURL, update("amount", map[string]any{"amount": "-" + huge})).
		AssertOK().
		AssertJSONPath("schema.1.props.content", "not positive").
		AssertJSONPath("schema.2.props.content", "negative")
}

func TestAFieldsSettingsCanReadTheFormsState(t *testing.T) {
	var submitted filamentlaravel.FormState

	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"method": "email"}, nil }).
		SubmitUsing(func(_ *filamentlaravel.Context, values filamentlaravel.FormState) error {
			submitted = values

			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("method").
				Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("email", "Email"), filamentlaravel.NewSelectOption("phone", "Phone")}).
				LiveDebounce(500 * time.Millisecond).
				Placeholder(func(*filamentlaravel.Context) (string, error) { return "Choose", nil }),
			contact(),
			filamentlaravel.NewTextInput("vat_number").Required(true).Visible(func(ctx *filamentlaravel.Context) (bool, error) {
				return ctx.State.String("method") == "phone", nil
			}),
		}))

	client.Get(editPage).
		AssertProp("page.schema.0.schema.0.props.live", map[string]any{"onBlur": false, "debounce": 500}).
		AssertProp("page.schema.0.schema.0.props.placeholder", "Choose").
		AssertProp("page.schema.0.schema.1.props", map[string]any{
			"name": "contact", "label": "Email address", "type": "email", "placeholder": "email", "helperText": nil,
			"prefix": nil, "suffix": nil, "required": true, "disabled": false, "maxLength": nil, "revealable": false,
			"live": map[string]any{"onBlur": true, "debounce": nil},
		}).
		// A hidden field keeps its place, without props.
		AssertProp("page.schema.0.schema.2", map[string]any{"type": "text-input", "key": "form.vat_number", "hidden": true, "props": map[string]any{}})

	// Email validation follows the method, and the hidden VAT number isn't
	// required or submitted.
	assertErrors(t, submit(client, map[string]any{"method": "email", "contact": "12345", "vat_number": "ignored"}), "contact")
	assertSubmitted(t, submit(client, map[string]any{"method": "email", "contact": "dan@example.com", "vat_number": "ignored"}))

	if diff := gocmp.Diff(filamentlaravel.FormState{"method": "email", "contact": "dan@example.com"}, submitted); diff != "" {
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
func unpaid(ctx *filamentlaravel.Context) (bool, error) {
	return ctx.State.String("plan") != "paid", nil
}

func TestAFieldDisabledOrHiddenByTheStateKeepsItsValueAndSkipsItsHook(t *testing.T) {
	var submitted filamentlaravel.FormState

	note := func(text string) func(*filamentlaravel.Context) error {
		return func(ctx *filamentlaravel.Context) error {
			ctx.State.Set("note", text)

			return nil
		}
	}

	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"price": "10"}, nil }).
		SubmitUsing(func(_ *filamentlaravel.Context, values filamentlaravel.FormState) error {
			submitted = values

			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("plan").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("free", "Free"), filamentlaravel.NewSelectOption("paid", "Paid")}),
			filamentlaravel.NewTextInput("price").Disabled(unpaid).AfterStateUpdated(note("price")),
			filamentlaravel.NewTextInput("coupon").Hidden(unpaid).AfterStateUpdated(note("coupon")),
			filamentlaravel.NewTextInput("note"),
			// Hooks that disable and enable the price as they set it.
			filamentlaravel.NewTextInput("downgrade").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.State.Set("plan", "free")
				ctx.State.Set("price", "0")

				return nil
			}),
			filamentlaravel.NewTextInput("upgrade").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.State.Set("plan", "paid")
				ctx.State.Set("price", "25")

				return nil
			}),
		}))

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
	// enables is kept. The coupon, hidden by a callback, held its initial
	// value rather than the browser's empty one, which the input middleware
	// made null, and the browser gets it once the hook shows the coupon.
	client.PostJSON(methodsURL, updateHolding("downgrade", map[string]any{"plan": "paid", "price": "30"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"plan": "free"})
	client.PostJSON(methodsURL, updateHolding("upgrade", map[string]any{"plan": "free"})).
		AssertOK().
		AssertJSONPath("state", map[string]any{"plan": "paid", "price": "25", "coupon": ""})
}

func TestAFieldDisabledByAnotherDisabledFieldKeepsItsValue(t *testing.T) {
	client := newPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"plan": "free", "price": "10"}, nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("plan").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("free", "Free"), filamentlaravel.NewSelectOption("paid", "Paid")}).Disabled(true),
			filamentlaravel.NewTextInput("price").Disabled(unpaid),
			filamentlaravel.NewSelect("owner").
				SearchUsing(func(ctx *filamentlaravel.Context, _ string) ([]filamentlaravel.SelectOption, error) {
					return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", ctx.State.String("price"))}, nil
				}).
				OptionLabelUsing(func(*filamentlaravel.Context, string) (string, bool, error) { return "", false, nil }),
		}))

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

	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewTextInput("title").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			old, _ := ctx.Old.(string)

			// A slug the user edited keeps its value.
			if ctx.State.String("slug") == slug(old) {
				ctx.State.Set("slug", slug(ctx.State.String("title")))
			}

			return nil
		}),
		filamentlaravel.NewTextInput("slug"),
		// Echoes its old value, in the type its own values have.
		filamentlaravel.NewTextInput("code").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			ctx.State.Set("echo", ctx.Old)

			return nil
		}),
		filamentlaravel.NewTextInput("echo"),
		filamentlaravel.NewSelect("status").
			Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("5", "Five"), filamentlaravel.NewSelectOption("6", "Six")}).
			// Says whether its old value is the text an option holds.
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.State.Set("echo", fmt.Sprint(ctx.Old == "5"))

				return nil
			}),
		// Describes its old value as text.
		filamentlaravel.NewSelect("tags").
			Multiple(true).
			Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("a", "A"), filamentlaravel.NewSelectOption("b", "B")}).
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.State.Set("echo", fmt.Sprint(ctx.Old))

				return nil
			}),
	}))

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
