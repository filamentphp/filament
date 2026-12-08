package filament_test

import (
	"bytes"
	"cmp"
	"encoding/json"
	"fmt"
	"io/fs"
	"maps"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/santhosh-tekuri/jsonschema/v6"
	"go.laravel.com/validation"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	"github.com/filamentphp/filament-go"
)

// conformanceFixture returns the fixture panel, which
// rust/filament/tests/conformance.rs builds the same way. Its form fills with
// the values of its last submission.
func conformanceFixture() *filament.Panel {
	var (
		lock      sync.Mutex
		submitted any = map[string]any{}
	)

	form := filament.NewForm("form").
		FillUsing(func(*filament.Context) (any, error) {
			lock.Lock()
			defer lock.Unlock()

			return submitted, nil
		}).
		Submit(func(_ *filament.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			submitted = values

			return nil
		}).
		Schema(
			filament.NewSection("Profile").Description("Who you are").Schema(
				filament.NewTextInput("name").Required(true).MaxLength(10).Placeholder("Your name"),
				filament.NewTextInput("email").Email(),
			),
			filament.NewSelect("country").Required(true).Options([]filament.SelectOption{
				filament.NewSelectOption("fr", "France"),
				filament.NewSelectOption("us", "United States"),
				{Value: "de", Label: "Germany", Disabled: true},
			}),
			filament.NewSelect("tags").Multiple(true).Options([]filament.SelectOption{filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B")}),
			filament.NewSelect("owner").
				SearchUsing(func(ctx *filament.Context, search string) ([]filament.SelectOption, error) {
					country := cmp.Or(ctx.State.String("country"), "-")

					return []filament.SelectOption{filament.NewSelectOption("1", search+" in "+country)}, nil
				}).
				OptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
					return "User " + value, true, nil
				}),
			filament.NewSelect("reviewers").Multiple(true).
				SearchUsing(func(*filament.Context, string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{}, nil
				}).
				OptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
					return "User " + value, true, nil
				}),
			filament.NewSelect("secret").Hidden(true).
				SearchUsing(func(*filament.Context, string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{filament.NewSelectOption("1", "One")}, nil
				}).
				OptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
					return value, true, nil
				}),
			filament.NewTextInput("city").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("summary", "Lives in "+ctx.State.String("city"))

				return nil
			}),
			filament.NewTextInput("summary"),
			filament.NewRepeater("members").Schema(filament.NewTextInput("name").Required(true)),
			filament.NewSection("Locked").Key("locked").Disabled(true).Schema(
				filament.NewRepeater("archived").Schema(filament.NewTextInput("name")),
			),
		)

	// Edge cases of fields, kept out of form so its cases don't depend on them.
	edges := filament.NewForm("edges").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewRepeater("bare").AddLabel(""),
			filament.NewRepeater("members").Schema(filament.NewTextInput("name")),
			filament.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("members", []any{"a", "b"})
				ctx.State.Set("members.a.name", "Ada")

				return nil
			}),
			filament.NewTextInput("watch").AfterStateUpdated(func(ctx *filament.Context) error {
				kind := "not text"
				if _, ok := ctx.Old.(string); ok {
					kind = "text"
				}

				ctx.State.Set("seen", kind)

				return nil
			}),
			filament.NewTextInput("seen"),
		)

	// Settings that expressions work out from the form's state, in the browser
	// and on the server.
	expressions := filament.NewForm("expressions").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewSelect("contact_by").Options([]filament.SelectOption{filament.NewSelectOption("email", "Email"), filament.NewSelectOption("phone", "Phone")}),
			filament.NewTextInput("contact").
				Label(filament.When(filament.State("contact_by").Eq("phone"), "Phone number", "Email address")).
				InputType(filament.Switch(filament.State("contact_by"), filament.InputTypeEmail, filament.Case("phone", filament.InputTypeTel))).
				Required(filament.State("contact_by").Filled()),
			filament.NewTextInput("company"),
			filament.NewSection("Company").Key("company_details").
				Visible(filament.State("company").Filled()).
				Schema(filament.NewTextInput("vat").Required(true)),
			filament.NewTextInput("age"),
			filament.NewTextInput("guardian").Hidden(filament.State("age").Gt(17)).Required(true),
			filament.NewRepeater("rows").Schema(
				filament.NewTextInput("qty"),
				filament.NewTextInput("note").Visible(filament.State("qty").Gt(0)).Required(true),
			),
			filament.NewTextInput("lock"),
			filament.NewSection("Locks").Key("locks").
				Disabled(filament.State("lock").Eq("yes")).
				Schema(filament.NewTextInput("locked_name").Required(true)),
			filament.NewTextInput("probe"),
			filament.NewText("").Content(filament.When(filament.State("probe").OneOf("a", "b"), "in", "out")),
			filament.NewText("").Content(filament.When(filament.State("probe").Eq(1), "one", "not one")),
			filament.NewText("").Content(filament.When(filament.Any(
				filament.State("probe").Lt(-1.5),
				filament.All(filament.State("probe").Filled(), filament.State("probe").EqState("company")),
			), "yes", "no")),
			filament.NewText("").Content(filament.When(filament.State("rows").OneOf("k1"), "has k1", "no k1")),
			filament.NewText("").Content(filament.When(filament.State("probe").Filled(), "filled", "blank")),
		)

	// Live fields that render only some components, and one that renders the
	// whole form.
	partial := filament.NewForm("partial").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewTextInput("country").Live(true).RendersOnly([]string{"city"}),
			filament.NewTextInput("region").Live(true).RendersOnlyItself(true),
			filament.NewTextInput("city"),
			filament.NewTextInput("name").Live(true),
		)

	// A section whose fields follow the type.
	dynamic := recordingConformanceForm("dynamic",
		filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).Live(true),
		filament.NewSection("Details").Key("details").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("type") == "company" {
				return []filament.Component{
					filament.NewTextInput("company_name").Required(true),
					filament.NewTextInput("vat").Default("GB"),
				}, nil
			}

			return []filament.Component{filament.NewTextInput("first_name").Required(true)}, nil
		}),
	)

	// A section with a state path, whose field's hook reads relative and
	// absolute paths, and whose own hook reads what the field's set.
	nested := recordingConformanceForm("nested",
		filament.NewTextInput("country"),
		filament.NewSection("Address").Key("address").StatePath("address").
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("/summary", "After "+ctx.String("/address.postcode"))

				return nil
			}).
			Schema(
				filament.NewTextInput("country"),
				filament.NewTextInput("city").Required(true).AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("postcode", strings.Join([]string{ctx.String("city"), ctx.String("country"), ctx.String("../country"), ctx.String("/country")}, " "))

					return nil
				}),
				filament.NewTextInput("postcode"),
			),
		filament.NewTextInput("summary"),
	)

	// Fields that choose whether, and what, they submit.
	submission := recordingConformanceForm("submission",
		filament.NewTextInput("password").Required(true).Submitted(false),
		filament.NewTextInput("token").Hidden(filament.Value(true).IsTrue()).SubmittedWhenHidden(true),
		filament.NewTextInput("pin").Hidden(true).SubmittedWhenHidden(true),
		filament.NewTextInput("plan").Disabled(true).SubmittedWhenDisabled(true),
		filament.NewTextInput("email").SubmittedStateUsing(func(_ *filament.Context, value any) (any, error) {
			if text, ok := value.(string); ok {
				return strings.ToLower(text), nil
			}

			return value, nil
		}),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "free", "pin": "1234"}, nil })

	// Repeaters that hold at most 2 items, and 4 together.
	limits := filament.NewForm("limits").MaxItems(4).
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewRepeater("members").MaxItems(2).Schema(filament.NewTextInput("name")),
			filament.NewRepeater("notes").Schema(filament.NewTextInput("text")),
		)

	custom := filament.NewForm("custom").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewTextInput("name"),
			newConformanceTool("tool"),
			newConformanceTool("locked_tool").Disabled(true),
			newConformanceTool("hidden_tool").Hidden(true),
		)

	// A form whose submit handler rejects every name.
	rejecting := filament.NewForm("rejecting").
		Submit(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", "The name is taken.")

			return &web.InputError{Fields: invalid}
		}).
		Schema(filament.NewTextInput("name"))

	// A form filled with numbers for selects, and a list for a repeater.
	converted := filament.NewForm("converted").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"count": 3, "ids": []any{1, 2}, "members": []any{map[string]any{"name": "Ada"}, map[string]any{"name": "Grace"}}}, nil
		}).
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewSelect("count").Options([]filament.SelectOption{filament.NewSelectOption("3", "Three")}),
			filament.NewSelect("ids").Multiple(true).Options([]filament.SelectOption{filament.NewSelectOption("1", "One"), filament.NewSelectOption("2", "Two")}),
			filament.NewRepeater("members").Schema(filament.NewTextInput("name")),
		)

	// A form whose submit handler's type needs a hidden field.
	strict := filament.NewForm("strict").
		Submit(func(*filament.Context, struct {
			Name   *string `json:"name"`
			Secret string  `json:"secret"`
		},
		) error {
			return nil
		}).
		Schema(
			filament.NewTextInput("name"),
			filament.NewTextInput("secret").Hidden(true),
		)

	// A field without a hook, and disabled fields whose hooks note that they
	// ran.
	touch := func(name string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			ctx.Set("/touched", name)

			return nil
		}
	}
	quiet := recordingConformanceForm("quiet",
		filament.NewTextInput("plain"),
		filament.NewTextInput("locked").Disabled(true).SubmittedWhenDisabled(true).AfterStateUpdated(touch("locked")),
		filament.NewSection("Locked").Disabled(true).Schema(
			filament.NewTextInput("inner").SubmittedWhenDisabled(true).AfterStateUpdated(touch("inner")),
		),
		filament.NewTextInput("touched"),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"locked": "kept", "inner": "kept"}, nil })

	// A repeater whose limit a callback works out from the state, which the
	// browser sends.
	plans := filament.NewForm("plans").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewTextInput("plan"),
			filament.NewRepeater("seats").
				MaxItems(func(ctx *filament.Context) (int, error) {
					if ctx.State.String("plan") == "pro" {
						return 10, nil
					}

					return 2, nil
				}).
				Schema(filament.NewTextInput("email")),
		)

	// Texts that compare an amount with numbers.
	amounts := filament.NewForm("amounts").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewTextInput("amount"),
			filament.NewText("").Key("over").Content(filament.When(filament.State("amount").Gt(10000), "over", "not over")),
			filament.NewText("").Key("under").Content(filament.When(filament.State("amount").Lt(-10000), "under", "not under")),
		)

	// Fields hidden in each way, a disabled one, and a field whose hook sets
	// them all.
	concealed := recordingConformanceForm("concealed",
		filament.NewTextInput("name").AfterStateUpdated(func(ctx *filament.Context) error {
			for _, name := range []string{"fixed", "closure", "inner", "shown", "locked"} {
				ctx.Set(name, "hooked")
			}

			return nil
		}),
		filament.NewTextInput("fixed").Hidden(true),
		filament.NewTextInput("closure").Hidden(func(*filament.Context) (bool, error) { return true, nil }),
		filament.NewSection("Hidden").Hidden(true).Schema(filament.NewTextInput("inner")),
		filament.NewTextInput("shown").Hidden(filament.Value(true).IsTrue()),
		filament.NewTextInput("locked").Disabled(true),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"fixed": "f", "closure": "c", "inner": "i", "shown": "s", "locked": "l"}, nil
	})

	// A form that holds at most 3 items, in a repeater that holds more by
	// itself.
	crowded := filament.NewForm("crowded").MaxItems(3).
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(filament.NewRepeater("members").Schema(filament.NewTextInput("name")))

	// A repeater whose items' field has a hook, and a text that counts the
	// times it ran.
	var runs atomic.Int64

	busy := filament.NewForm("busy").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(
			filament.NewRepeater("entries").MaxItems(200).Schema(
				filament.NewTextInput("text").AfterStateUpdated(func(*filament.Context) error {
					runs.Add(1)

					return nil
				}),
			),
			filament.NewText("").Key("runs").Content(func(*filament.Context) (string, error) {
				return fmt.Sprintf("%d hooks ran", runs.Load()), nil
			}),
		)

	// A field hidden by a fixed value, which an expression that hides a
	// required field reads.
	secrets := recordingConformanceForm("secrets",
		filament.NewTextInput("secret").Hidden(true),
		filament.NewTextInput("code").Required(true).Hidden(filament.State("secret").Filled()),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"secret": "x"}, nil })

	// A repeater of teams, each with a repeater of members, whose hook reads
	// its team's name relative to the member. Their helper texts show their
	// values, which a case can't name by a new item's random key.
	teams := recordingConformanceForm("teams",
		filament.NewRepeater("teams").Schema(
			filament.NewTextInput("name").Required(true).HelperText(func(ctx *filament.Context) (string, error) {
				return "Team " + ctx.String("name"), nil
			}),
			filament.NewRepeater("members").Schema(
				filament.NewTextInput("who").Required(true).
					HelperText(func(ctx *filament.Context) (string, error) { return "Member " + ctx.String("who"), nil }).
					AfterStateUpdated(func(ctx *filament.Context) error {
						ctx.Set("copy", ctx.String("who")+"@"+ctx.String("../../name"))

						return nil
					}),
				filament.NewTextInput("copy"),
			),
		),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"teams": []any{
			map[string]any{"name": "A", "members": []any{map[string]any{"who": "ada", "copy": ""}, map[string]any{"who": "bob", "copy": ""}}},
			map[string]any{"name": "B", "members": []any{}},
		}}, nil
	})

	// Sections with state paths around fields and repeaters, and inside a
	// repeater's items. Its text keyed received shows the values its submit
	// handler last decoded, as JSON.
	var (
		addressLock     sync.Mutex
		addressReceived string
	)

	addresses := filament.NewForm("addresses").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{
				"address": map[string]any{"city": "York", "lines": []any{map[string]any{"line": "1 Main St"}}},
				"members": []any{map[string]any{"name": "Ada", "meta": map[string]any{"role": "admin"}}},
			}, nil
		}).
		Submit(func(_ *filament.Context, values conformanceAddresses) error {
			raw, err := json.Marshal(values)
			if err != nil {
				return err
			}

			addressLock.Lock()
			defer addressLock.Unlock()

			addressReceived = string(raw)

			return nil
		}).
		Schema(
			filament.NewSection("Address").StatePath("address").Schema(
				filament.NewTextInput("city"),
				filament.NewRepeater("lines").Schema(filament.NewTextInput("line")),
			),
			filament.NewRepeater("members").Schema(
				filament.NewTextInput("name"),
				filament.NewSection("Meta").StatePath("meta").Schema(filament.NewTextInput("role").Required(true)),
			),
			filament.NewText("").Key("received").Content(func(*filament.Context) (string, error) {
				addressLock.Lock()
				defer addressLock.Unlock()

				return cmp.Or(addressReceived, "Nothing received"), nil
			}),
		)

	return filament.NewPanel("admin").Pages(
		filament.NewPage("conformance").Title("Conformance").Schema(
			filament.NewText("Fill in the form."), form, edges, expressions,
			partial, dynamic, nested, submission, limits, custom, rejecting, converted, strict, quiet,
			guardedConformanceForm("guarded_fixed", func(approved *filament.TextInput) filament.Component { return approved.Hidden(true) }),
			guardedConformanceForm("guarded_closure", func(approved *filament.TextInput) filament.Component {
				return approved.Hidden(func(*filament.Context) (bool, error) { return true, nil })
			}),
			guardedConformanceForm("guarded_section", func(approved *filament.TextInput) filament.Component {
				return filament.NewSection("Approval").Hidden(true).Schema(approved)
			}),
			guardedConformanceForm("guarded_expression", func(approved *filament.TextInput) filament.Component {
				return approved.Hidden(filament.Value(true).IsTrue())
			}),
			plans, amounts, concealed, crowded, busy, secrets, teams, addresses,
		),
		conformanceCombinations(),
	)
}

// guardedConformanceForm returns a form whose approved field, which place
// hides, decides whether the payout is disabled, and so whether it submits
// the server's value.
func guardedConformanceForm(key string, place func(approved *filament.TextInput) filament.Component) *filament.Form {
	return recordingConformanceForm(key,
		place(filament.NewTextInput("approved").SubmittedWhenHidden(true)),
		filament.NewTextInput("payout").Disabled(filament.State("approved").Blank()).SubmittedWhenDisabled(true),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"approved": "", "payout": "safe"}, nil })
}

// conformanceAddresses is what the addresses form submits, as nested objects
// and lists, which a flat map of state paths doesn't decode into.
type conformanceAddresses struct {
	Address struct {
		City  *string `json:"city"`
		Lines []struct {
			Line *string `json:"line"`
		} `json:"lines"`
	} `json:"address"`
	Members []struct {
		Name *string `json:"name"`
		Meta struct {
			Role *string `json:"role"`
		} `json:"meta"`
	} `json:"members"`
}

// recordingConformanceForm returns a form whose submit handler keeps the
// values it receives, and whose last component, a text keyed received, lists
// them: each by its path, sorted, with its JSON value.
func recordingConformanceForm(key string, components ...filament.Component) *filament.Form {
	var (
		lock     sync.Mutex
		received map[string]any
	)

	listed := filament.NewText("").Key("received").Content(func(*filament.Context) (string, error) {
		lock.Lock()
		defer lock.Unlock()

		if received == nil {
			return "Nothing received", nil
		}

		var lines []string

		for name, value := range received {
			lines = flattenReceived(name, value, lines)
		}

		slices.Sort(lines)

		return strings.Join(lines, ", "), nil
	})

	return filament.NewForm(key).
		Submit(func(_ *filament.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			received = values

			return nil
		}).
		Schema(append(components, listed)...)
}

// flattenReceived appends each value in value to lines as `path: value`.
func flattenReceived(path string, value any, lines []string) []string {
	switch value := value.(type) {
	case map[string]any:
		if len(value) > 0 {
			for key, value := range value {
				lines = flattenReceived(path+"."+key, value, lines)
			}

			return lines
		}
	case []any:
		if len(value) > 0 {
			for index, value := range value {
				lines = flattenReceived(fmt.Sprintf("%s.%d", path, index), value, lines)
			}

			return lines
		}
	}

	return append(lines, path+": "+encode(value))
}

// conformanceTool is a custom component with a reading method, peek, which
// returns the name, and a writing one, fill, each of which sets the name.
type conformanceTool struct {
	filament.ComponentBase[*conformanceTool]
}

func newConformanceTool(key string) *conformanceTool {
	tool := &conformanceTool{}
	tool.ComponentBase = filament.NewComponentBase(tool)

	return tool.Key(key)
}

func (*conformanceTool) Node() filament.Node {
	return filament.Node{Type: "tool", Props: map[string]any{}}
}

func (*conformanceTool) Methods() map[string]filament.Method {
	return map[string]filament.Method{
		"peek": filament.NewMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			name := ctx.Get("name")
			ctx.Set("name", "Changed")

			return name, nil
		}),
		"fill": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
			ctx.Set("name", "Filled")

			return nil, nil
		}),
	}
}

// conformanceCombinations returns the page whose forms cover combinations of
// settings, one form for each case file in an area that names it, kept apart
// from the conformance page so its cases don't shift that page's indexes.
func conformanceCombinations() *filament.Page {
	return filament.NewPage("combinations").Title("Combinations").Schema(
		conformanceValues(), conformanceChecks(), conformanceShapes(), conformanceBranches(),
		conformancePaths(), conformanceContainers(), conformanceDefaults(), conformanceDehydration(),
		conformanceLiveness(), conformanceEverything(), conformanceChoices(), conformanceCustoms(),
		conformanceBubbling(),
	)
}

// acceptingConformanceForm returns a form that accepts every submission.
func acceptingConformanceForm(key string, components ...filament.Component) *filament.Form {
	return filament.NewForm(key).
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		Schema(components...)
}

// conformanceLog returns a hook that appends name to the form's log.
func conformanceLog(name string) func(*filament.Context) error {
	return func(ctx *filament.Context) error {
		ctx.Set("/log", ctx.String("/log")+name+" ")

		return nil
	}
}

func conformanceHidden(*filament.Context) (bool, error) { return true, nil }

// conformanceBag is a field that holds any JSON value, unchanged.
type conformanceBag struct {
	filament.FieldBase[*conformanceBag]
}

var _ filament.Field = (*conformanceBag)(nil)

func newConformanceBag(name string) *conformanceBag {
	bag := &conformanceBag{}
	bag.FieldBase = filament.NewFieldBase(bag, "bag", name)

	return bag
}

func (*conformanceBag) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

// conformanceStars is a field that holds a whole number of stars, from 1 to
// 5.
type conformanceStars struct {
	filament.FieldBase[*conformanceStars]
}

var _ filament.Field = (*conformanceStars)(nil)

func newConformanceStars(name string) *conformanceStars {
	stars := &conformanceStars{}
	stars.FieldBase = filament.NewFieldBase(stars, "stars", name)

	return stars
}

// conformanceWhole returns value as a whole number, however JSON holds it,
// such as 4.0.
func conformanceWhole(value any) (int64, bool) {
	var number float64

	switch value := value.(type) {
	case int:
		return int64(value), value >= 0
	case int64:
		return value, value >= 0
	case float64:
		number = value
	case json.Number:
		if whole, err := value.Int64(); err == nil {
			return whole, whole >= 0
		}

		parsed, err := value.Float64()
		if err != nil {
			return 0, false
		}

		number = parsed
	default:
		return 0, false
	}

	return int64(number), number >= 0 && number == float64(int64(number))
}

func (*conformanceStars) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{"most": 5}, nil
}

func (*conformanceStars) BrowserState(_ *filament.Context, value any) (any, error) {
	if number, ok := conformanceWhole(value); ok {
		return number, nil
	}

	return value, nil
}

func (*conformanceStars) SubmittedState(_ *filament.Context, value any) (any, error) {
	if number, ok := conformanceWhole(value); ok {
		return number, nil
	}

	return nil, nil
}

func (*conformanceStars) ValidateState(_ *filament.Context, value any, field filament.ResolvedField) (string, error) {
	if value == nil {
		return field.RequiredError(nil), nil
	}

	if number, ok := conformanceWhole(value); !ok || number < 1 || number > 5 {
		return fmt.Sprintf("The %s field must be between 1 and 5 stars.", field.ValidationLabel()), nil
	}

	return "", nil
}

// conformanceChecklist is a field that holds items, each with the
// components of its schema.
type conformanceChecklist struct {
	filament.FieldBase[*conformanceChecklist]

	schema []filament.Component
}

var _ filament.Field = (*conformanceChecklist)(nil)

func newConformanceChecklist(name string, schema ...filament.Component) *conformanceChecklist {
	checklist := &conformanceChecklist{schema: schema}
	checklist.FieldBase = filament.NewFieldBase(checklist, "checklist", name)

	return checklist
}

func (*conformanceChecklist) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *conformanceChecklist) ItemSchema() []filament.Component { return c.schema }

// conformanceNode is a custom component of the frontend type kind, without
// props, with methods.
type conformanceNode struct {
	filament.ComponentBase[*conformanceNode]

	kind    string
	methods map[string]filament.Method
}

func newConformanceNode(kind, key string, methods map[string]filament.Method) *conformanceNode {
	node := &conformanceNode{kind: kind, methods: methods}
	node.ComponentBase = filament.NewComponentBase(node)

	return node.Key(key)
}

func (n *conformanceNode) Node() filament.Node {
	return filament.Node{Type: n.kind, Props: map[string]any{}}
}

func (n *conformanceNode) Methods() map[string]filament.Method { return n.methods }

// conformanceValues returns a form of values of every type filled into
// fields of each type.
func conformanceValues() *filament.Form {
	options := func(pairs ...string) []filament.SelectOption {
		var options []filament.SelectOption
		for index := 0; index < len(pairs); index += 2 {
			options = append(options, filament.NewSelectOption(pairs[index], pairs[index+1]))
		}

		return options
	}

	return recordingConformanceForm("values",
		filament.NewSelect("empty_select").Options(options("a", "A")),
		filament.NewSelect("null_select").Options(options("a", "A")),
		filament.NewTextInput("empty_text"),
		filament.NewTextInput("null_text"),
		filament.NewTextInput("zero"),
		filament.NewTextInput("negative"),
		filament.NewTextInput("fraction"),
		filament.NewTextInput("whole"),
		filament.NewTextInput("digits"),
		filament.NewSelect("yes").Options(options("true", "Yes", "false", "No")),
		filament.NewTextInput("flag"),
		filament.NewSelect("repeated").Multiple(true).Options(options("1", "One", "2", "Two")),
		filament.NewSelect("nothing").Multiple(true).Options(options("1", "One")),
		filament.NewSelect("one").Multiple(true).Options(options("x", "X")),
		filament.NewSelect("many").Options(options("a", "A", "b", "B")),
		newConformanceBag("bag"),
		filament.NewRepeater("odd").Schema(filament.NewTextInput("label")),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"empty_select": "",
			"null_select":  nil,
			"empty_text":   "",
			"null_text":    nil,
			"zero":         0,
			"negative":     -1,
			"fraction":     1.5,
			"whole":        1000.0,
			"digits":       "12345678901234567890",
			"yes":          true,
			"flag":         true,
			"repeated":     []any{1, 1},
			"nothing":      []any{},
			"one":          "x",
			"many":         []any{"a", "b"},
			"bag":          map[string]any{"nested": map[string]any{"list": []any{1, "two"}}},
			"odd": map[string]any{
				"":    map[string]any{"label": "blank"},
				"10":  map[string]any{"label": "ten"},
				"2":   map[string]any{"label": "two"},
				"a.b": map[string]any{"label": "dotted"},
			},
		}, nil
	})
}

// conformanceChecks returns a form of fields whose own validation the
// browser's values meet or fail.
func conformanceChecks() *filament.Form {
	return acceptingConformanceForm("checks",
		filament.NewTextInput("text"),
		filament.NewSelect("pick").Options([]filament.SelectOption{filament.NewSelectOption("1", "One")}),
		filament.NewSelect("picks").Multiple(true).Options([]filament.SelectOption{filament.NewSelectOption("1", "One")}),
		filament.NewTextInput("short").MaxLength(3),
		filament.NewTextInput("needed").Required(true),
	)
}

// conformanceShapes returns a form with a hook that sets values of every
// shape, and hooks inside a repeater's items that set values relative to the
// item, or replace the repeater around them.
func conformanceShapes() *filament.Form {
	only := []filament.SelectOption{filament.NewSelectOption("a", "A")}

	return recordingConformanceForm("shapes",
		filament.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
			ctx.Set("count", 5)
			ctx.Set("tags", []any{"a"})
			ctx.Set("cleared", nil)
			ctx.Set("listed", []any{map[string]any{"name": "x"}})
			ctx.Set("keyed", map[string]any{"k": map[string]any{"name": "y"}})
			ctx.Set("secret", "set")
			ctx.Set("locked", "set")

			return nil
		}),
		filament.NewTextInput("count"),
		filament.NewSelect("tags").Multiple(true).Options(only),
		filament.NewSelect("cleared").Multiple(true).Options(only),
		filament.NewRepeater("listed").Schema(filament.NewTextInput("name")),
		filament.NewRepeater("keyed").Schema(filament.NewTextInput("name")),
		filament.NewTextInput("secret").Hidden(conformanceHidden),
		filament.NewTextInput("locked").Disabled(true),
		filament.NewRepeater("rows").Schema(
			filament.NewTextInput("qty").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("meta.note", ctx.String("qty")+" ordered")

				return nil
			}),
			filament.NewSection("Meta").StatePath("meta").Schema(filament.NewTextInput("note")),
		),
		filament.NewRepeater("list").AfterStateUpdated(conformanceLog("list")).Schema(
			filament.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema(
				filament.NewTextInput("clear").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("../../list", []any{})

					return nil
				}),
				filament.NewTextInput("replace").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("../../list", []any{map[string]any{"clear": "new", "replace": "new"}})

					return nil
				}),
			),
		),
		filament.NewTextInput("log"),
	)
}

// conformanceBranches returns a form with SchemaUsing on a section with a
// state path inside a repeater's items, and on a keyed section inside a
// section with a state path.
func conformanceBranches() *filament.Form {
	return acceptingConformanceForm("branches",
		filament.NewRepeater("items").Schema(
			filament.NewSelect("kind").Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).Live(true),
			filament.NewTextInput("summary"),
			filament.NewSection("Details").Key("details").StatePath("details").
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("summary", "Details changed")

					return nil
				}).
				SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("kind") == "company" {
						return []filament.Component{filament.NewTextInput("company").Default("Acme")}, nil
					}

					return []filament.Component{filament.NewTextInput("person").Default("Ada").HelperText(func(ctx *filament.Context) (string, error) {
						return "Named " + ctx.String("person"), nil
					})}, nil
				}),
		),
		filament.NewSection("Profile").StatePath("profile").Schema(
			filament.NewTextInput("mode").Live(true),
			filament.NewSection("Extra").Key("extra").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("mode") == "long" {
					return []filament.Component{filament.NewTextInput("bio").Default("A long bio")}, nil
				}

				return []filament.Component{filament.NewTextInput("tagline").Default("Short")}, nil
			}),
		),
	)
}

// conformancePaths returns a form of live fields that render keys relative
// to keyed sections and repeater items, a field whose key isn't its name,
// and components that a callback gives one key.
func conformancePaths() *filament.Form {
	return acceptingConformanceForm("paths",
		filament.NewTextInput("title").Live(true),
		filament.NewTextInput("dup"),
		filament.NewRepeater("rows").Schema(
			filament.NewTextInput("note"),
			filament.NewSection("Box").Key("box").Schema(
				filament.NewTextInput("a").Live(true).RendersOnly([]string{"../note", "/title"}),
			),
			filament.NewSection("Meta").StatePath("meta").Schema(
				filament.NewTextInput("b").Live(true).RendersOnly([]string{"note"}),
			),
		),
		filament.NewSelect("owner").Key("finder").Live(true).RendersOnlyItself(true).
			SearchUsing(func(ctx *filament.Context, search string) ([]filament.SelectOption, error) {
				return []filament.SelectOption{filament.NewSelectOption("1", search+" for "+ctx.String("title"))}, nil
			}).
			OptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
				return "Owner " + value, true, nil
			}),
		filament.NewSection("Twins").SchemaUsing(func(ctx *filament.Context) ([]filament.Component, error) {
			if ctx.String("dup") == "yes" {
				return []filament.Component{filament.NewTextInput("twin"), filament.NewTextInput("twin")}, nil
			}

			return []filament.Component{filament.NewTextInput("twin")}, nil
		}),
	)
}

// conformanceContainers returns a form of repeaters inside keyed sections
// with state paths, inside items with sections and repeaters of their own,
// and inside disabled and hidden sections, and a custom component inside an
// item.
func conformanceContainers() *filament.Form {
	return acceptingConformanceForm("containers",
		filament.NewSection("Team").Key("team").StatePath("team").Schema(
			filament.NewRepeater("members").Schema(filament.NewTextInput("name")),
		),
		filament.NewRepeater("groups").Schema(
			filament.NewTextInput("title"),
			filament.NewSection("Info").StatePath("info").Schema(filament.NewTextInput("note")),
			filament.NewRepeater("subs").Schema(filament.NewTextInput("x")),
			newConformanceNode("filler", "filler", map[string]filament.Method{
				"fill": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
					ctx.Set("title", "Filled")
					ctx.Set("info.note", "Noted")

					return nil, nil
				}),
			}),
		),
		filament.NewSection("Frozen").Key("frozen").Disabled(true).Schema(
			filament.NewRepeater("frozen_list").Schema(filament.NewTextInput("x")),
		),
		filament.NewSection("Gone").Key("gone").Hidden(true).Schema(
			filament.NewRepeater("gone_list").Schema(filament.NewTextInput("x")),
		),
	)
}

// conformanceDefaults returns a form of defaults that read the fields beside
// them in a repeater's item, in a disabled field and in a field that a
// callback hides, and a select's default with a fill of null or none.
func conformanceDefaults() *filament.Form {
	only := []filament.SelectOption{filament.NewSelectOption("a", "A")}

	return acceptingConformanceForm("defaults",
		filament.NewSelect("picked").Options(only).Default("a"),
		filament.NewSelect("unpicked").Options(only).Default("a"),
		filament.NewRepeater("rows").Schema(
			filament.NewTextInput("base").Default("b"),
			filament.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) {
				return ctx.String("base") + "!", nil
			}),
			filament.NewSection("Meta").StatePath("meta").Schema(
				filament.NewTextInput("inner").Default(func(ctx *filament.Context) (string, error) {
					return ctx.String("../base") + "?", nil
				}),
			),
			filament.NewTextInput("locked").Disabled(true).Default("L"),
			filament.NewTextInput("secret").Hidden(conformanceHidden).Default("S"),
		),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"picked": nil, "rows": []any{map[string]any{"base": "x"}}}, nil
	})
}

// conformanceDehydration returns a form of fields inside a repeater's items
// that leave or change what they submit.
func conformanceDehydration() *filament.Form {
	return recordingConformanceForm("dehydration",
		filament.NewTextInput("show"),
		filament.NewRepeater("rows").Schema(
			filament.NewTextInput("code"),
			filament.NewTextInput("name").SubmittedStateUsing(func(ctx *filament.Context, value any) (any, error) {
				text, _ := value.(string)

				return text + "/" + ctx.String("code"), nil
			}),
			filament.NewSection("Meta").StatePath("meta").Schema(
				filament.NewTextInput("note").Submitted(false),
				filament.NewTextInput("kept"),
			),
			filament.NewRepeater("drafts").Submitted(false).Schema(filament.NewTextInput("d")),
			filament.NewTextInput("locked").Disabled(true).
				SubmittedWhenDisabled(func(ctx *filament.Context) (bool, error) { return ctx.String("code") == "keep", nil }).
				SubmittedStateUsing(func(_ *filament.Context, value any) (any, error) {
					text, _ := value.(string)

					return strings.ToUpper(text), nil
				}),
		),
		filament.NewRepeater("extras").Hidden(filament.State("show").Blank()).SubmittedWhenHidden(true).
			Schema(filament.NewTextInput("e")),
		filament.NewRepeater("tags").
			SubmittedStateUsing(func(_ *filament.Context, value any) (any, error) {
				if items, ok := value.([]any); ok {
					return fmt.Sprintf("%d items", len(items)), nil
				}

				return "not a list: " + encode(value), nil
			}).
			Schema(filament.NewTextInput("t")),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"rows": []any{
			map[string]any{"code": "keep", "locked": "first"},
			map[string]any{"code": "drop", "locked": "second"},
		}}, nil
	})
}

// conformanceLiveness returns a form of live fields that are disabled or
// hidden in each way, and the forms of Live.
func conformanceLiveness() *filament.Form {
	note := func(name string) func(*filament.Context) error {
		return func(ctx *filament.Context) error {
			ctx.Set("log", name)

			return nil
		}
	}

	return acceptingConformanceForm("liveness",
		filament.NewTextInput("lock"),
		filament.NewTextInput("hide"),
		filament.NewTextInput("log"),
		filament.NewTextInput("fixed_off").Live(true).Disabled(true),
		filament.NewTextInput("expr_off").Live(true).Disabled(filament.State("lock").Filled()),
		filament.NewTextInput("called").Live(func(*filament.Context) (*filament.Live, error) {
			return &filament.Live{OnBlur: true}, nil
		}),
		filament.NewTextInput("both").LiveOnBlur().LiveDebounce(500*time.Millisecond),
		filament.NewTextInput("zero").LiveDebounce(0),
		filament.NewTextInput("shown").Live(true).Hidden(filament.State("hide").Filled()).AfterStateUpdated(note("shown")),
		filament.NewTextInput("concealed").Live(true).Hidden(conformanceHidden).AfterStateUpdated(note("concealed")),
		filament.NewSection("Locks").Key("locks").Disabled(filament.State("lock").Filled()).Schema(
			filament.NewTextInput("inside").Live(true),
		),
	)
}

// conformanceEverything returns a form of every setting that takes an
// expression, following mode.
func conformanceEverything() *filament.Form {
	on := func() filament.Expr[bool] { return filament.State("mode").Eq("on") }

	return recordingConformanceForm("everything",
		filament.NewTextInput("mode"),
		filament.NewTextInput("text").
			HelperText(filament.When(on(), "Help on", "Help off")).
			Placeholder(filament.When(on(), "Place on", "")).
			Prefix(filament.When(on(), "pre", "")).
			Suffix(filament.When(on(), "suf", "")).
			MaxLength(filament.When(on(), 2, 0)).
			Revealable(filament.When(on(), true, false)),
		filament.NewSelect("pick").Options(filament.When(on(),
			[]filament.SelectOption{filament.NewSelectOption("on", "On")},
			[]filament.SelectOption{filament.NewSelectOption("off", "Off")},
		)),
		filament.NewSelect("flex").Options([]filament.SelectOption{filament.NewSelectOption("a", "A")}).
			Multiple(filament.When(on(), true, false)).
			Searchable(filament.When(on(), true, false)),
		filament.NewRepeater("rows").AddLabel(filament.When(on(), "Add row", "")).Schema(
			filament.NewText("").Content(filament.When(filament.State("../../mode").Eq("on"), "Row on", "Row off")),
		),
		filament.NewSection("Head").Key("head").
			Heading(filament.When(on(), "On", "Off")).
			Description(filament.When(on(), "Described", "")),
		filament.NewTextInput("quiet").Submitted(on()),
		filament.NewTextInput("ghost").Hidden(on()).SubmittedWhenHidden(on()),
		filament.NewTextInput("own").Live(true).RendersOnlyItself(on()),
		filament.NewTextInput("seen").Visible(on()).Required(true),
	)
}

// conformanceChoices returns a form of selects whose options follow a live
// field in a repeater's item, change with the state, or repeat a value, and
// selects that search the server.
func conformanceChoices() *filament.Form {
	var labels atomic.Int64

	return acceptingConformanceForm("choices",
		filament.NewTextInput("tier"),
		filament.NewSelect("plan").Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
			return []filament.SelectOption{
				filament.NewSelectOption("free", "Free"),
				{Value: "pro", Label: "Pro", Disabled: ctx.String("tier") == "basic"},
			}, nil
		}),
		filament.NewSelect("dup").Options([]filament.SelectOption{
			{Value: "a", Label: "First", Disabled: true},
			filament.NewSelectOption("a", "Second"),
			filament.NewSelectOption("a", "Third"),
		}),
		filament.NewRepeater("orders").Schema(
			filament.NewSelect("country").Options([]filament.SelectOption{filament.NewSelectOption("fr", "France"), filament.NewSelectOption("gb", "United Kingdom")}).Live(true),
			filament.NewSelect("city").Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
				switch ctx.String("country") {
				case "fr":
					return []filament.SelectOption{filament.NewSelectOption("paris", "Paris")}, nil
				case "gb":
					return []filament.SelectOption{filament.NewSelectOption("london", "London")}, nil
				}

				return []filament.SelectOption{}, nil
			}),
			filament.NewSelect("owner").
				SearchUsing(func(ctx *filament.Context, search string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{filament.NewSelectOption("1", search+" in "+cmp.Or(ctx.String("country"), "-"))}, nil
				}).
				OptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
					return "Owner " + value, true, nil
				}),
		),
		filament.NewSelect("people").Multiple(true).
			SearchUsing(func(*filament.Context, string) ([]filament.SelectOption, error) {
				return []filament.SelectOption{}, nil
			}).
			OptionLabelUsing(func(_ *filament.Context, value string) (string, bool, error) {
				return fmt.Sprintf("Person %s, call %d", value, labels.Add(1)), true, nil
			}),
		filament.NewText("").Key("labels").Content(func(*filament.Context) (string, error) {
			return fmt.Sprintf("%d labels", labels.Load()), nil
		}),
	)
}

// conformanceCustoms returns a form of custom fields, a custom field with
// items, and custom components with a key, a state path, components from
// SchemaUsing, and hidden by a callback.
func conformanceCustoms() *filament.Form {
	return recordingConformanceForm("customs",
		newConformanceStars("score").Required(true).Label("Score").LiveOnBlur().
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("summary", encode(ctx.Old)+" to "+encode(ctx.Get("score")))

				return nil
			}),
		filament.NewTextInput("summary"),
		newConformanceChecklist("checks", filament.NewTextInput("entry")).MaxItems(2),
		filament.NewRepeater("rows").Schema(newConformanceBag("bag")),
		newConformanceNode("card", "card", nil).StatePath("card").
			SchemaUsing(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{filament.NewTextInput("title").Default("Untitled")}, nil
			}),
		newConformanceNode("cloak", "cloak", map[string]filament.Method{
			"ping": filament.NewMethod(func(*filament.Context, struct{}) (string, error) { return "pong", nil }),
		}).Hidden(conformanceHidden),
	)
}

// conformanceBubbling returns a form of hooks around fields, inside a
// repeater's items and around a repeater in a custom component, each of
// which appends its name to log.
func conformanceBubbling() *filament.Form {
	return acceptingConformanceForm("bubbling",
		filament.NewTextInput("log"),
		filament.NewSection("Outer").AfterStateUpdated(conformanceLog("outer")).Schema(
			filament.NewSection("Inner").AfterStateUpdated(conformanceLog("inner")).Schema(
				filament.NewTextInput("a").AfterStateUpdated(conformanceLog("a")),
				filament.NewTextInput("b").AfterStateUpdated(conformanceLog("b")),
			),
			filament.NewRepeater("rows").AfterStateUpdated(conformanceLog("rows")).Schema(
				filament.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema(
					filament.NewTextInput("x").AfterStateUpdated(conformanceLog("x")),
				),
			),
		),
		newConformanceNode("wrap", "wrap", nil).AfterStateUpdated(conformanceLog("wrap")).Schema(
			filament.NewRepeater("list").AfterStateUpdated(conformanceLog("list")).Schema(filament.NewTextInput("y")),
		),
	)
}

// TestEveryConformanceCasePasses runs the shared cases in conformance/cases,
// which Rust runs too.
func TestEveryConformanceCasePasses(t *testing.T) {
	root := filepath.Join("..", "..", "conformance")
	contract := compileContract(t, filepath.Join(root, "contract.schema.json"))

	var cases []string

	err := filepath.WalkDir(filepath.Join(root, "cases"), func(path string, entry fs.DirEntry, err error) error {
		if err == nil && !entry.IsDir() && strings.HasSuffix(path, ".json") {
			cases = append(cases, path)
		}

		return err
	})
	if err != nil || len(cases) == 0 {
		t.Fatalf("no conformance cases: %v", err)
	}

	for _, path := range cases {
		name, _ := filepath.Rel(root, path)

		t.Run(filepath.ToSlash(name), func(t *testing.T) {
			var testCase struct {
				Steps []struct {
					Request  map[string]any `json:"request"`
					Response map[string]any `json:"response"`
				} `json:"steps"`
			}

			raw, err := os.ReadFile(path)
			if err != nil {
				t.Fatal(err)
			}

			if err := json.Unmarshal(raw, &testCase); err != nil {
				t.Fatalf("the case isn't JSON: %v", err)
			}

			client := newApp(t, true, conformanceFixture())

			for index, step := range testCase.Steps {
				expected := step.Response
				if own, ok := expected["go"].(map[string]any); ok {
					expected = own
				}

				response := client.Do(conformanceRequest(t, step.Request))

				if problems := checkConformance(step.Request, expected, response, contract); len(problems) > 0 {
					t.Fatalf("step %d:\n  %s", index+1, strings.Join(problems, "\n  "))
				}
			}
		})
	}
}

func conformanceRequest(t *testing.T, step map[string]any) *http.Request {
	t.Helper()

	var body []byte

	contentType := ""

	if value, ok := step["json"]; ok {
		body, _ = json.Marshal(value)
		contentType = "application/json"
	} else if text, ok := step["body"].(string); ok {
		body = []byte(text)
	}

	method, _ := step["method"].(string)
	path, _ := step["path"].(string)
	request := httptest.NewRequest(method, path, bytes.NewReader(body))
	request.Header.Set("Accept", "application/json")

	if contentType != "" {
		request.Header.Set("Content-Type", contentType)
	}

	headers, _ := step["headers"].(map[string]any)
	for name, value := range headers {
		request.Header.Set(name, value.(string))
	}

	return request
}

// checkConformance returns what's wrong with response, which should match
// expected and the contract.
func checkConformance(request, expected map[string]any, response *webtest.Response, contract map[string]*jsonschema.Schema) []string {
	if status, _ := expected["status"].(float64); int(status) != response.Status {
		return []string{fmt.Sprintf("got status %d, want %v: %s", response.Status, expected["status"], response.Body)}
	}

	want, ok := expected["json"]
	if !ok && response.Status != http.StatusOK {
		return nil
	}

	var body any

	decoder := json.NewDecoder(strings.NewReader(response.Body))
	decoder.UseNumber()

	if err := decoder.Decode(&body); err != nil {
		return []string{"the body isn't JSON: " + response.Body}
	}

	var problems []string
	if ok {
		problems = matchConformance(want, body, "$", nil)
	}

	if response.Status == http.StatusOK {
		if path, _ := request["path"].(string); strings.HasSuffix(path, "/methods") {
			problems = conforms(contract, "MethodResponse", body, "$", problems)
		}

		if headers, _ := request["headers"].(map[string]any); headers["X-Inertia"] != nil {
			page, _ := body.(map[string]any)
			props, _ := page["props"].(map[string]any)
			problems = conforms(contract, "Panel", props["panel"], "$.props.panel", problems)
			problems = conforms(contract, "Page", props["page"], "$.props.page", problems)
		}
	}

	return problems
}

// matchConformance compares actual with want, where "$any" matches any value
// and an object with "$etc": true allows keys it doesn't name.
func matchConformance(want, actual any, at string, problems []string) []string {
	if want == "$any" {
		return problems
	}

	switch want := want.(type) {
	case map[string]any:
		actual, ok := actual.(map[string]any)
		if !ok {
			break
		}

		for _, key := range slices.Sorted(maps.Keys(want)) {
			if key == "$etc" {
				continue
			}

			if value, ok := actual[key]; ok {
				problems = matchConformance(want[key], value, at+"."+key, problems)
			} else {
				problems = append(problems, at+"."+key+" is missing")
			}
		}

		if want["$etc"] != true {
			for _, key := range slices.Sorted(maps.Keys(actual)) {
				if _, ok := want[key]; !ok {
					problems = append(problems, fmt.Sprintf("%s.%s is unexpected: %s", at, key, encode(actual[key])))
				}
			}
		}

		return problems
	case []any:
		actual, ok := actual.([]any)
		if !ok || len(actual) != len(want) {
			break
		}

		for index := range want {
			problems = matchConformance(want[index], actual[index], fmt.Sprintf("%s[%d]", at, index), problems)
		}

		return problems
	case float64:
		if number, ok := actual.(json.Number); ok {
			if value, err := number.Float64(); err == nil && value == want {
				return problems
			}
		}
	default:
		if want == actual {
			return problems
		}
	}

	return append(problems, fmt.Sprintf("%s: got %s, want %s", at, encode(actual), encode(want)))
}

func encode(value any) string {
	text, _ := json.Marshal(value)

	return string(text)
}

// compileContract compiles the contract's types that responses are checked
// against, by name.
func compileContract(t *testing.T, path string) map[string]*jsonschema.Schema {
	t.Helper()

	raw, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}

	document, err := jsonschema.UnmarshalJSON(bytes.NewReader(raw))
	if err != nil {
		t.Fatal(err)
	}

	compiler := jsonschema.NewCompiler()
	if err := compiler.AddResource("contract.schema.json", document); err != nil {
		t.Fatal(err)
	}

	types := map[string]*jsonschema.Schema{}

	for _, name := range []string{"MethodResponse", "Panel", "Page"} {
		if types[name], err = compiler.Compile("contract.schema.json#/definitions/" + name); err != nil {
			t.Fatal(err)
		}
	}

	return types
}

// conforms checks value against the contract's type name.
func conforms(contract map[string]*jsonschema.Schema, name string, value any, at string, problems []string) []string {
	if err := contract[name].Validate(value); err != nil {
		problems = append(problems, fmt.Sprintf("%s doesn't fit %s: %v", at, name, err))
	}

	return problems
}
