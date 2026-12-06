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

		for _, placed := range page.forms() {
			form, _ := placed.component.(*Form)
			list(form.check(pageAt.and("form", placed.key))...)
		}

		list(page.checkKeys(pageAt)...)
	}

	return errors.Join(problems...)
}

// check returns the problems of the form's fields. Two components with one
// absolute key get the page's check, so two fields may share a state path
// when their keys differ, but one's state path can't hold another's.
func (f *Form) check(formAt location) []error {
	var problems []error

	keys := f.keys()
	fields := f.fields()

	for _, field := range fields {
		fieldAt := formAt.and("field", field.statePath())
		problems = append(problems, checkField(field, fieldAt, keys)...)

		// A value can't be both a field's and an object holding others'.
		for _, inner := range fields {
			if strings.HasPrefix(inner.statePath(), field.statePath()+".") {
				problems = append(problems, fieldAt.problem(fmt.Sprintf("the field %q is inside its state path, so their values would replace each other", inner.statePath())))
			}
		}
	}

	return problems
}

// checkField returns the problems of field, given the keys of its form's
// components relative to the form.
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

// checkKeys returns the problems with the keys of the page's components: a
// component with methods without one, and two components with the same
// absolute key, which a request or a partial render couldn't tell apart.
func (p *Page) checkKeys(pageAt location) []error {
	var problems []error

	for _, found := range p.callables() {
		if found.key == "" {
			problems = append(problems, pageAt.problem(fmt.Sprintf("a %q component has methods, so it needs a Key, which addresses them", found.component.Node().Type)))
		}
	}

	seen := map[string]bool{}

	var repeated []string

	for _, placed := range place(p.schema, "", "", nil, "") {
		key := placed.key
		if key == "" {
			continue
		}

		// The keys inside a repeated component repeat with it, so it's
		// reported alone.
		inside := slices.ContainsFunc(repeated, func(parent string) bool {
			return key == parent || strings.HasPrefix(key, parent+".")
		})

		if seen[key] && !inside {
			repeated = append(repeated, key)
			problems = append(problems, pageAt.problem(fmt.Sprintf("more than one component has the key %q, so give one of them another key", key)))
		}

		seen[key] = true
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
