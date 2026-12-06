package filament

import (
	"errors"
	"fmt"
	"slices"
	"strings"
)

// check returns every reason the panel can't work as configured, joined in
// the order they're defined, or nil when it can. Each problem is listed once,
// however many times it repeats. laravel-go names the package in front of the
// error, so the problems don't.
func (p *Panel) check() error {
	var problems []error

	listed := map[string]bool{}
	list := func(found ...error) {
		for _, problem := range found {
			if !listed[problem.Error()] {
				listed[problem.Error()] = true
				problems = append(problems, problem)
			}
		}
	}

	slugs := map[string]int{}

	for _, page := range p.pages {
		pageAt := location{"panel", p.id}.and("page", page.slug)

		if slugs[page.slug]++; slugs[page.slug] == 2 {
			list(pageAt.problem("another page in the panel has the same slug"))
		}

		keys := map[string]int{}

		for _, form := range page.forms() {
			formAt := pageAt.and("form", form.key)

			if keys[form.key]++; keys[form.key] == 2 {
				list(formAt.problem("another form on the page has the same key"))
			}

			list(form.check(formAt)...)
		}

		list(page.checkCallables(pageAt)...)
	}

	return errors.Join(problems...)
}

// check returns the problems of the form's fields.
func (f *Form) check(formAt location) []error {
	var problems []error

	fields := f.fields()
	keys := f.keys()
	seen := map[string]bool{}

	for _, field := range fields {
		name := field.fieldName()
		fieldAt := formAt.and("field", name)

		if seen[name] {
			problems = append(problems, fieldAt.problem("another field in the form has the same name"))
		}

		seen[name] = true

		problems = append(problems, checkField(field, fieldAt, keys)...)
	}

	// A partial render finds components by key, so a custom component can't
	// share a field's. Two callable components at one address get the page's
	// address check instead.
	reported := map[string]bool{}
	plainFields := map[string]bool{}

	for _, field := range fields {
		if _, methods := methodsOf(field); len(methods) == 0 {
			plainFields[field.fieldName()] = true
		}
	}

	var collect func(components []Component)
	collect = func(components []Component) {
		for _, component := range components {
			if _, isField := component.(field); !isField {
				if key, methods := methodsOf(component); key != "" && seen[key] && (len(methods) == 0 || plainFields[key]) && !reported[key] {
					reported[key] = true
					problems = append(problems, formAt.and("component", key).problem("a field in the form has the same name"))
				}
			}

			if container, ok := component.(Container); ok {
				collect(container.Components())
			}
		}
	}
	collect(f.schema)

	return problems
}

// checkField returns the problems of field, given the keys of its form's
// components.
func checkField(field field, fieldAt location, keys []string) []error {
	var problems []error

	if selectField, isSelect := field.(*Select); isSelect {
		switch {
		case selectField.search != nil && selectField.optionLabel == nil:
			problems = append(problems, fieldAt.problem("it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values"))
		case selectField.search == nil && selectField.optionLabel != nil:
			problems = append(problems, fieldAt.problem("it has WithOptionLabelUsing without WithSearchUsing, which is the only kind of select that uses it"))
		}

		if selectField.multiple && selectField.value != "" {
			problems = append(problems, fieldAt.problem("it has WithDefault, which a multiple select doesn't support"))
		}
	}

	if partial := field.partialRender(); partial != nil {
		for _, key := range partial {
			if !slices.Contains(keys, key) {
				problems = append(problems, fieldAt.problem(fmt.Sprintf("PartiallyRenderComponentsAfterStateUpdated names %q, which isn't a component in the form", key)))
			}
		}
	}

	return problems
}

// checkCallables returns the problems with the addresses of the page's
// [Callable] components: one without a key, and two at one address. Fields
// with the same name have their own problem.
func (p *Page) checkCallables(pageAt location) []error {
	var problems []error

	callables := p.callables()
	counts := map[string]int{}
	custom := map[string]bool{}

	for _, found := range callables {
		counts[found.address]++

		if _, isField := found.component.(field); !isField {
			custom[found.address] = true
		}
	}

	for _, found := range callables {
		_, isField := found.component.(field)

		switch {
		case found.key == "" && !isField:
			problems = append(problems, pageAt.problem(fmt.Sprintf("a %q component has methods, so it needs a Key, which addresses them", found.component.Node().Type)))
		case counts[found.address] > 1 && custom[found.address]:
			problems = append(problems, pageAt.problem(fmt.Sprintf("more than one component has the address %q", found.address)))
		}
	}

	return problems
}

// location names where a problem is, such as
// `panel "admin", page "settings", form "settings", field "owner"`.
type location []string

func (l location) and(kind, name string) location {
	return append(l[:len(l):len(l)], kind, name)
}

func (l location) problem(message string) error {
	parts := make([]string, 0, len(l)/2)
	for index := 0; index < len(l); index += 2 {
		parts = append(parts, fmt.Sprintf("%s %q", l[index], l[index+1]))
	}

	return errors.New(strings.Join(parts, ", ") + ": " + message)
}
