package filamenttest

import (
	"encoding/json"
	"maps"
	"slices"
	"strings"
)

// TestAction selects a rendered action and optionally supplies its mount arguments.
type TestAction struct {
	name, component, schema string
	inForm                  bool
	arguments               map[string]any
	check                   func(map[string]any) bool
}

// NewTestAction takes a literal action name or its full component key.
func NewTestAction(name string) *TestAction {
	return &TestAction{name: name}
}

// SchemaComponent scopes the action to a component, optionally in a named form.
// Pass true for any component in a form, or false to remove the restriction.
func (a *TestAction) SchemaComponent[V string | bool](component V, schema ...string) *TestAction {
	a.component, _ = any(component).(string)
	a.inForm = any(component) == true
	a.schema = ""
	if len(schema) > 1 {
		panic("filamenttest: expected at most one schema key")
	}
	if len(schema) == 1 {
		a.schema = schema[0]
	}

	return a
}

// Arguments overrides rendered defaults. For mounted assertions, pass a subset
// of the arguments or a predicate that receives the full set.
func (a *TestAction) Arguments[V map[string]any | func(map[string]any) bool](values V) *TestAction {
	a.arguments, _ = any(values).(map[string]any)
	a.check, _ = any(values).(func(map[string]any) bool)

	return a
}

type actionTarget interface {
	string | *TestAction | map[string]any | []string | []*TestAction | []any
}

type modal struct {
	Key              string          `json:"key"`
	ApplyForm        string          `json:"applyForm"`
	CloseAfterSubmit bool            `json:"closeAfterSubmit"`
	Content          json.RawMessage `json:"content"`
}

type button struct {
	*node
	name      string
	form      *form
	arguments map[string]any
	modal     *modal
}

type mountedAction struct {
	*button
	owner scope
}

func (p *TestPage) actionPath(target any, arguments map[string]any) []*TestAction {
	p.t.Helper()

	var path []*TestAction
	switch target := target.(type) {
	case []string:
		for _, name := range target {
			path = append(path, NewTestAction(name))
		}
	case []*TestAction:
		path = slices.Clone(target)
	case []any:
		for _, item := range target {
			path = append(path, p.actionPath(item, nil)...)
		}
	case string:
		path = []*TestAction{NewTestAction(target)}
	case *TestAction:
		path = []*TestAction{target}
	case map[string]any:
		name, _ := target["name"].(string)
		context, _ := target["context"].(map[string]any)
		component, _ := context["schemaComponent"].(string)
		values, _ := target["arguments"].(map[string]any)
		path = []*TestAction{NewTestAction(name).SchemaComponent(component).Arguments(values)}
	default:
		p.fail("expected an action name, TestAction or nested path, got %T", target)
	}
	if len(path) == 0 {
		p.fail("specify an action")
	}
	keyed := false
	for index, step := range path {
		if step == nil || step.name == "" {
			p.fail("missing action name at position %d", index)
		}
		if _, ok := arguments[step.name].(map[string]any); ok && len(path) > 1 {
			keyed = true
		}
	}
	for index, step := range path {
		if arguments != nil && step.arguments == nil {
			values := arguments
			if keyed {
				values, _ = arguments[step.name].(map[string]any)
			}
			target := *step
			path[index] = target.Arguments(values)
		}
	}

	return path
}

func (a *TestAction) matches(key, name string, current *form) bool {
	if a.name != key && a.name != name {
		return false
	}
	if current == nil {
		return !a.inForm && a.schema == "" && (a.component == "" || strings.HasPrefix(key, a.component+"."))
	}
	if a.schema != "" && a.schema != current.Key {
		return false
	}
	if a.component == "" {
		return true
	}
	prefix := current.path(a.component) + "."

	return strings.HasPrefix(key, prefix) || strings.HasPrefix(key, current.Key+"."+prefix)
}

func (p *TestPage) findAction(target *TestAction) *button {
	p.t.Helper()

	if p.methodsURL == "" {
		p.fail("no rendered page for %q (HTTP %d)", p.url, p.Response.Status)
	}
	var matches []*button
	for _, current := range append([]*form{nil}, slices.Collect(maps.Values(p.forms))...) {
		schema := p.schema
		var state map[string]any
		if current != nil {
			schema, state = current.Schema, current.shown()
		}
		for component := range components(schema, state, false) {
			if component.Type != "button" || component.Key == "" {
				continue
			}
			name, _ := component.Props["actionName"].(string)
			if name == "" {
				name = component.Key[strings.LastIndexByte(component.Key, '.')+1:]
			}
			if !target.matches(component.Key, name, current) {
				continue
			}
			defaults, _ := component.Props["arguments"].(map[string]any)
			arguments := map[string]any{}
			maps.Copy(arguments, defaults)
			maps.Copy(arguments, target.arguments)
			found := &button{node: component, name: name, form: current, arguments: arguments, modal: component.Surfaces["modal"]}
			if component.Key == target.name {
				return found
			}
			matches = append(matches, found)
		}
	}
	if len(matches) > 1 {
		p.fail("several actions match %q; specify the component key", target.name)
	}
	if len(matches) == 0 {
		return nil
	}

	return matches[0]
}

func (p *TestPage) mountedPath() []*button {
	var path []*button
	for mounted := p.mounted; mounted != nil; mounted = mounted.owner.mounted {
		path = append(path, mounted.button)
	}
	slices.Reverse(path)

	return path
}
