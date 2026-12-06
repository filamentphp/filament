package filament

import (
	"context"
	"encoding/json"
	"maps"
	"slices"

	"go.laravel.com/validation"
	"go.laravel.com/web"
)

// Node is one component of a schema, as the frontend receives it: the Type
// that selects its React component, the absolute Key of a form, a field or a
// [Callable] component, whether it's Hidden, that component's Props, and any
// child components. Pages set Key themselves.
type Node struct {
	Type   string `json:"type"`
	Key    string `json:"key,omitempty"`
	Hidden bool   `json:"hidden,omitzero"`
	Props  any    `json:"props"`
	Schema []Node `json:"schema,omitempty"`
}

// Component is anything that can appear in a schema, such as a [Section] or
// [Text]. A custom component returns a [Node] with its own Type.
type Component interface {
	Node() Node
}

// Container is a component with other components inside it, such as a
// [Section]. Its Node leaves out Schema, which the page fills by rendering
// Components, so fields inside it render, validate, and submit as part of the
// form around it.
type Container interface {
	Component
	Components() []Component
}

// Renderer is a component whose node depends on the request or on the values
// of the form around it, such as a select whose options come from a callback.
// Each time a page renders, it calls Render instead of the component's Node,
// with a [Context] whose State is a copy of the form's values, which are
// empty outside a form. When a Renderer is also a [Container], the page
// renders its Components into the returned node's Schema.
type Renderer interface {
	Render(ctx *Context) (Node, error)
}

// Callable is a component with a key, and with methods that its React
// component calls on the server after the page renders, such as to load data
// as the user types. Keys nest: a component's absolute key is the keys of the
// keyed components around it, such as a form or a section with
// [Section.WithKey], each followed by a `.`, and then Key, such as
// `settings.preview`. A component whose Key is "" adds nothing to the keys
// inside it. Requests address its methods by absolute key, which the frontend
// receives as the node's Key, and a live field's
// PartiallyRenderComponentsAfterStateUpdated names it by its key relative to
// the form. Methods only read: they may run alongside the form's other
// requests, so changes to ctx.State are dropped, the user's pending changes
// stay pending, and nothing renders again. A component whose Methods is empty
// only has a key, which it needs only to be rendered again on its own.
type Callable interface {
	Component
	Key() string
	Methods() map[string]Method
}

// StatePather is a component that nests the state of the fields inside it,
// such as a [Section] with [Section.WithStatePath]: a `city` field inside a
// component whose StatePath is "address" has the state path `address.city`.
// State paths nest like keys, but start again at each form, which holds its
// fields' state. "" nests nothing.
type StatePather interface {
	Component
	StatePath() string
}

// Method is a method of a [Callable] component. Make one with [NewMethod].
type Method struct {
	call func(ctx *Context, arguments map[string]any) (any, error)
}

// NewMethod returns a method that receives a [Context], whose State holds the
// values of the form around the component (empty outside a form), and the
// JSON arguments the browser sent, decoded into Arguments; a method without
// arguments takes struct{}. Arguments that don't decode fail with a 422. The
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

		if err := json.Unmarshal(raw, &arguments); err != nil {
			return nil, invalidArguments("arguments", "The arguments are invalid: "+err.Error())
		}

		return method(ctx, arguments)
	}}
}

// afterStateUpdated is the name of a form's method that the browser calls to
// send the user's changes, and submit the one that submits the form.
const (
	afterStateUpdated = "afterStateUpdated"
	submit            = "submit"
)

// methodsOf returns the key and the methods of component: those of a
// [Callable]; a field's key, which is its name unless WithKey sets another,
// with its own methods, which only read; and a form's key, with
// afterStateUpdated and submit, which the page runs itself.
func methodsOf(component Component) (key string, methods map[string]Method) {
	methods = map[string]Method{}

	switch component := component.(type) {
	case *Form:
		// They do nothing themselves: the page runs the hooks of the changes
		// the browser sends with them, then renders or submits the form.
		nothing := Method{call: func(*Context, map[string]any) (any, error) { return nil, nil }}

		return component.key, map[string]Method{afterStateUpdated: nothing, submit: nothing}
	case Callable:
		key = component.Key()
		maps.Copy(methods, component.Methods())
	}

	if field, ok := component.(field); ok {
		key = field.fieldKey()
	}

	return key, methods
}

// invalidArguments is the 422 for a method's arguments that don't fit it.
func invalidArguments(path, message string) error {
	var invalid validation.Errors
	invalid.Add(path, message)

	return &web.InputError{Fields: invalid}
}

// placement is a component of a page, with its absolute key, "" for one
// without a key, and the form around it, or the form itself, with the form's
// absolute key.
type placement struct {
	component Component
	key       string
	form      *Form
	formKey   string
	// statePath is a field's state path inside its form.
	statePath string
}

// place returns components and those inside them, in definition order:
// prefix is the absolute key of the components around them, and statePath
// the state path they nest under inside form, whose absolute key is formKey.
func place(components []Component, prefix, statePath string, form *Form, formKey string) []placement {
	var found []placement

	for _, component := range components {
		key := absoluteKey(component, prefix)
		here := placement{component: component, key: key, form: form, formKey: formKey}

		switch component := component.(type) {
		case *Form:
			here.form, here.formKey = component, key
			found = append(found, here)
			found = append(found, place(component.schema, key, "", component, key)...)

			continue
		case field:
			here.statePath = join(statePath, component.fieldName())
		}

		found = append(found, here)

		if container, ok := component.(Container); ok {
			found = append(found, place(container.Components(), inner(key, prefix), innerStatePath(component, statePath), form, formKey)...)
		}
	}

	return found
}

// absoluteKey returns the absolute key of component inside the components
// whose absolute key is prefix, or "" when it has no key.
func absoluteKey(component Component, prefix string) string {
	key, _ := methodsOf(component)
	if key == "" {
		return ""
	}

	return join(prefix, key)
}

// inner returns the absolute key that the components inside a component with
// the absolute key key nest under: its own, or prefix without one.
func inner(key, prefix string) string {
	if key == "" {
		return prefix
	}

	return key
}

// innerStatePath returns the state path that the fields inside component
// nest under, inside components whose state path is statePath.
func innerStatePath(component Component, statePath string) string {
	if pather, ok := component.(StatePather); ok && pather.StatePath() != "" {
		return join(statePath, pather.StatePath())
	}

	return statePath
}

// render returns component as the frontend receives it, with its absolute key
// inside the components whose absolute key is prefix. A form renders with
// its own values, and the components outside one with state.
func render(ctx context.Context, component Component, state FormState, prefix string) (Node, error) {
	key := absoluteKey(component, prefix)

	if form, isForm := component.(*Form); isForm {
		return form.render(ctx, key)
	}

	var node Node

	if renderer, ok := component.(Renderer); ok {
		var err error
		if node, err = renderer.Render(newContext(ctx, state)); err != nil {
			return Node{}, err
		}
	} else {
		node = component.Node()
	}

	// Its absolute key, which addresses it for its methods and partial
	// renders.
	if key != "" {
		node.Key = key
	}

	if container, ok := component.(Container); ok {
		children, err := renderAll(ctx, container.Components(), state, inner(key, prefix))
		if err != nil {
			return Node{}, err
		}

		node.Schema = children
	}

	return node, nil
}

func renderAll(ctx context.Context, components []Component, state FormState, prefix string) ([]Node, error) {
	result := make([]Node, 0, len(components))
	for _, component := range components {
		node, err := render(ctx, component, state, prefix)
		if err != nil {
			return nil, err
		}

		result = append(result, node)
	}

	return result, nil
}

// renderKeys renders the components among components and those inside them
// whose absolute keys are in keys, by absolute key. prefix is the absolute
// key of the components around them.
func renderKeys(ctx context.Context, components []Component, keys []string, state FormState, prefix string) (map[string]Node, error) {
	rendered := map[string]Node{}

	var find func(components []Component, prefix string) error
	find = func(components []Component, prefix string) error {
		for _, component := range components {
			if _, isForm := component.(*Form); isForm {
				continue
			}

			key := absoluteKey(component, prefix)
			if key != "" && slices.Contains(keys, key) {
				node, err := render(ctx, component, state, prefix)
				if err != nil {
					return err
				}

				rendered[key] = node

				continue
			}

			if container, ok := component.(Container); ok {
				if err := find(container.Components(), inner(key, prefix)); err != nil {
					return err
				}
			}
		}

		return nil
	}

	return rendered, find(components, prefix)
}

func nodes(components []Component) []Node {
	result := make([]Node, 0, len(components))
	for _, component := range components {
		node := component.Node()
		if container, ok := component.(Container); ok {
			node.Schema = nodes(container.Components())
		}

		result = append(result, node)
	}

	return result
}
