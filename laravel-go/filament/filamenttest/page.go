// Package filamenttest exercises rendered Filament pages through Laravel's test client.
package filamenttest

import (
	"iter"
	"maps"
	"net/http"
	"strconv"
	"strings"
	"testing"

	"go.laravel.com/laraveltest"
	"go.laravel.com/webtest"
)

// TestPage holds the rendered page and the response to the latest request.
type TestPage struct {
	Response        *webtest.Response
	t               testing.TB
	client          *laraveltest.Client
	url, methodsURL string
	schema          []*node
	forms           map[string]*form
	selected        string
	failedStatus    int
}

type node struct {
	Type        string                    `json:"type"`
	Key         string                    `json:"key"`
	Hidden      bool                      `json:"hidden"`
	HiddenWhen  map[string]any            `json:"hiddenWhen"`
	Expressions map[string]map[string]any `json:"expressions"`
	Props       map[string]any            `json:"props"`
	Schema      []*node                   `json:"schema"`
	LazyLoaded  *struct {
		Target string   `json:"target"`
		Fields []string `json:"fields"`
	} `json:"lazyLoaded"`
}

type form struct {
	*node
	state, old map[string]any
	updated    []string
	errors     map[string][]string
}

// Page opens url without following redirects, keeping client's user and
// session. Failed assertions and edits stop t at the calling line.
func Page(t testing.TB, client *laraveltest.Client, url string) *TestPage {
	t.Helper()
	client = client.WithoutRedirects()
	p := &TestPage{t: t, client: client, url: url, forms: map[string]*form{}, Response: client.Get(url)}
	if p.Response.Status != http.StatusOK {
		return p
	}
	page := p.Response.Prop[struct {
		MethodsURL string  `json:"methodsUrl"`
		Header     []*node `json:"header"`
		Schema     []*node `json:"schema"`
	}]("page")
	p.methodsURL = page.MethodsURL
	p.schema = append(page.Header, page.Schema...)
	for component := range components(p.schema, nil, false) {
		if state, ok := component.Props["state"].(map[string]any); ok && component.Type == "form" && !component.Hidden {
			p.forms[component.Key] = &form{node: component, state: state, old: map[string]any{}}
		}
	}

	return p
}

// AssertOK checks that the last request returned HTTP 200.
func (p *TestPage) AssertOK() *TestPage {
	p.t.Helper()

	p.Response.AssertOK()

	return p
}

// AssertRedirect checks the destination without opening it.
func (p *TestPage) AssertRedirect(url string) *TestPage {
	p.t.Helper()

	p.Response.AssertRedirect(url)

	return p
}

// AssertSchemaExists checks for a rendered form by key.
func (p *TestPage) AssertSchemaExists(name string) *TestPage {
	p.t.Helper()

	if p.forms[name] == nil {
		p.fail("form %q not found", name)
	}

	return p
}

// Form selects the form for subsequent interactions and assertions.
func (p *TestPage) Form(name string) *TestPage {
	p.t.Helper()

	p.AssertSchemaExists(name)
	p.selected = name

	return p
}

func (p *TestPage) form() *form {
	p.t.Helper()

	// The browser keeps an unconfirmed draft after a failed request, so later steps would test the wrong state.
	if p.failedStatus != 0 {
		p.fail("the last form request failed with HTTP %d", p.failedStatus)
	}
	if p.selected != "" {
		return p.forms[p.selected]
	}
	if len(p.forms) != 1 {
		p.fail("got %d forms, want one; select a form with Form(key)", len(p.forms))
	}
	for _, current := range p.forms {
		return current
	}

	return nil
}

func components(schema []*node, state map[string]any, hidden bool) iter.Seq[*node] {
	return func(yield func(*node) bool) {
		for _, source := range schema {
			component := *source
			component.Hidden = hidden || source.Hidden || source.HiddenWhen != nil && evaluate(source.HiddenWhen, state) == true
			if len(source.Expressions) != 0 {
				component.Props = maps.Clone(source.Props)
				for key, expression := range source.Expressions {
					component.Props[key] = evaluate(expression, state)
				}
			}
			if !yield(&component) {
				return
			}
			if component.Type != "form" {
				for child := range components(component.Schema, state, component.Hidden) {
					if !yield(child) {
						return
					}
				}
			}
		}
	}
}

// Server-hidden fields stay in the draft but aren't available to expressions.
// Expression-hidden fields still participate so they can become visible again.
func (f *form) shown() map[string]any {
	shown := map[string]any{}
	var collect func([]*node)
	collect = func(schema []*node) {
		for _, component := range schema {
			if component.Hidden {
				continue
			}
			if lazy := component.LazyLoaded; lazy != nil && lazy.Target == "schema" {
				for _, name := range lazy.Fields {
					shown[name] = f.state[name]
				}
			}
			if name, ok := component.Props["name"].(string); ok {
				shown[name] = f.state[name]
				if identity, ok := component.Props["itemIdentity"].(string); ok {
					for _, child := range component.Schema {
						if item, ok := child.Props["item"].(string); ok {
							path := name + "." + item + "." + identity
							shown[path] = f.state[path]
						}
					}
				}
			}
			collect(component.Schema)
		}
	}
	collect(f.Schema)

	return shown
}

// Only translate a numeric segment when its parent is a repeater.
func (f *form) path(key string) string {
	parts := strings.Split(key, ".")
	for index, part := range parts {
		position, err := strconv.Atoi(part)
		if err != nil || index == 0 {
			continue
		}
		parent := strings.Join(parts[:index], ".")
		for component := range components(f.Schema, f.shown(), false) {
			if component.Type != "repeater" || component.Props["name"] != parent {
				continue
			}
			items, _ := f.state[parent].([]any)
			if position < 0 || position >= len(items) {
				return ""
			}
			parts[index] = items[position].(string)

			break
		}
	}

	return strings.Join(parts, ".")
}

// A field lookup may fall back to a hidden field's own name, which can't prove a field is absent.
func (p *TestPage) find(key string, field, byOwnName bool) *node {
	p.t.Helper()

	if p.methodsURL == "" {
		p.fail("no rendered page for %q (HTTP %d)", p.url, p.Response.Status)
	}
	if !field && p.selected == "" {
		for component := range components(p.schema, nil, false) {
			if component.Key == key {
				return component
			}
		}
		if len(p.forms) == 0 {
			return nil
		}
	}
	current := p.form()
	path := current.path(key)
	if path == "" {
		return nil
	}
	var hidden, byName []*node
	// Keys ignore layouts' state paths, so a hidden "brief.summary" may only have the key "summary".
	ownName := ""
	if index := strings.LastIndex(path, "."); index >= 0 && byOwnName && path == key {
		ownName = path[index:]
	}
	for component := range components(current.Schema, current.shown(), false) {
		name, named := component.Props["name"].(string)
		// A server-hidden field renders without props, so only its key identifies it.
		serverHidden := !named && component.Hidden && len(component.Props) == 0
		if name == path || component.Key == current.Key+"."+path || component.Key == key {
			if !field || named || serverHidden {
				return component
			}
		} else if field && serverHidden && strings.HasPrefix(component.Key, current.Key+".") {
			// Keyed layouts add their keys before the field's name.
			if strings.HasSuffix(component.Key, "."+path) {
				hidden = append(hidden, component)
			} else if ownName != "" && strings.HasSuffix(component.Key, ownName) {
				byName = append(byName, component)
			}
		}
	}
	if len(hidden) > 1 {
		p.fail("several hidden fields match %q; prefix it with the key of its layout", key)
	}
	if len(hidden) == 0 {
		if len(byName) > 1 {
			p.fail("several hidden fields match %q; give its layout a Key()", key)
		}
		hidden = byName
	}
	if len(hidden) == 1 {
		return hidden[0]
	}

	return nil
}

func (p *TestPage) component(key string, field bool) *node {
	p.t.Helper()

	component := p.find(key, field, true)
	if component == nil {
		p.fail("component %q not found", key)
	}

	return component
}

func (p *TestPage) fail(format string, values ...any) {
	p.t.Helper()
	p.t.Fatalf(format, values...)
}
