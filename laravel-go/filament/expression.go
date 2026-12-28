package filament

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"regexp"
	"slices"
	"strconv"
	"strings"

	"github.com/filamentphp/filament-laravel-go/internal/fields"
)

// Expression is a setting that an expression works out from the form's state,
// which both the server and the browser evaluate, such as
// State("has_company").IsFilled(). The browser applies it as the user types,
// without a request, and the server applies the same rule each time it
// renders, validates and submits, so the two agree. Pass one to a setter
// instead of a fixed value or a callback. Build one with [State], [Value],
// [When] and [Switch], and combine expressions with [Expression.And],
// [Expression.Or], [Expression.Not], [All] and [Any].
//
// An expression reads only the form's state and the values written into it.
// Work out what only the server knows, such as the user's permissions, while
// building the schema, and write it in as a value. What an expression hides is
// still sent to the browser, which needs it to show it again, so hide what
// the user mustn't see with a callback instead.
type Expression[T any] struct{ node *expressionNode }

type anyExpression interface {
	entrySetting() entrySetting
	binding() *expressionNode
}

// Entries need the same conversion to `T` for both the server result and
// every result branch the browser can select.
func (e Expression[T]) entrySetting() entrySetting {
	return entrySetting{Prop: Prop[any]{expr: e.node}, decode: func(value any) (any, error) {
		return result[T](value)
	}}
}

// Operand is a value that an expression compares: the value at a state path,
// from [State], or a fixed one, from [Value].
type Operand struct{ node *expressionNode }

func (e Operand) binding() *expressionNode       { return e.node }
func (e Expression[T]) binding() *expressionNode { return e.node }

func (e *Expression[T]) mapResults(convert func(any) (any, error)) error {
	if e.node == nil {
		return nil
	}

	node, err := e.node.mapResults(func(value any) (any, error) {
		decoded, err := result[T](value)
		if err != nil {
			return nil, err
		}

		return convert(decoded)
	})
	if err != nil {
		return err
	}
	e.node = node

	return nil
}

func (p Prop[T]) expression() any {
	if p.expr == nil {
		return nil
	}

	return Expression[T]{p.expr}
}

func init() {
	fields.PropExpression = func(setting any) any {
		return setting.(interface{ expression() any }).expression()
	}
	fields.MapExpressionResults = func(expression any, convert func(any) (any, error)) error {
		return expression.(interface {
			mapResults(func(any) (any, error)) error
		}).mapResults(convert)
	}
}

// expressionNode is one operation of an expression: op, and its arguments.
type expressionNode struct {
	op    string
	path  string
	value any
	args  []*expressionNode
	cases []expressionCase
}

type expressionCase struct {
	when any
	then *expressionNode
}

// State returns the value at the state path path, relative to the
// component's container as [Context.Get] reads it, such as a sibling's
// name. Each leading `../` leaves one level, and a leading `/` starts from
// the form.
func State(path string) Operand {
	return Operand{&expressionNode{op: "state", path: path}}
}

// Value returns a fixed value, such as one the server worked out while
// building the schema, which must encode to JSON.
func Value(value any) Operand {
	return Operand{literal(value)}
}

// literal returns value as the browser receives it, so the server compares
// the same JSON, such as a number as a [json.Number].
func literal(value any) *expressionNode {
	raw, err := json.Marshal(value)
	if err != nil {
		panic(fmt.Sprintf("filament: an expression's value %#v doesn't encode to JSON: %v", value, err))
	}

	decoder := json.NewDecoder(bytes.NewReader(raw))
	decoder.UseNumber()

	var decoded any
	_ = decoder.Decode(&decoded)

	return &expressionNode{op: "value", value: decoded}
}

func operation[T any](op string, args ...*expressionNode) Expression[T] {
	return Expression[T]{&expressionNode{op: op, args: args}}
}

// Is reports whether the value equals a literal JSON value or another
// [Operand], without converting between types, so "1" doesn't equal 1.
// An operand pointer is also accepted; a completed [Expression] panics.
func (e Operand) Is(value any) Expression[bool] {
	switch operand := value.(type) {
	case Operand:
		return operation[bool]("eq", e.node, operand.node)
	case *Operand:
		return operation[bool]("eq", e.node, operand.node)
	case anyExpression:
		panic("filament: comparison arguments must be literal JSON values or operands, not expressions")
	}

	return operation[bool]("eq", e.node, literal(value))
}

// IsNot reports the opposite of [Operand.Is].
func (e Operand) IsNot(value any) Expression[bool] { return e.Is(value).Not() }

// IsIn reports whether the value equals one of values, or, for a list,
// such as a multiple select's, whether it holds one of them.
func (e Operand) IsIn(values ...any) Expression[bool] {
	return operation[bool]("in", e.node, literal(append([]any{}, values...)))
}

// IsNotIn reports the opposite of [Operand.IsIn].
func (e Operand) IsNotIn(values ...any) Expression[bool] { return e.IsIn(values...).Not() }

// IsGreaterThan reports whether the value is a number greater than value, or text
// written as one, such as a text input's "12.5". Anything else is never
// greater or less.
func (e Operand) IsGreaterThan(value float64) Expression[bool] {
	return operation[bool]("gt", e.node, literal(value))
}

// IsLessThan reports whether the value is a number less than value.
func (e Operand) IsLessThan(value float64) Expression[bool] {
	return operation[bool]("lt", e.node, literal(value))
}

// IsFilled reports whether the value isn't blank: not null, text of only
// whitespace, or an empty list or object, as a required field needs.
func (e Operand) IsFilled() Expression[bool] { return operation[bool]("filled", e.node) }

// IsBlank reports whether the value is blank, the opposite of [Operand.IsFilled].
func (e Operand) IsBlank() Expression[bool] { return e.IsFilled().Not() }

// IsTrue reports whether the value is true, such as a checked checkbox's.
func (e Operand) IsTrue() Expression[bool] { return e.Is(true) }

// Not reports the opposite of the expression.
func (e Expression[T]) Not() Expression[bool] { return operation[bool]("not", e.node) }

// And reports whether both expressions evaluate to true, without truthy conversion.
func (e Expression[T]) And(expression Expression[bool]) Expression[bool] {
	return operation[bool]("all", e.node, expression.node)
}

// Or reports whether either expression evaluates to true, without truthy conversion.
func (e Expression[T]) Or(expression Expression[bool]) Expression[bool] {
	return operation[bool]("any", e.node, expression.node)
}

// All reports whether every expression holds.
func All(expressions ...Expression[bool]) Expression[bool] {
	return operation[bool]("all", expressionNodes(expressions)...)
}

// Any reports whether at least one expression holds.
func Any(expressions ...Expression[bool]) Expression[bool] {
	return operation[bool]("any", expressionNodes(expressions)...)
}

func expressionNodes[T any](expressions []Expression[T]) []*expressionNode {
	result := make([]*expressionNode, len(expressions))
	for index, expression := range expressions {
		result[index] = expression.node
	}

	return result
}

// Keep option results until their labels can use the request's locale.
// Comparison operands and switch keys always go through literal instead.
func resultLiteral(value any) *expressionNode {
	if options, ok := value.([]SelectOption); ok {
		return &expressionNode{op: "value", value: cloneSelectOptions(options)}
	}

	return literal(value)
}

// When returns then while expression holds, and otherwise when it doesn't,
// such as a label that follows a checkbox.
func When[T any](expression Expression[bool], then, otherwise T) Expression[T] {
	return operation[T]("if", expression.node, resultLiteral(then), resultLiteral(otherwise))
}

// SwitchCase is one case of a [Switch], made with [Case].
type SwitchCase[T any] struct {
	when any
	then T
}

// Case returns then while the subject of its [Switch] equals when, as
// [Operand.Is] compares literal values.
func Case[T any](when any, then T) SwitchCase[T] { return SwitchCase[T]{when: when, then: then} }

// Switch returns the value of the first case whose value the subject equals,
// or otherwise, such as an input type for each contact method:
//
//	import (
//		"github.com/filamentphp/filament-laravel-go"
//		"github.com/filamentphp/filament-laravel-go/forms"
//	)
//
//	filament.Switch(
//		filament.State("contact_by"),
//		forms.InputTypeEmail,
//		filament.Case("phone", forms.InputTypeTel),
//	)
func Switch[T any](subject Operand, otherwise T, cases ...SwitchCase[T]) Expression[T] {
	node := &expressionNode{op: "switch", args: []*expressionNode{subject.node, resultLiteral(otherwise)}}
	for _, entry := range cases {
		node.cases = append(node.cases, expressionCase{when: literal(entry.when).value, then: resultLiteral(entry.then)})
	}

	return Expression[T]{node}
}

// MarshalJSON encodes the operation as the browser receives it, as
// `ExpressionNode` in `ui/core/contract.ts` types it.
func (n *expressionNode) MarshalJSON() ([]byte, error) {
	switch n.op {
	case "state":
		return json.Marshal(map[string]any{"state": n.path})
	case "value":
		return json.Marshal(map[string]any{"value": n.value})
	case "filled", "not":
		return json.Marshal(map[string]any{n.op: n.args[0]})
	case "switch":
		cases := make([][2]any, len(n.cases))
		for index, entry := range n.cases {
			cases[index] = [2]any{entry.when, entry.then}
		}

		return json.Marshal(map[string]any{"switch": n.args[0], "cases": cases, "otherwise": n.args[1]})
	}

	return json.Marshal(map[string]any{n.op: n.args})
}

// Only map result literals, including branches the browser may select later.
// Conditions, switch subjects and case keys keep their original JSON values.
func (n *expressionNode) mapResults(convert func(any) (any, error)) (*expressionNode, error) {
	switch n.op {
	case "value":
		value, err := convert(n.value)

		return &expressionNode{op: "value", value: value}, err
	case "if", "switch":
		copied := *n
		copied.args = slices.Clone(n.args)
		for index := 1; index < len(n.args); index++ {
			branch, err := n.args[index].mapResults(convert)
			if err != nil {
				return nil, err
			}
			copied.args[index] = branch
		}
		copied.cases = slices.Clone(n.cases)
		for index, entry := range n.cases {
			branch, err := entry.then.mapResults(convert)
			if err != nil {
				return nil, err
			}
			copied.cases[index].then = branch
		}

		return &copied, nil
	}

	return n, nil
}

// absolute returns a copy whose state paths are absolute in the form, for
// a component in the container with the state path levels container, so the
// browser reads them without knowing where the component is.
func (n *expressionNode) absolute(container []string) *expressionNode {
	return n.mapPaths(func(path string) string { return relative(container, nil, path) })
}

// mapPaths returns a copy with each state path converted.
func (n *expressionNode) mapPaths(convert func(path string) string) *expressionNode {
	copied := *n

	if n.op == "state" {
		copied.path = convert(n.path)

		return &copied
	}

	copied.args = make([]*expressionNode, len(n.args))
	for index, arg := range n.args {
		copied.args[index] = arg.mapPaths(convert)
	}

	return &copied
}

// evaluate returns the expression's JSON result for the values ctx.State
// holds, reading state paths relative to ctx's container.
func (n *expressionNode) evaluate(ctx *Context) any {
	switch n.op {
	case "state":
		// The browser gets no value for a field hidden by a fixed value or
		// a callback, so it reads nil, and so does the server. Callbacks
		// still read the value.
		path := relative(ctx.where.container, nil, n.path)
		if tree := ctx.where.tree; tree != nil {
			// A hidden callback that fails here fails the request later in `own()`.
			shown, err := tree.browserPaths(ctx, ctx.State)
			if err != nil {
				return nil
			}
			if selector, ok := shown.selectors[path]; ok {
				item, _ := getPath(ctx.State, selector.itemPath)
				values, _ := item.(map[string]any)

				return jsonValue(values[selector.identity])
			}
			if !shown.fields[path] {
				return nil
			}
		}

		return jsonValue(ctx.State.Get(path))
	case "value":
		if options, ok := n.value.([]SelectOption); ok {
			// Expressions still return the browser's string keys, not typed constants.
			return decodedJSON(resolveSelectOptions(ctx, options))
		}

		return n.value
	case "eq":
		return sameJSON(n.args[0].evaluate(ctx), n.args[1].evaluate(ctx))
	case "in":
		value, options := n.args[0].evaluate(ctx), n.args[1].evaluate(ctx)
		list, _ := options.([]any)
		held, isList := value.([]any)
		if !isList {
			held = []any{value}
		}

		for _, item := range held {
			for _, option := range list {
				if sameJSON(item, option) {
					return true
				}
			}
		}

		return false
	case "gt", "lt":
		left, leftOK := number(n.args[0].evaluate(ctx))
		right, rightOK := number(n.args[1].evaluate(ctx))
		if !leftOK || !rightOK {
			return false
		}

		if n.op == "gt" {
			return left > right
		}

		return left < right
	case "filled":
		return !blank(n.args[0].evaluate(ctx))
	case "not":
		return n.args[0].evaluate(ctx) != true
	case "all":
		for _, arg := range n.args {
			if arg.evaluate(ctx) != true {
				return false
			}
		}

		return true
	case "any":
		for _, arg := range n.args {
			if arg.evaluate(ctx) == true {
				return true
			}
		}

		return false
	case "if":
		if n.args[0].evaluate(ctx) == true {
			return n.args[1].evaluate(ctx)
		}

		return n.args[2].evaluate(ctx)
	case "switch":
		subject := n.args[0].evaluate(ctx)
		for _, entry := range n.cases {
			if sameJSON(subject, entry.when) {
				return entry.then.evaluate(ctx)
			}
		}

		return n.args[1].evaluate(ctx)
	}

	panic("filament: unknown expression " + n.op)
}

// result converts the expression's JSON result to T, the setting's type.
func result[T any](value any) (T, error) {
	var typed T

	if converted, ok := value.(T); ok {
		return converted, nil
	}

	raw, err := json.Marshal(value)
	if err == nil {
		err = json.Unmarshal(raw, &typed)
	}

	return typed, err
}

// jsonValue returns a state value as the browser holds it: items as the
// list of their keys, and numbers as [json.Number].
func jsonValue(value any) any {
	if items, ok := value.(Items); ok {
		keys := make([]any, len(items))
		for index, item := range items {
			keys[index] = item.Key
		}

		return keys
	}

	return decodedJSON(value)
}

// decodedJSON returns value as it encodes to JSON and decodes again, with
// numbers as [json.Number]. Lists and objects, which the state holds most,
// convert value by value, without encoding the others.
func decodedJSON(value any) any {
	switch value := value.(type) {
	case nil, string, bool, json.Number:
		return value
	case []any:
		if value == nil {
			return nil
		}

		decoded := make([]any, len(value))
		for index, element := range value {
			decoded[index] = decodedJSON(element)
		}

		return decoded
	case map[string]any:
		if value == nil {
			return nil
		}

		decoded := make(map[string]any, len(value))
		for name, element := range value {
			decoded[name] = decodedJSON(element)
		}

		return decoded
	}

	return literal(value).value
}

// sameJSON reports whether two decoded JSON values are equal, comparing
// numbers by value, so 1 equals 1.0.
func sameJSON(left, right any) bool {
	if leftNumber, ok := left.(json.Number); ok {
		rightNumber, ok := right.(json.Number)
		if !ok {
			return false
		}

		a, aOK := number(leftNumber)
		b, bOK := number(rightNumber)

		return aOK && bOK && a == b
	}

	switch left := left.(type) {
	case []any:
		right, ok := right.([]any)
		if !ok || len(left) != len(right) {
			return false
		}

		for index := range left {
			if !sameJSON(left[index], right[index]) {
				return false
			}
		}

		return true
	case map[string]any:
		right, ok := right.(map[string]any)
		if !ok || len(left) != len(right) {
			return false
		}

		for key, value := range left {
			other, ok := right[key]
			if !ok || !sameJSON(value, other) {
				return false
			}
		}

		return true
	}

	return left == right
}

// number returns the value of a JSON number, or of text written as a
// decimal number such as "-12.5", which is how a text input holds one. Both
// are 64-bit floats, as in the browser.
func number(value any) (float64, bool) {
	var text string

	switch value := value.(type) {
	case json.Number:
		text = string(value)
	case string:
		if !decimal.MatchString(value) {
			return 0, false
		}

		text = value
	default:
		return 0, false
	}

	// A number too large for a float64 is ±Inf, as Rust and the browser
	// read it, rather than no number.
	parsed, err := strconv.ParseFloat(text, 64)

	return parsed, err == nil || errors.Is(err, strconv.ErrRange)
}

var decimal = regexp.MustCompile(`^-?[0-9]+(\.[0-9]+)?$`)

// blank reports whether a JSON value is blank: nil, text of only
// whitespace, or an empty list or map, which a required field rejects and
// `IsFilled()` is false for.
func blank(value any) bool {
	switch value := value.(type) {
	case nil:
		return true
	case string:
		return strings.TrimSpace(value) == ""
	case []any:
		return len(value) == 0
	case map[string]any:
		return len(value) == 0
	}

	// A value a hook set with a Go type, such as `[]string{}`, a named
	// string type, or a nil pointer.
	switch reflected := reflect.ValueOf(value); reflected.Kind() {
	case reflect.Slice, reflect.Map, reflect.String:
		return reflected.Len() == 0
	case reflect.Pointer:
		return reflected.IsNil()
	}

	return false
}
