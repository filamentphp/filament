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

		pageProblems, err := page.check(pageAt)
		if err != nil {
			return err
		}

		list(pageProblems...)
	}

	return errors.Join(problems...)
}

// check returns the problems of the page's components: those of its forms,
// a component with methods without a key, and two components with the same
// absolute key, which a request or a partial render couldn't tell apart.
// Components that only a [DynamicContainer] returns aren't checked.
func (p *Page) check(pageAt location) ([]error, error) {
	resolved, err := resolveTree(p.schema, nil, resolveMode{})
	if err != nil {
		return nil, err
	}

	var problems []error

	for index := range resolved.entries {
		entry := &resolved.entries[index]
		if form := entry.form(); form != nil {
			formProblems, err := form.check(pageAt.and("form", entry.key), entry.key)
			if err != nil {
				return nil, err
			}

			problems = append(problems, formProblems...)
		}
	}

	for index := range resolved.entries {
		entry := &resolved.entries[index]
		if entry.key == "" && len(entry.methods()) > 0 {
			problems = append(problems, pageAt.problem(fmt.Sprintf("a %q component has methods, so it needs a Key, which addresses them", entry.kind())))
		}
	}

	for _, key := range resolved.duplicateKeys() {
		problems = append(problems, pageAt.problem(fmt.Sprintf("more than one component has the key %q, so give one of them another key", key)))
	}

	return problems, nil
}

// check returns the problems of the form's fields, whose absolute key is
// key. Two components with one absolute key get the page's check, so two
// fields may share a state path when their keys differ, but one's state path
// can't hold another's, except a repeater's, which holds its items'. A
// repeater's items show as `*`.
func (f *Form) check(formAt location, key string) ([]error, error) {
	resolved, err := resolveTree(f.schema, levels(key), resolveMode{})
	if err != nil {
		return nil, err
	}

	var problems []error

	fields := resolved.fields()

	for _, index := range fields {
		entry := &resolved.entries[index]
		field := entry.field()
		fieldAt := formAt.and("field", entry.path)
		problems = append(problems, checkField(field, fieldAt)...)

		for _, name := range field.partialRender() {
			wanted := relative(entry.keys, resolved.rootKeys, name)
			if resolved.indexOf(wanted) < 0 && !resolved.mayBeDynamic(wanted) {
				problems = append(problems, fieldAt.problem(fmt.Sprintf("PartiallyRenderComponentsAfterStateUpdated names %q, which isn't a component in the form", name)))
			}
		}

		if entry.itemSchema() != nil {
			continue
		}

		// A value can't be both a field's and an object holding others'.
		for _, other := range fields {
			if inner := resolved.entries[other].path; strings.HasPrefix(inner, entry.path+".") {
				problems = append(problems, fieldAt.problem(fmt.Sprintf("the field %q is inside its state path, so their values would replace each other", inner)))
			}
		}
	}

	return problems, nil
}

// checkField returns the problems of field's own setup.
func checkField(field field, fieldAt location) []error {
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
