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
	if r, ok := component.(renderer); ok {
		return r.render(sc)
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
		result = append(result, component.Node())
	}

	return result
}
