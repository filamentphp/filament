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
// that selects its React component, the Key of a field or a [Callable]
// component, whether it's Hidden, that component's Props, and any child
// components. Pages set Key themselves.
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

// Callable is a component with methods that its React component calls on the
// server after the page renders, such as to load data as the user types.
// Key addresses it on its page: inside a form, the form's key, a `.` and
// Key, such as `settings.preview`, and otherwise Key alone. A live field's
// PartiallyRenderComponentsAfterStateUpdated names it too. Methods only
// read: they may run alongside the form's other requests, so changes to
// ctx.State are dropped, the user's pending changes stay pending, and nothing
// renders again. A component whose Methods is empty has none, so it needs no
// Key.
type Callable interface {
	Component
	Key() string
	Methods() map[string]Method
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

// afterStateUpdated is the name of the method that the browser calls when the
// user changes a field.
const afterStateUpdated = "afterStateUpdated"

// methodsOf returns the key and the methods of component: those of a
// [Callable], and for every field with an after-state-updated hook, such as
// [TextInput.WithAfterStateUpdated], or that is live, the afterStateUpdated
// method that sends its change to the server, with the field's name as its
// key.
func methodsOf(component Component) (key string, methods map[string]Method) {
	methods = map[string]Method{}

	if callable, ok := component.(Callable); ok {
		key = callable.Key()
		maps.Copy(methods, callable.Methods())
	}

	if field, ok := component.(field); ok {
		key = field.fieldName()

		if hook := field.afterStateUpdatedHook(); hook != nil || field.liveUpdates() != nil {
			// It does nothing itself: the page runs the hooks of the changes
			// the browser sends with it, and renders the form again.
			methods[afterStateUpdated] = Method{call: func(*Context, map[string]any) (any, error) {
				return nil, nil
			}}
		}
	}

	return key, methods
}

// invalidArguments is the 422 for a method's arguments that don't fit it.
func invalidArguments(path, message string) error {
	var invalid validation.Errors
	invalid.Add(path, message)

	return &web.InputError{Fields: invalid}
}

func render(ctx context.Context, component Component, state FormState) (Node, error) {
	var node Node

	if renderer, ok := component.(Renderer); ok {
		var err error
		if node, err = renderer.Render(newContext(ctx, state)); err != nil {
			return Node{}, err
		}
	} else {
		node = component.Node()
	}

	// A field's name, or a [Callable] component's Key, which addresses it
	// for its methods and partial renders.
	if key, _ := methodsOf(component); key != "" {
		node.Key = key
	}

	if container, ok := component.(Container); ok {
		children, err := renderAll(ctx, container.Components(), state)
		if err != nil {
			return Node{}, err
		}

		node.Schema = children
	}

	return node, nil
}

func renderAll(ctx context.Context, components []Component, state FormState) ([]Node, error) {
	result := make([]Node, 0, len(components))
	for _, component := range components {
		node, err := render(ctx, component, state)
		if err != nil {
			return nil, err
		}

		result = append(result, node)
	}

	return result, nil
}

// renderKeys renders the components among components and those inside them
// whose keys are in keys, by key. A field's key is its name.
func renderKeys(ctx context.Context, components []Component, keys []string, state FormState) (map[string]Node, error) {
	rendered := map[string]Node{}

	var find func(components []Component) error
	find = func(components []Component) error {
		for _, component := range components {
			if _, isForm := component.(*Form); isForm {
				continue
			}

			key, _ := methodsOf(component)
			if slices.Contains(keys, key) {
				node, err := render(ctx, component, state)
				if err != nil {
					return err
				}

				rendered[key] = node

				continue
			}

			if container, ok := component.(Container); ok {
				if err := find(container.Components()); err != nil {
					return err
				}
			}
		}

		return nil
	}

	return rendered, find(components)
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
