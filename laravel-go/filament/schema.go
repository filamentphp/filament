package filament

import (
	"cmp"
	"encoding/json"
	"log/slog"
	"reflect"
	"slices"
	"strings"
	"time"
	"unicode"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Node is what a component returns to render: the Type that selects its
// React component, and its Props, which encode to a JSON object. The page
// adds what it works out itself, such as the component's absolute key,
// whether it's hidden, and the components inside it.
type Node struct {
	Type  string
	Props any
}

// Component is anything that can appear in a schema, such as schemas.Section or
// schemas.Text. A custom component returns a [Node] with its own Type.
type Component interface {
	Node() Node
}

// Renderer is a component whose node depends on the request or on the values
// of the form around it, such as a select whose options come from a callback.
// Each time a page renders, it calls Render instead of the component's Node,
// with a [Context] whose State is a copy of the form's state, which is
// empty outside a form. A [Prop] in the map of props it returns is replaced
// by its value, and the browser follows its [Expression]. The page renders the
// components inside it, which its [ComponentBase] sets.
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

// ValidatedComponent is a component that checks its own setup, as Laravel
// PHP's validate() does, such as a setting that needs another. Validate
// returns nil, or an error for each problem as a sentence about the component,
// joined with [errors.Join]. The panel reports them at startup, and a request
// fails when a component that a Schema callback returns has one. Every [Field]
// is one.
type ValidatedComponent interface {
	Component
	Validate() error
}

// validationProblems returns each problem that a Validate error joins.
func validationProblems(err error) []string {
	if err == nil {
		return nil
	}
	if joined, ok := err.(interface{ Unwrap() []error }); ok {
		var problems []string
		for _, inner := range joined.Unwrap() {
			problems = append(problems, validationProblems(inner)...)
		}

		return problems
	}

	return []string{err.Error()}
}

// Method is a method of a [MethodComponent]. Make one with [NewMethod],
// or [NewWriteMethod] for one that changes the form's state.
type Method struct {
	call                func(ctx *Context, arguments map[string]any) (any, error)
	writes              bool
	settlesUpdates      bool
	isolated            bool
	persistsForm        bool
	formComponentToSave string
	repeaterOperation   string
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
		arguments, err := decodeMethodArguments[Arguments](ctx, input)
		if err != nil {
			return nil, err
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

func decodeMethodArguments[Arguments any](ctx *Context, input map[string]any) (Arguments, error) {
	var arguments Arguments
	raw, err := json.Marshal(input)
	if err != nil {
		return arguments, err
	}
	if err := json.Unmarshal(raw, &arguments); err != nil || !fits(input, reflect.TypeFor[Arguments]()) {
		// Decoder errors and map keys can contain browser values.
		slog.DebugContext(ctx, "A component method's arguments are invalid.")

		return arguments, wire.InvalidArguments("arguments", localization.Get(ctx, "filament-forms::validation.items.invalid_arguments"))
	}

	return arguments, nil
}

// SettleUpdates runs pending ancestor hooks and resolves the draft again before
// a writing method runs. Use it with [Context.ValidateSchema] to validate the
// resulting values. By default the ancestor hooks run after the method.
func (m Method) SettleUpdates(settle bool) Method {
	m.settlesUpdates = settle

	return m
}

// afterStateUpdated is the name of a form's method that the browser calls to
// send the user's changes, and submit the one that submits the form.
const (
	afterStateUpdated = "afterStateUpdated"
	submit            = "submit"
)

// missingArgument reports the JSON name of a missing or invalid field.
// A map key can be empty even when its value doesn't fit. A pointer field,
// or one tagged omitempty or omitzero, is optional, and an embedded struct's
// fields count as the struct's own, as encoding/json promotes them.
func missingArgument(input map[string]any, arguments reflect.Type) (string, bool) {
	for arguments.Kind() == reflect.Pointer {
		arguments = arguments.Elem()
	}
	if arguments != reflect.TypeFor[time.Time]() && reflect.PointerTo(arguments).Implements(reflect.TypeFor[json.Unmarshaler]()) {
		return "", false
	}
	if arguments.Kind() == reflect.Map {
		for key, value := range input {
			if !fits(value, arguments.Elem()) {
				return key, true
			}
		}
	}
	if arguments.Kind() != reflect.Struct {
		return "", false
	}

	fields := argumentFields(arguments)
	exact := make(map[string]int, len(fields))
	for index, field := range fields {
		exact[field.name] = index
	}
	given := make([]bool, len(fields))
	invalid := make([]bool, len(fields))
	for key, value := range input {
		index, found := exact[key]
		if !found {
			index = slices.IndexFunc(fields, func(field argumentField) bool { return strings.EqualFold(key, field.name) })
		}
		if index >= 0 {
			given[index] = true
			// Every contribution must fit, even when decoding later merges or replaces it.
			if !fits(value, fields[index].field.Type) {
				invalid[index] = true
			}
		}
	}

	for index, field := range fields {
		if invalid[index] {
			return field.name, true
		}
		if !given[index] {
			_, options, _ := strings.Cut(field.field.Tag.Get("json"), ",")
			if field.optional || field.field.Type.Kind() == reflect.Pointer || slices.ContainsFunc(strings.Split(options, ","), func(option string) bool {
				return option == "omitempty" || option == "omitzero"
			}) {
				continue
			}

			return field.name, true
		}
	}

	return "", false
}

type argumentField struct {
	name     string
	field    reflect.StructField
	tagged   bool
	optional bool
}

// Match encoding/json's promoted fields, tag dominance and first folded match.
// Reflection's visible fields alone do not account for JSON tag dominance.
func argumentFields(arguments reflect.Type) []argumentField {
	var fields []argumentField
	var visit func(reflect.Type, []int, []reflect.Type, bool)
	visit = func(arguments reflect.Type, prefix []int, parents []reflect.Type, optional bool) {
		if slices.Contains(parents, arguments) {
			return
		}
		parents = append(slices.Clip(parents), arguments)
		for field := range arguments.Fields() {
			target := field.Type
			if target.Kind() == reflect.Pointer {
				target = target.Elem()
			}
			if !field.IsExported() && (!field.Anonymous || target.Kind() != reflect.Struct) {
				continue
			}
			tag := field.Tag.Get("json")
			if tag == "-" {
				continue
			}
			name, _, _ := strings.Cut(tag, ",")
			for _, character := range name {
				if !unicode.IsLetter(character) && !unicode.IsDigit(character) && !strings.ContainsRune("!#$%&()*+-./:;<=>?@[]^_{|}~ ", character) {
					name = ""
					break
				}
			}
			field.Index = append(slices.Clip(prefix), field.Index...)
			if field.Anonymous && name == "" && target.Kind() == reflect.Struct {
				visit(target, field.Index, parents, optional || field.Type.Kind() == reflect.Pointer)
				continue
			}
			fields = append(fields, argumentField{name: cmp.Or(name, field.Name), field: field, tagged: name != "", optional: optional})
		}
	}
	visit(arguments, nil, nil, false)
	slices.SortFunc(fields, func(left, right argumentField) int {
		if order := strings.Compare(left.name, right.name); order != 0 {
			return order
		}
		if order := cmp.Compare(len(left.field.Index), len(right.field.Index)); order != 0 {
			return order
		}
		if left.tagged != right.tagged {
			if left.tagged {
				return -1
			}

			return 1
		}

		return slices.Compare(left.field.Index, right.field.Index)
	})
	selected := fields[:0]
	for len(fields) > 0 {
		end := 1
		for end < len(fields) && fields[end].name == fields[0].name {
			end++
		}
		if end == 1 || len(fields[0].field.Index) != len(fields[1].field.Index) || fields[0].tagged != fields[1].tagged {
			selected = append(selected, fields[0])
		}
		fields = fields[end:]
	}
	slices.SortFunc(selected, func(left, right argumentField) int { return slices.Compare(left.field.Index, right.field.Index) })

	return selected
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
		_, invalid := missingArgument(value, typ)

		return !invalid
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
