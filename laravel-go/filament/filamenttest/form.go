package filamenttest

import (
	"encoding/json"
	"maps"
	"net/http"
	"net/url"
	"slices"
	"strings"

	"go.laravel.com/str"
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
			p.call(p.mounted, current, nil, current.Key, "afterStateUpdated", nil, write)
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
	if p.mounted != nil && current.Key == p.mounted.modal.ApplyForm {
		return p.CallMountedAction()
	}
	p.redirect = ""
	current.errors = nil
	if current.Props["submitDirectly"] != true {
		p.call(p.mounted, current, nil, current.Key, "submit", nil, write)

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
	p.failOnServerError()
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

func (p *TestPage) copyValues(values any) map[string]any {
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
	p.call(p.mounted, current, nil, field.Key, method, arguments, write)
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
	bulk          *bulkResult
	refreshTable  bool
	Result        json.RawMessage  `json:"result"`
	Notifications []map[string]any `json:"notifications"`
	Outcome       string           `json:"outcome"`
	RequestID     string           `json:"requestId"`
	Message       *string          `json:"message"`
	ActionSuccess *struct {
		RedirectURL string `json:"redirectUrl"`
	} `json:"actionSuccess"`
	Replacement *struct {
		Action    string         `json:"action"`
		Arguments map[string]any `json:"arguments"`
	} `json:"replacement"`
	Completion *struct {
		Close bool `json:"close"`
	} `json:"completion"`
	Conflict           any              `json:"conflict"`
	SavedWithoutReload bool             `json:"savedWithoutReload"`
	Nodes              map[string]*node `json:"nodes"`
	Submitted          *snapshot        `json:"submitted"`
	Errors             map[string]any   `json:"errors"`
	FormErrors         []string         `json:"formErrors"`
}

type callMode int

const (
	read callMode = iota
	write
	isolated
)

func (p *TestPage) call(mounted *mountedAction, current *form, table map[string]any, key, method string, arguments map[string]any, mode callMode) *result {
	p.t.Helper()

	p.redirect = ""
	if arguments == nil {
		arguments = map[string]any{}
	}
	body := map[string]any{"component": key, "method": method, "arguments": arguments, "state": map[string]any{}}
	if table != nil {
		body["table"] = table
	}
	if current != nil {
		body["state"] = current.state
		if mode == write {
			if method == "submit" && current.Props["requiresRequestId"] == true {
				arguments["requestId"] = str.UUID()
			}
			if len(current.updated) != 0 {
				body["updated"], body["old"] = current.updated, current.old
			}
			if baseline, ok := current.Props["editBaseline"].(string); ok && baseline != "" {
				body["editBaseline"] = baseline
			}
		}
	}

	var response result
	if mounted == nil {
		if current != nil && current.Key != key {
			body["form"] = current.Key
		}
		p.Response = p.client.PostJSON(p.methodsURL, body)
		p.failOnServerError()
		if p.Response.Status != http.StatusOK {
			p.failedStatus = p.Response.Status

			return nil
		}
		response = p.Response.JSON[result]()
		p.notifications = append(p.notifications, response.Notifications...)
	} else {
		owner := p.callInModal(mounted, body, mode)
		if owner == nil || owner.interrupted() || owner.Outcome != "" {
			return owner
		}
		if err := json.Unmarshal(owner.Result, &response); err != nil {
			p.fail("decoding response for %q: %v", key, err)
		}
		response.bulk = owner.bulk
		response.refreshTable = owner.refreshTable
	}
	if response.Result == nil {
		p.fail("no method result for %q", key)
	}
	if table != nil && table["selection"] == nil {
		response.refreshTable = mode == write && (method == "action" || method == "applySurface") && response.Schema == nil
	} else if table != nil && (method == "action" || method == "applySurface") {
		var surface struct {
			Result bulkResult `json:"result"`
		}
		surface.Result.Deselect = true
		var target any = &surface.Result
		if method == "applySurface" {
			target = &surface
		}
		if err := json.Unmarshal(response.Result, target); err != nil {
			p.fail("decoding bulk action results for %q: %v", key, err)
		}
		if surface.Result.Results != nil {
			response.bulk = &surface.Result
			if current != nil {
				// Completion reloads this table with the action's deselection policy.
				delete(current.tableSelections, table["component"].(string))
			}
		}
	}
	if current != nil && mode == write {
		current.apply(method, &response)
		if len(current.tableSelections) > 0 && (response.Submitted != nil || response.Schema != nil || response.Nodes != nil) {
			p.refreshFormTables(mounted, current, response.Nodes)
		}
	}

	return &response
}

func (r *result) interrupted() bool {
	return len(r.Errors) != 0 || len(r.FormErrors) != 0 || r.Conflict != nil || r.SavedWithoutReload
}

func (r *result) messages() map[string][]string {
	errors := map[string][]string{}
	for path, messages := range r.Errors {
		if message, ok := messages.(string); ok {
			errors[path] = []string{message}
			continue
		}
		for _, message := range messages.([]any) {
			errors[path] = append(errors[path], message.(string))
		}
	}
	if len(r.FormErrors) != 0 {
		errors[""] = r.FormErrors
	}

	return errors
}

func (f *form) apply(method string, response *result) {
	clear(f.old)
	f.updated = nil
	if method == "submit" && (response.Submitted != nil || len(response.Errors) != 0 || len(response.FormErrors) != 0) {
		f.errors = response.messages()
	}
	if saved := response.Submitted; saved != nil {
		f.state, f.Schema = saved.State, saved.Schema
		f.Props["state"], f.Props["editBaseline"] = saved.State, saved.EditBaseline

		return
	}
	f.merge(response.State)
	if response.EditBaseline != "" {
		f.Props["editBaseline"] = response.EditBaseline
	}
	if response.Schema != nil {
		f.Schema = response.Schema
	} else if response.Nodes != nil {
		replaceNodes(f.Schema, response.Nodes)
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
