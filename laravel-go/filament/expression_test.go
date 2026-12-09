package filamentlaravel_test

import (
	"context"
	"encoding/json"
	"fmt"
	"testing"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
)

func TestExpressionsCompareLiteralJSONAndOperandValues(t *testing.T) {
	other := filamentlaravel.State("other")
	country := filamentlaravel.State("country")

	for _, test := range []struct {
		name       string
		expression filamentlaravel.Expression[bool]
		want       bool
	}{
		{"equal literals", filamentlaravel.Value("company").Is("company"), true},
		{"different literals", filamentlaravel.Value("company").Is("person"), false},
		{"numeric equality", filamentlaravel.Value(1).Is(1.0), true},
		{"no type conversion", filamentlaravel.Value("1").Is(1), false},
		{"null equality", filamentlaravel.Value(nil).Is(nil), true},
		{"literal object", filamentlaravel.Value(map[string]any{"state": "company"}).Is(map[string]any{"state": "company"}), true},
		{"literal list", filamentlaravel.Value([]any{1, "company"}).Is([]any{1.0, "company"}), true},
		{"value operand", filamentlaravel.Value(1).Is(filamentlaravel.Value(1.0)), true},
		{"state operands", filamentlaravel.State("type").Is(filamentlaravel.State("other")), true},
		{"different state operands", filamentlaravel.State("type").Is(filamentlaravel.State("country")), false},
		{"state operand pointer", filamentlaravel.State("type").Is(&other), true},
		{"different state operand pointer", filamentlaravel.State("type").Is(&country), false},
		{"negative state operand pointer", filamentlaravel.State("type").IsNot(&other), false},
		{"state and literal operand", filamentlaravel.State("type").Is(filamentlaravel.Value("company")), true},
		{"negative literal equal", filamentlaravel.State("type").IsNot("company"), false},
		{"negative literal different", filamentlaravel.State("type").IsNot("person"), true},
		{"negative operand equal", filamentlaravel.State("type").IsNot(filamentlaravel.State("other")), false},
		{"negative operand different", filamentlaravel.State("type").IsNot(filamentlaravel.State("country")), true},
		{"scalar membership", filamentlaravel.Value("gb").IsIn("fr", "gb"), true},
		{"list membership", filamentlaravel.Value([]string{"gb", "de"}).IsIn("fr", "gb"), true},
		{"negative scalar membership", filamentlaravel.Value("de").IsNotIn("fr", "gb"), true},
		{"negative matching membership", filamentlaravel.Value("gb").IsNotIn("fr", "gb"), false},
		{"negative list membership", filamentlaravel.Value([]string{"gb", "de"}).IsNotIn("fr", "gb"), false},
		{"negative unmatched list", filamentlaravel.Value([]string{"de"}).IsNotIn("fr", "gb"), true},
		{"empty membership", filamentlaravel.Value("gb").IsIn(), false},
		{"negative empty membership", filamentlaravel.Value("gb").IsNotIn(), true},
		{"empty list membership", filamentlaravel.Value([]string{}).IsNotIn("gb"), true},
		{"greater numeric text", filamentlaravel.Value("12.5").IsGreaterThan(12), true},
		{"less numeric text", filamentlaravel.Value("12.5").IsLessThan(13), true},
		{"filled zero", filamentlaravel.Value(0).IsFilled(), true},
		{"blank whitespace", filamentlaravel.Value(" \t").IsBlank(), true},
		{"strict true", filamentlaravel.Value("true").IsTrue(), false},
	} {
		t.Run(test.name, func(t *testing.T) {
			ctx := &filamentlaravel.Context{Context: context.Background(), State: filamentlaravel.NewFormState(map[string]any{
				"type": "company", "other": "company", "country": "gb",
			})}
			got, err := filamentlaravel.NewProp[bool](test.expression).Resolve(ctx)
			if err != nil {
				t.Fatal(err)
			}
			if got != test.want {
				t.Fatalf("got %v, want %v", got, test.want)
			}
		})
	}
}

func TestExpressionsRejectCompletedExpressionsAsComparisonArguments(t *testing.T) {
	expression := filamentlaravel.State("enabled").IsFilled()
	for _, argument := range []any{expression, &expression, filamentlaravel.When(filamentlaravel.All(), "yes", "no")} {
		for _, compare := range []func(any) filamentlaravel.Expression[bool]{filamentlaravel.State("other").Is, filamentlaravel.State("other").IsNot} {
			func() {
				defer func() {
					if recover() == nil {
						t.Errorf("a completed %T comparison argument did not panic", argument)
					}
				}()
				compare(argument)
			}()
		}
	}
}

func TestExpressionsChainAndGroupCompletedRulesWithoutChangingThem(t *testing.T) {
	for _, left := range []bool{false, true} {
		for _, middle := range []bool{false, true} {
			for _, right := range []bool{false, true} {
				t.Run(fmt.Sprintf("%v/%v/%v", left, middle, right), func(t *testing.T) {
					first := filamentlaravel.Value(left).IsTrue()
					second := filamentlaravel.Value(middle).IsTrue()
					third := filamentlaravel.Value(right).IsTrue()
					for _, test := range []struct {
						expression filamentlaravel.Expression[bool]
						want       bool
					}{
						{first.And(second), left && middle},
						{first.Or(second), left || middle},
						{first.Or(second).And(third), (left || middle) && right},
						{first.Or(second.And(third)), left || (middle && right)},
						{first.And(filamentlaravel.Any(second, third)), left && (middle || right)},
						{filamentlaravel.All(first, second).Or(third).Not(), (!left || !middle) && !right},
						{first, left},
						{second, middle},
						{third, right},
					} {
						got, err := filamentlaravel.NewProp[bool](test.expression).Resolve(&filamentlaravel.Context{Context: context.Background()})
						if err != nil {
							t.Fatal(err)
						}
						if got != test.want {
							t.Fatalf("got %v, want %v", got, test.want)
						}
					}
				})
			}
		}
	}
}

func TestExpressionsUseStrictTrueForGenericLogicReceivers(t *testing.T) {
	for _, value := range []any{true, false, nil, "true", "false", "", 1, 0, []any{true}, map[string]any{"value": true}} {
		t.Run(fmt.Sprintf("%T/%v", value, value), func(t *testing.T) {
			expression := filamentlaravel.When(filamentlaravel.All(), value, value)
			for _, test := range []struct {
				expression filamentlaravel.Expression[bool]
				want       bool
			}{
				{expression.And(filamentlaravel.All()), value == true},
				{expression.And(filamentlaravel.Any()), false},
				{expression.Or(filamentlaravel.Any()), value == true},
				{expression.Or(filamentlaravel.All()), true},
				{expression.Not(), value != true},
			} {
				got, err := filamentlaravel.NewProp[bool](test.expression).Resolve(&filamentlaravel.Context{Context: context.Background()})
				if err != nil {
					t.Fatal(err)
				}
				if got != test.want {
					t.Fatalf("got %v, want %v", got, test.want)
				}
			}
		})
	}
}

func TestExpressionBuildersPreserveWireOperationsAndReusableRelativePaths(t *testing.T) {
	base := filamentlaravel.State("country").Is("gb")
	comparison := filamentlaravel.State("country").IsNot(filamentlaravel.State("other"))
	expression := base.And(comparison).Or(filamentlaravel.State("country").IsNotIn("fr", "de"))
	client := newPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
		filamentlaravel.NewSection("Billing").Key("billing").StatePath("billing").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("country").Default("gb").Required(expression),
			filamentlaravel.NewTextInput("other").Default("gb"),
		}),
		filamentlaravel.NewSection("Shipping").Key("shipping").StatePath("shipping").Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("country").Default("fr").Required(expression),
			filamentlaravel.NewTextInput("other").Default("fr"),
		}),
		filamentlaravel.NewTextInput("country").Default("gb").Required(base),
	}))

	response := client.Get(editPage)
	response.AssertProp("page.schema.0.schema.0.schema.0.props.required", true).
		AssertProp("page.schema.0.schema.1.schema.0.props.required", false).
		AssertProp("page.schema.0.schema.2.props.required", true)

	for index, scope := range []string{"billing", "shipping"} {
		var want any
		if err := json.Unmarshal(fmt.Appendf(nil, `{"any":[{"all":[{"eq":[{"state":"%s.country"},{"value":"gb"}]},{"not":{"eq":[{"state":"%s.country"},{"state":"%s.other"}]}}]},{"not":{"in":[{"state":"%s.country"},{"value":["fr","de"]}]}}]}`, scope, scope, scope, scope), &want); err != nil {
			t.Fatal(err)
		}
		response.AssertProp(fmt.Sprintf("page.schema.0.schema.%d.schema.0.expressions.required", index), want)
	}
	response.AssertProp("page.schema.0.schema.2.expressions.required.eq.0.state", "country")
}
