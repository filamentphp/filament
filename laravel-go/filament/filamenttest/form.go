package filamenttest

import (
	"encoding/json"
	"maps"
	"net/http"
	"net/url"
	"slices"
	"strings"
)

// FillForm changes editable fields in key order, sending live changes immediately.
// A callback receives a copy of the current state and returns changes.
func (p *TestPage) FillForm[V map[string]any | func(map[string]any) map[string]any](changes V) *TestPage {
	p.t.Helper()

	current := p.form()
	values := p.values(changes)
	for _, key := range slices.Sorted(maps.Keys(values)) {
		field := p.editable(key)
		if field.Type == "repeater" || field.Type == "file-upload" || field.Type == "hidden" {
			p.fail("cannot fill %s field %q directly", field.Type, key)
		}
		name := field.Props["name"].(string)
		value := values[key]
		if p.equal(current.state[name], value) {
			continue
		}
		if _, changed := current.old[name]; !changed {
			current.old[name] = current.state[name]
		} else {
			index := slices.Index(current.updated, name)
			current.updated = slices.Delete(current.updated, index, index+1)
			if p.equal(current.old[name], value) {
				current.state[name] = value
				delete(current.old, name)

				continue
			}
		}
		current.updated = append(current.updated, name)
		current.state[name] = value
		if current.Props["submitDirectly"] != true && field.Props["live"] != nil && field.Props["live"] != false {
			p.call(current, current.Key, "afterStateUpdated", nil)
			if p.Response.Status != http.StatusOK {
				break
			}
		}
	}

	return p
}

// AddRepeaterItem appends an item with the server's defaults.
func (p *TestPage) AddRepeaterItem(key string) *TestPage {
	p.t.Helper()

	return p.editRepeater(key, "add", 0)
}

// RemoveRepeaterItem deletes the item at the zero-based position.
func (p *TestPage) RemoveRepeaterItem(key string, position int) *TestPage {
	p.t.Helper()

	return p.editRepeater(key, "delete", position)
}

// SubmitForm sends the current form through its advertised submission endpoint.
func (p *TestPage) SubmitForm() *TestPage {
	p.t.Helper()

	current := p.form()
	current.errors = nil
	if current.Props["submitDirectly"] != true {
		p.call(current, current.Key, "submit", nil)

		return p
	}
	data := map[string]any{}
	for field := range components(current.Schema, current.shown(), false) {
		if name, ok := field.Props["name"].(string); ok && !field.Hidden && field.Props["disabled"] != true {
			data[name] = current.state[name]
			if field.Props["type"] == "password" {
				current.state[name] = nil
			}
		}
	}
	clear(current.old)
	current.updated = nil
	body, err := json.Marshal(data)
	if err != nil {
		p.fail("encoding direct submission: %v", err)
	}
	p.Response = p.client.From(p.url).
		WithHeader("X-Filament-Form", url.PathEscape(current.Key)).
		WithHeader("X-Inertia", "true").
		WithHeader("Accept", "text/html").
		PostBody(p.methodsURL, "application/json", body)
	if p.Response.Status >= 300 && p.Response.Status < 400 && p.Response.Request.HasSession() {
		current.errors = maps.Collect(p.Response.Request.Session().Errors("").All())
	}

	return p
}

func (p *TestPage) values(input any) map[string]any {
	p.t.Helper()

	if callback, ok := input.(func(map[string]any) map[string]any); ok {
		return callback(p.copyValues(p.form().state))
	}

	return input.(map[string]any)
}

func (p *TestPage) copyValues(values map[string]any) map[string]any {
	p.t.Helper()

	data, err := json.Marshal(values)
	if err != nil {
		p.fail("encoding rendered values: %v", err)
	}
	var copied map[string]any
	if err := json.Unmarshal(data, &copied); err != nil {
		p.fail("decoding rendered values: %v", err)
	}

	return copied
}

func (p *TestPage) editable(key string) *node {
	p.t.Helper()

	field := p.component(key, true)
	if field.Hidden || field.Props["disabled"] != false || field.Props["readOnly"] == true {
		p.fail("field %q is hidden, disabled or read-only", key)
	}

	return field
}

func (p *TestPage) editRepeater(key, method string, position int) *TestPage {
	p.t.Helper()

	current := p.form()
	field := p.editable(key)
	if field.Type != "repeater" {
		p.fail("field %q is not a repeater", key)
	}
	name := field.Props["name"].(string)
	items, _ := current.state[name].([]any)
	want := len(items) + 1
	arguments := map[string]any{}
	if method == "delete" {
		if position < 0 || position >= len(items) {
			p.fail("repeater %q has no item at position %d", key, position)
		}
		for _, item := range field.Schema {
			if item.Props["item"] != items[position] {
				continue
			}
			deletable := item.Props["deletable"]
			if expression := item.Expressions["deletable"]; expression != nil {
				deletable = evaluate(expression, current.shown())
			}
			if deletable == false {
				p.fail("cannot delete item %d from repeater %q", position, key)
			}

			break
		}
		arguments["item"] = items[position]
		want = len(items) - 1
	} else if field.Props["addable"] != true {
		p.fail("cannot add to repeater %q", key)
	} else if maximum, ok := field.Props["maxItems"].(float64); ok && len(items) >= int(maximum) {
		p.fail("cannot add to repeater %q at its maximum of %d items", key, int(maximum))
	}
	p.call(current, field.Key, method, arguments)
	if updated, _ := current.state[name].([]any); p.Response.Status == http.StatusOK && len(updated) != want {
		p.fail("repeater %q after %s: got %d items, want %d", key, method, len(updated), want)
	}

	return p
}

type snapshot struct {
	State        map[string]any `json:"state"`
	Schema       []*node        `json:"schema"`
	EditBaseline string         `json:"editBaseline"`
}

type result struct {
	snapshot
	Nodes      map[string]*node `json:"nodes"`
	Submitted  *snapshot        `json:"submitted"`
	Errors     map[string]any   `json:"errors"`
	FormErrors []string         `json:"formErrors"`
}

func (p *TestPage) call(current *form, key, method string, arguments map[string]any) {
	p.t.Helper()

	body := map[string]any{"component": key, "method": method, "arguments": arguments, "state": current.state, "updated": current.updated, "old": current.old}
	if baseline, ok := current.Props["editBaseline"].(string); ok && baseline != "" {
		body["editBaseline"] = baseline
	}
	p.Response = p.client.PostJSON(p.methodsURL, body)
	if p.Response.Status != http.StatusOK {
		p.failedStatus = p.Response.Status

		return
	}
	response := p.Response.JSON[result]()
	clear(current.old)
	current.updated = nil
	if method == "submit" && (response.Submitted != nil || len(response.Errors) != 0 || len(response.FormErrors) != 0) {
		current.errors = map[string][]string{}
		for path, messages := range response.Errors {
			if message, ok := messages.(string); ok {
				current.errors[path] = []string{message}
				continue
			}
			for _, message := range messages.([]any) {
				current.errors[path] = append(current.errors[path], message.(string))
			}
		}
		if len(response.FormErrors) != 0 {
			current.errors[""] = response.FormErrors
		}
	}
	if saved := response.Submitted; saved != nil {
		current.state, current.Schema = saved.State, saved.Schema
		current.Props["state"], current.Props["editBaseline"] = saved.State, saved.EditBaseline

		return
	}
	current.merge(response.State)
	if response.EditBaseline != "" {
		current.Props["editBaseline"] = response.EditBaseline
	}
	if response.Schema != nil {
		current.Schema = response.Schema
	} else if response.Nodes != nil {
		replaceNodes(current.Schema, response.Nodes)
	}
}

// A response may only return the new item order, so drop the values and errors of removed items.
func (f *form) merge(changes map[string]any) {
	var removed []string
	for name, value := range changes {
		before, _ := f.state[name].([]any)
		after, _ := value.([]any)
		for _, item := range before {
			if key, ok := item.(string); ok && !slices.Contains(after, item) {
				removed = append(removed, name+"."+key+".")
			}
		}
	}
	maps.Copy(f.state, changes)
	for _, prefix := range removed {
		maps.DeleteFunc(f.state, func(path string, _ any) bool { return strings.HasPrefix(path, prefix) })
		maps.DeleteFunc(f.errors, func(path string, _ []string) bool { return strings.HasPrefix(path, prefix) })
	}
}

func replaceNodes(schema []*node, replacements map[string]*node) {
	for index, component := range schema {
		if replacement := replacements[component.Key]; replacement != nil {
			schema[index] = replacement
		} else {
			replaceNodes(component.Schema, replacements)
		}
	}
}
