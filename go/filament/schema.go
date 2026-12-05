package filament

import (
	"context"
	"maps"
)

// Node is one component of a schema, as the frontend receives it: the Type
// that selects its React component, that component's Props, and any child
// components.
type Node struct {
	Type   string `json:"type"`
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
// with the request as ctx and a copy of the form's values as state, which is
// empty outside a form. When a Renderer is also a [Container], the page
// renders its Components into the returned node's Schema.
type Renderer interface {
	Render(ctx context.Context, state FormState) (Node, error)
}

func render(ctx context.Context, component Component, state FormState) (Node, error) {
	var node Node

	if renderer, ok := component.(Renderer); ok {
		var err error
		if node, err = renderer.Render(ctx, maps.Clone(state)); err != nil {
			return Node{}, err
		}
	} else {
		node = component.Node()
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
