package filament

import (
	"context"
	"maps"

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
	input, ok := value.(map[string]any)
	key := "filters." + f.name
	if !ok {
		return nil, InvalidSelection(key)
	}
	normalized, err := wire.Normalize(input)
	if err != nil {
		return nil, InvalidSelection(key)
	}
	input, _ = normalized.(map[string]any)
	// A missing editable field must not reapply its initial default on removal.
	bound, state, resolved, err := form.requestTree(filterContext(ctx), key, func(_ *formField, path string) (any, bool, error) {
		return input[path], true, nil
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
		if !table {
			return nil, InvalidSelection(key)
		}
		prefix := "arguments." + key
		messages := map[string]any{}
		for path, message := range failure.Errors {
			messages[prefix+"."+fieldPrefix+path] = message
		}
		failure.Errors = messages

		return nil, failure.inputError(prefix)
	}

	return values.All(), nil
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
		if read.controls && f.indicate == nil && f.indicator == nil {
			label, err = builder.summary(ctx, data)
			if err != nil {
				return err
			}
		}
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
	s.active = append(s.active, activeFilter{f, data, builder})
	if read.activeFilters != nil {
		read.activeFilters[f.name] = listCondition{value: value}
	}
	if !read.controls {
		return nil
	}
	s.appliedFilters[f.name] = input

	return s.addIndicators(ctx, f, label, data)
}

func (s *resolvedList) addIndicators(ctx context.Context, f *Filter, label string, data map[string]any) error {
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
		if f.form != nil {
			label, err = f.label(ctx)
			if err != nil {
				return err
			}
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
