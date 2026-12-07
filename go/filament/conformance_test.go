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
	"testing"

	"github.com/santhosh-tekuri/jsonschema/v6"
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
		WithSchema(
			filament.NewSection("Profile").Description("Who you are").WithSchema(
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
			filament.NewTextInput("city").Live(true).WithAfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("summary", "Lives in "+ctx.State.String("city"))

				return nil
			}),
			filament.NewTextInput("summary"),
			filament.NewRepeater("members").WithSchema(filament.NewTextInput("name").Required(true)),
			filament.NewSection("Locked").WithKey("locked").Disabled(true).WithSchema(
				filament.NewRepeater("archived").WithSchema(filament.NewTextInput("name")),
			),
		)

	// Edge cases of fields, kept out of form so its cases don't depend on them.
	edges := filament.NewForm("edges").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		WithSchema(
			filament.NewRepeater("bare").AddLabel(""),
			filament.NewRepeater("members").WithSchema(filament.NewTextInput("name")),
			filament.NewTextInput("trigger").WithAfterStateUpdated(func(ctx *filament.Context) error {
				ctx.State.Set("members", []any{"a", "b"})
				ctx.State.Set("members.a.name", "Ada")

				return nil
			}),
			filament.NewTextInput("watch").WithAfterStateUpdated(func(ctx *filament.Context) error {
				kind := "not text"
				if _, ok := ctx.Old.(string); ok {
					kind = "text"
				}

				ctx.State.Set("seen", kind)

				return nil
			}),
			filament.NewTextInput("seen"),
		)

	// Settings that conditions work out from the form's state, in the browser
	// and on the server.
	conditions := filament.NewForm("conditions").
		Submit(func(*filament.Context, map[string]any) error { return nil }).
		WithSchema(
			filament.NewSelect("contact_by").Options([]filament.SelectOption{filament.NewSelectOption("email", "Email"), filament.NewSelectOption("phone", "Phone")}),
			filament.NewTextInput("contact").
				Label(filament.When(filament.State("contact_by").Eq("phone"), "Phone number", "Email address")).
				InputType(filament.Switch(filament.State("contact_by"), filament.InputTypeEmail, filament.Case("phone", filament.InputTypeTel))).
				Required(filament.State("contact_by").Filled()),
			filament.NewTextInput("company"),
			filament.NewSection("Company").WithKey("company_details").
				Visible(filament.State("company").Filled()).
				WithSchema(filament.NewTextInput("vat").Required(true)),
			filament.NewTextInput("age"),
			filament.NewTextInput("guardian").Hidden(filament.State("age").Gt(17)).Required(true),
			filament.NewRepeater("rows").WithSchema(
				filament.NewTextInput("qty"),
				filament.NewTextInput("note").Visible(filament.State("qty").Gt(0)).Required(true),
			),
			filament.NewTextInput("lock"),
			filament.NewSection("Locks").WithKey("locks").
				Disabled(filament.State("lock").Eq("yes")).
				WithSchema(filament.NewTextInput("locked_name").Required(true)),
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

	return filament.NewPanel("admin").Pages(
		filament.NewPage("conformance").Title("Conformance").WithSchema(filament.NewText("Fill in the form."), form, edges, conditions),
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
