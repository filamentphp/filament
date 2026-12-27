package filament_test

import (
	"context"
	"encoding/json"
	"fmt"
	"testing"

	"github.com/filamentphp/filament-laravel-go"
	"github.com/filamentphp/filament-laravel-go/forms"
	"github.com/filamentphp/filament-laravel-go/schemas"
)

func TestAnyPropsResolveCallbacksAndExpressionsBeforeFixedValues(t *testing.T) {
	ctx := &filament.Context{Context: t.Context(), State: filament.NewFormState(map[string]any{"name": "Ada"})}
	for name, setting := range map[string]any{
		"callback":   func(ctx *filament.Context) (any, error) { return ctx.Get("name"), nil },
		"expression": filament.When[any](filament.State("name").Is("Ada"), "Ada", "Unknown"),
	} {
		prop := filament.NewProp[any](setting)
		if _, fixed := prop.Value(); fixed {
			t.Errorf("%s treated as fixed", name)
		}
		if value, err := prop.Resolve(ctx); err != nil || value != "Ada" {
			t.Errorf("%s got %v, %v, want Ada, nil", name, value, err)
		}
	}
}

func TestExpressionsCompareLiteralJSONAndOperandValues(t *testing.T) {
	other := filament.State("other")
	country := filament.State("country")

	for _, test := range []struct {
		name       string
		expression filament.Expression[bool]
		want       bool
	}{
		{"equal literals", filament.Value("company").Is("company"), true},
		{"different literals", filament.Value("company").Is("person"), false},
		{"numeric equality", filament.Value(1).Is(1.0), true},
		{"no type conversion", filament.Value("1").Is(1), false},
		{"null equality", filament.Value(nil).Is(nil), true},
		{"literal object", filament.Value(map[string]any{"state": "company"}).Is(map[string]any{"state": "company"}), true},
		{"literal list", filament.Value([]any{1, "company"}).Is([]any{1.0, "company"}), true},
		{"value operand", filament.Value(1).Is(filament.Value(1.0)), true},
		{"state operands", filament.State("type").Is(filament.State("other")), true},
		{"different state operands", filament.State("type").Is(filament.State("country")), false},
		{"state operand pointer", filament.State("type").Is(&other), true},
		{"different state operand pointer", filament.State("type").Is(&country), false},
		{"negative state operand pointer", filament.State("type").IsNot(&other), false},
		{"state and literal operand", filament.State("type").Is(filament.Value("company")), true},
		{"negative literal equal", filament.State("type").IsNot("company"), false},
		{"negative literal different", filament.State("type").IsNot("person"), true},
		{"negative operand equal", filament.State("type").IsNot(filament.State("other")), false},
		{"negative operand different", filament.State("type").IsNot(filament.State("country")), true},
		{"scalar membership", filament.Value("gb").IsIn("fr", "gb"), true},
		{"list membership", filament.Value([]string{"gb", "de"}).IsIn("fr", "gb"), true},
		{"negative scalar membership", filament.Value("de").IsNotIn("fr", "gb"), true},
		{"negative matching membership", filament.Value("gb").IsNotIn("fr", "gb"), false},
		{"negative list membership", filament.Value([]string{"gb", "de"}).IsNotIn("fr", "gb"), false},
		{"negative unmatched list", filament.Value([]string{"de"}).IsNotIn("fr", "gb"), true},
		{"empty membership", filament.Value("gb").IsIn(), false},
		{"negative empty membership", filament.Value("gb").IsNotIn(), true},
		{"empty list membership", filament.Value([]string{}).IsNotIn("gb"), true},
		{"greater numeric text", filament.Value("12.5").IsGreaterThan(12), true},
		{"less numeric text", filament.Value("12.5").IsLessThan(13), true},
		{"filled zero", filament.Value(0).IsFilled(), true},
		{"blank whitespace", filament.Value(" \t").IsBlank(), true},
		{"strict true", filament.Value("true").IsTrue(), false},
	} {
		t.Run(test.name, func(t *testing.T) {
			ctx := &filament.Context{Context: context.Background(), State: filament.NewFormState(map[string]any{
				"type": "company", "other": "company", "country": "gb",
			})}
			got, err := filament.NewProp[bool](test.expression).Resolve(ctx)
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
	expression := filament.State("enabled").IsFilled()
	for _, argument := range []any{expression, &expression, filament.When(filament.All(), "yes", "no")} {
		for _, compare := range []func(any) filament.Expression[bool]{filament.State("other").Is, filament.State("other").IsNot} {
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
					first := filament.Value(left).IsTrue()
					second := filament.Value(middle).IsTrue()
					third := filament.Value(right).IsTrue()
					for _, test := range []struct {
						expression filament.Expression[bool]
						want       bool
					}{
						{first.And(second), left && middle},
						{first.Or(second), left || middle},
						{first.Or(second).And(third), (left || middle) && right},
						{first.Or(second.And(third)), left || (middle && right)},
						{first.And(filament.Any(second, third)), left && (middle || right)},
						{filament.All(first, second).Or(third).Not(), (!left || !middle) && !right},
						{first, left},
						{second, middle},
						{third, right},
					} {
						got, err := filament.NewProp[bool](test.expression).Resolve(&filament.Context{Context: context.Background()})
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
			expression := filament.When(filament.All(), value, value)
			for _, test := range []struct {
				expression filament.Expression[bool]
				want       bool
			}{
				{expression.And(filament.All()), value == true},
				{expression.And(filament.Any()), false},
				{expression.Or(filament.Any()), value == true},
				{expression.Or(filament.All()), true},
				{expression.Not(), value != true},
			} {
				got, err := filament.NewProp[bool](test.expression).Resolve(&filament.Context{Context: context.Background()})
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
	base := filament.State("country").Is("gb")
	comparison := filament.State("country").IsNot(filament.State("other"))
	expression := base.And(comparison).Or(filament.State("country").IsNotIn("fr", "de"))
	client := newPage(t, forms.NewForm("form").Schema([]filament.Component{
		schemas.NewSection("Billing").Key("billing").StatePath("billing").Schema([]filament.Component{
			forms.NewTextInput("country").Default("gb").Required(expression),
			forms.NewTextInput("other").Default("gb"),
		}),
		schemas.NewSection("Shipping").Key("shipping").StatePath("shipping").Schema([]filament.Component{
			forms.NewTextInput("country").Default("fr").Required(expression),
			forms.NewTextInput("other").Default("fr"),
		}),
		forms.NewTextInput("country").Default("gb").Required(base),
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
