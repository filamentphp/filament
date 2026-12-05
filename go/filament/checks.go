package filament

import (
	"errors"
	"fmt"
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

	names := map[string]int{}
	for _, field := range fields {
		names[field.fieldName()]++
	}

	seen := map[string]bool{}

	for _, field := range fields {
		name := field.fieldName()
		fieldAt := formAt.and("field", name)

		if seen[name] {
			problems = append(problems, fieldAt.problem("another field in the form has the same name"))
		}

		seen[name] = true

		selectField, isSelect := field.(*Select)
		if !isSelect {
			continue
		}

		switch {
		case selectField.search != nil && selectField.optionLabel == nil:
			problems = append(problems, fieldAt.problem("it searches the server, so it needs WithOptionLabelUsing, which labels and validates chosen values"))
		case selectField.search == nil && selectField.optionLabel != nil:
			problems = append(problems, fieldAt.problem("it has WithOptionLabelUsing without WithSearchUsing, which is the only kind of select that uses it"))
		}

		for _, dependency := range selectField.dependsOn {
			if names[dependency] == 0 {
				problems = append(problems, fieldAt.problem(fmt.Sprintf("DependsOn names %q, which isn't a field in the form", dependency)))
			}
		}

		if selectField.multiple && selectField.value != "" {
			problems = append(problems, fieldAt.problem("it has WithDefault, which a multiple select doesn't support"))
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
