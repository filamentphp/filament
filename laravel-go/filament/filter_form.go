package filament

import (
	"context"
	"errors"
	"maps"
	"net/http"

	"go.laravel.com/web"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
)

// Filter forms have their own state and schema caches, even when two tables
// on one page use the same filter name.
func filterContext(ctx context.Context) context.Context {
	local := withMemo(ctx)
	if parent := memoOf(ctx); parent != nil {
		memo := memoOf(local)
		memo.request, memo.panel, memo.page = parent.request, parent.panel, parent.page
	}

	return local
}

func (f *Filter) validateForm(ctx context.Context, form *formSettings, value any, table, defaults bool, fieldPrefix string) (map[string]any, error) {
	key := "filters." + f.name
	errorKey := ""
	if table {
		errorKey = "arguments." + key
	}

	return validateFilterForm(ctx, form, key, value, defaults, errorKey, fieldPrefix)
}

// validateFilterForm validates the values of a filters form as the browser
// sends them. It reports each field's errors under errorKey, followed by
// fieldPrefix, or invalid values as an [InvalidSelection] without one.
// Defaults that don't validate return nil.
func validateFilterForm(ctx context.Context, form *formSettings, key string, value any, defaults bool, errorKey, fieldPrefix string) (map[string]any, error) {
	input, ok := value.(map[string]any)
	if !ok {
		return nil, InvalidSelection(key)
	}
	normalized, err := wire.Normalize(input)
	if err != nil {
		return nil, InvalidSelection(key)
	}
	input, _ = normalized.(map[string]any)
	// A missing editable field must not reapply its initial default on removal.
	bound, state, resolved, err := form.requestTree(filterContext(ctx), key, input, func(field *formField, path string) (any, bool, error) {
		return input[path], true, field.ValidateBrowserState(ctx, path, input[path])
	})
	if err != nil {
		return nil, err
	}
	known, err := flat(bound, resolved, state)
	if err != nil {
		return nil, err
	}
	for path := range input {
		if _, ok := known[path]; !ok {
			return nil, InvalidSelection(key)
		}
	}
	// Query parameters arrive as text, so convert them as the field converts
	// its state for the browser.
	for _, index := range resolved.fields() {
		entry := &resolved.entries[index]
		text, ok := state.Get(entry.path).(string)
		if !ok || entry.field.ItemSchema() != nil {
			continue
		}
		value, err := entry.field.BrowserState(resolved.contextFor(bound, index, state), text)
		if err != nil {
			return nil, err
		}
		state.Set(entry.path, value)
	}
	values := NewFormState(nil)
	failure, err := form.handleSubmit(bound, key, state, values, &methodRequest{State: input}, nil, nil, nil)
	if err != nil {
		return nil, err
	}
	if failure != nil {
		if defaults {
			return nil, nil
		}
		if errorKey == "" {
			return nil, InvalidSelection(key)
		}
		messages := map[string]any{}
		for path, message := range failure.Errors {
			messages[errorKey+"."+fieldPrefix+path] = message
		}
		failure.Errors = messages

		return nil, failure.inputError(errorKey)
	}

	return values.All(), nil
}

// filtersForm is a form of filters whose applied values the browser sends
// with each read, as a page's or a chart's filters are.
type filtersForm struct {
	form     *formSettings
	key      string
	rendered *wireNode
}

func newFiltersForm(key string, components *Schema) *filtersForm {
	return &filtersForm{key: key, form: NewForm(key).SubmitAction(false).SubmitDirectly(true).Schema(components).formBase()}
}

func (f *filtersForm) render(ctx context.Context) (wireNode, error) {
	if f.rendered == nil {
		rendered, err := f.form.render(filterContext(ctx), f.key, nil)
		if err != nil {
			return wireNode{}, err
		}
		f.rendered = &rendered
	}

	return *f.rendered, nil
}

// defaultInput returns the fields' defaults in the shape the browser sends them.
func (f *filtersForm) defaultInput(ctx context.Context) (map[string]any, error) {
	rendered, err := f.render(ctx)
	if err != nil {
		return nil, err
	}
	normalized, err := wire.Normalize(rendered.Props.(formProps).State)
	if err != nil {
		return nil, err
	}
	input, _ := normalized.(map[string]any)
	if input == nil {
		input = map[string]any{}
	}

	return input, nil
}

// validate validates filters the browser sent, reporting each field's
// errors under `filters.`.
func (f *filtersForm) validate(ctx context.Context, value any) (map[string]any, error) {
	input, ok := namedFilters(value)
	if !ok {
		return nil, errInvalidFilters(ctx)
	}
	values, err := validateFilterForm(ctx, f.form, f.key, input, false, "filters", "")
	if _, invalid := errors.AsType[InvalidSelection](err); invalid {
		return nil, errInvalidFilters(ctx)
	}

	return values, err
}

// validateApplied validates the filters the browser applied. Empty input
// applies nothing only when the defaults don't pass validation, which leaves
// nothing applied; otherwise it validates like any other input.
func (f *filtersForm) validateApplied(ctx context.Context, value any) (map[string]any, error) {
	if named, ok := namedFilters(value); ok && len(named) == 0 {
		input, values, _, err := f.resolveInitialInput(ctx, nil, nil)
		if err != nil || len(input) == 0 {
			return values, err
		}
	}

	return f.validate(ctx, value)
}

// resolveInitialInput returns the filters to show and apply before the
// browser sends any: stored values that are still valid, otherwise the
// defaults. It returns the input, its validated values, and the defaults to
// show unapplied when they don't validate.
func (f *filtersForm) resolveInitialInput(ctx context.Context, stored map[string]any, forget func()) (input, values, drafts map[string]any, err error) {
	if stored != nil {
		values, valid, err := f.validateQuietly(ctx, stored)
		if err != nil || valid {
			return stored, values, nil, err
		}
		// The form changed since the user applied these filters.
		if forget != nil {
			forget()
		}
	}

	defaults, err := f.defaultInput(ctx)
	if err != nil {
		return nil, nil, nil, err
	}
	values, valid, err := f.validateQuietly(ctx, defaults)
	if err != nil || valid {
		return defaults, values, nil, err
	}

	return map[string]any{}, map[string]any{}, defaults, nil
}

func (f *filtersForm) validateQuietly(ctx context.Context, input map[string]any) (map[string]any, bool, error) {
	values, err := validateFilterForm(ctx, f.form, f.key, input, false, "", "")
	if _, invalid := errors.AsType[InvalidSelection](err); invalid || err != nil && web.StatusOf(err) == http.StatusUnprocessableEntity {
		return nil, false, nil
	}
	if values == nil {
		values = map[string]any{}
	}

	return values, err == nil, err
}

type filtersFormProps struct {
	Schema   []wireNode     `json:"schema"`
	Applied  map[string]any `json:"applied"`
	Drafts   map[string]any `json:"drafts,omitempty"`
	Deferred bool           `json:"deferred,omitzero"`
}

func (f *filtersForm) props(ctx context.Context, input, drafts map[string]any) (filtersFormProps, error) {
	rendered, err := f.render(ctx)
	if err != nil {
		return filtersFormProps{}, err
	}
	if input == nil {
		input = map[string]any{}
	}

	return filtersFormProps{Schema: rendered.Schema, Applied: input, Drafts: drafts}, nil
}

// namedFilters accepts an object of filters, or an empty list as JSON
// encodes an empty array.
func namedFilters(value any) (map[string]any, bool) {
	switch value := value.(type) {
	case map[string]any:
		return value, true
	case []any:
		return map[string]any{}, len(value) == 0
	}

	return nil, false
}

func errInvalidFilters(ctx context.Context) error {
	return web.Errorf(http.StatusUnprocessableEntity, "%s", localization.Status(ctx, http.StatusUnprocessableEntity))
}

// An unchecked checkbox in a filter form doesn't activate the condition.
func blankFilterValue(value any) bool { return blank(value) || value == false }

func (s *resolvedList) resolveCondition(ctx context.Context, condition namedFilter, read listRead, defaults bool) error {
	f := condition.condition()
	builder, _ := condition.(*QueryBuilder)
	input, requested := s.options.Filters[f.name]
	var form *formSettings
	var err error
	if f.form != nil && (read.controls || defaults || requested) {
		form, err = f.newForm(ctx)
		if err != nil {
			return err
		}
	}
	var label string
	if (read.controls || defaults) && form != nil {
		rendered, err := form.render(filterContext(ctx), "filters."+f.name, nil)
		if err != nil {
			return err
		}
		initial := rendered.Props.(formProps).State
		if read.controls {
			if s.filterForms == nil {
				s.filterForms = map[string][]wireNode{}
			}
			s.filterForms[f.name] = rendered.Schema
		}
		if defaults {
			maps.DeleteFunc(initial, func(_ string, value any) bool { return blankFilterValue(value) })
			input, requested = initial, len(initial) > 0
		}
	} else if read.controls {
		label, err = f.label(ctx)
		if err != nil {
			return err
		}
		var field Field
		if builder != nil {
			field = newRuleBuilder(builder, label)
		} else {
			field = f.component(f.name)
			field.base().label = fixed(label)
		}
		if f.modifyField != nil {
			modified, err := f.modifyField(ctx, field)
			if err != nil {
				return err
			}
			if !nilResourceDefinition(modified) {
				field = modified
			}
		}
		s.controls = append(s.controls, field)
	}
	if defaults && form == nil {
		requested, err = f.defaultState(ctx)
		if err != nil {
			return err
		}
		input = true
	}
	if !requested {
		return nil
	}
	delete(s.options.Filters, f.name)
	var data map[string]any
	var value any
	if builder != nil {
		if read.fromAPI {
			input, err = builder.apiValue(input)
			if err != nil {
				return err
			}
		}
		value, err = builder.ResolveValue(ctx, input)
		if err != nil {
			return err
		}
		data = value.(map[string]any)
	} else if form != nil {
		data, err = f.validateForm(ctx, form, input, read.table != nil, defaults, "")
		if err != nil {
			return err
		}
		if defaults && data == nil {
			if s.filterDrafts == nil {
				s.filterDrafts = map[string]any{}
			}
			s.filterDrafts[f.name] = input

			return nil
		}
		active := false
		for _, field := range data {
			active = active || !blankFilterValue(field)
		}
		if !active {
			return nil
		}
		value = data
	} else {
		value, err = f.ResolveValue(ctx, input)
		if err != nil || value == false {
			return err
		}
		data = map[string]any{"isActive": true}
	}
	s.options.Filters[f.name] = value
	s.active = append(s.active, activeFilter{f, data, builder, label})
	if read.activeFilters != nil {
		read.activeFilters[f.name] = listCondition{value: value}
	}
	if read.controls {
		s.appliedFilters[f.name] = input
	}

	return nil
}

func (s *resolvedList) addIndicators(ctx context.Context, active activeFilter) error {
	f, label, data := active.filter, active.label, active.data
	var indicators []*Indicator
	var err error
	switch {
	case f.indicate != nil:
		indicators, err = f.indicate(ctx, cloneValue(data).(map[string]any))
		if err != nil {
			return err
		}
	case f.indicator != nil:
		indicators = []*Indicator{f.indicator}
	default:
		if active.builder != nil {
			label, err = active.builder.summary(ctx, data)
		} else if f.form != nil {
			label, err = f.label(ctx)
		}
		if err != nil {
			return err
		}
		indicators = []*Indicator{NewIndicator(label)}
	}
	for _, indicator := range indicators {
		if indicator == nil {
			continue
		}
		item, err := indicator.render(ctx, f.name)
		if err != nil {
			return err
		}
		if item != nil {
			s.indicators = append(s.indicators, item)
		}
	}

	return nil
}
