package filament

import (
	"encoding/json"
	"log/slog"
	"reflect"
	"slices"
	"strings"
	"time"

	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// Node is one component of a schema, as the frontend receives it: the Type
// that selects its React component, the absolute Key of a form, a field or a
// component with a key, whether it's Hidden, that component's Props, and any
// child components. Pages set Key themselves.
type Node struct {
	Type   string `json:"type"`
	Key    string `json:"key,omitempty"`
	Hidden bool   `json:"hidden,omitzero"`
	// HiddenWhen is the [Expr] that hides the component in the browser as
	// the user changes the form, and Expressions those of its props, by
	// name. The form sets them.
	HiddenWhen  *exprNode            `json:"hiddenWhen,omitempty"`
	Props       any                  `json:"props"`
	Expressions map[string]*exprNode `json:"expressions,omitempty"`
	Schema      []Node               `json:"schema,omitempty"`
}

// Component is anything that can appear in a schema, such as a [Section] or
// [Text]. A custom component returns a [Node] with its own Type.
type Component interface {
	Node() Node
}

// Renderer is a component whose node depends on the request or on the values
// of the form around it, such as a select whose options come from a callback.
// Each time a page renders, it calls Render instead of the component's Node,
// with a [Context] whose State is a copy of the form's state, which is
// empty outside a form. The page renders the components inside it, which
// its [ComponentBase] sets, into the returned node's Schema.
type Renderer interface {
	Render(ctx *Context) (Node, error)
}

// MethodComponent is a component with methods that its React component
// calls on the server after the page renders, such as to load data as the
// user types. Requests address them by the component's absolute key, which
// the frontend receives as the node's Key, so it needs a key, which a
// [ComponentBase]'s Key sets, as a field's name gives it one. Methods made
// with [NewMethod] only read: they may run alongside the form's other
// requests, so changes to ctx.State are dropped, the user's pending changes
// stay pending, and nothing renders again. Those made with [NewWriteMethod]
// change the form's state.
type MethodComponent interface {
	Component
	Methods() map[string]Method
}

// Method is a method of a [MethodComponent]. Make one with [NewMethod],
// or [NewWriteMethod] for one that changes the form's state.
type Method struct {
	call   func(ctx *Context, arguments map[string]any) (any, error)
	writes bool
}

// NewMethod returns a method that receives a [Context], whose State holds the
// values of the form around the component (empty outside a form), and the
// JSON arguments the browser sent, decoded into Arguments; a method without
// arguments takes struct{}. Arguments that don't decode, or that leave out a
// field that isn't a pointer or tagged omitempty or omitzero, fail with a
// 422. The
// browser receives the Result as JSON, and the values of the form that the
// method changed in ctx.State.
//
// ctx.State and the arguments come from the browser without validation, so
// authorize the user with ctx before querying with them.
func NewMethod[Arguments, Result any](method func(ctx *Context, arguments Arguments) (Result, error)) Method {
	return Method{call: func(ctx *Context, input map[string]any) (any, error) {
		var arguments Arguments

		raw, err := json.Marshal(input)
		if err != nil {
			return nil, err
		}

		// What didn't fit stays in the log, since it describes the method's
		// types.
		if err := json.Unmarshal(raw, &arguments); err != nil {
			slog.DebugContext(ctx, "A component method's arguments are invalid.", "error", err)

			return nil, invalidArguments("arguments", "The arguments are invalid.")
		}

		if missing := missingArgument(input, reflect.TypeFor[Arguments]()); missing != "" {
			slog.DebugContext(ctx, "A component method's arguments are invalid.", "missing", missing)

			return nil, invalidArguments("arguments", "The arguments are invalid.")
		}

		return method(ctx, arguments)
	}}
}

// NewWriteMethod returns a method that changes the form's state, such as to
// fill fields from a template. Like [NewMethod]'s, it takes the JSON
// arguments the browser sent. It runs in turn with the form's other changes:
// the hooks of the user's pending changes run first, then the method, which
// sets values through ctx.Set or ctx.State, then the hooks of the components
// around it. The browser receives the values that changed and the form
// rendered again. A disabled field's writing method fails with a 403, and
// outside a form it has no values to change.
func NewWriteMethod[Arguments, Result any](method func(ctx *Context, arguments Arguments) (Result, error)) Method {
	written := NewMethod(method)
	written.writes = true

	return written
}

// afterStateUpdated is the name of a form's method that the browser calls to
// send the user's changes, and submit the one that submits the form.
const (
	afterStateUpdated = "afterStateUpdated"
	submit            = "submit"
)

// missingArgument returns the JSON name of a field of the struct arguments
// that input doesn't hold, or holds as a value that doesn't fit, or "" when it
// holds them all, as serde requires a Rust method's fields. A pointer field,
// or one tagged omitempty or omitzero, is optional, and an embedded struct's
// fields count as the struct's own, as encoding/json promotes them.
func missingArgument(input map[string]any, arguments reflect.Type) string {
	if arguments.Kind() != reflect.Struct {
		return ""
	}

	for field := range arguments.Fields() {
		tag := field.Tag.Get("json")
		name, options, _ := strings.Cut(tag, ",")

		if name == "-" && options == "" {
			continue
		}

		if field.Anonymous && name == "" && field.Type.Kind() == reflect.Struct {
			if missing := missingArgument(input, field.Type); missing != "" {
				return missing
			}

			continue
		}

		if !field.IsExported() {
			continue
		}

		if name == "" {
			name = field.Name
		}

		value, given := argument(input, name)

		if !given {
			if field.Type.Kind() == reflect.Pointer || slices.ContainsFunc(strings.Split(options, ","), func(option string) bool {
				return option == "omitempty" || option == "omitzero"
			}) {
				continue
			}

			return name
		}

		if !fits(value, field.Type) {
			return name
		}
	}

	return ""
}

// fits reports whether value, which encoding/json decoded into the type
// already, fits it as serde requires, at any depth: only a pointer, an
// interface such as any, or a type with its own UnmarshalJSON other than
// time.Time holds a null, as only an Option, a serde_json::Value or a custom
// Deserialize does in Rust; a struct needs its required fields, and an array
// its length.
func fits(value any, typ reflect.Type) bool {
	if typ.Kind() == reflect.Pointer {
		return value == nil || fits(value, typ.Elem())
	}

	// A type that decodes itself, such as json.RawMessage, decides what it
	// accepts, as a custom Deserialize does in Rust, except a time.Time, which
	// leaves a null as the zero time where a Rust date rejects it.
	if typ.Kind() == reflect.Interface || typ != reflect.TypeFor[time.Time]() && reflect.PointerTo(typ).Implements(reflect.TypeFor[json.Unmarshaler]()) {
		return true
	}

	if value == nil {
		return false
	}

	switch value := value.(type) {
	case map[string]any:
		switch typ.Kind() {
		case reflect.Struct:
			return missingArgument(value, typ) == ""
		case reflect.Map:
			for _, element := range value {
				if !fits(element, typ.Elem()) {
					return false
				}
			}
		}
	case []any:
		if typ.Kind() == reflect.Array && len(value) != typ.Len() {
			return false
		}

		if typ.Kind() == reflect.Slice || typ.Kind() == reflect.Array {
			for _, element := range value {
				if !fits(element, typ.Elem()) {
					return false
				}
			}
		}
	}

	return true
}

// argument returns the value input holds for the field name, matching names
// whatever their case, as encoding/json does.
func argument(input map[string]any, name string) (any, bool) {
	for key, value := range input {
		if strings.EqualFold(key, name) {
			return value, true
		}
	}

	return nil, false
}

// invalidArguments is the 422 for a method's arguments that don't fit it.
func invalidArguments(path, message string) error {
	var invalid validation.Errors
	invalid.Add(path, message)

	return &web.InputError{Fields: invalid}
}

func nodes(components []Component) []Node {
	result := make([]Node, 0, len(components))
	for _, component := range components {
		node := component.Node()
		if settings := settingsOf(component); settings != nil {
			node.Schema = nodes(settings.schema)
		}

		result = append(result, node)
	}

	return result
}
