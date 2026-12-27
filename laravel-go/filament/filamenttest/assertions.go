package filamenttest

import (
	"bytes"
	"encoding/json"
	"slices"
)

// AssertSchemaComponentExists checks a component and optionally its rendered properties.
func (p *TestPage) AssertSchemaComponentExists(key string, checks ...func(map[string]any) bool) *TestPage {
	p.t.Helper()

	return p.exists(key, false, checks)
}

// AssertSchemaComponentDoesNotExist checks that a component is absent, not merely hidden.
func (p *TestPage) AssertSchemaComponentDoesNotExist(key string) *TestPage {
	p.t.Helper()

	if p.find(key, false, true) != nil {
		p.fail("unexpected component %q", key)
	}

	return p
}

// AssertSchemaComponentVisible checks the component and all of its parents.
func (p *TestPage) AssertSchemaComponentVisible(key string) *TestPage {
	p.t.Helper()

	return p.visibility(key, false, true)
}

// AssertSchemaComponentHidden checks for an existing but hidden component.
func (p *TestPage) AssertSchemaComponentHidden(key string) *TestPage {
	p.t.Helper()

	return p.visibility(key, false, false)
}

// AssertFormFieldExists checks a field and optionally its rendered properties.
func (p *TestPage) AssertFormFieldExists(key string, checks ...func(map[string]any) bool) *TestPage {
	p.t.Helper()

	return p.exists(key, true, checks)
}

// AssertFormFieldDoesNotExist checks that the form has no such field.
func (p *TestPage) AssertFormFieldDoesNotExist(key string) *TestPage {
	p.t.Helper()

	if p.find(key, true, false) != nil {
		p.fail("unexpected field %q", key)
	}

	return p
}

// AssertFormFieldVisible checks that the field and its parents are visible.
func (p *TestPage) AssertFormFieldVisible(key string) *TestPage {
	p.t.Helper()

	return p.visibility(key, true, true)
}

// AssertFormFieldHidden checks for an existing but hidden field.
func (p *TestPage) AssertFormFieldHidden(key string) *TestPage {
	p.t.Helper()

	return p.visibility(key, true, false)
}

// AssertFormFieldDisabled checks the field's disabled property.
func (p *TestPage) AssertFormFieldDisabled(key string) *TestPage {
	p.t.Helper()

	return p.AssertFormFieldExists(key, func(props map[string]any) bool { return props["disabled"] == true })
}

// AssertFormFieldEnabled checks that the field is not disabled.
func (p *TestPage) AssertFormFieldEnabled(key string) *TestPage {
	p.t.Helper()

	return p.AssertFormFieldExists(key, func(props map[string]any) bool { return props["disabled"] == false })
}

// AssertFormFieldReadOnly checks the field's read-only property.
func (p *TestPage) AssertFormFieldReadOnly(key string) *TestPage {
	p.t.Helper()

	return p.AssertFormFieldExists(key, func(props map[string]any) bool { return props["readOnly"] == true })
}

// AssertSchemaStateSet compares each named field or entry with its expected state.
func (p *TestPage) AssertSchemaStateSet[V map[string]any | func(map[string]any) map[string]any](values V) *TestPage {
	p.t.Helper()

	for key, value := range p.values(values) {
		p.AssertSchemaComponentStateSet(key, value)
	}

	return p
}

// AssertSchemaComponentStateSet checks the value of a rendered field or entry.
func (p *TestPage) AssertSchemaComponentStateSet(key string, want any) *TestPage {
	p.t.Helper()

	if got := p.value(key); !p.equal(got, want) {
		p.fail("state of %q: got %#v, want %#v", key, got, want)
	}

	return p
}

// AssertSchemaComponentStateNotSet checks that the component has a different value.
func (p *TestPage) AssertSchemaComponentStateNotSet(key string, value any) *TestPage {
	p.t.Helper()

	if p.equal(p.value(key), value) {
		p.fail("unexpected state %#v for %q", value, key)
	}

	return p
}

// AssertHasFormErrors checks for any error, named fields or exact messages by field.
func (p *TestPage) AssertHasFormErrors(keys ...any) *TestPage {
	p.t.Helper()

	return p.checkErrors(true, keys)
}

// AssertHasNoFormErrors checks that the submission has no matching errors.
func (p *TestPage) AssertHasNoFormErrors(keys ...any) *TestPage {
	p.t.Helper()

	return p.checkErrors(false, keys)
}

func (p *TestPage) exists(key string, field bool, checks []func(map[string]any) bool) *TestPage {
	p.t.Helper()

	component := p.component(key, field)
	for _, check := range checks {
		if !check(p.copyValues(component.Props)) {
			p.fail("rendered properties of %q failed the check", key)
		}
	}

	return p
}

func (p *TestPage) visibility(key string, field, visible bool) *TestPage {
	p.t.Helper()

	if p.component(key, field).Hidden == visible {
		p.fail("visibility of %q: got %t, want %t", key, !visible, visible)
	}

	return p
}

func (p *TestPage) value(key string) any {
	p.t.Helper()

	component := p.component(key, false)
	value, ok := component.Props["state"]
	if name, named := component.Props["name"].(string); named {
		value, ok = p.form().state[name]
	}
	if items, formatted := component.Props["items"].([]any); formatted && component.Type == "text-entry" {
		values := make([]any, len(items))
		for index, item := range items {
			values[index] = item.(map[string]any)["text"]
		}
		if len(values) == 1 {
			return values[0]
		}

		return values
	}
	if !ok {
		p.fail("component %q has no rendered state", key)
	}

	return value
}

func (p *TestPage) equal(left, right any) bool {
	p.t.Helper()

	first, err := json.Marshal(left)
	if err != nil {
		p.fail("encoding value: %v", err)
	}
	second, err := json.Marshal(right)
	if err != nil {
		p.fail("encoding value: %v", err)
	}

	return bytes.Equal(first, second)
}

func (p *TestPage) checkErrors(want bool, keys []any) *TestPage {
	p.t.Helper()

	current := p.form()
	if current.errors == nil {
		p.fail("no validation result for form %q (HTTP %d)", current.Key, p.Response.Status)
	}

	return p.assertErrors(current, current.errors, want, keys)
}

func (p *TestPage) assertErrors(current *form, errors map[string][]string, want bool, keys []any) *TestPage {
	p.t.Helper()

	if errors == nil {
		p.fail("no action response (HTTP %d)", p.Response.Status)
	}
	if len(keys) == 0 && (len(errors) != 0) != want {
		p.fail("validation errors: got %v, want errors: %t", errors, want)
	}
	messages := func(key string) []string {
		path := key
		if current != nil {
			path = current.path(key)
		}
		if path == "" {
			p.fail("invalid validation path %q", key)
		}

		return errors[path]
	}
	for _, key := range keys {
		switch key := key.(type) {
		case string:
			if (len(messages(key)) != 0) != want {
				p.fail("validation errors for %q: got %v, want errors: %t", key, errors, want)
			}
		case map[string]string:
			for path, message := range key {
				if slices.Contains(messages(path), message) != want {
					p.fail("validation errors for %q: got %v, want %q present: %t", path, errors, message, want)
				}
			}
		default:
			p.fail("expected a field name or map[string]string, got %T", key)
		}
	}

	return p
}
