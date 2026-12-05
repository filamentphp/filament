package filament

import "context"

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

// scope is what components render with: the request's context, the page's
// URL for forms' routes, and the values of the form around them.
type scope struct {
	ctx   context.Context //nolint:containedctx // Rendering passes it down the schema.
	url   string
	state FormState
}

// renderer is a component that renders differently with a form's values,
// such as a field, or that contains such components.
type renderer interface {
	render(sc scope) (Node, error)
}

func render(component Component, sc scope) (Node, error) {
	switch component := component.(type) {
	case renderer:
		return component.render(sc)
	case Container:
		children, err := renderAll(component.Components(), sc)
		if err != nil {
			return Node{}, err
		}

		node := component.Node()
		node.Schema = children

		return node, nil
	}

	return component.Node(), nil
}

func renderAll(components []Component, sc scope) ([]Node, error) {
	result := make([]Node, 0, len(components))
	for _, component := range components {
		node, err := render(component, sc)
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
