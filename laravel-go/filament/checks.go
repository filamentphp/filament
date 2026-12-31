package filament

import (
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"

	"go.laravel.com/config"
)

// check returns every reason the panel can't work as configured, joined in
// the order they're defined, or nil when it can. Each problem is listed once,
// however many times it repeats. laravel-go names the package in front of the
// error, so the problems don't.
func (p *Panel) check(filesystems config.Filesystems, screens []authScreen) (map[*Page]int64, error) {
	var problems []error
	uploadLimits := map[*Page]int64{}

	listed := map[string]bool{}
	list := func(found ...error) {
		for _, problem := range found {
			if !listed[problem.Error()] {
				listed[problem.Error()] = true
				problems = append(problems, problem)
			}
		}
	}

	pages := slices.Clip(p.pages)
	slugs := map[string]int{}
	if duration := p.notifications.Duration; duration != nil && (*duration < 1 || *duration > 2147483647) {
		list(errors.New("invalid notification duration"))
	}
	switch p.notifications.Alignment {
	case "", AlignmentStart, AlignmentLeft, AlignmentCenter, AlignmentRight, AlignmentEnd:
	default:
		list(errors.New("invalid notification alignment"))
	}
	switch p.notifications.VerticalAlignment {
	case "", VerticalAlignmentStart, VerticalAlignmentCenter, VerticalAlignmentEnd:
	default:
		list(errors.New("invalid notification vertical alignment"))
	}
	if p.auth != nil {
		list(p.auth.checkAuth()...)
	}
	if (p.hasOpenAPI || len(p.apis) > 0) && !apiSegment.MatchString(p.id) {
		list(location{"panel", p.id}.problem("invalid API panel ID"))
	}
	for slug, resource := range p.resources {
		list(resource.checkReadIdentifiers(location{"panel", p.id}.and("resource", slug))...)
		list(resource.checkFilters(location{"panel", p.id}.and("resource", slug))...)
	}
	for _, api := range p.apis {
		list(api.check(p.id)...)
	}
	for _, registered := range p.dataSources {
		at := location{"panel", p.id}.and("resource", registered.resource.resourceSlug())
		list(registered.checkLists(at, registered.resource.hasList, "data source lists need unique, valid names of registered lists")...)
		if strings.Contains(registered.resource.recordTitleAttribute(), ".") {
			list(at.problem("the data source record title attribute must be on the resource's own model"))
		}
	}
	if !p.profile && (p.profileAction != nil || p.profilePage != nil || p.hasEmailChangeRoutes()) {
		list(location{"panel", p.id}.problem("profile settings require Profile"))
	}
	if p.login || p.profile {
		actions, err := resolveTree(p.actions, nil, resolveMode{})
		if err != nil {
			return nil, err
		}
		actionProblems, err := actions.check(location{"panel", p.id}, false)
		if err != nil {
			return nil, err
		}
		list(actionProblems...)
	}
	for _, screen := range screens {
		pages = append(pages, screen.page)
		if screen.name == "profile" && p.HasTenantProfile() && p.tenancy.domain == "" && p.tenancy.profile.page.slug == screen.page.slug {
			slugs[screen.page.slug]--
		}
	}
	for _, screen := range []*tenantScreen{p.tenancy.registration, p.tenancy.profile} {
		if screen != nil {
			pages = append(pages, screen.page)
		}
	}
	if p.login {
		slugs["logout"] = 1
	} else if p.registration || p.passwordReset || p.loginPage != nil || p.logoutAction != nil || p.registrationPage != nil ||
		p.requestPasswordResetPage != nil || p.resetPasswordPage != nil {
		list(location{"panel", p.id}.problem("login page settings, Registration, PasswordReset and LogoutAction require Login"))
	} else if p.emailVerificationPage != nil && !p.verification {
		list(location{"panel", p.id}.problem("EmailVerificationPage requires EmailVerification"))
	}

	for _, page := range pages {
		pageAt := location{"panel", p.id}.and("page", page.slug)

		if slugs[page.slug]++; slugs[page.slug] == 2 {
			list(pageAt.problem("another page in the panel has the same slug"))
		}

		if page.resourcePage && page.resource == nil {
			list(pageAt.problem("register resource pages on their resource"))
		}
		resolved, err := resolveTree(page.pageSchema(), nil, resolveMode{page: true, actionPage: page, protectsEditors: page.protectsEditors})
		if err != nil {
			return nil, err
		}
		for _, index := range resolved.roots[len(page.content.children()):] {
			if resolved.entries[index].lazySchema != nil {
				list(pageAt.problem("lazy loading requires a keyed component inside the page area"))
			}
		}
		pageProblems, err := resolved.check(pageAt, true)
		if err != nil {
			return nil, err
		}

		list(pageProblems...)
		for index := range resolved.entries {
			entry := &resolved.entries[index]
			if settings := settingsOf(entry.component); settings != nil && settings.realtimeList != "" {
				if problem := settings.realtimeListProblem(entry.component, p); problem != "" {
					list(pageAt.problem(problem))
				}
			}
			if entry.dynamic {
				// A callback's policies aren't known before Laravel reads the body.
				// Allow its default multipart size, still checking the selected policy.
				uploadLimits[page] = max(uploadLimits[page], 16<<20)
			}
			if upload := entry.upload; upload != nil {
				if entry.key == "" {
					list(pageAt.problem("a component accepting uploads needs a Key"))
				}
				list(upload.check(pageAt.and("upload", upload.name), filesystems)...)
				uploadLimits[page] = max(uploadLimits[page], upload.maxBytes()+uploadOverhead+maxMethodBody)
			}
		}
	}

	return uploadLimits, errors.Join(problems...)
}

// check returns the problems of the page's components: those of its forms,
// a component with methods without a key, and two components with the same
// absolute key, which a request or a partial render couldn't tell apart.
// Components that only a [ComponentBase.Schema] callback returns
// aren't checked.
func (t *tree) check(pageAt location, isPage bool) ([]error, error) {
	var problems []error

	for index := range t.entries {
		entry := &t.entries[index]
		if settingsOf(entry.component).hasRealtimeConfiguration() && (!isPage || !t.realtimeTarget(index)) {
			problems = append(problems, pageAt.problem("real-time updates require a keyed, read-only page component"))
		}
		if err := t.checkPolling(index); err != nil {
			problems = append(problems, pageAt.problem(err.Error()))
		}

		// The startup tree already includes form descendants. Check each
		// surface once, including its fixed footer when the body is dynamic.
		for _, name := range slices.Sorted(maps.Keys(entry.surfaces)) {
			modal := entry.surfaces[name]
			schema, _ := modal.schema.Value()
			surface, err := modal.resolve(schema, nil, resolveMode{protectsEditors: t.protectsEditors})
			if err != nil {
				return nil, err
			}
			issues, err := surface.check(pageAt.and("component", entry.key).and("surface", name), false)
			if err != nil {
				return nil, err
			}
			problems = append(problems, issues...)
		}

		if form := entry.form(); form != nil {
			formProblems, err := form.check(pageAt.and("form", entry.key), entry.key)
			if err != nil {
				return nil, err
			}

			problems = append(problems, formProblems...)
		}
	}

	for index := range t.entries {
		entry := &t.entries[index]
		// A form reports its fields' problems with their state paths.
		if _, field := entry.component.(Field); !field {
			if validated, ok := entry.component.(ValidatedComponent); ok {
				for _, problem := range validationProblems(validated.Validate()) {
					if entry.key == "" {
						problems = append(problems, pageAt.problem(fmt.Sprintf("a %q component: %s", entry.kind(), problem)))
					} else {
						problems = append(problems, pageAt.and("component", entry.key).problem(problem))
					}
				}
			}
		}
		if entry.key == "" && len(entry.methods()) > 0 {
			problems = append(problems, pageAt.problem(fmt.Sprintf("a %q component has methods, so it needs a Key from an embedded ComponentBase, which addresses them", entry.kind())))
		}
	}

	for _, key := range t.duplicateKeys() {
		problems = append(problems, pageAt.problem(fmt.Sprintf("more than one component has the key %q, so give one of them another Key", key)))
	}

	return problems, nil
}

// check returns the problems of the form's fields, whose absolute key is
// key. Two components with one absolute key get the page's check, so two
// fields may share a state path when their keys differ, but one's state path
// can't hold another's, except a repeater's, which holds its items'. A
// repeater's items show as `*`.
func (f *formSettings) check(formAt location, key string) ([]error, error) {
	resolved, err := resolveTree(f.schemaWithActions(), levels(key), resolveMode{})
	if err != nil {
		return nil, err
	}

	var problems []error

	if err := f.checkHandlers(); err != nil {
		return nil, err
	}
	if f.persistence != nil && f.subject.set && (f.subject.value == nil || f.subject.value.subjectType != f.persistence.subject.subjectType) {
		problems = append(problems, formAt.problem("its Subject() doesn't have its Persistence() model's type"))
	}

	fields := resolved.fields()

	for _, index := range fields {
		entry := &resolved.entries[index]
		field := entry.field
		fieldAt := formAt.and("field", entry.path)

		if field.SimpleItem() != "" && field.ItemIdentity() != "" {
			problems = append(problems, fieldAt.problem("a simple collection cannot have item identity, which needs items that are maps"))
		}

		if field.hasDefault && field.ItemSchema() != nil {
			problems = append(problems, fieldAt.problem("it has Default(), which a field with items doesn't support yet"))
		}

		for _, problem := range validationProblems(field.Validate()) {
			problems = append(problems, fieldAt.problem(problem))
		}
		// A rule with its own setup, such as forms.Dimensions, reports it
		// here; rules a callback returns are checked when they're used.
		for _, rules := range field.rules {
			fixedRules, _ := rules.Value()
			for _, fieldRule := range fixedRules {
				if checked, ok := fieldRule.(interface{ Problems() []string }); ok {
					for _, problem := range checked.Problems() {
						problems = append(problems, fieldAt.problem(problem))
					}
				}
			}
		}
		// Keys a callback returns can't be checked without a request.
		fixedKeys, _ := field.partialKeys.Value()
		for _, name := range fixedKeys {
			wanted := relative(entry.keys, resolved.rootKeys, name)
			if resolved.indexOf(wanted) < 0 && !resolved.mayBeDynamic(wanted) {
				problems = append(problems, fieldAt.problem(fmt.Sprintf("PartiallyRenderComponentsAfterStateUpdated names %q, which isn't a component in the form", name)))
			}
		}

		if entry.itemSchema() != nil {
			continue
		}

		if field.maxItemsForProcessingSet {
			problems = append(problems, fieldAt.problem("MaxItemsForProcessing only applies to a field with items, such as a repeater"))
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

// location names where a problem is, such as
// `panel "admin", page "settings", form "settings", field "owner"`.
type location []string

func (l location) and(kind, name string) location {
	return append(l[:len(l):len(l)], kind, name)
}

func (l location) problem(message string) error {
	parts := make([]string, 0, len(l)/2)
	for pair := range slices.Chunk(l, 2) {
		parts = append(parts, fmt.Sprintf("%s %q", pair[0], pair[1]))
	}

	return errors.New(strings.Join(parts, ", ") + ": " + message)
}
