package filamentlaravel_test

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"errors"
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
	"go.laravel.com/validation/rule"
	"go.laravel.com/web"
	"go.laravel.com/webtest"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

// conformanceFixture returns the fixture panel, which
// laravel-rust/filament/tests/conformance.rs builds the same way. Its form fills with
// the values of its last submission.
func conformanceFixture() *filamentlaravel.Panel {
	var (
		lock      sync.Mutex
		submitted any = map[string]any{}
	)

	form := filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			lock.Lock()
			defer lock.Unlock()

			return submitted, nil
		}).
		SubmitUsing(func(_ *filamentlaravel.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			submitted = values

			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSection("Profile").Description("Who you are").
				Schema(func(*filamentlaravel.Context) ([]filamentlaravel.Component, error) {
					return nil, errors.New("the replaced schema callback ran")
				}).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("name").Required(true).MaxLength(10).Placeholder("Your name"),
				filamentlaravel.NewTextInput("email").Email(),
			}),
			filamentlaravel.NewSelect("country").Required(true).Options([]filamentlaravel.SelectOption{
				filamentlaravel.NewSelectOption("fr", "France"),
				filamentlaravel.NewSelectOption("us", "United States"),
				{Value: "de", Label: "Germany", Disabled: true},
			}),
			filamentlaravel.NewSelect("tags").Multiple(true).Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("a", "A"), filamentlaravel.NewSelectOption("b", "B")}),
			filamentlaravel.NewSelect("owner").
				SearchUsing(func(ctx *filamentlaravel.Context, search string) ([]filamentlaravel.SelectOption, error) {
					country := cmp.Or(ctx.State.String("country"), "-")

					return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", search+" in "+country)}, nil
				}).
				OptionLabelUsing(func(_ *filamentlaravel.Context, value string) (string, bool, error) {
					return "User " + value, true, nil
				}),
			filamentlaravel.NewSelect("reviewers").Multiple(true).
				SearchUsing(func(*filamentlaravel.Context, string) ([]filamentlaravel.SelectOption, error) {
					return []filamentlaravel.SelectOption{}, nil
				}).
				OptionLabelUsing(func(_ *filamentlaravel.Context, value string) (string, bool, error) {
					return "User " + value, true, nil
				}),
			filamentlaravel.NewSelect("secret").Hidden(true).
				SearchUsing(func(*filamentlaravel.Context, string) ([]filamentlaravel.SelectOption, error) {
					return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", "One")}, nil
				}).
				OptionLabelUsing(func(_ *filamentlaravel.Context, value string) (string, bool, error) {
					return value, true, nil
				}),
			filamentlaravel.NewTextInput("city").Live(true).AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.State.Set("summary", "Lives in "+ctx.State.String("city"))

				return nil
			}),
			filamentlaravel.NewTextInput("summary"),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name").Required(true)}),
			filamentlaravel.NewSection("Locked").Key("locked").Disabled(true).Schema([]filamentlaravel.Component{
				filamentlaravel.NewRepeater("archived").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
			}),
		})

	// Edge cases of fields, kept out of form so its cases don't depend on them.
	edges := filamentlaravel.NewForm("edges").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("bare").AddLabel(""),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
			filamentlaravel.NewTextInput("trigger").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.State.Set("members", []any{"a", "b"})
				ctx.State.Set("members.a.name", "Ada")

				return nil
			}),
			filamentlaravel.NewTextInput("watch").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				kind := "not text"
				if _, ok := ctx.Old.(string); ok {
					kind = "text"
				}

				ctx.State.Set("seen", kind)

				return nil
			}),
			filamentlaravel.NewTextInput("seen"),
		})

	// Settings that expressions work out from the form's state, in the browser
	// and on the server.
	expressions := filamentlaravel.NewForm("expressions").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("contact_by").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("email", "Email"), filamentlaravel.NewSelectOption("phone", "Phone")}),
			filamentlaravel.NewTextInput("contact").
				Label(filamentlaravel.When(filamentlaravel.State("contact_by").Is("phone"), "Phone number", "Email address")).
				InputType(filamentlaravel.Switch(filamentlaravel.State("contact_by"), filamentlaravel.InputTypeEmail, filamentlaravel.Case("phone", filamentlaravel.InputTypeTel))).
				Required(filamentlaravel.State("contact_by").IsFilled()),
			filamentlaravel.NewTextInput("company"),
			filamentlaravel.NewSection("Company").Key("company_details").
				Visible(filamentlaravel.State("company").IsFilled()).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("vat").Required(true)}),
			filamentlaravel.NewTextInput("age"),
			filamentlaravel.NewTextInput("guardian").Hidden(filamentlaravel.State("age").IsGreaterThan(17)).Required(true),
			filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("qty"),
				filamentlaravel.NewTextInput("note").Visible(filamentlaravel.State("qty").IsGreaterThan(0)).Required(true),
			}),
			filamentlaravel.NewTextInput("lock"),
			filamentlaravel.NewSection("Locks").Key("locks").
				Disabled(filamentlaravel.State("lock").Is("yes")).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("locked_name").Required(true)}),
			filamentlaravel.NewTextInput("probe"),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("probe").IsIn("a", "b"), "in", "out")),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("probe").Is(1), "one", "not one")),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.Any(
				filamentlaravel.State("probe").IsLessThan(-1.5),
				filamentlaravel.All(filamentlaravel.State("probe").IsFilled(), filamentlaravel.State("probe").Is(filamentlaravel.State("company"))),
			), "yes", "no")),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("rows").IsIn("k1"), "has k1", "no k1")),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("probe").IsFilled(), "filled", "blank")),
		})

	// Live fields that render only some components, and one that renders the
	// whole form.
	partial := filamentlaravel.NewForm("partial").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("country").Live(true).RendersOnly([]string{"city"}),
			filamentlaravel.NewTextInput("region").Live(true).RendersOnlyItself(true),
			filamentlaravel.NewTextInput("city"),
			filamentlaravel.NewTextInput("name").Live(true),
		})

	// A section whose fields follow the type.
	dynamic := recordingConformanceForm("dynamic",
		filamentlaravel.NewSelect("type").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("person", "Person"), filamentlaravel.NewSelectOption("company", "Company")}).Live(true),
		filamentlaravel.NewSection("Details").Key("details").
			Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("duplicate"), filamentlaravel.NewTextInput("duplicate")}).
			Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
				if ctx.String("type") == "company" {
					return []filamentlaravel.Component{
						filamentlaravel.NewTextInput("company_name").Required(true),
						filamentlaravel.NewTextInput("vat").Default("GB"),
					}, nil
				}

				return []filamentlaravel.Component{filamentlaravel.NewTextInput("first_name").Required(true)}, nil
			}),
	)

	// A section with a state path, whose field's hook reads relative and
	// absolute paths, and whose own hook reads what the field's set.
	nested := recordingConformanceForm("nested",
		filamentlaravel.NewTextInput("country"),
		filamentlaravel.NewSection("Address").Key("address").StatePath("address").
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.Set("/summary", "After "+ctx.String("/address.postcode"))

				return nil
			}).
			Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("country"),
				filamentlaravel.NewTextInput("city").Required(true).AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("postcode", strings.Join([]string{ctx.String("city"), ctx.String("country"), ctx.String("../country"), ctx.String("/country")}, " "))

					return nil
				}),
				filamentlaravel.NewTextInput("postcode"),
			}),
		filamentlaravel.NewTextInput("summary"),
	)

	// Fields that choose whether, and what, they submit.
	submission := recordingConformanceForm("submission",
		filamentlaravel.NewTextInput("password").Required(true).Submitted(false),
		filamentlaravel.NewTextInput("token").Hidden(filamentlaravel.Value(true).IsTrue()).SubmittedWhenHidden(true),
		filamentlaravel.NewTextInput("pin").Hidden(true).SubmittedWhenHidden(true),
		filamentlaravel.NewTextInput("plan").Disabled(true).SubmittedWhenDisabled(true),
		filamentlaravel.NewTextInput("email").SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
			if text, ok := value.(string); ok {
				return strings.ToLower(text), nil
			}

			return value, nil
		}),
	).FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"plan": "free", "pin": "1234"}, nil })

	// Repeaters that hold at most 2 items, and 4 together.
	limits := filamentlaravel.NewForm("limits").MaxItems(4).
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("members").MaxItems(2).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
			filamentlaravel.NewRepeater("notes").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("text")}),
		})

	custom := filamentlaravel.NewForm("custom").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name"),
			newConformanceTool("tool"),
			newConformanceTool("locked_tool").Disabled(true),
			newConformanceTool("hidden_tool").Hidden(true),
		})

	// A form whose submit handler rejects every name.
	rejecting := filamentlaravel.NewForm("rejecting").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", "The name is taken.")

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")})

	fillLifecycleValue := func(_ *filamentlaravel.Context, value any) (any, error) {
		text, _ := value.(string)

		return "filled:" + strings.ToLower(strings.TrimSpace(text)), nil
	}
	submitLifecycleValue := func(_ *filamentlaravel.Context, value any) (any, error) {
		return "sent:" + value.(string), nil
	}
	lifecycle := filamentlaravel.NewForm("lifecycle").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"name": "  Harbor  "}, nil
		}).
		SubmitUsing(func(_ *filamentlaravel.Context, values map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", values["name"].(string))
			invalid.Add("fallback", values["fallback"].(string))
			invalid.Add("editable", values["editable"].(string))
			invalid.Add("trace", values["trace"].(string))

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name").Default("unused").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
			filamentlaravel.NewTextInput("fallback").Default("  Default  ").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
			filamentlaravel.NewTextInput("editable").Default("  Editable  ").
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue).
				AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("trace", fmt.Sprintf("old=%s,value=%s", ctx.Old, ctx.String("editable")))

					return nil
				}),
			filamentlaravel.NewTextInput("trace").Default("  Trace  ").
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
		})

	// A form filled with numbers for selects, and a list for a repeater.
	converted := filamentlaravel.NewForm("converted").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"count": 3, "ids": []any{1, 2}, "members": []any{map[string]any{"name": "Ada"}, map[string]any{"name": "Grace"}}}, nil
		}).
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("count").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("3", "Three")}),
			filamentlaravel.NewSelect("ids").Multiple(true).Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", "One"), filamentlaravel.NewSelectOption("2", "Two")}),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
		})

	// A form whose submit handler's type needs a hidden field.
	strict := filamentlaravel.NewForm("strict").
		SubmitUsing(func(*filamentlaravel.Context, struct {
			Name   *string `json:"name"`
			Secret string  `json:"secret"`
		},
		) error {
			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name"),
			filamentlaravel.NewTextInput("secret").Hidden(true),
		})

	// A field without a hook, and disabled fields whose hooks note that they
	// ran.
	touch := func(name string) func(*filamentlaravel.Context) error {
		return func(ctx *filamentlaravel.Context) error {
			ctx.Set("/touched", name)

			return nil
		}
	}
	quiet := recordingConformanceForm("quiet",
		filamentlaravel.NewTextInput("plain"),
		filamentlaravel.NewTextInput("locked").Disabled(true).SubmittedWhenDisabled(true).AfterStateUpdated(touch("locked")),
		filamentlaravel.NewSection("Locked").Disabled(true).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("inner").SubmittedWhenDisabled(true).AfterStateUpdated(touch("inner")),
		}),
		filamentlaravel.NewTextInput("touched"),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
		return map[string]any{"locked": "kept", "inner": "kept"}, nil
	})

	lockResolution := recordingConformanceForm("lock_resolution",
		filamentlaravel.NewTextInput("status").Default("draft").Disabled(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("status") == "approved", nil }).
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.Set("status", "approved")
				return nil
			}),
		filamentlaravel.NewTextInput("secret").Default("visible").Hidden(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("secret") == "hidden", nil }),
		filamentlaravel.NewTextInput("first").Default("off").Disabled(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("second") == "on", nil }),
		filamentlaravel.NewTextInput("second").Default("off").Disabled(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("first") == "on", nil }),
		filamentlaravel.NewTextInput("plan").Hidden(true),
		filamentlaravel.NewTextInput("nickname").Disabled(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("plan") != "pro", nil }),
		newConformanceNode("tool", "approver", map[string]filamentlaravel.Method{
			"approve": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
				ctx.Set("status", "approved")
				return nil, nil
			}),
		}),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
		return map[string]any{"plan": "pro", "nickname": "old"}, nil
	})

	// A repeater whose limit a callback works out from the state, which the
	// browser sends.
	plans := filamentlaravel.NewForm("plans").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("plan"),
			filamentlaravel.NewRepeater("seats").
				MaxItems(func(ctx *filamentlaravel.Context) (int, error) {
					if ctx.State.String("plan") == "pro" {
						return 10, nil
					}

					return 2, nil
				}).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("email")}),
		})

	// Texts that compare an amount with numbers.
	amounts := filamentlaravel.NewForm("amounts").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("amount"),
			filamentlaravel.NewText("").Key("over").Content(filamentlaravel.When(filamentlaravel.State("amount").IsGreaterThan(10000), "over", "not over")),
			filamentlaravel.NewText("").Key("under").Content(filamentlaravel.When(filamentlaravel.State("amount").IsLessThan(-10000), "under", "not under")),
		})

	// Fields hidden in each way, a disabled one, and a field whose hook sets
	// them all.
	concealed := recordingConformanceForm("concealed",
		filamentlaravel.NewTextInput("name").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			for _, name := range []string{"fixed", "closure", "inner", "shown", "locked"} {
				ctx.Set(name, "hooked")
			}

			return nil
		}),
		filamentlaravel.NewTextInput("fixed").Hidden(true),
		filamentlaravel.NewTextInput("closure").Hidden(func(*filamentlaravel.Context) (bool, error) { return true, nil }),
		filamentlaravel.NewSection("Hidden").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("inner")}),
		filamentlaravel.NewTextInput("shown").Hidden(filamentlaravel.Value(true).IsTrue()),
		filamentlaravel.NewTextInput("locked").Disabled(true),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
		return map[string]any{"fixed": "f", "closure": "c", "inner": "i", "shown": "s", "locked": "l"}, nil
	})

	// A form that holds at most 3 items, in a repeater that holds more by
	// itself.
	crowded := filamentlaravel.NewForm("crowded").MaxItems(3).
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")})})

	// A repeater whose items' field has a hook, and a text that counts the
	// times it ran.
	var runs atomic.Int64

	busy := filamentlaravel.NewForm("busy").
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("entries").MaxItems(200).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("text").AfterStateUpdated(func(*filamentlaravel.Context) error {
					runs.Add(1)

					return nil
				}),
			}),
			filamentlaravel.NewText("").Key("runs").Content(func(*filamentlaravel.Context) (string, error) {
				return fmt.Sprintf("%d hooks ran", runs.Load()), nil
			}),
		})

	// A field hidden by a fixed value, which an expression that hides a
	// required field reads.
	secrets := recordingConformanceForm("secrets",
		filamentlaravel.NewTextInput("secret").Hidden(true),
		filamentlaravel.NewTextInput("code").Required(true).Hidden(filamentlaravel.State("secret").IsFilled()),
	).FillUsing(func(*filamentlaravel.Context) (any, error) { return map[string]any{"secret": "x"}, nil })

	// A repeater of teams, each with a repeater of members, whose hook reads
	// its team's name relative to the member. Their helper texts show their
	// values, which a case can't name by a new item's random key.
	teams := recordingConformanceForm("teams",
		filamentlaravel.NewRepeater("teams").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("name").Required(true).HelperText(func(ctx *filamentlaravel.Context) (string, error) {
				return "Team " + ctx.String("name"), nil
			}),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("who").Required(true).
					HelperText(func(ctx *filamentlaravel.Context) (string, error) { return "Member " + ctx.String("who"), nil }).
					AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
						ctx.Set("copy", ctx.String("who")+"@"+ctx.String("../../name"))

						return nil
					}),
				filamentlaravel.NewTextInput("copy"),
			}),
		}),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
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

	addresses := filamentlaravel.NewForm("addresses").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{
				"address": map[string]any{"city": "York", "lines": []any{map[string]any{"line": "1 Main St"}}},
				"members": []any{map[string]any{"name": "Ada", "meta": map[string]any{"role": "admin"}}},
			}, nil
		}).
		SubmitUsing(func(_ *filamentlaravel.Context, values conformanceAddresses) error {
			raw, err := json.Marshal(values)
			if err != nil {
				return err
			}

			addressLock.Lock()
			defer addressLock.Unlock()

			addressReceived = string(raw)

			return nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewSection("Address").StatePath("address").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("city"),
				filamentlaravel.NewRepeater("lines").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("line")}),
			}),
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("name"),
				filamentlaravel.NewSection("Meta").StatePath("meta").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("role").Required(true)}),
			}),
			filamentlaravel.NewText("").Key("received").Content(func(*filamentlaravel.Context) (string, error) {
				addressLock.Lock()
				defer addressLock.Unlock()

				return cmp.Or(addressReceived, "Nothing received"), nil
			}),
		})

	return filamentlaravel.NewPanel("admin").Pages(
		filamentlaravel.NewPage("conformance").Title("Conformance").Schema([]filamentlaravel.Component{
			filamentlaravel.NewText("Fill in the form."), form, edges, expressions,
			partial, dynamic, nested, submission, limits, custom, rejecting, converted, strict, quiet,
			guardedConformanceForm("guarded_fixed", func(approved *filamentlaravel.TextInput) filamentlaravel.Component { return approved.Hidden(true) }),
			guardedConformanceForm("guarded_closure", func(approved *filamentlaravel.TextInput) filamentlaravel.Component {
				return approved.Hidden(func(*filamentlaravel.Context) (bool, error) { return true, nil })
			}),
			guardedConformanceForm("guarded_section", func(approved *filamentlaravel.TextInput) filamentlaravel.Component {
				return filamentlaravel.NewSection("Approval").Hidden(true).Schema([]filamentlaravel.Component{approved})
			}),
			guardedConformanceForm("guarded_expression", func(approved *filamentlaravel.TextInput) filamentlaravel.Component {
				return approved.Hidden(filamentlaravel.Value(true).IsTrue())
			}),
			plans, amounts, concealed, crowded, busy, secrets, teams, addresses, lifecycle,
		}),
		conformanceCombinations(),
		bindingConformancePage(),
		persistenceConformancePage(),
		conformanceSelects(),
		fillCallbacksConformancePage(),
		fillCallbackErrorsConformancePage(),
		filamentlaravel.NewPage("protected-defaults").Schema([]filamentlaravel.Component{recordingConformanceForm("form",
			filamentlaravel.NewRepeater("items").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("kind").Disabled(true).Default("K").SubmittedWhenDisabled(true),
				filamentlaravel.NewTextInput("code").Disabled(true).Default(func(context *filamentlaravel.Context) (string, error) {
					return "from-" + context.String("kind"), nil
				}).SubmittedWhenDisabled(true),
			}),
			filamentlaravel.NewTextInput("plan").Disabled(true).Default("free").SubmittedWhenDisabled(true),
			filamentlaravel.NewTextInput("limit").Disabled(true).Default(func(context *filamentlaravel.Context) (string, error) {
				return "limit-" + context.String("plan"), nil
			}).SubmittedWhenDisabled(true),
		), filamentlaravel.NewForm("hooks").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("category").AfterStateUpdated(func(context *filamentlaravel.Context) error {
				context.Set("category", "hooked")
				return nil
			}),
			filamentlaravel.NewRepeater("items").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("code").Disabled(true).Default(func(context *filamentlaravel.Context) (string, error) {
					return "from-" + context.String("/category"), nil
				}),
			}),
		})}),
		filamentlaravel.NewPage("expression-basics").Schema([]filamentlaravel.Component{recordingConformanceForm("form",
			filamentlaravel.NewTextInput("mode"),
			filamentlaravel.NewTextInput("secret").Default("server-only").Hidden(true),
			filamentlaravel.NewTextInput("token").Required(true).Hidden(filamentlaravel.State("secret").IsFilled()),
			filamentlaravel.NewSection("Details").Key("details").StatePath("details").
				Visible(filamentlaravel.State("mode").Is("on")).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("email").Email().Required(true)}),
		)}),
		filamentlaravel.NewPage("lock-resolution").Schema([]filamentlaravel.Component{lockResolution}),
		filamentlaravel.NewPage("expression-reads").Schema([]filamentlaravel.Component{filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
			filamentlaravel.NewSection("Vault").StatePath("vault").Hidden(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("pin").Default("4321")}),
			filamentlaravel.NewTextInput("email").Email().Required(true).Hidden(filamentlaravel.State("vault").Is(map[string]any{"pin": "4321"})),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("vault").Is(map[string]any{"pin": "4321"}), "exposed", "withheld")).Key("audit"),
			filamentlaravel.NewSection("Address").StatePath("address").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("city").Default("Paris")}),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("address").IsFilled(), "container", "not a field")).Key("container"),
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("address.city").Is("Paris"), "Paris", "other")).Key("city-report"),
		})}),
		textInputsConformancePage(),
		repeaterOperationsConformancePage(),
		filamentlaravel.NewPage("record-items").Schema([]filamentlaravel.Component{recordingConformanceForm("form",
			filamentlaravel.NewRepeater("notes").RecordIdentity(true).
				Duplicable(filamentlaravel.State("body").IsNot("locked")).
				AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					if ctx.Request().Header.Get("X-Record-Items-Replace") == "true" {
						ctx.Set("notes", []any{map[string]any{"_record": 13, "body": "First", "parts": []any{map[string]any{"_record": 22, "body": "Nested"}}}})
					}
					return nil
				}).
				Disabled(func(ctx *filamentlaravel.Context) (bool, error) {
					return ctx.Request().Header.Get("X-Record-Items-Locked") == "true", nil
				}).
				SubmittedWhenDisabled(true).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("body").Required(true).Disabled(protectedItems).SubmittedWhenDisabled(true),
				filamentlaravel.NewRepeater("parts").RecordIdentity(true).
					Disabled(func(ctx *filamentlaravel.Context) (bool, error) {
						return ctx.Request().Header.Get("X-Record-Parts-Protected") == "true", nil
					}).
					SubmittedWhenDisabled(true).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("body").Disabled(protectedItems).SubmittedWhenDisabled(true)}),
			}),
		).FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"notes": []any{
				map[string]any{"_record": 7, "body": "First", "parts": []any{map[string]any{"_record": 21, "body": "Nested"}}},
				map[string]any{"_record": 13, "body": "Second", "parts": []any{}},
			}}, nil
		})}),
		conformanceRegressionsPage(),
		filamentlaravel.NewPage("validation").Schema([]filamentlaravel.Component{conformanceValidation()}),
	)
}

func conformanceRegressionsPage() *filamentlaravel.Page {
	options := []filamentlaravel.SelectOption{
		filamentlaravel.NewSelectOption("0", "Zero"), filamentlaravel.NewSelectOption("00", "Double zero"),
		filamentlaravel.NewSelectOption("01", "Leading one"), filamentlaravel.NewSelectOption("1", "One"),
	}
	search := func(*filamentlaravel.Context, string) ([]filamentlaravel.SelectOption, error) { return options, nil }
	label := func(_ *filamentlaravel.Context, value string) (string, bool, error) {
		text, exists := map[string]string{"0": "Zero", "00": "Double zero", "01": "Leading one", "1": "One"}[value]
		return text, exists, nil
	}
	owners := func(key string, order []string) *filamentlaravel.Form {
		schema := []filamentlaravel.Component{
			filamentlaravel.NewTextInput("mode").Default("a").Live(true),
			filamentlaravel.NewTextInput("shared_extra").Default("prefix"),
		}
		for _, owner := range order {
			schema = append(schema, filamentlaravel.NewSection(owner).Key(owner).StatePath("shared").
				Visible(func(context *filamentlaravel.Context) (bool, error) { return context.String("/mode") == owner, nil }).
				Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("value"),
					filamentlaravel.NewRepeater("groups").Schema([]filamentlaravel.Component{
						filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("value")}),
					}),
				}))
		}
		return recordingConformanceForm(key, schema...).FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"mode": "a", "shared_extra": "prefix", "shared": map[string]any{
				"value": "server", "groups": []any{map[string]any{"members": []any{map[string]any{"value": "nested-server"}}}},
			}}, nil
		})
	}
	submissionOwners := func(key string, order []string) *filamentlaravel.Form {
		schema := []filamentlaravel.Component{filamentlaravel.NewTextInput("groups_extra").Default("prefix")}
		for _, owner := range order {
			name := "excluded_value"
			if owner == "kept" {
				name = "value"
			}
			schema = append(schema, filamentlaravel.NewRepeater("groups").Key(owner).Submitted(owner == "kept").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput(name).Rules([]validation.Rule{rule.Min(3)}),
				filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput(name).Rules([]validation.Rule{rule.Min(3)})}),
			}))
		}
		return recordingConformanceForm(key, schema...)
	}
	return filamentlaravel.NewPage("regressions").Schema([]filamentlaravel.Component{
		filamentlaravel.NewForm("partial").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("mode").Default("on").Live(true).RendersOnly([]string{"vault.secret", "vault.rows", "control"}).
				AfterStateUpdated(func(context *filamentlaravel.Context) error {
					context.Set("secret", "changed-secret")
					context.Set("rows.0.secret", "changed-row")
					context.Set("control", "checked")
					return nil
				}),
			filamentlaravel.NewSection("Vault").Key("vault").Hidden(func(context *filamentlaravel.Context) (bool, error) {
				return context.String("mode") != "on", nil
			}).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("secret").Default("server-secret"),
				filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("secret")}),
			}),
			filamentlaravel.NewTextInput("control").Default("control"),
		}).FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"secret": "server-row"}}}, nil
		}),
		owners("owners", []string{"a", "b"}),
		owners("reversed", []string{"b", "a"}),
		recordingConformanceForm("identities",
			filamentlaravel.NewSelect("single").Options(options).Live(true),
			filamentlaravel.NewSelect("multiple").Multiple(true).Options(options),
			filamentlaravel.NewSelect("remote").SearchUsing(search).OptionLabelUsing(label),
			filamentlaravel.NewSelect("remotes").Multiple(true).SearchUsing(search).OptionLabelUsing(label),
		).FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"single": "0", "multiple": []string{"0", "00", "01", "1"}, "remote": "00", "remotes": []string{"0", "00", "01", "1"}}, nil
		}),
		submissionOwners("excluded", []string{"omitted", "kept"}),
		submissionOwners("excluded_reversed", []string{"kept", "omitted"}),
	})
}

func protectedItems(ctx *filamentlaravel.Context) (bool, error) {
	return ctx.Request().Header.Get("X-Record-Items-Protected") == "true", nil
}

// guardedConformanceForm returns a form whose approved field, which place
// hides, decides whether the payout is disabled, and so whether it submits
// the server's value.
func guardedConformanceForm(key string, place func(approved *filamentlaravel.TextInput) filamentlaravel.Component) *filamentlaravel.Form {
	return recordingConformanceForm(key,
		place(filamentlaravel.NewTextInput("approved").SubmittedWhenHidden(true)),
		filamentlaravel.NewTextInput("payout").Disabled(filamentlaravel.State("approved").IsBlank()).SubmittedWhenDisabled(true),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
		return map[string]any{"approved": "", "payout": "safe"}, nil
	})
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

// conformanceValidation returns the form keyed validation, on its own page,
// /admin/validation, whose fields have application rules, attributes and
// messages alongside their built-in checks. It's on its own page since cases
// match the main page's whole schema.
func conformanceValidation() *filamentlaravel.Form {
	return recordingConformanceForm("validation",
		filamentlaravel.NewTextInput("username").
			Required(true).
			MaxLength(20).
			Rules([]validation.Rule{rule.Message(rule.AlphaDash, "Use letters, numbers, dashes or underscores.")}).
			ValidationAttribute("login name"),
		filamentlaravel.NewTextInput("nickname").
			Required(true).
			ValidationAttribute("handle").
			ValidationMessages(map[string]string{"required": "We need your :attribute."}),
		filamentlaravel.NewTextInput("plan"),
		filamentlaravel.NewTextInput("seats").Rules(func(ctx *filamentlaravel.Context) ([]validation.Rule, error) {
			if ctx.Get("plan") == "team" {
				return []validation.Rule{rule.Required}, nil
			}

			return nil, nil
		}),
		filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("email"),
			filamentlaravel.NewTextInput("confirm_email").Rules([]validation.Rule{
				rule.Func(func(_ context.Context, field validation.Field) error {
					if field.Value != field.Other("email").Value {
						return field.Fail("The emails must match.")
					}

					return nil
				}),
			}),
		}),
		filamentlaravel.NewTextInput("code").
			Label("Code").
			Rules([]validation.Rule{rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value == "admin" {
					return field.Fail(":attribute can't be admin.")
				}

				return nil
			})}),
		filamentlaravel.NewTextInput("token").
			Submitted(false).
			Validated(false).
			Rules([]validation.Rule{rule.Min(10)}),
		filamentlaravel.NewTextInput("pin").
			Submitted(false).
			Rules([]validation.Rule{rule.Min(4)}),
		filamentlaravel.NewTextInput("lead").Rules([]validation.Rule{
			rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value != field.Other("members.k1.email").Value {
					return field.Fail("The lead must match the first member.")
				}

				return nil
			}),
		}),
	)
}

// textInputsConformancePage is the page for the text-input cases, whose
// models' datalist follows the manufacturer beside them.
func textInputsConformancePage() *filamentlaravel.Page {
	models := func() *filamentlaravel.TextInput {
		return filamentlaravel.NewTextInput("model").Datalist(func(ctx *filamentlaravel.Context) ([]string, error) {
			switch ctx.String("manufacturer") {
			case "Ford":
				return []string{"Fiesta", "Focus"}, nil
			case "Toyota":
				return []string{"Corolla", "Yaris"}, nil
			default:
				return nil, nil
			}
		})
	}

	return filamentlaravel.NewPage("text-inputs").Schema([]filamentlaravel.Component{
		recordingConformanceForm("suggestions",
			filamentlaravel.NewTextInput("manufacturer").Datalist([]string{"BMW", "Ford", "Toyota"}).Live(true),
			models(),
			filamentlaravel.NewTextInput("notes"),
		),
		acceptingConformanceForm("vehicles",
			filamentlaravel.NewRepeater("cars").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("manufacturer").Live(true),
				models(),
			}),
		),
	})
}

// repeaterOperationsConformancePage is the page for repeaters whose
// operations are restricted, decided for each item, or insert between items.
func repeaterOperationsConformancePage() *filamentlaravel.Page {
	rows := func(names ...string) func(*filamentlaravel.Context) (any, error) {
		return func(*filamentlaravel.Context) (any, error) {
			items := make([]any, 0, len(names))
			for _, name := range names {
				items = append(items, map[string]any{"name": name})
			}

			return map[string]any{"rows": items}, nil
		}
	}
	name := func() []filamentlaravel.Component {
		return []filamentlaravel.Component{filamentlaravel.NewTextInput("name")}
	}

	return filamentlaravel.NewPage("repeater-operations").Schema([]filamentlaravel.Component{
		acceptingConformanceForm("defaults", filamentlaravel.NewRepeater("rows").Schema(name())).
			FillUsing(rows("Ada")),
		recordingConformanceForm("fixed",
			filamentlaravel.NewRepeater("rows").
				Addable(false).
				Deletable(false).
				Duplicable(false).
				Reorderable(false).
				AddAlignment(filamentlaravel.AlignmentEnd).
				Schema(name()),
		).FillUsing(rows("Ada", "Grace")),
		acceptingConformanceForm("per_item",
			filamentlaravel.NewTextInput("mode"),
			filamentlaravel.NewRepeater("rows").
				Addable(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("mode") != "closed", nil }).
				Deletable(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("status") != "locked", nil }).
				Duplicable(filamentlaravel.State("status").IsNot("locked")).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("status")}),
		).FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"status": "open"}, map[string]any{"status": "locked"}}}, nil
		}),
		acceptingConformanceForm("between",
			filamentlaravel.NewRepeater("rows").
				AddBetween(true).
				AddBetweenLabel("Add a row here").
				MaxItems(4).
				AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("touched", "yes")

					return nil
				}).
				Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name").Default("New")}),
			filamentlaravel.NewTextInput("touched"),
		).FillUsing(rows("A", "B", "C")),
	})
}

// recordingConformanceForm returns a form whose submit handler keeps the
// values it receives, and whose last component, a text keyed received, lists
// them: each by its path, sorted, with its JSON value.
func recordingConformanceForm(key string, components ...filamentlaravel.Component) *filamentlaravel.Form {
	var (
		lock     sync.Mutex
		received map[string]any
	)

	listed := filamentlaravel.NewText("").Key("received").Content(func(*filamentlaravel.Context) (string, error) {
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

	return filamentlaravel.NewForm(key).
		SubmitUsing(func(_ *filamentlaravel.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			received = values

			return nil
		}).
		Schema(append(components, listed))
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
	filamentlaravel.ComponentBase[*conformanceTool]
}

func newConformanceTool(key string) *conformanceTool {
	tool := &conformanceTool{}
	tool.ComponentBase = filamentlaravel.NewComponentBase(tool)

	return tool.Key(key)
}

func (*conformanceTool) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: "tool", Props: map[string]any{}}
}

func (*conformanceTool) Methods() map[string]filamentlaravel.Method {
	return map[string]filamentlaravel.Method{
		"peek": filamentlaravel.NewMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			name := ctx.Get("name")
			ctx.Set("name", "Changed")

			return name, nil
		}),
		"fill": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
			ctx.Set("name", "Filled")

			return nil, nil
		}),
	}
}

// conformanceSelects returns selects with fixed, callback, and expression messages.
func conformanceSelects() *filamentlaravel.Page {
	portuguese := func() filamentlaravel.Expression[bool] { return filamentlaravel.State("mode").Is("pt") }
	plural := func(one, other string) map[string]string { return map[string]string{"one": one, "other": other} }

	return filamentlaravel.NewPage("selects").Schema([]filamentlaravel.Component{acceptingConformanceForm("messages",
		filamentlaravel.NewTextInput("mode"),
		filamentlaravel.NewSelect("plain").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("a", "A")}),
		filamentlaravel.NewSelect("worded").
			Clearable(false).
			NoOptionsMessage("No statuses yet.").
			NoSearchResultsMessage("No matching statuses.").
			SearchPrompt("Type a status.").
			SearchingMessage("Looking for statuses…").
			SearchFailedMessage("The statuses didn't load.").
			SearchResultsMessage(plural(":count status", ":count statuses")).
			SearchPlaceholder("Find a status").
			SearchLabel("Find :label").
			RemoveOptionLabel("Drop :label").
			ClearLabel("Empty :label"),
		filamentlaravel.NewSelect("computed").
			Clearable(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("mode") != "pt", nil }).
			NoOptionsMessage(func(ctx *filamentlaravel.Context) (string, error) {
				if ctx.String("mode") == "pt" {
					return "Sem opções.", nil
				}

				return "No options.", nil
			}).
			SearchResultsMessage(func(ctx *filamentlaravel.Context) (map[string]string, error) {
				if ctx.String("mode") == "pt" {
					return plural(":count resultado", ":count resultados"), nil
				}

				return plural(":count result", ":count results"), nil
			}),
		filamentlaravel.NewSelect("following").
			Clearable(portuguese()).
			NoSearchResultsMessage(filamentlaravel.When(portuguese(), "Nenhuma opção.", "")).
			SearchResultsMessage(filamentlaravel.When(portuguese(), plural(":count resultado", ":count resultados"), map[string]string{})),
	)})
}

// conformanceCombinations returns the page whose forms cover combinations of
// settings, one form for each case file in an area that names it, kept apart
// from the conformance page so its cases don't shift that page's indexes.
func conformanceCombinations() *filamentlaravel.Page {
	return filamentlaravel.NewPage("combinations").Title("Combinations").Schema([]filamentlaravel.Component{
		conformanceValues(), conformanceChecks(), conformanceShapes(), conformanceBranches(),
		conformancePaths(), conformanceContainers(), conformanceDefaults(), conformanceNestedSubmission(),
		conformanceLiveness(), conformanceEverything(), conformanceChoices(), conformanceCustoms(),
		conformanceBubbling(),
	})
}

// acceptingConformanceForm returns a form that accepts every submission.
func acceptingConformanceForm(key string, components ...filamentlaravel.Component) *filamentlaravel.Form {
	return filamentlaravel.NewForm(key).
		SubmitUsing(func(*filamentlaravel.Context, map[string]any) error { return nil }).
		Schema(components)
}

// conformanceLog returns a hook that appends name to the form's log.
func conformanceLog(name string) func(*filamentlaravel.Context) error {
	return func(ctx *filamentlaravel.Context) error {
		ctx.Set("/log", ctx.String("/log")+name+" ")

		return nil
	}
}

func conformanceHidden(*filamentlaravel.Context) (bool, error) { return true, nil }

// conformanceBag is a field that holds any JSON value, unchanged.
type conformanceBag struct {
	filamentlaravel.FieldBase[*conformanceBag]
}

var _ filamentlaravel.Field = (*conformanceBag)(nil)

func newConformanceBag(name string) *conformanceBag {
	bag := &conformanceBag{}
	bag.FieldBase = filamentlaravel.NewFieldBase(bag, "bag", name)

	return bag
}

func (*conformanceBag) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

// conformanceStars is a field that holds a whole number of stars, from 1 to
// 5.
type conformanceStars struct {
	filamentlaravel.FieldBase[*conformanceStars]
}

var _ filamentlaravel.Field = (*conformanceStars)(nil)

func newConformanceStars(name string) *conformanceStars {
	stars := &conformanceStars{}
	stars.FieldBase = filamentlaravel.NewFieldBase(stars, "stars", name)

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

func (*conformanceStars) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{"most": 5}, nil
}

func (*conformanceStars) BrowserState(_ *filamentlaravel.Context, value any) (any, error) {
	if number, ok := conformanceWhole(value); ok {
		return number, nil
	}

	return value, nil
}

func (*conformanceStars) SubmittedState(_ *filamentlaravel.Context, value any) (any, error) {
	if number, ok := conformanceWhole(value); ok {
		return number, nil
	}

	return nil, nil
}

func (*conformanceStars) ValidateState(_ *filamentlaravel.Context, value any, field filamentlaravel.ResolvedField) (string, error) {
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
	filamentlaravel.FieldBase[*conformanceChecklist]

	schema []filamentlaravel.Component
}

var _ filamentlaravel.Field = (*conformanceChecklist)(nil)

func newConformanceChecklist(name string, schema ...filamentlaravel.Component) *conformanceChecklist {
	checklist := &conformanceChecklist{schema: schema}
	checklist.FieldBase = filamentlaravel.NewFieldBase(checklist, "checklist", name)

	return checklist
}

func (*conformanceChecklist) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *conformanceChecklist) ItemSchema() []filamentlaravel.Component { return c.schema }

func (*conformanceChecklist) ItemProps(ctx *filamentlaravel.Context) (map[string]any, error) {
	return map[string]any{"done": ctx.String("entry") == "done"}, nil
}

// conformanceNode is a custom component of the frontend type kind, without
// props, with methods.
type conformanceNode struct {
	filamentlaravel.ComponentBase[*conformanceNode]

	kind    string
	methods map[string]filamentlaravel.Method
}

func newConformanceNode(kind, key string, methods map[string]filamentlaravel.Method) *conformanceNode {
	node := &conformanceNode{kind: kind, methods: methods}
	node.ComponentBase = filamentlaravel.NewComponentBase(node)

	return node.Key(key)
}

func (n *conformanceNode) Node() filamentlaravel.Node {
	return filamentlaravel.Node{Type: n.kind, Props: map[string]any{}}
}

func (n *conformanceNode) Methods() map[string]filamentlaravel.Method { return n.methods }

// conformanceValues returns a form of values of every type filled into
// fields of each type.
func conformanceValues() *filamentlaravel.Form {
	options := func(pairs ...string) []filamentlaravel.SelectOption {
		var options []filamentlaravel.SelectOption
		for index := 0; index < len(pairs); index += 2 {
			options = append(options, filamentlaravel.NewSelectOption(pairs[index], pairs[index+1]))
		}

		return options
	}

	return recordingConformanceForm("values",
		filamentlaravel.NewSelect("empty_select").Options(options("a", "A")),
		filamentlaravel.NewSelect("null_select").Options(options("a", "A")),
		filamentlaravel.NewTextInput("empty_text"),
		filamentlaravel.NewTextInput("null_text"),
		filamentlaravel.NewTextInput("zero"),
		filamentlaravel.NewTextInput("negative"),
		filamentlaravel.NewTextInput("fraction"),
		filamentlaravel.NewTextInput("whole"),
		filamentlaravel.NewTextInput("digits"),
		filamentlaravel.NewSelect("yes").Options(options("true", "Yes", "false", "No")),
		filamentlaravel.NewTextInput("flag"),
		filamentlaravel.NewSelect("repeated").Multiple(true).Options(options("1", "One", "2", "Two")),
		filamentlaravel.NewSelect("nothing").Multiple(true).Options(options("1", "One")),
		filamentlaravel.NewSelect("one").Multiple(true).Options(options("x", "X")),
		filamentlaravel.NewSelect("many").Options(options("a", "A", "b", "B")),
		newConformanceBag("bag"),
		filamentlaravel.NewRepeater("odd").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("label")}),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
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
func conformanceChecks() *filamentlaravel.Form {
	return acceptingConformanceForm("checks",
		filamentlaravel.NewTextInput("text"),
		filamentlaravel.NewSelect("pick").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", "One")}),
		filamentlaravel.NewSelect("picks").Multiple(true).Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", "One")}),
		filamentlaravel.NewTextInput("short").MaxLength(3),
		filamentlaravel.NewTextInput("needed").Required(true),
	)
}

// conformanceShapes returns a form with a hook that sets values of every
// shape, and hooks inside a repeater's items that set values relative to the
// item, or replace the repeater around them.
func conformanceShapes() *filamentlaravel.Form {
	only := []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("a", "A")}

	return recordingConformanceForm("shapes",
		filamentlaravel.NewTextInput("trigger").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
			ctx.Set("count", 5)
			ctx.Set("tags", []any{"a"})
			ctx.Set("cleared", nil)
			ctx.Set("listed", []any{map[string]any{"name": "x"}})
			ctx.Set("keyed", map[string]any{"k": map[string]any{"name": "y"}})
			ctx.Set("secret", "set")
			ctx.Set("locked", "set")

			return nil
		}),
		filamentlaravel.NewTextInput("count"),
		filamentlaravel.NewSelect("tags").Multiple(true).Options(only),
		filamentlaravel.NewSelect("cleared").Multiple(true).Options(only),
		filamentlaravel.NewRepeater("listed").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
		filamentlaravel.NewRepeater("keyed").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
		filamentlaravel.NewTextInput("secret").Hidden(conformanceHidden),
		filamentlaravel.NewTextInput("locked").Disabled(true),
		filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("qty").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.Set("meta.note", ctx.String("qty")+" ordered")

				return nil
			}),
			filamentlaravel.NewSection("Meta").StatePath("meta").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("note")}),
		}),
		filamentlaravel.NewRepeater("list").AfterStateUpdated(conformanceLog("list")).Schema([]filamentlaravel.Component{
			filamentlaravel.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("clear").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("../../list", []any{})

					return nil
				}),
				filamentlaravel.NewTextInput("replace").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("../../list", []any{map[string]any{"clear": "new", "replace": "new"}})

					return nil
				}),
			}),
		}),
		filamentlaravel.NewTextInput("log"),
	)
}

// conformanceBranches returns a form with Schema on a section with a
// state path inside a repeater's items, and on a keyed section inside a
// section with a state path.
func conformanceBranches() *filamentlaravel.Form {
	return acceptingConformanceForm("branches",
		filamentlaravel.NewRepeater("items").Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("kind").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("person", "Person"), filamentlaravel.NewSelectOption("company", "Company")}).Live(true),
			filamentlaravel.NewTextInput("summary"),
			filamentlaravel.NewSection("Details").Key("details").StatePath("details").
				AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("summary", "Details changed")

					return nil
				}).
				Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
					if ctx.String("kind") == "company" {
						return []filamentlaravel.Component{filamentlaravel.NewTextInput("company").Default("Acme")}, nil
					}

					return []filamentlaravel.Component{filamentlaravel.NewTextInput("person").Default("Ada").HelperText(func(ctx *filamentlaravel.Context) (string, error) {
						return "Named " + ctx.String("person"), nil
					})}, nil
				}),
		}),
		filamentlaravel.NewSection("Profile").StatePath("profile").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("mode").Live(true),
			filamentlaravel.NewSection("Extra").Key("extra").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
				if ctx.String("mode") == "long" {
					return []filamentlaravel.Component{filamentlaravel.NewTextInput("bio").Default("A long bio")}, nil
				}

				return []filamentlaravel.Component{filamentlaravel.NewTextInput("tagline").Default("Short")}, nil
			}),
		}),
	)
}

// conformancePaths returns a form of live fields that render keys relative
// to keyed sections and repeater items, a field whose key isn't its name,
// and components that a callback gives one key.
func conformancePaths() *filamentlaravel.Form {
	return acceptingConformanceForm("paths",
		filamentlaravel.NewTextInput("title").Live(true),
		filamentlaravel.NewTextInput("dup"),
		filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("note"),
			filamentlaravel.NewSection("Box").Key("box").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("a").Live(true).RendersOnly([]string{"../note", "/title"}),
			}),
			filamentlaravel.NewSection("Meta").StatePath("meta").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("b").Live(true).RendersOnly([]string{"note"}),
			}),
		}),
		filamentlaravel.NewSelect("owner").Key("finder").Live(true).RendersOnlyItself(true).
			SearchUsing(func(ctx *filamentlaravel.Context, search string) ([]filamentlaravel.SelectOption, error) {
				return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", search+" for "+ctx.String("title"))}, nil
			}).
			OptionLabelUsing(func(_ *filamentlaravel.Context, value string) (string, bool, error) {
				return "Owner " + value, true, nil
			}),
		filamentlaravel.NewSection("Twins").Schema(func(ctx *filamentlaravel.Context) ([]filamentlaravel.Component, error) {
			if ctx.String("dup") == "yes" {
				return []filamentlaravel.Component{filamentlaravel.NewTextInput("twin"), filamentlaravel.NewTextInput("twin")}, nil
			}

			return []filamentlaravel.Component{filamentlaravel.NewTextInput("twin")}, nil
		}),
	)
}

// conformanceContainers returns a form of repeaters inside keyed sections
// with state paths, inside items with sections and repeaters of their own,
// and inside disabled and hidden sections, and a custom component inside an
// item.
func conformanceContainers() *filamentlaravel.Form {
	return acceptingConformanceForm("containers",
		filamentlaravel.NewSection("Team").Key("team").StatePath("team").Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("members").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}),
		}),
		filamentlaravel.NewRepeater("groups").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("title"),
			filamentlaravel.NewSection("Info").StatePath("info").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("note")}),
			filamentlaravel.NewRepeater("subs").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("x")}),
			newConformanceNode("filler", "filler", map[string]filamentlaravel.Method{
				"fill": filamentlaravel.NewWriteMethod(func(ctx *filamentlaravel.Context, _ struct{}) (any, error) {
					ctx.Set("title", "Filled")
					ctx.Set("info.note", "Noted")

					return nil, nil
				}),
			}),
		}),
		filamentlaravel.NewSection("Frozen").Key("frozen").Disabled(true).Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("frozen_list").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("x")}),
		}),
		filamentlaravel.NewSection("Gone").Key("gone").Hidden(true).Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("gone_list").Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("x")}),
		}),
	)
}

// conformanceDefaults returns a form of defaults that read the fields beside
// them in a repeater's item, in a disabled field and in a field that a
// callback hides, and a select's default with a fill of null or none.
func conformanceDefaults() *filamentlaravel.Form {
	only := []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("a", "A")}

	return acceptingConformanceForm("defaults",
		filamentlaravel.NewSelect("picked").Options(only).Default("a"),
		filamentlaravel.NewSelect("unpicked").Options(only).Default("a"),
		filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("base").Default("b"),
			filamentlaravel.NewTextInput("derived").Default(func(ctx *filamentlaravel.Context) (string, error) {
				return ctx.String("base") + "!", nil
			}),
			filamentlaravel.NewSection("Meta").StatePath("meta").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("inner").Default(func(ctx *filamentlaravel.Context) (string, error) {
					return ctx.String("../base") + "?", nil
				}),
			}),
			filamentlaravel.NewTextInput("locked").Disabled(true).Default("L"),
			filamentlaravel.NewTextInput("secret").Hidden(conformanceHidden).Default("S"),
		}),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
		return map[string]any{"picked": nil, "rows": []any{map[string]any{"base": "x"}}}, nil
	})
}

// conformanceNestedSubmission returns a form of fields inside a repeater's items
// that leave or change what they submit.
func conformanceNestedSubmission() *filamentlaravel.Form {
	return recordingConformanceForm("nested_submission",
		filamentlaravel.NewTextInput("show"),
		filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("code"),
			filamentlaravel.NewTextInput("name").SubmitUsing(func(ctx *filamentlaravel.Context, value any) (any, error) {
				text, _ := value.(string)

				return text + "/" + ctx.String("code"), nil
			}),
			filamentlaravel.NewSection("Meta").StatePath("meta").Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("note").Submitted(false),
				filamentlaravel.NewTextInput("kept"),
			}),
			filamentlaravel.NewRepeater("drafts").Submitted(false).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("d")}),
			filamentlaravel.NewTextInput("locked").Disabled(true).
				SubmittedWhenDisabled(func(ctx *filamentlaravel.Context) (bool, error) { return ctx.String("code") == "keep", nil }).
				SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
					text, _ := value.(string)

					return strings.ToUpper(text), nil
				}),
		}),
		filamentlaravel.NewRepeater("extras").Hidden(filamentlaravel.State("show").IsBlank()).SubmittedWhenHidden(true).
			Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("e")}),
		filamentlaravel.NewRepeater("tags").
			SubmitUsing(func(_ *filamentlaravel.Context, value any) (any, error) {
				if items, ok := value.([]any); ok {
					return fmt.Sprintf("%d items", len(items)), nil
				}

				return "not a list: " + encode(value), nil
			}).
			Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("t")}),
	).FillUsing(func(*filamentlaravel.Context) (any, error) {
		return map[string]any{"rows": []any{
			map[string]any{"code": "keep", "locked": "first"},
			map[string]any{"code": "drop", "locked": "second"},
		}}, nil
	})
}

// conformanceLiveness returns a form of live fields that are disabled or
// hidden in each way, and the forms of Live.
func conformanceLiveness() *filamentlaravel.Form {
	note := func(name string) func(*filamentlaravel.Context) error {
		return func(ctx *filamentlaravel.Context) error {
			ctx.Set("log", name)

			return nil
		}
	}

	return acceptingConformanceForm("liveness",
		filamentlaravel.NewTextInput("lock"),
		filamentlaravel.NewTextInput("hide"),
		filamentlaravel.NewTextInput("log"),
		filamentlaravel.NewTextInput("fixed_off").Live(true).Disabled(true),
		filamentlaravel.NewTextInput("expr_off").Live(true).Disabled(filamentlaravel.State("lock").IsFilled()),
		filamentlaravel.NewTextInput("called").Live(func(*filamentlaravel.Context) (*filamentlaravel.Live, error) {
			return &filamentlaravel.Live{OnBlur: true}, nil
		}),
		filamentlaravel.NewTextInput("both").LiveOnBlur().LiveDebounce(500*time.Millisecond),
		filamentlaravel.NewTextInput("zero").LiveDebounce(0),
		filamentlaravel.NewTextInput("shown").Live(true).Hidden(filamentlaravel.State("hide").IsFilled()).AfterStateUpdated(note("shown")),
		filamentlaravel.NewTextInput("concealed").Live(true).Hidden(conformanceHidden).AfterStateUpdated(note("concealed")),
		filamentlaravel.NewSection("Locks").Key("locks").Disabled(filamentlaravel.State("lock").IsFilled()).Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("inside").Live(true),
		}),
	)
}

// conformanceEverything returns a form of every setting that takes an
// expression, following mode.
func conformanceEverything() *filamentlaravel.Form {
	on := func() filamentlaravel.Expression[bool] { return filamentlaravel.State("mode").Is("on") }

	return recordingConformanceForm("everything",
		filamentlaravel.NewTextInput("mode"),
		filamentlaravel.NewTextInput("text").
			HelperText(filamentlaravel.When(on(), "Help on", "Help off")).
			Placeholder(filamentlaravel.When(on(), "Place on", "")).
			Prefix(filamentlaravel.When(on(), "pre", "")).
			Suffix(filamentlaravel.When(on(), "suf", "")).
			MaxLength(filamentlaravel.When(on(), 2, 0)).
			Datalist(filamentlaravel.When(on(), []string{"On"}, []string{"Off"})).
			Revealable(filamentlaravel.When(on(), true, false)),
		filamentlaravel.NewSelect("pick").Options(filamentlaravel.When(on(),
			[]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("on", "On")},
			[]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("off", "Off")},
		)),
		filamentlaravel.NewSelect("flex").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("a", "A")}).
			Multiple(filamentlaravel.When(on(), true, false)).
			Searchable(filamentlaravel.When(on(), true, false)),
		filamentlaravel.NewRepeater("rows").AddLabel(filamentlaravel.When(on(), "Add row", "")).Schema([]filamentlaravel.Component{
			filamentlaravel.NewText("").Content(filamentlaravel.When(filamentlaravel.State("../../mode").Is("on"), "Row on", "Row off")),
		}),
		filamentlaravel.NewSection("Head").Key("head").
			Heading(filamentlaravel.When(on(), "On", "Off")).
			Description(filamentlaravel.When(on(), "Described", "")),
		filamentlaravel.NewTextInput("quiet").Submitted(on()),
		filamentlaravel.NewTextInput("ghost").Hidden(on()).SubmittedWhenHidden(on()),
		filamentlaravel.NewTextInput("own").Live(true).RendersOnlyItself(on()),
		filamentlaravel.NewTextInput("seen").Visible(on()).Required(true),
	)
}

// conformanceChoices returns a form of selects whose options follow a live
// field in a repeater's item, change with the state, or repeat a value, and
// selects that search the server.
func conformanceChoices() *filamentlaravel.Form {
	var labels atomic.Int64

	return acceptingConformanceForm("choices",
		filamentlaravel.NewTextInput("tier"),
		filamentlaravel.NewSelect("plan").Options(func(ctx *filamentlaravel.Context) ([]filamentlaravel.SelectOption, error) {
			return []filamentlaravel.SelectOption{
				filamentlaravel.NewSelectOption("free", "Free"),
				{Value: "pro", Label: "Pro", Disabled: ctx.String("tier") == "basic"},
			}, nil
		}),
		filamentlaravel.NewSelect("dup").Options([]filamentlaravel.SelectOption{
			{Value: "a", Label: "First", Disabled: true},
			filamentlaravel.NewSelectOption("a", "Second"),
			filamentlaravel.NewSelectOption("a", "Third"),
		}),
		filamentlaravel.NewRepeater("orders").Schema([]filamentlaravel.Component{
			filamentlaravel.NewSelect("country").Options([]filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("fr", "France"), filamentlaravel.NewSelectOption("gb", "United Kingdom")}).Live(true),
			filamentlaravel.NewSelect("city").Options(func(ctx *filamentlaravel.Context) ([]filamentlaravel.SelectOption, error) {
				switch ctx.String("country") {
				case "fr":
					return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("paris", "Paris")}, nil
				case "gb":
					return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("london", "London")}, nil
				}

				return []filamentlaravel.SelectOption{}, nil
			}),
			filamentlaravel.NewSelect("owner").
				SearchUsing(func(ctx *filamentlaravel.Context, search string) ([]filamentlaravel.SelectOption, error) {
					return []filamentlaravel.SelectOption{filamentlaravel.NewSelectOption("1", search+" in "+cmp.Or(ctx.String("country"), "-"))}, nil
				}).
				OptionLabelUsing(func(_ *filamentlaravel.Context, value string) (string, bool, error) {
					return "Owner " + value, true, nil
				}),
		}),
		filamentlaravel.NewSelect("people").Multiple(true).
			SearchUsing(func(*filamentlaravel.Context, string) ([]filamentlaravel.SelectOption, error) {
				return []filamentlaravel.SelectOption{}, nil
			}).
			OptionLabelUsing(func(_ *filamentlaravel.Context, value string) (string, bool, error) {
				return fmt.Sprintf("Person %s, call %d", value, labels.Add(1)), true, nil
			}),
		filamentlaravel.NewText("").Key("labels").Content(func(*filamentlaravel.Context) (string, error) {
			return fmt.Sprintf("%d labels", labels.Load()), nil
		}),
	)
}

// conformanceCustoms returns a form of custom fields, a custom field with
// items, and custom components with a key, a state path, components from
// Schema, and hidden by a callback.
func conformanceCustoms() *filamentlaravel.Form {
	return recordingConformanceForm("customs",
		newConformanceStars("score").Required(true).Label("Score").LiveOnBlur().
			AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
				ctx.Set("summary", encode(ctx.Old)+" to "+encode(ctx.Get("score")))

				return nil
			}),
		filamentlaravel.NewTextInput("summary"),
		newConformanceChecklist("checks", filamentlaravel.NewTextInput("entry")).MaxItems(2),
		filamentlaravel.NewRepeater("rows").Schema([]filamentlaravel.Component{newConformanceBag("bag")}),
		newConformanceNode("card", "card", nil).StatePath("card").
			Schema(func(*filamentlaravel.Context) ([]filamentlaravel.Component, error) {
				return []filamentlaravel.Component{filamentlaravel.NewTextInput("title").Default("Untitled")}, nil
			}),
		newConformanceNode("cloak", "cloak", map[string]filamentlaravel.Method{
			"ping": filamentlaravel.NewMethod(func(*filamentlaravel.Context, struct{}) (string, error) { return "pong", nil }),
		}).Hidden(conformanceHidden),
	)
}

// conformanceBubbling returns a form of hooks around fields, inside a
// repeater's items and around a repeater in a custom component, each of
// which appends its name to log.
func conformanceBubbling() *filamentlaravel.Form {
	return acceptingConformanceForm("bubbling",
		filamentlaravel.NewTextInput("log"),
		filamentlaravel.NewSection("Outer").AfterStateUpdated(conformanceLog("outer")).Schema([]filamentlaravel.Component{
			filamentlaravel.NewSection("Inner").AfterStateUpdated(conformanceLog("inner")).Schema([]filamentlaravel.Component{
				filamentlaravel.NewTextInput("a").AfterStateUpdated(conformanceLog("a")),
				filamentlaravel.NewTextInput("b").AfterStateUpdated(conformanceLog("b")),
			}),
			filamentlaravel.NewRepeater("rows").AfterStateUpdated(conformanceLog("rows")).Schema([]filamentlaravel.Component{
				filamentlaravel.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema([]filamentlaravel.Component{
					filamentlaravel.NewTextInput("x").AfterStateUpdated(conformanceLog("x")),
				}),
			}),
		}),
		newConformanceNode("wrap", "wrap", nil).AfterStateUpdated(conformanceLog("wrap")).Schema([]filamentlaravel.Component{
			filamentlaravel.NewRepeater("list").AfterStateUpdated(conformanceLog("list")).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("y")}),
		}),
	)
}

// TestEveryConformanceCasePasses runs the shared cases in conformance/cases,
// which Laravel Rust runs too.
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
		if method, _ := request["method"].(string); method == http.MethodPost {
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
