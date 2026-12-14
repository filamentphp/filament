package filament_test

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
	"strconv"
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

	"github.com/filamentphp/filament-laravel-go"
)

// conformanceFixture returns the fixture panel, which
// laravel-rust/filament/tests/conformance.rs builds the same way. Its form fills with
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
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			lock.Lock()
			defer lock.Unlock()

			submitted = values

			return nil
		}).
		Schema([]filament.Component{
			filament.NewSection("Profile").Description("Who you are").
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return nil, errors.New("the replaced schema callback ran")
				}).Schema([]filament.Component{
				filament.NewTextInput("name").Required(true).MaxLength(10).Placeholder("Your name"),
				filament.NewTextInput("email").Email(),
			}),
			filament.NewSelect("country").Required(true).Options([]filament.SelectOption{
				filament.NewSelectOption("fr", "France"),
				filament.NewSelectOption("us", "United States"),
				{Value: "de", Label: "Germany", Disabled: true},
			}),
			filament.NewSelect("tags").Multiple(true).Options([]filament.SelectOption{filament.NewSelectOption("a", "A"), filament.NewSelectOption("b", "B")}),
			filament.NewSelect("owner").
				SearchOptionsUsing(func(ctx *filament.Context, search string) ([]filament.SelectOption, error) {
					country := cmp.Or(ctx.State.String("country"), "-")

					return []filament.SelectOption{filament.NewSelectOption("1", search+" in "+country)}, nil
				}).
				ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
					options := make([]filament.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, filament.NewSelectOption(value, "User "+value))
					}

					return options, nil
				}),
			filament.NewSelect("reviewers").Multiple(true).
				SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{}, nil
				}).
				ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
					options := make([]filament.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, filament.NewSelectOption(value, "User "+value))
					}

					return options, nil
				}),
			filament.NewSelect("secret").Hidden(true).
				SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{filament.NewSelectOption("1", "One")}, nil
				}).
				ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
					options := make([]filament.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, filament.NewSelectOption(value, value))
					}

					return options, nil
				}),
			filament.NewTextInput("city").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("summary", "Lives in "+ctx.State.String("city"))

				return nil
			}),
			filament.NewTextInput("summary"),
			filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name").Required(true)}),
			filament.NewSection("Locked").Key("locked").Disabled(true).Schema([]filament.Component{
				filament.NewRepeater("archived").Schema([]filament.Component{filament.NewTextInput("name")}),
			}),
		})

	// Edge cases of fields, kept out of form so its cases don't depend on them.
	edges := filament.NewForm("edges").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewRepeater("bare").AddActionLabel(""),
			filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")}),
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
		})

	// Settings that expressions work out from the form's state, in the browser
	// and on the server.
	expressions := filament.NewForm("expressions").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewSelect("contact_by").Options([]filament.SelectOption{filament.NewSelectOption("email", "Email"), filament.NewSelectOption("phone", "Phone")}),
			filament.NewTextInput("contact").
				Label(filament.When(filament.State("contact_by").Is("phone"), "Phone number", "Email address")).
				InputType(filament.Switch(filament.State("contact_by"), filament.InputTypeEmail, filament.Case("phone", filament.InputTypeTel))).
				Required(filament.State("contact_by").IsFilled()),
			filament.NewTextInput("company"),
			filament.NewSection("Company").Key("company_details").
				Visible(filament.State("company").IsFilled()).
				Schema([]filament.Component{filament.NewTextInput("vat").Required(true)}),
			filament.NewTextInput("age"),
			filament.NewTextInput("guardian").Hidden(filament.State("age").IsGreaterThan(17)).Required(true),
			filament.NewRepeater("rows").Schema([]filament.Component{
				filament.NewTextInput("qty"),
				filament.NewTextInput("note").Visible(filament.State("qty").IsGreaterThan(0)).Required(true),
			}),
			filament.NewTextInput("lock"),
			filament.NewSection("Locks").Key("locks").
				Disabled(filament.State("lock").Is("yes")).
				Schema([]filament.Component{filament.NewTextInput("locked_name").Required(true)}),
			filament.NewTextInput("probe"),
			filament.NewText("").Content(filament.When(filament.State("probe").IsIn("a", "b"), "in", "out")),
			filament.NewText("").Content(filament.When(filament.State("probe").Is(1), "one", "not one")),
			filament.NewText("").Content(filament.When(filament.Any(
				filament.State("probe").IsLessThan(-1.5),
				filament.All(filament.State("probe").IsFilled(), filament.State("probe").Is(filament.State("company"))),
			), "yes", "no")),
			filament.NewText("").Content(filament.When(filament.State("rows").IsIn("k1"), "has k1", "no k1")),
			filament.NewText("").Content(filament.When(filament.State("probe").IsFilled(), "filled", "blank")),
		})

	// Live fields that render only some components, and one that renders the
	// whole form.
	partial := filament.NewForm("partial").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewTextInput("country").Live(true).RendersOnly([]string{"city"}),
			filament.NewTextInput("region").Live(true).RendersOnlyItself(true),
			filament.NewTextInput("city"),
			filament.NewTextInput("name").Live(true),
		})

	// A section whose fields follow the type.
	dynamic := recordingConformanceForm("dynamic",
		filament.NewSelect("type").Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).Live(true),
		filament.NewSection("Details").Key("details").
			Schema([]filament.Component{filament.NewTextInput("duplicate"), filament.NewTextInput("duplicate")}).
			Schema(func(ctx *filament.Context) ([]filament.Component, error) {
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
			Schema([]filament.Component{
				filament.NewTextInput("country"),
				filament.NewTextInput("city").Required(true).AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("postcode", strings.Join([]string{ctx.String("city"), ctx.String("country"), ctx.String("../country"), ctx.String("/country")}, " "))

					return nil
				}),
				filament.NewTextInput("postcode"),
			}),
		filament.NewTextInput("summary"),
	)

	// Fields that choose whether, and what, they submit.
	submission := recordingConformanceForm("submission",
		filament.NewTextInput("password").Required(true).Submitted(false),
		filament.NewTextInput("token").Hidden(filament.Value(true).IsTrue()).SubmittedWhenHidden(true),
		filament.NewTextInput("pin").Hidden(true).SubmittedWhenHidden(true),
		filament.NewTextInput("plan").Disabled(true).SubmittedWhenDisabled(true),
		filament.NewTextInput("email").SubmitUsing(func(_ *filament.Context, value any) (any, error) {
			if text, ok := value.(string); ok {
				return strings.ToLower(text), nil
			}

			return value, nil
		}),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "free", "pin": "1234"}, nil })

	// Repeaters that hold at most 2 items, and 4 together.
	limits := filament.NewForm("limits").ItemLimit(4).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewRepeater("members").ItemLimit(2).Schema([]filament.Component{filament.NewTextInput("name")}),
			filament.NewRepeater("notes").Schema([]filament.Component{filament.NewTextInput("text")}),
		})

	custom := filament.NewForm("custom").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewTextInput("name"),
			newConformanceTool("tool"),
			newConformanceTool("locked_tool").Disabled(true),
			newConformanceTool("hidden_tool").Hidden(true),
		})

	// A form whose submit handler rejects every name.
	rejecting := filament.NewForm("rejecting").
		SubmitUsing(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", "The name is taken.")

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filament.Component{filament.NewTextInput("name")})

	fillLifecycleValue := func(_ *filament.Context, value any) (any, error) {
		text, _ := value.(string)

		return "filled:" + strings.ToLower(strings.TrimSpace(text)), nil
	}
	submitLifecycleValue := func(_ *filament.Context, value any) (any, error) {
		return "sent:" + value.(string), nil
	}
	lifecycle := filament.NewForm("lifecycle").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"name": "  Harbor  "}, nil
		}).
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
			var invalid validation.Errors
			invalid.Add("name", values["name"].(string))
			invalid.Add("fallback", values["fallback"].(string))
			invalid.Add("editable", values["editable"].(string))
			invalid.Add("trace", values["trace"].(string))

			return &web.InputError{Fields: invalid}
		}).
		Schema([]filament.Component{
			filament.NewTextInput("name").Default("unused").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
			filament.NewTextInput("fallback").Default("  Default  ").Disabled(true).SubmittedWhenDisabled(true).
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
			filament.NewTextInput("editable").Default("  Editable  ").
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue).
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("trace", fmt.Sprintf("old=%s,value=%s", ctx.Old, ctx.String("editable")))

					return nil
				}),
			filament.NewTextInput("trace").Default("  Trace  ").
				FillUsing(fillLifecycleValue).SubmitUsing(submitLifecycleValue),
		})

	// A form filled with numbers for selects, and a list for a repeater.
	converted := filament.NewForm("converted").
		FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"count": 3, "ids": []any{1, 2}, "members": []any{map[string]any{"name": "Ada"}, map[string]any{"name": "Grace"}}}, nil
		}).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewSelect("count").Options([]filament.SelectOption{filament.NewSelectOption("3", "Three")}),
			filament.NewSelect("ids").Multiple(true).Options([]filament.SelectOption{filament.NewSelectOption("1", "One"), filament.NewSelectOption("2", "Two")}),
			filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")}),
		})

	// A form whose submit handler's type needs a hidden field.
	strict := filament.NewForm("strict").
		SubmitUsing(func(*filament.Context, struct {
			Name   *string `json:"name"`
			Secret string  `json:"secret"`
		},
		) error {
			return nil
		}).
		Schema([]filament.Component{
			filament.NewTextInput("name"),
			filament.NewTextInput("secret").Hidden(true),
		})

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
		filament.NewSection("Locked").Disabled(true).Schema([]filament.Component{
			filament.NewTextInput("inner").SubmittedWhenDisabled(true).AfterStateUpdated(touch("inner")),
		}),
		filament.NewTextInput("touched"),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"locked": "kept", "inner": "kept"}, nil
	})

	lockResolution := recordingConformanceForm("lock_resolution",
		filament.NewTextInput("status").Default("draft").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("status") == "approved", nil }).
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("status", "approved")
				return nil
			}),
		filament.NewTextInput("secret").Default("visible").Hidden(func(ctx *filament.Context) (bool, error) { return ctx.String("secret") == "hidden", nil }),
		filament.NewTextInput("first").Default("off").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("second") == "on", nil }),
		filament.NewTextInput("second").Default("off").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("first") == "on", nil }),
		filament.NewTextInput("plan").Hidden(true),
		filament.NewTextInput("nickname").Disabled(func(ctx *filament.Context) (bool, error) { return ctx.String("plan") != "pro", nil }),
		newConformanceNode("tool", "approver", map[string]filament.Method{
			"approve": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
				ctx.Set("status", "approved")
				return nil, nil
			}),
		}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"plan": "pro", "nickname": "old"}, nil
	})

	// A repeater whose limit a callback works out from the state, which the
	// browser sends.
	plans := filament.NewForm("plans").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewTextInput("plan"),
			filament.NewRepeater("seats").
				ItemLimit(func(ctx *filament.Context) (int, error) {
					if ctx.State.String("plan") == "pro" {
						return 10, nil
					}

					return 2, nil
				}).
				Schema([]filament.Component{filament.NewTextInput("email")}),
		})

	// Texts that compare an amount with numbers.
	amounts := filament.NewForm("amounts").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewTextInput("amount"),
			filament.NewText("").Key("over").Content(filament.When(filament.State("amount").IsGreaterThan(10000), "over", "not over")),
			filament.NewText("").Key("under").Content(filament.When(filament.State("amount").IsLessThan(-10000), "under", "not under")),
		})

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
		filament.NewSection("Hidden").Hidden(true).Schema([]filament.Component{filament.NewTextInput("inner")}),
		filament.NewTextInput("shown").Hidden(filament.Value(true).IsTrue()),
		filament.NewTextInput("locked").Disabled(true),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"fixed": "f", "closure": "c", "inner": "i", "shown": "s", "locked": "l"}, nil
	})

	// A form that holds at most 3 items, in a repeater that holds more by
	// itself.
	crowded := filament.NewForm("crowded").ItemLimit(3).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")})})

	// A repeater whose items' field has a hook, and a text that counts the
	// times it ran.
	var runs atomic.Int64

	busy := filament.NewForm("busy").
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema([]filament.Component{
			filament.NewRepeater("entries").ItemLimit(200).Schema([]filament.Component{
				filament.NewTextInput("text").AfterStateUpdated(func(*filament.Context) error {
					runs.Add(1)

					return nil
				}),
			}),
			filament.NewText("").Key("runs").Content(func(*filament.Context) (string, error) {
				return fmt.Sprintf("%d hooks ran", runs.Load()), nil
			}),
		})

	// A field hidden by a fixed value, which an expression that hides a
	// required field reads.
	secrets := recordingConformanceForm("secrets",
		filament.NewTextInput("secret").Hidden(true),
		filament.NewTextInput("code").Required(true).Hidden(filament.State("secret").IsFilled()),
	).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"secret": "x"}, nil })

	// A repeater of teams, each with a repeater of members, whose hook reads
	// its team's name relative to the member. Their helper texts show their
	// values, which a case can't name by a new item's random key.
	teams := recordingConformanceForm("teams",
		filament.NewRepeater("teams").Schema([]filament.Component{
			filament.NewTextInput("name").Required(true).HelperText(func(ctx *filament.Context) (string, error) {
				return "Team " + ctx.String("name"), nil
			}),
			filament.NewRepeater("members").Schema([]filament.Component{
				filament.NewTextInput("who").Required(true).
					HelperText(func(ctx *filament.Context) (string, error) { return "Member " + ctx.String("who"), nil }).
					AfterStateUpdated(func(ctx *filament.Context) error {
						ctx.Set("copy", ctx.String("who")+"@"+ctx.String("../../name"))

						return nil
					}),
				filament.NewTextInput("copy"),
			}),
		}),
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
		SubmitUsing(func(_ *filament.Context, values conformanceAddresses) error {
			raw, err := json.Marshal(values)
			if err != nil {
				return err
			}

			addressLock.Lock()
			defer addressLock.Unlock()

			addressReceived = string(raw)

			return nil
		}).
		Schema([]filament.Component{
			filament.NewSection("Address").StatePath("address").Schema([]filament.Component{
				filament.NewTextInput("city"),
				filament.NewRepeater("lines").Schema([]filament.Component{filament.NewTextInput("line")}),
			}),
			filament.NewRepeater("members").Schema([]filament.Component{
				filament.NewTextInput("name"),
				filament.NewSection("Meta").StatePath("meta").Schema([]filament.Component{filament.NewTextInput("role").Required(true)}),
			}),
			filament.NewText("").Key("received").Content(func(*filament.Context) (string, error) {
				addressLock.Lock()
				defer addressLock.Unlock()

				return cmp.Or(addressReceived, "Nothing received"), nil
			}),
		})

	return filament.NewPanel("admin").Pages(
		filament.NewPage("conformance").Title("Conformance").Schema([]filament.Component{
			filament.NewText("Fill in the form."), form, edges, expressions,
			partial, dynamic, nested, submission, limits, custom, rejecting, converted, strict, quiet,
			guardedConformanceForm("guarded_fixed", func(approved *filament.TextInput) filament.Component { return approved.Hidden(true) }),
			guardedConformanceForm("guarded_closure", func(approved *filament.TextInput) filament.Component {
				return approved.Hidden(func(*filament.Context) (bool, error) { return true, nil })
			}),
			guardedConformanceForm("guarded_section", func(approved *filament.TextInput) filament.Component {
				return filament.NewSection("Approval").Hidden(true).Schema([]filament.Component{approved})
			}),
			guardedConformanceForm("guarded_expression", func(approved *filament.TextInput) filament.Component {
				return approved.Hidden(filament.Value(true).IsTrue())
			}),
			plans, amounts, concealed, crowded, busy, secrets, teams, addresses, lifecycle,
		}),
		conformanceCombinations(),
		subjectConformancePage(),
		selectDefaultsConformancePage(),
		persistenceConformancePage(),
		conformanceSelects(),
		conformanceSelectCounts(),
		conformanceSections(),
		conformanceSectionCollapse(),
		conformanceUnorderedList(),
		optionPredicatesConformancePage(),
		fillCallbacksConformancePage(),
		fillCallbackErrorsConformancePage(),
		schemaLayoutConformancePage(),
		dynamicItemsConformancePage(),
		sectionSlotsConformancePage(),
		entriesConformancePage(),
		filament.NewPage("protected-defaults").Schema([]filament.Component{
			recordingConformanceForm("form",
				filament.NewRepeater("items").Schema([]filament.Component{
					filament.NewTextInput("kind").Disabled(true).Default("K").SubmittedWhenDisabled(true),
					filament.NewTextInput("code").Disabled(true).Default(func(context *filament.Context) (string, error) {
						return "from-" + context.String("kind"), nil
					}).SubmittedWhenDisabled(true),
				}),
				filament.NewTextInput("plan").Disabled(true).Default("free").SubmittedWhenDisabled(true),
				filament.NewTextInput("limit").Disabled(true).Default(func(context *filament.Context) (string, error) {
					return "limit-" + context.String("plan"), nil
				}).SubmittedWhenDisabled(true),
			), filament.NewForm("hooks").Schema([]filament.Component{
				filament.NewTextInput("category").AfterStateUpdated(func(context *filament.Context) error {
					context.Set("category", "hooked")
					return nil
				}),
				filament.NewRepeater("items").Schema([]filament.Component{
					filament.NewTextInput("code").Disabled(true).Default(func(context *filament.Context) (string, error) {
						return "from-" + context.String("/category"), nil
					}),
				}),
			}), recordingConformanceForm("editable",
				filament.NewTextInput("plan").Disabled(true).Default("free"),
				filament.NewTextInput("tier").Hidden(true).Default("gold"),
				filament.NewTextInput("summary").Default(func(context *filament.Context) (string, error) {
					return "summary-" + context.String("plan"), nil
				}),
				filament.NewTextInput("badge").Default(func(context *filament.Context) (string, error) {
					return "badge-" + context.String("tier"), nil
				}),
			), settledDefaultsConformanceForm("settled-sibling", true, false), settledDefaultsConformanceForm("settled-alone", false, false),
			settledDefaultsConformanceForm("settled-helper", false, true),
			recordingConformanceForm("settled-label",
				filament.NewTextInput("plan").Hidden(true).SubmittedWhenHidden(true),
				filament.NewRepeater("items").Schema([]filament.Component{
					filament.NewTextInput("label").Default(func(context *filament.Context) (string, error) {
						return "label-" + context.String("../../plan"), nil
					}),
					filament.NewTextInput("code").Disabled(true).SubmittedWhenDisabled(true).Default(func(context *filament.Context) (string, error) {
						return "code-" + context.String("label"), nil
					}),
				}),
				filament.NewTextInput("trigger").AfterStateUpdated(func(context *filament.Context) error {
					context.Set("seen", context.String("items.n1.code"))

					return nil
				}),
				filament.NewTextInput("seen"),
			).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"plan": "real"}, nil }),
			recordingConformanceForm("new-defaults",
				filament.NewTextInput("source").Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.String("phase") == "review", nil
				}).SubmittedWhenDisabled(true),
				filament.NewTextInput("secondary_source").Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.String("choice") == "b", nil
				}).SubmittedWhenDisabled(true),
				filament.NewTextInput("phase").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
					switch ctx.String("phase") {
					case "clear":
						ctx.Set("choice", nil)
					case "assign":
						ctx.Set("choice", "a")
						ctx.Set("pick", 7)
					}

					ctx.Set("phase", "review")

					return nil
				}),
				filament.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("phase") != "review" {
						return nil, nil
					}

					return []filament.Component{
						filament.NewTextInput("secondary_choice").Default(func(ctx *filament.Context) (string, error) {
							return ctx.String("secondary_source"), nil
						}),
						filament.NewSection("Choice").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
							if ctx.Get("secondary_choice") == nil {
								return nil, nil
							}

							return []filament.Component{filament.NewTextInput("choice").Default(func(ctx *filament.Context) (string, error) {
								return ctx.String("source"), nil
							})}, nil
						}),
						filament.NewSelect("pick").Multiple(func(ctx *filament.Context) (bool, error) {
							return ctx.String("secondary_choice") == "c", nil
						}).Options([]filament.SelectOption{{Value: "7", Label: "Seven"}}),
					}, nil
				}),
			).FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"source": "b", "secondary_source": "d", "phase": "draft"}, nil
			}),
			recordingConformanceForm("converted-defaults",
				filament.NewTextInput("mode"),
				filament.NewTextInput("source").Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.Get("mode") == "7", nil
				}).SubmittedWhenDisabled(true),
				filament.NewTextInput("phase").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
					if ctx.Get("phase") == "assign" || ctx.Get("phase") == "invalid" {
						ctx.Set("pick", 7)
						ctx.Set("cleared", nil)
						ctx.Set("switching", []any{7, 8})
						ctx.Set("rows", []any{map[string]any{"name": "written", "clear": nil}})
					}
					if ctx.Get("phase") == "invalid" {
						ctx.Set("confirmation", nil)
					}
					ctx.Set("mode", 7)
					ctx.Set("phase", "review")

					return nil
				}),
				filament.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.Get("phase") != "review" {
						return nil, nil
					}

					return []filament.Component{
						filament.NewTextInput("choice").Default(func(ctx *filament.Context) (string, error) { return ctx.String("source"), nil }),
						filament.NewSelect("switching").Multiple(func(ctx *filament.Context) (bool, error) { return ctx.Get("choice") == "b", nil }).Options([]filament.SelectOption{{Value: "7", Label: "Seven"}, {Value: "8", Label: "Eight"}}),
						filament.NewSection("Converted").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
							if ctx.Get("mode") != "7" {
								return nil, nil
							}

							return []filament.Component{
								filament.NewTextInput("after_conversion").Required(true).Default(func(ctx *filament.Context) (string, error) { return ctx.String("source"), nil }),
								filament.NewSelect("pick").Options([]filament.SelectOption{{Value: "7", Label: "Seven"}}).Default("7"),
								newConformanceEmptyList("cleared"),
								filament.NewTextInput("confirmation").Required(true).Default("confirmed"),
								filament.NewRepeater("rows").Schema([]filament.Component{
									filament.NewTextInput("name").Default("fallback").FillUsing(func(_ *filament.Context, value any) (any, error) { return "filled:" + value.(string), nil }),
									filament.NewTextInput("clear").Default("fallback"),
									filament.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) { return ctx.String("../../source"), nil }),
								}),
							}, nil
						}),
					}, nil
				}),
			).FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"mode": "draft", "source": "b", "phase": "draft"}, nil
			}),
			recordingConformanceForm("protected-numbers",
				filament.NewTextInput("mode").Submitted(false),
				filament.NewTextInput("phase").Submitted(false).AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("mode", "review")

					return nil
				}),
				filament.NewTextInput("source").
					InputType(func(ctx *filament.Context) (filament.InputType, error) {
						if ctx.Get("mode") == "review" && ctx.Get("trigger") == json.Number("7") {
							return filament.InputTypeInteger, nil
						}

						return filament.InputTypeText, nil
					}).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenDisabled(true).
					FillUsing(func(_ *filament.Context, value any) (any, error) {
						number, err := strconv.Atoi(fmt.Sprint(value))

						return number + 1, err
					}),
				filament.NewSelect("choices").Options([]filament.SelectOption{{Value: "7", Label: "Seven"}, {Value: "8", Label: "Eight"}}).
					Multiple(func(ctx *filament.Context) (bool, error) {
						return ctx.Get("mode") != "review" || ctx.Get("trigger") == json.Number("7"), nil
					}).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenDisabled(true),
				filament.NewTextInput("trigger").
					InputType(func(ctx *filament.Context) (filament.InputType, error) {
						if ctx.Get("mode") == "review" {
							return filament.InputTypeInteger, nil
						}

						return filament.InputTypeText, nil
					}).
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					Submitted(false),
				filament.NewTextInput("reverse").
					InputType(func(ctx *filament.Context) (filament.InputType, error) {
						if ctx.Get("mode") == "review" {
							return filament.InputTypeText, nil
						}

						return filament.InputTypeInteger, nil
					}).
					Hidden(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenHidden(true),
				filament.NewRepeater("rows").
					Disabled(func(ctx *filament.Context) (bool, error) { return ctx.Get("mode") == "review", nil }).
					SubmittedWhenDisabled(true).
					Schema([]filament.Component{
						filament.NewTextInput("quantity").InputType(func(ctx *filament.Context) (filament.InputType, error) {
							if ctx.Get("../../mode") == "review" {
								return filament.InputTypeInteger, nil
							}

							return filament.InputTypeText, nil
						}),
					}),
				filament.NewSection("Details").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.Get("mode") != "review" {
						return nil, nil
					}

					return []filament.Component{
						filament.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) {
							if fmt.Sprint(ctx.Get("source")) == "7" && ctx.Get("source") != "7" && ctx.Get("reverse") == "23" && fmt.Sprint(ctx.Get("rows.0.quantity")) == "11" && ctx.Get("rows.0.quantity") != "11" {
								return "converted", nil
							}

							return "stale", nil
						}),
						filament.NewTextInput("protected_derived").Disabled(true).SubmittedWhenDisabled(true).
							Default(func(ctx *filament.Context) (string, error) {
								if fmt.Sprint(ctx.Get("source")) == "7" && ctx.Get("source") != "7" {
									return "converted", nil
								}

								return "stale", nil
							}),
						filament.NewTextInput("confirmation").Required(true),
					}, nil
				}),
			).FillUsing(func(*filament.Context) (any, error) {
				return map[string]any{"mode": "draft", "source": "6", "choices": []any{7, 8}, "trigger": "7", "reverse": 23, "rows": []any{map[string]any{"quantity": "11"}}}, nil
			}),
		}),
		filament.NewPage("expression-basics").Schema([]filament.Component{recordingConformanceForm("form",
			filament.NewTextInput("mode"),
			filament.NewTextInput("secret").Default("server-only").Hidden(true),
			filament.NewTextInput("token").Required(true).Hidden(filament.State("secret").IsFilled()),
			filament.NewSection("Details").Key("details").StatePath("details").
				Visible(filament.State("mode").Is("on")).
				Schema([]filament.Component{filament.NewTextInput("email").Email().Required(true)}),
		)}),
		filament.NewPage("lock-resolution").Schema([]filament.Component{lockResolution}),
		filament.NewPage("expression-reads").Schema([]filament.Component{filament.NewForm("form").Schema([]filament.Component{
			filament.NewSection("Vault").StatePath("vault").Hidden(true).Schema([]filament.Component{filament.NewTextInput("pin").Default("4321")}),
			filament.NewTextInput("email").Email().Required(true).Hidden(filament.State("vault").Is(map[string]any{"pin": "4321"})),
			filament.NewText("").Content(filament.When(filament.State("vault").Is(map[string]any{"pin": "4321"}), "exposed", "withheld")).Key("audit"),
			filament.NewSection("Address").StatePath("address").Schema([]filament.Component{filament.NewTextInput("city").Default("Paris")}),
			filament.NewText("").Content(filament.When(filament.State("address").IsFilled(), "container", "not a field")).Key("container"),
			filament.NewText("").Content(filament.When(filament.State("address.city").Is("Paris"), "Paris", "other")).Key("city-report"),
		})}),
		textInputsConformancePage(),
		repeaterOperationsConformancePage(),
		repeaterSimpleConformancePage(),
		filament.NewPage("repeater-simple-invalid").Schema([]filament.Component{
			filament.NewForm("form").Schema([]filament.Component{
				filament.NewSection("Dynamic").Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{
						filament.NewRepeater("items").Simple(filament.NewTextInput("value")).RecordIdentity(true),
					}, nil
				}),
			}),
		}),
		filament.NewPage("record-items").Schema([]filament.Component{recordingConformanceForm("form",
			filament.NewRepeater("notes").RecordIdentity(true).
				Duplicable(filament.State("body").IsNot("locked")).
				AfterStateUpdated(func(ctx *filament.Context) error {
					if ctx.Request().Header.Get("X-Record-Items-Replace") == "true" {
						ctx.Set("notes", []any{map[string]any{"_record": 13, "body": "First", "parts": []any{map[string]any{"_record": 22, "body": "Nested"}}}})
					}

					return nil
				}).
				Disabled(func(ctx *filament.Context) (bool, error) {
					return ctx.Request().Header.Get("X-Record-Items-Locked") == "true", nil
				}).
				SubmittedWhenDisabled(true).Schema([]filament.Component{
				filament.NewTextInput("body").Required(true).Disabled(protectedItems).SubmittedWhenDisabled(true),
				filament.NewRepeater("parts").RecordIdentity(true).
					Disabled(func(ctx *filament.Context) (bool, error) {
						return ctx.Request().Header.Get("X-Record-Parts-Protected") == "true", nil
					}).
					SubmittedWhenDisabled(true).Schema([]filament.Component{filament.NewTextInput("body").Disabled(protectedItems).SubmittedWhenDisabled(true)}),
				filament.NewTextEntry("status").State(filament.When(filament.State("_record").IsFilled(), "Existing", "New")),
			}),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"notes": []any{
				map[string]any{"_record": 7, "body": "First", "parts": []any{map[string]any{"_record": 21, "body": "Nested"}}},
				map[string]any{"_record": 13, "body": "Second", "parts": []any{}},
			}}, nil
		})}),
		conformanceRegressionsPage(),
		filament.NewPage("validation").Schema([]filament.Component{conformanceValidation()}),
		filament.NewPage("numbers").Title("Numbers").Schema([]filament.Component{conformanceNumbers()}),
		filament.NewPage("text-colors").Schema([]filament.Component{conformanceTextColors()}),
		filament.NewPage("custom-colors").Schema([]filament.Component{conformanceCustomColors()}),
	)
}

func conformanceCustomColors() *filament.Form {
	const (
		navy  filament.Color = "navy"
		brand filament.Color = "brand"
	)

	return filament.NewForm("styling").Schema([]filament.Component{
		filament.NewTextInput("mode"),
		filament.NewText("Fixed").Color(navy).Size(filament.TextSizeLg).Weight(filament.TextWeightBold).Badge(true),
		filament.NewText("Callback").Color(func(ctx *filament.Context) (filament.Color, error) {
			if ctx.String("mode") == "brand" {
				return brand, nil
			}

			return filament.ColorIndigo, nil
		}),
		filament.NewText("Expression").Color(filament.When(filament.State("mode").Is("brand"), brand, navy)),
		filament.NewText("Reset").Color(func(*filament.Context) (filament.Color, error) { panic("replaced color callback ran") }).Color(filament.ColorGray).Badge(true).Badge(false),
	})
}

func conformanceTextColors() *filament.Form {
	return filament.NewForm("styling").Schema([]filament.Component{
		filament.NewTextInput("status"),
		filament.NewSection("Publication").Key("article").StatePath("article").Schema([]filament.Component{
			filament.NewTextInput("status"),
			filament.NewText("Default"),
			filament.NewText("Published").Color(filament.ColorSuccess).Size(filament.TextSizeLg).Weight(filament.TextWeightBold).Badge(true),
			filament.NewText("").
				Content(filament.When(filament.State("status").Is("published"), "Published", "Draft")).
				Color(filament.When(filament.State("status").Is("published"), filament.ColorSuccess, filament.ColorWarning)).
				Size(filament.When(filament.State("status").Is("published"), filament.TextSizeXl, filament.TextSizeXs)).
				Weight(filament.When(filament.State("status").Is("published"), filament.TextWeightSemibold, filament.TextWeightMedium)).
				Badge(filament.State("status").Is("published")).
				Hidden(filament.State("status").Is("hidden")),
			filament.NewText("Server color").Color(func(ctx *filament.Context) (filament.Color, error) {
				if ctx.String("status") == "published" {
					return filament.ColorSuccess, nil
				}

				return filament.ColorDanger, nil
			}),
			filament.NewText("Secret").Color(filament.ColorDanger).Hidden(true),
			filament.NewText("Server typography").
				Size(func(ctx *filament.Context) (filament.TextSize, error) {
					if ctx.String("status") == "published" {
						return filament.TextSizeMd, nil
					}

					return filament.TextSizeLg, nil
				}).
				Weight(func(ctx *filament.Context) (filament.TextWeight, error) {
					if ctx.String("status") == "published" {
						return filament.TextWeightBold, nil
					}

					return filament.TextWeightNormal, nil
				}).
				Badge(func(ctx *filament.Context) (bool, error) {
					return ctx.String("status") == "published", nil
				}),
			filament.NewText("Reset").
				Color(func(*filament.Context) (filament.Color, error) {
					return "", errors.New("replaced color evaluated")
				}).Color(filament.ColorGray).
				Size(func(*filament.Context) (filament.TextSize, error) {
					return "", errors.New("replaced size evaluated")
				}).Size(filament.TextSizeSm).
				Weight(func(*filament.Context) (filament.TextWeight, error) {
					return "", errors.New("replaced weight evaluated")
				}).Weight(filament.TextWeightNormal).
				Badge(func(*filament.Context) (bool, error) {
					return false, errors.New("replaced badge evaluated")
				}).Badge(false),
		}),
	})
}

func conformanceRegressionsPage() *filament.Page {
	options := []filament.SelectOption{
		filament.NewSelectOption("0", "Zero"), filament.NewSelectOption("00", "Double zero"),
		filament.NewSelectOption("01", "Leading one"), filament.NewSelectOption("1", "One"),
	}
	search := func(*filament.Context, string) ([]filament.SelectOption, error) { return options, nil }
	resolve := func(*filament.Context, []string) ([]filament.SelectOption, error) { return options, nil }
	owners := func(key string, order []string) *filament.Form {
		schema := []filament.Component{
			filament.NewTextInput("mode").Default("a").Live(true),
			filament.NewTextInput("shared_extra").Default("prefix"),
		}
		for _, owner := range order {
			schema = append(schema, filament.NewSection(owner).Key(owner).StatePath("shared").
				Visible(func(context *filament.Context) (bool, error) { return context.String("/mode") == owner, nil }).
				Schema([]filament.Component{
					filament.NewTextInput("value"),
					filament.NewRepeater("groups").Schema([]filament.Component{
						filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("value")}),
					}),
				}))
		}

		return recordingConformanceForm(key, schema...).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"mode": "a", "shared_extra": "prefix", "shared": map[string]any{
				"value": "server", "groups": []any{map[string]any{"members": []any{map[string]any{"value": "nested-server"}}}},
			}}, nil
		})
	}
	submissionOwners := func(key string, order []string) *filament.Form {
		schema := []filament.Component{filament.NewTextInput("groups_extra").Default("prefix")}
		for _, owner := range order {
			name := "excluded_value"
			if owner == "kept" {
				name = "value"
			}
			schema = append(schema, filament.NewRepeater("groups").Key(owner).Submitted(owner == "kept").Schema([]filament.Component{
				filament.NewTextInput(name).Rules([]validation.Rule{rule.Min(3)}),
				filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput(name).Rules([]validation.Rule{rule.Min(3)})}),
			}))
		}

		return recordingConformanceForm(key, schema...)
	}

	var saved atomic.Bool

	return filament.NewPage("regressions").Schema([]filament.Component{
		filament.NewForm("partial").Schema([]filament.Component{
			filament.NewTextInput("mode").Default("on").Live(true).RendersOnly([]string{"vault.secret", "vault.rows", "control"}).
				AfterStateUpdated(func(context *filament.Context) error {
					context.Set("secret", "changed-secret")
					context.Set("rows.0.secret", "changed-row")
					context.Set("control", "checked")

					return nil
				}),
			filament.NewSection("Vault").Key("vault").Hidden(func(context *filament.Context) (bool, error) {
				return context.String("mode") != "on", nil
			}).Schema([]filament.Component{
				filament.NewTextInput("secret").Default("server-secret"),
				filament.NewRepeater("rows").Schema([]filament.Component{filament.NewTextInput("secret")}),
			}),
			filament.NewTextInput("control").Default("control"),
		}).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"secret": "server-row"}}}, nil
		}),
		owners("owners", []string{"a", "b"}),
		owners("reversed", []string{"b", "a"}),
		recordingConformanceForm("identities",
			filament.NewSelect("single").Options(options).Live(true),
			filament.NewSelect("multiple").Multiple(true).Options(options),
			filament.NewSelect("remote").SearchOptionsUsing(search).ResolveOptionsUsing(resolve),
			filament.NewSelect("remotes").Multiple(true).SearchOptionsUsing(search).ResolveOptionsUsing(resolve),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"single": "0", "multiple": []string{"0", "00", "01", "1"}, "remote": "00", "remotes": []string{"0", "00", "01", "1"}}, nil
		}),
		submissionOwners("excluded", []string{"omitted", "kept"}),
		submissionOwners("excluded_reversed", []string{"kept", "omitted"}),
		filament.NewForm("account"),
		filament.NewForm("account.profile").Schema([]filament.Component{
			filament.NewTextInput("name").Default("Ada"),
		}),
		filament.NewForm("writer").Schema([]filament.Component{
			filament.NewTextInput("trigger").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("mode", ctx.Get("trigger"))

				return nil
			}),
			filament.NewTextInput("mode"),
			filament.NewTextInput("marker"),
			filament.NewSection("Tools").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				mode := ctx.String("mode")
				methods := map[string]filament.Method{}

				switch mode {
				case "missing":
				case "read":
					methods["run"] = filament.NewMethod(func(*filament.Context, struct{}) (any, error) { return "read", nil })
				default:
					methods["run"] = filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
						ctx.Set("marker", mode)

						return mode, nil
					})
				}

				return []filament.Component{newConformanceNode("tool", "tool", methods).Disabled(mode == "disabled")}, nil
			}),
		}),
		filament.NewForm("reject_rows").Schema([]filament.Component{
			filament.NewRepeater("teams").Schema([]filament.Component{
				filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("email")}),
			}),
		}).SubmitUsing(func(*filament.Context, map[string]any) error {
			var invalid validation.Errors
			invalid.Add("teams.0.members.1.email", "Already taken.")
			invalid.Add("teams.4.members.0.email", "Unknown team.")

			return &web.InputError{Fields: invalid}
		}),
		filament.NewForm("reload_failure").FillUsing(func(*filament.Context) (any, error) {
			if saved.Load() {
				return nil, errors.New("failed to reload")
			}

			return map[string]any{}, nil
		}).SubmitUsing(func(*filament.Context, struct{}) error {
			saved.Store(true)

			return nil
		}),
	})
}

func protectedItems(ctx *filament.Context) (bool, error) {
	return ctx.Request().Header.Get("X-Record-Items-Protected") == "true", nil
}

// guardedConformanceForm returns a form whose approved field, which place
// hides, decides whether the payout is disabled, and so whether it submits
// the server's value.
func guardedConformanceForm(key string, place func(approved *filament.TextInput) filament.Component) *filament.Form {
	return recordingConformanceForm(key,
		place(filament.NewTextInput("approved").SubmittedWhenHidden(true)),
		filament.NewTextInput("payout").Disabled(filament.State("approved").IsBlank()).SubmittedWhenDisabled(true),
	).FillUsing(func(*filament.Context) (any, error) {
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
func conformanceValidation() *filament.Form {
	return recordingConformanceForm("validation",
		filament.NewTextInput("username").
			Required(true).
			MaxLength(20).
			Rules([]validation.Rule{rule.Message(rule.AlphaDash, "Use letters, numbers, dashes or underscores.")}).
			ValidationAttribute("login name"),
		filament.NewTextInput("nickname").
			Required(true).
			ValidationAttribute("handle").
			ValidationMessages(map[string]string{"required": "We need your :attribute."}),
		filament.NewTextInput("plan"),
		filament.NewTextInput("seats").Rules(func(ctx *filament.Context) ([]validation.Rule, error) {
			if ctx.Get("plan") == "team" {
				return []validation.Rule{rule.Required}, nil
			}

			return nil, nil
		}),
		filament.NewRepeater("members").Schema([]filament.Component{
			filament.NewTextInput("email"),
			filament.NewTextInput("confirm_email").Rules([]validation.Rule{
				rule.Func(func(_ context.Context, field validation.Field) error {
					if field.Value != field.Other("email").Value {
						return field.Fail("The emails must match.")
					}

					return nil
				}),
			}),
		}),
		filament.NewTextInput("code").
			Label("Code").
			Rules([]validation.Rule{rule.Func(func(_ context.Context, field validation.Field) error {
				if field.Value == "admin" {
					return field.Fail(":attribute can't be admin.")
				}

				return nil
			})}),
		filament.NewTextInput("token").
			Submitted(false).
			Validated(false).
			Rules([]validation.Rule{rule.Min(10)}),
		filament.NewTextInput("pin").
			Submitted(false).
			Rules([]validation.Rule{rule.Min(4)}),
		filament.NewTextInput("lead").Rules([]validation.Rule{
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
func textInputsConformancePage() *filament.Page {
	models := func() *filament.TextInput {
		return filament.NewTextInput("model").Datalist(func(ctx *filament.Context) ([]string, error) {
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

	return filament.NewPage("text-inputs").Schema([]filament.Component{
		filament.NewForm("clipboard").Schema([]filament.Component{
			filament.NewTextInput("mode").Live(true),
			filament.NewTextInput("defaults"),
			filament.NewTextInput("fixed").Copyable(true).CopyMessage("Reference copied").CopyMessageDuration(3500.5),
			filament.NewTextInput("callback").
				Copyable(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "enabled", nil }).
				CopyMessage(func(ctx *filament.Context) (string, error) {
					if ctx.String("mode") == "enabled" {
						return "Ready", nil
					}

					return "Waiting", nil
				}).
				CopyMessageDuration(func(ctx *filament.Context) (float64, error) {
					if ctx.String("mode") == "enabled" {
						return 3000, nil
					}

					return 1000, nil
				}),
			filament.NewTextInput("expression").
				Copyable(filament.State("mode").Is("enabled")).
				CopyMessage(filament.When(filament.State("mode").Is("enabled"), "Ready", "Waiting")).
				CopyMessageDuration(filament.When(filament.State("mode").Is("enabled"), 3000.0, 1000.0)),
			filament.NewTextInput("reset").
				Copyable(func(*filament.Context) (bool, error) { panic("replaced clipboard callback ran") }).
				CopyMessage(func(*filament.Context) (string, error) { panic("replaced message callback ran") }).
				CopyMessageDuration(func(*filament.Context) (float64, error) { panic("replaced duration callback ran") }).
				Copyable(true).CopyMessage("Copied!").CopyMessageDuration(2000),
			filament.NewTextInput("disabled").Copyable(true).CopyMessage("Kept").CopyMessageDuration(4000).Copyable(false).Disabled(true),
		}),
		recordingConformanceForm("suggestions",
			filament.NewTextInput("manufacturer").Datalist([]string{"BMW", "Ford", "Toyota"}).Live(true),
			models(),
			filament.NewTextInput("notes"),
		),
		acceptingConformanceForm("vehicles",
			filament.NewRepeater("cars").Schema([]filament.Component{
				filament.NewTextInput("manufacturer").Live(true),
				models(),
			}),
		),
	})
}

// repeaterOperationsConformancePage is the page for repeaters whose
// operations are restricted, decided for each item, or insert between items.
func repeaterOperationsConformancePage() *filament.Page {
	rows := func(names ...string) func(*filament.Context) (any, error) {
		return func(*filament.Context) (any, error) {
			items := make([]any, 0, len(names))
			for _, name := range names {
				items = append(items, map[string]any{"name": name})
			}

			return map[string]any{"rows": items}, nil
		}
	}
	name := func() []filament.Component {
		return []filament.Component{filament.NewTextInput("name")}
	}

	return filament.NewPage("repeater-operations").Schema([]filament.Component{
		acceptingConformanceForm("defaults", filament.NewRepeater("rows").Schema(name())).
			FillUsing(rows("Ada")),
		recordingConformanceForm("fixed",
			filament.NewRepeater("rows").
				Addable(false).
				Deletable(false).
				Duplicable(false).
				Reorderable(false).
				AddActionAlignment(filament.AlignmentEnd).
				Schema(name()),
		).FillUsing(rows("Ada", "Grace")),
		acceptingConformanceForm("per_item",
			filament.NewTextInput("mode"),
			filament.NewRepeater("rows").
				Addable(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") != "closed", nil }).
				Deletable(func(ctx *filament.Context) (bool, error) { return ctx.String("status") != "locked", nil }).
				Duplicable(filament.State("status").IsNot("locked")).
				Schema([]filament.Component{filament.NewTextInput("status")}),
		).FillUsing(func(*filament.Context) (any, error) {
			return map[string]any{"rows": []any{map[string]any{"status": "open"}, map[string]any{"status": "locked"}}}, nil
		}),
		acceptingConformanceForm("between",
			filament.NewRepeater("rows").
				AddBetween(true).
				AddBetweenActionLabel("Add a row here").
				ItemLimit(4).
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("touched", "yes")

					return nil
				}).
				Schema([]filament.Component{filament.NewTextInput("name").Default("New")}),
			filament.NewTextInput("touched"),
		).FillUsing(rows("A", "B", "C")),
	})
}

// settledDefaultsConformanceForm protects b only once a holds its server value,
// so x's default must come from the settled pass.
func settledDefaultsConformanceForm(key string, hiddenSibling, viaHelper bool) *filament.Form {
	source := "../../b"
	if viaHelper {
		source = "../../helper"
	}

	x := filament.NewTextInput("x").SubmittedWhenDisabled(true).Default(func(context *filament.Context) (string, error) {
		return "x-from-" + context.String(source), nil
	})

	var items []filament.Component

	if hiddenSibling {
		items = append(items, filament.NewTextInput("y").Hidden(true), x.Disabled(func(context *filament.Context) (bool, error) {
			return context.String("../../a") == "real", nil
		}))
	} else {
		items = append(items, x.Disabled(true))
	}

	components := []filament.Component{
		filament.NewTextInput("a").Hidden(true).SubmittedWhenHidden(true),
		filament.NewTextInput("b").Disabled(func(context *filament.Context) (bool, error) {
			return context.String("a") == "real", nil
		}).SubmittedWhenDisabled(true),
	}

	if viaHelper {
		components = append(components, filament.NewTextInput("helper").Default(func(context *filament.Context) (string, error) {
			return context.String("b"), nil
		}))
	}

	return recordingConformanceForm(key, append(components,
		filament.NewRepeater("items").Schema(items),
		filament.NewTextInput("trigger").AfterStateUpdated(func(context *filament.Context) error {
			context.Set("seen", context.String("items.n1.x"))

			return nil
		}),
		filament.NewTextInput("seen"),
	)...).FillUsing(func(*filament.Context) (any, error) { return map[string]any{"a": "real", "b": "server"}, nil })
}

// repeaterSimpleConformancePage is the page for simple repeaters, each item
// holding one field: a text input, simple repeaters inside one, a custom
// field, and one whose items a hook sets.
func repeaterSimpleConformancePage() *filament.Page {
	fill := func(values map[string]any) func(*filament.Context) (any, error) {
		return func(*filament.Context) (any, error) { return values, nil }
	}

	return filament.NewPage("repeater-simple").Schema([]filament.Component{
		recordingConformanceForm("emails",
			filament.NewRepeater("emails").
				Simple(filament.NewTextInput("email").Email().Required(true)).
				ItemLimit(3),
		).FillUsing(fill(map[string]any{"emails": []any{"dan@example.com", "ryan@example.com"}})),
		recordingConformanceForm("matrix",
			filament.NewRepeater("rows").
				Simple(filament.NewRepeater("cells").Simple(filament.NewTextInput("cell"))),
		).FillUsing(fill(map[string]any{"rows": []any{[]any{"a", "b"}, []any{"c"}}})),
		recordingConformanceForm("ratings",
			filament.NewRepeater("ratings").Simple(newConformanceStars("stars")),
		).FillUsing(fill(map[string]any{"ratings": []any{4, 5}})),
		recordingConformanceForm("hooked",
			filament.NewTextInput("seed").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("tags", []any{map[string]any{"tag": ctx.Get("seed")}})

				return nil
			}),
			filament.NewRepeater("tags").Simple(filament.NewTextInput("tag")),
		),
		recordingConformanceForm("paths",
			filament.NewRepeater("emails").Simple(filament.NewTextInput("contact.email")),
			filament.NewRepeater("rows").Simple(filament.NewRepeater("meta.cells").Simple(filament.NewTextInput("value.cell"))),
			filament.NewRepeater("contacts").Simple(filament.NewTextInput("obsolete")).
				Schema(func(*filament.Context) ([]filament.Component, error) {
					return []filament.Component{filament.NewTextInput("email")}, nil
				}),
			filament.NewRepeater("tags").Schema(func(*filament.Context) ([]filament.Component, error) {
				return nil, errors.New("the replaced schema callback ran")
			}).Simple(filament.NewTextInput("tag")),
		).FillUsing(fill(map[string]any{
			"emails":   []any{"first@example.com", "second@example.com"},
			"rows":     []any{[]any{"north", "east"}, []any{"south"}},
			"contacts": []any{map[string]any{"email": "alpha@example.com"}, map[string]any{"email": "beta@example.com"}},
			"tags":     []any{"red", "blue"},
		})),
	})
}

// recordingConformanceForm returns a form whose submit handler keeps the
// values it receives, and whose last component, a text keyed received, lists
// them: each by its path, sorted, with its JSON value.
func recordingConformanceForm(key string, components ...filament.Component) *filament.Form {
	return recordingConformanceFormWithFill(key, nil, components...)
}

func recordingConformanceFormWithFill(key string, initial map[string]any, components ...filament.Component) *filament.Form {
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

	form := filament.NewForm(key)
	if initial != nil {
		form.FillUsing(func(*filament.Context) (any, error) {
			lock.Lock()
			defer lock.Unlock()

			if received == nil {
				return initial, nil
			}

			return received, nil
		})
	}

	return form.
		SubmitUsing(func(_ *filament.Context, values map[string]any) error {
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

// conformanceSelectCounts returns multiple selects whose chosen values count
// within fixed, callback and expression limits, a single select that ignores
// them, and a select that searches the server past its own cap.
func conformanceSelectCounts() *filament.Page {
	options := []filament.SelectOption{
		filament.NewSelectOption("a", "A"),
		filament.NewSelectOption("b", "B"),
		filament.NewSelectOption("c", "C"),
		filament.NewSelectOption("d", "D"),
		{Value: "x", Label: "X", Disabled: true},
	}
	strict := func() filament.Expression[bool] { return filament.State("mode").Is("strict") }

	return filament.NewPage("select-counts").Schema([]filament.Component{acceptingConformanceForm("counts",
		filament.NewTextInput("mode"),
		filament.NewSelect("tags").Multiple(true).Options(options).MinItems(1).MaxItems(3),
		filament.NewSelect("worded").
			Multiple(true).
			Options(options).
			MinItems(2).
			MaxItems(2).
			MaxItemsMessage("Only :count fit.").
			ValidationMessages(map[string]string{"min_items": "Pick at least :min.", "max_items": "Pick at most :max."}),
		filament.NewSelect("following").
			Multiple(true).
			Options(options).
			MinItems(func(ctx *filament.Context) (int, error) {
				if ctx.String("mode") == "strict" {
					return 1, nil
				}

				return 0, nil
			}).
			MaxItems(filament.When(strict(), 1, 3)).
			MaxItemsMessage(filament.When(strict(), "Strict mode allows one.", "")),
		filament.NewSelect("single").Options(options).MinItems(2),
		filament.NewSelect("remote").
			Multiple(true).
			MaxItems(200).
			ValidationMessages(map[string]string{"max_items": "Remote allows :max."}).
			SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) { return nil, nil }).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				resolved := make([]filament.SelectOption, 0, len(values))
				for _, value := range values {
					resolved = append(resolved, filament.NewSelectOption(value, value))
				}

				return resolved, nil
			}),
	)})
}

// conformanceSelects returns selects with fixed, callback, and expression messages.
func conformanceSelects() *filament.Page {
	portuguese := func() filament.Expression[bool] { return filament.State("mode").Is("pt") }
	plural := func(locale, one, other string) map[string]string {
		return map[string]string{"locale": locale, "one": one, "other": other}
	}

	return filament.NewPage("selects").Schema([]filament.Component{acceptingConformanceForm("messages",
		filament.NewTextInput("mode"),
		filament.NewSelect("plain").Options([]filament.SelectOption{filament.NewSelectOption("a", "A")}),
		filament.NewSelect("worded").
			Clearable(false).
			NoOptionsMessage("No statuses yet.").
			NoSearchResultsMessage("No matching statuses.").
			SearchPrompt("Type a status.").
			SearchingMessage("Looking for statuses…").
			SearchFailedMessage("The statuses didn't load.").
			SearchResultsMessage(plural("en", ":count status", ":count statuses")).
			SearchPlaceholder("Find a status").
			SearchInputLabel("Find :label").
			RemoveOptionActionLabel("Drop :label").
			ClearActionLabel("Empty :label"),
		filament.NewSelect("computed").
			Clearable(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") != "pt", nil }).
			NoOptionsMessage(func(ctx *filament.Context) (string, error) {
				if ctx.String("mode") == "pt" {
					return "Sem opções.", nil
				}

				return "No options.", nil
			}).
			SearchResultsMessage(func(ctx *filament.Context) (map[string]string, error) {
				if ctx.String("mode") == "pt" {
					return plural("pt", ":count resultado", ":count resultados"), nil
				}

				return plural("en", ":count result", ":count results"), nil
			}),
		filament.NewSelect("following").
			Clearable(portuguese()).
			NoSearchResultsMessage(filament.When(portuguese(), "Nenhuma opção.", "")).
			SearchResultsMessage(filament.When(portuguese(), plural("pt", ":count resultado", ":count resultados"), map[string]string{})),
	), acceptingConformanceForm("tuning",
		filament.NewSelect("initial").
			OptionsLimit(filament.When(filament.State("limited").Is("b"), 0, 2)).
			SearchDebounce(func(ctx *filament.Context) (time.Duration, error) {
				ctx.Set("limited", "debounce")

				return 500 * time.Millisecond, nil
			}).
			Options(func(ctx *filament.Context) ([]filament.SelectOption, error) {
				ctx.Set("limited", "options")

				return []filament.SelectOption{filament.NewSelectOption("1", "Ada"), filament.NewSelectOption("2", "Grace")}, nil
			}).
			Clearable(func(ctx *filament.Context) (bool, error) {
				return ctx.String("limited") == "b", nil
			}).
			SearchOptionsUsing(func(_ *filament.Context, search string) ([]filament.SelectOption, error) {
				return []filament.SelectOption{filament.NewSelectOption("3", "Match "+search)}, nil
			}).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				options := make([]filament.SelectOption, 0, len(values))
				for _, value := range values {
					options = append(options, filament.NewSelectOption(value, "User "+value))
				}

				return options, nil
			}),
		filament.NewSelect("limited").
			Searchable(true).
			OptionsLimit(1).
			CaseSensitiveSearch(filament.State("initial").Is("7")).
			Options([]filament.SelectOption{filament.NewSelectOption("a", "Alpha"), filament.NewSelectOption("b", "Beta")}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"initial": "7", "limited": "b"}, nil
	})})
}

func optionPredicatesConformancePage() *filament.Page {
	options := []filament.SelectOption{filament.NewSelectOption("a", "Alpha"), filament.NewSelectOption("b", "Beta"), {Value: "x", Label: "Explicit", Disabled: true}}
	disable := func(ctx *filament.Context, value, label string) (bool, error) {
		if value == "x" || value == "extra" || ctx.String("mode") == "predicate-error" {
			return false, errors.New("predicate failed")
		}
		disabled := ctx.String("mode") == "block" && value == "b" && label == "Beta"
		ctx.Set("mode", "mutated")

		return disabled, nil
	}
	source := func(ctx *filament.Context) ([]filament.SelectOption, error) {
		ctx.Set("mode", "mutated")
		return options, nil
	}
	remote := func(name string) *filament.Select {
		return filament.NewSelect(name).
			SearchOptionsUsing(func(ctx *filament.Context, _ string) ([]filament.SelectOption, error) { return source(ctx) }).
			ResolveOptionsUsing(func(ctx *filament.Context, _ []string) ([]filament.SelectOption, error) {
				mode := ctx.String("mode")
				ctx.Set("mode", "mutated")
				switch mode {
				case "error":
					return nil, errors.New("resolver failed")
				case "conflict":
					return []filament.SelectOption{options[0], {Value: "a", Label: "Alpha", Disabled: true}}, nil
				case "conflict-label":
					return []filament.SelectOption{options[0], filament.NewSelectOption("a", "Changed")}, nil
				case "explicit":
					return []filament.SelectOption{{Value: "b", Label: "Beta", Disabled: true}}, nil
				case "identities":
					return []filament.SelectOption{{Value: "0", Label: "Zero"}, {Value: "00", Label: "Leading zero"}, {Value: "1", Label: "One"}, {Value: "01", Label: "Leading one"}}, nil
				case "aliases":
					return []filament.SelectOption{{Value: "0", Label: "Zero"}, {Value: "1", Label: "One"}}, nil
				default:
					return []filament.SelectOption{options[2], options[1], options[0], options[0], filament.NewSelectOption("extra", "Unrequested")}, nil
				}
			}).DisableOptionWhen(disable)
	}

	return filament.NewPage("option-predicates").Schema([]filament.Component{recordingConformanceForm("choices",
		filament.NewTextInput("mode").Live(true),
		filament.NewSelect("fixed").Options(options).
			DisableOptionWhen(func(*filament.Context, string, string) (bool, error) {
				return false, errors.New("replaced predicate ran")
			}).DisableOptionWhen(disable),
		filament.NewSelect("callback").Multiple(true).Options(source).DisableOptionWhen(disable),
		filament.NewSelect("expression").Options(filament.When(filament.State("mode").Is("empty"), []filament.SelectOption{}, options)).DisableOptionWhen(disable),
		remote("remote"), remote("remotes").Multiple(true),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("mode").Live(true),
			filament.NewSelect("local").Options(options).DisableOptionWhen(disable), remote("remote"),
		}),
	)})
}

func conformanceSections() *filament.Page {
	return filament.NewPage("sections").Schema([]filament.Component{
		filament.NewSection("Default"),
		filament.NewSection("").Description("Description only"),
		filament.NewSection("Billing").HeadingLevel(filament.HeadingLevelH3).Aside(true),
		filament.NewSection("Reset").
			HeadingLevel(func(*filament.Context) (filament.HeadingLevel, error) {
				panic("replaced heading level ran")
			}).
			HeadingLevel(filament.HeadingLevelH2).
			Aside(func(*filament.Context) (bool, error) { panic("replaced aside ran") }).Aside(false),
		filament.NewForm("presentation").Schema([]filament.Component{
			filament.NewTextInput("layout").Default("card").Live(true),
			filament.NewSection("Billing").Key("expression").
				Heading(filament.When(filament.State("layout").Is("headerless"), "", "Billing")).
				HeadingLevel(filament.When(filament.State("layout").Is("aside"), filament.HeadingLevelH4, filament.HeadingLevelH3)).
				Aside(filament.State("layout").Is("aside")).
				Schema([]filament.Component{filament.NewTextInput("name").Default("Ada")}),
			filament.NewSection("Notes").Key("callback").
				HeadingLevel(func(ctx *filament.Context) (filament.HeadingLevel, error) {
					if ctx.String("layout") == "aside" {
						return filament.HeadingLevelH5, nil
					}

					return filament.HeadingLevelH2, nil
				}).
				Aside(func(ctx *filament.Context) (bool, error) { return ctx.String("layout") == "aside", nil }),
		}),
	})
}

func conformanceUnorderedList() *filament.Page {
	return filament.NewPage("unordered-list").Schema([]filament.Component{
		filament.NewUnorderedList(),
		filament.NewUnorderedList().Size(filament.TextSizeMd).Columns(2).Schema([]filament.Component{filament.NewText("Terms")}),
		recordingConformanceForm("plan",
			filament.NewUnorderedList().Size(func(ctx *filament.Context) (filament.TextSize, error) {
				if ctx.String("tier") == "plus" {
					return filament.TextSizeLg, nil
				}

				return filament.TextSizeXs, nil
			}).Schema([]filament.Component{filament.NewTextInput("tier").Default("basic").Required(true).Live(true)}),
			filament.NewUnorderedList().Key("benefits").
				Size(filament.When(filament.State("tier").Is("plus"), filament.TextSizeXl, filament.TextSizeSm)).
				Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					reports := filament.NewText("Reports <CSV>").Key("reports").Size(filament.TextSizeLg).Hidden(filament.State("tier").Is("trial"))
					access := newConformanceNode("wrap", "access", nil).Schema([]filament.Component{
						filament.NewText("").Content(func(ctx *filament.Context) (string, error) {
							return "Access: " + ctx.String("tier"), nil
						}).Key("label"),
					})

					switch ctx.String("tier") {
					case "none":
						return nil, nil
					case "plus":
						return []filament.Component{access, reports}, nil
					default:
						return []filament.Component{reports, access}, nil
					}
				}),
		),
	})
}

func conformanceSectionCollapse() *filament.Page {
	return filament.NewPage("section-collapse").Schema([]filament.Component{recordingConformanceForm("collapse",
		filament.NewTextInput("mode").Default("closed").Live(true),
		filament.NewSection("Fixed").Key("fixed").Collapsible(true).Collapsed(true).CollapsePersistenceKey("billing").
			Header([]filament.Component{filament.NewTextInput("note").Default("Header").Required(true)}).
			Schema([]filament.Component{filament.NewTextInput("name").Default("Ada").FillUsing(func(_ *filament.Context, value any) (any, error) { return "Filled " + value.(string), nil }).Required(true)}).
			Footer([]filament.Component{filament.NewTextInput("note").Default("Footer").Required(true)}),
		filament.NewSection("Initial only").Collapsed(true).Collapsible(false),
		filament.NewSection("Toggle only").Collapsible(true).Collapsed(false),
		filament.NewSection("Reset").
			Collapsible(func(*filament.Context) (bool, error) { panic("replaced collapsible ran") }).Collapsible(false).
			Collapsed(func(*filament.Context) (bool, error) { panic("replaced collapsed ran") }).Collapsed(false).
			CollapsePersistenceKey(func(*filament.Context) (*string, error) { panic("replaced persistence key ran") }).CollapsePersistenceKey((*string)(nil)),
		filament.NewSection("Empty").CollapsePersistenceKey(new("")),
		filament.NewSection("Expression").Key("expression").
			Collapsible(filament.State("mode").Is("closed")).
			Collapsed(filament.State("mode").Is("closed")).
			CollapsePersistenceKey(filament.When(filament.State("mode").Is("closed"), new("dynamic"), (*string)(nil))),
		filament.NewSection("Callback").Key("callback").
			Collapsible(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "closed", nil }).
			Collapsed(func(ctx *filament.Context) (bool, error) { return ctx.String("mode") == "closed", nil }).
			CollapsePersistenceKey(func(ctx *filament.Context) (*string, error) {
				if ctx.String("mode") == "closed" {
					return new("dynamic"), nil
				}

				return nil, nil
			}),
	)})
}

// conformanceCombinations returns the page whose forms cover combinations of
// settings, one form for each case file in an area that names it, kept apart
// from the conformance page so its cases don't shift that page's indexes.
func conformanceCombinations() *filament.Page {
	return filament.NewPage("combinations").Title("Combinations").Schema([]filament.Component{
		conformanceValues(), conformanceChecks(), conformanceShapes(), conformanceBranches(),
		conformancePaths(), conformanceContainers(), conformanceDefaults(), conformanceNestedSubmission(),
		conformanceLiveness(), conformanceEverything(), conformanceChoices(), conformanceCustoms(),
		conformanceBubbling(),
	})
}

// conformanceNumbers returns numeric and integer inputs with bounds and
// steps, filled with text and a number.
func conformanceNumbers() *filament.Form {
	return recordingConformanceForm("numbers",
		filament.NewTextInput("quantity").Integer().MinValue(1).MaxValue(100),
		filament.NewTextInput("price").Numeric().MinValue(0).Step(0.01),
		filament.NewTextInput("weight").Numeric(),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"quantity": "3", "price": "19.90", "weight": 2}, nil
	})
}

// acceptingConformanceForm returns a form that accepts every submission.
func acceptingConformanceForm(key string, components ...filament.Component) *filament.Form {
	return filament.NewForm(key).
		SubmitUsing(func(*filament.Context, map[string]any) error { return nil }).
		Schema(components)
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

type conformanceEmptyList struct {
	filament.FieldBase[*conformanceEmptyList]
}

var _ filament.Field = (*conformanceEmptyList)(nil)

func newConformanceEmptyList(name string) *conformanceEmptyList {
	field := &conformanceEmptyList{}
	field.FieldBase = filament.NewFieldBase(field, "emptyList", name)

	return field
}

func (*conformanceEmptyList) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *conformanceEmptyList) DefaultState(*filament.Context) (any, error) {
	return []any{"fallback"}, nil
}

func (c *conformanceEmptyList) BrowserState(_ *filament.Context, value any) (any, error) {
	if value == nil {
		return []any{}, nil
	}

	return value, nil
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

func dynamicItemsConformancePage() *filament.Page {
	return filament.NewPage("dynamic-items").Schema([]filament.Component{recordingConformanceForm("items",
		filament.NewTextInput("prefix").Default("root"),
		filament.NewRepeater("rows").AddBetween(true).Gap(filament.GapCompact).Schema(func(ctx *filament.Context) (*filament.Schema, error) {
			kind := ctx.String("kind")
			if kind == "duplicate-key" {
				return filament.NewSchema([]filament.Component{filament.NewTextInput("same"), filament.NewTextInput("same")}), nil
			}
			if kind == "overlap" {
				return filament.NewSchema([]filament.Component{filament.NewTextInput("value"), filament.NewTextInput("value.child")}), nil
			}
			parts := newConformanceChecklist("parts")
			parts.schema = filament.NewProp[*filament.Schema](func(ctx *filament.Context) (*filament.Schema, error) {
				return filament.NewSchema([]filament.Component{
					filament.NewTextInput("value").Default(ctx.String("../../kind")),
					filament.NewText(fmt.Sprintf("%s:%d", ctx.ItemKey(), ctx.ItemIndex())).Key("position"),
				}), nil
			})
			branch := filament.NewTextInput("name").Default("Ada").Required(true).HelperText(func(ctx *filament.Context) (string, error) { return ctx.String("name"), nil })
			columns := 1
			if kind == "company" {
				branch = filament.NewTextInput("company").Default("Acme").Required(true).HelperText(func(ctx *filament.Context) (string, error) { return ctx.String("company"), nil })
				columns = 2
			}

			return filament.NewSchema([]filament.Component{
				filament.NewTextInput("kind").Default("person").Live(true).AfterStateUpdated(func(ctx *filament.Context) error {
					if ctx.String("kind") == "hook" {
						ctx.Set("kind", "company")
					}

					return nil
				}),
				filament.NewText(fmt.Sprintf("%s:%d:%s", ctx.ItemKey(), ctx.ItemIndex(), ctx.String("../../prefix"))).Key("position"),
				branch,
				parts,
			}).Columns(columns).Gap(filament.GapNone), nil
		}),
	)})
}

// conformanceChecklist is a field that holds items, each with the
// components of its schema.
type conformanceChecklist struct {
	filament.FieldBase[*conformanceChecklist]

	schema filament.Prop[*filament.Schema]
}

var _ filament.Field = (*conformanceChecklist)(nil)

func newConformanceChecklist(name string, schema ...filament.Component) *conformanceChecklist {
	checklist := &conformanceChecklist{schema: filament.NewProp[*filament.Schema](filament.NewSchema(schema))}
	checklist.FieldBase = filament.NewFieldBase(checklist, "checklist", name)

	return checklist
}

func (*conformanceChecklist) Props(*filament.Context, filament.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func (c *conformanceChecklist) ItemSchema() *filament.Prop[*filament.Schema] {
	return &c.schema
}

func (*conformanceChecklist) ItemProps(ctx *filament.Context) (map[string]any, error) {
	return map[string]any{"done": ctx.String("entry") == "done"}, nil
}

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
		filament.NewRepeater("odd").Schema([]filament.Component{filament.NewTextInput("label")}),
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
		filament.NewRepeater("listed").Schema([]filament.Component{filament.NewTextInput("name")}),
		filament.NewRepeater("keyed").Schema([]filament.Component{filament.NewTextInput("name")}),
		filament.NewTextInput("secret").Hidden(conformanceHidden),
		filament.NewTextInput("locked").Disabled(true),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("qty").AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("meta.note", ctx.String("qty")+" ordered")

				return nil
			}),
			filament.NewSection("Meta").StatePath("meta").Schema([]filament.Component{filament.NewTextInput("note")}),
		}),
		filament.NewRepeater("list").AfterStateUpdated(conformanceLog("list")).Schema([]filament.Component{
			filament.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema([]filament.Component{
				filament.NewTextInput("clear").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("../../list", []any{})

					return nil
				}),
				filament.NewTextInput("replace").AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("../../list", []any{map[string]any{"clear": "new", "replace": "new"}})

					return nil
				}),
			}),
		}),
		filament.NewTextInput("log"),
	)
}

// conformanceBranches returns a form with Schema on a section with a
// state path inside a repeater's items, and on a keyed section inside a
// section with a state path.
func conformanceBranches() *filament.Form {
	return acceptingConformanceForm("branches",
		filament.NewRepeater("items").Schema([]filament.Component{
			filament.NewSelect("kind").Options([]filament.SelectOption{filament.NewSelectOption("person", "Person"), filament.NewSelectOption("company", "Company")}).Live(true),
			filament.NewTextInput("summary"),
			filament.NewSection("Details").Key("details").StatePath("details").
				AfterStateUpdated(func(ctx *filament.Context) error {
					ctx.Set("summary", "Details changed")

					return nil
				}).
				Schema(func(ctx *filament.Context) ([]filament.Component, error) {
					if ctx.String("kind") == "company" {
						return []filament.Component{filament.NewTextInput("company").Default("Acme")}, nil
					}

					return []filament.Component{filament.NewTextInput("person").Default("Ada").HelperText(func(ctx *filament.Context) (string, error) {
						return "Named " + ctx.String("person"), nil
					})}, nil
				}),
		}),
		filament.NewSection("Profile").StatePath("profile").Schema([]filament.Component{
			filament.NewTextInput("mode").Live(true),
			filament.NewSection("Extra").Key("extra").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
				if ctx.String("mode") == "long" {
					return []filament.Component{filament.NewTextInput("bio").Default("A long bio")}, nil
				}

				return []filament.Component{filament.NewTextInput("tagline").Default("Short")}, nil
			}),
		}),
	)
}

// conformancePaths returns a form of live fields that render keys relative
// to keyed sections and repeater items, a field whose key isn't its name,
// and components that a callback gives one key.
func conformancePaths() *filament.Form {
	return acceptingConformanceForm("paths",
		filament.NewTextInput("title").Live(true),
		filament.NewTextInput("dup"),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("note"),
			filament.NewSection("Box").Key("box").Schema([]filament.Component{
				filament.NewTextInput("a").Live(true).RendersOnly([]string{"../note", "/title"}),
			}),
			filament.NewSection("Meta").StatePath("meta").Schema([]filament.Component{
				filament.NewTextInput("b").Live(true).RendersOnly([]string{"note"}),
			}),
		}),
		filament.NewSelect("owner").Key("finder").Live(true).RendersOnlyItself(true).
			SearchOptionsUsing(func(ctx *filament.Context, search string) ([]filament.SelectOption, error) {
				return []filament.SelectOption{filament.NewSelectOption("1", search+" for "+ctx.String("title"))}, nil
			}).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				options := make([]filament.SelectOption, 0, len(values))
				for _, value := range values {
					options = append(options, filament.NewSelectOption(value, "Owner "+value))
				}

				return options, nil
			}),
		filament.NewSection("Twins").Schema(func(ctx *filament.Context) ([]filament.Component, error) {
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
		filament.NewSection("Team").Key("team").StatePath("team").Schema([]filament.Component{
			filament.NewRepeater("members").Schema([]filament.Component{filament.NewTextInput("name")}),
		}),
		filament.NewRepeater("groups").Schema([]filament.Component{
			filament.NewTextInput("title"),
			filament.NewSection("Info").StatePath("info").Schema([]filament.Component{filament.NewTextInput("note")}),
			filament.NewRepeater("subs").Schema([]filament.Component{filament.NewTextInput("x")}),
			newConformanceNode("filler", "filler", map[string]filament.Method{
				"fill": filament.NewWriteMethod(func(ctx *filament.Context, _ struct{}) (any, error) {
					ctx.Set("title", "Filled")
					ctx.Set("info.note", "Noted")

					return nil, nil
				}),
			}),
		}),
		filament.NewSection("Frozen").Key("frozen").Disabled(true).Schema([]filament.Component{
			filament.NewRepeater("frozen_list").Schema([]filament.Component{filament.NewTextInput("x")}),
		}),
		filament.NewSection("Gone").Key("gone").Hidden(true).Schema([]filament.Component{
			filament.NewRepeater("gone_list").Schema([]filament.Component{filament.NewTextInput("x")}),
		}),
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
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("base").Default("b"),
			filament.NewTextInput("derived").Default(func(ctx *filament.Context) (string, error) {
				return ctx.String("base") + "!", nil
			}),
			filament.NewSection("Meta").StatePath("meta").Schema([]filament.Component{
				filament.NewTextInput("inner").Default(func(ctx *filament.Context) (string, error) {
					return ctx.String("../base") + "?", nil
				}),
			}),
			filament.NewTextInput("locked").Disabled(true).Default("L"),
			filament.NewTextInput("secret").Hidden(conformanceHidden).Default("S"),
		}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{"picked": nil, "rows": []any{map[string]any{"base": "x"}}}, nil
	})
}

// conformanceNestedSubmission returns a form of fields inside a repeater's items
// that leave or change what they submit.
func conformanceNestedSubmission() *filament.Form {
	return recordingConformanceForm("nested_submission",
		filament.NewTextInput("show").MaxLength(3),
		filament.NewRepeater("rows").Schema([]filament.Component{
			filament.NewTextInput("code"),
			filament.NewTextInput("name").SubmitUsing(func(ctx *filament.Context, value any) (any, error) {
				text, _ := value.(string)

				return text + "/" + ctx.String("code"), nil
			}),
			filament.NewSection("Meta").StatePath("meta").Schema([]filament.Component{
				filament.NewTextInput("note").Submitted(false),
				filament.NewTextInput("kept"),
			}),
			filament.NewRepeater("drafts").Submitted(false).Schema([]filament.Component{filament.NewTextInput("d")}),
			filament.NewTextInput("locked").Disabled(true).
				SubmittedWhenDisabled(func(ctx *filament.Context) (bool, error) { return ctx.String("code") == "keep", nil }).
				SubmitUsing(func(_ *filament.Context, value any) (any, error) {
					text, _ := value.(string)

					return strings.ToUpper(text), nil
				}),
		}),
		filament.NewRepeater("extras").Hidden(filament.State("show").IsBlank()).SubmittedWhenHidden(true).
			Schema([]filament.Component{filament.NewTextInput("e")}),
		filament.NewRepeater("teams").Hidden(true).SubmittedWhenHidden(true).
			Schema(func(*filament.Context) ([]filament.Component, error) {
				return []filament.Component{
					filament.NewTextInput("name"),
					filament.NewTextInput("role").Default("Member").Submitted(false),
					filament.NewRepeater("members").Schema(func(*filament.Context) ([]filament.Component, error) {
						return []filament.Component{filament.NewTextInput("name")}, nil
					}),
				}, nil
			}),
		filament.NewTextEntry("preview").State(func(ctx *filament.Context) (any, error) { return ctx.Get("note"), nil }),
		filament.NewTextInput("note").Default("Draft").
			Visible(func(ctx *filament.Context) (bool, error) { return ctx.Get("teams.0.role") == "Member", nil }),
		filament.NewRepeater("tags").
			SubmitUsing(func(_ *filament.Context, value any) (any, error) {
				if items, ok := value.([]any); ok {
					return fmt.Sprintf("%d items", len(items)), nil
				}

				return "not a list: " + encode(value), nil
			}).
			Schema([]filament.Component{filament.NewTextInput("t")}),
	).FillUsing(func(*filament.Context) (any, error) {
		return map[string]any{
			"rows": []any{
				map[string]any{"code": "keep", "locked": "first"},
				map[string]any{"code": "drop", "locked": "second"},
			},
			"teams": []any{map[string]any{"name": "Engineering", "members": []any{map[string]any{"name": "Ada"}}}},
		}, nil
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
		filament.NewTextInput("expr_off").Live(true).Disabled(filament.State("lock").IsFilled()),
		filament.NewTextInput("called").Live(func(*filament.Context) (*filament.Live, error) {
			return &filament.Live{OnBlur: true}, nil
		}),
		filament.NewTextInput("both").Live(filament.Live{OnBlur: true, Debounce: 500 * time.Millisecond}),
		filament.NewTextInput("zero").LiveDebounce(0),
		filament.NewTextInput("shown").Live(true).Hidden(filament.State("hide").IsFilled()).AfterStateUpdated(note("shown")),
		filament.NewTextInput("concealed").Live(true).Hidden(conformanceHidden).AfterStateUpdated(note("concealed")),
		filament.NewSection("Locks").Key("locks").Disabled(filament.State("lock").IsFilled()).Schema([]filament.Component{
			filament.NewTextInput("inside").Live(true),
		}),
		filament.NewTextInput("reset").Live(filament.Live{OnBlur: true, Debounce: 500 * time.Millisecond}).Live(true),
		filament.NewTextInput("blur_then_debounce").LiveOnBlur().LiveDebounce(750*time.Millisecond),
		filament.NewTextInput("debounce_then_blur").LiveDebounce(750*time.Millisecond).LiveOnBlur(),
		filament.NewTextInput("disabled").LiveOnBlur().Live(false),
		filament.NewTextInput("reenabled").Live(false).LiveOnBlur(),
		filament.NewTextInput("callback_replaced").Live(func(*filament.Context) (*filament.Live, error) {
			return nil, errors.New("replaced live callback")
		}).LiveDebounce(250*time.Millisecond),
		filament.NewTextInput("dynamic").Live(func(ctx *filament.Context) (*filament.Live, error) {
			if ctx.String("lock") == "yes" {
				return nil, nil
			}

			return &filament.Live{OnBlur: true, Debounce: 350 * time.Millisecond}, nil
		}),
		filament.NewTextInput("minimum").LiveDebounce(time.Millisecond),
	)
}

// conformanceEverything returns a form of every setting that takes an
// expression, following mode.
func conformanceEverything() *filament.Form {
	on := func() filament.Expression[bool] { return filament.State("mode").Is("on") }

	return recordingConformanceForm("everything",
		filament.NewTextInput("mode"),
		filament.NewTextInput("text").
			HelperText(filament.When(on(), "Help on", "Help off")).
			Placeholder(filament.When(on(), "Place on", "")).
			Prefix(filament.When(on(), "pre", "")).
			Suffix(filament.When(on(), "suf", "")).
			MaxLength(filament.When(on(), 2, 0)).
			Datalist(filament.When(on(), []string{"On"}, []string{"Off"})).
			Revealable(filament.When(on(), true, false)),
		filament.NewSelect("pick").Options(filament.When(on(),
			[]filament.SelectOption{filament.NewSelectOption("on", "On")},
			[]filament.SelectOption{filament.NewSelectOption("off", "Off")},
		)),
		filament.NewSelect("flex").Options([]filament.SelectOption{filament.NewSelectOption("a", "A")}).
			Multiple(filament.When(on(), true, false)).
			Searchable(filament.When(on(), true, false)),
		filament.NewRepeater("rows").AddActionLabel(filament.When(on(), "Add row", "")).Schema([]filament.Component{
			filament.NewText("").Content(filament.When(filament.State("../../mode").Is("on"), "Row on", "Row off")),
		}),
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
		filament.NewRepeater("orders").Schema([]filament.Component{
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
				SearchOptionsUsing(func(ctx *filament.Context, search string) ([]filament.SelectOption, error) {
					return []filament.SelectOption{filament.NewSelectOption("1", search+" in "+cmp.Or(ctx.String("country"), "-"))}, nil
				}).
				ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
					options := make([]filament.SelectOption, 0, len(values))
					for _, value := range values {
						options = append(options, filament.NewSelectOption(value, "Owner "+value))
					}

					return options, nil
				}),
		}),
		filament.NewSelect("people").Multiple(true).
			SearchOptionsUsing(func(*filament.Context, string) ([]filament.SelectOption, error) {
				return []filament.SelectOption{}, nil
			}).
			ResolveOptionsUsing(func(_ *filament.Context, values []string) ([]filament.SelectOption, error) {
				call := labels.Add(1)
				options := make([]filament.SelectOption, 0, len(values))
				for _, value := range values {
					options = append(options, filament.NewSelectOption(value, fmt.Sprintf("Person %s, call %d", value, call)))
				}

				return options, nil
			}),
		filament.NewText("").Key("labels").Content(func(*filament.Context) (string, error) {
			return fmt.Sprintf("%d labels", labels.Load()), nil
		}),
	)
}

// conformanceCustoms returns a form of custom fields, a custom field with
// items, and custom components with a key, a state path, components from
// Schema, and hidden by a callback.
func conformanceCustoms() *filament.Form {
	return recordingConformanceForm("customs",
		newConformanceStars("score").Required(true).Label("Score").LiveOnBlur().
			AfterStateUpdated(func(ctx *filament.Context) error {
				ctx.Set("summary", encode(ctx.Old)+" to "+encode(ctx.Get("score")))

				return nil
			}),
		filament.NewTextInput("summary"),
		newConformanceChecklist("checks", filament.NewTextInput("entry")).ItemLimit(2),
		filament.NewRepeater("rows").Schema([]filament.Component{newConformanceBag("bag")}),
		newConformanceNode("card", "card", nil).StatePath("card").
			Schema(func(*filament.Context) ([]filament.Component, error) {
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
		filament.NewSection("Outer").AfterStateUpdated(conformanceLog("outer")).Schema([]filament.Component{
			filament.NewSection("Inner").AfterStateUpdated(conformanceLog("inner")).Schema([]filament.Component{
				filament.NewTextInput("a").AfterStateUpdated(conformanceLog("a")),
				filament.NewTextInput("b").AfterStateUpdated(conformanceLog("b")),
			}),
			filament.NewRepeater("rows").AfterStateUpdated(conformanceLog("rows")).Schema([]filament.Component{
				filament.NewSection("Row").AfterStateUpdated(conformanceLog("row")).Schema([]filament.Component{
					filament.NewTextInput("x").AfterStateUpdated(conformanceLog("x")),
				}),
			}),
		}),
		newConformanceNode("wrap", "wrap", nil).AfterStateUpdated(conformanceLog("wrap")).Schema([]filament.Component{
			filament.NewRepeater("list").AfterStateUpdated(conformanceLog("list")).Schema([]filament.Component{filament.NewTextInput("y")}),
		}),
	)
}

// TestEveryConformanceCasePasses runs the shared cases in conformance/cases,
// which Laravel PHP and Laravel Rust run too.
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
