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
			plans, amounts, concealed, crowded, busy, secrets, teams,
		),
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
